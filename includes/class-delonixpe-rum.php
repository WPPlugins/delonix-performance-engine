<?php
if (!defined('ABSPATH')) { exit; }

class DELONIXPE_RUM {
    public static function table() { global $wpdb; return $wpdb->prefix . 'delonixpe_rum_daily'; }
    public static function storage_hash($path, $device = null) {
        $device = delonixpe_normalize_device($device);
        return hash('sha256', delonixpe_normalize_path($path) . '|device:' . $device);
    }

    public static function install() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset = $wpdb->get_charset_collate();
        $table = self::table();
        $sql = "CREATE TABLE {$table} (
            day date NOT NULL,
            path_hash char(64) NOT NULL,
            path varchar(512) NOT NULL,
            device varchar(10) NOT NULL DEFAULT '',
            samples int unsigned NOT NULL DEFAULT 0,
            lcp_sum bigint unsigned NOT NULL DEFAULT 0,
            lcp_max int unsigned NOT NULL DEFAULT 0,
            cls_sum bigint unsigned NOT NULL DEFAULT 0,
            inp_sum bigint unsigned NOT NULL DEFAULT 0,
            ttfb_sum bigint unsigned NOT NULL DEFAULT 0,
            cache_hits int unsigned NOT NULL DEFAULT 0,
            lcp_b0 int unsigned NOT NULL DEFAULT 0,
            lcp_b1 int unsigned NOT NULL DEFAULT 0,
            lcp_b2 int unsigned NOT NULL DEFAULT 0,
            lcp_b3 int unsigned NOT NULL DEFAULT 0,
            lcp_b4 int unsigned NOT NULL DEFAULT 0,
            lcp_b5 int unsigned NOT NULL DEFAULT 0,
            last_lcp_url varchar(1024) NOT NULL DEFAULT '',
            last_lcp_tag varchar(32) NOT NULL DEFAULT '',
            last_lcp_width int unsigned NOT NULL DEFAULT 0,
            last_lcp_height int unsigned NOT NULL DEFAULT 0,
            last_lcp_natural_width int unsigned NOT NULL DEFAULT 0,
            last_lcp_natural_height int unsigned NOT NULL DEFAULT 0,
            updated_at datetime NOT NULL,
            PRIMARY KEY (day, path_hash)
        ) {$charset};";
        dbDelta($sql);

    }

    /**
     * Bounded hourly cleanup. Nothing removed RUM days before,
     * so the tables grew with every path ever reported.
     */
    public static function prune( $batch = 5000 ) {
        global $wpdb;
        if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) { return; }
        $batch = max( 1, (int) $batch );
        $day = defined( 'DAY_IN_SECONDS' ) ? DAY_IN_SECONDS : 86400;
        $rum_days = max( 7, (int) apply_filters( 'delonixpe_rum_retention_days', 90 ) );
        $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE day < %s LIMIT %d', self::table(), gmdate( 'Y-m-d', time() - $rum_days * $day ), $batch ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- bounded cleanup of the plugin's own RUM table.
        do_action( 'delonixpe_prune', $batch );
    }

    public function boot() {
        add_action('wp_enqueue_scripts', array($this, 'enqueue'), 1000);
        add_action('rest_api_init', array($this, 'routes'));
    }

    public function enqueue() {
        if ( is_admin() || delonixpe_is_plain_render() ) {
            return;
        }
        // A 404 renders for any path anyone types, so a token issued there would let
        // a visitor mint RUM rows for unlimited made-up paths.
        if ( function_exists( 'is_404' ) && is_404() ) { return; }
        if ( ! DELONIXPE_Settings::get( 'rum_enabled' ) || is_user_logged_in() ) { return; }

        wp_enqueue_script( 'delonixpe-rum', DELONIXPE_URL . 'assets/rum.js', array(), DELONIXPE_VERSION, delonixpe_script_args() );
        wp_localize_script(
            'delonixpe-rum',
            'DELONIXPE_RUM_CONFIG',
            array(
                'endpoint'   => esc_url_raw( rest_url( 'delonix-performance/v1/rum' ) ),
                'sampleRate' => (float) DELONIXPE_Settings::get( 'rum_sample_rate', 0.25 ),
                'path'       => delonixpe_current_url_path(),
                'device'     => delonixpe_current_device_bucket(),
                'rumToken'   => self::rum_token( delonixpe_current_url_path() ),
            )
        );
    }

    /** Proof that /rum is reporting a path this site actually rendered (and not as a 404). */
    public static function rum_token( $path ) {
        return hash_hmac( 'sha256', 'rum|' . delonixpe_normalize_path( $path ), wp_salt( 'nonce' ) );
    }

    public static function validate_rum_token( $token, $path ) {
        $token = strtolower( preg_replace( '/[^a-f0-9]/i', '', (string) $token ) );
        if ( strlen( $token ) !== 64 ) { return false; }
        return hash_equals( self::rum_token( $path ), $token );
    }

    /**
     * Front-end beacon route. It has to accept anonymous visitors because the
     * measurements come from real guest page views, so it cannot require a
     * logged-in user. It needs RUM enabled and a same-origin Origin/Referer
     * header, and the callback clamps, sanitizes and rate-limits every field.
     */
    public function routes() {
        register_rest_route(
            'delonix-performance/v1',
            '/rum',
            array(
                'methods'             => 'POST',
                'callback'            => array( $this, 'collect' ),
                'permission_callback' => array( $this, 'permission_rum' ),
                'args'                => array(
                    'path'   => array( 'type' => 'string', 'maxLength' => 2048, 'sanitize_callback' => 'delonixpe_sanitize_url_path' ),
                    'device' => array( 'type' => 'string', 'maxLength' => 16, 'sanitize_callback' => 'sanitize_key' ),
                ),
            )
        );
    }

    /** Anonymous RUM beacon: only when RUM is on and the request comes from this site. */
    public function permission_rum( WP_REST_Request $request ) {
        if ( DELONIXPE_Settings::get( 'rum_enabled' ) && self::same_origin_request( $request ) ) {
            return true;
        }
        return new WP_Error( 'delonixpe_rum_forbidden', __( 'RUM collection is not available for this request.', 'delonix-performance-engine' ), array( 'status' => rest_authorization_required_code() ) );
    }

    /**
     * A same-origin image file this site actually has, as a canonical URL; ''
     * otherwise. Anything a beacon names is checked here before it can steer a
     * preload, a queue job or a stored profile.
     */
    public static function local_image_url( $url ) {
        $url = self::canonical_image_url( $url );
        if ( ! $url || ! preg_match( '/\.(?:jpe?g|png|gif|webp|avif|svg)$/i', (string) wp_parse_url( $url, PHP_URL_PATH ) ) ) { return ''; }
        return delonixpe_url_to_local_path( $url ) ? $url : '';
    }

    public static function same_origin_request(WP_REST_Request $request) {
        $origin = $request->get_header('origin');
        if (!$origin) { $origin = $request->get_header('referer'); }
        if (!$origin) { return false; }
        $oh = wp_parse_url($origin, PHP_URL_HOST);
        $hh = wp_parse_url(home_url('/'), PHP_URL_HOST);
        return $oh && $hh && strtolower($oh) === strtolower($hh);
    }

    /**
     * Without a persistent object cache a transient is a wp_options row, so the
     * limiter itself cost an INSERT/UPDATE per beacon and left a row per visitor
     * per minute behind. A site-wide cap is checked first so a flood stops before
     * any per-client bookkeeping; both counters live in small files under locks/.
     */
    public static function rate_limited($bucket, $max = 30) {
        $global_max = (int) apply_filters('delonixpe_beacon_global_per_minute', 600, $bucket);
        if ($global_max > 0 && self::window_counter('global_' . $bucket) > $global_max) { return true; }
        return self::window_counter(substr(delonixpe_get_client_ip_hash(), 0, 20) . '_' . $bucket) > $max;
    }

    /** Increment and return a counter for the current window (a minute by default). */
    public static function window_counter($name, $window_seconds = 60) {
        $name = preg_replace('/[^a-z0-9_]/i', '', (string) $name);
        $window_seconds = max(60, (int) $window_seconds);
        if (wp_using_ext_object_cache()) {
            $key = 'rl_' . $name . '_' . $window_seconds . '_' . (int) floor(time() / $window_seconds);
            wp_cache_add($key, 0, 'delonixpe', $window_seconds * 2);
            $count = wp_cache_incr($key, 1, 'delonixpe');
            return false === $count ? 1 : (int) $count;
        }
        $dir = WP_CONTENT_DIR . '/cache/delonix-performance/locks/rl';
        if (!is_dir($dir) && !wp_mkdir_p($dir)) { return 0; }
        $file = $dir . '/' . $name . '.cnt';
        $window = (int) floor(time() / $window_seconds);
        $handle = delonixpe_open($file, 'c+');
        if (!$handle) { return 0; }
        $count = 1;
        if (flock($handle, LOCK_EX)) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_flock -- Atomic counter update.
            $raw = (string) stream_get_contents($handle);
            list($stored_window, $stored_count) = array_pad(array_map('intval', explode(':', $raw)), 2, 0);
            $count = $stored_window === $window ? $stored_count + 1 : 1;
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, $window . ':' . $count); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, PluginCheck.CodeAnalysis.WriteFile.PluginDirectoryWrite -- Atomic counter update in wp-content/cache/delonix-performance, not the plugin folder.
            flock($handle, LOCK_UN);
        }
        fclose($handle); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Pairs with the fopen above.
        return $count;
    }

    public static function request_device($payload) {
        $reported = delonixpe_normalize_device(delonixpe_array_get((array) $payload, 'device', ''));
        $has_ua = delonixpe_request_user_agent() !== '';
        return $has_ua ? delonixpe_current_device_bucket() : $reported;
    }

    public function collect(WP_REST_Request $request) {
        if (!DELONIXPE_Settings::get('rum_enabled') || !self::same_origin_request($request) || self::rate_limited('rum', 20)) {
            return new WP_REST_Response(null, 204);
        }
        $p = (array) $request->get_json_params();
        $path = delonixpe_normalize_path(substr(delonixpe_sanitize_url_path(delonixpe_array_get($p,'path','/')), 0, 512));
        // Only paths a rendered (non-404) page vouched for; otherwise every made-up
        // path a client posts becomes a row of its own.
        if (!self::validate_rum_token((string) delonixpe_array_get($p, 'rumToken', ''), $path)) {
            return new WP_REST_Response(null, 204);
        }
        $device = self::request_device($p);
        $lcp = min(60000, max(0, (int) round((float) delonixpe_array_get($p,'lcp',0))));
        $cls = min(100000, max(0, (int) round((float) delonixpe_array_get($p,'cls',0) * 100000)));
        $inp = min(60000, max(0, (int) round((float) delonixpe_array_get($p,'inp',0))));
        $ttfb = min(60000, max(0, (int) round((float) delonixpe_array_get($p,'ttfb',0))));
        // Diagnostics only: /rum no longer steers LCP learning, cache invalidation
        // or the image queue, so one client's beacons cannot change a page.
        $lcp_url = self::local_image_url( substr( (string) delonixpe_array_get( $p, 'lcpUrl', '' ), 0, 1024 ) );
        $lcp_tag = strtoupper(substr(sanitize_key((string) delonixpe_array_get($p,'lcpTag','')), 0, 32));
        $lcp_width = min(20000, max(0, (int) delonixpe_array_get($p,'lcpWidth',0)));
        $lcp_height = min(20000, max(0, (int) delonixpe_array_get($p,'lcpHeight',0)));
        $lcp_natural_width = min(30000, max(0, (int) delonixpe_array_get($p,'lcpNaturalWidth',0)));
        $lcp_natural_height = min(30000, max(0, (int) delonixpe_array_get($p,'lcpNaturalHeight',0)));
        $cache_hit = !empty($p['cacheHit']) ? 1 : 0;
        if ($lcp <= 0) { return new WP_REST_Response(null, 204); }

        $bucket = 5;
        if ($lcp <= 1000) $bucket=0; elseif ($lcp <= 2000) $bucket=1; elseif ($lcp <= 2500) $bucket=2; elseif ($lcp <= 4000) $bucket=3; elseif ($lcp <= 6000) $bucket=4;
        global $wpdb;
        $table = self::table();
        $day = gmdate('Y-m-d');
        $hash = self::storage_hash($path, $device);
        $bcols = array_fill(0,6,0); $bcols[$bucket] = 1;
        $before = $wpdb->get_var( $wpdb->prepare( "SELECT samples FROM %i WHERE day=%s AND path_hash=%s AND device=%s LIMIT 1", $table, $day, $hash, $device ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own RUM table; must see the current row, not a cached one.
        // New rows per day are budgeted; existing ones keep aggregating.
        if ( null === $before ) {
            $max_rows = (int) apply_filters( 'delonixpe_rum_new_rows_per_day', 2000 );
            if ( $max_rows > 0 && self::window_counter( 'd_rum_rows', DAY_IN_SECONDS ) > $max_rows ) { return new WP_REST_Response( null, 204 ); }
        }
        $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own RUM table; one upsert per beacon.
            $wpdb->prepare( "INSERT INTO %i (day,path_hash,path,device,samples,lcp_sum,lcp_max,cls_sum,inp_sum,ttfb_sum,cache_hits,lcp_b0,lcp_b1,lcp_b2,lcp_b3,lcp_b4,lcp_b5,last_lcp_url,last_lcp_tag,last_lcp_width,last_lcp_height,last_lcp_natural_width,last_lcp_natural_height,updated_at)
                VALUES (%s,%s,%s,%s,1,%d,%d,%d,%d,%d,%d,%d,%d,%d,%d,%d,%d,%s,%s,%d,%d,%d,%d,%s)
                ON DUPLICATE KEY UPDATE samples=samples+1,lcp_sum=lcp_sum+VALUES(lcp_sum),lcp_max=GREATEST(lcp_max,VALUES(lcp_max)),cls_sum=cls_sum+VALUES(cls_sum),inp_sum=inp_sum+VALUES(inp_sum),ttfb_sum=ttfb_sum+VALUES(ttfb_sum),cache_hits=cache_hits+VALUES(cache_hits),lcp_b0=lcp_b0+VALUES(lcp_b0),lcp_b1=lcp_b1+VALUES(lcp_b1),lcp_b2=lcp_b2+VALUES(lcp_b2),lcp_b3=lcp_b3+VALUES(lcp_b3),lcp_b4=lcp_b4+VALUES(lcp_b4),lcp_b5=lcp_b5+VALUES(lcp_b5),last_lcp_url=IF(VALUES(last_lcp_url)<>'',VALUES(last_lcp_url),last_lcp_url),last_lcp_tag=IF(VALUES(last_lcp_tag)<>'' ,VALUES(last_lcp_tag),last_lcp_tag),last_lcp_width=IF(VALUES(last_lcp_width)>0,VALUES(last_lcp_width),last_lcp_width),last_lcp_height=IF(VALUES(last_lcp_height)>0,VALUES(last_lcp_height),last_lcp_height),last_lcp_natural_width=IF(VALUES(last_lcp_natural_width)>0,VALUES(last_lcp_natural_width),last_lcp_natural_width),last_lcp_natural_height=IF(VALUES(last_lcp_natural_height)>0,VALUES(last_lcp_natural_height),last_lcp_natural_height),updated_at=VALUES(updated_at)", $table, $day, $hash, $path, $device, $lcp, $lcp, $cls, $inp, $ttfb, $cache_hit, $bcols[0], $bcols[1], $bcols[2], $bcols[3], $bcols[4], $bcols[5], $lcp_url, $lcp_tag, $lcp_width, $lcp_height, $lcp_natural_width, $lcp_natural_height, current_time( 'mysql', true ) ) );
        return new WP_REST_Response(null, 204);
    }

    public static function canonical_image_url($url) {
        $url = esc_url_raw((string) $url);
        if ($url && function_exists('delonixpe_asset_origin_url')) { $url = delonixpe_asset_origin_url($url); }
        if (!$url || !delonixpe_same_origin_url($url)) { return ''; }
        $clean = preg_replace('/[?#].*$/', '', $url);
        // Generated variants live under the plugin's variant root and mirror the
        // source path beneath it, so undo both halves: the root prefix and the
        // .delonixpe / .delonixpe-<width> suffix a variant carries.
        $variant_root = content_url( rtrim( DELONIXPE_Images::VARIANT_DIR, '/' ) ) . '/';
        if ( 0 === strpos( $clean, $variant_root ) ) {
            $clean = content_url( '/' ) . substr( $clean, strlen( $variant_root ) );
        }
        $clean = preg_replace('/\.delonixpe(?:-\d+)?\.(?:avif|webp)$/i', '', $clean);

        if (function_exists('attachment_url_to_postid')) {
            $id = (int) attachment_url_to_postid($clean);
            if ($id <= 0) {
                $original = preg_replace('/-\d+x\d+(?=\.(?:jpe?g|png|webp|avif)$)/i', '', $clean);
                if ($original !== $clean) { $id = (int) attachment_url_to_postid($original); }
            }
            if ($id > 0) {
                $attachment = wp_get_attachment_url($id);
                if ($attachment) { $clean = $attachment; }
            }
        }
        return esc_url_raw($clean);
    }

    public static function dashboard_rows($days = 7, $limit = 20) {
        global $wpdb;
        $table = self::table();
        $since = gmdate('Y-m-d', time() - DAY_IN_SECONDS * max(1, (int)$days - 1));
        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT a.path,a.device,a.samples,a.avg_lcp,a.max_lcp,a.avg_cls,a.avg_inp,a.avg_ttfb,a.cache_hits,a.b0,a.b1,a.b2,a.b3,a.b4,a.b5,COALESCE(l.last_lcp_url,'') last_lcp_url,COALESCE(l.last_lcp_tag,'') last_lcp_tag,COALESCE(l.last_lcp_width,0) last_lcp_width,COALESCE(l.last_lcp_height,0) last_lcp_height,COALESCE(l.last_lcp_natural_width,0) last_lcp_natural_width,COALESCE(l.last_lcp_natural_height,0) last_lcp_natural_height FROM (SELECT path,device,SUM(samples) samples,ROUND(SUM(lcp_sum)/NULLIF(SUM(samples),0)) avg_lcp,MAX(lcp_max) max_lcp,ROUND(SUM(cls_sum)/NULLIF(SUM(samples),0)/100000,3) avg_cls,ROUND(SUM(inp_sum)/NULLIF(SUM(samples),0)) avg_inp,ROUND(SUM(ttfb_sum)/NULLIF(SUM(samples),0)) avg_ttfb,SUM(cache_hits) cache_hits,SUM(lcp_b0) b0,SUM(lcp_b1) b1,SUM(lcp_b2) b2,SUM(lcp_b3) b3,SUM(lcp_b4) b4,SUM(lcp_b5) b5,MAX(CASE WHEN last_lcp_url <> '' OR last_lcp_tag <> '' THEN day ELSE NULL END) latest_lcp_day FROM %i WHERE day >= %s GROUP BY path,device ORDER BY samples DESC LIMIT %d) a LEFT JOIN %i l ON l.path = a.path AND l.device = a.device AND l.day = a.latest_lcp_day ORDER BY a.samples DESC",
                $table,
                $since,
                (int) $limit,
                $table
            ),
            ARRAY_A
        ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own RUM table, admin screens only.
    }

    public static function device_window_rows( $from_day, $to_day ) {
        global $wpdb;
        $from_day = preg_replace( '/[^0-9\-]/', '', (string) $from_day );
        $to_day   = preg_replace( '/[^0-9\-]/', '', (string) $to_day );
        if ( $from_day === '' || $to_day === '' ) {
            return array();
        }
        $table = self::table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own RUM table, admin screens only.
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT device,SUM(samples) samples,SUM(lcp_sum) lcp_sum,SUM(cls_sum) cls_sum,SUM(inp_sum) inp_sum,SUM(ttfb_sum) ttfb_sum,SUM(cache_hits) cache_hits,SUM(lcp_b0) b0,SUM(lcp_b1) b1,SUM(lcp_b2) b2,SUM(lcp_b3) b3,SUM(lcp_b4) b4,SUM(lcp_b5) b5 FROM %i WHERE day >= %s AND day <= %s GROUP BY device",
            $table,
            $from_day,
            $to_day
        ), ARRAY_A );
        return is_array( $rows ) ? $rows : array();
    }

    public static function summarize_device_rows( $rows ) {
        $by = array();
        foreach ( (array) $rows as $row ) {
            if ( ! is_array( $row ) ) {
                continue;
            }
            $device = delonixpe_normalize_device( delonixpe_array_get( $row, 'device', 'desktop' ) );
            if ( ! isset( $by[ $device ] ) ) {
                $by[ $device ] = array(
                    'device'     => $device,
                    'samples'    => 0,
                    'lcp_sum'    => 0,
                    'cls_sum'    => 0,
                    'inp_sum'    => 0,
                    'ttfb_sum'   => 0,
                    'cache_hits' => 0,
                    'b0'         => 0,
                    'b1'         => 0,
                    'b2'         => 0,
                    'b3'         => 0,
                    'b4'         => 0,
                    'b5'         => 0,
                );
            }
            $samples = max( 0, (int) delonixpe_array_get( $row, 'samples', 0 ) );
            $by[ $device ]['samples'] += $samples;
            if ( isset( $row['lcp_sum'] ) ) {
                $by[ $device ]['lcp_sum'] += (int) $row['lcp_sum'];
                $by[ $device ]['cls_sum'] += (int) $row['cls_sum'];
                $by[ $device ]['inp_sum'] += (int) $row['inp_sum'];
                $by[ $device ]['ttfb_sum'] += (int) $row['ttfb_sum'];
            } else {
                $by[ $device ]['lcp_sum'] += (int) delonixpe_array_get( $row, 'avg_lcp', 0 ) * $samples;
                $by[ $device ]['cls_sum'] += (int) round( ( (float) delonixpe_array_get( $row, 'avg_cls', 0 ) ) * 100000 ) * $samples;
                $by[ $device ]['inp_sum'] += (int) delonixpe_array_get( $row, 'avg_inp', 0 ) * $samples;
                $by[ $device ]['ttfb_sum'] += (int) delonixpe_array_get( $row, 'avg_ttfb', 0 ) * $samples;
            }
            $by[ $device ]['cache_hits'] += (int) delonixpe_array_get( $row, 'cache_hits', 0 );
            for ( $i = 0; $i < 6; $i++ ) {
                $by[ $device ][ 'b' . $i ] += (int) delonixpe_array_get( $row, 'b' . $i, 0 );
            }
        }
        $out = array();
        foreach ( array( 'mobile', 'tablet', 'desktop' ) as $device ) {
            if ( ! isset( $by[ $device ] ) ) {
                continue;
            }
            $agg     = $by[ $device ];
            $samples = (int) $agg['samples'];
            $div     = max( 1, $samples );
            $agg['avg_lcp']         = $samples ? (int) round( $agg['lcp_sum'] / $div ) : 0;
            $agg['avg_cls']         = $samples ? round( $agg['cls_sum'] / $div / 100000, 3 ) : 0;
            $agg['avg_inp']         = $samples ? (int) round( $agg['inp_sum'] / $div ) : 0;
            $agg['avg_ttfb']        = $samples ? (int) round( $agg['ttfb_sum'] / $div ) : 0;
            $agg['p75_lcp']         = $samples ? self::estimate_p75( $agg ) : 0;
            $agg['cache_hit_ratio'] = $samples ? (int) round( ( $agg['cache_hits'] / $div ) * 100 ) : 0;
            $out[] = $agg;
        }
        return $out;
    }

    public static function compare_field( $marker = null ) {
        $day = defined( 'DAY_IN_SECONDS' ) ? DAY_IN_SECONDS : 86400;
        $now = time();
        $marker_ts = 0;
        $label     = '';
        if ( is_array( $marker ) ) {
            $marker_ts = (int) delonixpe_array_get( $marker, 'at', 0 );
            $label     = (string) delonixpe_array_get( $marker, 'label', '' );
        } elseif ( function_exists( 'delonixpe_latest_cwv_marker' ) ) {
            $latest = delonixpe_latest_cwv_marker();
            if ( is_array( $latest ) ) {
                $marker_ts = (int) delonixpe_array_get( $latest, 'at', 0 );
                $label     = (string) delonixpe_array_get( $latest, 'label', '' );
            }
        }
        $use_marker = $marker_ts > 0 && ( $now - $marker_ts ) >= $day && ( $now - $marker_ts ) <= ( 90 * $day );
        if ( $use_marker ) {
            $before_start = gmdate( 'Y-m-d', $marker_ts - ( 28 * $day ) );
            $before_end   = gmdate( 'Y-m-d', $marker_ts - $day );
            $after_start  = gmdate( 'Y-m-d', $marker_ts );
            $after_end    = gmdate( 'Y-m-d', $now );
            $split        = 'marker';
        } else {
            $after_end    = gmdate( 'Y-m-d', $now );
            $after_start  = gmdate( 'Y-m-d', $now - ( 6 * $day ) );
            $before_end   = gmdate( 'Y-m-d', $now - ( 7 * $day ) );
            $before_start = gmdate( 'Y-m-d', $now - ( 13 * $day ) );
            $split        = 'rolling-7';
            $label        = '';
            $marker_ts    = 0;
        }
        return array(
            'split'        => $split,
            'label'        => $label,
            'marker_at'    => $marker_ts,
            'before_start' => $before_start,
            'before_end'   => $before_end,
            'after_start'  => $after_start,
            'after_end'    => $after_end,
            'before'       => self::summarize_device_rows( self::device_window_rows( $before_start, $before_end ) ),
            'after'        => self::summarize_device_rows( self::device_window_rows( $after_start, $after_end ) ),
        );
    }

    public static function metric_delta( $before_row, $after_row, $key ) {
        if ( ! is_array( $before_row ) || ! is_array( $after_row ) ) {
            return null;
        }
        if ( ! isset( $before_row[ $key ], $after_row[ $key ] ) ) {
            return null;
        }
        return $after_row[ $key ] - $before_row[ $key ];
    }

    public static function diagnostic_rows($images, $days = 7, $limit = 20) {
        $rows = self::dashboard_rows($days, $limit);
        $out = array();
        foreach ($rows as $row) {
            $path = (string) delonixpe_array_get($row, 'path', '/');
            $device = (string) delonixpe_array_get($row, 'device', 'desktop');
            $profile = (array) apply_filters('delonixpe_lcp_profile', self::profile_from_row($row), $path, $device);
            $image = array();
            if (!empty($profile['url']) && is_object($images) && method_exists($images, 'diagnose_url')) {
                $image = $images->diagnose_url($profile['url']);
            }
            $out[] = self::build_diagnostic_row($row, $profile, $image);
        }
        return $out;
    }

    public static function build_diagnostic_row($row, $profile, $image) {
        $samples = max(0, (int) delonixpe_array_get($row, 'samples', 0));
        $hits = max(0, (int) delonixpe_array_get($row, 'cache_hits', 0));
        $render_w = max(0, (int) delonixpe_array_get($profile, 'width', 0));
        $render_h = max(0, (int) delonixpe_array_get($profile, 'height', 0));
        $natural_w = max(0, (int) delonixpe_array_get($profile, 'natural_width', delonixpe_array_get($image, 'width', 0)));
        $natural_h = max(0, (int) delonixpe_array_get($profile, 'natural_height', delonixpe_array_get($image, 'height', 0)));
        $oversized = $render_w > 0 && $natural_w > (int) ceil($render_w * 1.5);
        $recommendations = array();
        $avg_lcp = (int) delonixpe_array_get($row, 'avg_lcp', 0);
        if ($avg_lcp > 2500) { $recommendations[] = 'LCP is above 2.5s; prioritize the LCP resource and reduce its transfer size.'; }
        if ($oversized) { $recommendations[] = 'The LCP source is substantially wider than its rendered size; serve a smaller responsive candidate.'; }
        $source_bytes = (int) delonixpe_array_get($image, 'source_bytes', 0);
        $preferred_bytes = (int) delonixpe_array_get($image, 'preferred_bytes', 0);
        if ($preferred_bytes > 0 && $source_bytes > 0 && $preferred_bytes < $source_bytes) {
            $recommendations[] = 'Serve the available ' . strtoupper((string) delonixpe_array_get($image, 'preferred_format', 'next-gen')) . ' variant for the LCP resource.';
        }
        $out = array(
            'path' => (string) delonixpe_array_get($row, 'path', '/'),
            'device' => (string) delonixpe_array_get($row, 'device', 'desktop'),
            'samples' => $samples,
            'avg_lcp' => $avg_lcp,
            'p75_lcp' => self::estimate_p75($row),
            'avg_ttfb' => (int) delonixpe_array_get($row, 'avg_ttfb', 0),
            'cache_hit_ratio' => $samples > 0 ? (int) round(($hits / $samples) * 100) : 0,
            'lcp_url' => (string) delonixpe_array_get($profile, 'url', ''),
            'lcp_tag' => strtoupper((string) delonixpe_array_get($profile, 'tag', '')),
            'render_width' => $render_w,
            'render_height' => $render_h,
            'natural_width' => $natural_w,
            'natural_height' => $natural_h,
            'oversized' => $oversized,
            'source_format' => (string) delonixpe_array_get($image, 'source_format', ''),
            'source_bytes' => $source_bytes,
            'preferred_format' => (string) delonixpe_array_get($image, 'preferred_format', ''),
            'preferred_url' => (string) delonixpe_array_get($image, 'preferred_url', ''),
            'preferred_bytes' => $preferred_bytes,
            'savings_percent' => (int) delonixpe_array_get($image, 'savings_percent', 0),
            'badges' => array(), // Add-ons: array( label, is-good ) pairs.
            'recommendations' => $recommendations,
        );
        return (array) apply_filters('delonixpe_diagnostic_row', $out, $row, $profile, $image);
    }

    /** The last LCP element real visitors reported for a page, from the daily RUM row. */
    public static function profile_from_row($row) {
        return array(
            'url' => (string) delonixpe_array_get($row, 'last_lcp_url', ''),
            'tag' => (string) delonixpe_array_get($row, 'last_lcp_tag', ''),
            'width' => (int) delonixpe_array_get($row, 'last_lcp_width', 0),
            'height' => (int) delonixpe_array_get($row, 'last_lcp_height', 0),
            'natural_width' => (int) delonixpe_array_get($row, 'last_lcp_natural_width', 0),
            'natural_height' => (int) delonixpe_array_get($row, 'last_lcp_natural_height', 0),
            'samples' => (int) delonixpe_array_get($row, 'samples', 0),
        );
    }

    public static function estimate_p75($row) {
        $total = max(1, (int) $row['samples']);
        $target = (int) ceil($total * 0.75); $sum = 0;
        $bounds = array(1000,2000,2500,4000,6000,6001);
        for ($i=0;$i<6;$i++) { $sum += (int)$row['b'.$i]; if ($sum >= $target) { return $bounds[$i]; } }
        return 6001;
    }
}
