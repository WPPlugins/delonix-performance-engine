<?php
if (!defined('ABSPATH')) { exit; }
// phpcs:disable WordPress.WP.AlternativeFunctions -- cache and image files under wp-content are written directly for atomic renames and locking.

class DELONIXPE_Compat {
    public static function detect() {
        $found = array();
        if (defined('WP_ROCKET_VERSION')) { $found['wp-rocket'] = 'WP Rocket'; }
        if (defined('LSCWP_V')) { $found['litespeed-cache'] = 'LiteSpeed Cache'; }
        if (defined('W3TC_VERSION')) { $found['w3-total-cache'] = 'W3 Total Cache'; }
        if (defined('AUTOPTIMIZE_PLUGIN_VERSION')) { $found['autoptimize'] = 'Autoptimize'; }
        if (defined('NITROPACK_VERSION') || class_exists('NitroPack\WordPress\NitroPack')) { $found['nitropack'] = 'NitroPack'; }
        if (class_exists('WooCommerce')) { $found['woocommerce'] = 'WooCommerce'; }
        if (did_action('elementor/loaded') || defined('ELEMENTOR_VERSION')) { $found['elementor'] = 'Elementor'; }
        if (defined('DIVI_VERSION') || defined('ET_CORE_VERSION')) { $found['divi'] = 'Divi'; }
        if (defined('ICL_SITEPRESS_VERSION')) { $found['wpml'] = 'WPML'; }
        if (function_exists('pll_current_language')) { $found['polylang'] = 'Polylang'; }
        if (defined('DELOSEAG_VERSION')) { $found['delonix-security-agent'] = 'Delonix Security Agent'; }
        if (defined('SBP_VERSION') || class_exists('Strong_Bot_Puzzle')) { $found['strong-bot-puzzle'] = 'Delonix Strong Bot Puzzle'; }
        return $found;
    }

    public static function has_foreign_advanced_cache() {
        // Asked on every front-end request; the file cannot change mid-request.
        static $memo = array();
        $file = WP_CONTENT_DIR . '/advanced-cache.php';
        if (isset($memo[$file])) { return $memo[$file]; }
        if (!is_file($file)) { return $memo[$file] = false; }
        $head = (string) delonixpe_read($file, 2048);
        return $memo[$file] = self::is_foreign_dropin($head);
    }

    /**
     * Cache plugins whose advanced-cache.php outlives them. WP Rocket empties the
     * file on deactivation instead of deleting it, which used to block our drop-in
     * forever on any site migrating away from it.
     */
    public static function dropin_owners() {
        return array(
            // This plugin under its earlier names. Their drop-in points at a folder that
            // no longer exists once the site is updated, so the early cache silently never ran.
            'imagine-performance-engine/imagine-performance-engine.php'     => array('Imagine Performance Engine', array('Imagine Performance Engine')),
            'imagineit-performance-engine/imagineit-performance-engine.php' => array('Imagineit Performance Engine', array('Imagineit Performance Engine')),
            'wp-rocket/wp-rocket.php'                => array('WP Rocket', array('WP_ROCKET_ADVANCED_CACHE', 'WP Rocket')),
            'litespeed-cache/litespeed-cache.php'     => array('LiteSpeed Cache', array('LSCACHE_ADV_CACHE', 'litespeed-cache')),
            'w3-total-cache/w3-total-cache.php'       => array('W3 Total Cache', array('W3 Total Cache', 'W3TC')),
            'wp-super-cache/wp-cache.php'             => array('WP Super Cache', array('WP SUPER CACHE', 'wp-cache-phase1')),
            'cache-enabler/cache-enabler.php'         => array('Cache Enabler', array('Cache Enabler')),
            'wp-optimize/wp-optimize.php'             => array('WP-Optimize', array('WP-Optimize', 'WPO_ADVANCED_CACHE')),
            'wp-fastest-cache/wpFastestCache.php'     => array('WP Fastest Cache', array('WP Fastest Cache')),
        );
    }

    /** array(plugin basename, name) of the cache plugin that wrote this drop-in head, or null. */
    public static function dropin_owner($head) {
        foreach (self::dropin_owners() as $basename => $owner) {
            foreach ($owner[1] as $marker) {
                if (false !== stripos((string) $head, $marker)) { return array($basename, $owner[0]); }
            }
        }
        return null;
    }

    /** A drop-in with no PHP statements left in it (an emptied or comment-only file). */
    public static function dropin_is_empty($head) {
        $head = (string) $head;
        if ('' === trim($head)) { return true; }
        if (!function_exists('token_get_all')) { return false; }
        $inert = array(T_OPEN_TAG, T_CLOSE_TAG, T_COMMENT, T_DOC_COMMENT, T_WHITESPACE);
        // $head may stop inside a comment; close it, or the tokenizer warns.
        foreach (token_get_all($head . "\n/**/") as $token) {
            if (is_array($token) && in_array($token[0], $inert, true)) { continue; }
            if (is_array($token) && T_INLINE_HTML === $token[0] && '' === trim($token[1])) { continue; }
            return false;
        }
        return true;
    }

