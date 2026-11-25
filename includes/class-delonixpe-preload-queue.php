<?php
if (!defined('ABSPATH')) { exit; }

/**
 * Persistent preload queue ({prefix}delonixpe_preload).
 *
 * One row per URL. Rows only ever hold URLs of this site: add() rebuilds every
 * URL from home_url()'s scheme and host plus the candidate's path and query, and
 * drops anything whose host differs.
 */
class DELONIXPE_Preload_Queue {
    const MARKER        = 'delonixpe_preload_db_version';
    const SCHEMA        = '1';
    const MAX_ATTEMPTS  = 3;
    const STALE_SECONDS = 600;
    const CHUNK         = 100;
    const MAX_URL       = 2000;

    public static function table() {
        global $wpdb;
        return $wpdb->prefix . 'delonixpe_preload';
    }

    public static function install() {
        global $wpdb;
        if (!function_exists('dbDelta')) {
            $upgrade = ABSPATH . 'wp-admin/includes/upgrade.php';
            if (!is_readable($upgrade)) { return false; }
            require_once $upgrade;
        }
        $table   = self::table();
        $charset = $wpdb->get_charset_collate();
        $sql = "CREATE TABLE {$table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            url varchar(2000) NOT NULL,
            url_hash char(40) NOT NULL,
            status varchar(16) NOT NULL DEFAULT 'pending',
            priority tinyint(4) NOT NULL DEFAULT 5,
            attempts tinyint(4) NOT NULL DEFAULT 0,
            last_error varchar(190) DEFAULT NULL,
            modified datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY url_hash (url_hash),
            KEY status_priority (status, priority, modified)
        ) {$charset};";
        dbDelta($sql);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) === $table) {
            update_option(self::MARKER, self::SCHEMA, true);
            return true;
        }
        return false;
    }

    /** Creates the table when this install has not seen it yet (autoloaded marker, so no query when current). */
    public static function ensure_table() {
        if (self::SCHEMA === (string) get_option(self::MARKER, '')) { return true; }
        return self::install();
    }

    /**
     * Same-site, same-scheme URL for a candidate, or '' when it is foreign,
     * malformed or too long.
     */
    public static function canonical_url($url) {
        $url = trim((string) $url);
        if ($url === '' || strlen($url) > self::MAX_URL || preg_match('/[\x00-\x20\x7f]/', $url)) { return ''; }
        $parts = wp_parse_url($url);
        if (!is_array($parts) || isset($parts['user']) || isset($parts['pass'])) { return ''; }
        if (isset($parts['scheme']) && !in_array(strtolower($parts['scheme']), array('http', 'https'), true)) { return ''; }
        if (delonixpe_url_path_on_site($url) === null) { return ''; }
        $home = wp_parse_url(home_url('/'));
        if (!is_array($home) || empty($home['host'])) { return ''; }
        $base = (isset($home['scheme']) ? $home['scheme'] : 'https') . '://' . $home['host'] . (isset($home['port']) ? ':' . $home['port'] : '');
        $path = delonixpe_normalize_path(isset($parts['path']) ? $parts['path'] : '/');
        $out  = $base . $path . (isset($parts['query']) && $parts['query'] !== '' ? '?' . $parts['query'] : '');
        return strlen($out) > self::MAX_URL ? '' : $out;
    }

    /**
     * Queue URLs. A URL already queued keeps its row; one that was completed or
     * failed goes back to pending, and the lower priority number wins.
     *
     * @return int Number of valid URLs submitted.
     */
    public static function add($urls, $priority = 5) {
        global $wpdb;
        $priority = max(1, min(9, (int) $priority));
        $clean = array();
        foreach ((array) $urls as $url) {
            $canonical = self::canonical_url($url);
            if ($canonical !== '') { $clean[sha1($canonical)] = $canonical; }
        }
        if (!$clean) { return 0; }
        $table = self::table();
        $now   = gmdate('Y-m-d H:i:s');
        foreach (array_chunk($clean, self::CHUNK, true) as $chunk) {
            $tuples = array();
            foreach ($chunk as $hash => $url) {
                $tuples[] = $wpdb->prepare("(%s, %s, 'pending', %d, 0, %s)", $url, (string) $hash, $priority, $now);
            }
            // Each tuple is prepared above and the table name is escaped with %i.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- custom table; table name is escaped with %i.
            $wpdb->query(
                'INSERT INTO ' . $wpdb->prepare('%i', $table) . ' (url, url_hash, status, priority, attempts, modified) VALUES ' . implode(', ', $tuples)
                . " ON DUPLICATE KEY UPDATE"
                . " priority = LEAST(priority, VALUES(priority)),"
                . " attempts = IF(status IN ('completed', 'failed', 'skipped'), 0, attempts),"
                . " last_error = IF(status IN ('completed', 'failed', 'skipped'), NULL, last_error),"
                . " modified = IF(status IN ('completed', 'failed', 'skipped'), VALUES(modified), modified),"
                . " status = IF(status IN ('completed', 'failed', 'skipped'), 'pending', status)"
            );
        }
        return count($clean);
    }

    /**
     * Take up to $n rows to work on: pending ones by priority then age, plus
     * in-progress rows abandoned for over ten minutes (a crashed run). Each claim
     * is an attempt; rows abandoned after the last attempt are failed instead.
     *
     * @return array[] Rows with id, url, attempts.
     */
    public static function claim($n) {
        global $wpdb;
        $n      = max(1, (int) $n);
        $table  = self::table();
        $now    = gmdate('Y-m-d H:i:s');
        $cutoff = gmdate('Y-m-d H:i:s', time() - self::STALE_SECONDS);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
        $wpdb->query($wpdb->prepare(
            "UPDATE %i SET status = 'failed', last_error = 'abandoned', modified = %s WHERE status = 'in-progress' AND modified < %s AND attempts >= %d",
            $table, $now, $cutoff, self::MAX_ATTEMPTS
        ));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT id, url, attempts FROM %i WHERE (status = 'pending' AND modified <= %s) OR (status = 'in-progress' AND modified < %s) ORDER BY priority ASC, modified ASC, id ASC LIMIT %d",
            $table, $now, $cutoff, $n
        ), ARRAY_A);
        if (!is_array($rows) || !$rows) { return array(); }
        $ids = array_map('intval', array_column($rows, 'id'));
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));
        // Custom table; $placeholders is one %d per id, all passed to prepare().
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $claimed = $wpdb->query($wpdb->prepare(
            "UPDATE %i SET status = 'in-progress', attempts = attempts + 1, modified = %s WHERE id IN ({$placeholders})",
            array_merge(array($table, $now), $ids)
        ));
        // phpcs:enable
        if ($claimed !== count($ids)) { return array(); }
        foreach ($rows as &$row) {
            $row['id']       = (int) $row['id'];
            $row['attempts'] = (int) $row['attempts'] + 1;
        }
        unset($row);
        return $rows;
    }

    public static function complete($id) {
        global $wpdb;
        $table = self::table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
        $wpdb->query($wpdb->prepare("UPDATE %i SET status = 'completed', last_error = NULL, modified = %s WHERE id = %d", $table, gmdate('Y-m-d H:i:s'), (int) $id));
    }

    public static function skip($id, $reason) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
        $wpdb->query($wpdb->prepare("UPDATE %i SET status = 'skipped', last_error = %s, modified = %s WHERE id = %d", self::table(), $reason, gmdate('Y-m-d H:i:s'), (int) $id));
    }

    /** Back to pending until the last attempt, then failed. */
    public static function fail($id, $error = '') {
        global $wpdb;
        $table = self::table();
        $error = function_exists('mb_substr') ? mb_substr((string) $error, 0, 190) : substr((string) $error, 0, 190);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
        $wpdb->query($wpdb->prepare(
            "UPDATE %i SET status = IF(attempts >= %d, 'failed', 'pending'), last_error = %s, modified = DATE_ADD(%s, INTERVAL (60 * POW(2, GREATEST(attempts - 1, 0))) SECOND) WHERE id = %d",
            $table, self::MAX_ATTEMPTS, $error, gmdate('Y-m-d H:i:s'), (int) $id
        ));
    }

    /** Hand claimed-but-unworked rows back without spending their attempt. */
    public static function release($ids) {
        global $wpdb;
        $ids = array_values(array_filter(array_map('intval', (array) $ids)));
        if (!$ids) { return; }
        $table = self::table();
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom table; $placeholders is a list of %d tokens built above.
        $wpdb->query($wpdb->prepare("UPDATE %i SET status = 'pending', attempts = GREATEST(attempts - 1, 0) WHERE status = 'in-progress' AND id IN ({$placeholders})", array_merge(array($table), $ids)));
    }

    /** @return int[] pending, in-progress, completed, failed. */
    public static function counts() {
        global $wpdb;
        $out = array('pending' => 0, 'in-progress' => 0, 'completed' => 0, 'failed' => 0, 'skipped' => 0);
        $table = self::table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
        $rows  = $wpdb->get_results($wpdb->prepare('SELECT status, COUNT(*) AS total FROM %i GROUP BY status', $table), ARRAY_A);
        foreach ((array) $rows as $row) {
            if (isset($row['status'], $out[$row['status']])) { $out[$row['status']] = (int) $row['total']; }
        }
        return $out;
    }

    public static function clear() {
        global $wpdb;
        $table = self::table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
        $wpdb->query($wpdb->prepare('TRUNCATE TABLE %i', $table));
    }
}
