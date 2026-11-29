<?php
/*
 * CulturaETS — open-data export + API discovery (API_PUBLIC_PORTAL.md).
 * Exports allowed public datasets as JSON or CSV. All datasets are drawn from PUBLIC projections
 * (CtProjectEventApi, CtMuseumArchiveApi), so rights/visibility gates are already enforced — private
 * or rights-restricted data is never exported. Also serves a machine-readable API discovery document.
 */
require_once(__DIR__ . '/CtDb.php');
require_once(__DIR__ . '/CtProjectEventApi.php');
require_once(__DIR__ . '/CtMuseumArchiveApi.php');

class CtOpenData
{
    const DATASETS = array('projects', 'events', 'museum_records', 'museum_assets', 'archive');
    const FORMATS = array('json', 'csv');
    const EXPORT_LIMIT = 1000;

    /**
     * Export a public dataset in JSON or CSV.
     *
     * @param  int    $orgId
     * @param  string $dataset
     * @param  string $format
     * @return array{ok:bool,error:?string,format:?string,mime:?string,content:?string,count:int}
     */
    public static function export($orgId, $dataset, $format = 'json')
    {
        $dataset = strtolower((string) $dataset);
        $format = strtolower((string) $format);
        if (!in_array($dataset, self::DATASETS, true)) {
            return self::err('unknown_dataset');
        }
        if (!in_array($format, self::FORMATS, true)) {
            return self::err('unknown_format');
        }
        $items = self::datasetItems((int) $orgId, $dataset);
        if ($format === 'json') {
            return array('ok' => true, 'error' => null, 'format' => 'json', 'mime' => 'application/json', 'content' => json_encode($items), 'count' => count($items));
        }
        return array('ok' => true, 'error' => null, 'format' => 'csv', 'mime' => 'text/csv', 'content' => self::toCsv($items), 'count' => count($items));
    }

    /**
     * Machine-readable API discovery / basic docs for CMS integrators.
     *
     * @param  int $orgId
     * @return array
     */
    public static function discovery($orgId)
    {
        $orgId = (int) $orgId;
        $datasets = array();
        foreach (self::DATASETS as $d) {
            $datasets[] = array(
                'name' => $d,
                'formats' => self::FORMATS,
                'export' => 'opendata.php?org=' . $orgId . '&dataset=' . $d . '&format=json',
            );
        }
        return array(
            'api' => array(
                'name' => 'CulturaETS Public API',
                'version' => '1',
                'auth' => 'bearer token for private scopes; public datasets need no auth',
                'pagination' => array('page', 'per_page'),
                'error_format' => array('error' => array('code', 'message', 'status')),
            ),
            'datasets' => $datasets,
            'public_portal' => 'portal.php?org=' . $orgId,
            'notes' => 'Only public/published data with cleared rights is exported.',
        );
    }

    // ---- helpers ------------------------------------------------------

    private static function datasetItems($orgId, $dataset)
    {
        $params = array('per_page' => self::EXPORT_LIMIT, 'page' => 1);
        switch ($dataset) {
            case 'projects':
                return CtProjectEventApi::publicProjects($orgId, $params)['items'];
            case 'events':
                return CtProjectEventApi::publicEvents($orgId, $params)['items'];
            case 'museum_records':
                return CtMuseumArchiveApi::museumPublicRecords($orgId, $params)['items'];
            case 'museum_assets':
                return CtMuseumArchiveApi::museumPublicAssets($orgId, $params)['items'];
            case 'archive':
                return CtMuseumArchiveApi::archivePublicNodes($orgId, $params)['items'];
        }
        return array();
    }

    /**
     * Deterministic CSV from a list of flat assoc rows. Column set = union of keys (stable order:
     * first row's keys, then any new keys). Nested values are JSON-encoded.
     *
     * @param  array<int,array> $items
     * @return string
     */
    private static function toCsv(array $items)
    {
        if (empty($items)) {
            return "";
        }
        $cols = array();
        foreach ($items as $row) {
            foreach (array_keys($row) as $k) {
                if (!in_array($k, $cols, true)) {
                    $cols[] = $k;
                }
            }
        }
        $out = self::csvRow($cols);
        foreach ($items as $row) {
            $line = array();
            foreach ($cols as $c) {
                $v = array_key_exists($c, $row) ? $row[$c] : '';
                if (is_array($v)) {
                    $v = json_encode($v);
                } elseif ($v === null) {
                    $v = '';
                }
                $line[] = (string) $v;
            }
            $out .= self::csvRow($line);
        }
        return $out;
    }

    private static function csvRow(array $fields)
    {
        $escaped = array();
        foreach ($fields as $f) {
            $f = (string) $f;
            if (strpbrk($f, ",\"\n\r") !== false) {
                $f = '"' . str_replace('"', '""', $f) . '"';
            }
            $escaped[] = $f;
        }
        return implode(',', $escaped) . "\n";
    }

    private static function err($code)
    {
        return array('ok' => false, 'error' => $code, 'format' => null, 'mime' => null, 'content' => null, 'count' => 0);
    }
}
