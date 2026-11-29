<?php
/** Initializes company storage from the pinned GAzie installer, never from another tenant. */
require_once __DIR__ . '/CtOrganization.php';
require_once __DIR__ . '/CtAudit.php';

class CtGazieCompany
{
    private static function query($sql)
    {
        $result = mysqli_query(CtDb::conn(), $sql);
        if ($result === false) { throw new RuntimeException('Operazione sul database contabile non riuscita.'); }
        return $result;
    }

    public static function prefix()
    {
        global $table_prefix;
        $prefix = $table_prefix ?? (defined('table_prefix') ? constant('table_prefix') : 'gaz');
        if (!preg_match('/^[a-zA-Z0-9_]{1,12}$/D', $prefix)) {
            throw new RuntimeException('Prefisso database non valido.');
        }
        return $prefix;
    }

    private static function baseline()
    {
        static $baseline;
        if ($baseline !== null) { return $baseline; }
        $sql = file_get_contents(__DIR__ . '/../../../setup/install/install_9.13.sql');
        preg_match_all('/^CREATE TABLE IF NOT EXISTS `gaz_001([a-z0-9_]+)` \(.*?^\) ENGINE=[^\r\n]+;/ms', $sql, $tables, PREG_SET_ORDER);
        preg_match_all('/^INSERT INTO `gaz_(001[a-z0-9_]+|aziend)` .*?;(?=\r?\n)/ms', $sql, $inserts, PREG_SET_ORDER);
        if (count($tables) < 50 || !$inserts) { throw new RuntimeException('Schema GAzie 9.13 non disponibile.'); }
        return $baseline = array($tables, $inserts);
    }

    public static function ready($companyId)
    {
        $id = (int) $companyId;
        if ($id < 1 || $id > 999) { return false; }
        $prefix = self::prefix();
        $row = mysqli_fetch_row(self::query("SELECT codice FROM `{$prefix}_aziend` WHERE codice=$id"));
        if (!$row) { return false; }
        $present = array();
        $result = self::query('SHOW TABLES');
        while ($r = mysqli_fetch_row($result)) { $present[$r[0]] = true; }
        list($tables) = self::baseline();
        foreach ($tables as $table) {
            if (!isset($present[$prefix . sprintf('_%03d', $id) . $table[1]])) { return false; }
        }
        return true;
    }

    private static function grantActor($companyId, $actor)
    {
        global $table_prefix;
        $prefix = self::prefix();
        $sourceCompany = (int) ($_SESSION['company_id'] ?? 0);
        if ($sourceCompany <= 0) { return; }
        $db = CtDb::conn();
        $actorEsc = mysqli_real_escape_string($db, (string) $actor);
        $grants = self::query("SELECT moduleid, custom_field, access FROM `{$prefix}_admin_module` WHERE adminid='$actorEsc' AND company_id=$sourceCompany");
        if (mysqli_num_rows($grants) === 0) {
            $grants = self::query("SELECT moduleid, custom_field, access FROM `{$prefix}_admin_module` WHERE adminid='$actorEsc' ORDER BY company_id LIMIT 1000");
        }
        while ($grant = mysqli_fetch_assoc($grants)) {
            $moduleId = (int) $grant['moduleid'];
            $custom = mysqli_real_escape_string($db, (string) ($grant['custom_field'] ?? ''));
            $access = (int) $grant['access'];
            self::query("INSERT IGNORE INTO `{$prefix}_admin_module` (adminid, company_id, moduleid, custom_field, access) VALUES ('$actorEsc'," . (int) $companyId . ",$moduleId,'$custom',$access)");
        }
    }

