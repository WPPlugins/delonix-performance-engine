<?php
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
    exit;
}
// phpcs:disable WordPress.WP.AlternativeFunctions -- cache and image files under wp-content are written directly for atomic renames and locking.

require_once __DIR__ . '/includes/helpers.php';

// Preserve plugin data by default. Define DELONIXPE_REMOVE_DATA_ON_UNINSTALL as true for a full data cleanup.
if ( defined( 'DELONIXPE_REMOVE_DATA_ON_UNINSTALL' ) && DELONIXPE_REMOVE_DATA_ON_UNINSTALL ) {
    $delonixpe_options = array(
        'delonixpe_settings',
        'delonixpe_cache_stats',
        'delonixpe_media_cursor',
        'delonixpe_cwv_markers',
        'delonixpe_precompress_queue',
        'delonixpe_version',
        'delonixpe_db_schema',
        'delonixpe_cache_stale_before',
        'delonixpe_auto_exclusions',
        'delonixpe_gc_cursor',
        'delonixpe_variant_generation',
        'delonixpe_image_queue_last_run',
        'delonixpe_preload_db_version',
        'delonixpe_warmer_lock',
        'delonixpe_server_rewrite_status',
        'delonixpe_gc_pass_started',
        'delonixpe_maintenance_last_run',
        'delonixpe_maintenance_phase',
        'delonixpe_maintenance_recovery_last_run',
        'delonixpe_preload_last_run',
        'delonixpe_recovery_dispatch',
        'delonixpe_recovery_error',
        'delonixpe_recovery_lane',
        'delonixpe_recovery_last_run',
        'delonixpe_recovery_token',
        'delonixpe_retirement_failed',
        'delonixpe_seed_recovery',
        'delonixpe_stats_fold_progress',
    );
    foreach ( $delonixpe_options as $delonixpe_option ) {
        delete_option( $delonixpe_option );
    }

    global $wpdb;
    $delonixpe_tables = array(
        $wpdb->prefix . 'delonixpe_rum_daily',
        $wpdb->prefix . 'delonixpe_preload',
    );

    // Per-user dismissal of the dashboard Security Agent card.
    delete_metadata( 'user', 0, 'delonixpe_promo_dismissed', '', true );

    // Per-attachment "already optimized" markers.
    $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key = %s", '_delonixpe_optimized' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom plugin table.

    foreach ( $delonixpe_tables as $delonixpe_table ) {
        $wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $delonixpe_table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- custom plugin table.
    }

    // Transients all use the plugin-specific "delonixpe_" prefix and are swept with
    // one LIKE delete.
    $wpdb->query( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom plugin table.
        "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
        $wpdb->esc_like( '_transient_delonixpe_' ) . '%',
        $wpdb->esc_like( '_transient_timeout_delonixpe_' ) . '%'
    ) );
}

wp_clear_scheduled_hook( 'delonixpe_optimize_media_batch' );
wp_clear_scheduled_hook( 'delonixpe_warm_cache_event' );
wp_clear_scheduled_hook( 'delonixpe_preload_run' );
wp_clear_scheduled_hook( 'delonixpe_preload_kick' );
wp_clear_scheduled_hook( 'delonixpe_preload_seed' );
wp_clear_scheduled_hook( 'delonixpe_precompress_batch' );
wp_clear_scheduled_hook( 'delonixpe_maintenance' );
wp_clear_scheduled_hook( 'delonixpe_purge_trash' );
wp_clear_scheduled_hook( 'delonixpe_image_queue_run' );

// The drop-in and the cache directory it points at (config.php, compiled pages,
// assets) live under wp-content, which is shared by every site on a multisite
// network. If this site is the only one on its network it behaves exactly like a
// single-site install and cleanup below is safe; on a real network we cannot tell
// from here whether another site still has the plugin active and depends on that
// shared state, so the filesystem is left untouched and the site owner is expected
// to remove wp-content/advanced-cache.php and wp-content/cache/delonix-performance/
// by hand once the plugin is off every site.
$delonixpe_network_shared_unsafe = function_exists( 'is_multisite' ) && is_multisite()
    && function_exists( 'get_blog_count' ) && get_blog_count() > 1;

