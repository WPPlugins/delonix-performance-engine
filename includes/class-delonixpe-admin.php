<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class DELONIXPE_Admin {
    private $forced_ltr = null;
    private $switched_locale = false;

    protected $store;

    protected $pages = array(
        'delonix-performance',
        'delonix-performance-cache',
        'delonix-performance-media',
        'delonix-performance-diagnostics',
        'delonix-performance-settings',
    );

    public function __construct( DELONIXPE_Cache_Store $store ) {
        $this->store = $store;
    }

    public static function device_label( $device ) {
        $device = strtolower( (string) $device );
        if ( 'desktop' === $device ) {
            return __( 'Desktop', 'delonix-performance-engine' );
        }
        if ( 'tablet' === $device ) {
            return __( 'Tablet', 'delonix-performance-engine' );
        }
        if ( 'mobile' === $device ) {
            return __( 'Mobile', 'delonix-performance-engine' );
        }
        return __( 'Unknown', 'delonix-performance-engine' );
    }

    public function boot() {
        add_action( 'admin_menu', array( $this, 'menu' ) );
        add_action( 'admin_init', array( $this, 'privacy_policy_content' ) );
        add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
        add_filter( 'admin_body_class', array( $this, 'admin_body_class' ) );
        add_action( 'admin_post_delonixpe_save', array( $this, 'save' ) );
        add_action( 'admin_post_delonixpe_apply_preset', array( $this, 'apply_preset' ) );
        add_action( 'admin_post_delonixpe_purge', array( $this, 'purge' ) );
        add_action( 'admin_post_delonixpe_purge_cache_key', array( $this, 'purge_cache_key' ) );
        add_action( 'admin_post_delonixpe_purge_assets', array( $this, 'purge_assets' ) );
        add_action( 'admin_post_delonixpe_install_dropin', array( $this, 'install_dropin' ) );
        add_action( 'admin_post_delonixpe_warm', array( $this, 'warm' ) );
        add_action( 'admin_post_delonixpe_rocket_preview', array( $this, 'rocket_preview' ) );
        add_action( 'admin_post_delonixpe_rocket_apply', array( $this, 'rocket_apply' ) );
        add_action( 'admin_post_delonixpe_dismiss_promo', array( $this, 'dismiss_promo' ) );
        add_filter( 'plugin_action_links_' . DELONIXPE_BASENAME, array( $this, 'plugin_action_links' ) );
    }

    public function plugin_action_links( $links ) {
        $dashboard = '<a href="' . esc_url( $this->page_url( 'delonix-performance' ) ) . '">' . esc_html__( 'Dashboard', 'delonix-performance-engine' ) . '</a>';
        $settings = '<a href="' . esc_url( $this->page_url( 'delonix-performance-settings' ) ) . '">' . esc_html__( 'Settings', 'delonix-performance-engine' ) . '</a>';
        array_unshift( $links, $settings, $dashboard );
        return $links;
    }

    public function menu() {
        $capability = 'manage_options';
        $parent = 'delonix-performance';

        add_menu_page(
            __( 'Delonix Performance Engine', 'delonix-performance-engine' ),
            __( 'Performance', 'delonix-performance-engine' ),
            $capability,
            $parent,
            array( $this, 'render_dashboard' ),
            // The red mark is drawn by assets/admin-menu.css; a data-URI icon
            // would be recoloured to the admin scheme by WordPress.
            'none',
            58
        );

        add_submenu_page( $parent, __( 'Dashboard', 'delonix-performance-engine' ), __( 'Dashboard', 'delonix-performance-engine' ), $capability, $parent, array( $this, 'render_dashboard' ) );
        add_submenu_page( $parent, __( 'Cache', 'delonix-performance-engine' ), __( 'Cache', 'delonix-performance-engine' ), $capability, 'delonix-performance-cache', array( $this, 'render_cache' ) );
        add_submenu_page( $parent, __( 'Media Optimizer', 'delonix-performance-engine' ), __( 'Media Optimizer', 'delonix-performance-engine' ), $capability, 'delonix-performance-media', array( $this, 'render_media' ) );
        add_submenu_page( $parent, __( 'Diagnostics', 'delonix-performance-engine' ), __( 'Diagnostics', 'delonix-performance-engine' ), $capability, 'delonix-performance-diagnostics', array( $this, 'render_diagnostics' ) );
        add_submenu_page( $parent, __( 'Settings', 'delonix-performance-engine' ), __( 'Settings', 'delonix-performance-engine' ), $capability, 'delonix-performance-settings', array( $this, 'render_settings' ) );
    }

    public function admin_body_class( $classes ) {
        $page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- screen routing only; nothing is changed.
        if ( in_array( $page, $this->pages, true ) ) {
            $classes .= ' delonixpe-admin-screen';
            if ( $this->ui_forced_ltr() ) {
                $classes .= ' delonixpe-ltr';
            }
        }
        return $classes;
    }

    /**
     * The interface ships in English. In a right-to-left admin without a
     * translation for this plugin, mirroring English copy breaks reading order,
     * icons and numbers, so the plugin shell keeps a left-to-right layout.
     */
    protected function ui_forced_ltr() {
        if ( null === $this->forced_ltr ) {
            $this->forced_ltr = is_rtl() && ! is_textdomain_loaded( 'delonix-performance-engine' );
        }
        return $this->forced_ltr;
    }

    public function assets( $hook ) {
        // The top-level menu exists on every wp-admin screen, so its tiny icon
        // stylesheet must be available globally. The full UI remains page-scoped.
        wp_enqueue_style( 'delonixpe-admin-menu', DELONIXPE_URL . 'assets/admin-menu.css', array(), DELONIXPE_VERSION . '.' . (int) filemtime( DELONIXPE_DIR . 'assets/admin-menu.css' ) );

        $page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- screen routing only; nothing is changed.
        if ( ! in_array( $page, $this->pages, true ) ) {
            return;
        }

        wp_enqueue_style( 'delonixpe-admin', DELONIXPE_URL . 'assets/admin.css', array(), DELONIXPE_VERSION . '.' . (int) filemtime( DELONIXPE_DIR . 'assets/admin.css' ) );
        wp_enqueue_script( 'delonixpe-admin', DELONIXPE_URL . 'assets/admin.js', array(), DELONIXPE_VERSION, true );
        wp_localize_script(
            'delonixpe-admin',
            'delonixPerformanceAdmin',
            array(
                'ajaxUrl'    => admin_url( 'admin-ajax.php' ),
                'imageNonce' => wp_create_nonce( DELONIXPE_Images::AJAX_NONCE ),
                'strings'    => array(
                    'scan'              => __( 'Scan & optimize images', 'delonix-performance-engine' ),
                    'scanning'          => __( 'Scanning…', 'delonix-performance-engine' ),
                    'optimizing'        => __( 'Optimizing…', 'delonix-performance-engine' ),
                    'pause'             => __( 'Pause', 'delonix-performance-engine' ),
                    'paused'            => __( 'Paused', 'delonix-performance-engine' ),
                    'resume'            => __( 'Resume', 'delonix-performance-engine' ),
                    'runAgain'          => __( 'Run optimization again', 'delonix-performance-engine' ),
                    'noImages'          => __( 'No JPEG or PNG images were found in the Media Library.', 'delonix-performance-engine' ),
                    'alreadyOptimized'  => __( 'Already optimized — no rewrite needed.', 'delonix-performance-engine' ),
                    'confirmPurge'      => __( 'Purge the full page cache now?', 'delonix-performance-engine' ),
                    'confirmPurgeAsset' => __( 'Purge the Local Edge asset cache now?', 'delonix-performance-engine' ),
                    'requestFailed'     => __( 'The request failed.', 'delonix-performance-engine' ),
                ),
            )
        );

    }

    protected function deny() {
        wp_die(
            esc_html__( 'You are not allowed to manage these settings.', 'delonix-performance-engine' ),
            esc_html__( 'Access denied', 'delonix-performance-engine' ),
            array( 'response' => 403 )
        );
    }

    protected function page_url( $page, $notice = '' ) {
        $url = admin_url( 'admin.php?page=' . sanitize_key( $page ) );
        if ( $notice ) {
            $url = add_query_arg( 'delonixpe_notice', sanitize_key( $notice ), $url );
        }
        return $url;
    }

    public function save() {
        if ( ! current_user_can( 'manage_options' ) ) {
            $this->deny();
        }
        check_admin_referer( 'delonixpe_save' );
        // Cleaned here as text, then field by field in DELONIXPE_Settings::update().
        $settings = isset( $_POST['settings'] ) && is_array( $_POST['settings'] ) ? map_deep( wp_unslash( $_POST['settings'] ), 'sanitize_textarea_field' ) : array();
        // Add-ons read and sanitize their own non-text fields.
        $settings = (array) apply_filters( 'delonixpe_posted_settings', $settings );
        // The form edits the lifespan as amount + unit; convert before merging so the
        // stored cache_lifespan from current settings cannot override it.
        $settings = DELONIXPE_Settings::lifespan_to_ttl( $settings );
        $prepared = DELONIXPE_Settings::prepare_advanced_save( $settings, DELONIXPE_Settings::all() );
        DELONIXPE_Settings::update( $prepared );
        wp_safe_redirect( $this->page_url( 'delonix-performance-settings', 'saved' ) );
        exit;
    }

    public function apply_preset() {
        if ( ! current_user_can( 'manage_options' ) ) {
            $this->deny();
        }
        check_admin_referer( 'delonixpe_apply_preset' );
        $mode = isset( $_POST['preset'] ) ? sanitize_key( wp_unslash( $_POST['preset'] ) ) : '';
        $result = DELONIXPE_Settings::apply_preset( $mode );
        if ( ! is_wp_error( $result ) ) {
            $this->apply_preset_actions( $mode );
        }
        wp_safe_redirect( $this->page_url( 'delonix-performance', is_wp_error( $result ) ? 'preset-error' : 'preset-applied' ) );
        exit;
    }

    public function apply_preset_actions( $mode ) {
        $this->store->purge_all();
        DELONIXPE_Warmer::schedule_default( 1 );
        do_action( 'delonixpe_preset_applied', $mode );
    }

    public function purge() {
        if ( ! current_user_can( 'manage_options' ) ) {
            $this->deny();
        }
        check_admin_referer( 'delonixpe_purge' );
        $this->store->purge_all();
        wp_safe_redirect( $this->page_url( 'delonix-performance-cache', 'purged' ) );
        exit;
    }

    public function purge_cache_key() {
        if ( ! current_user_can( 'manage_options' ) ) {
            $this->deny();
        }
        // An entry id is a case-sensitive path ("example.com/blog/پست/index-https");
        // sanitize_text_field() would alter it, so it is checked against the strict
        // id grammar instead and refused unless it matches exactly.
        $key = isset( $_POST['cache_key'] ) ? (string) filter_var( wp_unslash( $_POST['cache_key'] ), FILTER_CALLBACK, array( 'options' => 'delonixpe_clean_text' ) ) : '';
        check_admin_referer( 'delonixpe_purge_cache_key_' . sha1( $key ) );
        if ( delonixpe_cache_id_is_valid( $key ) ) {
            $this->store->delete( $key );
        }
        wp_safe_redirect( $this->page_url( 'delonix-performance-cache', 'cache-entry-purged' ) );
        exit;
    }

    /** Hide the Security Agent card for the current user. */
    public function dismiss_promo() {
        if ( ! current_user_can( 'manage_options' ) ) {
            $this->deny();
        }
        check_admin_referer( 'delonixpe_dismiss_promo' );
        update_user_meta( get_current_user_id(), 'delonixpe_promo_dismissed', 1 );
        wp_safe_redirect( $this->page_url( 'delonix-performance' ) );
        exit;
    }

    public function purge_assets() {
        if ( ! current_user_can( 'manage_options' ) ) {
            $this->deny();
        }
        check_admin_referer( 'delonixpe_purge_assets' );
        $this->store->purge_assets();
        wp_safe_redirect( $this->page_url( 'delonix-performance-cache', 'assets-purged' ) );
        exit;
    }

    public function install_dropin() {
        if ( ! current_user_can( 'manage_options' ) ) {
            $this->deny();
        }
        check_admin_referer( 'delonixpe_install_dropin' );
        $result = DELONIXPE_Dropin_Manager::install();
        wp_safe_redirect( $this->page_url( 'delonix-performance-cache', is_wp_error( $result ) ? 'dropin-error' : 'dropin-installed' ) );
        exit;
    }

    public function warm() {
        if ( ! current_user_can( 'manage_options' ) ) {
            $this->deny();
        }
        check_admin_referer( 'delonixpe_warm' );
        DELONIXPE_Warmer::schedule_default();
        if ( method_exists( 'DELONIXPE_Warmer', 'schedule_home_buckets' ) ) {
            DELONIXPE_Warmer::schedule_home_buckets( 3 );
        }
        wp_safe_redirect( $this->page_url( 'delonix-performance-cache', 'warming' ) );
        exit;
    }

    protected function current_notice() {
        $notice = isset( $_GET['delonixpe_notice'] ) ? sanitize_key( wp_unslash( $_GET['delonixpe_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- selects which notice to show after a redirect; nothing is changed.
        $messages = array(
            'saved'               => array( 'success', __( 'Settings saved.', 'delonix-performance-engine' ) ),
            'preset-applied'      => array( 'success', __( 'Performance preset applied. Cache rebuild has been scheduled.', 'delonix-performance-engine' ) ),
            'preset-error'        => array( 'error', __( 'The selected preset could not be applied.', 'delonix-performance-engine' ) ),
            'purged'              => array( 'success', __( 'Page cache purged.', 'delonix-performance-engine' ) ),
            'cache-entry-purged'  => array( 'success', __( 'Cache entry purged.', 'delonix-performance-engine' ) ),
            'assets-purged'       => array( 'success', __( 'Local Edge assets purged.', 'delonix-performance-engine' ) ),
            'dropin-installed'    => array( 'success', __( 'Early-cache drop-in installed or refreshed.', 'delonix-performance-engine' ) ),
            'dropin-error'        => array( 'error', __( 'The early-cache drop-in could not be installed. Check file permissions and existing cache drop-ins.', 'delonix-performance-engine' ) ),
            'warming'             => array( 'success', __( 'Cache warmup has been scheduled.', 'delonix-performance-engine' ) ),
            'rocket-preview'      => array( 'success', __( 'WP Rocket settings read. Review the result below, then apply.', 'delonix-performance-engine' ) ),
            'rocket-applied'      => array( 'success', __( 'WP Rocket settings imported.', 'delonix-performance-engine' ) ),
            'rocket-error'        => array( 'error', __( 'That file is not a WP Rocket settings export.', 'delonix-performance-engine' ) ),
        );
        return isset( $messages[ $notice ] ) ? $messages[ $notice ] : array();
    }

    protected function nav_items() {
        return array(
            'delonix-performance'             => array( __( 'Dashboard', 'delonix-performance-engine' ), 'dashboard' ),
            'delonix-performance-cache'       => array( __( 'Cache', 'delonix-performance-engine' ), 'cache' ),
            'delonix-performance-media'       => array( __( 'Media', 'delonix-performance-engine' ), 'media' ),
            'delonix-performance-diagnostics' => array( __( 'Diagnostics', 'delonix-performance-engine' ), 'diagnostics' ),
            'delonix-performance-settings'    => array( __( 'Settings', 'delonix-performance-engine' ), 'settings' ),
        );
    }

    /**
     * The product mark on a 22px grid: a P and an E of equal width, each leaving
     * two fading copies of its stem behind it like a fast-moving object. Its
     * visual centre is (10, 10): MARK_VIEWBOX frames it, centred. Every place that draws the mark
     * (header logo, admin bar, menu icon in assets/admin-menu.css) uses this shape.
     */
    const MARK_VIEWBOX = '-2.2 -2.2 24.4 24.4';

    public static function mark_group( $fill = 'currentColor' ) {
        return '<g fill="' . esc_attr( $fill ) . '" transform="skewX(-9)"><path d="M1.6 4H2.7V16H1.6z" opacity=".55"/><path d="M.4 4H1V16H.4z" opacity=".28"/><path fill-rule="evenodd" d="M3.2 4H7.4a4 4 0 0 1 0 8H5.6v4H3.2zm2.4 2.3v3.4h1.8a1.7 1.7 0 0 0 0-3.4z"/><path d="M12.8 4H13.9V16H12.8z" opacity=".55"/><path d="M11.6 4H12.2V16H11.6z" opacity=".28"/><path d="M14.4 4H21V6.3H16.8V8.85H20.2V11.15H16.8V13.7H21V16H14.4z"/></g>';
    }

    /** Markup the icon, button, logo and metric helpers return; what wp_kses() lets through when they are printed. */
    const UI_HTML = array(
        'svg'            => array( 'class' => true, 'width' => true, 'height' => true, 'viewbox' => true, 'fill' => true, 'stroke' => true, 'stroke-width' => true, 'stroke-linecap' => true, 'stroke-linejoin' => true, 'aria-hidden' => true, 'focusable' => true ),
        'g'              => array( 'fill' => true, 'transform' => true ),
        'path'           => array( 'd' => true, 'fill' => true, 'fill-rule' => true, 'opacity' => true, 'stroke' => true ),
        'rect'           => array( 'x' => true, 'y' => true, 'width' => true, 'height' => true, 'rx' => true, 'ry' => true, 'fill' => true, 'stroke' => true, 'stroke-opacity' => true, 'stroke-width' => true, 'transform' => true ),
        'circle'         => array( 'cx' => true, 'cy' => true, 'r' => true, 'fill' => true ),
        'ellipse'        => array( 'cx' => true, 'cy' => true, 'rx' => true, 'ry' => true ),
        'line'           => array( 'x1' => true, 'x2' => true, 'y1' => true, 'y2' => true ),
        'polyline'       => array( 'points' => true ),
        'polygon'        => array( 'points' => true ),
        'defs'           => array(),
        'lineargradient' => array( 'id' => true, 'x1' => true, 'y1' => true, 'x2' => true, 'y2' => true, 'gradientunits' => true ),
        'stop'           => array( 'offset' => true, 'stop-color' => true ),
        'span'           => array( 'class' => true ),
        'b'              => array( 'class' => true ),
        'small'          => array(),
    );

    /**
     * Plugin warnings appear only where site health is looked at (Dashboard and
     * Plugins), never across the rest of wp-admin.
     */
    public static function may_show_notice() {
        $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
        return current_user_can( 'manage_options' ) && $screen && in_array( $screen->id, array( 'dashboard', 'plugins' ), true );
    }

    public static function logo_svg( $size = 36 ) {
        $id = 'dpe-g-' . wp_rand( 1000, 9999 );
        return '<svg class="delonixpe-mark" width="' . (int) $size . '" height="' . (int) $size . '" viewBox="0 0 64 64" aria-hidden="true" focusable="false"><defs><linearGradient id="' . $id . '" x1="0" y1="0" x2="64" y2="64" gradientUnits="userSpaceOnUse"><stop offset="0" stop-color="#FF5A4F"/><stop offset="1" stop-color="#D3201A"/></linearGradient></defs><rect width="64" height="64" rx="19" fill="url(#' . $id . ')"/><rect x="1" y="1" width="62" height="62" rx="18" fill="none" stroke="#fff" stroke-opacity=".18" stroke-width="2"/><g transform="translate(12 12) scale(2)">' . self::mark_group( '#fff' ) . '</g></svg>';
    }

    /**
     * Stroke icons (24px grid) from Lucide (https://lucide.dev, ISC license,
     * see assets/LUCIDE-LICENSE.txt), inlined so no icon font or CDN loads.
     */
    public static function icon( $name ) {
        $paths = array(
            'dashboard'     => '<rect width="7" height="9" x="3" y="3" rx="1"/><rect width="7" height="5" x="14" y="3" rx="1"/><rect width="7" height="9" x="14" y="12" rx="1"/><rect width="7" height="5" x="3" y="16" rx="1"/>', // layout-dashboard
            'optimizer'     => '<path d="m21.64 3.64-1.28-1.28a1.21 1.21 0 0 0-1.72 0L2.36 18.64a1.21 1.21 0 0 0 0 1.72l1.28 1.28a1.2 1.2 0 0 0 1.72 0L21.64 5.36a1.2 1.2 0 0 0 0-1.72"/><path d="m14 7 3 3"/><path d="M5 6v4"/><path d="M19 14v4"/><path d="M10 2v2"/><path d="M7 8H3"/><path d="M21 16h-4"/><path d="M11 3H9"/>', // wand-sparkles
            'cache'         => '<ellipse cx="12" cy="5" rx="9" ry="3"/><path d="M3 5V19A9 3 0 0 0 21 19V5"/><path d="M3 12A9 3 0 0 0 21 12"/>', // database
            'media'         => '<rect width="18" height="18" x="3" y="3" rx="2" ry="2"/><circle cx="9" cy="9" r="2"/><path d="m21 15-3.086-3.086a2 2 0 0 0-2.828 0L6 21"/>', // image
            'diagnostics'   => '<path d="M22 12h-2.48a2 2 0 0 0-1.93 1.46l-2.35 8.36a.25.25 0 0 1-.48 0L9.24 2.18a.25.25 0 0 0-.48 0l-2.35 8.36A2 2 0 0 1 4.49 12H2"/>', // activity
            'settings'      => '<path d="M10 5H3"/><path d="M12 19H3"/><path d="M14 3v4"/><path d="M16 17v4"/><path d="M21 12h-9"/><path d="M21 19h-5"/><path d="M21 5h-7"/><path d="M8 10v4"/><path d="M8 12H3"/>', // sliders-horizontal
            'delivery'      => '<path d="M15.914 4a1.5 1.5 0 00-2.474-1.561l-9 9A1.5 1.5 0 005.5 14h4.002a.5.5 0 01.471.666L8.086 20a1.5 1.5 0 002.475 1.56l9-9A1.5 1.5 0 0018.5 10h-3.997a.5.5 0 01-.472-.667z"/>', // zap
            'code'          => '<path d="m18 16 4-4-4-4"/><path d="m6 8-4 4 4 4"/><path d="m14.5 4-5 16"/>', // code-xml
            'font'          => '<path d="M12 4v16"/><path d="M4 7V5a1 1 0 0 1 1-1h14a1 1 0 0 1 1 1v2"/><path d="M9 20h6"/>', // type
            'shield'        => '<path d="M20 13c0 5-3.5 7.5-7.66 8.95a1 1 0 0 1-.67-.01C7.5 20.5 4 18 4 13V6a1 1 0 0 1 1-1c2 0 4.5-1.2 6.24-2.72a1.17 1.17 0 0 1 1.52 0C14.51 3.81 17 5 19 5a1 1 0 0 1 1 1z"/><path d="m9 12 2 2 4-4"/>', // shield-check
            'rules'         => '<path d="M3 5h.01"/><path d="M3 12h.01"/><path d="M3 19h.01"/><path d="M8 5h13"/><path d="M8 12h13"/><path d="M8 19h13"/>', // list
            'server'        => '<rect width="20" height="8" x="2" y="2" rx="2" ry="2"/><rect width="20" height="8" x="2" y="14" rx="2" ry="2"/><line x1="6" x2="6.01" y1="6" y2="6"/><line x1="6" x2="6.01" y1="18" y2="18"/>', // server
            'import'        => '<path d="M12 15V3"/><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><path d="m7 10 5 5 5-5"/>', // download
            'search'        => '<path d="m21 21-4.34-4.34"/><circle cx="11" cy="11" r="8"/>', // search
            'gauge'         => '<path d="m12 14 4-4"/><path d="M3.34 19a10 10 0 1 1 17.32 0"/>', // gauge
            'layers'        => '<path d="M12.83 2.18a2 2 0 0 0-1.66 0L2.6 6.08a1 1 0 0 0 0 1.83l8.58 3.91a2 2 0 0 0 1.66 0l8.58-3.9a1 1 0 0 0 0-1.83z"/><path d="M2 12a1 1 0 0 0 .58.91l8.6 3.91a2 2 0 0 0 1.65 0l8.58-3.9A1 1 0 0 0 22 12"/><path d="M2 17a1 1 0 0 0 .58.91l8.6 3.91a2 2 0 0 0 1.65 0l8.58-3.9A1 1 0 0 0 22 17"/>', // layers
            'image'         => '<rect width="18" height="18" x="3" y="3" rx="2" ry="2"/><circle cx="9" cy="9" r="2"/><path d="m21 15-3.086-3.086a2 2 0 0 0-2.828 0L6 21"/>', // image
            'profile'       => '<path d="M13 13.74a2 2 0 0 1-2 0L2.5 8.87a1 1 0 0 1 0-1.74L11 2.26a2 2 0 0 1 2 0l8.5 4.87a1 1 0 0 1 0 1.74z"/><path d="m20 14.285 1.5.845a1 1 0 0 1 0 1.74L13 21.74a2 2 0 0 1-2 0l-8.5-4.87a1 1 0 0 1 0-1.74l1.5-.845"/>', // layers-2
            'warm'          => '<path d="M12 3q1 4 4 6.5t3 5.5a1 1 0 0 1-14 0 5 5 0 0 1 1-3 1 1 0 0 0 5 0c0-2-1.5-3-1.5-5q0-2 2.5-4"/>', // flame
            'trash'         => '<path d="M10 11v6"/><path d="M14 11v6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6"/><path d="M3 6h18"/><path d="M8 6V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/>', // trash-2
            'refresh'       => '<path d="M3 12a9 9 0 0 1 9-9 9.75 9.75 0 0 1 6.74 2.74L21 8"/><path d="M21 3v5h-5"/><path d="M21 12a9 9 0 0 1-9 9 9.75 9.75 0 0 1-6.74-2.74L3 16"/><path d="M8 16H3v5"/>', // refresh-cw
            'check'         => '<path d="M20 6 9 17l-5-5"/>', // check
            'check-circle'  => '<circle cx="12" cy="12" r="10"/><path d="m16 9-5.5 5.5L8 12"/>', // circle-check
            'alert'         => '<circle cx="12" cy="12" r="10"/><line x1="12" x2="12" y1="8" y2="12"/><line x1="12" x2="12.01" y1="16" y2="16"/>', // circle-alert
            'external'      => '<path d="M7 7h10v10"/><path d="M7 17 17 7"/>', // arrow-up-right
            'configure'     => '<path d="M14 17H5"/><path d="M19 7h-9"/><circle cx="17" cy="17" r="3"/><circle cx="7" cy="7" r="3"/>', // settings-2
            'play'          => '<path d="M5 5a2 2 0 0 1 3.008-1.728l11.997 6.998a2 2 0 0 1 .003 3.458l-12 7A2 2 0 0 1 5 19z"/>', // play
            'stop'          => '<rect width="18" height="18" x="3" y="3" rx="2"/>', // square
            'pause'         => '<rect x="14" y="3" width="5" height="18" rx="1"/><rect x="5" y="3" width="5" height="18" rx="1"/>', // pause
            'scan'          => '<path d="M3 7V5a2 2 0 0 1 2-2h2"/><path d="M17 3h2a2 2 0 0 1 2 2v2"/><path d="M21 17v2a2 2 0 0 1-2 2h-2"/><path d="M7 21H5a2 2 0 0 1-2-2v-2"/><circle cx="12" cy="12" r="3"/><path d="m16 16-1.9-1.9"/>', // scan-search
            'sparkles'      => '<path d="M11.017 2.814a1 1 0 0 1 1.966 0l1.051 5.558a2 2 0 0 0 1.594 1.594l5.558 1.051a1 1 0 0 1 0 1.966l-5.558 1.051a2 2 0 0 0-1.594 1.594l-1.051 5.558a1 1 0 0 1-1.966 0l-1.051-5.558a2 2 0 0 0-1.594-1.594l-5.558-1.051a1 1 0 0 1 0-1.966l5.558-1.051a2 2 0 0 0 1.594-1.594z"/><path d="M20 2v4"/><path d="M22 4h-4"/><circle cx="4" cy="20" r="2"/>', // sparkles
            'images'        => '<path d="m22 11-1.296-1.296a2.4 2.4 0 0 0-3.408 0L11 16"/><path d="M4 8a2 2 0 0 0-2 2v10a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2"/><circle cx="13" cy="7" r="1" fill="currentColor"/><rect x="8" y="2" width="14" height="14" rx="2"/>', // images
            'hard-drive'    => '<path d="M10 16h.01"/><path d="M2.212 11.577a2 2 0 0 0-.212.896V18a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-5.527a2 2 0 0 0-.212-.896L18.55 5.11A2 2 0 0 0 16.76 4H7.24a2 2 0 0 0-1.79 1.11z"/><path d="M21.946 12.013H2.054"/><path d="M6 16h.01"/>', // hard-drive
            'trend-down'    => '<path d="M16 17h6v-6"/><path d="m22 17-8.5-8.5-5 5L2 7"/>', // trending-down
            'trend-up'      => '<path d="M16 7h6v6"/><path d="m22 7-8.5 8.5-5-5L2 17"/>', // trending-up
            'minus'         => '<path d="M5 12h14"/>', // minus
            'undo'          => '<path d="M3 12a9 9 0 1 0 9-9 9.75 9.75 0 0 0-6.74 2.74L3 8"/><path d="M3 3v5h5"/>', // rotate-ccw
            'save'          => '<path d="M15.2 3a2 2 0 0 1 1.4.6l3.8 3.8a2 2 0 0 1 .6 1.4V19a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2z"/><path d="M17 21v-7a1 1 0 0 0-1-1H8a1 1 0 0 0-1 1v7"/><path d="M7 3v4a1 1 0 0 0 1 1h7"/>', // save
            'eye'           => '<path d="M2.062 12.348a1 1 0 0 1 0-.696 10.75 10.75 0 0 1 19.876 0 1 1 0 0 1 0 .696 10.75 10.75 0 0 1-19.876 0"/><circle cx="12" cy="12" r="3"/>', // eye
            'file-down'     => '<path d="M6 22a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h8a2.4 2.4 0 0 1 1.704.706l3.588 3.588A2.4 2.4 0 0 1 20 8v12a2 2 0 0 1-2 2z"/><path d="M14 2v5a1 1 0 0 0 1 1h5"/><path d="M12 18v-6"/><path d="m9 15 3 3 3-3"/>', // file-down
            'chevron-left'  => '<path d="m15 18-6-6 6-6"/>', // chevron-left
            'chevron-right' => '<path d="m9 18 6-6-6-6"/>', // chevron-right
            'arrow-right'   => '<path d="M5 12h14"/><path d="m12 5 7 7-7 7"/>', // arrow-right
            'plug'          => '<path d="M12 22v-5"/><path d="M15 8V2"/><path d="M17 8a1 1 0 0 1 1 1v4a4 4 0 0 1-4 4h-4a4 4 0 0 1-4-4V9a1 1 0 0 1 1-1z"/><path d="M9 8V2"/>', // plug
            'x'             => '<path d="M18 6 6 18"/><path d="m6 6 12 12"/>', // x
        );
        if ( ! isset( $paths[ $name ] ) ) {
            return '';
        }
        return '<svg class="delonixpe-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . $paths[ $name ] . '</svg>';
    }

    /** Button contents: an icon followed by an escaped text label. */
    public static function btn_content( $icon, $label ) {
        return self::icon( $icon ) . '<span class="delonixpe-btn-label">' . esc_html( $label ) . '</span>';
    }

    protected function render_shell_start( $page, $eyebrow, $title, $description ) {
        if ( ! current_user_can( 'manage_options' ) ) {
            return false;
        }
        $drop  = DELONIXPE_Dropin_Manager::status();
        $early = $drop['dropin_ours'] && $drop['wp_cache_defined'];
        if ( $this->ui_forced_ltr() && 'en_US' !== determine_locale() ) {
            // Core-formatted sizes, dates and durations follow the English copy.
            $this->switched_locale = switch_to_locale( 'en_US' );
        }
        $mode  = $early ? __( 'Early cache active', 'delonix-performance-engine' ) : __( 'Fallback cache active', 'delonix-performance-engine' );
        ?>
        <div class="wrap delonixpe-wrap"<?php if ( $this->ui_forced_ltr() ) : ?> dir="ltr" lang="en"<?php endif; ?>>
            <div class="delonixpe-frame">
            <header class="delonixpe-header">
                <a class="delonixpe-lockup" href="<?php echo esc_url( $this->page_url( 'delonix-performance' ) ); ?>" aria-label="<?php echo esc_attr__( 'Delonix Performance Engine dashboard', 'delonix-performance-engine' ); ?>">
                    <?php echo wp_kses( self::logo_svg( 34 ), self::UI_HTML ); ?>
                    <span class="delonixpe-wordmark"><strong>Delonix</strong><small><?php esc_html_e( 'Performance Engine', 'delonix-performance-engine' ); ?></small></span>
                </a>

                <nav class="delonixpe-nav" aria-label="<?php echo esc_attr__( 'Delonix Performance Engine navigation', 'delonix-performance-engine' ); ?>">
                    <?php foreach ( $this->nav_items() as $slug => $item ) : ?>
                        <a href="<?php echo esc_url( $this->page_url( $slug ) ); ?>" <?php if ( $page === $slug ) : ?>aria-current="page"<?php endif; ?>><?php echo wp_kses( self::icon( $item[1] ), self::UI_HTML ); ?><span><?php echo esc_html( $item[0] ); ?></span></a>
                    <?php endforeach; ?>
                </nav>

                <div class="delonixpe-header-status" aria-label="<?php echo esc_attr__( 'Plugin status', 'delonix-performance-engine' ); ?>">
                    <span class="delonixpe-led<?php echo esc_attr( $early ? '' : ' is-off' ); ?>" aria-hidden="true"></span>
                    <span><strong><?php echo esc_html( $mode ); ?></strong><small><?php echo esc_html( sprintf( /* translators: %s: plugin version. */ __( 'Version %s', 'delonix-performance-engine' ), DELONIXPE_VERSION ) ); ?></small></span>
                </div>
            </header>

            <div class="delonixpe-page-head">
                <div class="delonixpe-header-copy">
                    <?php if ( '' !== (string) $eyebrow ) : ?><span class="delonixpe-kicker"><?php echo esc_html( $eyebrow ); ?></span><?php endif; ?>
                    <h1><?php echo esc_html( $title ); ?></h1>
                    <?php if ( '' !== (string) $description ) : ?><p><?php echo esc_html( $description ); ?></p><?php endif; ?>
                </div>
            </div>

            <?php $this->render_notice(); ?>
        <?php
        return true;
    }

    protected function render_shell_end() {
        ?>
            <footer class="delonixpe-footer">
                <span><?php echo esc_html( sprintf( /* translators: %s: plugin version. */ __( 'Delonix Performance Engine v%s', 'delonix-performance-engine' ), DELONIXPE_VERSION ) ); ?></span>
            </footer>
            </div>
        </div>
        <?php
        if ( $this->switched_locale ) {
            restore_previous_locale();
            $this->switched_locale = false;
        }
    }

    protected function render_notice() {
        $notice = $this->current_notice();
        if ( empty( $notice ) ) {
            return;
        }
        $class = 'error' === $notice[0] ? 'is-error' : 'is-success';
        ?>
        <div class="delonixpe-notice <?php echo esc_attr( $class ); ?>" role="status">
            <span class="delonixpe-notice-icon" aria-hidden="true"><?php echo wp_kses( self::icon( 'is-error' === $class ? 'x' : 'check' ), self::UI_HTML ); ?></span>
            <span><?php echo esc_html( $notice[1] ); ?></span>
        </div>
        <?php
    }

    protected function action_form( $action, $nonce, $label, $class = 'secondary', $confirm = '', $icon = '' ) {
        ?>
        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="delonixpe-inline-form">
            <input type="hidden" name="action" value="<?php echo esc_attr( $action ); ?>">
            <?php wp_nonce_field( $nonce ); ?>
            <button type="submit" class="delonixpe-btn is-<?php echo esc_attr( $class ); ?>"<?php echo $confirm ? ' data-delonixpe-confirm="' . esc_attr( $confirm ) . '"' : ''; ?>><?php echo wp_kses( self::btn_content( $icon, $label ), self::UI_HTML ); ?></button>
        </form>
        <?php
    }

    public function render_dashboard() {
        $settings = DELONIXPE_Settings::all();
        $stats = $this->store->stats();
        $report = $this->store->report( 25 );
        $drop = DELONIXPE_Dropin_Manager::status();
        $compat = DELONIXPE_Compat::detect();
        $rum = DELONIXPE_RUM::dashboard_rows( 7, 20 );
        $presets = DELONIXPE_Settings::presets();
        $image_count = DELONIXPE_Images::eligible_count();
        $compare = DELONIXPE_RUM::compare_field();

        $samples = 0;
        $hits = 0;
        foreach ( $rum as $row ) {
            $samples += (int) $row['samples'];
            $hits += (int) $row['cache_hits'];
        }
        $ratio = $samples ? (int) round( ( $hits / $samples ) * 100 ) : 0;

        if ( ! $this->render_shell_start( 'delonix-performance', '', $this->greeting(), __( 'Stay on top of cache health, media optimization and Core Web Vitals.', 'delonix-performance-engine' ) ) ) {
            return;
        }
        ?>

        <?php if ( $drop['foreign_dropin'] ) : ?>
            <div class="delonixpe-alert is-warning">
                <strong><?php esc_html_e( 'Cache conflict detected.', 'delonix-performance-engine' ); ?></strong>
                <span><?php esc_html_e( 'Another advanced-cache.php is active. Compatibility Guard keeps page caching from running twice.', 'delonix-performance-engine' ); ?></span>
                <a href="<?php echo esc_url( $this->page_url( 'delonix-performance-cache' ) ); ?>"><?php esc_html_e( 'Review cache status', 'delonix-performance-engine' ); ?></a>
            </div>
        <?php elseif ( ! $drop['wp_cache_defined'] ) : ?>
            <div class="delonixpe-alert">
                <strong><?php esc_html_e( 'Early cache is not enabled yet.', 'delonix-performance-engine' ); ?></strong>
                <span><?php echo esc_html( $this->wp_cache_problem( $drop ) ?: __( 'The plugin is working in fallback mode. Open Cache and use Install / refresh drop-in so WP_CACHE can be written to wp-config.php, or add define( \'WP_CACHE\', true ); manually before the “stop editing” line.', 'delonix-performance-engine' ) ); ?></span>
                <a href="<?php echo esc_url( $this->page_url( 'delonix-performance-cache' ) ); ?>"><?php esc_html_e( 'View setup details', 'delonix-performance-engine' ); ?></a>
            </div>
        <?php endif; ?>



        <div class="delonixpe-overview">
            <section class="delonixpe-card delonixpe-hero" aria-label="<?php echo esc_attr__( 'Page cache', 'delonix-performance-engine' ); ?>">
                <div class="delonixpe-hero-top">
                    <span class="delonixpe-card-label"><?php esc_html_e( 'Cached pages', 'delonix-performance-engine' ); ?></span>
                    <a class="delonixpe-chip-select" href="<?php echo esc_url( $this->page_url( 'delonix-performance-settings' ) ); ?>"><i aria-hidden="true"></i><?php echo esc_html( ucfirst( $settings['mode'] ) ); ?></a>
                </div>
                <strong class="delonixpe-hero-value"><?php echo esc_html( number_format_i18n( $report['summary']['total'] ) ); ?></strong>
                <div class="delonixpe-hero-meta">
                    <span class="delonixpe-delta is-size"><?php echo wp_kses( self::icon( 'hard-drive' ), self::UI_HTML ); ?><?php echo esc_html( size_format( (int) $report['summary']['bytes'], 1 ) ?: '0 B' ); ?></span>
                    <small><?php esc_html_e( 'stored across all variants', 'delonix-performance-engine' ); ?></small>
                </div>
                <div class="delonixpe-hero-actions">
                    <?php $this->action_form( 'delonixpe_warm', 'delonixpe_warm', __( 'Warm cache', 'delonix-performance-engine' ), 'dark', '', 'warm' ); ?>
                    <?php $this->action_form( 'delonixpe_purge', 'delonixpe_purge', __( 'Purge cache', 'delonix-performance-engine' ), 'light', __( 'Purge the full page cache now?', 'delonix-performance-engine' ), 'trash' ); ?>
                </div>
                <div class="delonixpe-subcard">
                    <div class="delonixpe-subcard-head"><strong><?php esc_html_e( 'Environment', 'delonix-performance-engine' ); ?></strong><span><?php esc_html_e( '4 checks', 'delonix-performance-engine' ); ?></span></div>
                    <div class="delonixpe-env-grid">
                        <?php
                        $this->env_tile( 'cache', __( 'Page cache', 'delonix-performance-engine' ), ! empty( $settings['page_cache'] ), ! empty( $settings['page_cache'] ) ? __( 'Enabled', 'delonix-performance-engine' ) : __( 'Disabled', 'delonix-performance-engine' ) );
                        $this->env_tile( 'code', 'WP_CACHE', ! empty( $drop['wp_cache_defined'] ), ! empty( $drop['wp_cache_defined'] ) ? __( 'Defined', 'delonix-performance-engine' ) : __( 'Not defined', 'delonix-performance-engine' ) );
                        $this->env_tile( 'delivery', __( 'Early drop-in', 'delonix-performance-engine' ), ! empty( $drop['dropin_ours'] ), ! empty( $drop['dropin_ours'] ) ? __( 'Installed', 'delonix-performance-engine' ) : __( 'Fallback', 'delonix-performance-engine' ) );
                        $this->env_tile( 'diagnostics', __( 'Local RUM', 'delonix-performance-engine' ), ! empty( $settings['rum_enabled'] ), ! empty( $settings['rum_enabled'] ) ? __( 'Collecting', 'delonix-performance-engine' ) : __( 'Disabled', 'delonix-performance-engine' ) );
                        ?>
                    </div>
                </div>
            </section>

            <section class="delonixpe-stat-grid" aria-label="<?php echo esc_attr__( 'Performance summary', 'delonix-performance-engine' ); ?>">
                <?php
                $this->stat_card( __( 'Cache hit ratio', 'delonix-performance-engine' ), $ratio . '%', 'gauge', sprintf( /* translators: %s: number of cache hits. */ _n( '%s hit', '%s hits', $hits, 'delonix-performance-engine' ), number_format_i18n( $hits ) ), __( 'Last 7 days', 'delonix-performance-engine' ), true );
                $this->stat_card( __( 'RUM samples', 'delonix-performance-engine' ), number_format_i18n( $samples ), 'diagnostics', '7d', __( 'Local field data', 'delonix-performance-engine' ) );
                $this->stat_card( __( 'Optimizable images', 'delonix-performance-engine' ), number_format_i18n( $image_count ), 'image', 'JPEG / PNG', __( 'In library', 'delonix-performance-engine' ) );
                $this->stat_card( __( 'Fallback hits', 'delonix-performance-engine' ), number_format_i18n( $stats['hits'] ), 'layers', 'PHP', __( 'Without early cache', 'delonix-performance-engine' ) );
                ?>
            </section>

            <?php $this->render_lcp_chart( $compare ); ?>
        </div>

        <div class="delonixpe-overview-lower">
            <aside class="delonixpe-card delonixpe-maintenance">
                <div class="delonixpe-card-head"><h2><?php esc_html_e( 'Maintenance', 'delonix-performance-engine' ); ?></h2><a class="delonixpe-text-link" href="<?php echo esc_url( $this->page_url( 'delonix-performance-cache' ) ); ?>"><?php esc_html_e( 'Cache workspace', 'delonix-performance-engine' ); ?><?php echo wp_kses( self::icon( 'arrow-right' ), self::UI_HTML ); ?></a></div>
                <div class="delonixpe-task-row">
                    <span class="delonixpe-task-icon" aria-hidden="true"><?php echo wp_kses( self::icon( 'layers' ), self::UI_HTML ); ?></span>
                    <span><strong><?php esc_html_e( 'Local Edge assets', 'delonix-performance-engine' ); ?></strong><small><?php esc_html_e( 'Mirrored CSS, JS and fonts', 'delonix-performance-engine' ); ?></small></span>
                    <?php $this->action_form( 'delonixpe_purge_assets', 'delonixpe_purge_assets', __( 'Purge', 'delonix-performance-engine' ), 'light', __( 'Purge the Local Edge asset cache now?', 'delonix-performance-engine' ), 'trash' ); ?>
                </div>
                <div class="delonixpe-task-row">
                    <span class="delonixpe-task-icon" aria-hidden="true"><?php echo wp_kses( self::icon( 'delivery' ), self::UI_HTML ); ?></span>
                    <span><strong><?php esc_html_e( 'Early cache drop-in', 'delonix-performance-engine' ); ?></strong><small><?php esc_html_e( 'Rewrite advanced-cache.php', 'delonix-performance-engine' ); ?></small></span>
                    <?php $this->action_form( 'delonixpe_install_dropin', 'delonixpe_install_dropin', __( 'Refresh', 'delonix-performance-engine' ), 'light', '', 'refresh' ); ?>
                </div>
                <div class="delonixpe-detected">
                    <strong><?php esc_html_e( 'Detected integrations', 'delonix-performance-engine' ); ?></strong>
                    <p><?php echo $compat ? esc_html( implode( ', ', array_values( $compat ) ) ) : esc_html__( 'No major integration detected.', 'delonix-performance-engine' ); ?></p>
                </div>
            </aside>
            <?php $this->render_cwv_compare( $compare ); ?>
        </div>

        <section class="delonixpe-card delonixpe-profiles">
            <div class="delonixpe-card-head">
                <div><h2><?php esc_html_e( 'Performance profile', 'delonix-performance-engine' ); ?></h2><p><?php esc_html_e( 'Presets apply a tested bundle of options while preserving your path, query and cookie exclusions.', 'delonix-performance-engine' ); ?></p></div>
                <a class="delonixpe-text-link" href="<?php echo esc_url( $this->page_url( 'delonix-performance-settings' ) ); ?>"><?php esc_html_e( 'Advanced settings', 'delonix-performance-engine' ); ?><?php echo wp_kses( self::icon( 'arrow-right' ), self::UI_HTML ); ?></a>
            </div>
            <div class="delonixpe-preset-grid">
                <?php foreach ( $presets as $key => $preset ) : $active = $settings['mode'] === $key; ?>
                    <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="delonixpe-preset<?php echo $active ? ' is-active' : ''; ?>">
                        <input type="hidden" name="action" value="delonixpe_apply_preset">
                        <input type="hidden" name="preset" value="<?php echo esc_attr( $key ); ?>">
                        <?php wp_nonce_field( 'delonixpe_apply_preset' ); ?>
                        <div class="delonixpe-preset-title">
                            <div><span><?php echo esc_html( $preset['tagline'] ); ?></span><h3><?php echo esc_html( $preset['name'] ); ?></h3></div>
                            <?php if ( $active ) : ?><span class="delonixpe-badge is-red"><?php esc_html_e( 'Active', 'delonix-performance-engine' ); ?></span><?php endif; ?>
                        </div>
                        <p><?php echo esc_html( $preset['description'] ); ?></p>
                        <ul><?php $this->preset_bullets( $key ); ?></ul>
                        <button type="submit" class="delonixpe-btn <?php echo $active ? 'is-muted' : 'is-light'; ?>" <?php disabled( $active ); ?>><?php echo wp_kses( self::btn_content( $active ? 'check-circle' : 'check', $active ? __( 'Current profile', 'delonix-performance-engine' ) : sprintf( /* translators: %s: preset name. */ __( 'Apply %s', 'delonix-performance-engine' ), $preset['name'] ) ), self::UI_HTML ); ?></button>
                    </form>
                <?php endforeach; ?>
            </div>
        </section>

        <?php if ( ! get_user_meta( get_current_user_id(), 'delonixpe_promo_dismissed', true ) ) : ?>
        <aside class="delonixpe-sbps-promo" aria-label="<?php echo esc_attr__( 'Delonix Security Agent', 'delonix-performance-engine' ); ?>">
            <div class="delonixpe-sbps-logo" aria-hidden="true">
                <span class="delonixpe-sbps-logo-frame is-logo">
                    <img src="<?php echo esc_url( DELONIXPE_URL . 'assets/security-agent-logo.webp' ); ?>" width="160" height="160" alt="">
                </span>
            </div>
            <div class="delonixpe-sbps-copy">
                <span class="delonixpe-kicker"><?php esc_html_e( 'Protection companion', 'delonix-performance-engine' ); ?></span>
                <h2><?php esc_html_e( 'Delonix Security Agent', 'delonix-performance-engine' ); ?></h2>
                <p><?php esc_html_e( 'Stop scrapers, login floods and spam with a self-hosted security agent: no third-party captcha, and it works alongside Delonix Performance Engine\'s cache.', 'delonix-performance-engine' ); ?></p>
                <div class="delonixpe-sbps-points" aria-label="<?php echo esc_attr__( 'Protection highlights', 'delonix-performance-engine' ); ?>">
                    <span><?php esc_html_e( 'Silent proof-of-work', 'delonix-performance-engine' ); ?></span>
                    <span><?php esc_html_e( 'Verified search & AI crawlers', 'delonix-performance-engine' ); ?></span>
                    <span><?php esc_html_e( 'Brute-force limits', 'delonix-performance-engine' ); ?></span>
                    <span><?php esc_html_e( 'Spam defense', 'delonix-performance-engine' ); ?></span>
                </div>
            </div>
            <div class="delonixpe-sbps-action">
                <a class="delonixpe-btn is-primary is-large" href="<?php echo esc_url( apply_filters( 'delonixpe_security_agent_url', 'https://delonix.biz/products/security-agent' ) ); ?>" target="_blank" rel="noopener noreferrer"><?php echo wp_kses( self::btn_content( 'external', __( 'Explore Security Agent', 'delonix-performance-engine' ) ), self::UI_HTML ); ?></a>
                <small><?php esc_html_e( 'WordPress plugin by Delonix', 'delonix-performance-engine' ); ?></small>
                <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="delonixpe-sbps-dismiss">
                    <input type="hidden" name="action" value="delonixpe_dismiss_promo">
                    <?php wp_nonce_field( 'delonixpe_dismiss_promo' ); ?>
                    <button type="submit" class="button-link"><?php esc_html_e( 'Dismiss', 'delonix-performance-engine' ); ?></button>
                </form>
            </div>
        </aside>
        <?php endif; ?>
        <?php
        $this->render_shell_end();
    }

    public function render_cache() {
        $report = $this->store->report( 0 );
        $drop = DELONIXPE_Dropin_Manager::status();

        if ( ! $this->render_shell_start( 'delonix-performance-cache', __( 'Cache workspace', 'delonix-performance-engine' ), __( 'Page cache & Local Edge', 'delonix-performance-engine' ), __( 'Inspect cache state, warm routes, resolve drop-in conflicts and purge only what you intend to purge.', 'delonix-performance-engine' ) ) ) {
            return;
        }
        ?>
        <section class="delonixpe-panel delonixpe-cache-toolbar">
            <div class="delonixpe-panel-head">
                <div><span class="delonixpe-kicker"><?php esc_html_e( 'Operations', 'delonix-performance-engine' ); ?></span><h2><?php esc_html_e( 'Cache controls', 'delonix-performance-engine' ); ?></h2></div>
                <span class="delonixpe-badge <?php echo $drop['dropin_ours'] && $drop['wp_cache_defined'] ? 'is-good' : ''; ?>"><?php echo esc_html( $drop['dropin_ours'] && $drop['wp_cache_defined'] ? __( 'Early mode', 'delonix-performance-engine' ) : __( 'Fallback mode', 'delonix-performance-engine' ) ); ?></span>
            </div>
            <div class="delonixpe-action-grid">
                <?php $this->action_form( 'delonixpe_warm', 'delonixpe_warm', __( 'Warm cache', 'delonix-performance-engine' ), 'primary', '', 'warm' ); ?>
                <?php $this->action_form( 'delonixpe_purge', 'delonixpe_purge', __( 'Purge page cache', 'delonix-performance-engine' ), 'danger', __( 'Purge the full page cache now?', 'delonix-performance-engine' ), 'trash' ); ?>
                <?php $this->action_form( 'delonixpe_purge_assets', 'delonixpe_purge_assets', __( 'Purge Local Edge', 'delonix-performance-engine' ), 'secondary', __( 'Purge the Local Edge asset cache now?', 'delonix-performance-engine' ), 'trash' ); ?>
                <?php $this->action_form( 'delonixpe_install_dropin', 'delonixpe_install_dropin', __( 'Install / refresh drop-in', 'delonix-performance-engine' ), 'secondary', '', 'plug' ); ?>
            </div>
            <?php
            $preload = DELONIXPE_Preload_Queue::counts();
            ?>
            <p class="description"><?php
            echo esc_html( sprintf(
                /* translators: 1-5: number of preload queue URLs per status. */
                __( 'Preload queue: %1$d pending, %2$d in progress, %3$d completed, %4$d failed, %5$d skipped.', 'delonix-performance-engine' ),
                $preload['pending'], $preload['in-progress'], $preload['completed'], $preload['failed'], $preload['skipped']
            ) );
            ?></p>
        </section>

        <?php if ( $drop['foreign_dropin'] ) : ?>
            <div class="delonixpe-alert is-warning"><strong><?php esc_html_e( 'Another cache drop-in owns advanced-cache.php.', 'delonix-performance-engine' ); ?></strong><span><?php
            if ( ! empty( $drop['dropin_owner'] ) ) {
                /* translators: %s: name of the other cache plugin. */
                echo esc_html( sprintf( __( 'It belongs to %s, which is still active. Deactivate it and this plugin takes over advanced-cache.php automatically.', 'delonix-performance-engine' ), $drop['dropin_owner'] ) );
            } else {
                esc_html_e( 'Delonix Performance Engine will not overwrite it. Remove or disable the other page-cache drop-in before installing this one.', 'delonix-performance-engine' );
            }
            ?></span></div>
        <?php elseif ( ! $drop['wp_cache_defined'] ) : ?>
            <div class="delonixpe-alert"><strong><?php esc_html_e( 'Enable pre-bootstrap cache with WP_CACHE.', 'delonix-performance-engine' ); ?></strong><span><?php
            if ( '' !== $this->wp_cache_problem( $drop ) ) {
                echo esc_html( $this->wp_cache_problem( $drop ) );
            } elseif ( ! empty( $drop['wp_config_writable'] ) ) {
                esc_html_e( 'Use Install / refresh drop-in above to write define( \'WP_CACHE\', true ); into wp-config.php automatically. If that fails, add the define manually before the “stop editing” line.', 'delonix-performance-engine' );
            } else {
                esc_html_e( 'wp-config.php is not writable. Add define( \'WP_CACHE\', true ); before the “stop editing” line so advanced-cache.php can load before WordPress boots.', 'delonix-performance-engine' );
            }
            ?></span></div>
        <?php endif; ?>

        <section class="delonixpe-metrics is-compact" aria-label="<?php echo esc_attr__( 'Cache summary', 'delonix-performance-engine' ); ?>">
            <article class="delonixpe-metric"><span class="delonixpe-pixel-mark" aria-hidden="true"><?php echo wp_kses( self::icon( 'cache' ), self::UI_HTML ); ?></span><strong><?php echo esc_html( number_format_i18n( $report['summary']['fresh'] ) ); ?></strong><span><?php esc_html_e( 'Fresh variants', 'delonix-performance-engine' ); ?></span></article>
            <article class="delonixpe-metric"><span class="delonixpe-pixel-mark" aria-hidden="true"><?php echo wp_kses( self::icon( 'gauge' ), self::UI_HTML ); ?></span><strong><?php echo esc_html( number_format_i18n( $report['summary']['stale'] ) ); ?></strong><span><?php esc_html_e( 'Revalidating', 'delonix-performance-engine' ); ?></span></article>
            <article class="delonixpe-metric"><span class="delonixpe-pixel-mark" aria-hidden="true"><?php echo wp_kses( self::icon( 'diagnostics' ), self::UI_HTML ); ?></span><strong><?php echo esc_html( number_format_i18n( $report['summary']['expired'] ) ); ?></strong><span><?php esc_html_e( 'Expired', 'delonix-performance-engine' ); ?></span></article>
            <article class="delonixpe-metric"><span class="delonixpe-pixel-mark" aria-hidden="true"><?php echo wp_kses( self::icon( 'server' ), self::UI_HTML ); ?></span><strong class="is-word"><?php echo esc_html( size_format( (int) $report['summary']['bytes'], 1 ) ); ?></strong><span><?php esc_html_e( 'HTML cache size', 'delonix-performance-engine' ); ?></span></article>
        </section>

        <section class="delonixpe-panel">
            <div class="delonixpe-panel-head"><div><span class="delonixpe-kicker"><?php esc_html_e( 'Cache index', 'delonix-performance-engine' ); ?></span><h2><?php esc_html_e( 'Cached page variants', 'delonix-performance-engine' ); ?></h2><p><?php esc_html_e( 'Desktop, tablet and mobile are stored independently.', 'delonix-performance-engine' ); ?></p></div><span class="delonixpe-badge"><?php echo esc_html( sprintf( /* translators: %s: total number of cached pages. */ __( '20 per page · %s total', 'delonix-performance-engine' ), number_format_i18n( count( $report['rows'] ) ) ) ); ?></span></div>
            <?php $this->render_cache_table( $report, 20 ); ?>
        </section>

        <section class="delonixpe-panel">
            <div class="delonixpe-panel-head"><div><span class="delonixpe-kicker"><?php esc_html_e( 'Decision log', 'delonix-performance-engine' ); ?></span><h2><?php esc_html_e( 'Recent cache decisions', 'delonix-performance-engine' ); ?></h2><p><?php esc_html_e( 'Use this log to understand why a guest request was cached, missed or bypassed.', 'delonix-performance-engine' ); ?></p></div></div>
            <?php $this->render_cache_decisions( $report ); ?>
        </section>

        <section class="delonixpe-panel">
            <div class="delonixpe-panel-head"><div><span class="delonixpe-kicker"><?php esc_html_e( 'Purge log', 'delonix-performance-engine' ); ?></span><h2><?php esc_html_e( 'What removed cached pages', 'delonix-performance-engine' ); ?></h2><p><?php esc_html_e( 'The last 100 purges: which content change caused it and where the request came from (cron, admin screen, AJAX action, REST route or a front-end page).', 'delonix-performance-engine' ); ?></p></div></div>
            <?php $this->render_purge_log(); ?>
        </section>
        <?php
        $this->render_shell_end();
    }

    /**
     * Why a WP_CACHE define that is in wp-config.php has no effect, or '' when
     * there is no define to explain.
     */
    protected function wp_cache_problem( $drop ) {
        if ( ! empty( $drop['wp_cache_defined'] ) || empty( $drop['wp_cache_has_define'] ) ) {
            return '';
        }
        if ( empty( $drop['wp_cache_in_config'] ) ) {
            return __( 'wp-config.php defines WP_CACHE as false before any true define, and PHP keeps the first one. Remove the false define.', 'delonix-performance-engine' );
        }
        if ( ! empty( $drop['wp_cache_after_settings'] ) ) {
            return __( 'define( \'WP_CACHE\', true ); is in wp-config.php but below the line that loads wp-settings.php, so WordPress reads it too late. Move it above the “stop editing” line.', 'delonix-performance-engine' );
        }
        return __( 'wp-config.php defines WP_CACHE as true, but WordPress is not seeing it. Check that the define is not inside a condition, that this is the wp-config.php the site loads, and that the host has not cached an old copy (restart PHP / clear OPcache).', 'delonix-performance-engine' );
    }

    protected function render_cache_table( $report, $per_page = 20 ) {
        if ( empty( $report['rows'] ) ) {
            $this->empty_state( __( 'No cached pages yet.', 'delonix-performance-engine' ), __( 'Visit the front end as a logged-out user. Cacheable GET/HEAD requests will appear here.', 'delonix-performance-engine' ) );
            return;
        }
        $per_page = max( 1, (int) $per_page );
        $total_items = count( $report['rows'] );
        $total_pages = max( 1, (int) ceil( $total_items / $per_page ) );
        $current_page = isset( $_GET['cache_page'] ) ? absint( wp_unslash( $_GET['cache_page'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only pagination.
        $current_page = min( max( 1, $current_page ), $total_pages );
        $offset = ( $current_page - 1 ) * $per_page;
        $visible_rows = array_slice( $report['rows'], $offset, $per_page );
        ?>
        <div class="delonixpe-table-wrap">
            <table class="delonixpe-table delonixpe-cache-table">
                <thead><tr><th><?php esc_html_e( 'Page', 'delonix-performance-engine' ); ?></th><th><?php esc_html_e( 'Device', 'delonix-performance-engine' ); ?></th><th><?php esc_html_e( 'Status', 'delonix-performance-engine' ); ?></th><th><?php esc_html_e( 'TTL', 'delonix-performance-engine' ); ?></th><th><?php esc_html_e( 'Created', 'delonix-performance-engine' ); ?></th><th><?php esc_html_e( 'Expires', 'delonix-performance-engine' ); ?></th><th><?php esc_html_e( 'Size', 'delonix-performance-engine' ); ?></th><th><?php esc_html_e( 'Compression', 'delonix-performance-engine' ); ?></th><th><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'delonix-performance-engine' ); ?></span></th></tr></thead>
                <tbody>
                <?php foreach ( $visible_rows as $row ) : ?>
                    <tr>
                        <td class="delonixpe-page-cell">
                            <strong dir="auto"><?php echo esc_html( $row['path'] ? rawurldecode( $row['path'] ) : ( $row['url'] ? rawurldecode( $row['url'] ) : __( 'Legacy cache entry', 'delonix-performance-engine' ) ) ); ?></strong>
                            <?php if ( $row['url'] ) : ?><a href="<?php echo esc_url( $row['url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open page', 'delonix-performance-engine' ); ?><?php echo wp_kses( self::icon( 'external' ), self::UI_HTML ); ?></a><?php endif; ?>
                            <small><?php echo esc_html( substr( (string) strrchr( '/' . $row['key'], '/' ), 1 ) ); ?> · <?php echo esc_html( implode( ', ', array_slice( $row['tags'], 0, 4 ) ) ); ?></small>
                        </td>
                        <td><span class="delonixpe-badge"><?php echo esc_html( self::device_label( isset( $row['device'] ) ? $row['device'] : 'unknown' ) ); ?></span></td>
                        <td><span class="delonixpe-status is-<?php echo esc_attr( sanitize_html_class( $row['status'] ) ); ?>"><?php echo esc_html( ucfirst( $row['status'] ) ); ?></span></td>
                        <td><span class="delonixpe-badge" title="<?php echo esc_attr( isset( $row['ttl_reason'] ) ? $row['ttl_reason'] : '' ); ?>"><?php echo esc_html( $this->ttl_label( $row ) ); ?></span></td>
                        <td><?php echo esc_html( $this->age_label( $row['created'], false ) ); ?></td>
                        <td><?php echo esc_html( $this->expiry_label( $row['expires'] ) ); ?></td>
                        <td><?php echo esc_html( size_format( (int) $row['bytes'], 1 ) ); ?></td>
                        <td><span class="delonixpe-compression-set"><span class="delonixpe-compression <?php echo esc_attr( $row['gzip'] ? 'is-on' : '' ); ?>">GZ</span><span class="delonixpe-compression <?php echo esc_attr( $row['brotli'] ? 'is-on' : '' ); ?>">BR</span></span></td>
                        <td>
                            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                                <input type="hidden" name="action" value="delonixpe_purge_cache_key">
                                <input type="hidden" name="cache_key" value="<?php echo esc_attr( $row['key'] ); ?>">
                                <?php wp_nonce_field( 'delonixpe_purge_cache_key_' . sha1( $row['key'] ) ); ?>
                                <button type="submit" class="delonixpe-link-button"><?php echo wp_kses( self::btn_content( 'trash', __( 'Purge', 'delonix-performance-engine' ) ), self::UI_HTML ); ?></button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if ( $total_pages > 1 ) : ?>
            <nav class="delonixpe-pagination" aria-label="<?php echo esc_attr__( 'Cached page variants pagination', 'delonix-performance-engine' ); ?>">
                <span class="delonixpe-pagination-meta"><?php echo esc_html( sprintf( /* translators: 1: first row number, 2: last row number, 3: total rows. */ __( 'Showing %1$s–%2$s of %3$s', 'delonix-performance-engine' ), number_format_i18n( $offset + 1 ), number_format_i18n( min( $offset + $per_page, $total_items ) ), number_format_i18n( $total_items ) ) ); ?></span>
                <div class="delonixpe-pagination-links">
                    <?php
                    $start = max( 1, $current_page - 2 );
                    $end_page = min( $total_pages, $current_page + 2 );
                    if ( $current_page > 1 ) :
                    ?>
                        <a class="delonixpe-page-link" href="<?php echo esc_url( add_query_arg( 'cache_page', $current_page - 1, $this->page_url( 'delonix-performance-cache' ) ) ); ?>" aria-label="<?php echo esc_attr__( 'Previous page', 'delonix-performance-engine' ); ?>"><?php echo wp_kses( self::icon( 'chevron-left' ), self::UI_HTML ); ?></a>
                    <?php endif; ?>
                    <?php if ( $start > 1 ) : ?>
                        <a class="delonixpe-page-link" href="<?php echo esc_url( add_query_arg( 'cache_page', 1, $this->page_url( 'delonix-performance-cache' ) ) ); ?>">1</a>
                        <?php if ( $start > 2 ) : ?><span class="delonixpe-page-gap">…</span><?php endif; ?>
                    <?php endif; ?>
                    <?php for ( $page_number = $start; $page_number <= $end_page; $page_number++ ) : ?>
                        <a class="delonixpe-page-link <?php echo $page_number === $current_page ? 'is-current' : ''; ?>" href="<?php echo esc_url( add_query_arg( 'cache_page', $page_number, $this->page_url( 'delonix-performance-cache' ) ) ); ?>" <?php echo $page_number === $current_page ? 'aria-current="page"' : ''; ?>><?php echo esc_html( number_format_i18n( $page_number ) ); ?></a>
                    <?php endfor; ?>
                    <?php if ( $end_page < $total_pages ) : ?>
                        <?php if ( $end_page < $total_pages - 1 ) : ?><span class="delonixpe-page-gap">…</span><?php endif; ?>
                        <a class="delonixpe-page-link" href="<?php echo esc_url( add_query_arg( 'cache_page', $total_pages, $this->page_url( 'delonix-performance-cache' ) ) ); ?>"><?php echo esc_html( number_format_i18n( $total_pages ) ); ?></a>
                    <?php endif; ?>
                    <?php if ( $current_page < $total_pages ) : ?>
                        <a class="delonixpe-page-link" href="<?php echo esc_url( add_query_arg( 'cache_page', $current_page + 1, $this->page_url( 'delonix-performance-cache' ) ) ); ?>" aria-label="<?php echo esc_attr__( 'Next page', 'delonix-performance-engine' ); ?>"><?php echo wp_kses( self::icon( 'chevron-right' ), self::UI_HTML ); ?></a>
                    <?php endif; ?>
                </div>
            </nav>
        <?php endif; ?>
        <?php
    }

    protected function render_purge_log() {
        $rows = $this->store->purge_log( 100 );
        if ( ! $rows ) {
            $this->empty_state( __( 'No purges recorded yet.', 'delonix-performance-engine' ), __( 'Content changes that remove cached pages will be listed here.', 'delonix-performance-engine' ) );
            return;
        }
        ?>
        <div class="delonixpe-table-wrap is-scroll">
            <table class="delonixpe-table is-compact delonixpe-log-table">
                <thead><tr><th><?php esc_html_e( 'Removed', 'delonix-performance-engine' ); ?></th><th><?php esc_html_e( 'Reason', 'delonix-performance-engine' ); ?></th><th><?php esc_html_e( 'Source', 'delonix-performance-engine' ); ?></th><th><?php esc_html_e( 'When', 'delonix-performance-engine' ); ?></th></tr></thead>
                <tbody>
                <?php foreach ( $rows as $row ) : ?>
                    <tr><td><strong><?php echo esc_html( (string) delonixpe_array_get( $row, 'scope', '' ) ); ?></strong></td><td><?php echo esc_html( (string) delonixpe_array_get( $row, 'reason', '' ) ); ?></td><td><code><?php echo esc_html( (string) delonixpe_array_get( $row, 'source', '' ) ); ?></code></td><td><?php echo esc_html( $this->age_label( (int) delonixpe_array_get( $row, 'time', 0 ), false ) ); ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php
    }

    protected function render_cache_decisions( $report ) {
        if ( empty( $report['diagnostics'] ) ) {
            $this->empty_state( __( 'No cache decisions recorded yet.', 'delonix-performance-engine' ), __( 'Guest traffic will populate this diagnostic log.', 'delonix-performance-engine' ) );
            return;
        }
        ?>
        <div class="delonixpe-table-wrap is-scroll">
            <table class="delonixpe-table is-compact delonixpe-log-table">
                <thead><tr><th><?php esc_html_e( 'Path', 'delonix-performance-engine' ); ?></th><th><?php esc_html_e( 'Device', 'delonix-performance-engine' ); ?></th><th><?php esc_html_e( 'Decision', 'delonix-performance-engine' ); ?></th><th><?php esc_html_e( 'Reason', 'delonix-performance-engine' ); ?></th><th><?php esc_html_e( 'When', 'delonix-performance-engine' ); ?></th></tr></thead>
                <tbody>
                <?php foreach ( array_slice( $report['diagnostics'], 0, 50 ) as $decision ) : ?>
                    <tr><td><code dir="auto"><?php echo esc_html( rawurldecode( (string) $decision['path'] ) ); ?></code></td><td><span class="delonixpe-badge"><?php echo esc_html( self::device_label( isset( $decision['device'] ) ? $decision['device'] : 'unknown' ) ); ?></span></td><td><span class="delonixpe-decision is-<?php echo esc_attr( sanitize_html_class( strtolower( (string) $decision['status'] ) ) ); ?>"><?php echo esc_html( $decision['status'] ); ?></span></td><td><code class="delonixpe-reason"><?php echo esc_html( $decision['reason'] ); ?></code></td><td><?php echo esc_html( $this->age_label( $decision['time'], false ) ); ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php
    }

    public function render_media() {
        $image_count = DELONIXPE_Images::eligible_count();
        $webp = (bool) DELONIXPE_Settings::get( 'generate_webp' );
        $extra_formats = array_diff( DELONIXPE_Images::enabled_formats(), array( 'webp' ) );
        $quality = (int) DELONIXPE_Settings::get( 'image_quality' );

        if ( ! $this->render_shell_start( 'delonix-performance-media', __( 'Media lab', 'delonix-performance-engine' ), __( 'Image optimizer', 'delonix-performance-engine' ), __( 'Convert JPEG and PNG assets in small, resumable AJAX jobs without locking PHP for the whole library.', 'delonix-performance-engine' ) ) ) {
            return;
        }
        ?>
        <section class="delonixpe-panel">
            <div class="delonixpe-panel-head">
                <div><span class="delonixpe-kicker"><?php esc_html_e( 'Batch optimizer', 'delonix-performance-engine' ); ?></span><h2><?php esc_html_e( 'Media Library optimization', 'delonix-performance-engine' ); ?></h2><p><?php esc_html_e( 'Each image is processed in its own request so the run can be paused safely.', 'delonix-performance-engine' ); ?></p></div>
                <span class="delonixpe-badge is-red"><?php echo esc_html( sprintf( /* translators: %s: number of images. */ _n( '%s source image', '%s source images', $image_count, 'delonix-performance-engine' ), number_format_i18n( $image_count ) ) ); ?></span>
            </div>

            <div class="delonixpe-media-config">
                <div><span><?php esc_html_e( 'WebP', 'delonix-performance-engine' ); ?></span><strong><?php echo $webp ? esc_html__( 'ON', 'delonix-performance-engine' ) : esc_html__( 'OFF', 'delonix-performance-engine' ); ?></strong></div>
                <?php foreach ( $extra_formats as $format ) : ?><div><span><?php echo esc_html( strtoupper( $format ) ); ?></span><strong><?php esc_html_e( 'ON', 'delonix-performance-engine' ); ?></strong></div><?php endforeach; ?>
                <div><span><?php esc_html_e( 'Quality', 'delonix-performance-engine' ); ?></span><strong><?php echo esc_html( $quality ); ?></strong></div>
                <a href="<?php echo esc_url( $this->page_url( 'delonix-performance-settings' ) ); ?>"><?php esc_html_e( 'Change media settings', 'delonix-performance-engine' ); ?><?php echo wp_kses( self::icon( 'arrow-right' ), self::UI_HTML ); ?></a>
            </div>

            <div class="delonixpe-image-controls">
                <button type="button" class="delonixpe-btn is-primary is-large" id="delonixpe-image-start"><?php echo wp_kses( self::btn_content( 'images', __( 'Scan & optimize images', 'delonix-performance-engine' ) ), self::UI_HTML ); ?></button>
                <button type="button" class="delonixpe-btn is-secondary" id="delonixpe-image-stop" disabled><?php echo wp_kses( self::btn_content( 'pause', __( 'Pause', 'delonix-performance-engine' ) ), self::UI_HTML ); ?></button>
            </div>

            <div class="delonixpe-progress is-idle" id="delonixpe-image-progress" aria-live="polite">
                <div class="delonixpe-progress-track"><i id="delonixpe-image-progress-bar" style="width:0%"></i></div>
                <div class="delonixpe-progress-meta"><strong id="delonixpe-image-progress-text"><?php esc_html_e( 'Ready to scan the Media Library.', 'delonix-performance-engine' ); ?></strong><span id="delonixpe-image-progress-count">0 / 0</span></div>
            </div>

            <div class="delonixpe-image-live" id="delonixpe-image-live" hidden>
                <div class="delonixpe-thumb-frame"><img id="delonixpe-image-thumb" alt=""></div>
                <div><strong id="delonixpe-image-title">—</strong><span id="delonixpe-image-status"><?php esc_html_e( 'Waiting…', 'delonix-performance-engine' ); ?></span></div>
            </div>

            <div class="delonixpe-mini-stats">
                <div><b id="delonixpe-image-optimized">0</b><span><?php esc_html_e( 'Optimized', 'delonix-performance-engine' ); ?></span></div>
                <div><b id="delonixpe-image-skipped">0</b><span><?php esc_html_e( 'Skipped / unchanged', 'delonix-performance-engine' ); ?></span></div>
                <div><b id="delonixpe-image-failed">0</b><span><?php esc_html_e( 'Failed', 'delonix-performance-engine' ); ?></span></div>
                <div><b id="delonixpe-image-saved">0 B</b><span><?php esc_html_e( 'Estimated savings', 'delonix-performance-engine' ); ?></span></div>
            </div>
            <div class="delonixpe-image-log" id="delonixpe-image-log" aria-live="polite" aria-label="<?php echo esc_attr__( 'Image optimization log', 'delonix-performance-engine' ); ?>"></div>
        </section>
        <?php
        $this->render_image_queue_status();
        $this->render_shell_end();
    }

    protected function render_image_queue_status() {
        $pending = DELONIXPE_Image_Queue::pending_count();
        $last = (int) get_option( 'delonixpe_image_queue_last_run', 0 );
        $caps = DELONIXPE_Images::capabilities();
        $summary = DELONIXPE_Images::ledger_summary();
        $encoder = static function ( $format ) use ( $caps ) {
            $via = array();
            if ( ! empty( $caps['imagick'][ $format ] ) ) { $via[] = 'Imagick'; }
            if ( ! empty( $caps['gd'][ $format ] ) ) { $via[] = 'GD'; }
            return $via ? implode( ' + ', $via ) : __( 'not available on this server', 'delonix-performance-engine' );
        };
        ?>
        <section class="delonixpe-panel">
            <div class="delonixpe-panel-head"><div><span class="delonixpe-kicker"><?php esc_html_e( 'Background', 'delonix-performance-engine' ); ?></span><h2><?php esc_html_e( 'Image queue', 'delonix-performance-engine' ); ?></h2><p><?php esc_html_e( 'Pages, uploads and visitor measurements only queue images; one background runner encodes each image once.', 'delonix-performance-engine' ); ?></p></div></div>
            <div class="delonixpe-media-config">
                <div><span><?php esc_html_e( 'Waiting', 'delonix-performance-engine' ); ?></span><strong><?php echo esc_html( number_format_i18n( $pending ) ); ?></strong></div>
                <div><span><?php esc_html_e( 'Last run', 'delonix-performance-engine' ); ?></span><strong><?php echo $last ? esc_html( sprintf( /* translators: %s: human-readable time difference. */ __( '%s ago', 'delonix-performance-engine' ), human_time_diff( $last ) ) ) : esc_html__( 'never', 'delonix-performance-engine' ); ?></strong></div>
                <div><span>WebP</span><strong><?php echo esc_html( $encoder( 'webp' ) ); ?></strong></div>
                <?php foreach ( array_diff( DELONIXPE_Images::enabled_formats(), array( 'webp' ) ) as $format ) : ?><div><span><?php echo esc_html( strtoupper( $format ) ); ?></span><strong><?php echo esc_html( $encoder( $format ) ); ?></strong></div><?php endforeach; ?>
            </div>
            <?php if ( $summary['counts'] ) : ?>
                <div class="delonixpe-table-wrap"><table class="delonixpe-table is-compact"><thead><tr><th><?php esc_html_e( 'Format: result', 'delonix-performance-engine' ); ?></th><th><?php esc_html_e( 'Images', 'delonix-performance-engine' ); ?></th></tr></thead><tbody>
                <?php foreach ( $summary['counts'] as $key => $count ) : ?>
                    <tr><td><code><?php echo esc_html( $key ); ?></code></td><td><?php echo esc_html( number_format_i18n( $count ) ); ?></td></tr>
                <?php endforeach; ?>
                </tbody></table></div>
                <?php if ( ! $summary['complete'] ) : ?><p><?php esc_html_e( 'Partial count: the library is large.', 'delonix-performance-engine' ); ?></p><?php endif; ?>
            <?php endif; ?>
            <?php if ( $summary['reasons'] ) : ?>
                <p><strong><?php esc_html_e( 'Recent failure reasons', 'delonix-performance-engine' ); ?></strong></p>
                <ul><?php foreach ( $summary['reasons'] as $reason ) : ?><li><code><?php echo esc_html( $reason ); ?></code></li><?php endforeach; ?></ul>
            <?php endif; ?>
        </section>
        <?php
    }

    public function render_diagnostics() {
        $diagnostics = DELONIXPE_RUM::diagnostic_rows( DELONIXPE_Images::instance(), 7, 20 );
        $rum = DELONIXPE_RUM::dashboard_rows( 7, 50 );
        $compare = DELONIXPE_RUM::compare_field();

        if ( ! $this->render_shell_start( 'delonix-performance-diagnostics', __( 'Observability', 'delonix-performance-engine' ), __( 'Core Web Vitals diagnostics', 'delonix-performance-engine' ), __( 'Review local RUM, LCP resources, cache-hit sampling and next-generation image opportunities.', 'delonix-performance-engine' ) ) ) {
            return;
        }
        $this->render_cwv_compare( $compare );
        $this->render_diagnostics_section( $diagnostics );
        ?>
        <section class="delonixpe-panel">
            <div class="delonixpe-panel-head"><div><span class="delonixpe-kicker"><?php esc_html_e( 'Local RUM', 'delonix-performance-engine' ); ?></span><h2><?php esc_html_e( 'Real-user performance · last 7 days', 'delonix-performance-engine' ); ?></h2><p><?php esc_html_e( 'Measurements stay on this WordPress installation; no telemetry is sent to Delonix.', 'delonix-performance-engine' ); ?></p></div></div>
            <?php $this->render_rum_table( $rum ); ?>
        </section>
        <?php
        $this->render_shell_end();
    }

    protected function render_cwv_compare( $compare ) {
        $compare = is_array( $compare ) ? $compare : array();
        $before_map = array();
        foreach ( (array) delonixpe_array_get( $compare, 'before', array() ) as $row ) {
            if ( is_array( $row ) && ! empty( $row['device'] ) ) {
                $before_map[ $row['device'] ] = $row;
            }
        }
        $after_map = array();
        foreach ( (array) delonixpe_array_get( $compare, 'after', array() ) as $row ) {
            if ( is_array( $row ) && ! empty( $row['device'] ) ) {
                $after_map[ $row['device'] ] = $row;
            }
        }
        $devices = array();
        foreach ( array( 'mobile', 'tablet', 'desktop' ) as $device ) {
            if ( isset( $before_map[ $device ] ) || isset( $after_map[ $device ] ) ) {
                $devices[] = $device;
            }
        }
        $split = (string) delonixpe_array_get( $compare, 'split', 'rolling-7' );
        $range = sprintf(
            '%s – %s vs %s – %s',
            (string) delonixpe_array_get( $compare, 'before_start', '' ),
            (string) delonixpe_array_get( $compare, 'before_end', '' ),
            (string) delonixpe_array_get( $compare, 'after_start', '' ),
            (string) delonixpe_array_get( $compare, 'after_end', '' )
        );
        $badge = 'marker' === $split
            ? sprintf( /* translators: %s: date. */ __( 'Since %s', 'delonix-performance-engine' ), (string) delonixpe_array_get( $compare, 'after_start', '' ) )
            : __( 'Last 7 days vs previous 7', 'delonix-performance-engine' );
        ?>
        <section class="delonixpe-panel">
            <div class="delonixpe-panel-head"><div><span class="delonixpe-kicker"><?php esc_html_e( 'Field CWV', 'delonix-performance-engine' ); ?></span><h2><?php esc_html_e( 'Before / after from local RUM', 'delonix-performance-engine' ); ?></h2><p><?php echo esc_html( $range ); ?><?php echo delonixpe_array_get( $compare, 'label', '' ) ? ' · ' . esc_html( (string) $compare['label'] ) : ''; ?></p></div><span class="delonixpe-badge"><?php echo esc_html( $badge ); ?></span></div>
            <?php if ( ! $devices ) : ?>
                <?php $this->empty_state( __( 'Not enough field samples yet.', 'delonix-performance-engine' ), __( 'p75 LCP uses local histograms. CLS, INP and TTFB show means until more histogram buckets exist. Browse the site logged out on each device.', 'delonix-performance-engine' ) ); ?>
            <?php else : ?>
                <div class="delonixpe-table-wrap"><table class="delonixpe-table delonixpe-cwv-table"><thead><tr>
                    <th><?php esc_html_e( 'Device', 'delonix-performance-engine' ); ?></th>
                    <th><?php esc_html_e( 'Samples', 'delonix-performance-engine' ); ?></th>
                    <th><?php esc_html_e( 'p75 LCP (ms)', 'delonix-performance-engine' ); ?></th>
                    <th><?php esc_html_e( 'Avg CLS', 'delonix-performance-engine' ); ?></th>
                    <th><?php esc_html_e( 'Avg INP (ms)', 'delonix-performance-engine' ); ?></th>
                    <th><?php esc_html_e( 'Avg TTFB (ms)', 'delonix-performance-engine' ); ?></th>
                </tr></thead><tbody>
                <?php foreach ( $devices as $device ) :
                    $before = isset( $before_map[ $device ] ) ? $before_map[ $device ] : array();
                    $after  = isset( $after_map[ $device ] ) ? $after_map[ $device ] : array();
                    ?>
                    <tr>
                        <td><span class="delonixpe-badge"><?php echo esc_html( self::device_label( $device ) ); ?></span></td>
                        <td><?php echo wp_kses( $this->cwv_cell( (string) (int) delonixpe_array_get( $before, 'samples', 0 ), (string) (int) delonixpe_array_get( $after, 'samples', 0 ), '—' ), self::UI_HTML ); ?></td>
                        <td><?php echo wp_kses( $this->cwv_cell( $this->cwv_ms( delonixpe_array_get( $before, 'p75_lcp', 0 ) ), $this->cwv_ms( delonixpe_array_get( $after, 'p75_lcp', 0 ) ), $this->cwv_delta_html( $before, $after, 'p75_lcp' ) ), self::UI_HTML ); ?></td>
                        <td><?php echo wp_kses( $this->cwv_cell( (string) delonixpe_array_get( $before, 'avg_cls', 0 ), (string) delonixpe_array_get( $after, 'avg_cls', 0 ), $this->cwv_delta_html( $before, $after, 'avg_cls', '', 3 ) ), self::UI_HTML ); ?></td>
                        <td><?php echo wp_kses( $this->cwv_cell( $this->cwv_ms( delonixpe_array_get( $before, 'avg_inp', 0 ) ), $this->cwv_ms( delonixpe_array_get( $after, 'avg_inp', 0 ) ), $this->cwv_delta_html( $before, $after, 'avg_inp' ) ), self::UI_HTML ); ?></td>
                        <td><?php echo wp_kses( $this->cwv_cell( $this->cwv_ms( delonixpe_array_get( $before, 'avg_ttfb', 0 ) ), $this->cwv_ms( delonixpe_array_get( $after, 'avg_ttfb', 0 ) ), $this->cwv_delta_html( $before, $after, 'avg_ttfb' ) ), self::UI_HTML ); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody></table></div>
            <?php endif; ?>
        </section>
        <?php
    }

    protected function cwv_ms( $value ) {
        $value = (int) $value;
        if ( $value <= 0 ) {
            return '—';
        }
        return $value > 6000 ? '>6000' : (string) $value;
    }

    protected function cwv_cell( $before, $after, $delta_html ) {
        // Current value first, then where it came from: no arrow glyphs.
        $html = '<b class="delonixpe-cwv-now">' . esc_html( $after ) . '</b><span class="delonixpe-cwv-meta">';
        if ( '—' !== $delta_html ) {
            $html .= $delta_html;
        }
        $html .= '—' === $before
            ? '<small>' . esc_html__( 'No earlier data', 'delonix-performance-engine' ) . '</small>'
            /* translators: %s: the metric value in the earlier period. */
            : '<small>' . esc_html( sprintf( __( 'was %s', 'delonix-performance-engine' ), $before ) ) . '</small>';
        return '<span class="delonixpe-cwv-cell">' . $html . '</span></span>';
    }

    protected function cwv_delta_html( $before, $after, $key, $suffix = '', $decimals = 0 ) {
        $delta = DELONIXPE_RUM::metric_delta( $before, $after, $key );
        if ( null === $delta ) {
            return '—';
        }
        $class = $delta < 0 ? 'is-better' : ( $delta > 0 ? 'is-worse' : 'is-flat' );
        $sign  = $delta > 0 ? '+' : '';
        $shown = $decimals ? number_format_i18n( $delta, $decimals ) : number_format_i18n( $delta );
        $icon  = 'is-better' === $class ? 'trend-down' : ( 'is-worse' === $class ? 'trend-up' : 'minus' );
        return '<span class="delonixpe-delta ' . esc_attr( $class ) . '">' . self::icon( $icon ) . esc_html( $sign . $shown . $suffix ) . '</span>';
    }

    public function render_diagnostics_section( $rows ) {
        ?>
        <section class="delonixpe-panel">
            <div class="delonixpe-panel-head"><div><span class="delonixpe-kicker"><?php esc_html_e( 'Field LCP', 'delonix-performance-engine' ); ?></span><h2><?php esc_html_e( 'LCP & image diagnostics', 'delonix-performance-engine' ); ?></h2><p><?php esc_html_e( 'Device-specific measurements of the LCP resource visitors reported, and its optimized variants.', 'delonix-performance-engine' ); ?></p></div><span class="delonixpe-badge"><?php esc_html_e( 'Last 7 days', 'delonix-performance-engine' ); ?></span></div>
            <?php if ( empty( $rows ) ) : ?>
                <?php $this->empty_state( __( 'No LCP diagnostics yet.', 'delonix-performance-engine' ), __( 'Browse the site as a logged-out visitor on desktop, tablet and mobile. Local RUM will populate this view.', 'delonix-performance-engine' ) ); ?>
            <?php else : ?>
                <div class="delonixpe-diagnostic-grid">
                <?php foreach ( $rows as $row ) :
                    $avg_lcp = (int) delonixpe_array_get( $row, 'avg_lcp', 0 );
                    $source_fmt = strtoupper( (string) delonixpe_array_get( $row, 'source_format', '' ) );
                    $preferred_fmt = strtoupper( (string) delonixpe_array_get( $row, 'preferred_format', '' ) );
                    $render_w = (int) delonixpe_array_get( $row, 'render_width', 0 );
                    $render_h = (int) delonixpe_array_get( $row, 'render_height', 0 );
                    $natural_w = (int) delonixpe_array_get( $row, 'natural_width', 0 );
                    $natural_h = (int) delonixpe_array_get( $row, 'natural_height', 0 );
                    ?>
                    <article class="delonixpe-diagnostic-card">
                        <div class="delonixpe-diagnostic-head"><div><strong dir="auto"><?php echo esc_html( rawurldecode( (string) delonixpe_array_get( $row, 'path', '/' ) ) ); ?></strong><span><?php echo esc_html( self::device_label( delonixpe_array_get( $row, 'device', 'unknown' ) ) ); ?></span></div><span class="delonixpe-status <?php echo $avg_lcp && $avg_lcp <= 2500 ? 'is-fresh' : 'is-expired'; ?>"><?php echo $avg_lcp ? esc_html( number_format_i18n( $avg_lcp / 1000, 1 ) . ' s' ) : '—'; ?></span></div>
                        <div class="delonixpe-diagnostic-stats">
                            <div><b><?php echo esc_html( (int) delonixpe_array_get( $row, 'avg_ttfb', 0 ) ); ?> ms</b><span><?php esc_html_e( 'Avg TTFB', 'delonix-performance-engine' ); ?></span></div>
                            <div><b><?php echo esc_html( (int) delonixpe_array_get( $row, 'cache_hit_ratio', 0 ) ); ?>%</b><span><?php esc_html_e( 'Cache hit', 'delonix-performance-engine' ); ?></span></div>
                            <div><b><?php echo $render_w && $render_h ? esc_html( $render_w . '×' . $render_h ) : '—'; ?></b><span><?php esc_html_e( 'Rendered', 'delonix-performance-engine' ); ?></span></div>
                            <div><b><?php echo $natural_w && $natural_h ? esc_html( $natural_w . '×' . $natural_h ) : '—'; ?></b><span><?php esc_html_e( 'Source', 'delonix-performance-engine' ); ?></span></div>
                        </div>
                        <div class="delonixpe-diagnostic-resource">
                            <?php $lcp_url = (string) delonixpe_array_get( $row, 'lcp_url', '' ); ?>
                            <?php if ( '' !== $lcp_url ) : ?><code title="<?php echo esc_attr( $lcp_url ); ?>"><?php echo esc_html( rawurldecode( $lcp_url ) ); ?></code><?php else : ?><em><?php esc_html_e( 'No LCP image recorded (text or background element).', 'delonix-performance-engine' ); ?></em><?php endif; ?>
                            <div><span><?php esc_html_e( 'Source:', 'delonix-performance-engine' ); ?> <strong><?php echo esc_html( $source_fmt ? $source_fmt : '—' ); ?></strong><?php echo (int) delonixpe_array_get( $row, 'source_bytes', 0 ) ? ' · ' . esc_html( size_format( (int) $row['source_bytes'], 1 ) ) : ''; ?></span><span><?php esc_html_e( 'Preferred:', 'delonix-performance-engine' ); ?> <strong><?php echo esc_html( $preferred_fmt ? $preferred_fmt : '—' ); ?></strong><?php echo (int) delonixpe_array_get( $row, 'preferred_bytes', 0 ) ? ' · ' . esc_html( size_format( (int) $row['preferred_bytes'], 1 ) ) : ''; ?></span></div>
                        </div>
                        <div class="delonixpe-diagnostic-flags">
                            <?php foreach ( (array) delonixpe_array_get( $row, 'badges', array() ) as $badge ) : ?><span class="delonixpe-badge <?php echo esc_attr( ! empty( $badge[1] ) ? 'is-good' : '' ); ?>"><?php echo esc_html( (string) $badge[0] ); ?></span><?php endforeach; ?>
                            <?php if ( ! empty( $row['oversized'] ) ) : ?><span class="delonixpe-badge is-warning"><?php esc_html_e( 'Oversized source', 'delonix-performance-engine' ); ?></span><?php endif; ?>
                            <?php if ( ! empty( $row['savings_percent'] ) ) : ?><span class="delonixpe-badge is-good"><?php echo esc_html( sprintf( /* translators: %d: percentage saved. */ __( '%d%% smaller available', 'delonix-performance-engine' ), (int) $row['savings_percent'] ) ); ?></span><?php endif; ?>
                        </div>
                        <?php if ( ! empty( $row['recommendations'] ) ) : ?><ul class="delonixpe-recommendations"><?php foreach ( (array) $row['recommendations'] as $recommendation ) : ?><li><?php echo esc_html( $recommendation ); ?></li><?php endforeach; ?></ul><?php endif; ?>
                    </article>
                <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
        <?php
    }

    protected function render_rum_table( $rum ) {
        if ( empty( $rum ) ) {
            $this->empty_state( __( 'No RUM samples yet.', 'delonix-performance-engine' ), __( 'Local measurements appear after real visitors load the front end.', 'delonix-performance-engine' ) );
            return;
        }
        ?>
        <div class="delonixpe-table-wrap"><table class="delonixpe-table"><thead><tr><th><?php esc_html_e( 'Path', 'delonix-performance-engine' ); ?></th><th><?php esc_html_e( 'Device', 'delonix-performance-engine' ); ?></th><th><?php esc_html_e( 'Samples', 'delonix-performance-engine' ); ?></th><th><?php esc_html_e( 'Avg LCP', 'delonix-performance-engine' ); ?></th><th><?php esc_html_e( 'Est. p75 LCP', 'delonix-performance-engine' ); ?></th><th><?php esc_html_e( 'Avg CLS', 'delonix-performance-engine' ); ?></th><th><?php esc_html_e( 'Avg INP', 'delonix-performance-engine' ); ?></th><th><?php esc_html_e( 'Avg TTFB', 'delonix-performance-engine' ); ?></th><th><?php esc_html_e( 'Cache hit', 'delonix-performance-engine' ); ?></th></tr></thead><tbody>
        <?php foreach ( $rum as $row ) : ?>
            <tr><td><code><?php echo esc_html( $row['path'] ); ?></code></td><td><span class="delonixpe-badge"><?php echo esc_html( self::device_label( isset( $row['device'] ) ? $row['device'] : 'unknown' ) ); ?></span></td><td><?php echo esc_html( number_format_i18n( (int) $row['samples'] ) ); ?></td><td><?php echo esc_html( (int) $row['avg_lcp'] ); ?> ms</td><td><?php echo esc_html( DELONIXPE_RUM::estimate_p75( $row ) > 6000 ? '>6000' : DELONIXPE_RUM::estimate_p75( $row ) ); ?> ms</td><td><?php echo esc_html( $row['avg_cls'] ); ?></td><td><?php echo esc_html( (int) $row['avg_inp'] ); ?> ms</td><td><?php echo esc_html( (int) $row['avg_ttfb'] ); ?> ms</td><td><?php echo esc_html( (int) round( ( (int) $row['cache_hits'] / max( 1, (int) $row['samples'] ) ) * 100 ) ); ?>%</td></tr>
        <?php endforeach; ?>
        </tbody></table></div>
        <?php
    }

    public function render_settings() {
        $settings = DELONIXPE_Settings::all();
        $compat   = DELONIXPE_Compat::detect();

        if ( ! $this->render_shell_start( 'delonix-performance-settings', __( 'Configuration', 'delonix-performance-engine' ), __( 'Settings', 'delonix-performance-engine' ), __( 'Every option in one place, grouped by what it affects. Recommended options are already on; advanced lists stay folded until you need them.', 'delonix-performance-engine' ) ) ) {
            return;
        }

        $tabs = array(
            'cache'    => array( __( 'Page cache', 'delonix-performance-engine' ), 'cache', __( 'How pages are stored, refreshed and warmed, and which requests skip the cache.', 'delonix-performance-engine' ) ),
            'delivery' => array( __( 'Delivery', 'delonix-performance-engine' ), 'delivery', __( 'Compression, the Local Edge asset cache, link prefetching and web-server integration.', 'delonix-performance-engine' ) ),
            'media'    => array( __( 'Images & media', 'delonix-performance-engine' ), 'media', __( 'Largest Contentful Paint, lazy loading and next-gen image formats.', 'delonix-performance-engine' ) ),
            'code'     => array( __( 'CSS & JavaScript', 'delonix-performance-engine' ), 'code', __( 'Minification and script loading. Test interactive pages after changing these.', 'delonix-performance-engine' ) ),
            'fonts'    => array( __( 'Fonts', 'delonix-performance-engine' ), 'font', __( 'How fonts load while the page renders.', 'delonix-performance-engine' ) ),
            'platform' => array( __( 'Cleanup & monitoring', 'delonix-performance-engine' ), 'shield', __( 'WordPress extras you can switch off, local real-user monitoring and automatic optimization.', 'delonix-performance-engine' ) ),
            'import'   => array( __( 'Import', 'delonix-performance-engine' ), 'import', __( 'Bring settings over from WP Rocket.', 'delonix-performance-engine' ) ),
        );
        ?>
        <div class="delonixpe-settings-layout" data-delonixpe-settings>
            <aside class="delonixpe-settings-side">
                <div class="delonixpe-settings-search">
                    <?php echo wp_kses( self::icon( 'search' ), self::UI_HTML ); ?>
                    <input type="search" id="delonixpe-settings-search" placeholder="<?php esc_attr_e( 'Search settings…', 'delonix-performance-engine' ); ?>" aria-label="<?php esc_attr_e( 'Search settings', 'delonix-performance-engine' ); ?>" autocomplete="off">
                </div>
                <div class="delonixpe-settings-nav" role="tablist" aria-orientation="vertical" aria-label="<?php esc_attr_e( 'Settings sections', 'delonix-performance-engine' ); ?>">
                    <?php $first = true; foreach ( $tabs as $slug => $tab ) : ?>
                        <button type="button" role="tab" id="delonixpe-tab-<?php echo esc_attr( $slug ); ?>" aria-controls="delonixpe-panel-<?php echo esc_attr( $slug ); ?>" aria-selected="<?php echo $first ? 'true' : 'false'; ?>" data-tab="<?php echo esc_attr( $slug ); ?>">
                            <?php echo wp_kses( self::icon( $tab[1] ), self::UI_HTML ); ?>
                            <span><?php echo esc_html( $tab[0] ); ?></span>
                            <span class="delonixpe-count" hidden></span>
                        </button>
                    <?php $first = false; endforeach; ?>
                </div>
                <div class="delonixpe-profile-chip">
                    <span><?php esc_html_e( 'Current profile', 'delonix-performance-engine' ); ?></span>
                    <strong><?php echo esc_html( $settings['mode'] ); ?></strong>
                    <a href="<?php echo esc_url( $this->page_url( 'delonix-performance' ) ); ?>"><?php esc_html_e( 'Change profile', 'delonix-performance-engine' ); ?></a>
                </div>
            </aside>

            <div class="delonixpe-settings-main">
                <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="delonixpe-settings-form" id="delonixpe-settings-form">
                    <input type="hidden" name="action" value="delonixpe_save">
                    <?php wp_nonce_field( 'delonixpe_save' ); ?>

                    <?php $this->settings_panel_open( 'cache', $tabs['cache'], true ); ?>
                        <div class="delonixpe-group">
                            <?php $this->setting_switch( 'page_cache', __( 'Full-page cache', 'delonix-performance-engine' ), __( 'Stores each page as static HTML so visitors get it without WordPress rendering it again.', 'delonix-performance-engine' ), $settings, 'recommended' ); ?>
                            <?php $this->setting_switch( 'smart_ttl', __( 'Intelligent lifespan', 'delonix-performance-engine' ), __( 'Home, archives and products refresh sooner; static pages last longer; freshly edited posts start short and grow as they age.', 'delonix-performance-engine' ), $settings, 'recommended' ); ?>
                            <?php $this->setting_lifespan( $settings ); ?>
                            <?php $this->setting_number( 'stale_ttl', __( 'Serve stale while rebuilding', 'delonix-performance-engine' ), __( 'After a page expires, visitors keep getting the previous copy for this long while one request rebuilds it.', 'delonix-performance-engine' ), $settings, array( 'min' => 0, 'max' => DAY_IN_SECONDS, 'suffix' => __( 'seconds', 'delonix-performance-engine' ) ) ); ?>
                        </div>
                        <div class="delonixpe-group">
                            <h3><?php esc_html_e( 'Preload', 'delonix-performance-engine' ); ?></h3>
                            <?php $this->setting_switch( 'warmup_enabled', __( 'Preload the cache automatically', 'delonix-performance-engine' ), __( 'Reads your sitemap and home page, then rebuilds purged pages in small background batches so visitors rarely hit an empty cache.', 'delonix-performance-engine' ), $settings, 'recommended' ); ?>
                            <?php $this->setting_number( 'warmup_limit', __( 'Recent posts warmed on reset', 'delonix-performance-engine' ), __( 'How many of the newest posts are queued first after the whole cache is emptied.', 'delonix-performance-engine' ), $settings, array( 'min' => 1, 'max' => 100 ) ); ?>
                        </div>
                        <div class="delonixpe-group">
                            <h3><?php esc_html_e( 'Requests', 'delonix-performance-engine' ); ?></h3>
                            <?php $this->setting_switch( 'bypass_unknown_cookies', __( 'Skip the cache for unknown cookies', 'delonix-performance-engine' ), __( 'A visitor carrying a cookie the plugin does not recognise gets a fresh page. Safer for membership and shop plugins.', 'delonix-performance-engine' ), $settings, 'recommended' ); ?>
                            <?php $this->setting_switch( 'cache_query_strings', __( 'Cache pages with query strings', 'delonix-performance-engine' ), __( 'Tracking parameters such as utm_ are always ignored. Turn this on only if other parameters never change what a page shows.', 'delonix-performance-engine' ), $settings, 'advanced' ); ?>
                            <?php $this->setting_switch( 'debug_headers', __( 'Debug headers', 'delonix-performance-engine' ), __( 'Adds a Server-Timing header saying HIT, MISS, STALE or why a request was not cached.', 'delonix-performance-engine' ), $settings ); ?>
                        </div>
                        <?php if ( DELONIXPE_Compat::sbp_gate_supported() ) : ?>
                            <div class="delonixpe-alert is-good"><strong><?php esc_html_e( 'Security gate active.', 'delonix-performance-engine' ); ?></strong><span><?php esc_html_e( 'Verified visitors and search crawlers are served from the early cache; everyone else passes the puzzle first and then gets the same cached page.', 'delonix-performance-engine' ); ?></span></div>
                        <?php elseif ( DELONIXPE_Compat::security_guard_active() ) : ?>
                            <div class="delonixpe-alert is-warning"><strong><?php esc_html_e( 'Strong Bot Puzzle cache guard detected.', 'delonix-performance-engine' ); ?></strong><span><?php esc_html_e( 'This puzzle version predates the cache gate: ad-click identifiers and scripted clients bypass the early cache. Update the puzzle to 3.0 or later.', 'delonix-performance-engine' ); ?></span></div>
                        <?php endif; ?>
                        <details class="delonixpe-more">
                            <summary><?php esc_html_e( 'Exclusions and cache rules', 'delonix-performance-engine' ); ?><small><?php esc_html_e( 'One entry per line', 'delonix-performance-engine' ); ?></small></summary>
                            <?php $this->setting_textarea( 'bypass_paths', __( 'Never cache these URLs', 'delonix-performance-engine' ), __( 'One path per line. (.*) matches anything, e.g. /product/(.*)', 'delonix-performance-engine' ), $settings ); ?>
                            <?php $this->setting_textarea( 'bypass_cookies', __( 'Never cache when these cookies are present', 'delonix-performance-engine' ), __( 'Cookie names or prefixes.', 'delonix-performance-engine' ), $settings ); ?>
                            <?php $this->setting_textarea( 'bypass_user_agents', __( 'Never cache for these browsers or bots', 'delonix-performance-engine' ), __( 'Parts of the User-Agent string.', 'delonix-performance-engine' ), $settings ); ?>
                            <?php $this->setting_textarea( 'always_purge_urls', __( 'Always purge these URLs', 'delonix-performance-engine' ), __( 'Removed from the cache whenever any post or page changes.', 'delonix-performance-engine' ), $settings ); ?>
                            <?php $this->setting_textarea( 'warmup_exclusions', __( 'Never preload these URLs', 'delonix-performance-engine' ), __( 'Paths the preloader skips.', 'delonix-performance-engine' ), $settings ); ?>
                            <?php $this->setting_textarea( 'allowed_query_keys', __( 'Query parameters that may be cached', 'delonix-performance-engine' ), __( 'Each value gets its own cached copy.', 'delonix-performance-engine' ), $settings ); ?>
                            <?php $this->setting_textarea( 'allowed_cookie_prefixes', __( 'Cookies that are safe to ignore', 'delonix-performance-engine' ), __( 'Analytics and consent cookies that never change page content.', 'delonix-performance-engine' ), $settings ); ?>
                            <?php $this->setting_textarea( 'vary_cookie_names', __( 'Cookies that create separate copies', 'delonix-performance-engine' ), __( 'Use only when a public page legitimately changes with a named cookie.', 'delonix-performance-engine' ), $settings ); ?>
                            <?php $this->setting_textarea( 'security_bypass_query_keys', __( 'Parameters reserved for security plugins', 'delonix-performance-engine' ), __( 'Requests with these always reach WordPress, e.g. ad-click identifiers.', 'delonix-performance-engine' ), $settings ); ?>
                            <?php $this->setting_textarea( 'ignore_donotcache_from', __( 'Ignore DONOTCACHEPAGE from', 'delonix-performance-engine' ), __( 'Plugin or theme folders whose DONOTCACHEPAGE is ignored for guests. Those pages are kept at most 10 hours so their nonces stay valid.', 'delonix-performance-engine' ), $settings ); ?>
                        </details>
                        <?php $this->render_auto_exclusions(); ?>
                    <?php $this->settings_panel_close(); ?>

                    <?php $this->settings_panel_open( 'delivery', $tabs['delivery'] ); ?>
                        <div class="delonixpe-group">
                            <h3><?php esc_html_e( 'Compression & assets', 'delonix-performance-engine' ); ?></h3>
                            <?php $this->setting_switch( 'precompress_gzip', __( 'Gzip copies', 'delonix-performance-engine' ), __( 'Stores a compressed copy of every cached page so it is never compressed on the fly.', 'delonix-performance-engine' ), $settings, 'recommended' ); ?>
                            <?php $this->setting_switch( 'precompress_brotli', __( 'Brotli copies', 'delonix-performance-engine' ), __( 'Smaller than gzip; used when the PHP Brotli extension is installed.', 'delonix-performance-engine' ), $settings, 'recommended' ); ?>
                            <?php $this->setting_switch( 'asset_edge', __( 'Local Edge asset cache', 'delonix-performance-engine' ), __( 'Serves CSS, JavaScript, fonts and images from content-hashed files that browsers may cache for a year.', 'delonix-performance-engine' ), $settings, 'recommended' ); ?>
                        </div>
                        <div class="delonixpe-group">
                            <h3><?php esc_html_e( 'Connections & navigation', 'delonix-performance-engine' ); ?></h3>
                            <?php $this->setting_switch( 'smart_preconnect', __( 'Preconnect to busy third-party hosts', 'delonix-performance-engine' ), __( 'Opens connections early to the two external origins your pages use most.', 'delonix-performance-engine' ), $settings ); ?>
                            <?php $this->setting_switch( 'speculation_prefetch', __( 'Prefetch links on hover', 'delonix-performance-engine' ), __( 'Fetches a page as soon as the pointer rests on its link, so the click feels instant.', 'delonix-performance-engine' ), $settings, 'recommended' ); ?>
                            <?php $this->extra_settings( 'navigation', $settings ); ?>
                        </div>
                        <details class="delonixpe-more">
                            <summary><?php esc_html_e( 'DNS prefetch hosts', 'delonix-performance-engine' ); ?><small><?php esc_html_e( 'One entry per line', 'delonix-performance-engine' ); ?></small></summary>
                            <?php $this->setting_textarea( 'dns_prefetch_hosts', __( 'DNS prefetch', 'delonix-performance-engine' ), __( 'External hosts, e.g. //cdn.example.com', 'delonix-performance-engine' ), $settings ); ?>
                        </details>
                        <?php $this->render_origin_server_config(); ?>
                    <?php $this->settings_panel_close(); ?>

                    <?php $this->settings_panel_open( 'media', $tabs['media'] ); ?>
                        <div class="delonixpe-group">
                            <h3><?php esc_html_e( 'Largest Contentful Paint', 'delonix-performance-engine' ); ?></h3>
                            <?php $this->extra_settings( 'lcp', $settings ); ?>
                            <?php $this->setting_number( 'eager_image_count', __( 'Images loaded eagerly', 'delonix-performance-engine' ), __( 'This many images at the top of the page load immediately; the rest load as the visitor scrolls.', 'delonix-performance-engine' ), $settings, array( 'min' => 1, 'max' => 6 ) ); ?>
                        </div>
                        <div class="delonixpe-group">
                            <h3><?php esc_html_e( 'Loading', 'delonix-performance-engine' ); ?></h3>
                            <?php $this->setting_switch( 'lazy_images', __( 'Lazy-load images', 'delonix-performance-engine' ), __( 'Images further down the page load only when the visitor scrolls near them.', 'delonix-performance-engine' ), $settings, 'recommended' ); ?>
                            <?php $this->setting_switch( 'lazy_iframes', __( 'Lazy-load iframes', 'delonix-performance-engine' ), __( 'Maps, embeds and other frames load when they come into view.', 'delonix-performance-engine' ), $settings, 'recommended' ); ?>
                            <?php $this->setting_switch( 'image_dimensions', __( 'Add missing image sizes', 'delonix-performance-engine' ), __( 'Writes width and height so the layout does not jump while images load.', 'delonix-performance-engine' ), $settings, 'recommended' ); ?>
                            <?php $this->extra_settings( 'loading', $settings ); ?>
                        </div>
                        <div class="delonixpe-group">
                            <h3><?php esc_html_e( 'Next-gen formats', 'delonix-performance-engine' ); ?></h3>
                            <?php $this->setting_switch( 'generate_webp', __( 'Create WebP versions', 'delonix-performance-engine' ), __( 'New uploads get a WebP copy; existing images can be converted from the Media screen.', 'delonix-performance-engine' ), $settings, 'recommended' ); ?>
                            <?php $this->extra_settings( 'formats', $settings ); ?>
                            <?php $this->setting_switch( 'image_delivery', __( 'Serve the optimized versions', 'delonix-performance-engine' ), __( 'Pages point to the smallest format the visitor\'s browser supports.', 'delonix-performance-engine' ), $settings, 'recommended' ); ?>
                            <?php $this->setting_switch( 'nextgen_markup', __( 'Use picture tags', 'delonix-performance-engine' ), __( 'Wraps images in a picture element with next-gen sources and the original as fallback.', 'delonix-performance-engine' ), $settings ); ?>
                            <?php $this->setting_switch( 'responsive_images', __( 'Repair responsive sizes', 'delonix-performance-engine' ), __( 'Fixes srcset and sizes so phones download smaller images.', 'delonix-performance-engine' ), $settings, 'recommended' ); ?>
                            <?php $this->extra_settings( 'formats-after', $settings ); ?>
                            <?php $this->setting_number( 'image_quality', __( 'Image quality', 'delonix-performance-engine' ), __( 'Higher is sharper and larger. 80–85 suits most sites.', 'delonix-performance-engine' ), $settings, array( 'min' => 45, 'max' => 95, 'suffix' => '45–95' ) ); ?>
                        </div>
                        <details class="delonixpe-more">
                            <summary><?php esc_html_e( 'Lazy-load exclusions', 'delonix-performance-engine' ); ?><small><?php esc_html_e( 'One entry per line', 'delonix-performance-engine' ); ?></small></summary>
                            <?php $this->setting_textarea( 'lazy_exclusions', __( 'Never lazy-load', 'delonix-performance-engine' ), __( 'Image file names, classes or domains.', 'delonix-performance-engine' ), $settings ); ?>
                        </details>
                    <?php $this->settings_panel_close(); ?>

                    <?php $this->settings_panel_open( 'code', $tabs['code'] ); ?>
                        <div class="delonixpe-alert is-warning"><strong><?php esc_html_e( 'Test before production.', 'delonix-performance-engine' ); ?></strong><span><?php esc_html_e( 'These options change how pages render. After changing them, check menus, forms, sliders and checkout as a logged-out visitor.', 'delonix-performance-engine' ); ?></span></div>
                        <div class="delonixpe-group">
                            <h3><?php esc_html_e( 'HTML & CSS', 'delonix-performance-engine' ); ?></h3>
                            <?php $this->setting_switch( 'html_minify', __( 'Minify HTML', 'delonix-performance-engine' ), __( 'Removes whitespace and comments from cached pages.', 'delonix-performance-engine' ), $settings, 'recommended' ); ?>
                            <?php $this->setting_switch( 'asset_minify_css', __( 'Minify CSS', 'delonix-performance-engine' ), __( 'Shrinks stylesheets served from the Local Edge cache.', 'delonix-performance-engine' ), $settings, 'recommended' ); ?>
                            <?php $this->extra_settings( 'css', $settings ); ?>
                        </div>
                        <div class="delonixpe-group">
                            <h3><?php esc_html_e( 'JavaScript', 'delonix-performance-engine' ); ?></h3>
                            <?php $this->setting_switch( 'defer_js', __( 'Defer JavaScript', 'delonix-performance-engine' ), __( 'Scripts run after the page is parsed, respecting the order WordPress registered them in.', 'delonix-performance-engine' ), $settings, 'recommended' ); ?>
                            <?php $this->setting_switch( 'asset_minify_js', __( 'Minify JavaScript', 'delonix-performance-engine' ), __( 'Conservative whitespace and comment removal only.', 'delonix-performance-engine' ), $settings ); ?>
                            <?php $this->extra_settings( 'js', $settings ); ?>
                        </div>
                        <details class="delonixpe-more">
                            <summary><?php esc_html_e( 'Exclusions and safelists', 'delonix-performance-engine' ); ?><small><?php esc_html_e( 'Fragments or regular expressions, one per line', 'delonix-performance-engine' ); ?></small></summary>
                            <?php $this->setting_textarea( 'css_exclusions', __( 'Stylesheets left untouched', 'delonix-performance-engine' ), __( 'Not minified, mirrored or loaded asynchronously.', 'delonix-performance-engine' ), $settings ); ?>
                            <?php $this->extra_settings( 'css-exclusions', $settings ); ?>
                            <?php $this->setting_textarea( 'js_minify_exclusions', __( 'Scripts left untouched', 'delonix-performance-engine' ), __( 'Not minified or mirrored.', 'delonix-performance-engine' ), $settings ); ?>
                            <?php $this->setting_textarea( 'defer_exclusions', __( 'Never defer', 'delonix-performance-engine' ), __( 'Script handles or URL fragments.', 'delonix-performance-engine' ), $settings ); ?>
                            <?php $this->extra_settings( 'js-exclusions', $settings ); ?>
                        </details>
                    <?php $this->settings_panel_close(); ?>

                    <?php $this->settings_panel_open( 'fonts', $tabs['fonts'] ); ?>
                        <div class="delonixpe-group">
                            <?php $this->setting_switch( 'font_display_swap', __( 'Show text while fonts load', 'delonix-performance-engine' ), __( 'Adds font-display: swap so text appears in a fallback font instead of staying invisible.', 'delonix-performance-engine' ), $settings, 'recommended' ); ?>
                            <?php $this->extra_settings( 'fonts', $settings ); ?>
                        </div>
                        <details class="delonixpe-more">
                            <summary><?php esc_html_e( 'Fonts to preload', 'delonix-performance-engine' ); ?><small><?php esc_html_e( 'One entry per line', 'delonix-performance-engine' ); ?></small></summary>
                            <?php $this->setting_textarea( 'preload_font_urls', __( 'Preload fonts', 'delonix-performance-engine' ), __( 'Font file URLs or paths (woff2 recommended).', 'delonix-performance-engine' ), $settings ); ?>
                        </details>
                    <?php $this->settings_panel_close(); ?>

                    <?php $this->settings_panel_open( 'platform', $tabs['platform'] ); ?>
                        <div class="delonixpe-group">
                            <h3><?php esc_html_e( 'WordPress cleanup', 'delonix-performance-engine' ); ?></h3>
                            <?php $this->setting_switch( 'disable_emojis', __( 'Remove emoji scripts', 'delonix-performance-engine' ), __( 'Browsers draw emoji themselves; WordPress\' extra script and styles are not needed.', 'delonix-performance-engine' ), $settings, 'recommended' ); ?>
                            <?php $this->setting_switch( 'disable_embeds', __( 'Remove the embed script', 'delonix-performance-engine' ), __( 'Stops loading wp-embed, used only when other sites embed your posts.', 'delonix-performance-engine' ), $settings, 'recommended' ); ?>
                            <?php $this->setting_switch( 'disable_dashicons_guests', __( 'Remove Dashicons for visitors', 'delonix-performance-engine' ), __( 'The admin icon font is skipped for logged-out visitors. Turn off if your theme shows Dashicons.', 'delonix-performance-engine' ), $settings ); ?>
                        </div>
                        <div class="delonixpe-group">
                            <h3><?php esc_html_e( 'AI agent readiness', 'delonix-performance-engine' ); ?></h3>
                            <?php $this->setting_switch( 'agent_llms_txt', __( 'Generate llms.txt', 'delonix-performance-engine' ), __( 'Serves /llms.txt, a Markdown map of your main pages, shop and blog categories for AI assistants. Skipped when a real file or an SEO plugin already provides one, or when search engines are discouraged.', 'delonix-performance-engine' ), $settings, 'recommended' ); ?>
                            <?php $this->setting_switch( 'agent_ard', __( 'Agent resource manifest (ARD)', 'delonix-performance-engine' ), __( 'Publishes /.well-known/ard.json when a plugin registers an agent resource such as an MCP server. Nothing is published otherwise.', 'delonix-performance-engine' ), $settings, 'recommended' ); ?>
                            <?php $this->setting_switch( 'agent_fast_404', __( 'Fast 404 for machine files', 'delonix-performance-engine' ), __( 'Missing .txt, .json and /.well-known/ addresses get a plain 404 instead of the full theme page, so crawlers and audits do not time out.', 'delonix-performance-engine' ), $settings, 'recommended' ); ?>
                            <?php $this->setting_switch( 'agent_accessibility', __( 'Repair the accessibility tree', 'delonix-performance-engine' ), __( 'Names icon-only links, buttons and dialogs and removes list or menu roles that contain no items, so screen readers and AI agents can use the page.', 'delonix-performance-engine' ), $settings, 'recommended' ); ?>
                        </div>
                        <div class="delonixpe-group">
                            <h3><?php esc_html_e( 'Monitoring & automation', 'delonix-performance-engine' ); ?></h3>
                            <?php $this->setting_switch( 'rum_enabled', __( 'Real-user monitoring', 'delonix-performance-engine' ), __( 'Measures LCP, CLS, INP and TTFB in visitors\' browsers. Data stays in your database.', 'delonix-performance-engine' ), $settings, 'recommended' ); ?>
                            <?php $this->setting_number( 'rum_sample_rate', __( 'Share of visits measured', 'delonix-performance-engine' ), __( '0.25 means one visit in four.', 'delonix-performance-engine' ), $settings, array( 'min' => 0, 'max' => 1, 'step' => '0.01', 'suffix' => '0–1' ) ); ?>
                            <?php $this->extra_settings( 'monitoring', $settings ); ?>
                            <?php $this->setting_switch( 'compatibility_guard', __( 'Compatibility guard', 'delonix-performance-engine' ), __( 'Steps back automatically when another cache or optimizer plugin is active.', 'delonix-performance-engine' ), $settings, 'recommended' ); ?>
                        </div>
                        <div class="delonixpe-group">
                            <h3><?php esc_html_e( 'Detected environment', 'delonix-performance-engine' ); ?></h3>
                            <div class="delonixpe-setting"><div class="delonixpe-setting-copy"><p><?php echo $compat ? esc_html( implode( ', ', array_values( $compat ) ) ) : esc_html__( 'No major integration detected.', 'delonix-performance-engine' ); ?></p></div></div>
                        </div>
                    <?php $this->settings_panel_close(); ?>

                    <div class="delonixpe-no-results" hidden><?php esc_html_e( 'No setting matches your search.', 'delonix-performance-engine' ); ?></div>

                    <div class="delonixpe-savebar" data-delonixpe-savebar>
                        <span class="delonixpe-savebar-text">
                            <span class="is-clean-only"><?php esc_html_e( 'All changes saved', 'delonix-performance-engine' ); ?></span>
                            <span class="is-dirty-only"><?php esc_html_e( 'You have unsaved changes', 'delonix-performance-engine' ); ?></span>
                        </span>
                        <span class="delonixpe-savebar-actions">
                            <button type="reset" class="delonixpe-btn is-dirty-only"><?php echo wp_kses( self::btn_content( 'undo', __( 'Discard', 'delonix-performance-engine' ) ), self::UI_HTML ); ?></button>
                            <button type="submit" class="delonixpe-btn is-primary"><?php echo wp_kses( self::btn_content( 'save', __( 'Save settings', 'delonix-performance-engine' ) ), self::UI_HTML ); ?></button>
                        </span>
                    </div>
                </form>

                <?php $this->settings_panel_open( 'import', $tabs['import'] ); ?>
                    <?php $this->render_rocket_import(); ?>
                <?php $this->settings_panel_close(); ?>
            </div>
        </div>
        <?php
        $this->render_shell_end();
    }

    /**
     * Settings rows an add-on prints in place of $slot. Without one, the CSS &
     * JavaScript tab names what Delonix PE Pro adds there, once.
     */
    protected function extra_settings( $slot, $settings ) {
        if ( 'css' !== $slot ) {
            return;
        }
        ?>
        <div class="delonixpe-setting"><div class="delonixpe-setting-copy"><p><?php
            printf(
                /* translators: %s: link to the Delonix Performance Engine Pro page. */
                esc_html__( 'Critical CSS, unused CSS removal and JavaScript delay are part of %s.', 'delonix-performance-engine' ),
                '<a href="https://delonix.biz/" target="_blank" rel="noopener noreferrer">Delonix PE Pro</a>'
            );
        ?></p></div></div>
        <?php
    }

    protected function settings_panel_open( $slug, $tab, $active = false ) {
        ?>
        <section class="delonixpe-settings-panel" id="delonixpe-panel-<?php echo esc_attr( $slug ); ?>" role="tabpanel" aria-labelledby="delonixpe-tab-<?php echo esc_attr( $slug ); ?>" data-panel="<?php echo esc_attr( $slug ); ?>"<?php echo $active ? '' : ' data-start-hidden'; ?>>
            <header><h2><?php echo esc_html( $tab[0] ); ?></h2><p><?php echo esc_html( $tab[2] ); ?></p></header>
        <?php
    }

    protected function settings_panel_close() {
        echo '</section>';
    }

    protected function setting_tag( $tag ) {
        $labels = array(
            'recommended' => __( 'Recommended', 'delonix-performance-engine' ),
            'advanced'    => __( 'Advanced', 'delonix-performance-engine' ),
            'risky'       => __( 'Test first', 'delonix-performance-engine' ),
        );
        if ( isset( $labels[ $tag ] ) ) {
            echo '<span class="delonixpe-tag is-' . esc_attr( $tag ) . '">' . esc_html( $labels[ $tag ] ) . '</span>';
        }
    }

    protected function setting_switch( $key, $label, $help, $settings, $tag = '' ) {
        $id = 'delonixpe-setting-' . sanitize_html_class( $key );
        ?>
        <div class="delonixpe-setting" data-setting="<?php echo esc_attr( $key ); ?>">
            <div class="delonixpe-setting-copy">
                <label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?><?php $this->setting_tag( $tag ); ?></label>
                <?php if ( $help ) : ?><p><?php echo esc_html( $help ); ?></p><?php endif; ?>
            </div>
            <div class="delonixpe-setting-control">
                <span class="delonixpe-switch-control">
                    <input type="hidden" name="settings[<?php echo esc_attr( $key ); ?>]" value="0">
                    <input id="<?php echo esc_attr( $id ); ?>" type="checkbox" role="switch" name="settings[<?php echo esc_attr( $key ); ?>]" value="1" <?php checked( ! empty( $settings[ $key ] ) ); ?>>
                    <i aria-hidden="true"></i>
                </span>
            </div>
        </div>
        <?php
    }

    protected function setting_number( $key, $label, $help, $settings, $args = array() ) {
        $args = wp_parse_args( $args, array( 'min' => null, 'max' => null, 'step' => '1', 'suffix' => '' ) );
        $id = 'delonixpe-number-' . sanitize_html_class( $key );
        ?>
        <div class="delonixpe-setting" data-setting="<?php echo esc_attr( $key ); ?>">
            <div class="delonixpe-setting-copy">
                <label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></label>
                <?php if ( $help ) : ?><p><?php echo esc_html( $help ); ?></p><?php endif; ?>
            </div>
            <div class="delonixpe-setting-control">
                <span class="delonixpe-input-with-suffix"><input id="<?php echo esc_attr( $id ); ?>" type="number" name="settings[<?php echo esc_attr( $key ); ?>]" value="<?php echo esc_attr( $settings[ $key ] ); ?>" step="<?php echo esc_attr( $args['step'] ); ?>"<?php echo null !== $args['min'] ? ' min="' . esc_attr( $args['min'] ) . '"' : ''; ?><?php echo null !== $args['max'] ? ' max="' . esc_attr( $args['max'] ) . '"' : ''; ?>><?php if ( $args['suffix'] ) : ?><em><?php echo esc_html( $args['suffix'] ); ?></em><?php endif; ?></span>
            </div>
        </div>
        <?php
    }

    protected function setting_lifespan( $settings ) {
        $units = array(
            'minutes' => __( 'minutes', 'delonix-performance-engine' ),
            'hours'   => __( 'hours', 'delonix-performance-engine' ),
            'days'    => __( 'days', 'delonix-performance-engine' ),
        );
        ?>
        <div class="delonixpe-setting" data-setting="cache_lifespan">
            <div class="delonixpe-setting-copy">
                <label for="delonixpe-number-cache_lifespan"><?php esc_html_e( 'Cache lifespan', 'delonix-performance-engine' ); ?></label>
                <p><?php esc_html_e( 'Pages are rebuilt after this and removed from disk once stale. 0 means no timed expiry.', 'delonix-performance-engine' ); ?></p>
            </div>
            <div class="delonixpe-setting-control">
                <span class="delonixpe-input-with-suffix">
                    <input id="delonixpe-number-cache_lifespan" type="number" min="0" step="1" name="settings[cache_lifespan]" value="<?php echo esc_attr( (int) $settings['cache_lifespan'] ); ?>">
                    <select name="settings[cache_lifespan_unit]" aria-label="<?php esc_attr_e( 'Lifespan unit', 'delonix-performance-engine' ); ?>">
                        <?php foreach ( $units as $value => $label ) : ?>
                            <option value="<?php echo esc_attr( $value ); ?>"<?php selected( $settings['cache_lifespan_unit'], $value ); ?>><?php echo esc_html( $label ); ?></option>
                        <?php endforeach; ?>
                    </select>
                </span>
            </div>
        </div>
        <?php
    }

    protected function setting_textarea( $key, $label, $help, $settings ) {
        $id = 'delonixpe-textarea-' . sanitize_html_class( $key );
        ?>
        <div class="delonixpe-setting is-stacked" data-setting="<?php echo esc_attr( $key ); ?>">
            <div class="delonixpe-setting-copy">
                <label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></label>
                <?php if ( $help ) : ?><p><?php echo esc_html( $help ); ?></p><?php endif; ?>
            </div>
            <div class="delonixpe-setting-control">
                <textarea id="<?php echo esc_attr( $id ); ?>" name="settings[<?php echo esc_attr( $key ); ?>]" rows="5" spellcheck="false"><?php echo esc_textarea( implode( "\n", (array) $settings[ $key ] ) ); ?></textarea>
            </div>
        </div>
        <?php
    }

    /** Read-only list of the pages excluded automatically, with where each came from. */
    protected function render_auto_exclusions() {
        $stored = DELONIXPE_Exclusions::stored();
        ?>
        <section class="delonixpe-panel delonixpe-settings-card">
            <div class="delonixpe-panel-head"><div><span class="delonixpe-kicker"><?php esc_html_e( 'Automatic', 'delonix-performance-engine' ); ?></span><h2><?php esc_html_e( 'Never cached (detected)', 'delonix-performance-engine' ); ?></h2></div></div>
            <p><?php esc_html_e( 'Found from your plugins\' own settings and kept up to date when pages or plugins change. Add your own rules under Cache policy.', 'delonix-performance-engine' ); ?></p>
            <div class="delonixpe-table-wrap"><table class="delonixpe-table is-compact"><thead><tr><th><?php esc_html_e( 'URL rule', 'delonix-performance-engine' ); ?></th><th><?php esc_html_e( 'Source', 'delonix-performance-engine' ); ?></th></tr></thead><tbody>
            <?php foreach ( (array) $stored['paths'] as $row ) : ?>
                <tr><td><code><?php echo esc_html( $row['pattern'] ); ?></code></td><td><?php echo esc_html( $row['source'] ); ?></td></tr>
            <?php endforeach; ?>
            </tbody></table></div>
        </section>
        <?php
    }

    protected function render_rocket_import() {
        $preview = get_transient( 'delonixpe_rocket_preview_' . get_current_user_id() );
        $installed = is_array( get_option( 'wp_rocket_settings', null ) );
        $labels = array(
            'applied'      => __( 'Applied', 'delonix-performance-engine' ),
            'approx'       => __( 'Approximated', 'delonix-performance-engine' ),
            'default'      => __( 'Already the default', 'delonix-performance-engine' ),
            'not-applied'  => __( 'Not applied', 'delonix-performance-engine' ),
            'unsupported'  => __( 'Not supported', 'delonix-performance-engine' ),
            'deprecated'   => __( 'Deprecated', 'delonix-performance-engine' ),
            'not-imported' => __( 'Not imported', 'delonix-performance-engine' ),
        );
        ?>
        <section class="delonixpe-panel delonixpe-settings-card" id="delonixpe-rocket-import">
            <div class="delonixpe-panel-head"><div><span class="delonixpe-kicker"><?php esc_html_e( 'Migration', 'delonix-performance-engine' ); ?></span><h2><?php esc_html_e( 'Import WP Rocket settings', 'delonix-performance-engine' ); ?></h2></div></div>
            <p><?php esc_html_e( 'Upload the JSON file from WP Rocket › Tools › Export settings. You see exactly what will change before anything is saved. License and API keys in the file are never imported.', 'delonix-performance-engine' ); ?></p>
            <form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="delonixpe-inline-form">
                <input type="hidden" name="action" value="delonixpe_rocket_preview">
                <?php wp_nonce_field( 'delonixpe_rocket_preview' ); ?>
                <input type="file" name="rocket_settings" accept=".json,application/json">
                <button type="submit" class="delonixpe-btn is-secondary"><?php echo wp_kses( self::btn_content( 'eye', __( 'Preview import', 'delonix-performance-engine' ) ), self::UI_HTML ); ?></button>
                <?php if ( $installed ) : ?>
                    <button type="submit" name="from_installed" value="1" class="delonixpe-btn is-secondary"><?php echo wp_kses( self::btn_content( 'file-down', __( 'Read from installed WP Rocket', 'delonix-performance-engine' ) ), self::UI_HTML ); ?></button>
                <?php endif; ?>
            </form>
            <?php if ( is_array( $preview ) && ! empty( $preview['report'] ) ) : ?>
                <div class="delonixpe-table-wrap"><table class="delonixpe-table is-compact"><thead><tr><th><?php esc_html_e( 'WP Rocket option', 'delonix-performance-engine' ); ?></th><th><?php esc_html_e( 'Result', 'delonix-performance-engine' ); ?></th><th><?php esc_html_e( 'Details', 'delonix-performance-engine' ); ?></th></tr></thead><tbody>
                <?php foreach ( $preview['report'] as $row ) : ?>
                    <tr><td><code><?php echo esc_html( $row['key'] ); ?></code></td><td><?php echo esc_html( isset( $labels[ $row['status'] ] ) ? $labels[ $row['status'] ] : $row['status'] ); ?></td><td><?php echo esc_html( $row['note'] ); ?></td></tr>
                <?php endforeach; ?>
                </tbody></table></div>
                <?php $this->action_form( 'delonixpe_rocket_apply', 'delonixpe_rocket_apply', __( 'Apply these settings', 'delonix-performance-engine' ), 'primary', __( 'Apply the imported settings now? The profile becomes Custom.', 'delonix-performance-engine' ), 'check' ); ?>
            <?php endif; ?>
        </section>
        <?php
    }

    /** Suggested privacy policy text (Settings > Privacy). */
    public function privacy_policy_content() {
        if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
            return;
        }
        $text  = '<h2>' . esc_html__( 'Performance measurement (optional)', 'delonix-performance-engine' ) . '</h2>';
        $text .= '<p>' . esc_html__( 'If real-user monitoring is enabled, this site collects Core Web Vitals, the page path, the device class and the cache state from a sample of visitors. This data is stored only in this site\'s database. It is not sent to Delonix or to any third party.', 'delonix-performance-engine' ) . '</p>';
        $text .= '<p>' . esc_html__( 'A short-lived, salted hash of the visitor\'s IP address is used only to rate-limit requests. It is not stored in the monitoring tables.', 'delonix-performance-engine' ) . '</p>';
        $text .= '<h2>' . esc_html__( 'Video embeds', 'delonix-performance-engine' ) . '</h2>';
        $text .= '<p>' . esc_html__( 'If click-to-play video embeds are enabled, videos from YouTube, Vimeo or Aparat load only after the visitor clicks play. Those services may then collect data under their own privacy policies.', 'delonix-performance-engine' ) . '</p>';
        wp_add_privacy_policy_content( 'Delonix Performance Engine', wp_kses_post( wpautop( $text, false ) ) );
    }

    public function rocket_preview() {
        if ( ! current_user_can( 'manage_options' ) ) {
            $this->deny();
        }
        check_admin_referer( 'delonixpe_rocket_preview' );
        if ( ! empty( $_POST['from_installed'] ) ) {
            $data = DELONIXPE_Settings_Importer::decode( wp_json_encode( get_option( 'wp_rocket_settings', array() ) ) );
        } else {
            $tmp = isset( $_FILES['rocket_settings']['tmp_name'] ) ? sanitize_text_field( (string) $_FILES['rocket_settings']['tmp_name'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Server-generated upload path; nonce checked above and is_uploaded_file() verifies it.
            $size = isset( $_FILES['rocket_settings']['size'] ) ? absint( $_FILES['rocket_settings']['size'] ) : 0;
            $data = ( $tmp && is_uploaded_file( $tmp ) && $size > 0 && $size < 1048576 )
                ? DELONIXPE_Settings_Importer::decode( (string) file_get_contents( $tmp ) ) // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads a verified local upload temp file.
                : new WP_Error( 'delonixpe_rocket_json', __( 'Choose a WP Rocket settings file.', 'delonix-performance-engine' ) );
        }
        if ( is_wp_error( $data ) ) {
            wp_safe_redirect( $this->page_url( 'delonix-performance-settings', 'rocket-error' ) . '#delonixpe-rocket-import' );
            exit;
        }
        $mapped = DELONIXPE_Settings_Importer::map( $data, DELONIXPE_Settings::all() );
        set_transient( 'delonixpe_rocket_preview_' . get_current_user_id(), $mapped, HOUR_IN_SECONDS );
        wp_safe_redirect( $this->page_url( 'delonix-performance-settings', 'rocket-preview' ) . '#delonixpe-rocket-import' );
        exit;
    }

    public function rocket_apply() {
        if ( ! current_user_can( 'manage_options' ) ) {
            $this->deny();
        }
        check_admin_referer( 'delonixpe_rocket_apply' );
        $key = 'delonixpe_rocket_preview_' . get_current_user_id();
        $mapped = get_transient( $key );
        if ( ! is_array( $mapped ) || ! isset( $mapped['settings'] ) ) {
            wp_safe_redirect( $this->page_url( 'delonix-performance-settings', 'rocket-error' ) );
            exit;
        }
        DELONIXPE_Settings_Importer::apply( $mapped['settings'] );
        delete_transient( $key );
        wp_safe_redirect( $this->page_url( 'delonix-performance-settings', 'rocket-applied' ) );
        exit;
    }

    protected function detect_web_server() {
        $software = isset( $_SERVER['SERVER_SOFTWARE'] ) ? strtolower( sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) ) : '';

        if ( strpos( $software, 'litespeed' ) !== false ) {
            return 'litespeed';
        }
        if ( strpos( $software, 'nginx' ) !== false ) {
            return 'nginx';
        }
        if ( strpos( $software, 'apache' ) !== false ) {
            return 'apache';
        }

        return 'unknown';
    }

    protected function render_origin_server_config() {
        $server   = $this->detect_web_server();
        $software = isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : '';
        $labels   = array(
            'apache'    => __( 'Apache', 'delonix-performance-engine' ),
            'nginx'     => __( 'Nginx', 'delonix-performance-engine' ),
            'litespeed' => __( 'LiteSpeed', 'delonix-performance-engine' ),
            'unknown'   => __( 'Unknown', 'delonix-performance-engine' ),
        );
        $nginx_snippet = "location ^~ /wp-content/cache/delonix-performance/assets/ {\n    expires 1y;\n    add_header Cache-Control \"public, max-age=31536000, immutable\";\n    add_header Access-Control-Allow-Origin \"*\";\n    gzip_static on;\n    brotli_static on;\n}";
        ?>
        <section class="delonixpe-panel delonixpe-settings-card">
            <div class="delonixpe-panel-head"><div><span class="delonixpe-kicker"><?php esc_html_e( 'Delivery', 'delonix-performance-engine' ); ?></span><h2><?php esc_html_e( 'Origin server config', 'delonix-performance-engine' ); ?></h2></div></div>
            <p><?php echo esc_html( sprintf( /* translators: 1: web server name, 2: server software string. */ __( 'Detected web server: %1$s (%2$s)', 'delonix-performance-engine' ), $labels[ $server ], $software ? $software : __( 'not reported', 'delonix-performance-engine' ) ) ); ?></p>
            <?php if ( 'apache' === $server ) : ?>
                <div class="delonixpe-alert is-inline is-good"><strong><?php esc_html_e( 'Apache detected.', 'delonix-performance-engine' ); ?></strong><span><?php esc_html_e( 'DelonixPE writes .htaccess rules for Local Edge assets automatically when the immutable asset cache is enabled.', 'delonix-performance-engine' ); ?></span></div>
            <?php elseif ( 'litespeed' === $server ) : ?>
                <div class="delonixpe-alert is-inline"><strong><?php esc_html_e( 'LiteSpeed detected.', 'delonix-performance-engine' ); ?></strong><span><?php esc_html_e( 'LiteSpeed honors Apache-style .htaccess rules, so Cache-Control headers for Local Edge assets already apply. gzip_static and brotli_static still require server-level modules to be enabled.', 'delonix-performance-engine' ); ?></span></div>
            <?php else : ?>
                <div class="delonixpe-alert is-inline is-warning"><strong><?php esc_html_e( 'Apache .htaccess will not apply.', 'delonix-performance-engine' ); ?></strong><span><?php esc_html_e( 'Local Edge asset headers and precompressed static files must be configured in your origin web server.', 'delonix-performance-engine' ); ?></span></div>
                <label class="delonixpe-field is-textarea">
                    <span><strong><?php esc_html_e( 'Nginx snippet', 'delonix-performance-engine' ); ?></strong><small><?php esc_html_e( 'Add inside your server block.', 'delonix-performance-engine' ); ?></small></span>
                    <textarea readonly rows="8" spellcheck="false"><?php echo esc_textarea( $nginx_snippet ); ?></textarea>
                </label>
            <?php endif; ?>
            <?php $this->render_server_rewrite( $server ); ?>
        </section>
        <?php
    }

    /**
     * "Serve cached pages directly from the web server": the switch, what state
     * the rules are in, and the rules/snippet for manual installation.
     */
    protected function render_server_rewrite( $server ) {
        $settings = DELONIXPE_Settings::all();
        $status   = DELONIXPE_Server_Rewrite::status();
        $state    = isset( $status['state'] ) ? (string) $status['state'] : 'off';
        $problems = DELONIXPE_Server_Rewrite::problems();
        $config   = DELONIXPE_Dropin_Manager::build_config();
        $env      = DELONIXPE_Server_Rewrite::environment( $config );
        ?>
        <div class="delonixpe-switch-grid">
            <?php $this->switch_field( 'server_rewrite', __( 'Serve cached pages directly from the web server (Apache/LiteSpeed .htaccess, nginx snippet)', 'delonix-performance-engine' ), $settings ); ?>
        </div>
        <p><small><?php esc_html_e( 'Fresh cached pages for desktop visitors without cookies or query strings are answered by the web server without starting PHP. Everything else (phones, tablets, logged-in users, stale or expired pages, cached 404s) still goes through WordPress. A backup of .htaccess is kept as .htaccess.delonix-bak.', 'delonix-performance-engine' ); ?></small></p>
        <?php if ( ! empty( $settings['server_rewrite'] ) ) : ?>
            <?php if ( 'active' === $state && ! $problems ) : ?>
                <div class="delonixpe-alert is-inline is-good"><strong><?php esc_html_e( 'Web-server rules active.', 'delonix-performance-engine' ); ?></strong><span><?php esc_html_e( 'Responses answered this way carry X-Delonix-Cache: HIT-SERVER.', 'delonix-performance-engine' ); ?></span></div>
            <?php elseif ( 'nginx' === $state ) : ?>
                <div class="delonixpe-alert is-inline"><strong><?php esc_html_e( 'nginx detected.', 'delonix-performance-engine' ); ?></strong><span><?php esc_html_e( 'nginx does not read .htaccess. Add the snippet below to the server block and reload nginx. Copy it again after changing cache settings: an outdated copy stops serving pages by itself.', 'delonix-performance-engine' ); ?></span></div>
            <?php elseif ( $problems ) : ?>
                <div class="delonixpe-alert is-inline is-warning"><strong><?php esc_html_e( 'Not served by the web server.', 'delonix-performance-engine' ); ?></strong><span><?php echo esc_html( implode( ' ', $problems ) ); ?></span></div>
            <?php endif; ?>
            <?php
            if ( 'nginx' === $server || 'nginx' === $state ) {
                $built = DELONIXPE_Server_Rewrite::nginx_snippet( $config, $env );
                $text  = $built['snippet'];
                $label = __( 'nginx page-cache snippet', 'delonix-performance-engine' );
            } else {
                $built = DELONIXPE_Server_Rewrite::apache_rules( $config, $env );
                $text  = $built['ok'] ? DELONIXPE_Server_Rewrite::block( $built['rules'] ) : '';
                $label = __( '.htaccess rules (placed before # BEGIN WordPress)', 'delonix-performance-engine' );
            }
            ?>
            <?php if ( '' !== $text ) : ?>
                <label class="delonixpe-field is-textarea">
                    <span><strong><?php echo esc_html( $label ); ?></strong><small><?php esc_html_e( 'Read-only; select all and copy.', 'delonix-performance-engine' ); ?></small></span>
                    <textarea readonly rows="10" spellcheck="false"><?php echo esc_textarea( $text ); ?></textarea>
                </label>
            <?php endif; ?>
        <?php endif; ?>
        <?php
    }

    protected function switch_field( $key, $label, $settings ) {
        $id = 'delonixpe-setting-' . sanitize_html_class( $key );
        ?>
        <label class="delonixpe-switch-row" for="<?php echo esc_attr( $id ); ?>">
            <span class="delonixpe-switch-copy"><strong><?php echo esc_html( $label ); ?></strong><small><?php echo esc_html( $key ); ?></small></span>
            <span class="delonixpe-switch-control">
                <input type="hidden" name="settings[<?php echo esc_attr( $key ); ?>]" value="0">
                <input id="<?php echo esc_attr( $id ); ?>" type="checkbox" name="settings[<?php echo esc_attr( $key ); ?>]" value="1" <?php checked( ! empty( $settings[ $key ] ) ); ?>>
                <i aria-hidden="true"></i>
            </span>
        </label>
        <?php
    }

    protected function number( $key, $label, $settings, $args = array() ) {
        $defaults = array( 'min' => null, 'max' => null, 'step' => '1', 'suffix' => '' );
        $args = wp_parse_args( $args, $defaults );
        $id = 'delonixpe-number-' . sanitize_html_class( $key );
        ?>
        <label class="delonixpe-field" for="<?php echo esc_attr( $id ); ?>">
            <span><strong><?php echo esc_html( $label ); ?></strong><small><?php echo esc_html( $key ); ?></small></span>
            <span class="delonixpe-input-with-suffix"><input id="<?php echo esc_attr( $id ); ?>" type="number" name="settings[<?php echo esc_attr( $key ); ?>]" value="<?php echo esc_attr( $settings[ $key ] ); ?>" step="<?php echo esc_attr( $args['step'] ); ?>"<?php echo null !== $args['min'] ? ' min="' . esc_attr( $args['min'] ) . '"' : ''; ?><?php echo null !== $args['max'] ? ' max="' . esc_attr( $args['max'] ) . '"' : ''; ?>><?php if ( $args['suffix'] ) : ?><em><?php echo esc_html( $args['suffix'] ); ?></em><?php endif; ?></span>
        </label>
        <?php
    }

    protected function textarea( $key, $label, $help, $settings ) {
        $id = 'delonixpe-textarea-' . sanitize_html_class( $key );
        ?>
        <label class="delonixpe-field is-textarea" for="<?php echo esc_attr( $id ); ?>">
            <span><strong><?php echo esc_html( $label ); ?></strong><small><?php echo esc_html( $help ); ?></small></span>
            <textarea id="<?php echo esc_attr( $id ); ?>" name="settings[<?php echo esc_attr( $key ); ?>]" rows="6" spellcheck="false"><?php echo esc_textarea( implode( "\n", (array) $settings[ $key ] ) ); ?></textarea>
        </label>
        <?php
    }

    protected function preset_bullets( $key ) {
        $items = array(
            'safe'       => array(
                __( 'Full-page cache + Local Edge', 'delonix-performance-engine' ),
                __( 'WebP and safe lazy loading', 'delonix-performance-engine' ),
                __( 'No JavaScript defer or delay', 'delonix-performance-engine' ),
                __( 'Highest compatibility guard', 'delonix-performance-engine' ),
            ),
            'balanced'   => array(
                __( 'Everything in Safe', 'delonix-performance-engine' ),
                __( 'Responsive next-gen image delivery', 'delonix-performance-engine' ),
                __( 'Dependency-aware JavaScript defer', 'delonix-performance-engine' ),
                __( 'Recommended daily mode', 'delonix-performance-engine' ),
            ),
        );
        $items = (array) apply_filters( 'delonixpe_preset_bullets', $items );
        foreach ( (array) delonixpe_array_get( $items, $key, array() ) as $item ) {
            echo '<li>' . esc_html( $item ) . '</li>';
        }
    }

    protected function greeting() {
        $hour = (int) wp_date( 'G' );
        if ( $hour < 12 ) {
            $hello = __( 'Good morning', 'delonix-performance-engine' );
        } elseif ( $hour < 18 ) {
            $hello = __( 'Good afternoon', 'delonix-performance-engine' );
        } else {
            $hello = __( 'Good evening', 'delonix-performance-engine' );
        }
        $user = wp_get_current_user();
        $name = $user && $user->exists() ? ( get_user_meta( $user->ID, 'first_name', true ) ?: $user->display_name ) : '';
        return '' !== (string) $name ? sprintf( /* translators: 1: greeting, 2: user's first name. */ __( '%1$s, %2$s', 'delonix-performance-engine' ), $hello, $name ) : $hello;
    }

    protected function stat_card( $label, $value, $icon, $chip, $note, $featured = false ) {
        ?>
        <article class="delonixpe-stat<?php echo $featured ? ' is-featured' : ''; ?>">
            <div class="delonixpe-stat-head"><span><?php echo esc_html( $label ); ?></span><i aria-hidden="true"><?php echo wp_kses( self::icon( $icon ), self::UI_HTML ); ?></i></div>
            <strong><?php echo esc_html( $value ); ?></strong>
            <div class="delonixpe-stat-foot"><span class="delonixpe-delta"><?php echo esc_html( $chip ); ?></span><small><?php echo esc_html( $note ); ?></small></div>
        </article>
        <?php
    }

    protected function env_tile( $icon, $label, $ok, $value ) {
        ?>
        <div class="delonixpe-env-tile">
            <span class="delonixpe-env-icon" aria-hidden="true"><?php echo wp_kses( self::icon( $icon ), self::UI_HTML ); ?></span>
            <strong><?php echo esc_html( $label ); ?></strong>
            <small class="<?php echo $ok ? 'is-ok' : 'is-off'; ?>"><?php echo esc_html( $value ); ?></small>
        </div>
        <?php
    }

    /** Grouped bar chart: p75 LCP per device, previous window (hatched) vs current (solid). */
    protected function render_lcp_chart( $compare ) {
        $rows = array();
        foreach ( array( 'before', 'after' ) as $side ) {
            foreach ( (array) delonixpe_array_get( (array) $compare, $side, array() ) as $row ) {
                if ( is_array( $row ) && ! empty( $row['device'] ) ) {
                    $rows[ $row['device'] ][ $side ] = (int) delonixpe_array_get( $row, 'p75_lcp', 0 );
                }
            }
        }
        $devices = array();
        foreach ( array( 'mobile', 'tablet', 'desktop' ) as $device ) {
            $devices[ $device ] = array(
                'before' => isset( $rows[ $device ]['before'] ) ? $rows[ $device ]['before'] : 0,
                'after'  => isset( $rows[ $device ]['after'] ) ? $rows[ $device ]['after'] : 0,
            );
        }
        $max = 0;
        foreach ( $devices as $vals ) {
            $max = max( $max, $vals['before'], $vals['after'] );
        }
        // Round axis: four equal steps from a "nice" set so every tick is a clean value.
        $step = 1000;
        if ( $max > 0 ) {
            foreach ( array( 100, 250, 500, 1000, 1500, 2000, 2500, 5000 ) as $candidate ) {
                $step = $candidate;
                if ( $candidate * 4 >= $max * 1.1 ) {
                    break;
                }
            }
        }
        $top   = $step * 4;
        $ticks = array( $top, $step * 3, $step * 2, $step, 0 );
        ?>
        <section class="delonixpe-card delonixpe-chart-card">
            <div class="delonixpe-card-head"><div><h2><?php esc_html_e( 'Field LCP', 'delonix-performance-engine' ); ?></h2><p><?php esc_html_e( 'p75 Largest Contentful Paint by device', 'delonix-performance-engine' ); ?></p></div></div>
            <div class="delonixpe-chart">
                <div class="delonixpe-chart-head">
                    <strong><?php esc_html_e( 'Previous vs current', 'delonix-performance-engine' ); ?></strong>
                    <span class="delonixpe-legend"><i class="is-before"></i><?php esc_html_e( 'Before', 'delonix-performance-engine' ); ?> <i class="is-after"></i><?php esc_html_e( 'After', 'delonix-performance-engine' ); ?></span>
                </div>
                <div class="delonixpe-chart-plot">
                    <div class="delonixpe-chart-axis" aria-hidden="true">
                        <?php foreach ( $ticks as $tick ) : ?><span><?php echo esc_html( 0 === $tick ? '0' : ( $top >= 1000 ? rtrim( rtrim( number_format( $tick / 1000, 2, '.', '' ), '0' ), '.' ) . 's' : $tick . 'ms' ) ); ?></span><?php endforeach; ?>
                    </div>
                    <div class="delonixpe-chart-bars">
                        <?php foreach ( $devices as $device => $vals ) : ?>
                            <div class="delonixpe-chart-group">
                                <div class="delonixpe-chart-pair">
                                    <span class="delonixpe-bar is-before<?php echo $vals['before'] ? '' : ' is-empty'; ?>" style="height:<?php echo esc_attr( $vals['before'] ? max( 3, round( $vals['before'] / $top * 100, 1 ) ) : 0 ); ?>%" title="<?php echo esc_attr( $this->cwv_ms( $vals['before'] ) ); ?>"><?php if ( $vals['before'] ) : ?><b><?php echo esc_html( $this->cwv_ms( $vals['before'] ) ); ?></b><?php endif; ?></span>
                                    <span class="delonixpe-bar is-after<?php echo $vals['after'] ? '' : ' is-empty'; ?>" style="height:<?php echo esc_attr( $vals['after'] ? max( 3, round( $vals['after'] / $top * 100, 1 ) ) : 0 ); ?>%" title="<?php echo esc_attr( $this->cwv_ms( $vals['after'] ) ); ?>"><?php if ( $vals['after'] ) : ?><b><?php echo esc_html( $this->cwv_ms( $vals['after'] ) ); ?></b><?php endif; ?></span>
                                </div>
                                <small><?php echo esc_html( self::device_label( $device ) ); ?></small>
                                <?php if ( ! $vals['before'] && ! $vals['after'] ) : ?><em class="delonixpe-chart-nodata"><?php esc_html_e( 'No data', 'delonix-performance-engine' ); ?></em><?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php if ( 0 === $max ) : ?><p class="delonixpe-chart-empty"><?php esc_html_e( 'Waiting for field samples — browse the site logged out.', 'delonix-performance-engine' ); ?></p><?php endif; ?>
            </div>
        </section>
        <?php
    }

    protected function empty_state( $title, $description ) {
        ?>
        <div class="delonixpe-empty"><span aria-hidden="true">□</span><strong><?php echo esc_html( $title ); ?></strong><p><?php echo esc_html( $description ); ?></p></div>
        <?php
    }

    protected function ttl_label( $row ) {
        $ttl = isset( $row['ttl'] ) ? (int) $row['ttl'] : 0;
        $class = isset( $row['ttl_class'] ) ? sanitize_key( $row['ttl_class'] ) : '';
        $duration = $ttl > 0 ? human_time_diff( 0, $ttl ) : '—';
        if ( $class === '' ) {
            return $duration;
        }
        return $class . ' · ' . $duration;
    }

    protected function age_label( $timestamp, $future = false ) {
        if ( ! $timestamp ) {
            return '—';
        }
        $timestamp = (int) $timestamp;
        $now = time();
        if ( $future || $timestamp > $now ) {
            return sprintf( /* translators: %s: human-readable time difference. */ __( '%s left', 'delonix-performance-engine' ), human_time_diff( $now, $timestamp ) );
        }
        return sprintf( /* translators: %s: human-readable time difference. */ __( '%s ago', 'delonix-performance-engine' ), human_time_diff( $timestamp, $now ) );
    }

    protected function expiry_label( $timestamp ) {
        if ( ! $timestamp ) {
            return '—';
        }
        return $this->age_label( (int) $timestamp, (int) $timestamp >= time() );
    }
}
