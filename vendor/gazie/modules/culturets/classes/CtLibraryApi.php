<?php
/*
 * CulturaETS — library read API for CMS/OPAC consumers (LIBRARY_SPEC.md, API_PUBLIC_PORTAL.md).
 * Two read projections, both tenant-scoped, paginated and filterable, in a stable envelope:
 *   - publicCatalog: public bibliographic data + aggregate availability (for CMS/OPAC).
 *   - privateCatalog: adds internal cataloguing fields + per-copy holding details.
 * Neither projection leaks patron identity or borrowing history.
 */
require_once(__DIR__ . '/CtDb.php');
require_once(__DIR__ . '/CtOpac.php');
require_once(__DIR__ . '/CtHolding.php');

class CtLibraryApi
{
    const MAX_PER_PAGE = 100;
    const DEFAULT_PER_PAGE = 20;

    /**
     * Public catalog projection (CMS/OPAC consumers).
     *
     * @param  int   $orgId
     * @param  array $params  q, author, isbn, record_type, page, per_page
     * @return array{items:array,page:int,per_page:int,total:int}
     */
    public static function publicCatalog($orgId, array $params = array())
    {
        return self::paginate($orgId, $params, false);
    }

    /**
     * Private (tenant) catalog projection: adds internal fields + copy details. No patron data.
     *
     * @return array{items:array,page:int,per_page:int,total:int}
     */
    public static function privateCatalog($orgId, array $params = array())
    {
        return self::paginate($orgId, $params, true);
    }

    /**
     * @param  int   $orgId
     * @param  array $params
     * @param  bool  $private
     * @return array
     */
    private static function paginate($orgId, array $params, $private)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        list($where, $join) = self::filters($db, $orgId, $params);
        $page = isset($params['page']) ? max(1, (int) $params['page']) : 1;
        $perPage = isset($params['per_page']) ? (int) $params['per_page'] : self::DEFAULT_PER_PAGE;
        $perPage = max(1, min(self::MAX_PER_PAGE, $perPage));
        $offset = ($page - 1) * $perPage;

        $totalRow = mysqli_fetch_row(mysqli_query($db, "SELECT COUNT(DISTINCT r.id) FROM ct_biblio_records r $join WHERE $where"));
        $total = $totalRow ? (int) $totalRow[0] : 0;

        $res = mysqli_query($db, "SELECT DISTINCT r.id, r.title, r.subtitle, r.record_type, r.pub_year, r.isbn, r.issn, r.publisher, r.language FROM ct_biblio_records r $join WHERE $where ORDER BY r.title, r.id LIMIT $perPage OFFSET $offset");
        $items = array();
        while ($res && ($r = mysqli_fetch_assoc($res))) {
            $items[] = $private ? self::privateItem($orgId, $r) : self::publicItem($orgId, $r);
        }
        return array('items' => $items, 'page' => $page, 'per_page' => $perPage, 'total' => $total);
    }

    private static function publicItem($orgId, array $r)
    {
        $av = CtOpac::availability($orgId, (int) $r['id']);
        return array(
            'id' => (int) $r['id'],
            'title' => $r['title'],
            'subtitle' => $r['subtitle'],
            'record_type' => $r['record_type'],
            'pub_year' => $r['pub_year'] !== null ? (int) $r['pub_year'] : null,
            'isbn' => $r['isbn'],
            'authors' => self::authorNames($orgId, (int) $r['id']),
            'availability' => $av, // aggregate only, no patron data
        );
    }

    private static function privateItem($orgId, array $r)
    {
        $item = self::publicItem($orgId, $r);
        $item['issn'] = $r['issn'];
        $item['publisher'] = $r['publisher'];
        $item['language'] = $r['language'];
        // Per-copy holdings (inventory/location/status) — internal, but still NO patron data.
        $item['copies'] = CtHolding::copiesForRecord($orgId, (int) $r['id']);
        return $item;
    }

    private static function authorNames($orgId, $recordId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $recordId = (int) $recordId;
        $res = mysqli_query($db, "SELECT name, role FROM ct_biblio_authors WHERE org_id=$orgId AND record_id=$recordId ORDER BY id");
        $out = array();
        while ($res && ($a = mysqli_fetch_assoc($res))) {
            $out[] = array('name' => $a['name'], 'role' => $a['role']);
        }
        return $out;
    }

    /**
     * @return array{0:string,1:string}  [where, join]
     */
    private static function filters($db, $orgId, array $params)
    {
        $where = array("r.org_id = $orgId");
        $join = '';
        if (isset($params['q']) && trim((string) $params['q']) !== '') {
            $q = mysqli_real_escape_string($db, trim((string) $params['q']));
            $where[] = "(r.title LIKE '%$q%' OR r.subtitle LIKE '%$q%')";
        }
        if (isset($params['isbn']) && trim((string) $params['isbn']) !== '') {
            $isbn = mysqli_real_escape_string($db, preg_replace('/[\s-]/', '', strtoupper((string) $params['isbn'])));
            $where[] = "r.isbn = '$isbn'";
        }
        if (isset($params['record_type']) && $params['record_type'] !== '') {
            $where[] = "r.record_type = '" . mysqli_real_escape_string($db, strtoupper((string) $params['record_type'])) . "'";
        }
        if (isset($params['author']) && trim((string) $params['author']) !== '') {
            $a = mysqli_real_escape_string($db, trim((string) $params['author']));
            $join = " JOIN ct_biblio_authors ba ON ba.org_id = r.org_id AND ba.record_id = r.id AND ba.name LIKE '%$a%'";
        }
        return array(implode(' AND ', $where), $join);
    }
}
