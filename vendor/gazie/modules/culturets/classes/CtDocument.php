<?php
/*
 * CulturaETS — organization documents with immutable versions.
 * Safe upload (MIME/extension allowlist, size limit, sanitized filename, non-executable
 * storage, no path traversal), SHA-256 hashing, a version chain (previous versions retained),
 * identical-duplicate dedupe, and authorized download.
 */
require_once(__DIR__ . '/CtDb.php');
require_once(__DIR__ . '/CtStorage.php');
require_once(__DIR__ . '/CtPermission.php');

class CtDocument
{
    const ALLOWED_MIME = array('application/pdf', 'image/jpeg', 'image/png', 'image/tiff', 'image/gif');
    const ALLOWED_EXT = array('pdf', 'jpg', 'jpeg', 'png', 'tif', 'tiff', 'gif');

    /**
     * Max upload size (bytes). Configurable via CT_MAX_UPLOAD_BYTES (default 20MB).
     *
     * @return int
     */
    public static function maxBytes()
    {
        $env = getenv('CT_MAX_UPLOAD_BYTES');
        return ($env !== false && ctype_digit((string) $env)) ? (int) $env : 20 * 1024 * 1024;
    }

    /**
     * Validate + store an uploaded file as a new (immutable) version of a document.
     *
     * @param  int    $orgId
     * @param  string $docKey       Logical document key (e.g. 'statuto')
     * @param  string $srcPath      Path to the uploaded temp file
     * @param  string $originalName Client filename
     * @param  string $uploadedBy   User name
     * @param  string|null $docType Declared type (optional)
     * @return array{ok:bool,error:?string,version_id:int,version_no:int,sha256:?string,duplicate:bool}
     */
    public static function upload($orgId, $docKey, $srcPath, $originalName, $uploadedBy, $docType = null)
    {
        $orgId = (int) $orgId;
        if ($orgId <= 0 || $docKey === '') {
            return self::err('invalid_input');
        }
        if (!is_file($srcPath)) {
            return self::err('no_file');
        }
        $size = filesize($srcPath);
        if ($size <= 0) {
            return self::err('empty_file');
        }
        if ($size > self::maxBytes()) {
            return self::err('too_large');
        }

        $safe = CtStorage::safeName($originalName);
        $ext = strtolower(pathinfo($safe, PATHINFO_EXTENSION));
        if (!in_array($ext, self::ALLOWED_EXT, true)) {
            return self::err('bad_extension');
        }
        $mime = self::sniffMime($srcPath);
        if (!in_array($mime, self::ALLOWED_MIME, true)) {
            return self::err('bad_type');
        }

        $sha = hash_file('sha256', $srcPath);
        $db = CtDb::conn();

        // Resolve or create the logical document.
        $docKeySafe = CtStorage::safeName($docKey);
        $documentId = self::ensureDocument($orgId, $docKeySafe, $docType);
        if ($documentId <= 0) {
            return self::err('failed');
        }

        // Identical duplicate of the current version: don't create a new binary copy/version.
        $cur = self::currentVersion($orgId, $documentId);
        if ($cur && $cur['sha256'] === $sha) {
            return array('ok' => true, 'error' => null, 'version_id' => (int) $cur['id'], 'version_no' => (int) $cur['version_no'], 'sha256' => $sha, 'duplicate' => true);
        }

        $versionNo = self::nextVersionNo($documentId);
        $dir = CtStorage::versionDir($orgId, $documentId, $versionNo);
        $dest = $dir . '/' . $safe;
        if (!@copy($srcPath, $dest)) {
            return self::err('store_failed');
        }
        @chmod($dest, 0640); // non-executable

        $stmt = mysqli_prepare($db, "INSERT INTO `ct_document_versions`
            (`org_id`,`document_id`,`version_no`,`original_filename`,`safe_filename`,`stored_path`,`mime`,`size`,`sha256`,`doc_type`,`processing_status`,`uploaded_by`,`created_at`)
            VALUES (?,?,?,?,?,?,?,?,?,?, 'uploaded', ?, NOW())");
        $origTrunc = substr((string) $originalName, 0, 255);
        mysqli_stmt_bind_param($stmt, 'iiissssisss', $orgId, $documentId, $versionNo, $origTrunc, $safe, $dest, $mime, $size, $sha, $docType, $uploadedBy);
        if (!mysqli_stmt_execute($stmt)) {
            return self::err('failed');
        }
        $versionId = (int) mysqli_insert_id($db);

        $upd = mysqli_prepare($db, "UPDATE `ct_documents` SET current_version_id = ? WHERE id = ?");
        mysqli_stmt_bind_param($upd, 'ii', $versionId, $documentId);
        mysqli_stmt_execute($upd);

        return array('ok' => true, 'error' => null, 'version_id' => $versionId, 'version_no' => $versionNo, 'sha256' => $sha, 'duplicate' => false);
    }

    /**
     * All versions of a document (oldest first) — previous versions are retained.
     *
     * @param  int $orgId
     * @param  int $documentId
     * @return array<int,array>
     */
    public static function versions($orgId, $documentId)
    {
        $db = CtDb::conn();
        $documentId = (int) $documentId;
        $orgId = (int) $orgId;
        $stmt = mysqli_prepare($db, "SELECT id, version_no, safe_filename, sha256, size, mime, created_at FROM `ct_document_versions` WHERE org_id = ? AND document_id = ? ORDER BY version_no ASC");
        mysqli_stmt_bind_param($stmt, 'ii', $orgId, $documentId);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $out = array();
        while ($res && ($r = mysqli_fetch_assoc($res))) {
            $out[] = $r;
        }
        return $out;
    }

    /**
     * The current (latest) version row for a document.
     *
     * @param  int $orgId
     * @param  int $documentId
     * @return array|null
     */
    public static function currentVersion($orgId, $documentId)
    {
        $db = CtDb::conn();
        $documentId = (int) $documentId;
        $orgId = (int) $orgId;
        $stmt = mysqli_prepare($db, "SELECT id, version_no, safe_filename, stored_path, sha256 FROM `ct_document_versions` WHERE org_id = ? AND document_id = ? ORDER BY version_no DESC LIMIT 1");
        mysqli_stmt_bind_param($stmt, 'ii', $orgId, $documentId);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        return $row ?: null;
    }

    /**
     * Authorized download: returns the file path + name only if the user may access it.
     *
     * @param  int    $orgId
     * @param  int    $versionId
     * @param  string $userName
     * @param  string $permission
     * @return array{ok:bool,error:?string,path:?string,filename:?string}
     */
    public static function download($orgId, $versionId, $userName, $permission = 'documents.view')
    {
        $orgId = (int) $orgId;
        if (!CtPermission::can($orgId, $userName, $permission) && !CtPermission::can($orgId, $userName, 'documents.manage')) {
            return array('ok' => false, 'error' => 'forbidden', 'path' => null, 'filename' => null);
        }
        $db = CtDb::conn();
        $versionId = (int) $versionId;
        $stmt = mysqli_prepare($db, "SELECT stored_path, safe_filename FROM `ct_document_versions` WHERE id = ? AND org_id = ?");
        mysqli_stmt_bind_param($stmt, 'ii', $versionId, $orgId);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        if (!$row || !is_file($row['stored_path'])) {
            return array('ok' => false, 'error' => 'not_found', 'path' => null, 'filename' => null);
        }
        return array('ok' => true, 'error' => null, 'path' => $row['stored_path'], 'filename' => $row['safe_filename']);
    }

    /**
     * @param  int    $orgId
     * @param  string $docKey
     * @param  string|null $docType
     * @return int document id
     */
    private static function ensureDocument($orgId, $docKey, $docType)
    {
        $db = CtDb::conn();
        $stmt = mysqli_prepare($db, "SELECT id FROM `ct_documents` WHERE org_id = ? AND doc_key = ?");
        mysqli_stmt_bind_param($stmt, 'is', $orgId, $docKey);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        if ($res && ($row = mysqli_fetch_assoc($res))) {
            return (int) $row['id'];
        }
        $ins = mysqli_prepare($db, "INSERT INTO `ct_documents` (`org_id`,`doc_key`,`doc_type`,`created_at`) VALUES (?,?,?,NOW())");
        mysqli_stmt_bind_param($ins, 'iss', $orgId, $docKey, $docType);
        if (!mysqli_stmt_execute($ins)) {
            return 0;
        }
        return (int) mysqli_insert_id($db);
    }

    /**
     * @param  int $documentId
     * @return int
     */
    private static function nextVersionNo($documentId)
    {
        $db = CtDb::conn();
        $documentId = (int) $documentId;
        $stmt = mysqli_prepare($db, "SELECT COALESCE(MAX(version_no),0)+1 FROM `ct_document_versions` WHERE document_id = ?");
        mysqli_stmt_bind_param($stmt, 'i', $documentId);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_row($res) : null;
        return $row ? (int) $row[0] : 1;
    }

    /**
     * @param  string $path
     * @return string
     */
    private static function sniffMime($path)
    {
        if (function_exists('finfo_open')) {
            $fi = finfo_open(FILEINFO_MIME_TYPE);
            $m = finfo_file($fi, $path);
            finfo_close($fi);
            return (string) $m;
        }
        return 'application/octet-stream';
    }

    /**
     * @param  string $code
     * @return array
     */
    private static function err($code)
    {
        return array('ok' => false, 'error' => $code, 'version_id' => 0, 'version_no' => 0, 'sha256' => null, 'duplicate' => false);
    }
}
