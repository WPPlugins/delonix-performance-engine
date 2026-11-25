<?php
if (!defined('ABSPATH')) { exit; }

class DELONIXPE_Cache_Key {
    public static function build($settings = null) {
        $settings = is_array($settings) ? $settings : DELONIXPE_Settings::all();
        $method = delonixpe_request_method();
        if (!in_array($method, array('GET', 'HEAD'), true)) { return false; }
        if (self::security_bypass_reason($settings) !== '') { return false; }

        $host = delonixpe_request_host();
        if ( ! self::host_allowed( $host ) ) { return false; }
        $https = is_ssl() ? 'https' : 'http';
        $uri = delonixpe_request_uri();
        $parts = wp_parse_url($uri);
        // Same rule as early-cache.php: never map an unparsable or "//host/..." URI to "/".
        if (!is_array($parts) || !isset($parts['path']) || isset($parts['host']) || isset($parts['scheme'])) { return false; }
        $path = delonixpe_normalize_path($parts['path']);

        if (delonixpe_url_matches_any($path, isset($parts['query']) ? (string) $parts['query'] : '', self::bypass_patterns($settings))) { return false; }

        $query = array();
        if (!empty($parts['query'])) { parse_str($parts['query'], $query); }
        $normalized = self::normalize_query($query, $settings);
        if ($normalized === false) { return false; }

        $vary_names = (array) delonixpe_array_get( $settings, 'vary_cookie_names', array() );
        $vary = delonixpe_cache_vary( delonixpe_vary_cookies( $vary_names ), $vary_names, delonixpe_current_device_bucket() );

        return self::entry_id($https, $host, $path, $normalized, $vary);
    }

    /**
     * Key for a URL as an anonymous visitor on $device would request it, without
     * reading the current request. Lets the warmer skip pages that are already
     * cached instead of rendering them again.
     *
     * @return string|false
     */
    public static function build_for($url, $device, $settings = null) {
        $settings = is_array($settings) ? $settings : DELONIXPE_Settings::all();
        $parts = wp_parse_url((string) $url);
        if (!is_array($parts) || empty($parts['host'])) { return false; }
        $path = delonixpe_normalize_path(isset($parts['path']) ? $parts['path'] : '/');
        if (delonixpe_url_matches_any($path, isset($parts['query']) ? (string) $parts['query'] : '', self::bypass_patterns($settings))) { return false; }
        $query = array();
        if (!empty($parts['query'])) { parse_str($parts['query'], $query); }
        $normalized = self::normalize_query($query, $settings);
        if ($normalized === false) { return false; }
        $scheme = isset($parts['scheme']) && strtolower($parts['scheme']) === 'https' ? 'https' : 'http';
        $device = in_array($device, array('desktop', 'tablet', 'mobile'), true) ? $device : 'desktop';
        $host = strtolower((string) $parts['host']);
        if (!self::host_allowed($host)) { return false; }
        return self::entry_id($scheme, $host, $path, $normalized, array('device' => $device));
    }

    /**
     * The entry id: delonixpe_cache_entry_id() is the one function early-cache.php
     * uses too, so both sides always agree on the file.
     *
     * @return string|false
     */
    private static function entry_id($scheme, $host, $path, $query, $vary) {
        return delonixpe_cache_entry_id($scheme, $host, $path, $query, $vary);
    }

    /** False when the site has a host list and $host is not on it. */
    public static function host_allowed($host) {
        $allowed = self::allowed_hosts();
        return !$allowed || in_array(strtolower((string) $host), $allowed, true);
    }

    /**
     * Hosts the page cache may store and serve. Any other Host header would
     * otherwise create its own cache directory tree. The early cache gets the same
     * list through its config file.
     *
     * @return string[]
     */
    public static function allowed_hosts() {
        $urls = array();
        if (function_exists('home_url')) { $urls[] = home_url('/'); }
        if (function_exists('site_url')) { $urls[] = site_url('/'); }
        // Domain-per-language setups answer on more than one host.
        $wpml = function_exists('get_option') ? get_option('icl_sitepress_settings') : false;
        if (is_array($wpml) && 2 === (int) delonixpe_array_get($wpml, 'language_negotiation_type', 0)) {
            foreach ((array) delonixpe_array_get($wpml, 'language_domains', array()) as $domain) { $urls[] = (string) $domain; }
        }
        $pll = function_exists('get_option') ? get_option('polylang') : false;
        if (is_array($pll) && 3 === (int) delonixpe_array_get($pll, 'force_lang', 0)) {
            foreach ((array) delonixpe_array_get($pll, 'domains', array()) as $domain) { $urls[] = (string) $domain; }
        }
        $hosts = array();
        foreach ($urls as $url) {
            $url = trim((string) $url);
            if ($url === '') { continue; }
            $host = wp_parse_url(false === strpos($url, '://') ? 'http://' . $url : $url, PHP_URL_HOST);
            if ($host) { $hosts[] = strtolower((string) $host); }
        }
        $hosts = function_exists('apply_filters') ? apply_filters('delonixpe_cache_allowed_hosts', $hosts) : $hosts;
        $clean = array();
        foreach ((array) $hosts as $host) {
            $host = strtolower(trim((string) $host));
            if (delonixpe_cache_host_valid($host)) { $clean[$host] = true; }
        }
        return array_keys($clean);
    }

