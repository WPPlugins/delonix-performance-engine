<?php
if (!defined('ABSPATH')) { exit; }
// phpcs:disable WordPress.WP.AlternativeFunctions -- page-cache hot path; WP_Filesystem is not available or too slow on front-end requests.

class DELONIXPE_Cache_Store {
    private $root;
    private $pages;
    private $assets;
    private $variants;
    private $locks;
    private $tags;
    private $diagnostics;
    private $pending_stats = array();
    private $stats_flush_registered = false;

    public function __construct() {
        $this->root = WP_CONTENT_DIR . '/cache/delonix-performance';
        $this->pages = $this->root . '/pages';
        $this->assets = $this->root . '/assets';
        $this->variants = $this->root . '/variants';
        $this->locks = $this->root . '/locks';
        $this->tags = $this->root . '/tags';
        $this->diagnostics = $this->root . '/diagnostics';
    }

    public function root() { return $this->root; }
    public function pages_dir() { return $this->pages; }
    public function assets_dir() { return $this->assets; }
    public function variants_dir() { return $this->variants; }

    /**
     * Runs on paths that can be hit on every request, so the common case has to be
     * one stat(): a marker records that the tree and its protection files were
     * built for this version and .htaccess variant. Anything that removes the tree
     * removes the marker with it, which is what triggers the rebuild.
     */
    public function ensure_dirs() {
        $signature = $this->dirs_signature();
        $marker = $this->root . '/.delonixpe-dirs';
        if (is_dir($this->pages) && is_file($marker) && (string) delonixpe_read($marker) === $signature) {
            return;
        }
        foreach (array($this->root, $this->pages, $this->assets, $this->variants, $this->locks, $this->tags, $this->diagnostics, delonixpe_control_dir()) as $dir) {
            if (!is_dir($dir)) { wp_mkdir_p($dir); }
        }
        $this->write_protection_files();
        if (is_dir($this->root)) { delonixpe_put($marker, $signature); }
    }

    private function dirs_signature() {
        $version = defined('DELONIXPE_VERSION') ? DELONIXPE_VERSION : '';
        return $version . '|' . (function_exists('delonixpe_precompressed_htaccess_enabled') && delonixpe_precompressed_htaccess_enabled() ? 'pc' : 'plain')
            . '|' . (self::pages_served_by_server() ? 'sr' : 'deny')
            . '|' . (class_exists('DELONIXPE_Server_Rewrite') ? DELONIXPE_Server_Rewrite::current_ticket() : '');
    }

    /**
     * Whether pages/.htaccess lets the web server read cached bodies, which the
     * root .htaccess rules of DELONIXPE_Server_Rewrite need. Decided from the
     * stored rewrite status rather than from the running SAPI, so a WP-CLI or
     * cron request can never flip it to deny-all under a live rule set.
     */
    public static function pages_served_by_server() {
        return class_exists('DELONIXPE_Server_Rewrite') && DELONIXPE_Server_Rewrite::pages_allowed();
    }

    /**
     * The files in pages/ the server-rewrite rules depend on: the ruleset ticket
     * (pages/.rules-{hash}; only the current one may exist) and pages/.htaccess,
     * which is deny-all unless the rules serve from pages/, and then opens entry
     * bodies only. Tickets are removed before access is narrowed and created
     * after it is widened.
     */
    public function sync_server_files() {
        if (!is_dir($this->pages)) { return; }
        $ticket = class_exists('DELONIXPE_Server_Rewrite') ? DELONIXPE_Server_Rewrite::current_ticket() : '';
        // With no rule set allowed to serve, fail closed even if an old ticket cannot be deleted.
        $blocked = $ticket === '' ? $this->block_server_serving() : false;
        $retirement_failed = false;
        foreach (glob($this->pages . '/.rules-*') ?: array() as $old) {
            if ($ticket === '' || basename($old) !== '.rules-' . $ticket) {
                if (!delonixpe_unlink($old) && is_file($old) && !$blocked) { $retirement_failed = true; }
            }
        }
        if (function_exists('update_option')) { update_option('delonixpe_retirement_failed', $retirement_failed, false); }
        $deny = "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n";
        $pages_ht = self::pages_served_by_server() ? DELONIXPE_Server_Rewrite::pages_htaccess() : $deny;
        $pages_ht_file = $this->pages . '/.htaccess';
        if (!is_file($pages_ht_file) || (string) delonixpe_read($pages_ht_file) !== $pages_ht) {
            delonixpe_atomic_write($pages_ht_file, $pages_ht);
        }
        if ($ticket !== '' && !is_file($this->pages . '/.rules-' . $ticket)) {
            delonixpe_put($this->pages . '/.rules-' . $ticket, '');
        }
    }

    private function forget_dirs() {
        delonixpe_unlink($this->root . '/.delonixpe-dirs');
    }

    private function write_protection_files() {
        $deny = "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n";
        $root_ht = "<FilesMatch \"^config\\.(json|php)$\">\n" . $deny . "</FilesMatch>\n";
        if ( is_dir( $this->root ) && ! file_exists( $this->root . '/.htaccess' ) ) { delonixpe_put( $this->root . '/.htaccess', $root_ht ); }
        if ( is_dir( $this->root ) && ! file_exists( $this->root . '/index.php' ) ) { delonixpe_put( $this->root . '/index.php', "<?php\n// Silence is golden.\n" ); }
        $queue = $this->root . '/queue';
        if (!is_dir($queue)) { wp_mkdir_p($queue); }
        foreach (array($this->locks, $this->tags, $this->diagnostics, $queue, delonixpe_control_dir()) as $dir) {
            if (is_dir($dir) && !file_exists($dir . '/.htaccess')) { delonixpe_put($dir . '/.htaccess', $deny); }
            if (is_dir($dir) && !file_exists($dir . '/index.php')) { delonixpe_put($dir . '/index.php', "<?php\n// Silence is golden.\n"); }
        }
        $this->sync_server_files();
        if (is_dir($this->pages) && !file_exists($this->pages . '/index.php')) { delonixpe_put($this->pages . '/index.php', "<?php\n// Silence is golden.\n"); }
        foreach (array($this->assets, $this->variants) as $served) {
        if (is_dir($served)) {
            $asset_ht = function_exists('delonixpe_assets_htaccess') ? delonixpe_assets_htaccess() : "<IfModule mod_headers.c>\nHeader set Cache-Control \"public, max-age=31536000, immutable\"\nHeader set Access-Control-Allow-Origin \"*\"\n</IfModule>\n";
            // ensure_dirs() runs on every cache write, so only touch the file when
            // its content actually changes. Rewriting it unconditionally cost a
            // disk write per cached page and made an administrator unable to
            // repair or remove a directives file their server rejects.
            $asset_ht_file = $served . '/.htaccess';
            if (!is_file($asset_ht_file) || (string) delonixpe_read($asset_ht_file) !== $asset_ht) {
                delonixpe_put($asset_ht_file, $asset_ht);
            }
            if (!file_exists($served . '/index.php')) { delonixpe_put($served . '/index.php', "<?php\n// Silence is golden.\n"); }
        }
        }
    }

