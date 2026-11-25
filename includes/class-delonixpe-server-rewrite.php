<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}
// phpcs:disable WordPress.WP.AlternativeFunctions -- .htaccess and cache marker files are written directly for atomic renames.

/**
 * Optional: let Apache/LiteSpeed answer cached pages straight from disk, or hand
 * nginx an equivalent snippet.
 *
 * The early cache (includes/early-cache.php) stays the authoritative path. These
 * rules answer a request only when every condition the early cache checks can be
 * proven to give the same answer from the request alone; anything they cannot
 * prove falls through to WordPress unchanged. Freshness is delegated to PHP: the
 * cache store keeps an empty "{entry}.nostatic" marker beside every entry the web
 * server must not answer (not a 200, stale, expiring before the next marker pass)
 * and a site-wide "pages/.nostatic-all" flag after a soft expiry, and the rules
 * require both to be absent.
 *
 * Every generated rule set also requires a ticket file, pages/.rules-{hash of the
 * rule text}. Only the current rule set's ticket exists, so a copy that is out of
 * date (pasted by hand, left in a .htaccess the plugin can no longer write, or
 * generated before a settings change) stops answering anything by itself.
 *
 * Compatibility: the rules switch themselves off while a bot gate (Delonix
 * Security Agent, Strong Bot Puzzle) is active, because only PHP can check the
 * gate's signed cookie, and while CDN edge mode keys devices on client hints.
 */
class DELONIXPE_Server_Rewrite {
    const MARKER         = 'Delonix Page Cache';
    const STATUS_OPTION  = 'delonixpe_server_rewrite_status';
    const BACKUP_SUFFIX  = '.delonix-bak';
    // Browsers revalidate HTML (a 304 from the web server here); shared caches get
    // no s-maxage because the per-entry TTL is not known to the web server.
    const CACHE_CONTROL  = 'public, max-age=0, must-revalidate';
    const VARY           = 'Accept-Encoding, Sec-CH-UA-Mobile, User-Agent, Cookie';
    const ENTRY_FILES    = '^index(?:-[a-z0-9]+)*\.html(?:\.gz|\.br)?$';

    /** Tests point these at scratch values. */
    public static $htaccess_file   = null;
    public static $server_override = null;

    public static function boot() {
        add_action( 'admin_init', array( __CLASS__, 'verify' ) );
        add_action( 'admin_notices', array( __CLASS__, 'admin_notice' ) );
    }

    public static function enabled() {
        return class_exists( 'DELONIXPE_Settings' ) && (bool) DELONIXPE_Settings::get( 'server_rewrite', 0 );
    }

    public static function status() {
        $status = function_exists( 'get_option' ) ? get_option( self::STATUS_OPTION, array() ) : array();
        return is_array( $status ) ? $status : array();
    }

    private static function set_status( $state, $reasons = array(), $extra = array() ) {
        $status = array_merge( array( 'state' => $state, 'reasons' => array_values( (array) $reasons ), 'time' => time() ), $extra );
        $previous = self::status();
        unset( $previous['time'] );
        $compare = $status;
        unset( $compare['time'] );
        if ( $previous !== $compare ) {
            // Autoloaded: pages/.htaccess and the ruleset ticket are checked from
            // DELONIXPE_Cache_Store::ensure_dirs() on every request.
            update_option( self::STATUS_OPTION, $status, true );
        }
        return $status;
    }

    /**
     * pages/.htaccess opens entry bodies to the web server only while rules that
     * read them are installed (or waiting to be copied in by hand). Read from the
     * stored status, never from the running SAPI.
     */
    public static function pages_allowed() {
        if ( ! self::enabled() ) { return false; }
        $status = self::status();
        return isset( $status['state'] ) && in_array( $status['state'], array( 'active', 'manual' ), true );
    }

    /** Hash of the rule set whose ticket must exist, or '' when none may serve. */
    public static function current_ticket() {
        if ( ! self::enabled() ) { return ''; }
        $status = self::status();
        if ( ! isset( $status['state'] ) || ! in_array( $status['state'], array( 'active', 'manual', 'nginx' ), true ) ) { return ''; }
        $ticket = isset( $status['ticket'] ) ? (string) $status['ticket'] : '';
        return preg_match( '/^[0-9a-f]{32}$/', $ticket ) ? $ticket : '';
    }

    /** Placeholder replaced by the ticket check once the rule text is hashed. */
    const TICKET_PLACEHOLDER = '@@DELONIX_TICKET@@';

    private static function seal( $text, $line_for_hash ) {
        $hash = md5( $text );
        return array( str_replace( self::TICKET_PLACEHOLDER, $line_for_hash( $hash ), $text ), $hash );
    }

    /** 'apache' (also LiteSpeed), 'apache-no-rewrite', 'nginx' or 'unknown' (CLI, IIS, ...). */
    public static function server() {
        if ( null !== self::$server_override ) { return self::$server_override; }
        global $is_apache, $is_nginx;
        if ( ! empty( $is_nginx ) ) { return 'nginx'; }
        if ( empty( $is_apache ) ) { return 'unknown'; }
        if ( ! function_exists( 'got_mod_rewrite' ) && is_file( ABSPATH . 'wp-admin/includes/misc.php' ) ) {
            require_once ABSPATH . 'wp-admin/includes/misc.php';
        }
        if ( function_exists( 'got_mod_rewrite' ) && ! got_mod_rewrite() ) { return 'apache-no-rewrite'; }
        return 'apache';
    }

