<?php
if (!defined('ABSPATH')) { exit; }

class DELONIXPE_Settings {
    const OPTION = 'delonixpe_settings';

    public static function defaults() {
        $defaults = array(
            'mode' => 'balanced',
            'page_cache' => 1,
            'cache_ttl' => 43200,
            'stale_ttl' => 600,
            'smart_ttl' => 1,
            'cache_query_strings' => 0,
            'allowed_query_keys' => array('page', 'paged', 'lang'),
            // Click/campaign identifiers never change the page body. Every one left off
            // this list turns each ad click or shared link into a full uncached render.
            'ignored_query_prefixes' => array('utm_', 'fbclid', 'msclkid', '_ga', '_gl', 'mc_cid', 'mc_eid', 'srsltid', 'gad_', 'ttclid', 'twclid', 'yclid', 'igshid', '_hsenc', '_hsmi', 'mkt_tok', 'gclid', 'gbraid', 'wbraid', 'yektanet'),
            // Query keys that must reach WordPress/security plugins instead of being served from early page cache.
            'security_bypass_query_keys' => array('gclid', 'gbraid', 'wbraid'),
            // Legacy option retained for compatibility; device separation is mandatory.
            'vary_mobile' => 1,
            'bypass_unknown_cookies' => 1,
            'allowed_cookie_prefixes' => array('_ga', '_gid', '_gat', '_fbp', 'AMP_TOKEN', 'cookieyes', 'cookie_notice_', 'cmplz_', 'cky-'),
            'vary_cookie_names' => array(),
            // Behind a reverse-proxy CDN every request arrives from the edge, so
            // REMOTE_ADDR collapses into one value and the abuse rate limiter
            // throttles all visitors as if they were one. Naming the header the
            // proxy sets restores per-visitor buckets. Empty means no proxy is
            // trusted, which is the only safe default: a forwarded header is
            // attacker-controlled unless something in front guarantees it.
            'trusted_proxy_header' => '',
            // When set, the forwarded header is honored only for requests whose
            // REMOTE_ADDR is one of these edge addresses.
            'trusted_proxy_ips' => array(),
            // Device-varied HTML forces Vary: User-Agent, whose cardinality is
            // unbounded, so a shared CDN caches almost nothing. Turning this on
            // drops the user-agent fallback and buckets purely on the low-
            // cardinality client hint, which makes the Vary honest and cacheable
            // at the cost of browsers that never send the hint being treated as
            // desktop.
            'cdn_edge_mode' => 0,
            'precompress_gzip' => 1,
            'precompress_brotli' => 1,
            // Serving the .gz/.br sidecars needs mod_rewrite/ForceType directives
            // inside the Local Edge .htaccess. Hosts that do not grant FileInfo
            // there answer every asset with a 500, so this stays off until an
            // administrator confirms their server accepts it.
            'precompress_htaccess' => 0,
            // Let Apache/LiteSpeed answer fresh cached pages from disk through
            // rules in the site's .htaccess (nginx: a snippet to copy). Off by
            // default: it changes the web server configuration.
            'server_rewrite' => 0,
            'html_minify' => 1,
            'lazy_images' => 1,
            'eager_image_count' => 1,
            'image_dimensions' => 1,
            'lazy_iframes' => 1,
            'generate_webp' => 1,
            'nextgen_markup' => 1,
            'image_delivery' => 1,
            'responsive_images' => 1,
            'image_quality' => 82,
            'asset_edge' => 1,
            'smart_preconnect' => 1,
            'speculation_prefetch' => 1,
            'asset_minify_css' => 1,
            'asset_minify_js' => 0,
            'defer_js' => 1,
            'font_display_swap' => 1,
            // Agent readiness: generated llms.txt, ARD manifest when an agent resource
            // is registered, plain fast 404s for machine paths, accessibility-tree repair.
            'agent_llms_txt' => 1,
            'agent_ard' => 1,
            'agent_fast_404' => 1,
            'agent_accessibility' => 1,
            'disable_emojis' => 1,
            'disable_embeds' => 1,
            'disable_dashicons_guests' => 0,
            'rum_enabled' => 1,
            // Every sampled view costs a full WordPress bootstrap for its beacon.
            'rum_sample_rate' => 0.05,
            // On by default: recently changed pages and the home page are rendered in
            // the background, one at a time within a fixed budget, so their first
            // visitor already gets a cached copy. Every other page is cached on its
            // first visit.
            'warmup_enabled' => 1,
            'warmup_limit' => 20,
            'compatibility_guard' => 1,
            // X-DelonixPE-* headers are for diagnosis. Server-Timing is always sent.
            'debug_headers' => 0,
            'bypass_paths' => array(
                '/wp-admin/', '/wp-login.php', '/wp-json/', '/xmlrpc.php',
                '/cart/', '/checkout/', '/my-account/', '/wc-api/'
            ),
            'defer_exclusions' => array(
                'jquery', 'jquery-core', 'jquery-migrate', 'wp-hooks', 'wp-i18n',
                'elementor-webpack-runtime', 'elementor-frontend-modules', 'elementor-frontend',
                'woocommerce', 'wc-cart-fragments', 'wc-checkout', 'wc-add-to-cart'
            ),
            // How long a cached page lives before it is rebuilt and, once past its
            // stale window, removed from disk. Stored as cache_ttl seconds.
            'cache_lifespan' => 12,
            'cache_lifespan_unit' => 'hours',
            // Pages removed whenever any post changes (e.g. a "latest posts" landing page).
            'always_purge_urls' => array(),
            // Requests carrying one of these cookies, or a matching User-Agent, are never cached.
            'bypass_cookies' => array(),
            'bypass_user_agents' => array(),
            // Plugin/theme folders whose DONOTCACHEPAGE is ignored for guests (e.g. digits).
            'ignore_donotcache_from' => array(),
            // Paths the warmer skips when warming is turned on.
            'warmup_exclusions' => array(),
            // Stylesheets/scripts (URL fragments) left exactly as the theme printed them.
            'css_exclusions' => array(),
            'js_minify_exclusions' => array(),
            // Image/iframe markup fragments (file name, class, domain) that are never lazy-loaded.
            'lazy_exclusions' => array(),
            'preload_font_urls' => array(),
            'dns_prefetch_hosts' => array(),
        );
        // Add-ons register their own settings (defaults double as the schema).
        return (array) apply_filters( 'delonixpe_default_settings', $defaults );
    }