    /**
     * Files of one cache entry. $id is the relative entry id from
     * delonixpe_cache_entry_id(), e.g. "example.com/blog/post/index-https".
     *
     * @return array|false False for an id that is malformed or would leave pages/.
     */
    public function paths($id) {
        $base = delonixpe_cache_entry_base($this->pages, $id);
        if (false === $base) { return false; }
        return array(
            // dirname() is locale-aware and can mangle UTF-8 directory names.
            'dir' => substr($base, 0, (int) strrpos($base, '/')),
            'html' => $base . '.html',
            'meta' => $base . '.json',
            'gz' => $base . '.html.gz',
            'br' => $base . '.html.br',
            // Present whenever the web server must not answer this entry itself
            // (DELONIXPE_Server_Rewrite): not a 200, stale, or close to expiry.
            'nostatic' => $base . '.nostatic',
            'lock' => $this->locks . '/' . sha1($id) . '.lock',
        );
    }

    public function get($key, $allow_stale = false) {
        $p = $this->paths($key);
        if (!$p) { return false; }
        $snapshot = delonixpe_cache_snapshot(substr($p['html'], 0, -5));
        if (!$snapshot) { return false; }
        $meta = $snapshot['meta'];
        $stale_before = (int) get_option('delonixpe_cache_stale_before', 0);
        $state = delonixpe_cache_entry_state($meta, $stale_before);
        if ('fresh' !== $state) {
            if (!$allow_stale || 'stale' !== $state) { return false; }
            $meta = delonixpe_effective_meta($meta, $state, $stale_before);
            $meta['stale'] = true;
        }
        return array('html' => $p['html'], 'gz' => $p['gz'], 'br' => $p['br'], 'meta' => $meta, 'body' => $snapshot['body'], 'encoding' => $snapshot['encoding']);
    }

    public function put($key, $html, $ttl, $stale_ttl, $tags = array(), $context = array()) {
        $p = $this->paths($key);
        if (!$p || !delonixpe_claim_regen_lock($p['lock'])) { return false; }
        // Compress and write temp files before taking the site-wide lock: readers of
        // every other page wait on it, so only renames and metadata commits happen inside.
        $prepared = $this->prepare_files($key, $p, $html, $context);
        if (!$prepared) { return false; }
        try {
            return delonixpe_cache_transaction(function () use ($key, $html, $ttl, $stale_ttl, $tags, $context, $p, &$prepared) {
                if ($GLOBALS['delonixpe_regen_handles'][$p['lock']][1] !== delonixpe_cache_epoch()) { return false; }
                return $this->put_locked($key, $html, $ttl, $stale_ttl, $tags, $context, $prepared);
            });
        } finally {
            $this->discard_prepared($prepared);
        }
    }

    /**
     * Prepare temp body, precompressed sidecars and ETag outside publication.lock.
     *
     * @return array<string,string>|false
     */
    private function prepare_files($key, $p, $html, $context) {
        $this->ensure_dirs();
        if (!is_dir($p['dir'])) { wp_mkdir_p($p['dir']); }
        $html_tmp = delonixpe_write_temp($p['html'], $html);
        if ($html_tmp === false) {
            // gc_expired() removes empty directories; it may have taken this one
            // between the mkdir above and the write.
            wp_mkdir_p($p['dir']);
            $html_tmp = delonixpe_write_temp($p['html'], $html);
            if ($html_tmp === false) { return false; }
        }

        $status = isset($context['status']) ? (int) $context['status'] : 200;
        $status = in_array($status, array(200, 404), true) ? $status : 200;
        // A 404 entry is served a handful of times at most; compressing it twice
        // for each unique probed URL would cost more than the cache saves.
        $compress = 404 !== $status;
        $gz_tmp = '';
        if ($compress && DELONIXPE_Settings::get('precompress_gzip') && function_exists('gzencode')) {
            // Level 6 is within a percent or two of 9 on HTML at a fraction of the
            // CPU, and this runs on the visitor's own request for every new entry.
            $gz = gzencode($html, 6, defined('FORCE_GZIP') ? FORCE_GZIP : 31);
            if ($gz !== false) {
                $tmp = delonixpe_write_temp($p['gz'], $gz);
                if ($tmp !== false) { $gz_tmp = $tmp; }
            }
        }
        // Brotli only through the extension here. The CLI fallback forks a process
        // and writes two temp files, which is not something to do on a visitor's
        // request for every page; gzip already covers those hosts.
        $br_tmp = '';
        if ($compress && DELONIXPE_Settings::get('precompress_brotli') && function_exists('brotli_compress')) {
            $br = delonixpe_brotli_compress_bytes($html);
            if ($br !== false) {
                $tmp = delonixpe_write_temp($p['br'], $br);
                if ($tmp !== false) { $br_tmp = $tmp; }
            }
        }

        return array(
            'html' => $html_tmp,
            'gz'   => $gz_tmp,
            'br'   => $br_tmp,
            'etag' => '"' . hash('sha256', $key . '|' . $html) . '"',
        );
    }

    private function discard_prepared(&$prepared) {
        if (!is_array($prepared)) { return; }
        foreach (array('html', 'gz', 'br') as $slot) {
            if (!empty($prepared[$slot])) {
                delonixpe_fs_delete($prepared[$slot]);
                $prepared[$slot] = '';
            }
        }
    }

    /**
     * Lightweight O(1) metadata read for a cached key (reads only the small
     * .json sidecar, never the HTML body and never takes a lock).
     *
     * @return array|null
     */
    public function read_meta($key) {
        $p = $this->paths($key);
        if (!$p || !is_file($p['meta'])) { return null; }
        $raw = delonixpe_read($p['meta'], 16384);
        if (!is_string($raw) || '' === $raw) { return null; }
        $meta = json_decode($raw, true);
        if (!is_array($meta) || (int) delonixpe_array_get($meta, 'format', 0) !== 2) { return null; }
        $stale_before = function_exists('get_option') ? (int) get_option('delonixpe_cache_stale_before', 0) : 0;
        $state = delonixpe_cache_entry_state($meta, $stale_before, time());
        if ('expired' === $state) { return null; }
        $meta['state'] = $state;
        return $meta;
    }