    public static function htaccess_path() {
        if ( null !== self::$htaccess_file ) { return self::$htaccess_file; }
        if ( ! function_exists( 'get_home_path' ) && is_file( ABSPATH . 'wp-admin/includes/file.php' ) ) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }
        $home = function_exists( 'get_home_path' ) ? get_home_path() : ABSPATH;
        return rtrim( str_replace( '\\', '/', (string) $home ), '/' ) . '/.htaccess';
    }

    /** Where the entries are on disk and under which URL path the web server reaches them. */
    public static function environment( $config ) {
        $url  = function_exists( 'content_url' ) ? content_url( '/cache/delonix-performance/pages' ) : '';
        $path = function_exists( 'wp_parse_url' ) ? wp_parse_url( $url, PHP_URL_PATH ) : parse_url( $url, PHP_URL_PATH );
        return array(
            'pages_fs'      => rtrim( str_replace( '\\', '/', (string) delonixpe_array_get( $config, 'pages_dir', '' ) ), '/' ),
            'pages_url'     => rtrim( (string) $path, '/' ),
            'document_root' => delonixpe_server_text( 'DOCUMENT_ROOT' ),
        );
    }

    /**
     * A regex matching $s literally: letters, digits, "_", "-" and "/" as they
     * are, every other byte as \xHH. Valid unquoted in Apache and quoted in nginx,
     * and it never needs config-level escaping.
     */
    public static function regex_literal( $s ) {
        $s   = (string) $s;
        $out = '';
        $len = strlen( $s );
        for ( $i = 0; $i < $len; $i++ ) {
            $c    = $s[ $i ];
            $out .= preg_match( '/^[A-Za-z0-9_\/-]$/', $c ) ? $c : sprintf( '\\x%02x', ord( $c ) );
        }
        return $out;
    }

    /**
     * Substrings that make delonixpe_device_bucket_from_user_agent() return
     * anything but desktop, or a superset of them: ipad/tablet/kindle/silk/android
     * (tablet), iphone/ipod/windows phone/iemobile/opera mini/opera mobi/mobile
     * (mobile; "phone" and "mobi" cover the longer tokens). A User-Agent matching
     * none of these is classified desktop by PHP.
     */
    public static function desktop_ua_bail_regex() {
        return '(?:ipad|ipod|iphone|phone|tablet|kindle|silk|android|mobi|opera\x20mini)';
    }

    /**
     * Regexes, applied to the raw request target, matching what
     * delonixpe_url_matches_any() matches for a request without a query string.
     * A pattern with "?" only ever matches a query string, so it is left out.
     *
     * @return array{regexes: string[], bad: string[]}
     */
    public static function bypass_path_regexes( $patterns ) {
        $out = array();
        $bad = array();
        foreach ( (array) $patterns as $pattern ) {
            $pattern = trim( (string) $pattern );
            if ( $pattern === '' || $pattern === '/' ) { continue; }
            if ( preg_match( '/[\x00-\x1f\x7f]/', $pattern ) ) { $bad[] = $pattern; continue; }
            if ( false !== strpos( $pattern, '?' ) ) { continue; }
            if ( $pattern[0] !== '/' && $pattern[0] !== '(' ) { $pattern = '/' . $pattern; }
            if ( false === strpos( $pattern, '*' ) ) {
                // Prefix match on the raw path (strpos === 0 in PHP).
                $out[] = self::regex_literal( $pattern );
                continue;
            }
            // Same split as PHP; the joined regex is anchored at the start only.
            $parts = preg_split( '/\(\.\*\)|\.\*|\*/', $pattern );
            $out[] = implode( '.*', array_map( array( __CLASS__, 'regex_literal' ), $parts ) );
        }
        return array( 'regexes' => array_values( array_unique( $out ) ), 'bad' => $bad );
    }

    /** Alternations short enough for one config line each. */
    private static function chunk_alternation( $items, $max = 3000 ) {
        $chunks  = array();
        $current = array();
        $length  = 0;
        foreach ( $items as $item ) {
            if ( $current && $length + strlen( $item ) + 1 > $max ) {
                $chunks[] = $current;
                $current  = array();
                $length   = 0;
            }
            $current[] = $item;
            $length   += strlen( $item ) + 1;
        }
        if ( $current ) { $chunks[] = $current; }
        return array_map( static function ( $chunk ) { return '(?:' . implode( '|', $chunk ) . ')'; }, $chunks );
    }

    private static function literal_list( $values, $strict_names = false ) {
        $out = array();
        foreach ( (array) $values as $value ) {
            $value = (string) $value;
            if ( $value === '' ) { continue; }
            // PHP renames "." / " " in cookie names and URL-decodes them, so a prefix
            // with anything but these characters can never match a PHP-side name.
            if ( $strict_names && ! preg_match( '/^[A-Za-z0-9_-]+$/', $value ) ) { continue; }
            $out[] = self::regex_literal( $value );
        }
        return array_values( array_unique( $out ) );
    }

    /**
     * The request conditions shared by the Apache rules and the nginx snippet, as
     * (subject, regex, negate, nocase) rows. Subjects are symbolic and mapped to
     * each server's variables. Every row must hold for the request to be served.
     *
     * @return array{ok: bool, reasons: string[], hosts: string, conds: array}
     */
    public static function conditions( $config, $env ) {
        $reasons = array();
        if ( empty( $config['enabled'] ) ) { $reasons[] = 'page-cache-off'; }
        // The gate must see every visitor it has not accepted yet; only PHP can
        // check its cookie signature or a crawler's IP list.
        if ( ! empty( $config['sbp_gate'] ) || ! empty( $config['security_guard_enabled'] ) ) { $reasons[] = 'bot-puzzle-gate'; }
        // Edge mode buckets devices on Sec-CH-UA-Mobile alone, which the
        // desktop-only User-Agent conditions below cannot reproduce.
        if ( ! empty( $config['cdn_edge_mode'] ) ) { $reasons[] = 'cdn-edge-mode'; }
        $hosts = array();
        foreach ( (array) delonixpe_array_get( $config, 'allowed_hosts', array() ) as $host ) {
            if ( delonixpe_cache_host_valid( (string) $host ) ) { $hosts[] = self::regex_literal( $host ); }
        }
        if ( ! $hosts ) { $reasons[] = 'no-allowed-hosts'; }
        $fs  = (string) $env['pages_fs'];
        $url = (string) $env['pages_url'];
        if ( $fs === '' || $fs[0] !== '/' || preg_match( '/["\\\\%$\x00-\x1f\x7f]/', $fs ) ) { $reasons[] = 'pages-path'; }
        if ( ! preg_match( '#^/[A-Za-z0-9._~/-]*$#', $url ) ) { $reasons[] = 'pages-url'; }
        if ( (string) $env['document_root'] !== '' && $url !== '' && is_dir( $fs ) ) {
            $via_url = realpath( rtrim( (string) $env['document_root'], '/' ) . $url );
            if ( ! $via_url || $via_url !== realpath( $fs ) ) { $reasons[] = 'pages-not-under-document-root'; }
        }

        $paths = self::bypass_path_regexes( delonixpe_array_get( $config, 'bypass_paths', array() ) );
        foreach ( $paths['bad'] as $bad ) { $reasons[] = 'bypass-pattern:' . $bad; }

        $conds   = array();
        $conds[] = array( 'host', '^(?:' . implode( '|', $hosts ) . ')(?::[0-9]+)?$', false, false );
        $conds[] = array( 'method', '^GET$', false, false );
        $conds[] = array( 'query', '^$', false, false );
        // "GET /path HTTP/x": origin-form, no query, no fragment, no ":" (parse_url()
        // rejects "/a:80"), no backslash.
        $conds[] = array( 'request_line', '^GET\x20/[^\x20?\x23:\x5c]*\??\x20HTTP/[0-9.]+$', false, false );
        // Raw path forms the web server normalizes differently from PHP: "//",
        // dot segments, encoded "/", "\", "." and NUL.
        $conds[] = array( 'request_line', '^GET\x20[^\x20]*(?://|/\.|%(?:2[eEfF]|5[cC]|00))', true, false );
        // The decoded path becomes the file name: nothing that would be re-parsed by
        // the internal redirect, and no "_h" segment (hashed fallback names belong to
        // other URLs), and no space, which the internal redirect would carry raw.
        $conds[] = array( 'uri', '(?:%|\?|\x23|\x5c|//|/\.|/_[hH]|[\x00-\x20\x7f])', true, false );
        // wp-config.php may take host or scheme from these headers; the early cache
        // would then key differently, so only agreeing values are served.
        $conds[] = array( 'host_xfh', '^([^|]*)\|(?:\1)?$', false, true );
        $conds[] = array( 'scheme_xfp', '^(?:[^|]*\||index-https\|https|index\|http)$', false, true );
        $conds[] = array( 'scheme_xfssl', '^(?:[^|]*\||index-https\|on|index\|off)$', false, true );
        foreach ( self::chunk_alternation( $paths['regexes'] ) as $alternation ) {
            $conds[] = array( 'request_line', '^GET\x20' . $alternation, true, true );
        }

        // Cookies: PHP mangles and URL-decodes names; refuse any name that it would
        // change, so the header the server sees names exactly the cookies PHP sees.
        $conds[] = array( 'cookie', '(?:^|;)[\x20\t]*+[A-Za-z0-9_-]*+[^A-Za-z0-9_=;-]', true, false );
        $bypass_cookies = (array) delonixpe_array_get( $config, 'bypass_cookies', array() );
        if ( ! $bypass_cookies ) {
            $bypass_cookies = array( 'wordpress_logged_in_', 'wordpress_sec_', 'wp-postpass_', 'comment_author_', 'woocommerce_items_in_cart', 'woocommerce_cart_hash', 'wp_woocommerce_session_', 'woocommerce_recently_viewed', 'edd_items_in_cart', 'PHPSESSID' );
        }
        foreach ( self::chunk_alternation( self::literal_list( $bypass_cookies ) ) as $alternation ) {
            $conds[] = array( 'cookie', '(?:^|;)[\x20\t]*+' . $alternation, true, true );
        }
        // A language or administrator-listed cookie adds a -v suffix to the key.
        $conds[] = array( 'cookie', '(?:wp-wpml_current_language|pll_language)', true, true );
        foreach ( self::chunk_alternation( self::literal_list( delonixpe_array_get( $config, 'vary_cookie_names', array() ) ) ) as $alternation ) {
            $conds[] = array( 'cookie', $alternation, true, true );
        }
        if ( ! empty( $config['bypass_unknown_cookies'] ) ) {
            $allowed = self::literal_list( delonixpe_array_get( $config, 'allowed_cookie_prefixes', array() ), true );
            $conds[] = $allowed
                ? array( 'cookie', '^(?:[\x20\t]*+(?:' . implode( '|', $allowed ) . ')[^;]*+(?:;|$))*+$', false, false )
                : array( 'cookie', '^$', false, false );
        }

        // Desktop only; tablets and phones are bucketed by PHP.
        $conds[] = array( 'ua', '.', false, false );
        $conds[] = array( 'ua', '[\x00-\x08\x0a-\x1f\x7f]', true, false );
        $conds[] = array( 'ua', self::desktop_ua_bail_regex(), true, true );
        $conds[] = array( 'ch_mobile', '(?:1|true)', true, true );
        $ua_needles = array();
        foreach ( (array) delonixpe_array_get( $config, 'bypass_user_agents', array() ) as $needle ) {
            $ua_needles[] = strtolower( trim( (string) $needle ) );
        }
        if ( ! empty( $config['security_guard_enabled'] ) ) {
            foreach ( (array) delonixpe_array_get( $config, 'security_bypass_user_agents', array() ) as $needle ) {
                $ua_needles[] = strtolower( trim( (string) $needle ) );
            }
        }
        foreach ( self::chunk_alternation( self::literal_list( $ua_needles ) ) as $alternation ) {
            $conds[] = array( 'ua', $alternation, true, true );
        }

        return array(
            'ok'      => ! $reasons,
            'reasons' => $reasons,
            'hosts'   => '^(' . implode( '|', $hosts ) . ')(?::[0-9]+)?$',
            'conds'   => $conds,
        );
    }

    /** HTTPS as the early cache decides it: HTTPS non-empty and not "off", or port 443. */
    private static function https_regex() {
        return '^(?:on\|.*|[^|]*\|(?!(?:off|0)\|)[^|]+\|.*|.*\|443)$';
    }

    /**
     * Apache/LiteSpeed rule body (without the BEGIN/END markers).
     *
     * @return array{ok: bool, reasons: string[], rules: string}
     */
    public static function apache_rules( $config, $env ) {
        $built = self::conditions( $config, $env );
        if ( ! $built['ok'] ) {
            return array( 'ok' => false, 'reasons' => $built['reasons'], 'rules' => '', 'ticket' => '' );
        }
        $subjects = array(
            'host'         => '%{HTTP_HOST}',
            'method'       => '%{REQUEST_METHOD}',
            'query'        => '%{QUERY_STRING}',
            'request_line' => '%{THE_REQUEST}',
            'uri'          => '%{REQUEST_URI}',
            'host_xfh'     => '"%{HTTP_HOST}|%{HTTP:X-Forwarded-Host}"',
            'scheme_xfp'   => '"%{ENV:DPC_B}|%{HTTP:X-Forwarded-Proto}"',
            'scheme_xfssl' => '"%{ENV:DPC_B}|%{HTTP:X-Forwarded-SSL}"',
            'cookie'       => '%{HTTP:Cookie}',
            'ua'           => '%{HTTP_USER_AGENT}',
            'ch_mobile'    => '%{HTTP:Sec-CH-UA-Mobile}',
        );
        $fs    = $env['pages_fs'];
        $url   = $env['pages_url'];
        $entry = '/%{ENV:DPC_H}%{ENV:DPC_U}/%{ENV:DPC_B}';

        $l   = array();
        $l[] = '# Answers fresh cached pages from disk. Anything these rules do not answer';
        $l[] = '# goes to WordPress, where the early cache decides. Generated; edit the';
        $l[] = '# plugin settings instead.';
        $l[] = '<IfModule mod_rewrite.c>';
        $l[] = '<IfModule mod_headers.c>';
        $l[] = '<IfModule mod_mime.c>';
        $l[] = 'RewriteEngine On';
        $l[] = 'RewriteRule ^ - [E=DPC_GO:0]';
        $l[] = 'RewriteCond %{HTTP_HOST} ' . $built['hosts'];
        $l[] = 'RewriteRule ^ - [E=DPC_H:%1]';
        $l[] = 'RewriteCond %{REQUEST_URI} ^(.*?)/*$';
        $l[] = 'RewriteRule ^ - [E=DPC_U:%1]';
        $l[] = 'RewriteRule ^ - [E=DPC_B:index]';
        $l[] = 'RewriteCond "%{HTTPS}|%{ENV:HTTPS}|%{SERVER_PORT}" ' . self::https_regex();
        $l[] = 'RewriteRule ^ - [E=DPC_B:index-https]';
        $l[] = 'RewriteCond %{ENV:DPC_H} .';
        foreach ( $built['conds'] as $cond ) {
            list( $subject, $regex, $negate, $nocase ) = $cond;
            $l[] = 'RewriteCond ' . $subjects[ $subject ] . ' ' . ( $negate ? '!' : '' ) . $regex . ( $nocase ? ' [NC]' : '' );
        }
        $l[] = self::TICKET_PLACEHOLDER;
        $l[] = 'RewriteCond "' . $fs . '/.nostatic-all" !-f';
        $l[] = 'RewriteCond "' . $fs . $entry . '.nostatic" !-f';
        $l[] = 'RewriteCond "' . $fs . $entry . '.html" -f';
        $l[] = 'RewriteCond "%{DOCUMENT_ROOT}' . $url . $entry . '.html" -f';
        $l[] = 'RewriteRule ^ - [E=DPC_GO:1]';
        foreach ( array( 'br' => '.html.br', 'gzip' => '.html.gz' ) as $encoding => $suffix ) {
            $l[] = 'RewriteCond %{ENV:DPC_GO} =1';
            $l[] = 'RewriteCond %{HTTP:Accept-Encoding} ' . $encoding . ' [NC]';
            $l[] = 'RewriteCond "' . $fs . $entry . $suffix . '" -f';
            $l[] = 'RewriteRule ^ "' . $url . $entry . $suffix . '" [L,E=no-gzip:1]';
        }
        $l[] = 'RewriteCond %{ENV:DPC_GO} =1';
        $l[] = 'RewriteCond "' . $fs . $entry . '.html" -f';
        $l[] = 'RewriteRule ^ "' . $url . $entry . '.html" [L]';
        $l[] = '</IfModule>';
        $l[] = '</IfModule>';
        $l[] = '</IfModule>';
        list( $rules, $ticket ) = self::seal( implode( "\n", $l ), static function ( $hash ) use ( $fs ) {
            return 'RewriteCond "' . $fs . '/.rules-' . $hash . '" -f';
        } );
        return array( 'ok' => true, 'reasons' => array(), 'rules' => $rules, 'ticket' => $ticket );
    }

    /**
     * Equivalent nginx configuration, shown for manual installation. Only `set`,
     * `if` and `rewrite` at server level, plus one internal location.
     *
     * @return array{ok: bool, reasons: string[], snippet: string}
     */
    public static function nginx_snippet( $config, $env ) {
        $built = self::conditions( $config, $env );
        if ( ! $built['ok'] ) {
            return array( 'ok' => false, 'reasons' => $built['reasons'], 'snippet' => '', 'ticket' => '' );
        }
        $subjects = array(
            'host'         => '$http_host',
            'method'       => '$request_method',
            'query'        => '$args',
            'request_line' => '$dpc_line',
            'uri'          => '$uri',
            'host_xfh'     => '$dpc_xfh',
            'scheme_xfp'   => '$dpc_xfp',
            'scheme_xfssl' => '$dpc_xfssl',
            'cookie'       => '$http_cookie',
            'ua'           => '$http_user_agent',
            'ch_mobile'    => '$http_sec_ch_ua_mobile',
        );
        $fs  = $env['pages_fs'];
        $url = $env['pages_url'];
        $l   = array();
        $l[] = '# Delonix Page Cache for nginx. Put this inside the server { } block,';
        $l[] = '# before the location blocks. Anything it does not answer goes to';
        $l[] = '# WordPress as before. Regenerate it after changing cache settings.';
        $l[] = '# The .nostatic markers can only be read with if (-f ...); here that is';
        $l[] = '# done at server level with nothing but `set` inside each if block.';
        $l[] = 'set $dpc_go 1;';
        $l[] = 'set $dpc_h "";';
        $l[] = 'if ($http_host ~ "' . $built['hosts'] . '") { set $dpc_h $1; }';
        $l[] = 'if ($dpc_h = "") { set $dpc_go 0; }';
        // $uri as is: nginx re-escapes regex captures, so "set $dpc_u $1" turned
        // a Persian path into %D8%.. and the decoded cache folder was never found.
        // A trailing slash just yields "dir//index.html", which the filesystem
        // and the internal location both accept.
        $l[] = 'set $dpc_u $uri;';
        $l[] = 'set $dpc_b index;';
        $l[] = 'if ($https = on) { set $dpc_b index-https; }';
        $l[] = 'if ($server_port = 443) { set $dpc_b index-https; }';
        $l[] = 'set $dpc_line "$request_method $request_uri $server_protocol";';
        $l[] = 'set $dpc_xfh "$http_host|$http_x_forwarded_host";';
        $l[] = 'set $dpc_xfp "$dpc_b|$http_x_forwarded_proto";';
        $l[] = 'set $dpc_xfssl "$dpc_b|$http_x_forwarded_ssl";';
        foreach ( $built['conds'] as $cond ) {
            list( $subject, $regex, $negate, $nocase ) = $cond;
            // "must match" rows bail when they do not match, and vice versa.
            $op  = $negate ? ( $nocase ? '~*' : '~' ) : ( $nocase ? '!~*' : '!~' );
            $l[] = 'if (' . $subjects[ $subject ] . ' ' . $op . ' "' . $regex . '") { set $dpc_go 0; }';
        }
        $l[] = self::TICKET_PLACEHOLDER;
        $l[] = 'if (-f "' . $fs . '/.nostatic-all") { set $dpc_go 0; }';
        $l[] = 'if (-f "' . $fs . '/$dpc_h$dpc_u/$dpc_b.nostatic") { set $dpc_go 0; }';
        $l[] = 'if (!-f "' . $fs . '/$dpc_h$dpc_u/$dpc_b.html") { set $dpc_go 0; }';
        $l[] = 'if ($dpc_go = 1) { rewrite ^ "' . $url . '/$dpc_h$dpc_u/$dpc_b.html" last; }';
        $l[] = '';
        $l[] = 'location ^~ ' . $url . '/ {';
        $l[] = '    internal;';
        $l[] = '    types { }';
        $l[] = '    default_type "text/html; charset=UTF-8";';
        $l[] = '    gzip_static on;';
        $l[] = '    # brotli_static on;  # only with the ngx_brotli module';
        $l[] = '    add_header Cache-Control "' . self::CACHE_CONTROL . '";';
        $l[] = '    add_header Vary "' . self::VARY . '";';
        $l[] = '    add_header Accept-CH "Sec-CH-UA-Mobile";';
        $l[] = '    add_header X-Delonix-Cache "HIT-SERVER";';
        $l[] = '}';
        list( $snippet, $ticket ) = self::seal( implode( "\n", $l ), static function ( $hash ) use ( $fs ) {
            return 'if (!-f "' . $fs . '/.rules-' . $hash . '") { set $dpc_go 0; }';
        } );
        return array( 'ok' => true, 'reasons' => array(), 'snippet' => $snippet, 'ticket' => $ticket );
    }

    /** pages/.htaccess while the rules are on: entry bodies only, with their headers. */
    public static function pages_htaccess() {
        $files = '<FilesMatch "' . self::ENTRY_FILES . '">';
        return "# Delonix Page Cache: only cached page bodies are readable, for the rules in\n"
            . "# the site's .htaccess. Metadata, markers and everything else stay private.\n"
            . "<IfModule mod_authz_core.c>\nRequire all denied\n" . $files . "\nRequire all granted\n</FilesMatch>\n</IfModule>\n"
            . "<IfModule !mod_authz_core.c>\nOrder Deny,Allow\nDeny from all\n" . $files . "\nAllow from all\n</FilesMatch>\n</IfModule>\n"
            // LiteSpeed ignores ForceType for .gz/.br and answers application/x-gzip,
            // so the type is also set by extension and, last, as a header.
            . "<IfModule mod_mime.c>\nRemoveLanguage .br\nAddEncoding gzip .gz\nAddEncoding br .br\nAddType text/html .gz .br\nAddCharset UTF-8 .gz .br\n</IfModule>\n"
            . $files . "\nForceType \"text/html; charset=UTF-8\"\n</FilesMatch>\n"
            . "<IfModule mod_setenvif.c>\nSetEnvIfNoCase Request_URI \"\\.html\\.(?:gz|br)$\" no-gzip=1\n</IfModule>\n"
            . "<IfModule mod_headers.c>\n" . $files . "\n"
            . 'Header set Cache-Control "' . self::CACHE_CONTROL . "\"\n"
            . 'Header set Vary "' . self::VARY . "\"\n"
            . "Header set Accept-CH \"Sec-CH-UA-Mobile\"\n"
            . "Header set Server-Timing \"delonixpe;desc=HIT-SERVER\"\n"
            . "Header set X-Delonix-Cache \"HIT-SERVER\"\n"
            . "Header set Content-Type \"text/html; charset=UTF-8\"\n"
            . "Header unset Expires\n"
            . "</FilesMatch>\n</IfModule>\n";
    }

    /** The BEGIN/END block as it is written to .htaccess. */
    public static function block( $rules ) {
        return '# BEGIN ' . self::MARKER . "\n" . rtrim( (string) $rules, "\n" ) . "\n# END " . self::MARKER . "\n";
    }

    private static function strip_block( $contents ) {
        // The block and the one blank line write_block() puts after it.
        $pattern = '/^# BEGIN ' . preg_quote( self::MARKER, '/' ) . '\R.*?^# END ' . preg_quote( self::MARKER, '/' ) . '[^\r\n]*(?:\R|\z)(?:\R)?/ms';
        return (string) preg_replace( $pattern, '', (string) $contents );
    }

    public static function block_present( $file = null ) {
        $file = $file ?: self::htaccess_path();
        if ( ! is_file( $file ) ) { return false; }
        return false !== strpos( (string) delonixpe_read( $file ), '# BEGIN ' . self::MARKER . "\n" );
    }

    /**
     * Put the block immediately before "# BEGIN WordPress" (WordPress keeps its
     * own block in place when it rewrites it), or at the top when there is none;
     * with $rules null, remove it. insert_with_markers() can only append, which
     * would put these rules after WordPress's catch-all.
     *
     * @return string 'written', 'removed', 'unchanged' or 'unwritable'.
     */
    public static function write_block( $file, $rules ) {
        $exists = is_file( $file );
        if ( ! $exists && null === $rules ) { return 'unchanged'; }
        if ( $exists ? ! is_writable( $file ) : ! is_writable( dirname( $file ) ) ) { return 'unwritable'; }
        $original = $exists ? delonixpe_read( $file ) : '';
        if ( false === $original ) { return 'unwritable'; }
        $updated = self::strip_block( $original );
        if ( null !== $rules ) {
            $block = self::block( $rules );
            if ( preg_match( '/^# BEGIN WordPress\b/m', $updated, $m, PREG_OFFSET_CAPTURE ) ) {
                $at      = $m[0][1];
                $updated = substr( $updated, 0, $at ) . $block . "\n" . substr( $updated, $at );
            } else {
                $updated = $block . ( $updated !== '' ? "\n" . $updated : '' );
            }
        }
        if ( $updated === $original ) { return 'unchanged'; }

        $backup = $file . self::BACKUP_SUFFIX;
        $mode   = $exists ? ( fileperms( $file ) & 0777 ) : 0644;
        if ( $exists && ! file_exists( $backup ) ) {
            delonixpe_fs_put( $backup, $original, $mode );
        }
        $tmp = $file . '.delonix-tmp-' . substr( md5( uniqid( '', true ) ), 0, 8 );
        if ( ! delonixpe_fs_put( $tmp, $updated, $mode ) ) {
            if ( file_exists( $tmp ) ) { delonixpe_fs_delete( $tmp ); }
            // A writable file in a directory we may not create files in.
            if ( $exists && delonixpe_fs_put( $file, $updated, $mode ) ) {
                return null === $rules ? 'removed' : 'written';
            }
            return 'unwritable';
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- atomic replace; WP_Filesystem::move() deletes the target first.
        if ( ! delonixpe_rename( $tmp, $file ) ) {
            delonixpe_fs_delete( $tmp );
            return 'unwritable';
        }
        return null === $rules ? 'removed' : 'written';
    }

    /** Remove the block (setting off, deactivation, uninstall). */
    public static function remove() {
        // The ticket goes first: whatever happens to the file, the rules stop serving.
        if ( function_exists( 'update_option' ) ) { self::set_status( 'off' ); }
        if ( class_exists( 'DELONIXPE_Cache_Store' ) ) {
            $store = new DELONIXPE_Cache_Store();
            $store->sync_server_files();
        }
        return self::write_block( self::htaccess_path(), null );
    }

    /**
     * Bring .htaccess and pages/.htaccess in line with the settings. Called from
     * DELONIXPE_Dropin_Manager::sync_config() with the fresh early-cache config.
     * Outside a web request (WP-CLI) the server is unknown and nothing is touched.
     */
    public static function sync( $config = null ) {
        if ( ! function_exists( 'get_option' ) || ! class_exists( 'DELONIXPE_Cache_Store' ) ) { return; }
        // .htaccess is only edited by an administrator, never on a visitor request.
        if ( ! function_exists( 'current_user_can' ) || ! is_admin() || wp_doing_ajax() || ! current_user_can( 'manage_options' ) ) { return; }
        $server = self::server();
        if ( 'unknown' === $server ) { return; }
        $store = new DELONIXPE_Cache_Store();
        if ( null === $config ) { $config = DELONIXPE_Dropin_Manager::build_config( $store ); }
        $file     = self::htaccess_path();
        $previous = self::status();
        $was_serving = isset( $previous['state'] ) && in_array( $previous['state'], array( 'active', 'manual', 'nginx' ), true );

        if ( ! self::enabled() ) {
            // Status, then tickets and pages/.htaccess, then the block: each step
            // alone already stops the web server answering.
            self::set_status( 'off' );
            $store->sync_server_files();
            if ( 'nginx' !== $server ) { self::write_block( $file, null ); }
            return;
        }

        $reasons = array();
        if ( 'apache-no-rewrite' === $server ) { $reasons[] = 'no-mod-rewrite'; }
        if ( DELONIXPE_Compat::has_foreign_advanced_cache() || DELONIXPE_Dropin_Manager::multisite_unsafe() ) {
            $reasons[] = 'early-cache-unavailable';
        }
        $env   = self::environment( $config );
        $built = 'nginx' === $server ? self::nginx_snippet( $config, $env ) : self::apache_rules( $config, $env );
        $reasons = array_merge( $reasons, $built['reasons'] );
        if ( $reasons ) {
            self::set_status( 'disabled', $reasons );
            $store->sync_server_files();
            if ( 'nginx' !== $server ) { self::write_block( $file, null ); }
            return;
        }

        if ( ! $was_serving ) {
            // Entries written while the rules were off or before markers existed
            // are not answered until a marker pass has looked at each of them.
            $store->block_server_serving();
            update_option( 'delonixpe_gc_cursor', '', false );
        }
        if ( 'nginx' === $server ) {
            self::set_status( 'nginx', array(), array( 'ticket' => $built['ticket'] ) );
            $store->sync_server_files();
            return;
        }

        // Ticket and pages/.htaccess before the rules that need them. With a
        // read-only .htaccess the rules are offered for manual copy; the ticket
        // keeps a hand-made copy from serving once it is out of date.
        $writable = is_file( $file ) ? is_writable( $file ) : is_writable( dirname( $file ) );
        $by_hand  = ! $writable && is_file( $file ) && false !== strpos( (string) delonixpe_read( $file ), self::block( $built['rules'] ) );
        if ( $writable || $by_hand ) {
            self::set_status( 'active', array(), array( 'ticket' => $built['ticket'] ) );
        } else {
            self::set_status( 'manual', array( 'htaccess-not-writable' ), array( 'ticket' => $built['ticket'] ) );
        }
        $store->sync_server_files();
        if ( $by_hand ) { return; }
        $result = $writable ? self::write_block( $file, $built['rules'] ) : 'unwritable';
        if ( 'unwritable' === $result ) {
            self::set_status( 'manual', array( 'htaccess-not-writable' ), array( 'ticket' => $built['ticket'] ) );
            return;
        }
        if ( ! $was_serving && function_exists( 'is_admin' ) && is_admin() ) {
            $probe = array();
            $ok = self::self_test( $store, $config, $probe );
            if ( false === $ok ) {
                // Some servers (LiteSpeed among them) pick up a freshly written
                // .htaccess a moment later; one retry tells that apart from a
                // server that really ignores it.
                sleep( 2 );
                $probe = array();
                $ok = self::self_test( $store, $config, $probe );
            }
            if ( false === $ok ) {
                self::set_status( 'disabled', array( 'self-test-failed' ), array( 'probe' => $probe ) );
                $store->sync_server_files();
                self::write_block( $file, null );
                return;
            }
            // A first marker pass so the new rules have something to serve soon.
            $store->gc_expired( 5 );
        }
    }

    /**
     * Fetch a probe body directly from pages/ and check the web server sends it
     * with the headers pages/.htaccess sets. Hosts that ignore that file would
     * otherwise send gzip bytes without Content-Encoding.
     *
     * @param array $probe Filled with what the server actually answered.
     * @return bool|null True when it works, false when it definitely does not,
     *                   null when the site could not reach itself.
     */
    public static function self_test( $store, $config, &$probe = null ) {
        $probe = array();
        if ( ! function_exists( 'wp_remote_get' ) || ! function_exists( 'gzencode' ) ) { return null; }
        $hosts = (array) delonixpe_array_get( $config, 'allowed_hosts', array() );
        $host  = $hosts ? (string) reset( $hosts ) : '';
        if ( ! delonixpe_cache_host_valid( $host ) ) { return null; }
        $segment = 'delonix-probe-' . substr( md5( uniqid( '', true ) ), 0, 10 );
        $dir     = $store->pages_dir() . '/' . $host . '/' . $segment;
        if ( ! wp_mkdir_p( $dir ) ) { return null; }
        $body = '<!-- delonix probe ' . $segment . ' -->';
        delonixpe_put( $dir . '/index.html', $body );
        delonixpe_put( $dir . '/index.html.gz', gzencode( $body, 6 ) );
        $url      = content_url( '/cache/delonix-performance/pages/' . $host . '/' . $segment . '/index.html.gz' );
        $response = wp_remote_get( $url, array(
            'timeout'     => 5,
            'redirection' => 0,
            'decompress'  => false,
            'sslverify'   => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core/WPML filter, not ours.
            'headers'     => array( 'Accept-Encoding' => 'gzip' ),
        ) );
        delonixpe_unlink( $dir . '/index.html' );
        delonixpe_unlink( $dir . '/index.html.gz' );
        delonixpe_rmdir( $dir );
        if ( is_wp_error( $response ) ) {
            $probe = array( 'error' => substr( $response->get_error_message(), 0, 200 ) );
            return null;
        }
        $probe = array(
            'status'   => (int) wp_remote_retrieve_response_code( $response ),
            'encoding' => strtolower( (string) wp_remote_retrieve_header( $response, 'content-encoding' ) ),
            'marker'   => (string) wp_remote_retrieve_header( $response, 'x-delonix-cache' ),
            'type'     => strtolower( (string) wp_remote_retrieve_header( $response, 'content-type' ) ),
            'server'   => substr( (string) wp_remote_retrieve_header( $response, 'server' ), 0, 60 ),
        );
        return self::probe_passed( $probe );
    }

    /** Did a probe answer look like pages/.htaccess was applied? Pure. */
    public static function probe_passed( $probe ) {
        return 200 === (int) delonixpe_array_get( $probe, 'status', 0 )
            && false !== strpos( (string) delonixpe_array_get( $probe, 'encoding', '' ), 'gzip' )
            && 'HIT-SERVER' === (string) delonixpe_array_get( $probe, 'marker', '' )
            && 0 === strpos( (string) delonixpe_array_get( $probe, 'type', '' ), 'text/html' );
    }

    /** Which part of the probe answer was wrong, in words, or '' when it passed. */
    public static function probe_problem( $probe ) {
        if ( ! is_array( $probe ) || ! $probe ) { return ''; }
        $got = array();
        if ( 200 !== (int) delonixpe_array_get( $probe, 'status', 0 ) ) { $got[] = 'HTTP ' . (int) delonixpe_array_get( $probe, 'status', 0 ); }
        if ( false === strpos( (string) delonixpe_array_get( $probe, 'encoding', '' ), 'gzip' ) ) { $got[] = 'Content-Encoding "' . delonixpe_array_get( $probe, 'encoding', '' ) . '"'; }
        if ( 'HIT-SERVER' !== (string) delonixpe_array_get( $probe, 'marker', '' ) ) { $got[] = 'no X-Delonix-Cache header'; }
        if ( 0 !== strpos( (string) delonixpe_array_get( $probe, 'type', '' ), 'text/html' ) ) { $got[] = 'Content-Type "' . delonixpe_array_get( $probe, 'type', '' ) . '"'; }
        return $got ? implode( ', ', $got ) : '';
    }

    /** admin_init: an enabled rule set that went missing is restored, or reported. */
    public static function verify() {
        if ( ! self::enabled() || ! current_user_can( 'manage_options' ) ) { return; }
        if ( 'apache' !== self::server() ) { return; }
        $status = self::status();
        // A bot gate switched on without the activation hook (manual install, file
        // copy) must still turn the rules off on the next admin page view.
        $gate = class_exists( 'DELONIXPE_Compat' ) && DELONIXPE_Compat::security_guard_active();
        if ( isset( $status['state'] ) && 'active' === $status['state'] && self::block_present() && ! $gate ) { return; }
        if ( isset( $status['state'] ) && 'disabled' === $status['state'] && $gate && in_array( 'bot-puzzle-gate', (array) $status['reasons'], true ) ) { return; }
        // The rules were taken out of .htaccess by hand: put them back once per
        // admin page view; if that fails the state becomes "manual" and is shown.
        if ( isset( $status['state'] ) && 'disabled' === $status['state'] && in_array( 'self-test-failed', (array) $status['reasons'], true ) ) { return; }
        self::sync();
    }

    /** Human-readable reason codes. */
    public static function describe( $reason ) {
        $reason = (string) $reason;
        if ( 0 === strpos( $reason, 'bypass-pattern:' ) ) {
            /* translators: %s: an exclusion pattern */
            return sprintf( __( 'The exclusion pattern "%s" cannot be expressed as a rewrite condition.', 'delonix-performance-engine' ), substr( $reason, 15 ) );
        }
        $map = array(
            'page-cache-off'                => __( 'The full-page cache is off.', 'delonix-performance-engine' ),
            'bot-puzzle-gate'               => __( 'A bot gate (Delonix Security Agent or Strong Bot Puzzle) is active. It must check every visitor, so cached pages are served by PHP instead. Deactivate the gate to use direct delivery.', 'delonix-performance-engine' ),
            'cdn-edge-mode'                 => __( 'CDN edge mode separates devices by client hints, which .htaccess rules cannot reproduce.', 'delonix-performance-engine' ),
            'no-allowed-hosts'              => __( 'No valid site host name was found.', 'delonix-performance-engine' ),
            'pages-path'                    => __( 'The cache directory path contains characters that cannot be used in rewrite rules.', 'delonix-performance-engine' ),
            'pages-url'                     => __( 'The cache directory URL contains characters that cannot be used in rewrite rules.', 'delonix-performance-engine' ),
            'pages-not-under-document-root' => __( 'The cache directory is not reachable at its URL under the document root.', 'delonix-performance-engine' ),
            'no-mod-rewrite'                => __( 'mod_rewrite is not available.', 'delonix-performance-engine' ),
            'early-cache-unavailable'       => __( 'The early cache is not in use (another advanced-cache.php, or a multisite network).', 'delonix-performance-engine' ),
            'htaccess-not-writable'         => __( '.htaccess is not writable. Copy the rules below into it by hand, before the WordPress block.', 'delonix-performance-engine' ),
            'self-test-failed'              => __( 'The web server did not send cached files with the required headers (it may ignore wp-content/cache/delonix-performance/pages/.htaccess), so the rules were removed again.', 'delonix-performance-engine' ),
        );
        return isset( $map[ $reason ] ) ? $map[ $reason ] : $reason;
    }

    /** Messages for the current state, or an empty list when nothing needs attention. */
    public static function problems() {
        if ( ! self::enabled() ) { return array(); }
        $status = self::status();
        $state  = isset( $status['state'] ) ? $status['state'] : '';
        $out    = array();
        if ( in_array( $state, array( 'disabled', 'manual' ), true ) ) {
            foreach ( (array) $status['reasons'] as $reason ) { $out[] = self::describe( $reason ); }
            $problem = self::probe_problem( isset( $status['probe'] ) ? $status['probe'] : array() );
            if ( '' !== $problem ) {
                /* translators: %s: what the web server answered, e.g. 'HTTP 403, no X-Delonix-Cache header' */
                $out[] = sprintf( __( 'The test file came back with: %s.', 'delonix-performance-engine' ), $problem );
            }
        } elseif ( 'active' === $state && 'apache' === self::server() && ! self::block_present() ) {
            $out[] = __( 'The rules are missing from .htaccess.', 'delonix-performance-engine' );
        }
        return $out;
    }

    /** Shown on every other admin screen; the plugin's own pages show it inline. */
    public static function admin_notice() {
        if ( ! DELONIXPE_Admin::may_show_notice() ) { return; }
        $problems = self::problems();
        if ( ! $problems ) { return; }
        echo '<div class="notice notice-warning is-dismissible"><p><strong>' . esc_html__( 'Delonix Performance Engine: cached pages are not served directly by the web server.', 'delonix-performance-engine' ) . '</strong> ' . esc_html( implode( ' ', $problems ) ) . ' ' . esc_html__( 'Pages are still cached and served by PHP.', 'delonix-performance-engine' ) . '</p></div>';
    }
}