    /**
     * Convert a submitted cache_lifespan + cache_lifespan_unit into cache_ttl. Only
     * the admin form and the importer submit the pair; presets and the CLI set
     * cache_ttl directly, so the pair is consumed here instead of being stored as a
     * second source of truth. A lifespan of 0 means "no timed expiry" (as in WP
     * Rocket) and is stored as the longest supported lifespan.
     */
    public static function lifespan_to_ttl( $input ) {
        if ( ! is_array( $input ) || ! isset( $input['cache_lifespan'], $input['cache_lifespan_unit'] ) ) {
            return $input;
        }
        $units = self::lifespan_units();
        $unit = sanitize_key( $input['cache_lifespan_unit'] );
        $unit_seconds = isset( $units[ $unit ] ) ? $units[ $unit ] : HOUR_IN_SECONDS;
        $amount = max( 0, (int) $input['cache_lifespan'] );
        $input['cache_ttl'] = $amount > 0 ? $amount * $unit_seconds : 30 * DAY_IN_SECONDS;
        unset( $input['cache_lifespan'], $input['cache_lifespan_unit'] );
        return $input;
    }

    /** Seconds per cache_lifespan_unit. */
    public static function lifespan_units() {
        return array( 'minutes' => 60, 'hours' => HOUR_IN_SECONDS, 'days' => DAY_IN_SECONDS );
    }