    private function put_locked($key, $html, $ttl, $stale_ttl, $tags, $context, &$prepared) {
        $p = $this->paths($key);
        if (!$p) { return false; }
        $this->ensure_dirs();
        if (!is_dir($p['dir'])) { wp_mkdir_p($p['dir']); }
        $now = time();
        $request_url = $this->current_request_url();
        $status = isset($context['status']) ? (int) $context['status'] : 200;
        $meta = array(
            'key' => $key,
            'format' => 2,
            'status' => in_array($status, array(200, 404), true) ? $status : 200,
            'url' => isset($context['url']) ? esc_url_raw($context['url']) : $request_url,
            'path' => isset($context['path']) ? delonixpe_normalize_path(delonixpe_sanitize_url_path($context['path'])) : $this->current_request_path(),
            'device' => isset($context['device']) ? sanitize_key($context['device']) : delonixpe_current_device_bucket(),
            'created' => $now,
            'expires' => $now + max(60, (int) $ttl),
            'stale_until' => $now + max(60, (int) $ttl) + max(0, (int) $stale_ttl),
            'ttl' => max(60, (int) $ttl),
            'ttl_class' => isset($context['ttl_class']) ? sanitize_key($context['ttl_class']) : '',
            'ttl_reason' => isset($context['ttl_reason']) ? sanitize_text_field($context['ttl_reason']) : '',
            'bytes' => strlen($html),
            'tags' => array_values(array_unique($tags)),
            'version' => DELONIXPE_VERSION,
            'etag' => $prepared['etag'],
        );
        if (isset($context['readiness']) && is_array($context['readiness'])) {
            $meta['readiness'] = array(
                'percent'      => max(0, min(100, (int) delonixpe_array_get($context['readiness'], 'percent', 0))),
                'complete'     => !empty($context['readiness']['complete']),
                'images_ready' => max(0, (int) delonixpe_array_get($context['readiness'], 'images_ready', 0)),
                'images_total' => max(0, (int) delonixpe_array_get($context['readiness'], 'images_total', 0)),
                'assets_ready' => max(0, (int) delonixpe_array_get($context['readiness'], 'assets_ready', 0)),
                'assets_total' => max(0, (int) delonixpe_array_get($context['readiness'], 'assets_total', 0)),
                'budget_hit'   => !empty($context['readiness']['budget_hit']),
            );
        }

        // The web server stops answering this entry before any of its files
        // change, so it never pairs a new body with old sidecars or serves a 404
        // body as 200. Without the marker the entry must not be written at all.
        if (!$this->ensure_nostatic($p)) { return false; }

        // Sidecars from an earlier copy of this key would otherwise be served in
        // place of the new body; drop them before the new body becomes visible.
        // Invalidate the commit record first: a crash must leave a miss.
        if (is_file($p['meta']) && !delonixpe_unlink($p['meta'])) { return false; }
        foreach (array('gz', 'br') as $sidecar) {
            if (is_file($p[$sidecar]) && !delonixpe_unlink($p[$sidecar])) { return false; }
        }
        if (delonixpe_rename($prepared['html'], $p['html'])) {
            $prepared['html'] = '';
        } else {
            // gc_expired() or a concurrent purge may have removed the directory
            // between prepare_files() and acquiring the lock.
            wp_mkdir_p($p['dir']);
            if (!delonixpe_atomic_write($p['html'], $html)) { return false; }
        }

        if ($prepared['gz'] !== '' && delonixpe_rename($prepared['gz'], $p['gz'])) {
            $prepared['gz'] = '';
        }
        if ($prepared['br'] !== '' && delonixpe_rename($prepared['br'], $p['br'])) {
            $prepared['br'] = '';
        }

        if (!$this->write_tag_refs($key, $meta['tags'], $meta['path'])) { return false; }
        if (!delonixpe_atomic_write($p['meta'], wp_json_encode($meta))) { return false; }
        $this->settle_nostatic($p, $meta);
        return true;
    }

    /**
     * How long before "expires" an entry stops being served by the web server.
     * The marker pass runs with the hourly maintenance, so an entry has to be
     * handed to PHP before the next pass could see it expire; otherwise the web
     * server would keep answering it after its TTL without anything regenerating it.
     */
    const NOSTATIC_LOOKAHEAD = 4200;

    /** Path of the site-wide "web server must not answer anything" flag. */
    public function nostatic_all_file() {
        return $this->pages . '/.nostatic-all';
    }

    /**
     * Create the entry's .nostatic marker. When it cannot be created the body is
     * removed instead, so the web server can never answer an entry PHP would not.
     */
    private function ensure_nostatic($p) {
        if (is_file($p['nostatic'])) { return true; }
        if (!is_dir($p['dir'])) { wp_mkdir_p($p['dir']); }
        if (false !== delonixpe_put($p['nostatic'], '')) { return true; }
        delonixpe_unlink($p['html']); delonixpe_unlink($p['gz']); delonixpe_unlink($p['br']);
        return false;
    }

    /**
     * Whether the web server may answer an entry with this metadata right now:
     * a 200, fresh, and not expiring before the next marker pass.
     */
    private function server_may_serve($meta, $stale_before, $now) {
        if (!is_array($meta) || 200 !== (int) delonixpe_array_get($meta, 'status', 200)) { return false; }
        if ('fresh' !== delonixpe_cache_entry_state($meta, $stale_before, $now)) { return false; }
        return (int) delonixpe_array_get($meta, 'expires', 0) - $now > self::NOSTATIC_LOOKAHEAD;
    }

    /** After put(): drop the marker only for an entry the web server may serve. */
    private function settle_nostatic($p, $meta) {
        $now = time();
        $stale_before = (int) get_option('delonixpe_cache_stale_before', 0);
        if (!$this->server_may_serve($meta, $stale_before, $now)) {
            $this->ensure_nostatic($p);
            return;
        }
        delonixpe_unlink($p['nostatic']);
        // mark_stale_*() may have run between the meta write and the unlink; its
        // marker would be gone while the meta it wrote says stale.
        clearstatcache(true, $p['meta']);
        $current = json_decode((string) delonixpe_read($p['meta']), true);
        if (!$this->server_may_serve($current, $stale_before, $now)) { $this->ensure_nostatic($p); }
    }

    /**
     * Stop the web server answering any entry until every entry that needs one
     * has its own marker: a soft site-wide expiry changes no entry file, and
     * entries written before markers existed have none. gc_expired() removes the
     * flag after a complete pass that began after it was written.
     */
    public function block_server_serving() {
        if (!is_dir($this->pages)) { wp_mkdir_p($this->pages); }
        // Sub-second resolution: a marker pass started right after this, in the
        // same second, must still count as having started after it.
        return false !== delonixpe_put($this->nostatic_all_file(), sprintf('%.6F', microtime(true)));
    }

    private function current_request_url() {
        $host = delonixpe_request_host();
        $uri = delonixpe_request_uri('');
        if ('' === $host || '' === $uri) { return ''; }
        $scheme = is_ssl() ? 'https://' : 'http://';
        return esc_url_raw($scheme . $host . $uri);
    }

    private function current_request_path() {
        $uri = delonixpe_request_uri('');
        $parts = wp_parse_url($uri);
        return isset($parts['path']) ? delonixpe_normalize_path($parts['path']) : '';
    }

    /** Directory holding the references of every entry carrying $tag. */
    private function tag_dir($tag) {
        $slug = hash('sha256', (string) $tag);
        return $this->tags . '/' . substr($slug, 0, 2) . '/' . $slug;
    }

