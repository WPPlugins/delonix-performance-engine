<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}
// phpcs:disable WordPress.WP.AlternativeFunctions -- cache and image files under wp-content are written directly for atomic renames and locking.

class DELONIXPE_Plugin {
    /** Bump when installs must re-run upgrade work (tables, drop-in config). */
    const DB_SCHEMA = 7; // 7: re-sync drop-in config for imaginit_bi_* safe cookies, ?deloseag= exclusion and Security Agent v4 gate cookies.

    private static $instance;
    private $store;

    public static function instance() {
        if ( ! self::$instance ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public function boot() {
        // Add-ons that extend free classes load their own classes here.
        do_action( 'delonixpe_load_addons' );
        $this->store = new DELONIXPE_Cache_Store();
        $assets = new DELONIXPE_Assets( $this->store );
        $images = DELONIXPE_Images::instance();
        $image_queue = new DELONIXPE_Image_Queue();
        $optimizer_class = (string) apply_filters( 'delonixpe_output_optimizer_class', 'DELONIXPE_Output_Optimizer' );
        if ( ! is_subclass_of( $optimizer_class, 'DELONIXPE_Output_Optimizer' ) ) {
            $optimizer_class = 'DELONIXPE_Output_Optimizer';
        }
        $optimizer = new $optimizer_class( $assets, $images );
        $cache = new DELONIXPE_Page_Cache( $this->store, $optimizer );
        $invalidator = new DELONIXPE_Invalidator( $this->store );
        $exclusions = new DELONIXPE_Exclusions();
        $rum = new DELONIXPE_RUM();
        $warmer = new DELONIXPE_Warmer();
        $admin_class = (string) apply_filters( 'delonixpe_admin_class', 'DELONIXPE_Admin' );
        if ( ! is_subclass_of( $admin_class, 'DELONIXPE_Admin' ) ) {
            $admin_class = 'DELONIXPE_Admin';
        }
        $admin = new $admin_class( $this->store );

        // Recreate cache dirs (and missing drop-in config) without requiring a
        // deactivate/reactivate cycle when something wiped wp-content/cache.
        add_action( 'plugins_loaded', array( $this, 'heal_filesystem' ), 0 );
        add_action( 'plugins_loaded', array( $this, 'cleanup_wordpress' ), 1 );
        add_action( 'plugins_loaded', array( $this, 'maybe_upgrade' ), 5 );
        add_action( 'admin_init', array( $this, 'add_privacy_policy_content' ) );

        $assets->boot();
        $images->boot();
        $image_queue->boot();
        $cache->boot();
        $invalidator->boot();
        $exclusions->boot();
        $rum->boot();
        $warmer->boot();
        (new DELONIXPE_Recovery())->boot();
        DELONIXPE_Agentic::boot();

        $admin_bar = new DELONIXPE_Admin_Bar( $this->store );
        $admin_bar->boot();

        if ( is_admin() ) {
            $admin->boot();
        }

        add_action( 'update_option_' . DELONIXPE_Settings::OPTION, array( 'DELONIXPE_Dropin_Manager', 'sync_config' ), 10, 0 );
        // The early cache carries the bot puzzle's gate config; keep it current when
        // the puzzle's settings or weekly crawler IP lists change.
        add_action( 'activated_plugin', array( 'DELONIXPE_Compat', 'plugin_toggled' ), 60, 1 );
        add_action( 'deactivated_plugin', array( 'DELONIXPE_Compat', 'plugin_toggled' ), 60, 1 );
        foreach ( array( 'sbp_settings', 'sbp_crawler_ranges', 'deloseag_settings', 'deloseag_crawler_ranges', 'deloseag_pro_license' ) as $sbp_option ) {
            add_action( 'update_option_' . $sbp_option, array( 'DELONIXPE_Dropin_Manager', 'sync_config' ), 20, 0 );
            add_action( 'add_option_' . $sbp_option, array( 'DELONIXPE_Dropin_Manager', 'sync_config' ), 20, 0 );
        }
        // Other plugins ask for a soft expiry with do_action( 'delonixpe_expire_all' ) when
        // something baked into every page changed. Behavior Intelligence fires the second one.
        add_action( 'delonixpe_expire_all', array( $this->store, 'expire_all' ), 10, 0 );
        add_action( 'delonix_bi_rebrand_purge_caches', array( $this->store, 'expire_all' ), 10, 0 );
        // The early cache only serves the hosts listed in its config.
        foreach ( array( 'home', 'siteurl', 'icl_sitepress_settings', 'polylang' ) as $host_option ) {
            add_action( 'update_option_' . $host_option, array( 'DELONIXPE_Dropin_Manager', 'sync_config' ), 20, 0 );
        }
        add_action( 'init', array( $this, 'maybe_install_dropin' ), 2 );
        add_action( 'wp_head', array( __CLASS__, 'print_generator_meta' ), 2 );
        if ( is_admin() ) {
            DELONIXPE_Server_Rewrite::boot();
        }
        add_action( 'init', array( $this, 'ensure_maintenance_schedule' ), 30 );
        add_action( 'delonixpe_maintenance', array( $this, 'maintenance' ) );

        if ( DELONIXPE_Dropin_Manager::multisite_unsafe() ) {
            add_action( 'admin_notices', array( $this, 'multisite_notice' ) );
        }
    }

    /**
     * Pre-bootstrap page caching is not supported on a network with more than one
     * site (see DELONIXPE_Dropin_Manager::multisite_unsafe()); everything else in
     * the plugin, including the PHP-level page cache, is unaffected.
     */
    /**
     * The standard generator tag, as WordPress and WooCommerce print theirs, so
     * technology detectors (Wappalyzer, BuiltWith) can name the plugin. It is
     * invisible metadata with no link.
     */
    public static function generator_meta() {
        return '<meta name="generator" content="Delonix Performance Engine ' . esc_attr( DELONIXPE_VERSION ) . '" />';
    }

    public static function print_generator_meta() {
        echo wp_kses( self::generator_meta(), array( 'meta' => array( 'name' => true, 'content' => true ) ) ) . "\n";
    }

    public function multisite_notice() {
        if ( ! DELONIXPE_Admin::may_show_notice() ) {
            return;
        }
        echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html__( 'Delonix Performance Engine: the pre-bootstrap page cache (advanced-cache.php) is not supported on a multisite network with more than one site, because its cache config is shared network-wide while settings are per-site. It has been left switched off automatically; every other optimization still runs normally.', 'delonix-performance-engine' ) . '</p></div>';
    }

    /**
     * Runs once per plugin version: refreshes the database schema (dbDelta is
     * idempotent), the early-cache config and the web-server rules so they match
     * the code that is now installed.
     */
    public function maybe_upgrade() {
        // One autoloaded marker answers "nothing to do" without a query per request.
        // The schema marker lets a table change ship without a version bump.
        if ( DELONIXPE_VERSION === get_option( 'delonixpe_version', '' ) && self::DB_SCHEMA === (int) get_option( 'delonixpe_db_schema', 0 ) ) {
            return;
        }
        $from_schema = (int) get_option( 'delonixpe_db_schema', 0 );
        if ($from_schema < 4) {
            DELONIXPE_Server_Rewrite::remove();
            $this->store->purge_all();
        }
        DELONIXPE_RUM::install();
        DELONIXPE_Preload_Queue::ensure_table();
        DELONIXPE_Dropin_Manager::sync_config();
        DELONIXPE_Server_Rewrite::sync();
        update_option( 'delonixpe_version', DELONIXPE_VERSION, true );
        update_option( 'delonixpe_db_schema', self::DB_SCHEMA, true );
    }

    public function add_privacy_policy_content() {
        if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
            return;
        }

        $content  = '<p>' . esc_html__( 'Delonix Performance Engine can store aggregated Core Web Vitals measurements (LCP, CLS, INP and TTFB), requested page paths, device buckets and cache-hit state in this WordPress database. This local RUM data is not sent to Delonix.', 'delonix-performance-engine' ) . '</p>';
        $content .= '<p>' . esc_html__( 'For abuse prevention on public RUM submissions, the plugin may use a short-lived salted hash derived from the request IP address as a rate-limit key. The raw IP address is not stored in the RUM tables.', 'delonix-performance-engine' ) . '</p>';
        $content = (string) apply_filters( 'delonixpe_privacy_policy_content', $content );

        wp_add_privacy_policy_content(
            __( 'Delonix Performance Engine', 'delonix-performance-engine' ),
            wp_kses_post( $content )
        );
    }

    /**
     * Ensure the cache directory tree exists on every request. Activation already
     * calls ensure_dirs(); without this hook a wiped tree stays broken until the
     * plugin is toggled, which is what operators were using as a workaround.
     */
    public function heal_filesystem() {
        if ( ! $this->store instanceof DELONIXPE_Cache_Store ) {
            $this->store = new DELONIXPE_Cache_Store();
        }
        // A marker stat when the tree is intact; see ensure_dirs().
        $this->store->ensure_dirs();

        if ( ! DELONIXPE_Settings::get( 'page_cache' ) || is_file( DELONIXPE_Dropin_Manager::config_path() ) ) {
            return;
        }
        if ( DELONIXPE_Compat::has_foreign_advanced_cache() || DELONIXPE_Dropin_Manager::multisite_unsafe() ) {
            return;
        }
        DELONIXPE_Dropin_Manager::sync_config();
    }

    /**
     * Hourly housekeeping that used to happen, or pile up, on visitor requests:
     * fold the append-only stats log, delete renamed-away cache trees, and remove
     * abandoned regeneration locks and rate-limit counters.
     */
    public function maintenance($budget = 0) {
        $fh = delonixpe_control_open('maintenance.lock');
        if (!$fh) { return; }
        if (!flock($fh, LOCK_EX | LOCK_NB)) { fclose($fh); return; }
        try {
            if ($budget > 0) {
                // Rotate small slices; a short recovery must not invoke the full hourly job.
                $store = new DELONIXPE_Cache_Store();
                $phase = (int) get_option('delonixpe_maintenance_phase', 0) % 4;
                update_option('delonixpe_maintenance_phase', $phase + 1, false);
                if ($phase === 0) { $store->gc_expired($budget); }
                elseif ($phase === 1) { $store->purge_trash($budget); }
                elseif ($phase === 2) { DELONIXPE_RUM::prune(100); }
                else { $store->fold_stats($budget); }
                update_option('delonixpe_maintenance_recovery_last_run', time(), false);
                delete_option('delonixpe_recovery_attempts');
                return;
            }
            $this->maintenance_full();
            update_option('delonixpe_maintenance_last_run', time(), false);
            delete_option('delonixpe_recovery_attempts');
        } finally { flock($fh, LOCK_UN); fclose($fh); }
    }

    private function maintenance_full() {
        $store = $this->store instanceof DELONIXPE_Cache_Store ? $this->store : new DELONIXPE_Cache_Store();
        $store->fold_stats();
        $store->purge_trash( 15 );
        $store->gc_expired( 15 );
        $cutoff = time() - 600;
        // Hourly invalidation counters must outlive a quiet spell inside their
        // hour, or deleting them early would reset the cap.
        $hourly_cutoff = time() - 2 * HOUR_IN_SECONDS;
        foreach ( array( $store->root() . '/locks/*.lock', $store->root() . '/locks/rl/*.cnt' ) as $pattern ) {
            foreach ( glob( $pattern ) ?: array() as $file ) {
                $name = basename( $file );
                $limit = 0 === strpos( $name, 'd_' ) ? time() - 2 * DAY_IN_SECONDS : ( 0 === strpos( $name, 'h_' ) ? $hourly_cutoff : $cutoff );
                if ( (int) delonixpe_mtime( $file ) < $limit ) { delonixpe_unlink( $file ); }
            }
        }
        DELONIXPE_RUM::prune();
        // Scratch files of encodes whose process died.
        $this->remove_stale_scratch( $store->variants_dir(), time() - HOUR_IN_SECONDS );
        // A queue with jobs and no scheduled runner (lost cron event) is restarted.
        if ( DELONIXPE_Image_Queue::pending_count() > 0 ) {
            DELONIXPE_Image_Queue::schedule_runner( 5 );
        }
    }

    private function remove_stale_scratch( $dir, $cutoff ) {
        if ( ! is_dir( $dir ) ) { return; }
        $deadline = microtime( true ) + 5;
        $items = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) );
        foreach ( $items as $item ) {
            if ( microtime( true ) > $deadline ) { return; }
            if ( $item->isFile() && false !== strpos( $item->getFilename(), '.try' ) && $item->getMTime() < $cutoff ) {
                delonixpe_unlink( $item->getPathname() );
            }
        }
    }

    public function ensure_maintenance_schedule() {
        if ( ! wp_next_scheduled( 'delonixpe_maintenance' ) ) {
            wp_schedule_event( time() + 600, 'hourly', 'delonixpe_maintenance' );
        }
    }

    public function cleanup_wordpress() {
        if ( DELONIXPE_Settings::get( 'disable_emojis' ) ) {
            remove_action( 'wp_head', 'print_emoji_detection_script', 7 );
            remove_action( 'admin_print_scripts', 'print_emoji_detection_script' );
            remove_action( 'wp_print_styles', 'print_emoji_styles' );
            remove_action( 'admin_print_styles', 'print_emoji_styles' );
            add_filter( 'emoji_svg_url', '__return_false' );
        }

        if ( DELONIXPE_Settings::get( 'disable_embeds' ) ) {
            remove_action( 'wp_head', 'wp_oembed_add_discovery_links' );
            remove_action( 'wp_head', 'wp_oembed_add_host_js' );
        }

        if ( DELONIXPE_Settings::get( 'disable_dashicons_guests' ) ) {
            add_action(
                'wp_enqueue_scripts',
                static function() {
                    if ( ! is_user_logged_in() ) {
                        wp_deregister_style( 'dashicons' );
                    }
                },
                100
            );
        }
    }

    public function maybe_install_dropin() {
        if ( ! DELONIXPE_Settings::get( 'page_cache' ) || DELONIXPE_Compat::has_foreign_advanced_cache() ) {
            return;
        }
        // Writing advanced-cache.php or wp-config.php is an administrator action:
        // never do it from a visitor or cron request.
        if ( ! is_admin() || wp_doing_ajax() || ! current_user_can( 'manage_options' ) ) {
            return;
        }

        // Self-heal: if a site was added to the network after this drop-in was
        // installed (or the plugin upgraded from a version that installed it
        // unconditionally), remove it here rather than leaving a network-wide
        // config bleed running. uninstall() only touches a drop-in that carries
        // our own marker, so a foreign one is left alone.
        if ( DELONIXPE_Dropin_Manager::multisite_unsafe() ) {
            DELONIXPE_Dropin_Manager::uninstall();
            return;
        }

        $status = DELONIXPE_Dropin_Manager::status();
        if ( ! $status['dropin_ours'] ) {
            DELONIXPE_Dropin_Manager::install();
            // Only a fresh install has an empty cache worth warming. Scheduling this
            // on every request queued a home-page warm every few seconds forever.
            DELONIXPE_Warmer::schedule_home_buckets( 8 );
        } else {
            if ( empty( $status['config_exists'] ) ) {
                DELONIXPE_Dropin_Manager::sync_config();
            }
            // Existing installs already own the drop-in but may predate auto WP_CACHE.
            if ( empty( $status['wp_cache_in_config'] ) ) {
                DELONIXPE_Dropin_Manager::ensure_wp_cache();
            }
        }
    }

    public static function activate() {
        if ( version_compare( PHP_VERSION, '7.4', '<' ) ) {
            deactivate_plugins( DELONIXPE_BASENAME );
            wp_die( esc_html__( 'Delonix Performance Engine requires PHP 7.4 or newer.', 'delonix-performance-engine' ) );
        }

        $store = new DELONIXPE_Cache_Store();
        $store->ensure_dirs();

        if ( ! get_option( DELONIXPE_Settings::OPTION ) ) {
            add_option( DELONIXPE_Settings::OPTION, DELONIXPE_Settings::defaults(), '', true );
        }

        DELONIXPE_RUM::install();
        DELONIXPE_Preload_Queue::install();
        // Let maybe_upgrade() refresh config and rewrite rules on the next load.
        delete_option( 'delonixpe_version' );

        if ( ! DELONIXPE_Compat::has_foreign_advanced_cache() && ! DELONIXPE_Dropin_Manager::multisite_unsafe() ) {
            DELONIXPE_Dropin_Manager::install();
            DELONIXPE_Dropin_Manager::sync_config();
        }

        DELONIXPE_Warmer::schedule_default();
        if ( method_exists( 'DELONIXPE_Warmer', 'schedule_home_buckets' ) ) {
            DELONIXPE_Warmer::schedule_home_buckets( 5 );
        }
    }

    public static function deactivate() {
        wp_clear_scheduled_hook( 'delonixpe_warm_cache_event' );
        wp_clear_scheduled_hook( DELONIXPE_Warmer::RUN_HOOK );
        wp_clear_scheduled_hook( DELONIXPE_Warmer::KICK_HOOK );
        wp_clear_scheduled_hook( DELONIXPE_Warmer::SEED_HOOK );
        wp_clear_scheduled_hook( 'delonixpe_optimize_media_batch' );
        wp_clear_scheduled_hook( 'delonixpe_precompress_batch' );
        wp_clear_scheduled_hook( 'delonixpe_maintenance' );
        wp_clear_scheduled_hook( 'delonixpe_purge_trash' );
        wp_clear_scheduled_hook( DELONIXPE_Image_Queue::HOOK );
        DELONIXPE_Server_Rewrite::remove();
        DELONIXPE_Dropin_Manager::uninstall();
    }
}
