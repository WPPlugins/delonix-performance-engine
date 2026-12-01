<?php
if (!defined('ABSPATH')) { exit; }
// phpcs:disable WordPress.WP.AlternativeFunctions -- cache and image files under wp-content are written directly for atomic renames and locking.

class DELONIXPE_Dropin_Manager {
    const WP_CACHE_MARKER = 'Added by Delonix Performance Engine';

    public static function dropin_path() { return WP_CONTENT_DIR . '/advanced-cache.php'; }

    /** Was this advanced-cache.php head written by this plugin? */
    public static function is_our_dropin( $head ) {
        return false !== strpos( (string) $head, 'Delonix Performance Engine' );
    }
    public static function config_path() { return WP_CONTENT_DIR . '/cache/delonix-performance/config.php'; }

    // The early drop-in reads one config.php shared by wp-content across an entire
    // multisite network, but DELONIXPE_Settings is per-site. With more than one site
    // on the network, whichever site last saved settings (bypass paths, security
    // guard, vary cookies, page_cache on/off) would silently apply to every other
    // site's pre-bootstrap cache. A network with exactly one site behaves exactly
    // like a normal single-site install, so it is not treated as unsafe.
    public static function multisite_unsafe() {
        return function_exists( 'is_multisite' ) && is_multisite()
            && function_exists( 'get_blog_count' ) && get_blog_count() > 1;
    }

    public static function wp_config_path() {
        $override = '';
        if ( function_exists( 'apply_filters' ) ) {
            $override = (string) apply_filters( 'delonixpe_wp_config_path', '' );
        }
        if ( $override !== '' ) {
            return $override;
        }
        if ( defined( 'ABSPATH' ) && is_string( ABSPATH ) && ABSPATH !== '' && is_file( ABSPATH . 'wp-config.php' ) ) {
            return ABSPATH . 'wp-config.php';
        }
        // WordPress allows wp-config.php one directory above ABSPATH when that
        // parent does not also contain wp-settings.php (shared-config layouts).
        if ( defined( 'ABSPATH' ) && is_string( ABSPATH ) && ABSPATH !== '' ) {
            $parent = dirname( rtrim( ABSPATH, '/\\' ) ) . '/wp-config.php';
            if ( is_file( $parent ) && ! is_file( dirname( $parent ) . '/wp-settings.php' ) ) {
                return $parent;
            }
        }
        return '';
    }

    public static function wp_cache_line() {
        return "define( 'WP_CACHE', true ); // " . self::WP_CACHE_MARKER;
    }