    public static function presets() {
        $presets = array(
            'safe' => array(
                'name' => __( 'Safe', 'delonix-performance-engine' ),
                'tagline' => __( 'Maximum compatibility', 'delonix-performance-engine' ),
                'description' => __( 'Keeps the safest optimizations on and avoids aggressive CSS/JS rewriting. Best for WooCommerce, page builders, membership sites, or when you want the lowest breakage risk.', 'delonix-performance-engine' ),
                'settings' => array(
                    'mode' => 'safe',
                    'page_cache' => 1,
                    'vary_mobile' => 1,
                    'cache_ttl' => 21600,
                    'stale_ttl' => 300,
                    'smart_ttl' => 1,
                    'precompress_gzip' => 1,
                    'precompress_brotli' => 1,
                    'html_minify' => 1,
                    'lazy_images' => 1,
                    'eager_image_count' => 2,
                    'image_dimensions' => 1,
                    'lazy_iframes' => 1,
                    'generate_webp' => 1,
                    'nextgen_markup' => 1,
                    'image_delivery' => 1,
                    'responsive_images' => 1,
                    'image_quality' => 84,
                    'asset_edge' => 1,
                    'smart_preconnect' => 1,
                    'speculation_prefetch' => 1,
                    'asset_minify_css' => 1,
                    'asset_minify_js' => 0,
                    'defer_js' => 0,
                    'font_display_swap' => 1,
                    'disable_emojis' => 1,
                    'disable_embeds' => 1,
                    'rum_enabled' => 1,
                    'warmup_enabled' => 1,
                    'bypass_unknown_cookies' => 1,
                    'compatibility_guard' => 1,
                ),
            ),
            'balanced' => array(
                'name' => __( 'Balanced', 'delonix-performance-engine' ),
                'tagline' => __( 'Recommended for most sites', 'delonix-performance-engine' ),
                'description' => __( 'A strong default: full-page cache, Local Edge, next-gen images, dependency-aware JS defer, RUM and safe WordPress cleanup.', 'delonix-performance-engine' ),
                'settings' => array(
                    'mode' => 'balanced',
                    'page_cache' => 1,
                    'vary_mobile' => 1,
                    'cache_ttl' => 43200,
                    'stale_ttl' => 600,
                    'smart_ttl' => 1,
                    'precompress_gzip' => 1,
                    'precompress_brotli' => 1,
                    'html_minify' => 1,
                    'lazy_images' => 1,
                    'eager_image_count' => 1,
                    'image_dimensions' => 1,
                    'lazy_iframes' => 1,
                    'generate_webp' => 1,
                    'nextgen_markup' => 1,
                    'image_delivery' => 1,
                    'responsive_images' => 1,
                    'image_quality' => 82,
                    'asset_edge' => 1,
                    'smart_preconnect' => 1,
                    'speculation_prefetch' => 1,
                    'asset_minify_css' => 1,
                    // The bundled JS minifier tracks string/template/regex literal
                    // boundaries with a real tokenizer (not a blind regex), so it is
                    // safe to enable here.
                    'asset_minify_js' => 1,
                    'defer_js' => 1,
                    'font_display_swap' => 1,
                    'disable_emojis' => 1,
                    'disable_embeds' => 1,
                    'rum_enabled' => 1,
                    'warmup_enabled' => 1,
                    'bypass_unknown_cookies' => 1,
                    'compatibility_guard' => 1,
                ),
            ),
        );
        // Add-ons may add their settings to these profiles or add profiles of their own.
        return (array) apply_filters( 'delonixpe_presets', $presets );
    }

    public static function all() {
        // get() is called hundreds of times per render, and rebuilding the defaults
        // and merging on each call was measurable CPU on every cache miss. The raw
        // option is still read every time, so a changed value is never served stale.
        static $raw = null, $merged = null;
        $saved = get_option(self::OPTION, array());
        if (!is_array($saved)) { $saved = array(); }
        if ($merged !== null && $saved === $raw) { return $merged; }
        $raw = $saved;
        // Settings are flat. A recursive merge spliced saved lists into the default
        // lists index by index, so an entry an administrator removed came back.
        $merged = array_replace(self::defaults(), $saved);
        return $merged;
    }

    public static function get($key, $default = null) {
        $settings = self::all();
        return array_key_exists($key, $settings) ? $settings[$key] : $default;
    }

    public static function update($settings) {
        $clean = self::sanitize($settings);
        $previous = get_option(self::OPTION, array());
        $previous = is_array($previous) ? self::sanitize($previous) : self::defaults();
        // Autoloaded: read on every request, and a non-autoloaded option is a
        // separate query each time when there is no persistent object cache.
        update_option(self::OPTION, $clean, true);
        DELONIXPE_Dropin_Manager::sync_config();
        if ( $previous != $clean && function_exists( 'delonixpe_record_cwv_marker' ) ) {
            delonixpe_record_cwv_marker( isset( $clean['mode'] ) ? $clean['mode'] : '' );
        }
        return $clean;
    }

    public static function apply_preset($mode) {
        $presets = self::presets();
        if (!isset($presets[$mode])) { return new WP_Error( 'delonixpe_invalid_preset', __( 'Unknown performance preset.', 'delonix-performance-engine' ) ); }
        $current = self::all();
        $merged = array_replace($current, $presets[$mode]['settings']);
        return self::update($merged);
    }

    public static function prepare_advanced_save($input, $current = null) {
        $current = is_array($current) ? $current : self::all();
        $input = is_array($input) ? $input : array();
        $merged = array_replace($current, $input);
        $merged['mode'] = isset($current['mode']) ? $current['mode'] : 'custom';
        $clean = self::sanitize($merged);
        $before = self::sanitize($current);
        $before_mode = isset($before['mode']) ? $before['mode'] : 'custom';
        unset($clean['mode'], $before['mode']);
        $mode = ($clean == $before) ? $before_mode : 'custom';
        $clean['mode'] = $mode;
        return $clean;
    }

    /**
     * Only headers a real CDN sets are accepted, so a typo cannot turn an
     * arbitrary attacker-controlled header into the visitor identity.
     */
    public static function sanitize_proxy_header( $value ) {
        $value = strtoupper( str_replace( '-', '_', trim( (string) $value ) ) );
        $allowed = array( 'CF_CONNECTING_IP', 'TRUE_CLIENT_IP', 'X_REAL_IP', 'X_FORWARDED_FOR', 'FASTLY_CLIENT_IP', 'X_CLIENT_IP' );
        return in_array( $value, $allowed, true ) ? $value : '';
    }

