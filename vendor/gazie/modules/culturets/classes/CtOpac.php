<?php
/*
 * CulturaETS — public OPAC (LIBRARY_SPEC.md, UX_FLOW.md).
 * Public catalogue search + detail with copy availability. Exposes ONLY bibliographic data and
 * aggregate availability — never private patron data (no borrower identity, no loan history).
 * Tenant-scoped.
 */
require_once(__DIR__ . '/CtDb.php');
require_once(__DIR__ . '/CtHolding.php');

class CtOpac
{
    /**
     * Public search over bibliographic records with filters.
     *
     * @param  int   $orgId
     * @param  array $filters  q (title), author, isbn, record_type
     * @return array<int,array>  each: id,title,record_type,pub_year,total_copies,available_copies
     */
    public static function search($orgId, array $filters = array())
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $where = array("r.org_id = $orgId");
        $join = '';

        if (isset($filters['q']) && trim((string) $filters['q']) !== '') {
            $q = mysqli_real_escape_string($db, trim((string) $filters['q']));
            $where[] = "(r.title LIKE '%$q%' OR r.subtitle LIKE '%$q%')";
        }
        if (isset($filters['isbn']) && trim((string) $filters['isbn']) !== '') {
            $isbn = mysqli_real_escape_string($db, preg_replace('/[\s-]/', '', strtoupper((string) $filters['isbn'])));
            $where[] = "r.isbn = '$isbn'";
        }
        if (isset($filters['record_type']) && $filters['record_type'] !== '') {
            $where[] = "r.record_type = '" . mysqli_real_escape_string($db, strtoupper((string) $filters['record_type'])) . "'";
        }
        if (isset($filters['author']) && trim((string) $filters['author']) !== '') {
            $a = mysqli_real_escape_string($db, trim((string) $filters['author']));
            $join = " JOIN ct_biblio_authors ba ON ba.org_id = r.org_id AND ba.record_id = r.id AND ba.name LIKE '%$a%'";
        }

        $sql = "SELECT DISTINCT r.id, r.title, r.subtitle, r.record_type, r.pub_year FROM ct_biblio_records r $join WHERE " . implode(' AND ', $where) . " ORDER BY r.title, r.id";
        $res = mysqli_query($db, $sql);
        $out = array();
        while ($res && ($row = mysqli_fetch_assoc($res))) {
            $av = self::availability($orgId, (int) $row['id']);
            $row['total_copies'] = $av['total'];
            $row['available_copies'] = $av['available'];
            $out[] = $row;
        }
        return $out;
    }

    /**
     * Public detail view (bibliographic + authors + availability). No patron/loan data.
     *
     * @return array|null
     */
    public static function detail($orgId, $recordId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $recordId = (int) $recordId;
        $stmt = mysqli_prepare($db, "SELECT id, title, subtitle, record_type, language, publisher, pub_year, isbn, issn FROM ct_biblio_records WHERE org_id=? AND id=?");
        mysqli_stmt_bind_param($stmt, 'ii', $orgId, $recordId);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $rec = $res ? mysqli_fetch_assoc($res) : null;
        if (!$rec) {
            return null;
        }
        // Authors (public display names only; no linkage to internal contacts exposed).
        $authors = array();
        $ar = mysqli_query($db, "SELECT name, role FROM ct_biblio_authors WHERE org_id=$orgId AND record_id=$recordId ORDER BY id");
        while ($ar && ($a = mysqli_fetch_assoc($ar))) {
            $authors[] = array('name' => $a['name'], 'role' => $a['role']);
        }
        $rec['authors'] = $authors;
        $rec['availability'] = self::availability($orgId, $recordId);
        return $rec;
    }

    /**
     * Aggregate availability for a record (no patron data).
     *
     * @return array{total:int,available:int}
     */
    public static function availability($orgId, $recordId)
    {
        $db = CtDb::conn();
        $orgId = (int) $orgId;
        $recordId = (int) $recordId;
        $row = mysqli_fetch_row(mysqli_query($db, "SELECT COUNT(*) FROM ct_holdings WHERE org_id=$orgId AND record_id=$recordId AND status <> 'WITHDRAWN'"));
        $total = $row ? (int) $row[0] : 0;
        $available = CtHolding::availableCount($orgId, $recordId);
        return array('total' => $total, 'available' => $available);
    }
}