    /**
     * One reference file per tag and entry: named after sha1(id) so any id fits
     * a file name, with the id itself as the content.
     */
    private function write_tag_refs($key, $tags, $path = '') {
        foreach ($tags as $tag) {
            $dir = $this->tag_dir($tag);
            if (!is_dir($dir)) { wp_mkdir_p($dir); }
            $written = delonixpe_put($dir . '/' . sha1($key) . '.ref', (string) $key, LOCK_EX);
            if ($written !== strlen((string) $key)) {
                // purge_tag() relies entirely on these reference files existing; a
                // failed write here means a later purge_tag() call will silently
                // find nothing and leave this page stale. Surface it in admin
                // diagnostics instead of discarding the failure.
                $this->record_diagnostic($path, 'WARN', 'tag_ref_write_failed', array('tag' => $tag));
                return false;
            }
        }
        return true;
    }

    /** The entry id a reference file points at, or false when it is not a valid id. */
    private function read_ref($ref) {
        $id = trim((string) delonixpe_read($ref, 8192));
        return delonixpe_cache_id_is_valid($id) ? $id : false;
    }

    public function delete($key) {
        return delonixpe_cache_transaction(function () use ($key) { return $this->delete_locked($key); }, true);
    }

    private function delete_locked($key) {
        $p = $this->paths($key);
        if (!$p) { return false; }
        if (is_file($p['meta'])) {
            $meta = json_decode((string) delonixpe_read($p['meta']), true);
            foreach ((array) delonixpe_array_get($meta, 'tags', array()) as $tag) {
                delonixpe_unlink($this->tag_dir($tag) . '/' . sha1($key) . '.ref');
            }
        }
        // The marker goes last: until the body is gone it keeps the web server away.
        $ok = true;
        foreach (array('meta','html','gz','br','nostatic') as $name) {
            if (file_exists($p[$name]) && !delonixpe_unlink($p[$name])) { $ok = false; }
        }
        return $ok;
    }

    /**
     * Normalize a device name for the path helpers; '' means every device.
     */
    private static function device_filter($device) {
        if ($device === null || $device === '') { return ''; }
        $device = strtolower((string) $device);
        return in_array($device, array('desktop', 'tablet', 'mobile'), true) ? $device : 'desktop';
    }

    /** Host directories under pages/. Anything that is not a valid host name is skipped. */
    private function host_dirs() {
        $hosts = array();
        foreach (delonixpe_scandir($this->pages) ?: array() as $name) {
            if ($name === '.' || $name === '..' || !delonixpe_cache_host_valid($name)) { continue; }
            $dir = $this->pages . '/' . $name;
            if (is_dir($dir) && !is_link($dir)) { $hosts[] = $name; }
        }
        return $hosts;
    }

    /**
     * The directory of $path under every host directory, as paths relative to
     * pages/ ("example.com/blog/post"). Empty when the path is not cacheable.
     *
     * @return string[]
     */
    private function path_dirs($path) {
        $segments = delonixpe_cache_path_segments(delonixpe_normalize_path($path));
        if (false === $segments) { return array(); }
        $rel = implode('/', $segments);
        $dirs = array();
        foreach ($this->host_dirs() as $host) {
            $dirs[] = $host . ($rel !== '' ? '/' . $rel : '');
        }
        return $dirs;
    }

    /** A directory that resolves inside pages/ with no symlink on the way. */
    private function inside_pages($abs) {
        if (is_link($abs) || !is_dir($abs)) { return false; }
        $root = realpath($this->pages);
        $real = realpath($abs);
        return $root && $real && 0 === strpos($real, $root . DIRECTORY_SEPARATOR);
    }

    /**
     * Ids of the entries stored directly in one directory (not below it),
     * optionally only one device's. Orphaned bodies without metadata count too,
     * so a purge removes them.
     *
     * @param string $rel Directory relative to pages/.
     * @return string[]
     */
    private function entries_in_dir($rel, $device = '') {
        $abs = $this->pages . '/' . $rel;
        if (!$this->inside_pages($abs)) { return array(); }
        $ids = array();
        foreach (delonixpe_scandir($abs) ?: array() as $name) {
            if (!preg_match('/^(index[a-z0-9-]*)\.(?:json|html|html\.gz|html\.br|nostatic)$/', $name, $m)) { continue; }
            $entry_device = delonixpe_cache_basename_device($m[1]);
            if (false === $entry_device || ($device !== '' && $entry_device !== $device)) { continue; }
            $id = $rel . '/' . $m[1];
            if (delonixpe_cache_id_is_valid($id)) { $ids[$id] = true; }
        }
        return array_keys($ids);
    }

    /**
     * Delete every cached copy of one URL path: all devices, schemes, query and
     * cookie variants in that directory. Pages below it are kept.
     */
    public function purge_path($path) {
        return delonixpe_cache_transaction(function () use ($path) { return $this->purge_path_locked($path); }, true);
    }

    private function purge_path_locked($path) {
        $count = 0;
        foreach ($this->path_dirs($path) as $rel) {
            foreach ($this->entries_in_dir($rel) as $id) {
                $this->delete($id);
                $count++;
            }
        }
        // Lets the preload queue refill what was just removed; a no-op without WordPress (early cache, light tests).
        if (function_exists('do_action')) { do_action('delonixpe_path_purged', $path); }
        return $count;
    }

    /**
     * Remove a path and everything below it (a section, a whole host for "/").
     * The directory is renamed into the trash, which purge_trash() empties in
     * bounded batches; symlinks are removed, never followed. Tag references to
     * the removed entries are left behind and dropped by the next purge_tag().
     *
     * @return int Directories removed.
     */
    public function purge_tree($path) {
        return delonixpe_cache_transaction(function () use ($path) { return $this->purge_tree_locked($path); }, true);
    }

    private function purge_tree_locked($path) {
        $count = 0;
        $stamp = time() . '-' . substr(md5(uniqid('', true)), 0, 6);
        foreach ($this->path_dirs($path) as $i => $rel) {
            $abs = $this->pages . '/' . $rel;
            if (is_link($abs)) { delonixpe_unlink($abs); continue; }
            if (!$this->inside_pages($abs)) { continue; }
            $trash = $this->root . '/trash-' . $stamp . '-tree' . (int) $i;
            if (!delonixpe_rename($abs, $trash)) { $this->recursive_delete($abs); }
            $count++;
        }
        if ($count > 0) {
            $this->log_purge('tree ' . delonixpe_normalize_path($path), self::caller());
            $this->schedule_trash();
        }
        return $count;
    }

    private function schedule_trash() {
        if (function_exists('wp_next_scheduled') && function_exists('wp_schedule_single_event') && !wp_next_scheduled('delonixpe_purge_trash')) {
            wp_schedule_single_event(time() + 30, 'delonixpe_purge_trash');
        }
    }

    public function purge_tag($tag) {
        return delonixpe_cache_transaction(function () use ($tag) { return $this->purge_tag_locked($tag); }, true);
    }