    public static function security_bypass_reason($settings = null) {
        $settings = is_array($settings) ? $settings : DELONIXPE_Settings::all();
        // With the gate the puzzle has already judged this request before WordPress
        // got here; the coarse bypass would only stop accepted visitors being cached.
        if (!DELONIXPE_Compat::security_guard_active() || DELONIXPE_Compat::sbp_gate_supported()) { return ''; }

        $uri = delonixpe_request_uri();
        $parts = wp_parse_url($uri);
        $query = array();
        if (is_array($parts) && !empty($parts['query'])) { parse_str($parts['query'], $query); }
        $bypass_keys = array_flip(DELONIXPE_Compat::security_bypass_query_keys($settings));
        foreach (array_keys($query) as $key) {
            $normalized = strtolower((string) $key);
            if (isset($bypass_keys[$normalized])) { return 'security-query:' . $normalized; }
        }

        $ua = strtolower(delonixpe_request_user_agent());
        if ($ua === '') { return 'security-empty-user-agent'; }
        foreach (DELONIXPE_Compat::security_bypass_user_agents() as $needle) {
            $needle = strtolower((string) $needle);
            if ($needle !== '' && strpos($ua, $needle) !== false) {
                return 'security-user-agent:' . preg_replace('/[^a-z0-9_-]+/', '-', trim($needle, '/'));
            }
        }
        return '';
    }

    public static function normalize_query($query, $settings) {
        if (!$query) { return array(); }
        $allowed = array_flip((array) $settings['allowed_query_keys']);
        $ignored = (array) $settings['ignored_query_prefixes'];
        $result = array();

        foreach ($query as $key => $value) {
            $key = (string) $key;
            $ignore = false;
            foreach ($ignored as $prefix) {
                if ($prefix !== '' && stripos($key, $prefix) === 0) { $ignore = true; break; }
            }
            if ($ignore) { continue; }
            if (empty($settings['cache_query_strings']) && !isset($allowed[$key])) { return false; }
            $result[$key] = $value;
        }
        ksort($result);
        return $result;
    }

    /** Automatic exclusions plus the administrator's list; the same list the early cache gets. */
    public static function bypass_patterns($settings) {
        if (class_exists('DELONIXPE_Exclusions')) { return DELONIXPE_Exclusions::patterns($settings); }
        return (array) delonixpe_array_get($settings, 'bypass_paths', array());
    }

    /** A User-Agent the administrator never wants cached; '' when none matches. */
    public static function bypass_user_agent_reason($settings = null) {
        $settings = is_array($settings) ? $settings : DELONIXPE_Settings::all();
        $ua = strtolower(delonixpe_request_user_agent());
        foreach ((array) delonixpe_array_get($settings, 'bypass_user_agents', array()) as $needle) {
            $needle = strtolower(trim((string) $needle));
            if ($needle !== '' && $ua !== '' && false !== strpos($ua, $needle)) { return 'user-agent-rule'; }
        }
        return '';
    }

    public static function bypass_cookie_reason($settings = null) {
        $settings = is_array($settings) ? $settings : DELONIXPE_Settings::all();
        $exclusions = class_exists('DELONIXPE_Exclusions');
        $sensitive = $exclusions ? DELONIXPE_Exclusions::cookies($settings) : array(
            'wordpress_logged_in_', 'wordpress_sec_', 'wp-postpass_', 'comment_author_',
            'woocommerce_items_in_cart', 'woocommerce_cart_hash', 'wp_woocommerce_session_',
            'woocommerce_recently_viewed', 'edd_items_in_cart', 'PHPSESSID'
        );
        $allowed = $exclusions ? DELONIXPE_Exclusions::allowed_cookie_prefixes($settings) : (array) delonixpe_array_get($settings, 'allowed_cookie_prefixes', array());
        $vary = (array) delonixpe_array_get($settings, 'vary_cookie_names', array());
        foreach ( delonixpe_cookie_names() as $name ) {
            if ( false !== strpos( $name, 'wp-wpml_current_language' ) || 'pll_language' === $name || in_array( $name, $vary, true ) ) { continue; }
            foreach ($sensitive as $prefix) {
                if (strpos($name, $prefix) === 0) { return 'incoming-sensitive-cookie:' . $name; }
            }
            $known = false;
            foreach ($allowed as $prefix) { if ($prefix !== '' && strpos($name, $prefix) === 0) { $known = true; break; } }
            if (!$known && !empty($settings['bypass_unknown_cookies'])) { return 'incoming-unknown-cookie:' . $name; }
        }
        return '';
    }

}
