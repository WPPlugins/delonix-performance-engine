<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

if ( defined( 'WP_CLI' ) && WP_CLI ) {
    class DELONIXPE_CLI_Command {
        public function status() {
            $drop = DELONIXPE_Dropin_Manager::status();
            $compat = DELONIXPE_Compat::detect();
            $store = new DELONIXPE_Cache_Store();
            $report = $store->report( 0 );
            $summary = isset( $report['summary'] ) ? $report['summary'] : array( 'total' => 0, 'fresh' => 0, 'stale' => 0, 'expired' => 0, 'bytes' => 0 );
            $counts = DELONIXPE_Preload_Queue::counts();
            WP_CLI::line( sprintf( /* translators: %s: plugin version. */ __( 'Delonix Performance Engine %s', 'delonix-performance-engine' ), DELONIXPE_VERSION ) );
            WP_CLI::line( sprintf( /* translators: %s: on or off. */ __( 'WP_CACHE: %s', 'delonix-performance-engine' ), $drop['wp_cache_defined'] ? __( 'on', 'delonix-performance-engine' ) : __( 'off', 'delonix-performance-engine' ) ) );
            WP_CLI::line( sprintf( /* translators: %s: drop-in status. */ __( 'Early drop-in: %s', 'delonix-performance-engine' ), $this->dropin_status( $drop ) ) );
            WP_CLI::line( sprintf( /* translators: %s: enabled or disabled. */ __( 'Page cache: %s', 'delonix-performance-engine' ), DELONIXPE_Settings::get( 'page_cache' ) ? __( 'enabled', 'delonix-performance-engine' ) : __( 'disabled', 'delonix-performance-engine' ) ) );
            WP_CLI::line( sprintf( /* translators: 1: total entries, 2: fresh, 3: stale, 4: expired, 5: size string. */ __( 'Cached pages: %1$d total (%2$d fresh, %3$d stale, %4$d expired, %5$s)', 'delonix-performance-engine' ), (int) $summary['total'], (int) $summary['fresh'], (int) $summary['stale'], (int) $summary['expired'], size_format( (int) $summary['bytes'] ) ) );
            WP_CLI::line( sprintf( /* translators: 1: pending, 2: in progress, 3: completed, 4: failed, 5: skipped. */ __( 'Preload queue: %1$d pending, %2$d in progress, %3$d completed, %4$d failed, %5$d skipped', 'delonix-performance-engine' ), $counts['pending'], $counts['in-progress'], $counts['completed'], $counts['failed'], $counts['skipped'] ) );
            WP_CLI::line( sprintf( /* translators: %s: comma-separated list of detected integrations. */ __( 'Detected: %s', 'delonix-performance-engine' ), $compat ? implode( ', ', array_values( $compat ) ) : __( 'none', 'delonix-performance-engine' ) ) );
        }

        private function dropin_status( $drop ) {
            if ( ! empty( $drop['dropin_ours'] ) ) {
                return __( 'installed', 'delonix-performance-engine' );
            }
            if ( ! empty( $drop['foreign_dropin'] ) ) {
                return __( 'foreign/conflict', 'delonix-performance-engine' );
            }
            return __( 'missing', 'delonix-performance-engine' );
        }

        /**
         * Purge cache.
         *
         * ## OPTIONS
         * [--post=<id>]
         * : Purge cache tagged with a post ID instead of all page cache.
         *
         * [--page=<url>]
         * : Purge every cached variant of one URL on this site (all devices).
         * (Not --url: that is a WP-CLI global flag and would never reach this command.)
         *
         * [--tree=<url>]
         * : Purge one URL and everything below it on this site.
         *
         * ## EXAMPLES
         *
         *     wp delonix-performance purge
         *     wp delonix-performance purge --post=42
         *     wp delonix-performance purge --page=https://example.com/blog/my-post/
         *     wp delonix-performance purge --tree=https://example.com/blog/
         */
        public function purge( $args, $assoc ) {
            $store = new DELONIXPE_Cache_Store();
            if ( ! empty( $assoc['post'] ) ) {
                $post_id = absint( $assoc['post'] );
                $count = $store->purge_tag( 'post:' . $post_id );
                WP_CLI::success( sprintf( /* translators: 1: number of cache entries, 2: post ID. */ __( 'Purged %1$d cache entries for post %2$d.', 'delonix-performance-engine' ), $count, $post_id ) );
                return;
            }
            $url  = isset( $assoc['page'] ) ? trim( (string) $assoc['page'] ) : '';
            $tree = isset( $assoc['tree'] ) ? trim( (string) $assoc['tree'] ) : '';
            if ( '' !== $url || '' !== $tree ) {
                if ( '' !== $url && '' !== $tree ) {
                    WP_CLI::error( __( 'Use either --page or --tree, not both.', 'delonix-performance-engine' ) );
                }
                $target = '' !== $tree ? $tree : $url;
                $path   = delonixpe_url_path_on_site( $target );
                if ( null === $path ) {
                    WP_CLI::error( sprintf( /* translators: 1: URL the user passed, 2: this site's host name. */ __( 'The URL %1$s is not on this site (%2$s).', 'delonix-performance-engine' ), $target, (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) ) );
                }
                if ( '' !== $tree ) {
                    $count = $store->purge_tree( $path );
                    WP_CLI::success( sprintf( /* translators: 1: number of directories, 2: URL path. */ __( 'Removed %1$d cache directories under %2$s.', 'delonix-performance-engine' ), $count, $path ) );
                    return;
                }
                $count = $store->purge_path( $path );
                WP_CLI::success( sprintf( /* translators: 1: number of cache entries, 2: URL path. */ __( 'Purged %1$d cache entries for %2$s.', 'delonix-performance-engine' ), $count, $path ) );
                return;
            }
            $store->purge_all();
            WP_CLI::success( __( 'Page cache purged.', 'delonix-performance-engine' ) );
        }

        public function purge_assets() {
            $store = new DELONIXPE_Cache_Store();
            $store->purge_assets();
            WP_CLI::success( __( 'Local Edge asset cache and page cache purged.', 'delonix-performance-engine' ) );
        }

        /**
         * Queue the home page, its links and the sitemaps, then run one preload batch now.
         */
        public function warm() {
            if ( ! DELONIXPE_Warmer::enabled() ) {
                WP_CLI::error( __( 'Cache warmup is disabled (turn on warmup and the page cache first).', 'delonix-performance-engine' ) );
            }
            $queued = DELONIXPE_Warmer::seed();
            $stats  = DELONIXPE_Warmer::run_batch();
            WP_CLI::line( sprintf( /* translators: 1: queued URLs, 2: claimed, 3: completed, 4: failed, 5: renders. */ __( 'Queued %1$d URLs. Batch: %2$d claimed, %3$d completed, %4$d failed, %5$d renders.', 'delonix-performance-engine' ), $queued, $stats['claimed'], $stats['completed'], $stats['failed'], $stats['renders'] ) );
            if ( '' !== $stats['stopped'] ) {
                WP_CLI::warning( sprintf( /* translators: %s: reason the batch stopped. */ __( 'Batch stopped early: %s.', 'delonix-performance-engine' ), $stats['stopped'] ) );
            }
            $counts = DELONIXPE_Preload_Queue::counts();
            WP_CLI::success( sprintf( /* translators: 1: pending, 2: in progress, 3: completed, 4: failed, 5: skipped. */ __( 'Preload queue: %1$d pending, %2$d in progress, %3$d completed, %4$d failed, %5$d skipped.', 'delonix-performance-engine' ), $counts['pending'], $counts['in-progress'], $counts['completed'], $counts['failed'], $counts['skipped'] ) );
        }

        public function optimize_media() {
            DELONIXPE_Images::schedule_existing_batch();
            WP_CLI::success( __( 'Existing media optimization queued.', 'delonix-performance-engine' ) );
        }

        public function install_dropin() {
            $result = DELONIXPE_Dropin_Manager::install();
            if ( is_wp_error( $result ) ) {
                WP_CLI::error( $result->get_error_message() );
            }
            WP_CLI::success( __( 'Early-cache drop-in installed/refreshed.', 'delonix-performance-engine' ) );
        }
    }

    WP_CLI::add_command( 'delonix-performance', 'DELONIXPE_CLI_Command' );
}
