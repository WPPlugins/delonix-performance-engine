<?php
if (!defined('ABSPATH')) { exit; }

/**
 * Imports a WP Rocket settings export (or the live wp_rocket_settings option)
 * into this plugin's settings, covering page caching and front-end optimization.
 *
 * Nothing here is applied blindly: map() returns the settings it would change and
 * a per-key report (applied, approximated, default, not applied, unsupported,
 * deprecated, not imported) that the administrator reviews before apply().
 * License and API credentials in the export are never read into settings,
 * stored or shown.
 */
class DELONIXPE_Settings_Importer {
    /** Keys that hold license/API credentials. Their values are never touched. */
    const SENSITIVE = array(
        'consumer_key', 'consumer_email', 'secret_key', 'license', 'secret_cache_key',
        'minify_css_key', 'minify_js_key', 'cloudflare_email', 'cloudflare_api_key',
        'cloudflare_zone_id', 'cloudflare_old_settings', 'sucury_waf_api_key',
    );

    /** WP Rocket features outside this plugin's scope (database, heartbeat, CDN, integrations). */
    const OUT_OF_SCOPE = array(
        'database_revisions', 'database_auto_drafts', 'database_trashed_posts', 'database_spam_comments',
        'database_trashed_comments', 'database_all_transients', 'database_optimize_tables',
        'schedule_automatic_cleanup', 'automatic_cleanup_frequency', 'control_heartbeat',
        'heartbeat_admin_behavior', 'heartbeat_editor_behavior', 'heartbeat_site_behavior',
        'cdn', 'cdn_cnames', 'cdn_zone', 'cdn_reject_files', 'varnish_auto_purge', 'sucury_waf_cache_sync',
        'cache_logged_user', 'minify_concatenate_js',
    );

    /**
     * Query parameters that never change the page. WP Rocket lists them under
     * "cache query strings" so they are cached; here they are ignored instead,
     * which caches them too but shares one copy instead of one per click.
     */
    const TRACKING = array( 'utm_', 'gclid', 'gbraid', 'wbraid', 'fbclid', 'msclkid', 'yclid', 'ttclid', 'twclid', 'igshid', 'mc_', '_ga', '_gl', 'gad_', 'srsltid', 'yektanet', '_hs', 'mkt_tok', 'dclid', 'epik' );

