<?php
if (!defined('ABSPATH')) { exit; }

/**
 * Pages that must never be cached, found automatically.
 *
 * Hard-coded "/cart/" and "/checkout/" missed every shop whose pages are
 * translated or renamed ("/sabad-kharid/"), and said nothing about EDD,
 * membership or community plugins. The real page addresses are read from each
 * plugin's own settings, merged with the administrator's list, and stored in one
 * autoloaded option so the request path never computes permalinks.
 *
 * Stored shape: array( 'paths' => array( array( 'pattern' => '/cart/', 'source' => 'WooCommerce: cart' ), ... ),
 *                      'built' => time() )
 */
class DELONIXPE_Exclusions {
    const OPTION = 'delonixpe_auto_exclusions';

    /** Always excluded, whatever is installed. */
    public static function core_paths() {
        return array(
            '/wp-admin/'      => __( 'WordPress admin', 'delonix-performance-engine' ),
            '/wp-login.php'   => __( 'WordPress login', 'delonix-performance-engine' ),
            '/wp-json/'       => __( 'REST API', 'delonix-performance-engine' ),
            '/xmlrpc.php'     => __( 'XML-RPC', 'delonix-performance-engine' ),
            '/wp-cron.php'    => __( 'WP-Cron', 'delonix-performance-engine' ),
            '/wp-signup.php'  => __( 'Registration', 'delonix-performance-engine' ),
            '/wp-activate.php' => __( 'Registration', 'delonix-performance-engine' ),
            '?preview='       => __( 'Post preview', 'delonix-performance-engine' ),
            '?customize_changeset_uuid=' => __( 'Customizer preview', 'delonix-performance-engine' ),
            '?sbp=' => __( 'Bot puzzle verification endpoint', 'delonix-performance-engine' ),
            '?deloseag=' => __( 'Security Agent verification endpoint', 'delonix-performance-engine' ),
        );
    }

    /** Cookies that mean the visitor sees personal content. */
    public static function core_cookies() {
        return array(
            'wordpress_logged_in_', 'wordpress_sec_', 'wp-postpass_', 'comment_author_',
            'woocommerce_items_in_cart', 'woocommerce_cart_hash', 'wp_woocommerce_session_', 'woocommerce_recently_viewed',
            'edd_items_in_cart', 'PHPSESSID',
            // Delonix Behavior Intelligence (and pre-rebrand Imaginit Behavior Intelligence):
            // an administrator recording a session sees a toolbar.
            'delonix_bi_rec', 'imaginit_bi_rec',
        );
    }

    /**
     * Cookies that are known not to change the page and must not trigger the
     * "unknown cookie" bypass. sbp_ is Delonix Strong Bot Puzzle: its verified
     * marker is on every human visitor after the first page, so treating it as
     * unknown sent all of them past the cache.
     */
    public static function safe_cookie_prefixes() {
        return array(
            'sbp_',
            // Delonix Security Agent (the puzzle's successor) and Delonix / Imaginit
            // Behavior Intelligence's visitor and session IDs: same reason, same effect.
            'deloseag_', 'delonix_bi_vid', 'delonix_bi_sid', 'imaginit_bi_vid', 'imaginit_bi_sid',
            // Analytics and ad-network visitor IDs that scripts set on the first page
            // view. Treated as unknown, they sent every visitor's second page and
            // onward past the cache. None of them changes the HTML.
            // Yektanet / Gearbox (common on Iranian sites):
            'analytics_token', 'analytics_session_token', 'analytics_global_token', 'yektanet_', '_yngt', 'gearbox_ad_token',
            // Google Ads, Microsoft Clarity / Ads, Hotjar, Matomo, TikTok, LinkedIn:
            '_gcl_', '_clck', '_clsk', '_uetsid', '_uetvid', '_hjSession', '_hjid', '_hjFirstSeen', '_pk_id', '_pk_ses', '_ttp', 'li_fat_id',
            // WooCommerce order attribution (sourcebuster.js) sets sbjs_* on every
            // visitor's first page view; the Meta pixel sets _fbc after an ad click.
            '_ga', '_fbp', '_fbc', 'sbjs_',
        );
    }