    /**
     * Inspect wp-config.php for WP_CACHE without relying on the runtime constant
     * (core may already have defined WP_CACHE as false via default-constants.php).
     *
     * @return array{path:string,exists:bool,writable:bool,has_define:bool,is_true:bool,managed_by_us:bool,contents:string}
     */
    public static function inspect_wp_config( $path = null ) {
        $path = $path !== null ? (string) $path : self::wp_config_path();
        $info = array(
            'path'          => $path,
            'exists'        => false,
            'writable'      => false,
            'has_define'    => false,
            'is_true'       => false,
            'managed_by_us' => false,
            'define_count'  => 0,
            'after_settings'=> false,
            'contents'      => '',
        );
        if ( $path === '' || ! is_file( $path ) ) {
            return $info;
        }
        $info['exists'] = true;
        $info['writable'] = is_writable( $path );
        $contents = (string) delonixpe_read( $path );
        $info['contents'] = $contents;
        if ( $contents === '' ) {
            return $info;
        }
        // PHP keeps the first define, so the first live one is what WordPress sees.
        // One placed after wp-settings.php is read only once the page is already
        // built, too late for advanced-cache.php.
        $settings_at = strpos( $contents, 'wp-settings.php' );
        $marker_re = '/define\s*\(\s*[\'"]WP_CACHE[\'"]\s*,\s*true\s*\)\s*;\s*\/\/\s*' . preg_quote( self::WP_CACHE_MARKER, '/' ) . '/i';
        if ( preg_match_all( '/define\s*\(\s*[\'"]WP_CACHE[\'"]\s*,\s*(true|false|1|0)\s*\)/i', $contents, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
            foreach ( $all as $m ) {
                $line_start = strrpos( substr( $contents, 0, $m[0][1] ), "\n" );
                $line_start_pos = false === $line_start ? 0 : $line_start + 1;
                $prefix = ltrim( substr( $contents, $line_start_pos, $m[0][1] - $line_start_pos ) );
                if ( '' !== $prefix && ( 0 === strpos( $prefix, '//' ) || 0 === strpos( $prefix, '#' ) || 0 === strpos( $prefix, '*' ) || 0 === strpos( $prefix, '/*' ) ) ) {
                    continue;
                }
                $info['define_count']++;
                if ( $info['has_define'] ) { continue; }
                $info['has_define'] = true;
                $val = strtolower( (string) $m[1][0] );
                $info['is_true'] = ( $val === 'true' || $val === '1' );
                $info['after_settings'] = false !== $settings_at && $m[0][1] > $settings_at;
                $line_end = strpos( $contents, "\n", $m[0][1] );
                $full_line = substr( $contents, $line_start_pos, false === $line_end ? strlen( $contents ) - $line_start_pos : $line_end - $line_start_pos );
                if ( $info['is_true'] && preg_match( $marker_re, $full_line ) ) {
                    $info['managed_by_us'] = true;
                }
            }
        }
        return $info;
    }

    /**
     * Ensure wp-config.php defines WP_CACHE as true so advanced-cache.php loads.
     *
     * @return true|WP_Error
     */
    public static function ensure_wp_cache() {
        $info = self::inspect_wp_config();
        if ( ! $info['exists'] ) {
            return new WP_Error( 'delonixpe_wp_config_missing', __( 'Could not locate wp-config.php to enable WP_CACHE.', 'delonix-performance-engine' ) );
        }
        if ( $info['managed_by_us'] || ( $info['has_define'] && $info['is_true'] ) ) {
            return true;
        }
        if ( $info['has_define'] && ! $info['is_true'] ) {
            return new WP_Error( 'delonixpe_wp_cache_false', __( 'WP_CACHE is defined as false in wp-config.php. Enable it manually or remove that define so Delonix Performance Engine can manage it.', 'delonix-performance-engine' ) );
        }
        if ( ! $info['writable'] ) {
            return new WP_Error( 'delonixpe_wp_config_not_writable', __( 'wp-config.php is not writable. Add define( \'WP_CACHE\', true ); before the “stop editing” line.', 'delonix-performance-engine' ) );
        }

        $contents = $info['contents'];
        $line     = self::wp_cache_line();
        $block    = "\n" . $line . "\n";
        $updated  = null;

        if ( preg_match( '/[ \t]*\/\*\s*That\'s all,\s*stop editing!.+?\*\//s', $contents, $m, PREG_OFFSET_CAPTURE ) ) {
            $pos = $m[0][1];
            $updated = substr( $contents, 0, $pos ) . $block . substr( $contents, $pos );
        } elseif ( preg_match( '/require(?:_once)?\s+ABSPATH\s*\.\s*[\'"]wp-settings\.php[\'"]\s*;/', $contents, $m, PREG_OFFSET_CAPTURE ) ) {
            $pos = $m[0][1];
            $updated = substr( $contents, 0, $pos ) . $block . substr( $contents, $pos );
        } else {
            $updated = rtrim( $contents ) . $block;
        }

        if ( ! function_exists( 'delonixpe_atomic_write' ) || ! delonixpe_atomic_write( $info['path'], $updated ) ) {
            return new WP_Error( 'delonixpe_wp_config_write_failed', __( 'Could not write WP_CACHE into wp-config.php.', 'delonix-performance-engine' ) );
        }
        return true;
    }

    /**
     * Remove only the WP_CACHE line this plugin previously inserted.
     *
     * @return true|WP_Error
     */
    public static function remove_wp_cache() {
        $info = self::inspect_wp_config();
        if ( ! $info['exists'] || ! $info['managed_by_us'] ) {
            return true;
        }
        if ( ! $info['writable'] ) {
            return new WP_Error( 'delonixpe_wp_config_not_writable', __( 'wp-config.php is not writable; could not remove the WP_CACHE define.', 'delonix-performance-engine' ) );
        }

        $updated = preg_replace(
            '/^[ \t]*define\s*\(\s*[\'"]WP_CACHE[\'"]\s*,\s*true\s*\)\s*;\s*\/\/\s*' . preg_quote( self::WP_CACHE_MARKER, '/' ) . '[ \t]*\r?\n?/m',
            '',
            $info['contents'],
            1
        );
        if ( ! is_string( $updated ) || $updated === $info['contents'] ) {
            return true;
        }
        if ( ! function_exists( 'delonixpe_atomic_write' ) || ! delonixpe_atomic_write( $info['path'], $updated ) ) {
            return new WP_Error( 'delonixpe_wp_config_write_failed', __( 'Could not update wp-config.php while removing WP_CACHE.', 'delonix-performance-engine' ) );
        }
        return true;
    }

    public static function install() {
        $store = new DELONIXPE_Cache_Store(); $store->ensure_dirs();
        $target = self::dropin_path();
        if (is_file($target)) {
            $head = (string) delonixpe_read($target, 2048);
            if (DELONIXPE_Compat::is_foreign_dropin($head)) { return new WP_Error( 'delonixpe_foreign_dropin', __( 'A different advanced-cache.php already exists.', 'delonix-performance-engine' ) ); }
        }
        $early = DELONIXPE_DIR . 'includes/early-cache.php';
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- writes a PHP string literal into the generated drop-in.
        $code = "<?php\n/** Delonix Performance Engine early cache drop-in. */\nif (!defined('ABSPATH')) { exit; }\n\$delonixpe_early = " . var_export($early, true) . ";\nif (is_file(\$delonixpe_early)) { require \$delonixpe_early; }\n";
        if (!delonixpe_atomic_write($target, $code)) { return new WP_Error( 'delonixpe_write_failed', __( 'Could not write wp-content/advanced-cache.php.', 'delonix-performance-engine' ) ); }
        self::sync_config();
        $wp_cache = self::ensure_wp_cache();
        if ( is_wp_error( $wp_cache ) ) {
            return $wp_cache;
        }
        return true;
    }

    public static function uninstall() {
        $target = self::dropin_path();
        if (is_file($target)) {
            $head = (string) delonixpe_read($target, 2048);
            if (self::is_our_dropin($head)) { delonixpe_unlink($target); }
        }
        self::remove_wp_cache();
    }

    public static function sync_config() {
        if (!defined('WP_CONTENT_DIR')) { return; }
        $store = new DELONIXPE_Cache_Store(); $store->ensure_dirs();
        $config = self::build_config($store);
        $payload = "<?php\nif ( ! defined( 'ABSPATH' ) ) { exit; }\nreturn " . var_export( $config, true ) . ";\n"; // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- writes the early-cache config as a PHP array that loads without WordPress.
        delonixpe_atomic_write( self::config_path(), $payload );
        // The early cache include()s this file on every request. Hosts running
        // OPcache without timestamp validation would otherwise keep the old config,
        // including the soft-expiry timestamp, until PHP restarts.
        if ( ! function_exists( 'wp_opcache_invalidate' ) ) { require_once ABSPATH . 'wp-admin/includes/file.php'; }
        wp_opcache_invalidate( self::config_path(), true );

        $legacy_json = WP_CONTENT_DIR . '/cache/delonix-performance/config.json';
        if ( is_file( $legacy_json ) ) {
            delonixpe_unlink( $legacy_json );
        }

        // The web-server rules are derived from the same config, so they change
        // whenever anything the early cache decides on changes.
        if ( class_exists( 'DELONIXPE_Server_Rewrite' ) ) {
            DELONIXPE_Server_Rewrite::sync( $config );
        }
    }

    /** The early-cache config array (also the input of DELONIXPE_Server_Rewrite). */
    public static function build_config($store = null) {
        $store = $store instanceof DELONIXPE_Cache_Store ? $store : new DELONIXPE_Cache_Store();
        $s = DELONIXPE_Settings::all();
        $config = array(
            'enabled'=>(bool)$s['page_cache'],
            'pages_dir'=>$store->pages_dir(),
            'locks_dir'=>$store->root() . '/locks',
            'stale_ttl'=>(int)$s['stale_ttl'],
            'cache_query_strings'=>(bool)$s['cache_query_strings'],
            'allowed_query_keys'=>array_values($s['allowed_query_keys']),
            'ignored_query_prefixes'=>array_values($s['ignored_query_prefixes']),
            'security_guard_enabled'=>DELONIXPE_Compat::security_guard_active(),
            'sbp_gate'=>DELONIXPE_Compat::sbp_gate_config(),
            'security_bypass_query_keys'=>DELONIXPE_Compat::security_bypass_query_keys($s),
            'security_bypass_user_agents'=>DELONIXPE_Compat::security_bypass_user_agents(),
            'security_bypass_empty_user_agent'=>DELONIXPE_Compat::security_guard_active(),
            // Retained for compatibility with older diagnostics; device separation is mandatory.
            'vary_mobile'=>true,
            'device_cache'=>'desktop-tablet-mobile',
            // 6: URL-shaped entry ids (pages/{host}/{path}/index*.html) instead of hashes.
            'cache_key_version'=>6,
            // Hosts this site answers on; any other Host header is not cached or served.
            'allowed_hosts'=>class_exists('DELONIXPE_Cache_Key') ? DELONIXPE_Cache_Key::allowed_hosts() : array(),
            'stale_before'=>(int) get_option('delonixpe_cache_stale_before', 0),
            'bypass_unknown_cookies'=>(bool)$s['bypass_unknown_cookies'],
            'allowed_cookie_prefixes'=>class_exists('DELONIXPE_Exclusions') ? DELONIXPE_Exclusions::allowed_cookie_prefixes($s) : array_values($s['allowed_cookie_prefixes']),
            'bypass_cookies'=>class_exists('DELONIXPE_Exclusions') ? DELONIXPE_Exclusions::cookies($s) : array(),
            'bypass_user_agents'=>array_values((array) $s['bypass_user_agents']),
            'vary_cookie_names'=>array_values($s['vary_cookie_names']),
            'bypass_paths'=>class_exists('DELONIXPE_Exclusions') ? DELONIXPE_Exclusions::patterns($s) : array_values($s['bypass_paths']),
            'debug_headers'=>(bool)$s['debug_headers'],
            // The early cache computes the device bucket before WordPress loads, so
            // it must see this flag or it would key on the user-agent fallback while
            // PHP keys on the hint alone and never hit its own entries.
            'cdn_edge_mode'=>(bool)delonixpe_array_get($s,'cdn_edge_mode',0),
        );
        return $config;
    }

    public static function status() {
        $dropin = self::dropin_path();
        $ours = false;
        $foreign = false; $stale = false; $owner = null;
        if (is_file($dropin)) {
            $dropin_head = (string) delonixpe_read($dropin, 2048);
            $ours = self::is_our_dropin($dropin_head);
            $foreign = DELONIXPE_Compat::is_foreign_dropin($dropin_head);
            $stale = DELONIXPE_Compat::is_stale_dropin($dropin_head);
            $owner = DELONIXPE_Compat::dropin_owner($dropin_head);
        }
        $wp_config = self::inspect_wp_config();
        return array(
            'wp_cache_defined' => defined('WP_CACHE') && WP_CACHE,
            'wp_cache_in_config' => ! empty( $wp_config['is_true'] ),
            'wp_cache_has_define' => ! empty( $wp_config['has_define'] ),
            'wp_cache_after_settings' => ! empty( $wp_config['after_settings'] ),
            'wp_cache_define_count' => (int) $wp_config['define_count'],
            'wp_cache_managed_by_us' => ! empty( $wp_config['managed_by_us'] ),
            'wp_config_writable' => ! empty( $wp_config['writable'] ),
            'dropin_exists' => is_file($dropin),
            'dropin_ours' => $ours,
            'foreign_dropin' => $foreign,
            'stale_dropin' => $stale,
            'dropin_owner' => $owner ? $owner[1] : '',
            'config_exists' => is_file(self::config_path()),
        );
    }
}