    public static function plugin_is_active($basename) {
        if (in_array($basename, (array) get_option('active_plugins', array()), true)) { return true; }
        if (function_exists('is_multisite') && is_multisite() && function_exists('get_site_option')) {
            return array_key_exists($basename, (array) get_site_option('active_sitewide_plugins', array()));
        }
        return false;
    }

    /**
     * Left behind by a cache plugin that is no longer running, or emptied: safe to
     * overwrite. A drop-in from an unknown author, or from a plugin that is still
     * active, is never touched.
     */
    public static function is_stale_dropin($head) {
        if (DELONIXPE_Dropin_Manager::is_our_dropin($head)) { return false; }
        if (self::dropin_is_empty($head)) { return true; }
        $owner = self::dropin_owner($head);
        return null !== $owner && !self::plugin_is_active($owner[0]);
    }

    /** Owned by something else that may still need it. */
    public static function is_foreign_dropin($head) {
        return !DELONIXPE_Dropin_Manager::is_our_dropin($head) && !self::is_stale_dropin($head);
    }

    public static function should_avoid_page_cache() {
        if (!DELONIXPE_Settings::get('compatibility_guard')) { return false; }
        return self::has_foreign_advanced_cache();
    }

    /** Kept for callers outside this plugin; the list now comes from DELONIXPE_Exclusions. */
    public static function extend_bypass_paths($paths) {
        return array_values(array_unique(array_merge((array) $paths, DELONIXPE_Exclusions::patterns(array('bypass_paths' => array())))));
    }

    /** Set while the puzzle is being deactivated: its constants are still defined in that request. */
    public static $guard_forced_off = false;
    /** Set while Security Agent Pro is being deactivated so verify_all falls back immediately. */
    public static $pro_guard_forced_off = false;

    public static function plugin_toggled($plugin) {
        $plugin = (string) $plugin;
        // Exact folder for Security Agent: its Pro add-on going away does not remove the gate.
        if ((0 === strpos($plugin, 'delonix-security-agent/') || false !== strpos($plugin, 'strong-bot-puzzle')) && 'deactivated_plugin' === current_action()) {
            self::$guard_forced_off = true;
        }
        if (0 === strpos($plugin, 'delonix-security-agent-pro/') && 'deactivated_plugin' === current_action()) {
            self::$pro_guard_forced_off = true;
        }
        DELONIXPE_Dropin_Manager::sync_config();
    }

    /**
     * The Delonix bot gate protecting this site: Security Agent, or its predecessor
     * Strong Bot Puzzle. Both use the same v3 cookie; only the names and the HMAC
     * label differ. Null when neither is loaded.
     */
    private static function guard() {
        if (defined('DELOSEAG_VERSION')) {
            return array(
                'settings' => 'deloseag_settings',
                'cookie'   => defined('DELOSEAG_COOKIE') ? (string) DELOSEAG_COOKIE : 'deloseag_verified',
                'ranges'   => 'deloseag_crawler_ranges',
                'crawlers' => 'DELOSEAG_Crawlers',
                'label'    => 'delonix-security-agent',
                'gate'     => true,
            );
        }
        if (defined('SBP_VERSION') || class_exists('Strong_Bot_Puzzle')) {
            return array(
                'settings' => 'sbp_settings',
                'cookie'   => defined('SBP_COOKIE') ? (string) SBP_COOKIE : 'sbp_verified',
                'ranges'   => 'sbp_crawler_ranges',
                'crawlers' => 'SBP_Crawlers',
                'label'    => 'strong-bot-puzzle',
                // The gate needs the v3 cookie format (3.0+); older builds keep the coarse bypass.
                'gate'     => defined('SBP_VERSION') && version_compare((string) SBP_VERSION, '3.0.0', '>='),
            );
        }
        return null;
    }

    public static function security_guard_active() {
        if (self::$guard_forced_off) { return false; }
        $guard = self::guard();
        if (!$guard) { return false; }
        $settings = get_option($guard['settings'], array());
        if (!is_array($settings)) { $settings = array(); }
        // The gate defaults to enabled; only an explicit disabled value turns this integration off.
        return !array_key_exists('enabled', $settings) || !empty($settings['enabled']);
    }

    /** Cloudflare edge ranges, the same list SBP_Utils::is_cloudflare_ip() uses. */
    public static function cloudflare_ranges() {
        return array(
            '173.245.48.0/20','103.21.244.0/22','103.22.200.0/22','103.31.4.0/22','141.101.64.0/18',
            '108.162.192.0/18','190.93.240.0/20','188.114.96.0/20','197.234.240.0/22','198.41.128.0/17',
            '162.158.0.0/15','104.16.0.0/13','104.24.0.0/14','172.64.0.0/13','131.0.72.0/22',
            '2400:cb00::/32','2606:4700::/32','2803:f800::/32','2405:b500::/32','2405:8100::/32',
            '2a06:98c0::/29','2c0f:f248::/32',
        );
    }