    public function boot() {
        foreach (array('activated_plugin', 'deactivated_plugin', 'switch_theme', 'update_option_' . DELONIXPE_Settings::OPTION) as $hook) {
            add_action($hook, array(__CLASS__, 'rebuild'), 50, 0);
        }
        foreach (array('woocommerce_cart_page_id', 'woocommerce_checkout_page_id', 'woocommerce_myaccount_page_id', 'edd_settings', 'mepr_options', 'bp-pages', 'um_options', 'page_on_front') as $option) {
            add_action('update_option_' . $option, array(__CLASS__, 'rebuild'), 50, 0);
        }
        add_action('save_post_page', array($this, 'page_saved'), 50, 1);
    }

    /** A renamed account or checkout page moves its address. */
    public function page_saved($post_id) {
        foreach (self::all_pages() as $page) {
            if ((int) $page['id'] === (int) $post_id) { self::rebuild(); return; }
        }
    }

    /** @return array{paths: array, built: int} */
    public static function stored() {
        $stored = get_option(self::OPTION, array());
        if (!is_array($stored) || !isset($stored['paths'])) {
            $stored = self::rebuild();
        }
        return $stored;
    }

    private static function core_rows() {
        $paths = array();
        foreach (self::core_paths() as $pattern => $source) {
            $paths[] = array('pattern' => $pattern, 'source' => $source);
        }
        return $paths;
    }

    /**
     * Permalinks need $wp_rewrite, which WordPress creates after plugins_loaded.
     * Migrations and the filesystem self-heal run earlier than that, so a rebuild
     * requested then is moved to init, and the caller gets the list already
     * stored (or, the very first time, the core entries).
     */
    private static function too_early() {
        return defined('WPINC') && function_exists('did_action') && !did_action('init');
    }

    /** Patterns only: automatic plus the administrator's own. */
    public static function patterns($settings = null) {
        $settings = is_array($settings) ? $settings : DELONIXPE_Settings::all();
        $patterns = array();
        foreach (self::stored()['paths'] as $row) { $patterns[] = $row['pattern']; }
        foreach ((array) delonixpe_array_get($settings, 'bypass_paths', array()) as $pattern) { $patterns[] = (string) $pattern; }
        return array_values(array_unique(array_filter($patterns, 'strlen')));
    }

    public static function cookies($settings = null) {
        $settings = is_array($settings) ? $settings : DELONIXPE_Settings::all();
        return array_values(array_unique(array_filter(array_merge(self::core_cookies(), (array) delonixpe_array_get($settings, 'bypass_cookies', array())), 'strlen')));
    }

    public static function allowed_cookie_prefixes($settings = null) {
        $settings = is_array($settings) ? $settings : DELONIXPE_Settings::all();
        return array_values(array_unique(array_filter(array_merge((array) delonixpe_array_get($settings, 'allowed_cookie_prefixes', array()), self::safe_cookie_prefixes()), 'strlen')));
    }

    public static function rebuild() {
        if (self::too_early()) {
            if (!has_action('init', array(__CLASS__, 'rebuild'))) { add_action('init', array(__CLASS__, 'rebuild'), 1, 0); }
            $stored = get_option(self::OPTION, array());
            if (is_array($stored) && isset($stored['paths'])) { return $stored; }
            // Labels are translated, and translations cannot load before init.
            $core = array();
            foreach (array('/wp-admin/', '/wp-login.php', '/wp-json/', '/xmlrpc.php', '/wp-cron.php', '/wp-signup.php', '/wp-activate.php', '?preview=', '?customize_changeset_uuid=', '?sbp=', '?deloseag=') as $pattern) {
                $core[] = array('pattern' => $pattern, 'source' => '');
            }
            return array('paths' => $core, 'built' => 0, 'pending' => true);
        }
        $paths = self::core_rows();
        foreach (self::all_pages() as $page) {
            foreach (self::page_paths((int) $page['id']) as $path) {
                $paths[] = array('pattern' => $path, 'source' => $page['source']);
            }
        }
        if (class_exists('WooCommerce')) {
            foreach (array('?wc-ajax=', '?add-to-cart=', '/wc-api/', '?wc-api=') as $pattern) {
                $paths[] = array('pattern' => $pattern, 'source' => __( 'WooCommerce: cart actions', 'delonix-performance-engine' ));
            }
        }
        $seen = array();
        $unique = array();
        foreach ($paths as $row) {
            if ($row['pattern'] === '/' || isset($seen[$row['pattern']])) { continue; }
            $seen[$row['pattern']] = true;
            $unique[] = $row;
        }
        $previous = get_option(self::OPTION, array());
        $stored = array('paths' => $unique, 'built' => time());
        update_option(self::OPTION, $stored, true);
        // The early cache reads the list from its own config file.
        $changed = !is_array($previous) || !isset($previous['paths']) || $previous['paths'] !== $unique;
        if ($changed && class_exists('DELONIXPE_Dropin_Manager') && did_action('init')) {
            DELONIXPE_Dropin_Manager::sync_config();
        }
        return $stored;
    }