    private function purge_tag_locked($tag) {
        $dir = $this->tag_dir($tag);
        if (!is_dir($dir)) { return 0; }
        $count = 0;
        foreach (glob($dir . '/*.ref') ?: array() as $ref) {
            $id = $this->read_ref($ref);
            if (false !== $id) {
                $this->delete($id);
                $count++;
            }
            // Gone already, or not a reference this version wrote.
            delonixpe_unlink($ref);
        }
        delonixpe_rmdir($dir);
        return $count;
    }

    /**
     * Expire one entry without deleting it.
     */
    private function mark_stale_file($p, $now, $min_window) {
        $meta_file = $p['meta'];
        $meta = is_file($meta_file) ? json_decode((string) delonixpe_read($meta_file), true) : null;
        if (!is_array($meta)) { return null; }
        // Before the meta changes: from here on only PHP answers this entry, and
        // its next request regenerates it.
        $this->ensure_nostatic($p);
        $expires = (int) delonixpe_array_get($meta, 'expires', 0);
        if ($expires < $now) { return false; }
        $stale_window = max(60, (int) $min_window, (int) delonixpe_array_get($meta, 'stale_until', 0) - $expires);
        $meta['expires'] = $now - 1;
        $meta['stale_until'] = $now + $stale_window;
        if (!delonixpe_atomic_write($meta_file, wp_json_encode($meta))) {
            // A failed soft expiry must not leave a fresh commit record when it can be removed.
            delonixpe_unlink($meta_file);
            return false;
        }
        return true;
    }

    /**
     * Expire every cached copy of a path/device without deleting it. The next
     * visitor triggers one locked regeneration while everyone else keeps getting
     * the stale copy, instead of a purge making every concurrent visitor render
     * the page at once. Use delete/purge only when old content must not be served.
     */
    public function mark_stale_tag($tag, $min_window = 0) {
        return delonixpe_cache_transaction(function () use ($tag, $min_window) { return $this->mark_stale_tag_locked($tag, $min_window); }, true);
    }

    private function mark_stale_tag_locked($tag, $min_window = 0) {
        $dir = $this->tag_dir($tag);
        if (!is_dir($dir)) { return 0; }
        $now = time();
        $count = 0;
        foreach (glob($dir . '/*.ref') ?: array() as $ref) {
            $id = $this->read_ref($ref);
            $p = false !== $id ? $this->paths($id) : false;
            if (!$p) { delonixpe_unlink($ref); continue; }
            $result = $this->mark_stale_file($p, $now, $min_window);
            if (null === $result) { delonixpe_unlink($ref); continue; }
            if ($result) { $count++; }
        }
        return $count;
    }

    public function mark_stale_path($path, $device = '', $min_window = 0) {
        return delonixpe_cache_transaction(function () use ($path, $device, $min_window) { return $this->mark_stale_path_locked($path, $device, $min_window); }, true);
    }

    private function mark_stale_path_locked($path, $device = '', $min_window = 0) {
        $device = self::device_filter($device);
        $now = time();
        $count = 0;
        foreach ($this->path_dirs($path) as $rel) {
            foreach ($this->entries_in_dir($rel, $device) as $id) {
                $p = $this->paths($id);
                if ($p && true === $this->mark_stale_file($p, $now, $min_window)) { $count++; }
            }
        }
        return $count;
    }

    /**
     * Soft site-wide expiry: every entry created before now is treated as stale by
     * both the early cache and the fallback path. Nothing is deleted, so each page
     * keeps serving while exactly one request rebuilds it.
     */
    public function expire_all() {
        return delonixpe_cache_transaction(function () { return $this->expire_all_locked(); }, true);
    }

    private function expire_all_locked() {
        $this->log_purge('everything (expired)', self::caller());
        // Flag first: the web server must stop answering before PHP starts
        // treating the entries as stale.
        $this->block_server_serving();
        update_option('delonixpe_cache_stale_before', time(), false);
        if (class_exists('DELONIXPE_Dropin_Manager')) { DELONIXPE_Dropin_Manager::sync_config(); }
    }

    /**
     * Deleting tens of thousands of cache files synchronously held the admin or
     * cron request for as long as the disk took. Renaming the trees away is one
     * syscall each and takes effect immediately; the files are removed later in
     * bounded batches by purge_trash().
     */
    public function purge_all() {
        return delonixpe_cache_transaction(function () { return $this->purge_all_locked(); }, true);
    }

    private function purge_all_locked() {
        $this->log_purge('everything', self::caller());
        delete_option('delonixpe_seed_recovery');
        $this->forget_dirs();
        $stamp = time() . '-' . substr(md5(uniqid('', true)), 0, 6);
        foreach (array($this->pages, $this->tags, $this->diagnostics) as $dir) {
            if (is_link($dir)) { delonixpe_unlink($dir); continue; }
            if (!is_dir($dir)) { continue; }
            $trash = $this->root . '/trash-' . $stamp . '-' . basename($dir);
            if (!delonixpe_rename($dir, $trash)) { $this->recursive_delete($dir); }
        }
        delonixpe_unlink($this->stats_log());
        $this->ensure_dirs();
        update_option('delonixpe_cache_stats', array('hits'=>0,'misses'=>0,'writes'=>0,'bypasses'=>0,'stales'=>0), false);
        if (function_exists('wp_next_scheduled') && function_exists('wp_schedule_single_event') && !wp_next_scheduled('delonixpe_purge_trash')) {
            wp_schedule_single_event(time() + 30, 'delonixpe_purge_trash');
        }
    }

    /**
     * Remove entries whose stale window has ended, and the directories that
     * leaves empty. Walks pages/ depth-first in sorted order, each directory
     * after its children, and stops at the time budget; the saved cursor is the
     * last directory finished, and the next run skips everything up to it.
     * Symlinks are never followed. A directory at host level that is not a valid
     * host name (such as a shard of the old hashed layout) is moved to the trash.
     *
     * @return int Entries removed.
     */
    public function gc_expired($budget_seconds = 10) {
        if (!is_dir($this->pages) || is_link($this->pages)) { return 0; }
        $cursor = (string) get_option('delonixpe_gc_cursor', '');
        // When this pass began; a .nostatic-all flag older than that is lifted once
        // the pass completes, because every entry has been given its marker since.
        // A pass resumed from a cursor keeps its start; one whose start is unknown
        // (0) never lifts the flag.
        if ($cursor === '') {
            update_option('delonixpe_gc_pass_started', sprintf('%.6F', microtime(true)), false);
        }
        $state = array(
            'deadline' => microtime(true) + max(1, (int) $budget_seconds),
            'stale_before' => (int) get_option('delonixpe_cache_stale_before', 0),
            'now' => time(),
            'removed' => 0,
            'last' => '',
            'trashed' => 0,
        );
        $done = $this->gc_walk('', $cursor === '' ? array() : explode('/', $cursor), 0, $state);
        // A full pass finished: start over next time.
        update_option('delonixpe_gc_cursor', $done ? '' : $state['last'], false);
        if ($done) { update_option('delonixpe_gc_pass_started', 0, false); }
        if ($state['trashed'] > 0) { $this->schedule_trash(); }
        return $state['removed'];
    }

