<?php
if (!defined('ABSPATH')) { exit; }

/**
 * Where preload URLs come from: the site's XML sitemaps and the links on its
 * home page. Everything fetched is this site's own; a sitemap or link that
 * points elsewhere is dropped before it can reach the queue.
 */
class DELONIXPE_Preload_Sources {
    /** Child sitemaps followed from one index. */
    const MAX_CHILD_SITEMAPS = 60;

    /** Largest sitemap body read, in bytes. */
    const MAX_BODY = 10485760;

    const MAX_HOME_LINKS = 500;

    /** Sitemap index URLs to try, most specific first. */
    public static function sitemap_candidates() {
        $list = array();
        if (defined('RANK_MATH_VERSION') || class_exists('RankMath', false)) { $list[] = home_url('/sitemap_index.xml'); }
        if (defined('WPSEO_VERSION')) { $list[] = home_url('/sitemap_index.xml'); }
        $list[] = function_exists('get_sitemap_url') ? (string) get_sitemap_url('index') : home_url('/wp-sitemap.xml');
        $list = apply_filters('delonixpe_preload_sitemaps', $list);
        $out  = array();
        foreach ((array) $list as $url) {
            $url = (string) $url;
            if ($url !== '' && delonixpe_url_path_on_site($url) !== null && !in_array($url, $out, true)) { $out[] = $url; }
        }
        return $out;
    }

    /** Body of an on-site URL, or null on any failure. */
    public static function fetch($url, $deadline = 0) {
        if ($deadline && microtime(true) + 1 >= $deadline) { return null; }
        if (delonixpe_url_path_on_site($url) === null) { return null; }
        $response = wp_remote_get($url, array(
            'timeout'             => $deadline ? max(1, min(10, (int) floor($deadline - microtime(true)))) : 10,
            'redirection'         => 0,
            'user-agent'          => 'Delonix-Preload',
            'sslverify'           => (bool) apply_filters('delonixpe_preload_sslverify', apply_filters('https_local_ssl_verify', false)), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core/WPML filter, not ours.
            'limit_response_size' => self::MAX_BODY,
        ));
        if (is_wp_error($response) || !is_array($response)) { return null; }
        $code = isset($response['response']['code']) ? (int) $response['response']['code'] : 0;
        if ($code < 200 || $code >= 300) { return null; }
        return isset($response['body']) ? (string) $response['body'] : '';
    }