    public static function sanitize( $input ) {
        $defaults = self::defaults();
        $input = is_array( $input ) ? $input : array();
        $out = $defaults;

        $string_keys = array( 'trusted_proxy_header' );
        $integer_keys = (array) apply_filters( 'delonixpe_settings_integer_keys', array(
            'cache_ttl',
            'stale_ttl',
            'eager_image_count',
            'image_quality',
            'warmup_limit',
        ) );
        $float_keys = array( 'rum_sample_rate' );
        // Lists whose entries may legitimately contain commas (regular expressions,
        // selectors, font URLs) are split on line breaks only.
        $line_lists = (array) apply_filters( 'delonixpe_settings_line_lists', array( 'defer_exclusions', 'css_exclusions', 'js_minify_exclusions', 'lazy_exclusions', 'preload_font_urls', 'bypass_paths', 'always_purge_urls', 'warmup_exclusions', 'bypass_user_agents' ) );
        $url_lists = (array) apply_filters( 'delonixpe_settings_url_lists', array( 'bypass_paths', 'always_purge_urls', 'warmup_exclusions', 'preload_font_urls', 'css_exclusions', 'js_minify_exclusions', 'lazy_exclusions' ) );

        foreach ( $defaults as $key => $default ) {
            if ( 'mode' === $key ) {
                continue;
            }

            if ( in_array( $key, $string_keys, true ) ) {
                $out[ $key ] = self::sanitize_proxy_header( isset( $input[ $key ] ) ? $input[ $key ] : $default );
                continue;
            }

            if ( 'cache_lifespan_unit' === $key ) {
                $unit = isset( $input[ $key ] ) ? sanitize_key( $input[ $key ] ) : $default;
                $out[ $key ] = array_key_exists( $unit, self::lifespan_units() ) ? $unit : $default;
                continue;
            }

            if ( in_array( $key, $integer_keys, true ) ) {
                $out[ $key ] = isset( $input[ $key ] ) ? max( 0, (int) $input[ $key ] ) : $default;
                continue;
            }

            if ( in_array( $key, $float_keys, true ) ) {
                $out[ $key ] = isset( $input[ $key ] ) ? max( 0, min( 1, (float) $input[ $key ] ) ) : $default;
                continue;
            }

            if ( is_array( $default ) ) {
                $value = isset( $input[ $key ] ) ? $input[ $key ] : $default;
                if ( is_string( $value ) ) {
                    $value = preg_split( in_array( $key, $line_lists, true ) ? '/[\r\n]+/' : '/[\r\n,]+/', $value );
                }
                $item_sanitizer = in_array( $key, $url_lists, true ) ? 'delonixpe_sanitize_url_path' : 'sanitize_text_field';
                $out[ $key ] = array_values( array_filter( array_map( $item_sanitizer, (array) $value ), 'strlen' ) );
                continue;
            }

            // Remaining scalar settings are feature flags represented as 0/1.
            $out[ $key ] = empty( $input[ $key ] ) ? 0 : 1;
        }

        // cache_ttl is the stored truth; the lifespan + unit pair is how the admin
        // form shows and edits it (see lifespan_to_ttl()).
        $out['cache_ttl'] = min( max( (int) $out['cache_ttl'], 60 ), 30 * DAY_IN_SECONDS );
        $units = self::lifespan_units();
        $out['cache_lifespan_unit'] = 0 === $out['cache_ttl'] % DAY_IN_SECONDS ? 'days' : ( 0 === $out['cache_ttl'] % HOUR_IN_SECONDS ? 'hours' : 'minutes' );
        $out['cache_lifespan'] = (int) ( $out['cache_ttl'] / $units[ $out['cache_lifespan_unit'] ] );
        $out['stale_ttl'] = min( max( (int) $out['stale_ttl'], 0 ), DAY_IN_SECONDS );
        $out['eager_image_count'] = min( max( (int) $out['eager_image_count'], 1 ), 6 );
        $out['image_quality'] = min( max( (int) $out['image_quality'], 45 ), 95 );
        $out['warmup_limit'] = min( max( (int) $out['warmup_limit'], 1 ), 100 );

        // Device-specific page cache is mandatory to prevent cross-device HTML contamination.
        $out['vary_mobile'] = 1;
        $mode = isset( $input['mode'] ) ? sanitize_key( $input['mode'] ) : 'balanced';
        $out['mode'] = in_array( $mode, array_merge( array_keys( self::presets() ), array( 'custom' ) ), true ) ? $mode : 'balanced';
        // Add-ons clamp and validate their own settings.
        return (array) apply_filters( 'delonixpe_sanitize_settings', $out, $input );
    }
}