    /**
     * Where $rel sits relative to the cursor in the walk order: 'done' (finished
     * in an earlier run), 'ancestor' (contains the cursor) or 'todo'.
     */
    private static function gc_position($rel_parts, $cursor) {
        if (!$cursor) { return 'todo'; }
        $n = min(count($rel_parts), count($cursor));
        for ($i = 0; $i < $n; $i++) {
            $cmp = strcmp($rel_parts[$i], $cursor[$i]);
            if ($cmp < 0) { return 'done'; }
            if ($cmp > 0) { return 'todo'; }
        }
        // Equal, or below the cursor: post-order finished it with the cursor itself.
        return count($rel_parts) < count($cursor) ? 'ancestor' : 'done';
    }

    /** @return bool True when the subtree was finished, false when the budget ran out. */
    private function gc_walk($rel, $cursor, $depth, &$state) {
        if (microtime(true) >= $state['deadline']) { return false; }
        $abs = $rel === '' ? $this->pages : $this->pages . '/' . $rel;
        $names = delonixpe_scandir($abs);
        if (!is_array($names)) { return true; }
        sort($names, SORT_STRING);
        $rel_parts = $rel === '' ? array() : explode('/', $rel);
        foreach ($names as $name) {
            if ($name === '.' || $name === '..') { continue; }
            $child = $abs . '/' . $name;
            if (is_link($child) || !is_dir($child)) { continue; }
            if ($depth === 0 && !delonixpe_cache_host_valid($name)) {
                $trash = $this->root . '/trash-gc-' . time() . '-' . substr(md5($name . uniqid('', true)), 0, 8);
                if (delonixpe_rename($child, $trash)) { $state['trashed']++; }
                continue;
            }
            if ($depth > delonixpe_cache_max_segments()) { continue; }
            $child_parts = $rel_parts;
            $child_parts[] = $name;
            $position = self::gc_position($child_parts, $cursor);
            if ('done' === $position) { continue; }
            if (!$this->gc_walk(implode('/', $child_parts), 'ancestor' === $position ? $cursor : array(), $depth + 1, $state)) {
                return false;
            }
        }
        if ($rel === '') { return true; }

        foreach ($this->entries_in_dir($rel) as $id) {
            if (microtime(true) >= $state['deadline']) { return false; }
            delonixpe_cache_transaction(function () use ($id, &$state) {
            $p = $this->paths($id);
            if (!$p) { return; }
            if (is_file($p['meta'])) {
                $meta = json_decode((string) delonixpe_read($p['meta']), true);
                if (is_array($meta) && 'expired' !== delonixpe_cache_entry_state($meta, $state['stale_before'], $state['now'])) {
                    // Stale, a 404, or expiring before the next pass: PHP answers it.
                    if (!$this->server_may_serve($meta, $state['stale_before'], $state['now'])) { $this->ensure_nostatic($p); }
                    return;
                }
            } elseif (is_file($p['html']) && (int) delonixpe_mtime($p['html']) > $state['now'] - 3600) {
                // put() writes the body before its metadata; leave fresh bodies alone.
                return;
            } elseif (!is_file($p['html']) && is_file($p['nostatic']) && (int) delonixpe_mtime($p['nostatic']) > $state['now'] - 3600) {
                // put() creates the marker before the body.
                return;
            }
            // Invalidate in-flight renders before deleting.
            if (!delonixpe_atomic_write(delonixpe_control_dir() . '/epoch', bin2hex(random_bytes(16)))) { return; }
            $this->delete($id);
            $state['removed']++;
            });
        }
        foreach ($names as $name) {
            if (!preg_match('/\.tmp[a-f0-9.]+$/', $name)) { continue; }
            $orphan = $abs . '/' . $name;
            if (is_file($orphan) && !is_link($orphan) && (int) delonixpe_mtime($orphan) < $state['now'] - 3600) {
                delonixpe_unlink($orphan);
            }
        }
        // Fails harmlessly unless the directory is empty. Never the pages root.
        delonixpe_rmdir($abs);
        $state['last'] = $rel;
        return microtime(true) < $state['deadline'];
    }

    /** Remove renamed-away trees in time-bounded batches. Returns true when done. */
    public function purge_trash($budget_seconds = 10) {
        $deadline = microtime(true) + max(1, (int) $budget_seconds);
        foreach (glob($this->root . '/trash-*', GLOB_ONLYDIR) ?: array() as $trash) {
            if (!$this->recursive_delete($trash, $deadline)) {
                if (function_exists('wp_schedule_single_event') && function_exists('wp_next_scheduled') && !wp_next_scheduled('delonixpe_purge_trash')) {
                    wp_schedule_single_event(time() + 60, 'delonixpe_purge_trash');
                }
                return false;
            }
        }
        return true;
    }

    public function purge_assets() {
        $this->forget_dirs();
        $this->recursive_delete($this->assets);
        $this->ensure_dirs();
        // Every cached page links to files under assets/; keeping them would serve 404 CSS/JS.
        $this->purge_all();
    }

    /**
     * Wipe a directory under the plugin cache root only. Symlinks are unlinked
     * in place and never descended into, and every candidate path is re-checked
     * with realpath() against the resolved cache root — the same contract
     * uninstall.php uses so a purge cannot escape into upload_tmp_dir /sys temp.
     */
    private function recursive_delete($dir, $deadline = 0.0) {
        if ( is_link( $dir ) ) {
            delonixpe_unlink( $dir );
            return true;
        }
        if ( ! is_dir( $dir ) ) { return true; }

        $root_real = realpath( $this->root );
        $dir_real  = realpath( $dir );
        if ( ! $root_real || ! $dir_real ) { return true; }
        $root_prefix = $root_real . DIRECTORY_SEPARATOR;
        if ( $dir_real !== $root_real && 0 !== strpos( $dir_real, $root_prefix ) ) { return true; }

        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        $seen = 0;
        foreach ( $items as $item ) {
            if ( $deadline > 0 && 0 === ( ++$seen % 200 ) && microtime( true ) > $deadline ) { return false; }
            $path = $item->getPathname();
            // Unlink symlink nodes themselves; never rmdir/unlink through to the target.
            if ( $item->isLink() ) {
                delonixpe_unlink( $path );
                continue;
            }
            $item_real = realpath( $path );
            if ( ! $item_real || ( $item_real !== $root_real && 0 !== strpos( $item_real, $root_prefix ) ) ) {
                continue;
            }
            if ( $item->isDir() ) { delonixpe_rmdir( $path ); }
            else { delonixpe_unlink( $path ); }
        }

        $dir_real_after = realpath( $dir );
        if ( $dir_real_after && ( $dir_real_after === $root_real || 0 === strpos( $dir_real_after, $root_prefix ) ) ) {
            delonixpe_rmdir( $dir );
        }
        return true;
    }

