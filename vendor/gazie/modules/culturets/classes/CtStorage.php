<?php
/*
 * CulturaETS — document storage boundary. Files are stored OUTSIDE the web root
 * (non-executable) under a per-organization tree: {root}/organization/{id}/documents/{doc}/{ver}/.
 * Root is configurable via CT_STORAGE_DIR; defaults to <package>/storage.
 */

class CtStorage
{
    /**
     * Storage root (created if missing).
     *
     * @return string
     */
    public static function root()
    {
        $env = getenv('CT_STORAGE_DIR');
        $root = ($env !== false && $env !== '') ? $env : (realpath(__DIR__ . '/../../../../..') . DIRECTORY_SEPARATOR . 'storage');
        if (!is_dir($root)) {
            @mkdir($root, 0770, true);
        }
        return rtrim($root, '/\\');
    }

    /**
     * Absolute directory for a document version (created if missing).
     *
     * @param  int $orgId
     * @param  int $documentId
     * @param  int $version
     * @return string
     */
    public static function versionDir($orgId, $documentId, $version)
    {
        $dir = self::root() . '/organization/' . ((int) $orgId) . '/documents/' . ((int) $documentId) . '/' . ((int) $version);
        if (!is_dir($dir)) {
            @mkdir($dir, 0770, true);
        }
        return $dir;
    }

    /**
     * Sanitize a user-supplied filename: strip any path, keep a safe charset, block traversal.
     *
     * @param  string $name
     * @return string
     */
    public static function safeName($name)
    {
        $base = basename(str_replace('\\', '/', (string) $name)); // drop any directory part
        $base = preg_replace('/[^A-Za-z0-9._-]/', '_', $base);
        $base = ltrim($base, '.'); // no leading dots / hidden / traversal
        $base = preg_replace('/\.{2,}/', '.', $base);
        if ($base === '' || $base === false) {
            $base = 'file';
        }
        return substr($base, 0, 200);
    }
}