    /** DDL/MyISAM are not transactional: lock allocation, publish mapping last, compensate on failure. */
    public static function provision($orgId, $actor)
    {
        $db = CtDb::conn();
        $prefix = self::prefix();
        $dbName = mysqli_fetch_row(self::query('SELECT DATABASE()'))[0];
        $lock = 'ct_company_' . substr(hash('sha256', $dbName . $prefix), 0, 40);
        $locked = mysqli_fetch_row(self::query("SELECT GET_LOCK('$lock', 10)"));
        if (!$locked || (int) $locked[0] !== 1) {
            return array('ok' => false, 'error' => 'Inizializzazione in corso. Riprovare.', 'company_id' => 0);
        }
        $created = array(); $companyInserted = false; $id = 0; $published = false;
        try {
            $org = CtOrganization::find((int) $orgId);
            if (!$org) { throw new RuntimeException('Organizzazione non trovata.'); }
            $old = (int) $org['gazie_company_id'];
            if (self::ready($old)) {
                self::grantActor($old, $actor);
                return array('ok' => true, 'company_id' => $old, 'error' => null);
            }
            // Never replace an existing, incomplete real company or its records.
            if ($old > 0 && $old <= 999) {
                $prefix = self::prefix();
                $existing = mysqli_fetch_row(self::query("SELECT codice FROM `{$prefix}_aziend` WHERE codice=" . (int) $old));
                if ($existing) {
                    throw new RuntimeException('Azienda esistente incompleta: ripristinare lo schema prima di proseguire.');
                }
                // Historical CulturaETS rows may retain a company code whose GAzie tables
                // were never provisioned. Treat that mapping as an orphan and remap it.
            }
            $used = array();
            $res = self::query("SELECT codice FROM `{$prefix}_aziend` UNION SELECT gazie_company_id FROM ct_organizations");
            while ($r = mysqli_fetch_row($res)) { $used[(int) $r[0]] = true; }
            $res = self::query('SHOW TABLES');
            while ($r = mysqli_fetch_row($res)) {
                if (preg_match('/^' . preg_quote($prefix, '/') . '_(\d{3})[a-z_]/', $r[0], $m)) { $used[(int) $m[1]] = true; }
            }
            for ($candidate = 1; $candidate <= 999; $candidate++) {
                if (!isset($used[$candidate])) { $id = $candidate; break; }
            }
            if (!$id) { throw new RuntimeException('Limite delle 999 aziende GAzie raggiunto.'); }
            list($tables, $inserts) = self::baseline();
            $target = $prefix . sprintf('_%03d', $id);
            foreach ($tables as $table) {
                $name = $target . $table[1];
                $ddl = str_replace('CREATE TABLE IF NOT EXISTS', 'CREATE TABLE', $table[0]);
                $ddl = str_replace('`gaz_001', '`' . $target, $ddl);
                self::query($ddl);
                $created[] = $name;
            }
            // These are GAzie's reference archives; operational tables stay empty.
            $seeds = array('aliiva', 'caucon', 'caucon_rows', 'caumag', 'pagame', 'portos',
                'spediz', 'clfoco', 'company_config', 'company_data');
            foreach ($inserts as $insert) {
                if (in_array(substr($insert[1], 3), $seeds, true) && substr($insert[1], 0, 3) === '001') {
                    self::query(str_replace('`gaz_001', '`' . $target, $insert[0]));
                }
            }
            self::query("DELETE FROM `{$target}clfoco` WHERE id_anagra <> 0");
            self::query("UPDATE `{$target}clfoco` SET iban='', sia_code='', cuc_code=''");
            self::query("UPDATE `{$target}company_config` SET val='' WHERE var NOT IN ('fae_style','company_email_text')");
            self::query("UPDATE `{$target}company_data` SET data='', dataes=''");

            // Read only the upstream defaults through a connection-local temporary table.
            self::query("CREATE TEMPORARY TABLE ct_company_defaults LIKE `{$prefix}_aziend`");
            foreach ($inserts as $insert) {
                if ($insert[1] === 'aziend') {
                    self::query(str_replace('`gaz_aziend`', '`ct_company_defaults`', $insert[0]));
                }
            }
            $row = mysqli_fetch_assoc(self::query('SELECT * FROM ct_company_defaults WHERE codice=1'));
            self::query('DROP TEMPORARY TABLE ct_company_defaults');
            if (!$row) { throw new RuntimeException('Configurazione iniziale GAzie mancante.'); }
            foreach (array('ragso2','sedleg','legrap_pf_nome','legrap_pf_cognome','REA_ufficio','REA_numero',
                'luonas','pronas','indspe','capspe','citspe','prospe','telefo','fax','pariva','pec','e_mail',
                'web_url','gazSynchro','virtual_stamp_auth_prot') as $field) { $row[$field] = ''; }
            $row['codice'] = $id;
            $row['ragso1'] = mb_substr($org['name'], 0, 50);
            $row['codfis'] = $org['cf'] ?? '';
            $row['image'] = null;
            $row['adminid'] = $actor;
            unset($row['last_modified']);
            $columns = '`' . implode('`,`', array_keys($row)) . '`';
            $values = implode(',', array_fill(0, count($row), '?'));
            $stmt = mysqli_prepare($db, "INSERT INTO `{$prefix}_aziend` ($columns) VALUES ($values)");
            if (!$stmt || !mysqli_stmt_execute($stmt, array_values($row))) { throw new RuntimeException('Creazione anagrafica aziendale non riuscita.'); }
            $companyInserted = true;
            // GAzie authorizations are configuration, not tenant business data. Clone only
            // the actor's module grants from the current company so the new workspace is usable.
            self::grantActor($id, $actor);
            if (!self::ready($id)) { throw new RuntimeException('Verifica schema aziendale non riuscita.'); }
            $stmt = mysqli_prepare($db, 'UPDATE ct_organizations SET gazie_company_id=? WHERE id=? AND gazie_company_id=?');
            if (!$stmt || !mysqli_stmt_execute($stmt, array($id, (int) $orgId, $old)) || mysqli_stmt_affected_rows($stmt) !== 1) {
                throw new RuntimeException('Associazione aziendale cambiata durante la configurazione.');
            }
            $published = true;
            CtAudit::log($orgId, $actor, 'company.provision', 'gazie_company', $id, array('company_id' => $old), array('company_id' => $id));
            return array('ok' => true, 'company_id' => $id, 'error' => null);
        } catch (Throwable $e) {
            if (!$published) {
                if ($companyInserted) { mysqli_query($db, "DELETE FROM `{$prefix}_aziend` WHERE codice=$id"); }
                foreach (array_reverse($created) as $name) { mysqli_query($db, "DROP TABLE `$name`"); }
            }
            return array('ok' => false, 'company_id' => $published ? $id : 0, 'error' => $e->getMessage());
        } finally {
            mysqli_query($db, 'DROP TEMPORARY TABLE IF EXISTS ct_company_defaults');
            mysqli_query($db, "SELECT RELEASE_LOCK('$lock')");
        }
    }
}