    private function stats_log() {
        return $this->root . '/stats.log';
    }

    public function stats() {
        if ((int) delonixpe_bytes($this->stats_log()) > 262144) { $this->fold_stats(); }
        $stats = wp_parse_args(get_option('delonixpe_cache_stats', array()), array('hits'=>0,'misses'=>0,'writes'=>0,'bypasses'=>0,'stales'=>0));
        unset($stats['_fold_id']);
        $pending = $this->read_stats_log($this->stats_log());
        foreach ($pending as $name => $n) {
            $stats[$name] = (isset($stats[$name]) ? (int) $stats[$name] : 0) + $n;
        }
        return $stats;
    }

    /** Fold the append-only counter log into the option. Admin/cron only. */
    public function fold_stats($budget = 5) {
        $fh = delonixpe_control_open('stats-fold.lock');
        if (!$fh) { return; }
        if (!flock($fh, LOCK_EX | LOCK_NB)) { fclose($fh); return; }
        try {
            $log = $this->stats_log();
            $progress = get_option('delonixpe_stats_fold_progress', array());
            $id = isset($progress['id']) && preg_match('/^[a-f0-9]{32}$/', $progress['id']) ? $progress['id'] : '';
            $claimed = $log . '.fold-' . $id;
            if ($id === '' || !is_file($claimed)) {
                if (!is_file($log)) { return; }
                $id = bin2hex(random_bytes(16));
                $claimed = $log . '.fold-' . $id;
                $progress = array('offset' => 0, 'totals' => array(), 'id' => $id);
                // Persist the identity before renaming: a crash can resume this exact log.
                if (!update_option('delonixpe_stats_fold_progress', $progress, false) || !delonixpe_rename($log, $claimed)) { return; }
            }
            $input = delonixpe_open($claimed, 'r');
            if (!$input) { return; }
            fseek($input, (int) $progress['offset']);
            $deadline = microtime(true) + max(0.1, (float) $budget);
            while (microtime(true) < $deadline && ($line = fgets($input)) !== false) {
                foreach (explode(' ', trim($line)) as $pair) {
                    if (preg_match('/^([a-z]+)=(\d+)$/', $pair, $m)) {
                        $progress['totals'][$m[1]] = (isset($progress['totals'][$m[1]]) ? $progress['totals'][$m[1]] : 0) + (int) $m[2];
                    }
                }
            }
            $progress['offset'] = ftell($input);
            $done = feof($input);
            fclose($input);
            update_option('delonixpe_stats_fold_progress', $progress, false);
            if (!$done) { return; }
            $stats = (array) get_option('delonixpe_cache_stats', array());
            if (!isset($stats['_fold_id']) || $stats['_fold_id'] !== $progress['id']) {
                foreach ($progress['totals'] as $name => $n) { $stats[$name] = (isset($stats[$name]) ? (int) $stats[$name] : 0) + $n; }
                $stats['_fold_id'] = $progress['id'];
                if (!update_option('delonixpe_cache_stats', $stats, false)) { return; }
            }
            delonixpe_unlink($claimed);
            delete_option('delonixpe_stats_fold_progress');
        } finally { flock($fh, LOCK_UN); fclose($fh); }
    }

    private function read_stats_log($file) {
        $totals = array();
        if (!is_file($file)) { return $totals; }
        $handle = delonixpe_open($file, 'r');
        if (!$handle) { return $totals; }
        while (($line = fgets($handle)) !== false) {
            foreach (explode(' ', trim($line)) as $pair) {
                if (!preg_match('/^([a-z]+)=(\d+)$/', $pair, $m)) { continue; }
                $totals[$m[1]] = (isset($totals[$m[1]]) ? $totals[$m[1]] : 0) + (int) $m[2];
            }
        }
        fclose($handle);
        return $totals;
    }

    public function bump($key) {
        if (!isset($this->pending_stats[$key])) { $this->pending_stats[$key] = 0; }
        $this->pending_stats[$key]++;
        if ($this->stats_flush_registered) { return; }
        $this->stats_flush_registered = true;
        register_shutdown_function(array($this, 'flush_pending_stats'));
        if (function_exists('add_action')) {
            add_action('shutdown', array($this, 'flush_pending_stats'), PHP_INT_MAX);
        }
    }

    /**
     * Uncached requests are exactly the ones under load (bots, logged-in users,
     * misses), and each one used to end with an UPDATE on wp_options -- a row lock
     * every concurrent request contended for. Counters now go to an append-only
     * file, one short write per request, and are folded into the option off the
     * request path.
     */
    public function flush_pending_stats() {
        if (!$this->pending_stats) { return; }
        $pairs = array();
        foreach ($this->pending_stats as $name => $n) {
            $name = preg_replace('/[^a-z]/', '', strtolower((string) $name));
            if ($name !== '' && (int) $n > 0) { $pairs[] = $name . '=' . (int) $n; }
        }
        $this->pending_stats = array();
        if (!$pairs) { return; }
        if (!is_dir($this->root) && !wp_mkdir_p($this->root)) { return; }
        delonixpe_put($this->stats_log(), implode(' ', $pairs) . "\n", FILE_APPEND | LOCK_EX);
    }

    /**
     * Rolling history of what removed cached pages and from where, so "why does
     * the home page keep going cold" has an answer. Kept beside the locks, out of
     * the public tree; the newest 100 entries.
     */
    public function log_purge($scope, $reason) {
        $file = $this->locks . '/purge-log.json';
        $rows = is_file($file) ? json_decode((string) delonixpe_read($file), true) : array();
        $rows = is_array($rows) ? $rows : array();
        array_unshift($rows, array(
            'scope'  => substr(sanitize_text_field((string) $scope), 0, 120),
            'reason' => substr(sanitize_text_field((string) $reason), 0, 300),
            'source' => self::request_source(),
            'time'   => time(),
        ));
        return delonixpe_atomic_write($file, wp_json_encode(array_slice($rows, 0, 100)));
    }

    public function purge_log($limit = 50) {
        $file = $this->locks . '/purge-log.json';
        $rows = is_file($file) ? json_decode((string) delonixpe_read($file), true) : array();
        return array_slice(is_array($rows) ? $rows : array(), 0, max(1, (int) $limit));
    }