    /**
     * Personal or transactional pages of the plugins that are active.
     *
     * @return array<int, array{id:int, source:string}>
     */
    public static function all_pages() {
        $pages = array();
        $add = static function ($id, $source) use (&$pages) {
            $id = (int) $id;
            if ($id > 0) { $pages[] = array('id' => $id, 'source' => $source); }
        };

        if (function_exists('wc_get_page_id')) {
            $add(wc_get_page_id('cart'), __( 'WooCommerce: cart', 'delonix-performance-engine' ));
            $add(wc_get_page_id('checkout'), __( 'WooCommerce: checkout', 'delonix-performance-engine' ));
            $add(wc_get_page_id('myaccount'), __( 'WooCommerce: my account', 'delonix-performance-engine' ));
        }
        if (function_exists('edd_get_option')) {
            foreach (array('purchase_page' => 'checkout', 'success_page' => 'purchase confirmation', 'failure_page' => 'failed transaction', 'purchase_history_page' => 'purchase history') as $key => $label) {
                $add(edd_get_option($key, 0), 'Easy Digital Downloads: ' . $label);
            }
        }
        if (class_exists('MeprOptions')) {
            $mepr = MeprOptions::fetch();
            foreach (array('account_page_id' => 'account', 'login_page_id' => 'login', 'thankyou_page_id' => 'thank you') as $key => $label) {
                $add(isset($mepr->$key) ? $mepr->$key : 0, 'MemberPress: ' . $label);
            }
        }
        if (function_exists('pmpro_getOption')) {
            foreach (array('account', 'billing', 'cancel', 'checkout', 'confirmation', 'invoice', 'login', 'member_profile_edit') as $key) {
                $add(pmpro_getOption($key . '_page_id'), 'Paid Memberships Pro: ' . $key);
            }
        }
        if (function_exists('um_get_predefined_page_id')) {
            foreach (array('account', 'login', 'register', 'password-reset', 'logout') as $key) {
                $add(um_get_predefined_page_id($key), 'Ultimate Member: ' . $key);
            }
        }
        if (function_exists('learndash_get_page_id')) {
            $add(learndash_get_page_id('registration'), 'LearnDash: registration');
        }
        if (function_exists('bp_get_option')) {
            $bp_pages = (array) bp_get_option('bp-pages', array());
            foreach (array('activate', 'register', 'messages', 'notifications', 'settings') as $component) {
                if (!empty($bp_pages[$component])) { $add($bp_pages[$component], 'BuddyPress: ' . $component); }
            }
        }
        return apply_filters('delonixpe_auto_excluded_pages', $pages);
    }

    /** The page's path in every language WPML or Polylang knows about. */
    private static function page_paths($page_id) {
        $ids = array($page_id);
        if (function_exists('pll_get_post_translations')) {
            $ids = array_merge($ids, array_values((array) pll_get_post_translations($page_id)));
        }
        $languages = apply_filters('wpml_active_languages', null, array('skip_missing' => 0)); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core/WPML filter, not ours.
        if (is_array($languages)) {
            foreach (array_keys($languages) as $lang) {
                $translated = apply_filters('wpml_object_id', $page_id, 'page', false, $lang); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core/WPML filter, not ours.
                if ($translated) { $ids[] = (int) $translated; }
            }
        }
        $paths = array();
        foreach (array_unique(array_map('intval', $ids)) as $id) {
            // The front page's path is "/", which would exclude the whole site.
            if ($id <= 0 || $id === (int) get_option('page_on_front')) { continue; }
            $link = get_permalink($id);
            if (!$link) { continue; }
            $path = delonixpe_normalize_path((string) wp_parse_url($link, PHP_URL_PATH));
            if ($path !== '/') { $paths[] = trailingslashit($path); }
        }
        return $paths;
    }
}