    /**
     * @param array $rocket Decoded WP Rocket settings.
     * @param array $current Current plugin settings.
     * @return array{settings: array, report: array<int, array{key: string, status: string, note: string}>}
     */
    public static function map($rocket, $current) {
        $rocket = is_array($rocket) ? $rocket : array();
        $out = array();
        $report = array();
        $add = static function ($key, $status, $note) use (&$report) {
            $report[] = array('key' => $key, 'status' => $status, 'note' => $note);
        };
        $has = static function ($key) use ($rocket) { return array_key_exists($key, $rocket); };
        $flag = static function ($key) use ($rocket) { return !empty($rocket[$key]) && '0' !== (string) $rocket[$key]; };
        $list = static function ($key) use ($rocket) {
            $value = isset($rocket[$key]) ? $rocket[$key] : array();
            if (is_string($value)) { $value = preg_split('/\\r\\n|\\r|\\n/', $value); }
            return array_values(array_filter(array_map('trim', array_map('strval', (array) $value)), 'strlen'));
        };
        $merge = static function ($key, $values) use (&$out, $current) {
            $base = isset($out[$key]) ? $out[$key] : (array) delonixpe_array_get($current, $key, array());
            $out[$key] = array_values(array_unique(array_merge($base, $values)));
        };

        // --- Page cache rules ----------------------------------------------------
        if ($has('cache_reject_uri')) {
            $merge('bypass_paths', $list('cache_reject_uri'));
            $add('cache_reject_uri', 'applied', __( 'Never-cache URLs (WP Rocket (.*) wildcards are supported).', 'delonix-performance-engine' ));
        }
        if ($has('cache_reject_cookies')) {
            $merge('bypass_cookies', $list('cache_reject_cookies'));
            $add('cache_reject_cookies', 'applied', __( 'Never-cache cookies.', 'delonix-performance-engine' ));
        }
        if ($has('cache_reject_ua')) {
            $merge('bypass_user_agents', $list('cache_reject_ua'));
            $add('cache_reject_ua', 'applied', __( 'Never-cache User-Agents.', 'delonix-performance-engine' ));
        }
        if ($has('cache_purge_pages')) {
            $merge('always_purge_urls', $list('cache_purge_pages'));
            $add('cache_purge_pages', 'applied', __( 'Always purged on any content change.', 'delonix-performance-engine' ));
        }
        if ($has('cache_query_strings')) {
            $ignored = array();
            $allowed = array();
            foreach ($list('cache_query_strings') as $param) {
                $tracking = false;
                foreach (self::TRACKING as $prefix) {
                    if (0 === stripos($param, $prefix)) { $tracking = true; break; }
                }
                if ($tracking) { $ignored[] = $param; } else { $allowed[] = $param; }
            }
            if ($ignored) { $merge('ignored_query_prefixes', $ignored); }
            if ($allowed) { $merge('allowed_query_keys', $allowed); }
            $add('cache_query_strings', 'approx', sprintf(
                /* translators: 1: ignored parameters, 2: cached-per-value parameters */
                __( 'Tracking parameters ignored (one shared copy): %1$s. Cached per value: %2$s.', 'delonix-performance-engine' ),
                $ignored ? implode(', ', $ignored) : '-', $allowed ? implode(', ', $allowed) : '-'
            ));
        }
        if ($has('purge_cron_interval')) {
            $units = array('MINUTE_IN_SECONDS' => 'minutes', 'HOUR_IN_SECONDS' => 'hours', 'DAY_IN_SECONDS' => 'days');
            $unit = isset($rocket['purge_cron_unit'], $units[$rocket['purge_cron_unit']]) ? $units[$rocket['purge_cron_unit']] : 'hours';
            $out['cache_lifespan'] = max(0, (int) $rocket['purge_cron_interval']);
            $out['cache_lifespan_unit'] = $unit;
            $out['smart_ttl'] = 0;
            $add('purge_cron_interval', 'applied', sprintf(
                /* translators: 1: amount, 2: unit */
                __( 'Cache lifespan %1$d %2$s (0 = no timed expiry). Intelligent TTL turned off to match the imported setting.', 'delonix-performance-engine' ),
                (int) $out['cache_lifespan'], $unit
            ));
            $add('purge_cron_unit', 'applied', __( 'Used with purge_cron_interval.', 'delonix-performance-engine' ));
        }
        foreach (array('cache_mobile', 'do_caching_mobile_files', 'cache_ssl', 'async_css_mobile') as $key) {
            if ($has($key)) { $add($key, 'default', __( 'Always on here: every page is cached separately per device and per HTTP/HTTPS.', 'delonix-performance-engine' )); }
        }
        if ($has('manual_preload')) {
            $out['warmup_enabled'] = $flag('manual_preload') ? 1 : 0;
            $add('manual_preload', 'approx', __( 'Cache preload maps to background warmup: the home page and recently changed pages are rendered one at a time; other pages are cached on their first visit.', 'delonix-performance-engine' ));
        }
        if ($has('preload_excluded_uri')) {
            $merge('warmup_exclusions', $list('preload_excluded_uri'));
            $add('preload_excluded_uri', 'applied', __( 'Warmup exclusions.', 'delonix-performance-engine' ));
        }

        // --- CSS -----------------------------------------------------------------
        if ($has('minify_css')) {
            $out['asset_minify_css'] = $flag('minify_css') ? 1 : 0;
            $add('minify_css', 'applied', __( 'Minify CSS.', 'delonix-performance-engine' ));
        }
        if ($has('exclude_css')) {
            $merge('css_exclusions', $list('exclude_css'));
            $add('exclude_css', 'applied', __( 'Stylesheets left untouched.', 'delonix-performance-engine' ));
        }
        if ($has('minify_concatenate_css')) {
            $add('minify_concatenate_css', 'deprecated', __( 'Removed from WP Rocket in 3.15; combining CSS slows HTTP/2 sites.', 'delonix-performance-engine' ));
        }

        // --- JavaScript ----------------------------------------------------------
        if ($has('minify_js')) {
            $out['asset_minify_js'] = $flag('minify_js') ? 1 : 0;
            $add('minify_js', 'applied', __( 'Minify JavaScript.', 'delonix-performance-engine' ));
        }
        if ($has('exclude_js')) {
            $merge('js_minify_exclusions', $list('exclude_js'));
            $add('exclude_js', 'applied', __( 'Scripts left untouched.', 'delonix-performance-engine' ));
        }
        if ($has('defer_all_js')) {
            $out['defer_js'] = $flag('defer_all_js') ? 1 : 0;
            $add('defer_all_js', 'applied', __( 'Defer JavaScript.', 'delonix-performance-engine' ));
        }
        if ($has('exclude_defer_js')) {
            $merge('defer_exclusions', $list('exclude_defer_js'));
            $add('exclude_defer_js', 'applied', __( 'Defer exclusions.', 'delonix-performance-engine' ));
        }
        // --- Media ---------------------------------------------------------------
        $simple = array(
            'lazyload'         => array('lazy_images', __( 'Lazy-load images.', 'delonix-performance-engine' )),
            'lazyload_iframes' => array('lazy_iframes', __( 'Lazy-load iframes.', 'delonix-performance-engine' )),
            'image_dimensions' => array('image_dimensions', __( 'Add missing image dimensions.', 'delonix-performance-engine' )),
            'emoji'            => array('disable_emojis', __( 'Disable WordPress emoji.', 'delonix-performance-engine' )),
        );
        foreach ($simple as $key => $target) {
            if (!$has($key)) { continue; }
            $out[$target[0]] = $flag($key) ? 1 : 0;
            $add($key, 'applied', $target[1]);
        }
        if ($has('exclude_lazyload')) {
            $merge('lazy_exclusions', $list('exclude_lazyload'));
            $add('exclude_lazyload', 'applied', __( 'Images and iframes never lazy-loaded.', 'delonix-performance-engine' ));
        }
        if ($has('preload_fonts')) {
            $merge('preload_font_urls', $list('preload_fonts'));
            $add('preload_fonts', 'applied', __( 'Fonts preloaded on every page (up to three in total).', 'delonix-performance-engine' ));
        }
        if ($has('dns_prefetch')) {
            $merge('dns_prefetch_hosts', $list('dns_prefetch'));
            $add('dns_prefetch', 'applied', __( 'DNS prefetch hints.', 'delonix-performance-engine' ));
        }

        // Add-ons map the WP Rocket options their own settings cover.
        $mapped = (array) apply_filters('delonixpe_rocket_import', array('settings' => $out, 'report' => $report), $rocket, $current);
        $out = (array) delonixpe_array_get($mapped, 'settings', $out);
        $report = (array) delonixpe_array_get($mapped, 'report', $report);

        // --- Not imported ----------------------------------------------------------
        foreach (self::OUT_OF_SCOPE as $key) {
            if ($has($key)) { $add($key, 'unsupported', __( 'Not part of this plugin (database cleanup, heartbeat, CDN, logged-in cache, JS combining, cache integrations).', 'delonix-performance-engine' )); }
        }
        foreach (array_keys($rocket) as $key) {
            if (in_array($key, self::SENSITIVE, true)) {
                $add($key, 'not-imported', __( 'License or API credential: never read or stored.', 'delonix-performance-engine' ));
            } elseif (in_array($key, array('version', 'previous_version'), true)) {
                $add($key, 'not-imported', __( 'WP Rocket version marker.', 'delonix-performance-engine' ));
            }
        }
        $covered = array();
        foreach ($report as $row) { $covered[$row['key']] = true; }
        foreach (array_keys($rocket) as $key) {
            if (!isset($covered[$key])) { $add((string) $key, 'unsupported', __( 'Unknown option.', 'delonix-performance-engine' )); }
        }

        return array('settings' => $out, 'report' => $report);
    }

    /** Apply mapped settings on top of the current ones. Returns the saved settings. */
    public static function apply($mapped) {
        $changes = is_array($mapped) ? $mapped : array();
        $changes = DELONIXPE_Settings::lifespan_to_ttl($changes);
        $merged = array_replace(DELONIXPE_Settings::all(), $changes);
        $merged['mode'] = 'custom';
        return DELONIXPE_Settings::update($merged);
    }

    /** Decode an uploaded export; WP Rocket writes plain JSON. */
    public static function decode($raw) {
        $data = json_decode((string) $raw, true);
        if (!is_array($data)) { return new WP_Error('delonixpe_rocket_json', __( 'This file is not a WP Rocket settings export.', 'delonix-performance-engine' )); }
        $known = array('cache_reject_uri', 'lazyload', 'minify_css', 'purge_cron_interval', 'cache_mobile');
        if (!array_intersect($known, array_keys($data))) {
            return new WP_Error('delonixpe_rocket_json', __( 'This file is not a WP Rocket settings export.', 'delonix-performance-engine' ));
        }
        // Drop credentials immediately so they never travel further than this line.
        foreach (self::SENSITIVE as $key) {
            if (array_key_exists($key, $data)) { $data[$key] = ''; }
        }
        return $data;
    }
}
