<?php
/*
 * CulturaETS — MARC (MARC21/UNIMARC) mapping + import review (LIBRARY_SPEC.md).
 * Maps a selected MARC record's fields to CulturaETS bibliographic fields with a TRACE (which MARC
 * tag/subfield fed each field). The user selects which candidate record to import. Local holding
 * fields (inventory number, location, status) are NOT part of the bibliographic import — they stay
 * separate (added later via CtHolding). Tenant-scoped through CtLibrary.
 */
require_once(__DIR__ . '/CtDb.php');
require_once(__DIR__ . '/CtLibrary.php');

class CtMarcImport
{
    /**
     * MARC21 mapping: biblio field => [tag, subfield].
     *
     * @return array<string,array>
     */
    private static function marc21Map()
    {
        return array(
            'title' => array('245', 'a'),
            'subtitle' => array('245', 'b'),
            'isbn' => array('020', 'a'),
            'issn' => array('022', 'a'),
            'publisher' => array('264', 'b'),
            'pub_year' => array('264', 'c'),
            'language' => array('041', 'a'),
        );
    }

    /** Author tags (main + added entries). */
    private static $authorTags = array('100', '700');

    /**
     * Map a MARC record to bibliographic fields with a trace.
     * $marc: ['fields' => [ ['tag'=>'245','subfields'=>['a'=>'..','b'=>'..']], ... ]]
     *
     * @param  array $marc
     * @return array{fields:array,authors:array,trace:array}
     */
    public static function mapRecord(array $marc)
    {
        $fields = array();
        $trace = array();
        $map = self::marc21Map();
        $byTag = self::indexByTag($marc);

        foreach ($map as $bib => $ts) {
            list($tag, $sub) = $ts;
            $val = self::subfield($byTag, $tag, $sub);
            if ($val !== null) {
                if ($bib === 'pub_year') {
                    if (preg_match('/(\d{4})/', $val, $m)) {
                        $val = (int) $m[1];
                    } else {
                        continue; // no usable year, do not invent
                    }
                }
                $fields[$bib] = $val;
                $trace[] = array('field' => $bib, 'source' => $tag . '$' . $sub);
            }
        }

        // Authors from 100 (main) and 700 (added).
        $authors = array();
        foreach (self::$authorTags as $tag) {
            foreach (self::allOccurrences($marc, $tag) as $occ) {
                $name = isset($occ['subfields']['a']) ? trim((string) $occ['subfields']['a']) : '';
                if ($name !== '') {
                    $role = ($tag === '100') ? 'AUTHOR' : 'CONTRIBUTOR';
                    $authors[] = array('name' => $name, 'role' => $role);
                    $trace[] = array('field' => 'author', 'source' => $tag . '$a');
                }
            }
        }

        return array('fields' => $fields, 'authors' => $authors, 'trace' => $trace);
    }

    /**
     * Import a user-selected MARC record into a bibliographic record (+authors). Holdings are NOT
     * created here (local holding fields stay separate).
     *
     * @return array{ok:bool,error:?string,record_id:int,trace:array}
     */
    public static function importSelected($orgId, array $marc)
    {
        $mapped = self::mapRecord($marc);
        if (empty($mapped['fields']['title'])) {
            return array('ok' => false, 'error' => 'missing_title', 'record_id' => 0, 'trace' => $mapped['trace']);
        }
        $rec = CtLibrary::createRecord($orgId, $mapped['fields']);
        if (!$rec['ok']) {
            return array('ok' => false, 'error' => $rec['error'], 'record_id' => 0, 'trace' => $mapped['trace']);
        }
        foreach ($mapped['authors'] as $a) {
            CtLibrary::addAuthor($orgId, $rec['id'], $a);
        }
        return array('ok' => true, 'error' => null, 'record_id' => (int) $rec['id'], 'trace' => $mapped['trace']);
    }

    // ---- helpers ------------------------------------------------------

    private static function indexByTag(array $marc)
    {
        $out = array();
        $flds = isset($marc['fields']) && is_array($marc['fields']) ? $marc['fields'] : array();
        foreach ($flds as $f) {
            if (isset($f['tag'])) {
                $out[(string) $f['tag']][] = $f;
            }
        }
        return $out;
    }

    private static function allOccurrences(array $marc, $tag)
    {
        $byTag = self::indexByTag($marc);
        return isset($byTag[(string) $tag]) ? $byTag[(string) $tag] : array();
    }

    private static function subfield(array $byTag, $tag, $sub)
    {
        if (!isset($byTag[(string) $tag][0]['subfields'][$sub])) {
            return null;
        }
        $v = trim((string) $byTag[(string) $tag][0]['subfields'][$sub]);
        return $v === '' ? null : $v;
    }
}
