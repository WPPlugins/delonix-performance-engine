<?php
/** Standalone early full-page cache. No WordPress functions are used here. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
if ( ! defined( 'WP_CONTENT_DIR' ) ) { return; }
// phpcs:disable WordPress.WP.AlternativeFunctions -- runs before WordPress is loaded.
require_once __DIR__ . '/helpers.php';
// Included once by advanced-cache.php; a second include must not redeclare or serve twice.
if ( defined( 'DELONIXPE_EARLY_CACHE_CHECKED' ) ) { return; }
define('DELONIXPE_EARLY_CACHE_CHECKED', true);

// Declared conditionally: a top-level function is bound when the file is compiled.
if ( ! function_exists( 'delonixpe_early_cache_serve' ) ) {
    /** Answers the request from the page cache and exits, or returns to let WordPress load. */
    function delonixpe_early_cache_serve() {
        $config_file = WP_CONTENT_DIR . '/cache/delonix-performance/config.php';
        if ( ! is_file( $config_file ) ) { return; }
        $config = include $config_file;
        if ( ! is_array( $config ) || empty( $config['enabled'] ) ) { return; }
        define( 'DELONIXPE_EARLY_CDN_EDGE_MODE', ! empty( $config['cdn_edge_mode'] ) );
        define( 'DELONIXPE_EARLY_DEBUG_HEADERS', ! empty( $config['debug_headers'] ) );

        $method = delonixpe_request_method();
        if ($method !== 'GET' && $method !== 'HEAD') { return; }

        $uri = delonixpe_request_uri();
        $parts = parse_url($uri);
        // An unparsable URI, or one parse_url() reads as "//host/..." (network-path
        // reference), must not fall back to "/" and be answered with the home page.
        if (!is_array($parts) || !isset($parts['path']) || isset($parts['host']) || isset($parts['scheme'])) { return; }
        $path =isset($parts['path']) ? '/' . ltrim(preg_replace('#/+#','/',$parts['path']), '/') : '/';
        if (delonixpe_url_matches_any($path, isset($parts['query']) ? (string) $parts['query'] : '', (array) $config['bypass_paths'])) { return; }

        $early_ua = strtolower(delonixpe_request_user_agent());
        foreach ((array) (isset($config['bypass_user_agents']) ? $config['bypass_user_agents'] : array()) as $needle) {
            $needle = strtolower(trim((string) $needle));
            if ($needle !== '' && $early_ua !== '' && strpos($early_ua, $needle) !== false) { return; }
        }

        $cookie_prefixes = !empty($config['bypass_cookies']) ? (array) $config['bypass_cookies'] : array('wordpress_logged_in_','wordpress_sec_','wp-postpass_','comment_author_','woocommerce_items_in_cart','woocommerce_cart_hash','wp_woocommerce_session_','woocommerce_recently_viewed','edd_items_in_cart','PHPSESSID');
        $allowed_cookie_prefixes = isset($config['allowed_cookie_prefixes']) ? (array)$config['allowed_cookie_prefixes'] : array();
        $vary_cookie_names = isset($config['vary_cookie_names']) ? (array)$config['vary_cookie_names'] : array();
        foreach (delonixpe_cookie_names() as $name) {
            if (strpos($name,'wp-wpml_current_language')!==false || $name==='pll_language' || in_array($name,$vary_cookie_names,true)) { continue; }
            foreach ($cookie_prefixes as $prefix) { if ($prefix !== '' && strpos($name, $prefix) === 0) { return; } }
            $known=false; foreach ($allowed_cookie_prefixes as $prefix) { if ($prefix!=='' && strpos($name,$prefix)===0) { $known=true; break; } }
            if (!$known && !empty($config['bypass_unknown_cookies'])) { return; }
        }

        $query = array(); if (!empty($parts['query'])) { parse_str($parts['query'], $query); }

        // Security-plugin compatibility guard. These requests must reach WordPress so an anti-bot
        // plugin can validate them before any full-page cache object is served.
        // With the Delonix gate the puzzle itself judges these requests (below), so the
        // coarse User-Agent/query bypass is only used for older puzzle builds.
        if (!empty($config['security_guard_enabled']) && empty($config['sbp_gate'])) {
            $bypass_query_keys = array();
            foreach ((array)(isset($config['security_bypass_query_keys']) ? $config['security_bypass_query_keys'] : array()) as $key_name) {
                $key_name = strtolower(trim((string)$key_name));
                if ($key_name !== '') { $bypass_query_keys[$key_name] = true; }
            }
            foreach (array_keys($query) as $query_key) {
                if (isset($bypass_query_keys[strtolower((string)$query_key)])) { return; }
            }

            $ua = strtolower(delonixpe_request_user_agent());
            if ($ua === '' && !empty($config['security_bypass_empty_user_agent'])) { return; }
            foreach ((array)(isset($config['security_bypass_user_agents']) ? $config['security_bypass_user_agents'] : array()) as $needle) {
                $needle = strtolower(trim((string)$needle));
                if ($needle !== '' && strpos($ua, $needle) !== false) { return; }
            }
        }

        $allowed = array_flip((array)$config['allowed_query_keys']);
        $normalized = array();
        foreach ($query as $k=>$v) {
            $ignore=false;
            foreach ((array)$config['ignored_query_prefixes'] as $prefix) { if ($prefix !== '' && stripos($k,$prefix)===0) { $ignore=true; break; } }
            if ($ignore) continue;
            if (empty($config['cache_query_strings']) && !isset($allowed[$k])) { return; }
            $normalized[$k]=$v;
        }
        ksort($normalized);

        $host = delonixpe_request_host();
        // A Host header the site does not answer on is neither cached nor served, so it
        // cannot create cache directories of its own.
        $allowed_hosts = isset($config['allowed_hosts']) ? (array) $config['allowed_hosts'] : array();
        if ($allowed_hosts && !in_array($host, $allowed_hosts, true)) { return; }
        $scheme = !in_array(strtolower(delonixpe_server_text('HTTPS')), array('', '0', 'off'), true) || 443 === (int) delonixpe_server_text('SERVER_PORT') ? 'https' : 'http';
        $vary = delonixpe_cache_vary(delonixpe_vary_cookies($vary_cookie_names), $vary_cookie_names, delonixpe_current_device_bucket());
        // The same function DELONIXPE_Cache_Key uses, so both always pick the same file.
        $key = delonixpe_cache_entry_id($scheme, $host, $path, $normalized, $vary);
        if ($key === false) { return; }
        $entry = delonixpe_cache_entry_base($config['pages_dir'], $key);
        if ($entry === false) { return; }
        $html = $entry . '.html'; $meta_file = $entry . '.json';
        $snapshot = delonixpe_cache_snapshot($entry);
        if (!$snapshot) {
            $lock = rtrim($config['locks_dir'], '/') . '/' . sha1($key) . '.lock';
            if (delonixpe_claim_regen_lock($lock)) { define('DELONIXPE_REGEN_LOCK', $lock); }
            return;
        }
        $meta = $snapshot['meta'];
        $now=time();
        $stale_before = isset($config['stale_before']) ? (int) $config['stale_before'] : 0;
        $state = delonixpe_cache_entry_state($meta, $stale_before, $now);
        if ($state === 'expired') {
            $lock = rtrim($config['locks_dir'], '/') . '/' . sha1($key) . '.lock';
            if (delonixpe_claim_regen_lock($lock)) { define('DELONIXPE_REGEN_LOCK', $lock); }
            return;
        }
        $fresh = $state === 'fresh';
        $meta = delonixpe_effective_meta($meta, $state, $stale_before, $now);

        // Bot-puzzle gate: only visitors the puzzle already accepted are answered here.
        // Everyone else goes to WordPress so the puzzle runs; the same file is then served
        // right after it, without rendering the theme.
        if (!empty($config['sbp_gate']) && !delonixpe_sbp_gate_allows($config['sbp_gate'])) {
            define('DELONIXPE_EARLY_GATE_DEFERRED', $key);
            return;
        }

        if (!$fresh) {
            if (delonixpe_server_text('HTTP_X_DELONIXPE_WARMUP') !== '') {
                $lock = rtrim($config['locks_dir'], '/') . '/' . sha1($key) . '.lock';
                if (delonixpe_claim_regen_lock($lock, $now)) {
                    define('DELONIXPE_REGEN_LOCK', $lock);
                    return; // Background warmer regenerates the stale entry.
                }
            } else {
                $revalidate_url = !empty($meta['url']) ? (string) $meta['url'] : ($scheme . '://' . $host . $path);
                $revalidate_device = !empty($meta['device']) ? (string) $meta['device'] : delonixpe_current_device_bucket();
                delonixpe_enqueue_revalidate($key, $revalidate_url, $revalidate_device);
            }
        }

        // A cached 404 keeps its status: serving it as 200 would tell crawlers the
        // missing URL exists, and indexing soft 404s is exactly what this must not cause.
        $status = isset($meta['status']) ? (int) $meta['status'] : 200;
        $encoding = isset($snapshot['encoding']) ? (string) $snapshot['encoding'] : '';
        if (!headers_sent()) {
            if ($status !== 200) { http_response_code($status); }
            header('Content-Type: text/html; charset=UTF-8');
            delonixpe_send_page_cache_validators($meta, $fresh ? 'HIT-EARLY' : 'STALE', $now, $encoding);
            if ($status === 200 && delonixpe_if_none_match(delonixpe_representation_etag($meta, $encoding))) {
                http_response_code(304);
                exit;
            }
            if ($encoding !== '') { header('Content-Encoding: ' . $encoding); }
        }
        if ($method === 'GET') { echo $snapshot['body']; } // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the complete HTML document WordPress rendered; escaping it would break the page.
        exit;
    }
}

delonixpe_early_cache_serve();