    /** The hook running and the method that asked for a site-wide purge, for the log. */
    private static function caller() {
        $frames = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 4); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- names the caller of a site-wide purge in the purge log shown to administrators.
        $from = isset($frames[2]) ? (isset($frames[2]['class']) ? $frames[2]['class'] . '::' : '') . $frames[2]['function'] : '';
        $hook = function_exists('current_filter') ? (string) current_filter() : '';
        return trim(($hook !== '' ? 'via ' . $hook . ' ' : '') . ($from !== '' ? '(' . $from . ')' : ''));
    }

    /** Where the current request came from: cron, admin screen, AJAX action, REST route, CLI or a front-end URL. */
    public static function request_source() {
        if (defined('WP_CLI') && WP_CLI) { return 'cli'; }
        if (function_exists('wp_doing_cron') && wp_doing_cron()) { return 'cron'; }
        // phpcs:disable WordPress.Security.NonceVerification.Recommended,WordPress.Security.NonceVerification.Missing -- read only to label the log entry.
        if (function_exists('wp_doing_ajax') && wp_doing_ajax()) {
            $action = isset($_REQUEST['action']) ? sanitize_key(wp_unslash($_REQUEST['action'])) : '';
            return 'ajax' . ($action !== '' ? ':' . $action : '');
        }
        // phpcs:enable
        $uri = (string) wp_parse_url(delonixpe_request_uri(''), PHP_URL_PATH);
        if (defined('REST_REQUEST') && REST_REQUEST) { return 'rest:' . substr($uri, 0, 80); }
        if (function_exists('is_admin') && is_admin()) { return 'admin:' . substr(basename($uri), 0, 60); }
        $user = function_exists('get_current_user_id') ? (int) get_current_user_id() : 0;
        return 'front:' . substr($uri, 0, 80) . ($user ? ' (user ' . $user . ')' : '');
    }

    public function record_diagnostic($path, $status, $reason, $context = array()) {
        $path = delonixpe_normalize_path($path ?: '/');
        $status = strtoupper(preg_replace('/[^A-Z_-]/i', '', (string) $status));
        $reason = sanitize_text_field((string) $reason);
        $url = isset($context['url']) ? esc_url_raw($context['url']) : '';
        $row = array(
            'path' => $path,
            'url' => $url,
            'device' => isset($context['device']) ? sanitize_key($context['device']) : delonixpe_current_device_bucket(),
            'status' => $status ?: 'INFO',
            'reason' => $reason ?: 'unspecified',
            'time' => time(),
        );
        $key = hash('sha256', $path . '|' . $row['device']);
        $file = $this->diagnostics . '/' . $key . '.json';
        if (is_file($file)) {
            $prev = json_decode((string) delonixpe_read($file), true);
            if (is_array($prev)
                && (string) delonixpe_array_get($prev, 'status', '') === $row['status']
                && (string) delonixpe_array_get($prev, 'reason', '') === $row['reason']
            ) {
                return true;
            }
        }
        return delonixpe_atomic_write($file, wp_json_encode($row));
    }

    private function diagnostic_rows($limit = 100) {
        if (!is_dir($this->diagnostics)) { return array(); }
        $rows = array();
        foreach (glob($this->diagnostics . '/*.json') ?: array() as $file) {
            $row = json_decode((string) delonixpe_read($file), true);
            if (!is_array($row)) { continue; }
            $rows[] = array(
                'path' => (string) delonixpe_array_get($row, 'path', '/'),
                'url' => (string) delonixpe_array_get($row, 'url', ''),
                'device' => (string) delonixpe_array_get($row, 'device', 'unknown'),
                'status' => (string) delonixpe_array_get($row, 'status', 'INFO'),
                'reason' => (string) delonixpe_array_get($row, 'reason', 'unspecified'),
                'time' => (int) delonixpe_array_get($row, 'time', 0),
            );
        }
        usort($rows, function($a,$b){ return $b['time'] <=> $a['time']; });
        return array_slice($rows, 0, min(max((int)$limit,1),250));
    }

    public function report($limit = 250) {
        // A limit of 0 returns the complete index. This is used by the paginated
        // admin cache table; the default remains intentionally bounded.
        $limit = (int) $limit;
        if ($limit < 0) { $limit = 250; }
        $rows = array();
        $summary = array('total'=>0, 'fresh'=>0, 'stale'=>0, 'expired'=>0, 'bytes'=>0, 'gzip'=>0, 'brotli'=>0);
        if (!is_dir($this->pages)) { return array('rows'=>$rows, 'summary'=>$summary, 'diagnostics'=>$this->diagnostic_rows()); }
        $files = array();
        $pages_len = strlen($this->pages) + 1;
        // RecursiveDirectoryIterator does not descend into symlinked directories.
        try {
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->pages, FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $item) {
                if ($item->isLink() || !$item->isFile() || substr($item->getFilename(), -5) !== '.json') { continue; }
                $files[] = str_replace('\\', '/', $item->getPathname());
            }
        } catch (Exception $e) {
            // An unreadable directory ends the listing; what was found is still shown.
        }
        $stale_before = function_exists('get_option') ? (int) get_option('delonixpe_cache_stale_before', 0) : 0;
        $now = time();
        foreach ($files as $meta_file) {
            $key = substr($meta_file, $pages_len, -5);
            if (!delonixpe_cache_id_is_valid($key)) { continue; }
            $meta = json_decode((string) delonixpe_read($meta_file), true);
            if (!is_array($meta)) { continue; }
            $paths = $this->paths($key);
            if (!$paths || !is_file($paths['html'])) { continue; }
            $expires = (int) delonixpe_array_get($meta, 'expires', 0);
            $stale_until = (int) delonixpe_array_get($meta, 'stale_until', $expires);
            $status = delonixpe_cache_entry_state($meta, $stale_before, $now);
            $bytes = (int) delonixpe_array_get($meta, 'bytes', delonixpe_bytes($paths['html']));
            $summary['total']++;
            $summary[$status]++;
            $summary['bytes'] += $bytes;
            if (is_file($paths['gz'])) { $summary['gzip']++; }
            if (is_file($paths['br'])) { $summary['brotli']++; }
            $rows[] = array(
                'key' => $key,
                'url' => (string) delonixpe_array_get($meta, 'url', ''),
                'path' => (string) delonixpe_array_get($meta, 'path', ''),
                'device' => (string) delonixpe_array_get($meta, 'device', 'unknown'),
                'created' => (int) delonixpe_array_get($meta, 'created', 0),
                'expires' => $expires,
                'stale_until' => $stale_until,
                'ttl' => (int) delonixpe_array_get($meta, 'ttl', max(0, $expires - (int) delonixpe_array_get($meta, 'created', 0))),
                'ttl_class' => (string) delonixpe_array_get($meta, 'ttl_class', ''),
                'ttl_reason' => (string) delonixpe_array_get($meta, 'ttl_reason', ''),
                'bytes' => $bytes,
                'status' => $status,
                'gzip' => is_file($paths['gz']),
                'brotli' => is_file($paths['br']),
                'tags' => (array) delonixpe_array_get($meta, 'tags', array()),
            );
        }
        usort($rows, function($a, $b){ return $b['created'] <=> $a['created']; });
        if ($limit > 0 && count($rows) > $limit) { $rows = array_slice($rows, 0, $limit); }
        return array('rows'=>$rows, 'summary'=>$summary, 'diagnostics'=>$this->diagnostic_rows());
    }
}