if ( ! $delonixpe_network_shared_unsafe ) {
    // Deactivation already removed the "Delonix Page Cache" block from .htaccess;
    // make sure, in case it was put back by hand. Only that block is touched.
    $delonixpe_rewrite = __DIR__ . '/includes/class-delonixpe-server-rewrite.php';
    if ( is_file( $delonixpe_rewrite ) ) {
        require_once $delonixpe_rewrite;
        if ( class_exists( 'DELONIXPE_Server_Rewrite' ) ) {
            DELONIXPE_Server_Rewrite::write_block( DELONIXPE_Server_Rewrite::htaccess_path(), null );
        }
    }

    $delonixpe_dropin = WP_CONTENT_DIR . '/advanced-cache.php';
    if ( is_file( $delonixpe_dropin ) ) {
        $delonixpe_head = (string) delonixpe_read( $delonixpe_dropin, 2048 );
        if ( false !== strpos( $delonixpe_head, 'Delonix Performance Engine' ) ) {
            delonixpe_unlink( $delonixpe_dropin );
        }
    }

    // Strip only the WP_CACHE line this plugin previously inserted. A foreign
    // define( 'WP_CACHE', … ) is left alone so another cache plugin keeps working.
    $delonixpe_wp_config_candidates = array();
    if ( defined( 'ABSPATH' ) && is_string( ABSPATH ) && ABSPATH !== '' ) {
        $delonixpe_wp_config_candidates[] = ABSPATH . 'wp-config.php';
        $delonixpe_wp_config_candidates[] = dirname( rtrim( ABSPATH, '/\\' ) ) . '/wp-config.php';
    }
    $delonixpe_wp_cache_marker = 'Added by Delonix Performance Engine';
    foreach ( array_unique( $delonixpe_wp_config_candidates ) as $delonixpe_wp_config ) {
        if ( ! is_file( $delonixpe_wp_config ) || ! is_writable( $delonixpe_wp_config ) ) {
            continue;
        }
        $delonixpe_wp_config_contents = (string) delonixpe_read( $delonixpe_wp_config );
        if ( $delonixpe_wp_config_contents === '' || false === strpos( $delonixpe_wp_config_contents, $delonixpe_wp_cache_marker ) ) {
            continue;
        }
        $delonixpe_updated = preg_replace(
            '/^[ \t]*define\s*\(\s*[\'"]WP_CACHE[\'"]\s*,\s*true\s*\)\s*;\s*\/\/\s*' . preg_quote( $delonixpe_wp_cache_marker, '/' ) . '[ \t]*\r?\n?/m',
            '',
            $delonixpe_wp_config_contents,
            1
        );
        if ( is_string( $delonixpe_updated ) && $delonixpe_updated !== $delonixpe_wp_config_contents ) {
            delonixpe_put( $delonixpe_wp_config, $delonixpe_updated, LOCK_EX );
        }
        break;
    }

    // Resolve both sides with realpath() before deleting anything, and re-check
    // every item's resolved path against the resolved root while walking it, so a
    // symlink or an unexpected WP_CONTENT_DIR value can never make this recurse
    // outside wp-content/cache/delonix-performance.
    $delonixpe_cache_root  = WP_CONTENT_DIR . '/cache/delonix-performance';
    $delonixpe_cache_base  = realpath( WP_CONTENT_DIR . '/cache' );
    $delonixpe_real_root   = realpath( $delonixpe_cache_root );
    if ( $delonixpe_real_root && $delonixpe_cache_base && 0 === strpos( $delonixpe_real_root, $delonixpe_cache_base . DIRECTORY_SEPARATOR ) ) {
        $delonixpe_items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator( $delonixpe_real_root, FilesystemIterator::SKIP_DOTS ),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ( $delonixpe_items as $delonixpe_item ) {
            $delonixpe_item_real = $delonixpe_item->getPathname();
            if ( 0 !== strpos( $delonixpe_item_real, $delonixpe_real_root . DIRECTORY_SEPARATOR ) ) {
                continue;
            }
            if ( $delonixpe_item->isLink() ) {
                delonixpe_unlink( $delonixpe_item_real );
            } elseif ( $delonixpe_item->isDir() ) {
                delonixpe_rmdir( $delonixpe_item_real );
            } else {
                delonixpe_unlink( $delonixpe_item_real );
            }
        }
        delonixpe_rmdir( $delonixpe_real_root );
    }
}
