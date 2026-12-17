<?php
if (!defined('ABSPATH')) { exit; }
// phpcs:disable WordPress.WP.AlternativeFunctions -- page-cache hot path; WP_Filesystem is not available or too slow on front-end requests.

function delonixpe_array_get($array, $key, $default = null) {
    return is_array($array) && array_key_exists($key, $array) ? $array[$key] : $default;
}

// --- File access ---------------------------------------------------------------
// Cache and image files are shared by concurrent requests, so any of them can be
// gone, locked or read-only by the time it is used. Each function checks first,
// turns what still goes wrong into an exception and reports it as false.

/** Run a file operation; false when PHP warns or throws. */
function delonixpe_attempt( $operation ) {
    // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- warnings become exceptions for this one call; restored right after.
    set_error_handler( static function ( $severity, $message, $file, $line ) {
        throw new ErrorException( $message, 0, $severity, $file, $line ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- caught below, never printed.
    }, E_WARNING | E_NOTICE );
    try {
        return $operation();
    } catch ( Throwable $e ) {
        return false;
    } finally {
        restore_error_handler();
    }
}

/** File contents (optionally only the first $length bytes), or false. */
function delonixpe_read( $file, $length = null ) {
    if ( ! is_file( $file ) || ! is_readable( $file ) ) { return false; }
    return delonixpe_attempt( static function () use ( $file, $length ) {
        return null === $length ? file_get_contents( $file ) : file_get_contents( $file, false, null, 0, $length );
    } );
}

/** Bytes written, or false. */
function delonixpe_put( $file, $contents, $flags = 0 ) {
    if ( ! is_dir( dirname( $file ) ) ) { return false; }
    return delonixpe_attempt( static function () use ( $file, $contents, $flags ) { return file_put_contents( $file, $contents, $flags ); } );
}

/** Open file handle, or false. */
function delonixpe_open( $file, $mode ) {
    if ( ! is_dir( dirname( $file ) ) || ( 'r' === $mode && ! is_file( $file ) ) || ( 'x' === $mode && file_exists( $file ) ) ) { return false; }
    return delonixpe_attempt( static function () use ( $file, $mode ) { return fopen( $file, $mode ); } );
}

/** Delete a file or link; false when there was none or it could not be deleted. */
function delonixpe_unlink( $file ) {
    if ( ! is_file( $file ) && ! is_link( $file ) ) { return false; }
    return (bool) delonixpe_attempt( static function () use ( $file ) { return unlink( $file ); } );
}

function delonixpe_rename( $from, $to ) {
    if ( ! file_exists( $from ) ) { return false; }
    return (bool) delonixpe_attempt( static function () use ( $from, $to ) { return rename( $from, $to ); } );
}

/** Remove a directory; false when it is not empty. */
function delonixpe_rmdir( $dir ) {
    if ( ! is_dir( $dir ) || is_link( $dir ) ) { return false; }
    return (bool) delonixpe_attempt( static function () use ( $dir ) { return rmdir( $dir ); } );
}

/** Create a directory; true when it exists afterwards. */
function delonixpe_mkdir( $dir ) {
    if ( is_dir( $dir ) ) { return true; }
    delonixpe_attempt( static function () use ( $dir ) { return mkdir( $dir, 0755, true ); } );
    clearstatcache( true, $dir );
    return is_dir( $dir );
}

/** Names in a directory, or false. */
function delonixpe_scandir( $dir ) {
    return is_dir( $dir ) ? delonixpe_attempt( static function () use ( $dir ) { return scandir( $dir ); } ) : false;
}

/** Modification time, or false. */
function delonixpe_mtime( $file ) {
    return file_exists( $file ) ? delonixpe_attempt( static function () use ( $file ) { return filemtime( $file ); } ) : false;
}

/** Size in bytes, or false. */
function delonixpe_bytes( $file ) {
    return file_exists( $file ) ? delonixpe_attempt( static function () use ( $file ) { return filesize( $file ); } ) : false;
}

/** getimagesize() for a local file, or false. */
function delonixpe_getimagesize( $file ) {
    return is_file( $file ) ? delonixpe_attempt( static function () use ( $file ) { return getimagesize( $file ); } ) : false;
}

/** MIME type of a local file, or ''. */
function delonixpe_mime( $file ) {
    if ( ! function_exists( 'mime_content_type' ) || ! is_file( $file ) ) { return ''; }
    return (string) delonixpe_attempt( static function () use ( $file ) { return mime_content_type( $file ); } );
}

// --- Request input -------------------------------------------------------------
// Every header, cookie and URL the plugin reads goes through these functions. They
// also run in the early cache, before WordPress and its sanitizers are loaded, and
// both sides must get the same answer or they would disagree on the cache entry.

/** Request text without control characters (a tab is allowed in a header). */
function delonixpe_clean_text( $value ) {
    return is_scalar( $value ) ? (string) preg_replace( '/[\x00-\x08\x0A-\x1F\x7F]/', '', (string) $value ) : '';
}

/**
 * A request URI as plain ASCII: control characters, spaces, quotes, angle brackets,
 * backslashes and non-ASCII bytes are percent-encoded. Nothing is removed, because
 * a shortened path would be a different page ("/%d9%be" must not become "/").
 */
function delonixpe_clean_uri( $value ) {
    if ( ! is_scalar( $value ) ) { return ''; }
    return (string) preg_replace_callback( '/[^\x21-\x7E]|["<>\\\\]/', static function ( $m ) { return rawurlencode( $m[0] ); }, (string) $value );
}

/**
 * Sanitize a URL path or pattern without stripping valid %XX percent-encoded
 * octets (which sanitize_text_field() removes, breaking Persian/non-ASCII URLs).
 */
function delonixpe_sanitize_url_path( $value ) {
    if ( ! is_scalar( $value ) ) { return ''; }
    $str = (string) $value;
    if ( function_exists( 'wp_check_invalid_utf8' ) ) {
        $str = wp_check_invalid_utf8( $str );
    }
    $str = function_exists( 'wp_strip_all_tags' ) ? wp_strip_all_tags( $str ) : strip_tags( $str );
    $str = (string) preg_replace( '/[\x00-\x1F\x7F]+/', '', $str );
    return trim( $str );
}

/**
 * Sanitize multi-line text while preserving %XX percent-encoded URL octets.
 */
function delonixpe_sanitize_textarea_preserve_percent( $value ) {
    if ( ! is_scalar( $value ) ) { return ''; }
    $str = (string) $value;
    if ( function_exists( 'wp_check_invalid_utf8' ) ) {
        $str = wp_check_invalid_utf8( $str );
    }
    $str = function_exists( 'wp_strip_all_tags' ) ? wp_strip_all_tags( $str ) : strip_tags( $str );
    $str = (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/', '', $str );
    return trim( $str );
}

/** One $_SERVER value, sanitized; '' when it is absent. */
function delonixpe_server_text( $key, $sanitizer = 'delonixpe_clean_text' ) {
    if ( ! isset( $_SERVER[ $key ] ) || ! is_scalar( $_SERVER[ $key ] ) ) { return ''; }
    if ( ! function_exists( 'wp_unslash' ) ) {
        // Early cache: WordPress has not added slashes yet.
        return (string) filter_var( $_SERVER[ $key ], FILTER_CALLBACK, array( 'options' => $sanitizer ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- wp_unslash() does not exist here and there is nothing to unslash.
    }
    return (string) filter_var( wp_unslash( $_SERVER[ $key ] ), FILTER_CALLBACK, array( 'options' => $sanitizer ) );
}

function delonixpe_request_method() {
    $method = strtoupper( (string) preg_replace( '/[^A-Za-z]/', '', delonixpe_server_text( 'REQUEST_METHOD' ) ) );
    return '' === $method ? 'GET' : $method;
}

function delonixpe_request_uri( $default = '/' ) {
    $uri = delonixpe_server_text( 'REQUEST_URI', 'delonixpe_clean_uri' );
    return '' === $uri ? $default : $uri;
}

/** Host without port, lower-cased; '' when the Host header is malformed. */
function delonixpe_request_host() {
    if ( ! isset( $_SERVER['HTTP_HOST'] ) ) { return 'localhost'; }
    // Rejected, not repaired: a repaired host would be a different, valid host.
    $raw = delonixpe_server_text( 'HTTP_HOST', 'delonixpe_clean_uri' );
    if ( ! preg_match( '/^[A-Za-z0-9._:\[\]-]+$/', $raw ) ) { return ''; }
    $host = parse_url( 'http://' . $raw, PHP_URL_HOST ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- also runs before WordPress.
    return is_string( $host ) ? strtolower( $host ) : '';
}

function delonixpe_request_user_agent() {
    return delonixpe_server_text( 'HTTP_USER_AGENT' );
}

/** Accept-Encoding reduced to the characters its grammar allows. */
function delonixpe_request_accept_encoding() {
    return (string) preg_replace( '/[^a-z0-9,;=.* -]/', '', strtolower( delonixpe_server_text( 'HTTP_ACCEPT_ENCODING' ) ) );
}

/** A client address header; '' unless it is one IP address. */
function delonixpe_server_ip( $key ) {
    return (string) filter_var( trim( delonixpe_server_text( $key ) ), FILTER_VALIDATE_IP );
}

/** One cookie, sanitized; '' when it is absent or not a plain string. */
function delonixpe_cookie( $name ) {
    if ( ! isset( $_COOKIE[ $name ] ) || ! is_string( $_COOKIE[ $name ] ) ) { return ''; }
    if ( ! function_exists( 'wp_unslash' ) ) {
        return (string) filter_var( $_COOKIE[ $name ], FILTER_CALLBACK, array( 'options' => 'delonixpe_clean_text' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- early cache: see delonixpe_server_text().
    }
    return (string) filter_var( wp_unslash( $_COOKIE[ $name ] ), FILTER_CALLBACK, array( 'options' => 'delonixpe_clean_text' ) );
}

/** Names of the cookies sent with this request. */
function delonixpe_cookie_names() {
    return array_map( 'delonixpe_clean_text', array_keys( (array) $_COOKIE ) );
}

/** Cookie values the cache entry may depend on, by name. */
function delonixpe_vary_cookies( $vary_cookie_names ) {
    $out = array();
    foreach ( delonixpe_cookie_names() as $name ) {
        if ( false !== strpos( $name, 'wp-wpml_current_language' ) || 'pll_language' === $name || in_array( $name, (array) $vary_cookie_names, true ) ) {
            $out[ $name ] = delonixpe_cookie( $name );
        }
    }
    return $out;
}

function delonixpe_normalize_path($path) {
    $path = '/' . ltrim((string) $path, '/');
    $path = preg_replace('#/+#', '/', $path);
    return $path ?: '/';
}

/**
 * Cache path of a URL on this site, or null when the URL is empty, relative, or
 * points at a different host than home_url(). Used by every manual purge entry
 * point so a URL can never reach the cache store for another site.
 */
function delonixpe_url_path_on_site($url) {
    $url = trim((string) $url);
    if ($url === '') {
        return null;
    }
    $host = wp_parse_url($url, PHP_URL_HOST);
    $home = wp_parse_url(home_url('/'), PHP_URL_HOST);
    if (!is_string($host) || !is_string($home) || strtolower($host) !== strtolower($home)) {
        return null;
    }
    return delonixpe_normalize_path((string) wp_parse_url($url, PHP_URL_PATH));
}

/*
 * Page-cache entry ids.
 *
 * A cached page lives at pages/{id}.html (+ .json, .html.gz, .html.br), where the
 * id is "{host}/{decoded path segments}/{basename}". The early cache (before
 * WordPress) and DELONIXPE_Cache_Key (inside WordPress) both call
 * delonixpe_cache_entry_id(), so they can never compute different files for one
 * request. Everything below is plain PHP: the early cache loads this file
 * without WordPress.
 */

/** Most path segments a cacheable URL may have. */
function delonixpe_cache_max_segments() {
    return 32;
}

/**
 * Basename of an entry: index, then -mobile/-tablet, -https, -q{12 hex} for a
 * query string and -v{12 hex} for language/cookie variation, in that order.
 */
function delonixpe_cache_basename_regex() {
    return '/^index(?:-(mobile|tablet))?(-https)?(?:-q[0-9a-f]{12})?(?:-v[0-9a-f]{12})?$/';
}

/**
 * Device bucket a basename belongs to, or false when it is not an entry basename.
 *
 * @return string|false
 */
function delonixpe_cache_basename_device( $basename ) {
    if ( ! is_string( $basename ) || ! preg_match( delonixpe_cache_basename_regex(), $basename, $m ) ) { return false; }
    return ! empty( $m[1] ) ? $m[1] : 'desktop';
}

/**
 * A Host header value that may become a directory name. Anything else is never
 * cached. A dotless name other than localhost is refused, which also keeps the
 * two-character shard directories of the old layout from passing as hosts.
 */
function delonixpe_cache_host_valid( $host ) {
    if ( ! is_string( $host ) || $host === '' || strlen( $host ) > 253 ) { return false; }
    if ( ! preg_match( '/^[a-z0-9.-]+$/', $host ) ) { return false; }
    if ( $host[0] === '.' || substr( $host, -1 ) === '.' || false !== strpos( $host, '..' ) ) { return false; }
    if ( false === strpos( $host, '.' ) && $host !== 'localhost' ) { return false; }
    // pages/ holds an index.php of its own; no real host ends in .php.
    if ( substr( $host, -4 ) === '.php' ) { return false; }
    return true;
}

/** Directory name a reserved or unsafe path segment is stored under. */
function delonixpe_cache_segment_fallback( $segment ) {
    return '_h' . substr( hash( 'sha256', (string) $segment ), 0, 16 );
}

/**
 * One decoded URL path segment as a directory name. A segment that could escape
 * the tree, is not valid UTF-8, is too long, or could collide with a fallback
 * name or an entry file is stored under a hashed fallback name instead.
 */
function delonixpe_cache_safe_segment( $segment ) {
    $segment = (string) $segment;
    // A leading dot is hashed too: a directory named ".htaccess" or ".user.ini"
    // would be picked up by Apache/PHP-FPM as a (broken) config file path.
    if ( $segment === '' || $segment[0] === '.' || strlen( $segment ) > 200
        || preg_match( '/[\x00-\x1f\x7f\\\\\/<>:"|?*]/', $segment )
        || ! preg_match( '//u', $segment )
        || preg_match( '/[\x{80}-\x{9f}]/u', $segment )
        || 0 === strncasecmp( $segment, '_h', 2 )
        // A directory named like an entry file (or its .nostatic marker) would
        // collide with that file in the parent directory.
        || preg_match( '/^index.*\.(?:html|json|nostatic)(?:\.gz|\.br)?$/i', $segment )
    ) {
        return delonixpe_cache_segment_fallback( $segment );
    }
    return $segment;
}

/**
 * Directory segments for a URL path: split on "/", each part rawurldecode()d to
 * the UTF-8 name the web server sees, empty parts dropped (so a trailing slash
 * and none map to the same directory).
 *
 * @return string[]|false False when the path is too deep to cache.
 */
function delonixpe_cache_path_segments( $path ) {
    $out = array();
    foreach ( explode( '/', (string) $path ) as $raw ) {
        if ( $raw === '' ) { continue; }
        $out[] = delonixpe_cache_safe_segment( rawurldecode( $raw ) );
        if ( count( $out ) > delonixpe_cache_max_segments() ) { return false; }
    }
    return $out;
}

/**
 * Variation the cache key depends on besides the URL: the device bucket, the
 * WPML/Polylang language cookie and administrator-listed cookies.
 *
 * @param array    $cookies           Unslashed cookie values.
 * @param string[] $vary_cookie_names
 */
function delonixpe_cache_vary( $cookies, $vary_cookie_names, $device ) {
    $vary = array( 'device' => (string) $device );
    foreach ( (array) $cookies as $name => $value ) {
        $name  = (string) $name;
        $value = is_scalar( $value ) ? (string) $value : (string) json_encode( $value );
        if ( false !== strpos( $name, 'wp-wpml_current_language' ) || 'pll_language' === $name ) {
            $vary['lang'] = substr( preg_replace( '/[^a-zA-Z0-9_-]/', '', $value ), 0, 16 );
        }
        if ( in_array( $name, (array) $vary_cookie_names, true ) ) {
            $vary[ 'cookie:' . $name ] = hash( 'sha256', $value );
        }
    }
    return $vary;
}

/**
 * The relative id of the cache entry for a request, "{host}/{segments}/{basename}",
 * or false when the request must not be cached.
 *
 * @param string $scheme 'https' or 'http'.
 * @param string $host   Host without port.
 * @param string $path   URL path, still percent-encoded or already decoded.
 * @param array  $query  Normalized query (ignored keys removed, ksorted).
 * @param array  $vary   delonixpe_cache_vary() output.
 * @return string|false
 */
function delonixpe_cache_entry_id( $scheme, $host, $path, $query, $vary ) {
    $host = strtolower( (string) $host );
    if ( ! delonixpe_cache_host_valid( $host ) ) { return false; }
    $segments = delonixpe_cache_path_segments( $path );
    if ( false === $segments ) { return false; }
    $vary   = is_array( $vary ) ? $vary : array();
    $device = isset( $vary['device'] ) ? (string) $vary['device'] : 'desktop';
    unset( $vary['device'] );

    $basename = 'index';
    if ( 'mobile' === $device || 'tablet' === $device ) { $basename .= '-' . $device; }
    if ( 'https' === strtolower( (string) $scheme ) ) { $basename .= '-https'; }
    if ( is_array( $query ) && $query ) {
        $json = json_encode( $query );
        if ( false === $json ) { return false; }
        $basename .= '-q' . substr( hash( 'sha256', $json ), 0, 12 );
    }
    if ( $vary ) {
        ksort( $vary );
        $json = json_encode( $vary );
        if ( false === $json ) { return false; }
        $basename .= '-v' . substr( hash( 'sha256', $json ), 0, 12 );
    }
    return $host . '/' . ( $segments ? implode( '/', $segments ) . '/' : '' ) . $basename;
}

/** Is this a well-formed entry id? Checked before any id read from disk or a request is used. */
function delonixpe_cache_id_is_valid( $id ) {
    if ( ! is_string( $id ) || $id === '' || strlen( $id ) > 8192 ) { return false; }
    $parts = explode( '/', $id );
    $count = count( $parts );
    if ( $count < 2 || $count > delonixpe_cache_max_segments() + 2 ) { return false; }
    if ( ! delonixpe_cache_host_valid( $parts[0] ) ) { return false; }
    if ( false === delonixpe_cache_basename_device( $parts[ $count - 1 ] ) ) { return false; }
    for ( $i = 1; $i < $count - 1; $i++ ) {
        $segment = $parts[ $i ];
        if ( preg_match( '/^_h[0-9a-f]{16}$/', $segment ) ) { continue; }
        if ( delonixpe_cache_safe_segment( $segment ) !== $segment ) { return false; }
    }
    return true;
}

/**
 * Absolute path of an entry without extension, or false when the id is invalid
 * or the result would leave the pages directory. A string check: the files
 * usually do not exist yet, so realpath() cannot be used.
 *
 * @return string|false
 */
function delonixpe_cache_entry_base( $pages_dir, $id ) {
    if ( ! delonixpe_cache_id_is_valid( $id ) ) { return false; }
    $root = rtrim( str_replace( '\\', '/', (string) $pages_dir ), '/' );
    if ( $root === '' ) { return false; }
    $check = '/' . $id . '/';
    if ( false !== strpos( $check, '/../' ) || false !== strpos( $check, '/./' ) || false !== strpos( $check, '//' ) ) { return false; }
    $base = $root . '/' . $id;
    return 0 === strpos( $base, $root . '/' ) ? $base : false;
}


/**
 * Does a request match any exclusion pattern? Used by the early cache before
 * WordPress loads, so it may only use plain PHP.
 *
 * A pattern is a path prefix ("/cart/"), or contains "(.*)" / "*" wildcards in
 * the WP Rocket style ("/product/(.*)/reviews"). A pattern with a "?" is matched
 * against path plus query string, so "/?wc-ajax=" and "?add-to-cart=" work.
 *
 * @param string   $path     Normalized request path.
 * @param string   $query    Raw query string without "?".
 * @param string[] $patterns
 */
function delonixpe_url_matches_any( $path, $query, $patterns ) {
    $path = (string) $path;
    $path_decoded = rawurldecode( $path );
    $full = $query !== '' && $query !== null ? $path . '?' . $query : $path;
    $full_decoded = $query !== '' && $query !== null ? $path_decoded . '?' . $query : $path_decoded;
    foreach ( (array) $patterns as $pattern ) {
        $pattern = trim( (string) $pattern );
        if ( $pattern === '' || $pattern === '/' ) { continue; }
        $has_query = false !== strpos( $pattern, '?' );
        if ( $pattern[0] !== '/' && $pattern[0] !== '(' ) { $pattern = '/' . $pattern; }
        $pattern_decoded = rawurldecode( $pattern );
        $subject = $has_query ? $full : $path;
        $subject_decoded = $has_query ? $full_decoded : $path_decoded;
        if ( false === strpos( $pattern, '*' ) ) {
            // Query patterns match anywhere in the query; path patterns are prefixes.
            if ( $has_query ) {
                $needle = substr( $pattern, strpos( $pattern, '?' ) + 1 );
                $prefix = substr( $pattern, 0, strpos( $pattern, '?' ) );
                $prefix_decoded = rawurldecode( $prefix );
                $prefix_ok = ( $prefix === '/' || $prefix === '' || 0 === strpos( $path, $prefix ) || 0 === strpos( $path_decoded, $prefix_decoded ) );
                if ( $prefix_ok && $needle !== '' && false !== strpos( '&' . (string) $query, '&' . ltrim( $needle, '&' ) ) ) { return true; }
                continue;
            }
            if ( 0 === strpos( $subject, $pattern ) || 0 === strpos( $subject_decoded, $pattern_decoded ) ) { return true; }
            continue;
        }
        foreach ( array_unique( array( array( $pattern, $subject ), array( $pattern_decoded, $subject_decoded ) ), SORT_REGULAR ) as $pair ) {
            $parts = preg_split( '/\(\.\*\)|\.\*|\*/', $pair[0] );
            $regex = '#^' . implode( '.*', array_map( static function ( $part ) { return preg_quote( $part, '#' ); }, $parts ) ) . '#i';
            if ( preg_match( $regex, $pair[1] ) ) { return true; }
        }
    }
    return false;
}

/*
 * Delonix Strong Bot Puzzle gate.
 *
 * The puzzle only protects requests that reach WordPress, and a page served by
 * the early cache never does. So with the puzzle active, the early cache serves a
 * page only to visitors the puzzle has already accepted: a valid sbp_verified
 * cookie, or a crawler whose IP the operator's published list confirms. Everyone
 * else is handed to WordPress, the puzzle decides, and the cached file is served
 * right after (see DELONIXPE_Page_Cache::serve_after_gate()). These helpers run
 * before WordPress loads and mirror the puzzle's own SBP_Utils logic.
 */

function delonixpe_ip_in_cidr( $ip, $cidr ) {
    $parts = explode( '/', (string) $cidr, 2 );
    $ip = (string) $ip;
    $net = trim( $parts[0] );
    if ( ! filter_var( $ip, FILTER_VALIDATE_IP ) || ! filter_var( $net, FILTER_VALIDATE_IP ) ) { return false; }
    $ip_bin = inet_pton( $ip );
    $net_bin = inet_pton( $net );
    if ( false === $ip_bin || false === $net_bin || strlen( $ip_bin ) !== strlen( $net_bin ) ) { return false; }
    if ( ! isset( $parts[1] ) ) { return $ip_bin === $net_bin; }
    $bits_raw = trim( $parts[1] );
    if ( ! ctype_digit( $bits_raw ) ) { return false; }
    $bits = (int) $bits_raw;
    $max_bits = strlen( $ip_bin ) * 8;
    if ( $bits < 0 || $bits > $max_bits ) { return false; }
    $bytes = (int) floor( $bits / 8 );
    if ( $bytes > 0 && substr( $ip_bin, 0, $bytes ) !== substr( $net_bin, 0, $bytes ) ) { return false; }
    $rest = $bits % 8;
    if ( 0 === $rest ) { return true; }
    $mask = chr( ( 0xff << ( 8 - $rest ) ) & 0xff );
    return ( $ip_bin[ $bytes ] & $mask ) === ( $net_bin[ $bytes ] & $mask );
}

function delonixpe_ip_in_ranges( $ip, $ranges ) {
    foreach ( (array) $ranges as $range ) {
        $range = trim( (string) $range );
        if ( $range !== '' && delonixpe_ip_in_cidr( $ip, $range ) ) { return true; }
    }
    return false;
}

/** The visitor IP exactly as SBP_Utils::get_client_ip() resolves it. */
function delonixpe_sbp_client_ip( $gate ) {
    $remote = delonixpe_server_ip( 'REMOTE_ADDR' );
    if ( $remote === '' ) { return '0.0.0.0'; }
    if ( ! empty( $gate['trust_cloudflare'] ) && delonixpe_ip_in_ranges( $remote, (array) delonixpe_array_get( $gate, 'cloudflare', array() ) ) ) {
        $cf = delonixpe_server_ip( 'HTTP_CF_CONNECTING_IP' );
        return '' !== $cf ? $cf : $remote;
    }
    $trusted = (array) delonixpe_array_get( $gate, 'trusted_proxies', array() );
    if ( $trusted && delonixpe_ip_in_ranges( $remote, $trusted ) ) {
        $header = (string) delonixpe_array_get( $gate, 'proxy_header', 'X-Forwarded-For' );
        $key = 'HTTP_' . strtoupper( str_replace( '-', '_', preg_replace( '/[^A-Za-z0-9\-]/', '', $header ) ) );
        $value = delonixpe_server_text( $key );
        foreach ( array_reverse( array_map( 'trim', explode( ',', $value ) ) ) as $hop ) {
            if ( ! filter_var( $hop, FILTER_VALIDATE_IP ) ) { return $remote; }
            if ( ! delonixpe_ip_in_ranges( $hop, $trusted ) ) { return $hop; }
        }
    }
    return $remote;
}

/**
 * The User-Agent as the puzzle sees it (sanitize_text_field(), truncated). Returns
 * null for input whose sanitization cannot be reproduced without WordPress; the
 * caller then lets the puzzle decide.
 */
function delonixpe_sbp_user_agent() {
    $ua = delonixpe_request_user_agent();
    if ( false !== strpos( $ua, '<' ) || ( function_exists( 'mb_check_encoding' ) && ! mb_check_encoding( $ua, 'UTF-8' ) ) ) { return null; }
    $ua = trim( preg_replace( '/[\r\n\t ]+/', ' ', $ua ) );
    $found = false;
    while ( preg_match( '/%[a-f0-9]{2}/i', $ua, $match ) ) {
        $ua = str_replace( $match[0], '', $ua );
        $found = true;
    }
    if ( $found ) { $ua = trim( preg_replace( '/ +/', ' ', $ua ) ); }
    return substr( $ua, 0, 512 );
}

/** Same key as SBP_Utils::secret(); built from wp-config constants, never stored. */
function delonixpe_sbp_hmac( $value, $label = 'strong-bot-puzzle' ) {
    $key = defined( 'AUTH_KEY' ) ? AUTH_KEY : '';
    $salt = defined( 'AUTH_SALT' ) ? AUTH_SALT : '';
    return hash_hmac( 'sha256', (string) $value, hash( 'sha256', $key . '|' . $salt . '|' . $label ) );
}

/** Network hash matching DELOSEAG_Pro_Challenge / SBP_Utils::net_hash() without error silencing. */
function delonixpe_sbp_net_hash( $ip, $mode, $label = 'strong-bot-puzzle' ) {
    $prefix = array(
        'exact'   => array( 32, 128 ),
        'network' => array( 24, 64 ),
        'wide'    => array( 16, 32 ),
    );
    if ( ! isset( $prefix[ $mode ] ) ) { return 'any'; }
    $ip = (string) $ip;
    $bin = filter_var( $ip, FILTER_VALIDATE_IP ) ? inet_pton( $ip ) : false;
    if ( false === $bin ) { $bin = ''; }
    $bits = 4 === strlen( $bin ) ? $prefix[ $mode ][0] : $prefix[ $mode ][1];
    $net = '' === $bin ? '' : (string) substr( $bin, 0, intdiv( $bits, 8 ) );
    return substr( delonixpe_sbp_hmac( 'net|' . $mode . '|' . bin2hex( $net ), $label ), 0, 16 );
}

/** Validate the gate's v3 or network-bound v4 verification cookie before WordPress loads. */
function delonixpe_sbp_cookie_valid( $gate, $now = null ) {
    $name = (string) delonixpe_array_get( $gate, 'cookie', 'sbp_verified' );
    $parts = explode( '.', trim( delonixpe_cookie( $name ) ) );
    $now = $now === null ? time() : (int) $now;
    $ua = delonixpe_sbp_user_agent();
    if ( null === $ua ) { return false; }
    // Security Agent signs with its own label; a config written before that key existed is the old puzzle's.
    $label = (string) delonixpe_array_get( $gate, 'secret_label', 'strong-bot-puzzle' );
    $expected_ua = substr( delonixpe_sbp_hmac( 'ua|' . $ua, $label ), 0, 20 );
    $verify_all = ! empty( $gate['verify_all'] );

    if ( 6 === count( $parts ) && 'v4' === $parts[0] ) {
        list( , $expiry, $level, $net, $ua_hash, $sig ) = $parts;
        if ( $now > (int) $expiry || ! in_array( $level, array( 'h', 'p' ), true ) ) { return false; }
        if ( ! hash_equals( delonixpe_sbp_hmac( 'cookie|v4|' . $expiry . '|' . $level . '|' . $net . '|' . $ua_hash, $label ), (string) $sig ) ) { return false; }
        $bind = (string) delonixpe_array_get( $gate, 'verify_bind', 'wide' );
        if ( ! hash_equals( $expected_ua, (string) $ua_hash ) || ! hash_equals( delonixpe_sbp_net_hash( delonixpe_sbp_client_ip( $gate ), $bind, $label ), (string) $net ) ) { return false; }
        return 'h' === $level || ! $verify_all;
    }

    if ( 4 !== count( $parts ) || $verify_all ) { return false; }
    list( $version, $expiry, $ua_hash, $sig ) = $parts;
    if ( 'v3' !== $version || $now > (int) $expiry ) { return false; }
    if ( ! hash_equals( $expected_ua, (string) $ua_hash ) ) { return false; }
    return hash_equals( delonixpe_sbp_hmac( 'cookie|v3|' . $expiry . '|' . $ua_hash, $label ), (string) $sig );
}

/** A crawler the puzzle allows, on an IP its operator publishes. */
function delonixpe_sbp_verified_crawler( $gate ) {
    $ua = strtolower( delonixpe_request_user_agent() );
    if ( $ua === '' ) { return false; }
    foreach ( (array) delonixpe_array_get( $gate, 'crawlers', array() ) as $crawler ) {
        foreach ( (array) delonixpe_array_get( $crawler, 'needles', array() ) as $needle ) {
            if ( $needle !== '' && false !== strpos( $ua, (string) $needle ) ) {
                // A claimed crawler on any other IP is the puzzle's call (spoofing).
                return delonixpe_ip_in_ranges( delonixpe_sbp_client_ip( $gate ), (array) delonixpe_array_get( $crawler, 'ranges', array() ) );
            }
        }
    }
    return false;
}

/** May the early cache answer this request without the puzzle seeing it? */
function delonixpe_sbp_gate_allows( $gate ) {
    return delonixpe_sbp_cookie_valid( $gate ) || delonixpe_sbp_verified_crawler( $gate );
}

function delonixpe_device_bucket_from_user_agent($user_agent) {
    $ua = strtolower((string) $user_agent);
    if ($ua === '') { return 'desktop'; }

    // Explicit tablets first: iPad/iPod-like tablet UAs and Android without the Mobile token.
    if (strpos($ua, 'ipad') !== false || strpos($ua, 'tablet') !== false || strpos($ua, 'kindle') !== false || strpos($ua, 'silk/') !== false) {
        return 'tablet';
    }
    if (strpos($ua, 'android') !== false && strpos($ua, 'mobile') === false) {
        return 'tablet';
    }

    // Phones and compact mobile browsers.
    if (preg_match('/iphone|ipod|android.*mobile|windows phone|iemobile|opera mini|opera mobi|mobile/', $ua)) {
        return 'mobile';
    }

    return 'desktop';
}

function delonixpe_sec_ch_ua_mobile() {
    $raw = (string) preg_replace( '/[^a-z0-9?]/', '', strtolower( delonixpe_server_text( 'HTTP_SEC_CH_UA_MOBILE' ) ) );
    if ( $raw === '?1' || $raw === '1' || $raw === 'true' ) { return true; }
    if ( $raw === '?0' || $raw === '0' || $raw === 'false' ) { return false; }
    return null;
}

function delonixpe_current_device_bucket() {
    // Not available in the early cache, which answers before WordPress loads.
    $forced = function_exists( 'apply_filters' ) ? (string) apply_filters( 'delonixpe_device_bucket', '' ) : '';
    if ( in_array( $forced, array( 'desktop', 'tablet', 'mobile' ), true ) ) { return $forced; }

    $bucket = delonixpe_device_bucket_from_user_agent( delonixpe_request_user_agent() );

    // The client hint only answers "is this a phone", so letting it decide the
    // bucket outright collapsed tablets into desktop and made every tablet row the
    // learner had collected unreachable. Use it to correct a desktop verdict and
    // nothing else, which also keeps the bucket stable between the hintless first
    // request and the hinted one.
    $hint = delonixpe_sec_ch_ua_mobile();
    if ( delonixpe_cdn_edge_mode() ) {
        // Edge mode drops User-Agent from Vary, so the bucket may not depend on it
        // any more or a shared cache would serve the wrong variant. Browsers that
        // never send the hint are treated as desktop; that is the trade the
        // setting exists to make.
        return true === $hint ? 'mobile' : 'desktop';
    }
    if ( true === $hint && 'desktop' === $bucket ) { $bucket = 'mobile'; }
    return $bucket;
}

function delonixpe_cdn_edge_mode() {
    // The early cache runs before WordPress and sets this from its own config so
    // both paths bucket a request identically; otherwise they would compute
    // different cache keys and the early cache could never hit its own entries.
    if ( defined( 'DELONIXPE_EARLY_CDN_EDGE_MODE' ) ) { return (bool) DELONIXPE_EARLY_CDN_EDGE_MODE; }
    return class_exists( 'DELONIXPE_Settings' ) && DELONIXPE_Settings::get( 'cdn_edge_mode' );
}

function delonixpe_page_cache_vary_header() {
    // Vary must describe what the body actually depends on. Safari and Firefox
    // never send Sec-CH-UA-Mobile, so while the user-agent fallback is live the
    // body is a function of User-Agent and omitting it would let a shared cache
    // hand mobile HTML to desktop visitors. Edge mode removes that dependency
    // instead of hiding it, which is what makes dropping it here honest.
    return delonixpe_cdn_edge_mode()
        ? 'Accept-Encoding, Sec-CH-UA-Mobile'
        : 'Accept-Encoding, Sec-CH-UA-Mobile, User-Agent';
}

function delonixpe_send_page_cache_hint_headers() {
    static $sent = false;
    if ( $sent || headers_sent() ) { return; }
    $sent = true;
    // Accept-CH is free: the hint simply arrives on the next navigation. Critical-CH
    // is not - it makes Chromium discard the in-flight response and reissue the
    // request, doubling TTFB on precisely the cold navigation the page cache exists
    // to make fast.
    header( 'Accept-CH: Sec-CH-UA-Mobile', false );
}

function delonixpe_page_cache_control_header($expires, $stale_until, $now = null) {
    $now = $now === null ? time() : (int) $now;
    $expires = (int) $expires;
    $stale_until = (int) $stale_until;
    $s_maxage = max(0, $expires - $now);
    $swr = $now <= $expires ? max(0, $stale_until - $expires) : max(0, $stale_until - $now);
    // Browsers must revalidate HTML. A browser max-age equal to the server TTL kept
    // the anonymous copy for up to a day: a visitor who logged in or commented kept
    // seeing the guest page, and an edit or a purge never reached a returning
    // visitor. Revalidation is a 304 from the early cache, answered before
    // WordPress loads, so it costs one round trip and almost no CPU.
    return 'public, max-age=0, must-revalidate, s-maxage=' . $s_maxage . ', stale-while-revalidate=' . $swr;
}

/**
 * Freshness of a cache entry, shared by the early cache and the fallback path so
 * both agree. $stale_before is the soft site-wide expiry: entries created before it
 * are stale, and stay servable for a stale window counted from that moment.
 *
 * @return string 'fresh', 'stale' or 'expired'.
 */
function delonixpe_cache_entry_state( $meta, $stale_before = 0, $now = null ) {
    $now = $now === null ? time() : (int) $now;
    $expires = (int) delonixpe_array_get( $meta, 'expires', 0 );
    $stale_until = (int) delonixpe_array_get( $meta, 'stale_until', $expires );
    $created = (int) delonixpe_array_get( $meta, 'created', 0 );
    $stale_before = (int) $stale_before;
    if ( $stale_before > 0 && $created > 0 && $created <= $stale_before ) {
        $window = max( 600, $stale_until - $expires );
        return $now <= max( $stale_until, $stale_before + $window ) ? 'stale' : 'expired';
    }
    if ( $now <= $expires ) { return 'fresh'; }
    return $now <= $stale_until ? 'stale' : 'expired';
}

/**
 * The meta a response should advertise for a given freshness state. An entry that
 * is stale only because of the soft site-wide expiry still has a future "expires",
 * and sending that as s-maxage told a CDN to keep the pre-change copy for hours.
 */
function delonixpe_effective_meta( $meta, $state, $stale_before = 0, $now = null ) {
    $now = $now === null ? time() : (int) $now;
    $meta = is_array( $meta ) ? $meta : array();
    if ( 'fresh' === $state ) { return $meta; }
    $expires = (int) delonixpe_array_get( $meta, 'expires', 0 );
    $stale_until = (int) delonixpe_array_get( $meta, 'stale_until', $expires );
    if ( (int) $stale_before > 0 ) {
        $stale_until = max( $stale_until, (int) $stale_before + max( 600, $stale_until - $expires ) );
    }
    $meta['expires'] = min( $expires, $now - 1 );
    $meta['stale_until'] = $stale_until;
    return $meta;
}

// Stable lock inodes live outside every purged tree. Never unlink these files.
function delonixpe_control_dir() {
    return WP_CONTENT_DIR . '/cache/delonix-performance/control';
}

function delonixpe_control_open($name) {
    $dir = delonixpe_control_dir();
    if (!delonixpe_mkdir($dir)) { return false; }
    return delonixpe_open($dir . '/' . $name, 'c+');
}

function delonixpe_cache_transaction($callback, $invalidate = false) {
    static $depth = 0;
    if ($depth) {
        if ($invalidate && !delonixpe_atomic_write(delonixpe_control_dir() . '/epoch', bin2hex(random_bytes(16)))) { return false; }
        return $callback();
    }
    $fh = delonixpe_control_open('publication.lock');
    if (!$fh || !flock($fh, LOCK_EX)) { if ($fh) { fclose($fh); } return false; }
    $depth++;
    try {
        if ($invalidate && !delonixpe_atomic_write(delonixpe_control_dir() . '/epoch', bin2hex(random_bytes(16)))) { return false; }
        return $callback();
    } finally { $depth--; flock($fh, LOCK_UN); fclose($fh); }
}

function delonixpe_cache_epoch() {
    $file = delonixpe_control_dir() . '/epoch';
    return is_file($file) ? (string) delonixpe_read($file) : '';
}

function delonixpe_claim_regen_lock($lock, $now = null) {
    if (isset($GLOBALS['delonixpe_regen_handles'][$lock])) { return true; }
    $fh = delonixpe_control_open('regen-' . sha1($lock) . '.lock');
    if (!$fh) { return false; }
    if (!flock($fh, LOCK_EX | LOCK_NB)) { fclose($fh); return false; }
    // epoch is replaced via atomic rename, so a plain read is atomic; put()
    // re-checks it under the publication lock before publishing.
    $epoch = delonixpe_cache_epoch();
    $GLOBALS['delonixpe_regen_handles'][$lock] = array($fh, $epoch);
    // PHP closes the handle after output-buffer shutdown. An early shutdown
    // callback would release it before WordPress publishes its captured HTML.
    return true;
}

function delonixpe_release_regen_lock($lock) {
    if (!isset($GLOBALS['delonixpe_regen_handles'][$lock])) { return; }
    $owned = $GLOBALS['delonixpe_regen_handles'][$lock];
    unset($GLOBALS['delonixpe_regen_handles'][$lock]);
    flock($owned[0], LOCK_UN);
    fclose($owned[0]);
}

/**
 * RFC 9110 Accept-Encoding check honoring quality values (q=0 explicitly rejects).
 */
function delonixpe_accepts_encoding($accept, $encoding) {
    $accept = strtolower(trim((string) $accept));
    $encoding = strtolower(trim((string) $encoding));
    if ($accept === '' || $encoding === '') { return false; }
    $wildcard_q = null;
    foreach (explode(',', $accept) as $part) {
        $segments = array_map('trim', explode(';', $part));
        $token = isset($segments[0]) ? $segments[0] : '';
        if ($token === '') { continue; }
        $q = 1.0;
        for ($i = 1, $n = count($segments); $i < $n; $i++) {
            if (preg_match('/^q\s*=\s*([0-9]+(?:\.[0-9]+)?)$/', $segments[$i], $m)) {
                $q = (float) $m[1];
                break;
            }
        }
        if ($token === $encoding) {
            return $q > 0.0;
        }
        if ($token === '*') {
            $wildcard_q = $q;
        }
    }
    return null !== $wildcard_q && $wildcard_q > 0.0;
}

// Copy one complete representation while publication/deletion is excluded.
// The response owns its bytes, so purging after this point cannot truncate it.
function delonixpe_cache_snapshot($base) {
    $fh = delonixpe_control_open('publication.lock');
    if (!$fh) { return false; }
    // Brief non-blocking retry so concurrent writers finishing a short rename
    // transaction do not turn cached hits into false misses and full renders.
    $locked = flock($fh, LOCK_SH | LOCK_NB);
    if (!$locked) {
        $deadline = microtime(true) + 0.15;
        do {
            usleep(5000);
            $locked = flock($fh, LOCK_SH | LOCK_NB);
        } while (!$locked && microtime(true) < $deadline);
    }
    if (!$locked) { fclose($fh); return false; }
    try {
        $meta = json_decode((string) delonixpe_read($base . '.json'), true);
        if (!is_array($meta) || !isset($meta['format']) || $meta['format'] !== 2) { return false; }
        $accept = delonixpe_php_compresses_output() ? '' : delonixpe_request_accept_encoding();
        $encoding = ''; $file = $base . '.html';
        foreach (array('br' => '.br', 'gzip' => '.gz') as $enc => $suffix) {
            if (delonixpe_accepts_encoding($accept, $enc) && is_file($file . $suffix)) { $encoding = $enc; $file .= $suffix; break; }
        }
        $body = delonixpe_read($file);
        if ($body === false || ($encoding === '' && strlen($body) !== (int) delonixpe_array_get($meta, 'bytes', -1))) { return false; }
        return array('meta' => $meta, 'body' => $body, 'encoding' => $encoding);
    } finally { flock($fh, LOCK_UN); fclose($fh); }
}

/** Directory holding one-file-per-key markers for background stale revalidation. */
function delonixpe_revalidate_dir() {
    return delonixpe_control_dir() . '/revalidate';
}

/** Queue a stale cache entry for background revalidation; deduped by exclusive create. */
function delonixpe_enqueue_revalidate($key, $url, $device = '') {
    $key = (string) $key;
    $url = (string) $url;
    if ($key === '' || $url === '') { return false; }
    $dir = delonixpe_revalidate_dir();
    if (!delonixpe_mkdir($dir)) { return false; }
    $file = $dir . '/' . sha1($key) . '.json';
    $fh = delonixpe_open($file, 'x');
    if (!$fh) { return false; }
    $payload = array(
        'key'    => $key,
        'url'    => $url,
        'device' => (string) $device,
        'queued' => time(),
    );
    $encoded = function_exists('wp_json_encode') ? wp_json_encode($payload) : json_encode($payload);
    if (is_string($encoded) && $encoded !== '') {
        fwrite($fh, $encoded);
    }
    fclose($fh);
    return true;
}

/** True when at least one background revalidation marker is waiting. */
function delonixpe_revalidate_has_pending() {
    $dir = delonixpe_revalidate_dir();
    if (!is_dir($dir)) { return false; }
    $names = delonixpe_scandir($dir);
    if (!is_array($names)) { return false; }
    foreach ($names as $name) {
        if (substr($name, -5) === '.json') { return true; }
    }
    return false;
}

/** Read and remove up to $limit pending revalidation markers. */
function delonixpe_drain_revalidate($limit = 50) {
    $dir = delonixpe_revalidate_dir();
    if (!is_dir($dir)) { return array(); }
    $names = delonixpe_scandir($dir);
    if (!is_array($names)) { return array(); }
    $limit = max(1, (int) $limit);
    $items = array();
    foreach ($names as $name) {
        if (count($items) >= $limit) { break; }
        if (substr($name, -5) !== '.json') { continue; }
        $file = $dir . '/' . $name;
        $raw = delonixpe_read($file);
        delonixpe_unlink($file);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($data) || empty($data['url']) || !is_string($data['url'])) { continue; }
        $items[] = array(
            'key'    => isset($data['key']) ? (string) $data['key'] : '',
            'url'    => $data['url'],
            'device' => isset($data['device']) ? (string) $data['device'] : '',
        );
    }
    return $items;
}

/**
 * The identity, gzip and brotli copies of a cached page are distinct
 * representations, so RFC 9110 requires distinct entity-tags. Sending one tag for
 * all three lets a shared cache pair a 304 with a stored body in an encoding the
 * client never negotiated, which arrives as binary garbage.
 *
 * When $encoding is passed from the selected snapshot, the tag reflects the exact
 * representation being served rather than guessing from Accept-Encoding alone.
 */
function delonixpe_representation_etag( $meta, $encoding = null ) {
    $etag = (string) delonixpe_array_get( is_array( $meta ) ? $meta : array(), 'etag', '' );
    if ( $etag === '' ) { return ''; }
    if ( null === $encoding ) {
        // When PHP compresses the output, the stored .br/.gz bodies are not what is sent.
        $accept = delonixpe_php_compresses_output() ? '' : delonixpe_request_accept_encoding();
        $encoding = delonixpe_accepts_encoding( $accept, 'br' ) ? 'br' : ( delonixpe_accepts_encoding( $accept, 'gzip' ) ? 'gzip' : '' );
    }
    $suffix = ( 'br' === $encoding ) ? '-br' : ( ( 'gzip' === $encoding ) ? '-gz' : '' );
    return $suffix === '' ? $etag : rtrim( $etag, '"' ) . $suffix . '"';
}

function delonixpe_if_none_match( $etag ) {
    $etag = (string) $etag;
    // An entity-tag is printable ASCII.
    $incoming = (string) preg_replace( '/[^\x20-\x7E]/', '', delonixpe_server_text( 'HTTP_IF_NONE_MATCH' ) );
    if ( $etag === '' || $incoming === '' ) { return false; }
    if ( trim( $incoming ) === '*' ) { return true; }
    foreach ( explode( ',', $incoming ) as $candidate ) {
        $candidate = trim( $candidate );
        if ( 0 === stripos( $candidate, 'W/' ) ) {
            $candidate = trim( substr( $candidate, 2 ) );
        }
        if ( $candidate === $etag ) { return true; }
    }
    return false;
}

/**
 * PHP compresses its own output (zlib.output_compression, or an ob_gzhandler
 * buffer). A precompressed .br/.gz body would then be compressed a second time
 * and the browser would show the inner layer as binary garbage, so cached pages
 * must be sent as plain HTML and left to PHP.
 */
function delonixpe_php_compresses_output() {
    $zlib = strtolower( trim( (string) ini_get( 'zlib.output_compression' ) ) );
    if ( '' !== $zlib && '0' !== $zlib && 'off' !== $zlib && 'false' !== $zlib ) {
        return true;
    }
    foreach ( (array) ob_list_handlers() as $handler ) {
        if ( 'ob_gzhandler' === $handler || 'zlib output compression' === $handler ) {
            return true;
        }
    }
    return false;
}

function delonixpe_send_page_cache_validators( $meta, $cache_status, $now = null, $encoding = null ) {
    if ( headers_sent() ) { return; }
    $meta = is_array( $meta ) ? $meta : array();
    $now  = $now === null ? time() : (int) $now;
    header( 'Vary: ' . delonixpe_page_cache_vary_header(), false );
    delonixpe_send_page_cache_hint_headers();
    header( 'Cache-Control: ' . delonixpe_page_cache_control_header(
        (int) delonixpe_array_get( $meta, 'expires', 0 ),
        (int) delonixpe_array_get( $meta, 'stale_until', 0 ),
        $now
    ) );
    $etag = delonixpe_representation_etag( $meta, $encoding );
    if ( $etag !== '' ) { header( 'ETag: ' . $etag, true ); }
    if ( $cache_status !== '' ) {
        header( 'Server-Timing: delonixpe;desc="' . preg_replace( '/[^A-Z0-9; _-]/i', '', $cache_status ) . '"', false );
        if ( delonixpe_debug_headers_enabled() ) {
            header( 'X-DelonixPE-Cache: ' . $cache_status );
        }
    }
    if ( isset( $meta['created'] ) && delonixpe_debug_headers_enabled() ) {
        header( 'X-DelonixPE-Created: ' . (int) $meta['created'] );
    }
}

function delonixpe_debug_headers_enabled() {
    // The early cache runs before WordPress and answers from its own config.
    if ( defined( 'DELONIXPE_EARLY_DEBUG_HEADERS' ) ) { return (bool) DELONIXPE_EARLY_DEBUG_HEADERS; }
    return class_exists( 'DELONIXPE_Settings' ) && DELONIXPE_Settings::get( 'debug_headers' );
}

/**
 * Footer args for the plugin's own front-end scripts. The defer pass runs on
 * wp_enqueue_scripts at priority 999 while these enqueue at 1000, so a strategy
 * applied there never reached them and the performance plugin was shipping the
 * only render-blocking scripts on the page. Declaring it at enqueue time removes
 * the ordering dependency. WordPress below 6.3 has no strategy support and
 * expects the plain in-footer boolean.
 */
function delonixpe_script_args() {
    if ( function_exists( 'get_bloginfo' ) && version_compare( get_bloginfo( 'version' ), '6.3', '>=' ) ) {
        return array( 'in_footer' => true, 'strategy' => 'defer' );
    }
    return true;
}

/**
 * Brotli bytes for cached HTML, or false when the PHP brotli extension is not
 * loaded. The plugin never shells out to a brotli binary: gzip is the fallback.
 */
function delonixpe_brotli_compress_bytes( $html ) {
    if ( ! function_exists( 'brotli_compress' ) ) { return false; }
    $br = brotli_compress( (string) $html, 5 );
    return ( false === $br || '' === $br ) ? false : $br;
}

function delonixpe_write_precompressed_sidecars( $file ) {
    // Nothing serves a .gz/.br sidecar until the encoding-negotiation htaccess
    // block is turned on, so writing them on a default install is pure waste.
    if ( ! delonixpe_precompressed_htaccess_enabled() ) { return false; }
    if ( ! is_file( $file ) || ! is_readable( $file ) ) { return false; }
    $ext = strtolower( (string) pathinfo( $file, PATHINFO_EXTENSION ) );
    if ( ! in_array( $ext, array( 'css', 'js' ), true ) ) { return false; }
    $do_gz = ! class_exists( 'DELONIXPE_Settings' ) || DELONIXPE_Settings::get( 'precompress_gzip' );
    $do_br = ! class_exists( 'DELONIXPE_Settings' ) || DELONIXPE_Settings::get( 'precompress_brotli' );
    if ( ! $do_gz && ! $do_br ) { return false; }
    $contents = delonixpe_read( $file );
    if ( $contents === false || $contents === '' ) { return false; }
    $mtime = (int) delonixpe_mtime( $file );
    $wrote = false;
    if ( $do_gz && function_exists( 'gzencode' ) ) {
        $gz_path = $file . '.gz';
        if ( ! is_file( $gz_path ) || (int) delonixpe_mtime( $gz_path ) < $mtime ) {
            $gz = gzencode( $contents, 9, defined( 'FORCE_GZIP' ) ? FORCE_GZIP : 31 );
            if ( $gz !== false && function_exists( 'delonixpe_atomic_write' ) ) {
                $wrote = delonixpe_atomic_write( $gz_path, $gz ) || $wrote;
            } elseif ( $gz !== false ) {
                $wrote = ( false !== file_put_contents( $gz_path, $gz ) ) || $wrote;
            }
        }
    }
    if ( $do_br ) {
        $br_path = $file . '.br';
        $skip_marker = $file . '.br.skip';
        // A marker newer than the source means brotli already failed for this
        // exact content -- without it, a host with no extension and no binary
        // re-shells-out for the same doomed compression on every page view.
        $skip_fresh = is_file( $skip_marker ) && (int) delonixpe_mtime( $skip_marker ) >= $mtime;
        if ( ! $skip_fresh && ( ! is_file( $br_path ) || (int) delonixpe_mtime( $br_path ) < $mtime ) ) {
            $br = delonixpe_brotli_compress_bytes( $contents );
            if ( $br !== false && function_exists( 'delonixpe_atomic_write' ) ) {
                $wrote = delonixpe_atomic_write( $br_path, $br ) || $wrote;
            } elseif ( $br !== false ) {
                $wrote = ( false !== file_put_contents( $br_path, $br ) ) || $wrote;
            }
            if ( $br === false ) {
                delonixpe_put( $skip_marker, '' );
            }
        }
    }
    return $wrote;
}

/**
 * Brotli has no PHP extension on most hosts, so compressing inline means
 * shelling out serially on the visitor's own request -- the first render
 * after a cache purge can add seconds of TTFB. Queuing defers the work to a
 * background cron batch instead.
 */
function delonixpe_queue_precompress( $file ) {
    if ( ! delonixpe_precompressed_htaccess_enabled() ) { return; }
    $mtime = (int) delonixpe_mtime( $file );
    $has_gz = is_file( $file . '.gz' ) && (int) delonixpe_mtime( $file . '.gz' ) >= $mtime;
    // A host without brotli never produces a .br, only the skip marker. Counting
    // the marker as settled is what stops every asset being re-queued after each
    // batch drains, which would trade the old exec loop for an option-write loop.
    $has_br = ( is_file( $file . '.br' ) && (int) delonixpe_mtime( $file . '.br' ) >= $mtime )
        || ( is_file( $file . '.br.skip' ) && (int) delonixpe_mtime( $file . '.br.skip' ) >= $mtime );
    if ( $has_gz && $has_br ) {
        return;
    }
    if ( ! function_exists( 'get_option' ) || ! function_exists( 'update_option' ) ) { return; }
    $queue = get_option( 'delonixpe_precompress_queue', array() );
    if ( ! is_array( $queue ) ) { $queue = array(); }
    if ( ! in_array( $file, $queue, true ) ) {
        if ( count( $queue ) >= 200 ) {
            // Full queue: the assets are content-hashed and immutable, so a
            // dropped entry is simply re-queued next time it is mirrored.
            return;
        }
        $queue[] = $file;
        update_option( 'delonixpe_precompress_queue', $queue, false );
    }
    if ( function_exists( 'wp_next_scheduled' ) && function_exists( 'wp_schedule_single_event' )
        && ! wp_next_scheduled( 'delonixpe_precompress_batch' )
    ) {
        wp_schedule_single_event( time() + 30, 'delonixpe_precompress_batch' );
    }
}

function delonixpe_run_precompress_batch() {
    if ( ! function_exists( 'get_option' ) || ! function_exists( 'update_option' ) ) { return; }
    $queue = get_option( 'delonixpe_precompress_queue', array() );
    if ( ! is_array( $queue ) || ! $queue ) { return; }
    $batch = array_splice( $queue, 0, 20 );
    update_option( 'delonixpe_precompress_queue', $queue, false );
    foreach ( $batch as $path ) {
        delonixpe_write_precompressed_sidecars( $path );
    }
    if ( $queue && function_exists( 'wp_next_scheduled' ) && function_exists( 'wp_schedule_single_event' )
        && ! wp_next_scheduled( 'delonixpe_precompress_batch' )
    ) {
        wp_schedule_single_event( time() + 30, 'delonixpe_precompress_batch' );
    }
}

/**
 * Apache aborts a request with 500 when an .htaccess contains a directive the
 * enclosing AllowOverride does not permit. <IfModule> does not protect against
 * that: it only tests whether the module is loaded, not whether the directive
 * is allowed here. RewriteEngine/RewriteRule/ForceType need FileInfo and
 * <FilesMatch> needs All, and plenty of managed hosts grant neither inside
 * wp-content. Because Local Edge serves every stylesheet, script, font and
 * image from this directory, an unusable directive there takes the whole front
 * end down at once, so encoding negotiation stays opt-in and the default file
 * is limited to the header/expiry directives that shipped safely before.
 */
function delonixpe_assets_htaccess() {
    $htaccess = "<IfModule mod_headers.c>\n"
        . "Header set Cache-Control \"public, max-age=31536000, immutable\"\n"
        . "Header set Access-Control-Allow-Origin \"*\"\n"
        . "Header append Vary Accept-Encoding\n"
        . "</IfModule>\n"
        . "<IfModule mod_expires.c>\n"
        . "ExpiresActive On\n"
        . "ExpiresDefault \"access plus 1 year\"\n"
        . "</IfModule>\n";

    if ( ! delonixpe_precompressed_htaccess_enabled() ) {
        return $htaccess;
    }

    return $htaccess
        . "<IfModule mod_mime.c>\n"
        . "RemoveLanguage .br\n"
        . "AddEncoding gzip .gz\n"
        . "AddEncoding br .br\n"
        . "</IfModule>\n"
        . "<IfModule mod_setenvif.c>\n"
        . "SetEnvIfNoCase Request_URI \"\\.(?:css|js)\\.(?:gz|br)$\" no-gzip=1\n"
        . "</IfModule>\n"
        . "<IfModule mod_rewrite.c>\n"
        . "RewriteEngine On\n"
        . "RewriteCond %{HTTP:Accept-Encoding} br\n"
        . "RewriteCond %{REQUEST_FILENAME}.br -s\n"
        . "RewriteRule ^(.+)$ $1.br [L,E=no-gzip:1]\n"
        . "RewriteCond %{HTTP:Accept-Encoding} gzip\n"
        . "RewriteCond %{REQUEST_FILENAME}.gz -s\n"
        . "RewriteRule ^(.+)$ $1.gz [L,E=no-gzip:1]\n"
        . "</IfModule>\n"
        . "<FilesMatch \"\\.css\\.(?:gz|br)$\">\n"
        . "ForceType \"text/css; charset=UTF-8\"\n"
        . "<IfModule mod_headers.c>\nHeader set Content-Type \"text/css; charset=UTF-8\"\n</IfModule>\n"
        . "</FilesMatch>\n"
        . "<FilesMatch \"\\.js\\.(?:gz|br)$\">\n"
        . "ForceType \"application/javascript; charset=UTF-8\"\n"
        . "<IfModule mod_headers.c>\nHeader set Content-Type \"application/javascript; charset=UTF-8\"\n</IfModule>\n"
        . "</FilesMatch>\n";
}

function delonixpe_precompressed_htaccess_enabled() {
    if ( ! class_exists( 'DELONIXPE_Settings' ) ) { return false; }
    return (bool) DELONIXPE_Settings::get( 'precompress_htaccess', 0 );
}

/**
 * Pixel size of a local image, read at most once per request. getimagesize()
 * only parses the header, which is cheaper than the transient this used to go
 * through: without a persistent object cache that was a wp_options query per
 * image per render, plus an insert for every image not seen before.
 *
 * @return array|false array( width, height, 'mime' => string ) or false.
 */
function delonixpe_image_size( $path ) {
    static $memo = array();
    $path = (string) $path;
    if ( $path === '' ) { return false; }
    if ( array_key_exists( $path, $memo ) ) { return $memo[ $path ]; }
    $size = is_file( $path ) ? delonixpe_getimagesize( $path ) : false;
    $result = ( $size && ! empty( $size[0] ) && ! empty( $size[1] ) )
        ? array( (int) $size[0], (int) $size[1], 'mime' => isset( $size['mime'] ) ? (string) $size['mime'] : '' )
        : false;
    if ( count( $memo ) > 2000 ) { $memo = array(); }
    // Remember hits only: a cron conversion can create the file later in the request.
    if ( false !== $result ) { $memo[ $path ] = $result; }
    return $result;
}

function delonixpe_cached_image_size( $path ) {
    $size = delonixpe_image_size( $path );
    return $size ? array( $size[0], $size[1] ) : false;
}

/**
 * A direct-method WP_Filesystem instance, or null when the class cannot be
 * loaded (the early-cache drop-in and the standalone test harness run without
 * wp-admin). A cache layer has to write synchronously during front-end
 * requests, so it cannot use a credential-prompting transport; the direct
 * method is what WP_Filesystem() itself picks when the files are owned by PHP.
 *
 * @return WP_Filesystem_Direct|null
 */
function delonixpe_filesystem() {
    static $fs = false;
    if ( false !== $fs ) { return $fs; }
    $fs = null;
    if ( ! class_exists( 'WP_Filesystem_Direct' ) && defined( 'ABSPATH' ) ) {
        $base   = ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
        $direct = ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
        if ( is_file( $base ) && is_file( $direct ) ) {
            require_once $base;
            require_once $direct;
        }
    }
    if ( class_exists( 'WP_Filesystem_Direct' ) ) {
        $fs = new WP_Filesystem_Direct( null );
    }
    return $fs;
}

/** Write a whole file through WP_Filesystem when available. */
function delonixpe_fs_put( $file, $contents, $mode = 0644 ) {
    $fs = delonixpe_filesystem();
    if ( $fs ) {
        return (bool) $fs->put_contents( $file, $contents, $mode );
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- fallback when wp-admin is not loadable (pre-bootstrap / test harness).
    if ( strlen((string) $contents) !== delonixpe_put( $file, $contents, LOCK_EX ) ) { return false; }
    delonixpe_attempt( static function () use ( $file, $mode ) { return chmod( $file, $mode ); } );
    return true;
}

/** Delete a file through WP_Filesystem when available. */
function delonixpe_fs_delete( $file ) {
    $fs = delonixpe_filesystem();
    return $fs ? (bool) $fs->delete( $file ) : delonixpe_unlink( $file );
}

/**
 * Write $contents to a sibling temp file next to $file and verify its byte length.
 * Returns the temp path on success, or false on failure (cleaning up on error).
 */
function delonixpe_write_temp($file, $contents) {
    $dir = dirname($file);
    if (!is_dir($dir) && !wp_mkdir_p($dir)) { return false; }
    $tmp = $file . '.' . uniqid('tmp', true);
    if (!delonixpe_fs_put($tmp, $contents, 0644)) { delonixpe_fs_delete($tmp); return false; }
    clearstatcache(true, $tmp);
    if (delonixpe_bytes($tmp) !== strlen((string) $contents)) { delonixpe_fs_delete($tmp); return false; }
    return $tmp;
}

/**
 * Write a temp file next to $file, then rename it into place. The rename has
 * to be PHP's own: WP_Filesystem::move() deletes the destination before
 * moving, which would leave wp-config.php, .htaccess or the cache drop-in
 * missing for concurrent requests.
 */
function delonixpe_atomic_write($file, $contents) {
    $tmp = delonixpe_write_temp($file, $contents);
    if ($tmp === false) { return false; }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- atomic replace, see above.
    if (delonixpe_rename($tmp, $file)) { return true; }
    delonixpe_fs_delete($tmp);
    return false;
}

function delonixpe_current_url_path() {
    $uri = delonixpe_request_uri();
    $parts = wp_parse_url($uri);
    return delonixpe_normalize_path(isset($parts['path']) ? $parts['path'] : '/');
}

function delonixpe_third_party_preconnect_origins( $html, $limit = 2 ) {
    $limit = max( 1, min( 2, (int) $limit ) );
    $slice = substr( (string) $html, 0, 100000 );
    if ( $slice === '' ) { return array(); }
    // Facade / lazy-load holders keep the real embed URL in data-src, and the
    // facade's <noscript> fallback repeats it. Those hosts must not be
    // preconnected until the visitor actually plays them.
    $stripped = preg_replace( array( '/\s+data-src\s*=\s*(["\']).*?\1/i', '#<noscript\b[^>]*>.*?</noscript>#is' ), '', $slice );
    // preg_replace returns null on a backtrack-limit failure. Passing that on as a
    // subject raises a deprecation, and the page output buffer is still open here,
    // so the warning text would be baked into the cached HTML.
    if ( is_string( $stripped ) ) { $slice = $stripped; }
    $home = function_exists( 'home_url' ) ? wp_parse_url( home_url( '/' ), PHP_URL_HOST ) : '';
    $home = strtolower( (string) $home );
    $counts = array();
    // Counting every https?:// occurrence also counted text that is never fetched.
    // An xmlns="http://www.w3.org/2000/svg" on each inline icon gave w3.org a higher
    // score than any real CDN, so the page opened a DNS+TCP+TLS handshake to a host
    // it never requests, spending the very connection budget preconnect exists to save.
    $never_fetched = array( 'www.w3.org', 'w3.org', 'schema.org', 'gmpg.org', 'purl.org', 'ogp.me' );
    if ( preg_match_all( '#\b(?:src|href|data-href)\s*=\s*["\']https?://([^/"\'\s<>]+)#i', $slice, $m ) ) {
        foreach ( $m[1] as $host ) {
            $host = strtolower( preg_replace( '/:\d+$/', '', (string) $host ) );
            if ( $host === '' || $host === $home ) { continue; }
            if ( in_array( $host, $never_fetched, true ) ) { continue; }
            if ( preg_match( '/^(localhost|127\.0\.0\.1|0\.0\.0\.0|\[::1\])$/', $host ) ) { continue; }
            $counts[ $host ] = isset( $counts[ $host ] ) ? $counts[ $host ] + 1 : 1;
        }
    }
    if ( ! $counts ) { return array(); }
    arsort( $counts, SORT_NUMERIC );
    return array_slice( array_keys( $counts ), 0, $limit );
}

function delonixpe_record_cwv_marker( $label = '' ) {
    $markers = get_option( 'delonixpe_cwv_markers', array() );
    if ( ! is_array( $markers ) ) {
        $markers = array();
    }
    $last = $markers ? end( $markers ) : null;
    $now  = time();
    if ( is_array( $last ) && ( $now - (int) delonixpe_array_get( $last, 'at', 0 ) ) < 60 ) {
        return $markers;
    }
    $markers[] = array(
        'at'      => $now,
        'label'   => substr( sanitize_text_field( (string) $label ), 0, 120 ),
        'version' => defined( 'DELONIXPE_VERSION' ) ? DELONIXPE_VERSION : '',
        'mode'    => class_exists( 'DELONIXPE_Settings' ) ? sanitize_key( (string) DELONIXPE_Settings::get( 'mode', '' ) ) : '',
    );
    if ( count( $markers ) > 20 ) {
        $markers = array_slice( $markers, -20 );
    }
    update_option( 'delonixpe_cwv_markers', array_values( $markers ), false );
    return $markers;
}

function delonixpe_latest_cwv_marker() {
    $markers = get_option( 'delonixpe_cwv_markers', array() );
    if ( ! is_array( $markers ) || ! $markers ) {
        return null;
    }
    $last = end( $markers );
    return is_array( $last ) ? $last : null;
}

function delonixpe_speculation_href_exclusions() {
    $patterns = array(
        '/*\\?*',
        '/wp-admin/*',
        '/wp-login.php',
        '/wp-login.php?*',
        '/xmlrpc.php',
        '/wp-json/*',
        '/feed/*',
    );
    $paths = class_exists( 'DELONIXPE_Settings' ) ? DELONIXPE_Settings::get( 'bypass_paths', array() ) : array();
    if ( class_exists( 'DELONIXPE_Compat' ) ) {
        $paths = DELONIXPE_Compat::extend_bypass_paths( (array) $paths );
    }
    foreach ( (array) $paths as $path ) {
        $path = delonixpe_normalize_path( $path );
        if ( $path === '/' || $path === '' ) {
            continue;
        }
        if ( strpos( $path, '?' ) !== false ) {
            continue;
        }
        // Speculation Rules use "*" where exclusion patterns use "(.*)".
        $path = str_replace( '(.*)', '*', $path );
        $trimmed    = function_exists( 'untrailingslashit' ) ? untrailingslashit( $path ) : rtrim( $path, '/' );
        $patterns[] = $trimmed;
        $patterns[] = $trimmed . '/*';
        $patterns[] = $trimmed . '\\?*';
        $patterns[] = $trimmed . '/*\\?*';
    }
    return array_values( array_unique( $patterns ) );
}

function delonixpe_speculation_rules_payload() {
    $prefetch = class_exists( 'DELONIXPE_Settings' ) ? (int) DELONIXPE_Settings::get( 'speculation_prefetch' ) : 0;
    $where = array(
        'and' => array(
            array( 'href_matches' => '/*' ),
        ),
    );
    foreach ( delonixpe_speculation_href_exclusions() as $pattern ) {
        $where['and'][] = array( 'not' => array( 'href_matches' => $pattern ) );
    }
    $rule = array(
        'source'    => 'document',
        'eagerness' => 'moderate',
        'where'     => $where,
    );
    $rules = array();
    if ( $prefetch ) {
        $rules['prefetch'] = array( $rule );
    }
    // Add-ons may add rule sets (for example 'prerender') built on the same document rule.
    return function_exists( 'apply_filters' ) ? (array) apply_filters( 'delonixpe_speculation_rules', $rules, $rule ) : $rules;
}

function delonixpe_speculation_rules_json() {
    $rules = delonixpe_speculation_rules_payload();
    if ( ! $rules ) {
        return '';
    }
    $json = function_exists( 'wp_json_encode' ) ? wp_json_encode( $rules ) : json_encode( $rules );
    return is_string( $json ) && $json !== '' && $json !== '[]' && $json !== '{}' ? $json : '';
}

function delonixpe_same_origin_url($url) {
    $parts = wp_parse_url($url);
    if (!$parts) { return false; }
    if (empty($parts['host'])) { return true; }
    $home = wp_parse_url(home_url('/'));
    return !empty($home['host']) && strtolower($parts['host']) === strtolower($home['host']);
}

function delonixpe_url_to_local_path( $url ) {
    // One render resolves the same image and stylesheet URLs many times over
    // (srcset, picture sources, dimensions, LCP guess), and each resolution is two
    // realpath() calls. The answer cannot change within a request.
    // Only hits are remembered: a cron job may create the file later in the same
    // request, and a remembered miss would hide it.
    static $memo = array();
    $memo_key = (string) $url;
    if ( isset( $memo[ $memo_key ] ) ) { return $memo[ $memo_key ]; }
    $resolved = delonixpe_url_to_local_path_uncached( $url );
    if ( false !== $resolved ) {
        if ( count( $memo ) > 2000 ) { $memo = array(); }
        $memo[ $memo_key ] = $resolved;
    }
    return $resolved;
}

function delonixpe_url_to_local_path_uncached( $url ) {
    if ( ! delonixpe_same_origin_url( $url ) ) {
        return false;
    }

    $parts = wp_parse_url( $url );
    if ( ! $parts || empty( $parts['path'] ) ) {
        return false;
    }

    $path = rawurldecode( (string) $parts['path'] );
    if ( false !== strpos( $path, "\0" ) || false !== strpos( $path, '\\' ) ) {
        return false;
    }

    $content = wp_parse_url( content_url( '/' ) );
    if ( ! empty( $content['path'] ) && 0 === strpos( $path, $content['path'] ) ) {
        $relative = ltrim( substr( $path, strlen( $content['path'] ) ), '/' );
        $root = realpath( WP_CONTENT_DIR );
        $candidate = realpath( WP_CONTENT_DIR . '/' . $relative );
    } else {
        $root = realpath( ABSPATH );
        $candidate = realpath( ABSPATH . ltrim( $path, '/' ) );
    }

    if ( ! $root || ! $candidate || ! is_file( $candidate ) ) {
        return false;
    }

    $root = trailingslashit( wp_normalize_path( $root ) );
    $candidate = wp_normalize_path( $candidate );
    if ( 0 !== strpos( $candidate, $root ) ) {
        return false;
    }

    return $candidate;
}

/**
 * A forwarded header is attacker-controlled unless something in front of PHP
 * guarantees it, so it is used only when an administrator named the header and,
 * optionally, the edge addresses allowed to set it. Without that configuration
 * this stays on REMOTE_ADDR exactly as before.
 */
function delonixpe_client_ip() {
    $remote = delonixpe_server_ip( 'REMOTE_ADDR' ) ?: '0.0.0.0';

    // Delonix Security Agent already resolves the visitor behind Cloudflare and
    // trusted proxies; one answer for both plugins beats two proxy settings.
    if ( class_exists( 'DELOSEAG_Utils' ) && class_exists( 'DELOSEAG_Security_Agent' ) ) {
        $ip = DELOSEAG_Utils::get_client_ip( DELOSEAG_Security_Agent::settings() );
        return filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : $remote;
    }

    if ( ! class_exists( 'DELONIXPE_Settings' ) ) { return $remote; }
    // Normalise on read rather than trusting whatever is stored: the value can
    // reach the option from an import or a filter without passing sanitize().
    $header = DELONIXPE_Settings::sanitize_proxy_header( DELONIXPE_Settings::get( 'trusted_proxy_header', '' ) );
    if ( ! $header ) { return $remote; }

    // When edge addresses or CIDR ranges are listed, anything else claiming to
    // be the proxy is just a visitor sending a header, and must not be believed.
    $trusted = (array) DELONIXPE_Settings::get( 'trusted_proxy_ips', array() );
    $trusted = array_filter( array_map( 'trim', $trusted ), 'strlen' );
    if ( $trusted && ! delonixpe_ip_in_ranges( $remote, $trusted ) ) { return $remote; }

    $key = 'HTTP_' . $header;
    $raw = delonixpe_server_text( $key );
    if ( '' === $raw ) { return $remote; }

    $strip_port = static function ( $value ) {
        $value = trim( (string) $value );
        if ( preg_match( '/^\[([^\]]+)\](?::\d+)?$/', $value, $m ) ) {
            return $m[1];
        }
        if ( substr_count( $value, ':' ) === 1 ) {
            return strstr( $value, ':', true );
        }
        return trim( $value, '[]' );
    };

    $hops = array_values( array_filter( array_map( $strip_port, explode( ',', $raw ) ), 'strlen' ) );
    if ( ! $hops ) { return $remote; }

    if ( 'X_FORWARDED_FOR' === $header && $trusted ) {
        // Walk right-to-left skipping trusted proxies so a spoofed leftmost
        // X-Forwarded-For entry cannot override the real client address.
        foreach ( array_reverse( $hops ) as $hop ) {
            if ( ! filter_var( $hop, FILTER_VALIDATE_IP ) ) { return $remote; }
            if ( ! delonixpe_ip_in_ranges( $hop, $trusted ) ) { return $hop; }
        }
        return filter_var( $hops[0], FILTER_VALIDATE_IP ) ? $hops[0] : $remote;
    }

    $candidate = $hops[0];
    return filter_var( $candidate, FILTER_VALIDATE_IP ) ? $candidate : $remote;
}

function delonixpe_get_client_ip_hash() {
    return hash_hmac( 'sha256', delonixpe_client_ip(), wp_salt( 'auth' ) );
}


/**
 * Resolve a Local Edge hash URL back to the upstream URL that entered this
 * plugin. The upstream may itself be a theme/CDN/cache-generated image; that is
 * intentional. DelonixPE optimizes the final upstream resource instead of
 * assuming every image still maps to a Media Library attachment.
 */
function delonixpe_asset_origin_url( $url ) {
    static $memo = array();
    $memo_key = (string) $url;
    if ( isset( $memo[ $memo_key ] ) ) { return $memo[ $memo_key ]; }
    if ( count( $memo ) > 2000 ) { $memo = array(); }
    $memo[ $memo_key ] = delonixpe_asset_origin_url_uncached( $url );
    return $memo[ $memo_key ];
}

function delonixpe_asset_origin_url_uncached( $url ) {
    $current = esc_url_raw( (string) $url );
    if ( ! $current || ! delonixpe_same_origin_url( $current ) ) { return $current; }

    for ( $i = 0; $i < 4; $i++ ) {
        $path = delonixpe_url_to_local_path( $current );
        if ( ! $path || ! is_file( $path ) ) { break; }
        $meta_file = $path . '.source.json';
        if ( ! is_file( $meta_file ) ) { break; }
        $decoded = json_decode( (string) delonixpe_read( $meta_file ), true );
        if ( ! is_array( $decoded ) ) { break; }
        $next = esc_url_raw( (string) delonixpe_array_get( $decoded, 'root_url', delonixpe_array_get( $decoded, 'source_url', '' ) ) );
        if ( ! $next || ! delonixpe_same_origin_url( $next ) || $next === $current ) { break; }
        $current = $next;
    }
    return $current;
}

function delonixpe_minify_css( $css ) {
    $css = (string) $css;

    // Protect literals the destructive passes below must never touch:
    // /*! bang comments, quoted strings, and url() payloads (quoted or
    // unquoted). A string can contain literal "url(" text and a url() can
    // contain a quoted string, so this is one left-to-right scan rather
    // than nested regexes -- same tokenizing style as delonixpe_minify_js()
    // in this file, and the same %%TOKEN%% swap-out/strtr() technique
    // DELONIXPE_Output_Optimizer::minify_html() uses for <pre>/<script>/etc.
    $preserve = array();
    $len = strlen( $css );
    $out = '';
    $i = 0;
    $ok = true;

    while ( $i < $len ) {
        $ch = $css[ $i ];

        // /*! kept */ and /* dropped */ -- find the literal terminator,
        // same boundary the original negative-lookahead regex used.
        if ( '/' === $ch && $i + 1 < $len && '*' === $css[ $i + 1 ] ) {
            $end = strpos( $css, '*/', $i + 2 );
            if ( false === $end ) { $ok = false; break; }
            $end += 2;
            $comment = substr( $css, $i, $end - $i );
            if ( isset( $comment[2] ) && '!' === $comment[2] ) {
                $key = '%%DPECSS' . count( $preserve ) . '%%';
                $preserve[ $key ] = $comment;
                $out .= $key;
            } else {
                $out .= $comment; // left as-is for the normal-comment regex below
            }
            $i = $end;
            continue;
        }

        // Quoted strings, honoring backslash escapes.
        if ( '"' === $ch || "'" === $ch ) {
            $quote = $ch;
            $j = $i + 1;
            $closed = false;
            while ( $j < $len ) {
                if ( '\\' === $css[ $j ] && $j + 1 < $len ) { $j += 2; continue; }
                if ( $css[ $j ] === $quote ) { $j++; $closed = true; break; }
                $j++;
            }
            if ( ! $closed ) { $ok = false; break; }
            $key = '%%DPECSS' . count( $preserve ) . '%%';
            $preserve[ $key ] = substr( $css, $i, $j - $i );
            $out .= $key;
            $i = $j;
            continue;
        }

        // url( ... ) -- quoted or unquoted payload. An unquoted url() can't
        // contain an unescaped ")", so scanning to the first one is correct;
        // a quoted payload inside it is skipped as a unit so a ")" or
        // whitespace in the string doesn't end the url() early.
        if ( ( 'u' === $ch || 'U' === $ch )
            && $i + 3 < $len
            && 0 === strncasecmp( substr( $css, $i, 4 ), 'url(', 4 )
            && ( 0 === $i || ! preg_match( '/[\w-]/', $css[ $i - 1 ] ) )
        ) {
            $j = $i + 4;
            $closed = false;
            while ( $j < $len ) {
                $c = $css[ $j ];
                if ( '\\' === $c && $j + 1 < $len ) { $j += 2; continue; }
                if ( '"' === $c || "'" === $c ) {
                    $q = $c; $j++;
                    $qclosed = false;
                    while ( $j < $len ) {
                        if ( '\\' === $css[ $j ] && $j + 1 < $len ) { $j += 2; continue; }
                        if ( $css[ $j ] === $q ) { $j++; $qclosed = true; break; }
                        $j++;
                    }
                    if ( ! $qclosed ) { break; }
                    continue;
                }
                if ( ')' === $c ) { $j++; $closed = true; break; }
                $j++;
            }
            if ( ! $closed ) { $ok = false; break; }
            $key = '%%DPECSS' . count( $preserve ) . '%%';
            $preserve[ $key ] = substr( $css, $i, $j - $i );
            $out .= $key;
            $i = $j;
            continue;
        }

        $out .= $ch;
        $i++;
    }

    if ( ! $ok ) {
        // Tokenizer couldn't find a terminator for a comment/string/url() --
        // bail out rather than risk shipping corrupted CSS.
        return trim( $css );
    }
    $css = $out;

    $css = preg_replace( '#/\\*(?!\\!)(.*?)\\*/#s', '', $css );
    // Preserve CSS custom-property space toggles (e.g. "--flag: ;") whose single
    // space value is semantically distinct from an empty/invalid declaration.
    $css = preg_replace_callback( '/(?<=[{;])(\s*--[\w-]+\s*:\s+)(?=[;}])/', static function ( $m ) use ( &$preserve ) {
        $prop = trim( preg_replace( '/\s+/', '', substr( $m[1], 0, strpos( $m[1], ':' ) ) ) );
        $key = '%%DPECSS' . count( $preserve ) . '%%';
        $preserve[ $key ] = $prop . ': ';
        return $key;
    }, $css );
    $css = preg_replace( '/\\s+/', ' ', $css );
    $css = preg_replace( '/\\s*([{};,>])\\s*/', '$1', $css );
    // Only the space after ":" can go. The space before it is the descendant
    // combinator in a selector: ".banner-image :is(img)" (an img inside) became
    // ".banner-image:is(img)" (the element itself is an img), and Woodmart's
    // banners lost their image and button rules.
    $css = preg_replace( '/:\\s+/', ':', $css );
    // Inside a declaration block (an innermost {...}, never a selector) the space
    // before ":" carries no meaning: "color :red" -> "color:red".
    $css = preg_replace_callback( '/\\{([^{}]*)\\}/', static function( $m ) {
        return '{' . preg_replace( '/\\s+:/', ':', $m[1] ) . '}';
    }, $css );
    $css = str_replace( ';}', '}', $css );

    // Zero lengths keep their unit. "0" is not a <length> inside calc() or in a
    // custom property that calc() reads: Elementor's "--dots-horizontal-offset:0px"
    // used in calc(50% + var(...)) became calc(50% + 0), an invalid value, and
    // every loop carousel lost its centered pagination.

    // Leading zero on decimals: "0.5" -> ".5".
    $css = preg_replace( '/(?<![\w])0\.(\d)/', '.$1', $css );

    // 6-digit hex colors where each channel is a repeated digit: #aabbcc -> #abc.
    $css = preg_replace_callback( '/#([0-9a-f])\1([0-9a-f])\2([0-9a-f])\3\b/i', static function( $m ) {
        return '#' . $m[1] . $m[2] . $m[3];
    }, $css );

    // Empty rule bodies left behind by earlier stripping passes, while keeping
    // @keyframes stops ("0%{}", "from{}", "to{}") intact.
    $css = preg_replace_callback( '/([^{}@;]+)\{\}/', static function ( $m ) {
        $sel = trim( $m[1] );
        if ( preg_match( '/^(?:from|to|\d+(?:\.\d+)?%)(?:\s*,\s*(?:from|to|\d+(?:\.\d+)?%))*$/i', $sel ) ) {
            return $m[0];
        }
        return '';
    }, $css );

    // %%DPECSSn%% placeholders contain no whitespace, braces, colons,
    // semicolons, commas, ">", ".", "#" or unit suffixes, so none of the
    // passes above can alter them -- safe to restore verbatim.
    return trim( strtr( $css, $preserve ) );
}

/**
 * A conservative, hand-rolled JavaScript minifier. Unlike a blind
 * find-and-replace, this tracks string/template-literal/regex-literal
 * boundaries character by character so comment/whitespace stripping never
 * touches text inside them. It intentionally sacrifices minification ratio
 * for correctness: line breaks are collapsed but never removed entirely
 * (protects ASI-dependent statements), and any input the tokenizer cannot
 * confidently parse to completion (e.g. an unterminated string) is returned
 * only whitespace-trimmed rather than risking corrupted output.
 */
function delonixpe_minify_js( $js ) {
    $js = (string) $js;
    $len = strlen( $js );
    if ( '' === trim( $js ) ) { return $js; }

    $regex_prev_chars = array(
        '(' => true, ',' => true, '=' => true, ':' => true, '[' => true, '!' => true,
        '&' => true, '|' => true, '?' => true, '{' => true, '}' => true, ';' => true,
        '+' => true, '-' => true, '*' => true, '%' => true, '~' => true, '^' => true,
        '<' => true, '>' => true,
    );
    $regex_prev_words = array(
        'return' => true, 'typeof' => true, 'case' => true, 'in' => true, 'of' => true,
        'new' => true, 'delete' => true, 'void' => true, 'throw' => true, 'yield' => true,
        'instanceof' => true, 'do' => true, 'else' => true,
    );

    $out = '';
    $i = 0;
    $stack = array( array( 'mode' => 'code', 'depth' => 0, 'from_template' => false ) );
    $last_token = '';
    $word_buf = '';

    $flush_word = function() use ( &$word_buf, &$last_token ) {
        if ( '' !== $word_buf ) { $last_token = $word_buf; $word_buf = ''; }
    };

    while ( $i < $len ) {
        $top =& $stack[ count( $stack ) - 1 ];
        $ch = $js[ $i ];

        if ( 'code' === $top['mode'] ) {
            if ( '/' === $ch && $i + 1 < $len && '/' === $js[ $i + 1 ] ) {
                $flush_word();
                $i += 2;
                while ( $i < $len && "\n" !== $js[ $i ] ) { $i++; }
                continue;
            }
            if ( '/' === $ch && $i + 1 < $len && '*' === $js[ $i + 1 ] ) {
                $flush_word();
                $i += 2;
                $closed = false;
                while ( $i < $len ) {
                    if ( '*' === $js[ $i ] && $i + 1 < $len && '/' === $js[ $i + 1 ] ) {
                        $i += 2;
                        $closed = true;
                        break;
                    }
                    $i++;
                }
                if ( ! $closed ) {
                    // Unterminated block comment -- bail to the safety net.
                    return trim( $js ) . "\n";
                }
                if ( '' !== $out && ' ' !== substr( $out, -1 ) && "\n" !== substr( $out, -1 ) ) { $out .= ' '; }
                continue;
            }
            if ( '"' === $ch || "'" === $ch ) {
                $flush_word();
                $stack[] = array( 'mode' => ( '"' === $ch ? 'dq' : 'sq' ), 'depth' => 0, 'from_template' => false );
                $out .= $ch; $last_token = $ch; $i++; continue;
            }
            if ( '`' === $ch ) {
                $flush_word();
                $stack[] = array( 'mode' => 'tpl', 'depth' => 0, 'from_template' => false );
                $out .= $ch; $last_token = $ch; $i++; continue;
            }
            if ( '}' === $ch && ! empty( $top['from_template'] ) && 0 === $top['depth'] ) {
                $flush_word();
                array_pop( $stack );
                $out .= $ch; $last_token = $ch; $i++; continue;
            }
            if ( '{' === $ch ) { $flush_word(); $top['depth']++; $out .= $ch; $last_token = $ch; $i++; continue; }
            if ( '}' === $ch ) { $flush_word(); $top['depth'] = max( 0, $top['depth'] - 1 ); $out .= $ch; $last_token = $ch; $i++; continue; }
            if ( '/' === $ch ) {
                $flush_word();
                $regex_ok = ( '' === $last_token ) || isset( $regex_prev_chars[ $last_token ] ) || isset( $regex_prev_words[ strtolower( $last_token ) ] );
                if ( $regex_ok ) {
                    $j = $i + 1; $in_class = false; $closed = false;
                    while ( $j < $len ) {
                        $c = $js[ $j ];
                        if ( '\\' === $c ) { $j += 2; continue; }
                        if ( '[' === $c ) { $in_class = true; }
                        elseif ( ']' === $c ) { $in_class = false; }
                        elseif ( '/' === $c && ! $in_class ) { $j++; $closed = true; break; }
                        elseif ( "\n" === $c ) { break; }
                        $j++;
                    }
                    if ( $closed ) {
                        while ( $j < $len && preg_match( '/[a-z]/i', $js[ $j ] ) ) { $j++; }
                        $out .= substr( $js, $i, $j - $i );
                        $last_token = '/';
                        $i = $j; continue;
                    }
                }
                $out .= $ch; $last_token = '/'; $i++; continue;
            }
            if ( ' ' === $ch || "\t" === $ch ) {
                $flush_word();
                $i++;
                while ( $i < $len && ( ' ' === $js[ $i ] || "\t" === $js[ $i ] ) ) { $i++; }
                if ( '' !== $out && "\n" !== substr( $out, -1 ) && ' ' !== substr( $out, -1 ) ) { $out .= ' '; }
                continue;
            }
            if ( "\n" === $ch || "\r" === $ch ) {
                $flush_word();
                $i++;
                while ( $i < $len && ( "\n" === $js[ $i ] || "\r" === $js[ $i ] || ' ' === $js[ $i ] || "\t" === $js[ $i ] ) ) { $i++; }
                $out = rtrim( $out, " \t" );
                if ( '' !== $out ) { $out .= "\n"; }
                continue;
            }
            if ( preg_match( '/[A-Za-z0-9_$]/', $ch ) ) {
                $word_buf .= $ch; $out .= $ch; $i++; continue;
            }
            if ( ( '+' === $ch || '-' === $ch ) && $i + 1 < $len && $js[ $i + 1 ] === $ch ) {
                // Keep ++ and -- as distinct tokens so postfix "a++ / b" is not mistaken for a regex.
                $flush_word();
                $out .= $ch . $ch;
                $last_token = $ch . $ch;
                $i += 2;
                continue;
            }
            $flush_word();
            $out .= $ch; $last_token = $ch; $i++; continue;
        }

        if ( 'dq' === $top['mode'] || 'sq' === $top['mode'] ) {
            $quote = ( 'dq' === $top['mode'] ) ? '"' : "'";
            if ( '\\' === $ch && $i + 1 < $len ) { $out .= $ch . $js[ $i + 1 ]; $i += 2; continue; }
            if ( $ch === $quote ) { array_pop( $stack ); $out .= $ch; $last_token = $ch; $i++; continue; }
            if ( "\n" === $ch ) { break; } // unterminated string literal -- bail to the safety net below
            $out .= $ch; $i++; continue;
        }

        if ( 'tpl' === $top['mode'] ) {
            if ( '\\' === $ch && $i + 1 < $len ) { $out .= $ch . $js[ $i + 1 ]; $i += 2; continue; }
            if ( '`' === $ch ) { array_pop( $stack ); $out .= $ch; $last_token = $ch; $i++; continue; }
            if ( '$' === $ch && $i + 1 < $len && '{' === $js[ $i + 1 ] ) {
                $out .= '${';
                $stack[] = array( 'mode' => 'code', 'depth' => 0, 'from_template' => true );
                $i += 2; $last_token = '{'; continue;
            }
            $out .= $ch; $i++; continue;
        }
    }

    // Safety net: if the tokenizer did not end back at a single top-level
    // code state, something (unterminated string/template/comment) was not
    // modeled correctly. Skip minification rather than risk shipping
    // corrupted JavaScript.
    if ( 1 !== count( $stack ) || 'code' !== $stack[0]['mode'] ) {
        return trim( $js ) . "\n";
    }

    return trim( $out ) . "\n";
}

/**
 * Give every @font-face a non-blocking font-display. Rules that already ask for
 * swap, fallback or optional are kept; auto and block (the invisible-text
 * period Lighthouse flags) become swap.
 */
function delonixpe_swap_font_display( $css ) {
	$out = preg_replace_callback( '/@font-face\s*\{([^}]*)\}/is', static function ( $m ) {
		if ( preg_match( '/font-display\s*:\s*(?:auto|block)\b/i', $m[1] ) ) {
			return '@font-face{' . preg_replace( '/font-display\s*:\s*(?:auto|block)\b/i', 'font-display:swap', $m[1] ) . '}';
		}
		if ( stripos( $m[1], 'font-display' ) !== false ) { return $m[0]; }
		return '@font-face{' . rtrim( trim( $m[1] ), ';' ) . ';font-display:swap}';
	}, (string) $css );
	return is_string( $out ) ? $out : $css;
}

/** True for a render an add-on asked to keep as the theme printed it; never cached or optimized. */
function delonixpe_is_plain_render() {
    return function_exists( 'apply_filters' ) && (bool) apply_filters( 'delonixpe_is_plain_render', false );
}

/** desktop, tablet or mobile; anything else (or empty) falls back to the current request's bucket. */
function delonixpe_normalize_device( $device = null ) {
    if ( $device === null || $device === '' ) {
        $device = function_exists( 'delonixpe_current_device_bucket' ) ? delonixpe_current_device_bucket() : 'desktop';
    }
    $device = strtolower( (string) $device );
    return in_array( $device, array( 'desktop', 'tablet', 'mobile' ), true ) ? $device : 'desktop';
}