    /**
     * Parse one sitemap document.
     *
     * @return array{type:string,locs:string[]} type is 'index', 'urlset' or '' when unusable.
     */
    public static function parse_sitemap($xml) {
        $empty = array('type' => '', 'locs' => array());
        $xml   = (string) $xml;
        if ($xml === '' || !class_exists('SimpleXMLElement')) { return $empty; }
        // A sitemap never needs a DTD. Refusing one outright means no entity can be declared, let alone expanded.
        if (preg_match('/<!(DOCTYPE|ENTITY)/i', $xml)) { return $empty; }
        $previous = libxml_use_internal_errors(true);
        try {
            $doc = simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NONET);
        } catch (Exception $e) {
            $doc = false;
        }
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (!$doc instanceof SimpleXMLElement) { return $empty; }
        $root = $doc->getName();
        if ($root === 'sitemapindex') { $type = 'index'; $item = 'sitemap'; }
        elseif ($root === 'urlset') { $type = 'urlset'; $item = 'url'; }
        else { return $empty; }
        $locs = array();
        foreach ($doc->{$item} as $node) {
            $loc = trim((string) $node->loc);
            if ($loc !== '') { $locs[] = $loc; }
        }
        return array('type' => $type, 'locs' => $locs);
    }

    /**
     * Page URLs from the first sitemap that yields any, following an index one
     * level deep, up to the URL cap.
     *
     * @return string[]
     */
    public static function sitemap_urls($deadline = 0) {
        $cap = max(1, (int) apply_filters('delonixpe_preload_max_urls', 5000));
        foreach (self::sitemap_candidates() as $sitemap) {
            $urls = self::collect($sitemap, $cap, $deadline);
            if ($urls) { return $urls; }
        }
        return array();
    }

    private static function collect($sitemap, $cap, $deadline) {
        $body = self::fetch($sitemap, $deadline);
        if ($body === null) { return array(); }
        $root = self::parse_sitemap($body);
        $out  = array();
        $take = static function ($locs) use (&$out, $cap) {
            foreach ($locs as $url) {
                if (count($out) >= $cap) { return; }
                if (delonixpe_url_path_on_site($url) !== null) { $out[$url] = $url; }
            }
        };
        if ($root['type'] === 'urlset') {
            $take($root['locs']);
        } elseif ($root['type'] === 'index') {
            $followed = 0;
            foreach ($root['locs'] as $child) {
                if ($followed >= self::MAX_CHILD_SITEMAPS || count($out) >= $cap) { break; }
                if ($deadline && microtime(true) >= $deadline) { break; }
                $child_body = self::fetch($child, $deadline);
                $followed++;
                if ($child_body === null) { continue; }
                $parsed = self::parse_sitemap($child_body);
                if ($parsed['type'] === 'urlset') { $take($parsed['locs']); }
            }
        }
        return array_values($out);
    }

    /**
     * Same-site page links in $html worth warming. Admin, login, feeds, REST,
     * files, and query-string URLs are skipped; a query string is kept only when
     * every key in it is one the cache allows.
     *
     * @return string[]
     */
    public static function home_links($html, $allowed_query_keys = null) {
        if ($allowed_query_keys === null) { $allowed_query_keys = (array) DELONIXPE_Settings::get('allowed_query_keys', array()); }
        $allowed = array_flip((array) $allowed_query_keys);
        $home    = wp_parse_url(home_url('/'));
        $scheme  = isset($home['scheme']) ? $home['scheme'] : 'https';
        if (!preg_match_all('/<a\s[^>]*?\bhref\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/i', (string) $html, $m, PREG_SET_ORDER)) { return array(); }
        $out = array();
        foreach ($m as $match) {
            $href = trim(html_entity_decode(isset($match[2]) && $match[2] !== '' ? $match[2] : $match[1], ENT_QUOTES, 'UTF-8'));
            if ($href === '' || $href[0] === '#') { continue; }
            if (strpos($href, '//') === 0) { $href = $scheme . ':' . $href; }
            elseif ($href[0] === '/') { $href = rtrim(home_url('/'), '/') . $href; }
            elseif (!preg_match('#^https?://#i', $href)) { continue; }
            $href = preg_replace('/#.*$/', '', $href);
            $parts = wp_parse_url($href);
            if (!is_array($parts) || delonixpe_url_path_on_site($href) === null) { continue; }
            $path = delonixpe_normalize_path(isset($parts['path']) ? $parts['path'] : '/');
            if (preg_match('#/(wp-admin|wp-login\.php|wp-json|wp-content|wp-includes|xmlrpc\.php)(/|$)#i', $path)) { continue; }
            if (preg_match('#/(feed|comments/feed)(/|$)#i', $path) || preg_match('#\.(xml|rss|atom|txt)$#i', $path)) { continue; }
            if (preg_match('#\.(?!html?$|php$)[a-z0-9]{2,5}$#i', $path)) { continue; }
            $query = isset($parts['query']) ? (string) $parts['query'] : '';
            if ($query !== '') {
                parse_str($query, $args);
                $ok = true;
                foreach (array_keys($args) as $key) {
                    if (!isset($allowed[(string) $key])) { $ok = false; break; }
                }
                if (!$ok) { continue; }
            }
            $url = $href;
            $out[$url] = $url;
            if (count($out) >= self::MAX_HOME_LINKS) { break; }
        }
        return array_values($out);
    }

    /** Links found on this site's home page; empty on any fetch failure. */
    public static function home_page_links() {
        $body = self::fetch(home_url('/'));
        return $body === null ? array() : self::home_links($body);
    }
}