    /**
     * Early-cache gate config for Delonix Strong Bot Puzzle, built from the
     * puzzle's own settings and crawler IP lists. Contains no secret: the cookie
     * key is derived from wp-config constants at request time. Returns null when
     * the puzzle is not protecting the site.
     */
    /**
     * The gate needs the v3 cookie format (Delonix Strong Bot Puzzle 3.0+). Older
     * builds keep the coarse User-Agent/query bypass instead.
     */
    public static function sbp_gate_supported() {
        $guard = self::guard();
        return self::security_guard_active() && $guard && $guard['gate'];
    }

    public static function sbp_gate_config() {
        if (!self::sbp_gate_supported()) { return null; }
        $guard = self::guard();
        $crawlers_class = $guard['crawlers'];
        $sbp = get_option($guard['settings'], array());
        $sbp = is_array($sbp) ? $sbp : array();
        $proxies = preg_split('/[\r\n,]+/', (string) delonixpe_array_get($sbp, 'trusted_proxies', ''));
        $pro_guard = 'delonix-security-agent' === $guard['label']
            ? ( ! self::$pro_guard_forced_off && class_exists( 'DELOSEAG_Pro_License' ) && method_exists( 'DELOSEAG_Pro_License', 'is_pro' ) && DELOSEAG_Pro_License::is_pro() )
            : true;
        $verify_bind = (string) delonixpe_array_get( $sbp, 'verify_bind', 'wide' );
        if ( ! in_array( $verify_bind, array( 'wide', 'network', 'exact', 'off' ), true ) ) {
            $verify_bind = 'wide';
        }
        $gate = array(
            'cookie'           => $guard['cookie'],
            'secret_label'     => $guard['label'],
            'verify_all'       => $pro_guard && ! empty( $sbp['verify_all'] ),
            'verify_bind'      => $verify_bind,
            'trust_cloudflare' => !array_key_exists('trust_cloudflare', $sbp) || !empty($sbp['trust_cloudflare']),
            'trusted_proxies'  => array_values(array_filter(array_map('trim', (array) $proxies), static function ($ip) { return $ip !== '' && 0 !== strpos($ip, '#'); })),
            'proxy_header'     => (string) delonixpe_array_get($sbp, 'proxy_header', 'X-Forwarded-For'),
            'cloudflare'       => self::cloudflare_ranges(),
            'crawlers'         => array(),
        );
        // Only crawlers the puzzle verifies by IP, in categories it allows. Bots it
        // can only check by reverse DNS, or not at all, still go through the puzzle.
        if (class_exists($crawlers_class) && method_exists($crawlers_class, 'registry')) {
            $stored = get_option($guard['ranges'], array());
            $lists = is_array($stored) && isset($stored['lists']) && is_array($stored['lists']) ? $stored['lists'] : array();
            $allowed = array(
                'search' => true,
                'ai'     => !array_key_exists('allow_ai_bots', $sbp) || !empty($sbp['allow_ai_bots']),
                'seo'    => !array_key_exists('allow_seo_bots', $sbp) || !empty($sbp['allow_seo_bots']),
                'social' => !array_key_exists('allow_social_bots', $sbp) || !empty($sbp['allow_social_bots']),
            );
            foreach ((array) call_user_func(array($crawlers_class, 'registry')) as $id => $entry) {
                $category = (string) delonixpe_array_get($entry, 'category', '');
                if (empty($allowed[$category])) { continue; }
                $listed = !empty($lists[$id]) ? (array) $lists[$id] : array();
                $ranges = array_merge((array) delonixpe_array_get($entry, 'seed', array()), $listed);
                if (!$ranges) { continue; }
                $gate['crawlers'][] = array(
                    'needles' => array_values(array_map('strtolower', (array) delonixpe_array_get($entry, 'needles', array()))),
                    'ranges'  => array_values(array_unique(array_map('strval', $ranges))),
                );
            }
        }
        return $gate;
    }

    public static function security_bypass_query_keys($settings = null) {
        $settings = is_array($settings) ? $settings : DELONIXPE_Settings::all();
        $keys = (array) delonixpe_array_get($settings, 'security_bypass_query_keys', array());
        if (self::security_guard_active()) {
            $keys = array_merge($keys, array('gclid', 'gbraid', 'wbraid'));
        }
        $keys = array_map('strtolower', array_map('trim', $keys));
        return array_values(array_unique(array_filter($keys, 'strlen')));
    }

    public static function security_bypass_user_agents() {
        return self::security_guard_active() ? self::security_bypass_user_agents_list() : array();
    }

    public static function security_bypass_user_agents_list() {
        // Scripted clients only. Search-engine crawlers used to be on this list, which
        // sent every Googlebot/Bingbot fetch past the cache into a full render: the
        // heaviest crawl load on the site, and a slow TTFB that shrinks crawl budget.
        // The cached page is the same public HTML any visitor gets, so a client that
        // merely claims to be a crawler gains nothing from it; SBP still sees and
        // scores every request that misses the cache.
        return array(
            'curl/', 'wget/', 'python-requests', 'python-urllib', 'scrapy/', 'go-http-client',
            'libwww-perl', 'phantomjs', 'selenium', 'puppeteer', 'playwright', 'headlesschrome'
        );
    }

}
