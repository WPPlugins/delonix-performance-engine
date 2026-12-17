<?php
if (!defined('ABSPATH')) { exit; }
// phpcs:disable WordPress.WP.AlternativeFunctions -- cache and image files under wp-content are written directly for atomic renames and locking.

class DELONIXPE_Output_Optimizer {
    protected $assets;
    protected $images;

    /** Wall-clock deadline (microtime) for disk/DB image work on this render, or 0 for unlimited. */
    protected $image_budget_deadline = 0.0;
    /** True when the image time budget stopped further disk/DB lookups on this render. */
    protected $image_budget_hit = false;
    /** Number of background image jobs queued during this render, and per-render cap. */
    protected $image_enqueues = 0;
    protected $image_enqueue_cap = 30;
    /** Lightweight counters collected during optimize() for per-page cache readiness. */
    protected $readiness = array(
        'images_total' => 0,
        'images_ready' => 0,
        'assets_total' => 0,
        'assets_ready' => 0,
    );

    public function __construct(DELONIXPE_Assets $assets, DELONIXPE_Images $images) {
        $this->assets = $assets;
        $this->images = $images;
    }

    protected function reset_readiness() {
        $this->image_budget_deadline = 0.0;
        $this->image_budget_hit = false;
        $this->image_enqueues = 0;
        $this->image_enqueue_cap = 30;
        $this->readiness = array(
            'images_total' => 0,
            'images_ready' => 0,
            'assets_total' => 0,
            'assets_ready' => 0,
        );
    }

    protected function image_budget_exceeded() {
        if ($this->image_budget_hit) { return true; }
        if ($this->image_budget_deadline > 0.0 && microtime(true) >= $this->image_budget_deadline) {
            $this->image_budget_hit = true;
            return true;
        }
        return false;
    }

    protected function can_enqueue_image() {
        if ($this->image_enqueue_cap <= 0 || $this->image_enqueues >= $this->image_enqueue_cap) {
            return false;
        }
        $this->image_enqueues++;
        return true;
    }

    /**
     * Summary of how much of the just-optimized page is cached/ready (0..100).
     * Stored alongside the page cache metadata so the Admin Bar reads it in O(1).
     *
     * @return array{percent:int,complete:bool,images_ready:int,images_total:int,assets_ready:int,assets_total:int,budget_hit:bool}
     */
    public function last_readiness() {
        $it = max(0, (int) $this->readiness['images_total']);
        $ir = min($it, max(0, (int) $this->readiness['images_ready']));
        $at = max(0, (int) $this->readiness['assets_total']);
        $ar = min($at, max(0, (int) $this->readiness['assets_ready']));
        $assets_score = $at > 0 ? (int) round(20 * ($ar / $at)) : 20;
        $images_score = $it > 0 ? (int) round(40 * ($ir / $it)) : 40;
        $percent = min(100, 40 + $assets_score + $images_score);
        if ($this->image_budget_hit) {
            $percent = min(95, $percent);
        } elseif (($it > 0 && $ir < $it) || ($at > 0 && $ar < $at)) {
            $percent = min(99, $percent);
        }
        return array(
            'percent'      => $percent,
            'complete'     => 100 === $percent,
            'images_ready' => $ir,
            'images_total' => $it,
            'assets_ready' => $ar,
            'assets_total' => $at,
            'budget_hit'   => (bool) $this->image_budget_hit,
        );
    }

    public function optimize($html) {
        if (!is_string($html) || stripos($html, '<html') === false) { return $html; }
        // Opt-out marker for a page. The short "ipe:" form from earlier releases is
        // still honored so themes that already carry it keep working.
        if (stripos($html, '<!-- delonixpe:no-optimize -->') !== false || stripos($html, '<!-- ipe:no-optimize -->') !== false) { return $html; }
        $original_html = $html;
        $this->reset_readiness();

        $path = delonixpe_current_url_path();
        $plain = delonixpe_is_plain_render();
        $html = $this->before_images($html, $path, $plain);
        $html = $this->optimize_images_and_iframes($html, $path);
        $html = $this->after_images($html, $path, $plain);
        $html = $this->dedupe_srcsets($html);
        if (DELONIXPE_Settings::get('asset_edge')) { $html = $this->mirror_assets($html); }
        if (DELONIXPE_Settings::get('font_display_swap')) { $html = $this->swap_inline_font_faces($html); }
        $html = $this->after_font_swap($html, $path, $plain);
        if (!$plain && DELONIXPE_Settings::get('smart_preconnect')) { $html = $this->inject_preconnects($html); }
        $html = $this->before_resource_hints($html, $path, $plain);
        $html = $this->inject_resource_hints($html);
        if (!$plain) { $html = $this->inject_speculation_rules($html); }
        $html = $this->before_minify($html, $path, $plain);
        if (DELONIXPE_Settings::get('html_minify')) { $html = $this->minify_html($html); }

        // A failed transformation anywhere above must never reach the cache as a
        // blank or truncated document; fall back to the untouched original.
        if ( ! is_string( $html ) || '' === $html || stripos( $html, '</html>' ) === false ) {
            return $original_html;
        }
        $signature = '<!-- Optimized by Delonix Performance Engine -->';
        if ( false === strpos( $html, $signature ) ) {
            $html .= "\n" . $signature;
        }
        return $html;
    }

    /**
     * Extension points for add-ons, in pipeline order. Each receives the page
     * HTML and returns it; $plain is true for renders that must
     * stay as close to the theme's output as possible.
     */
    protected function before_images($html, $path, $plain) { return $html; }
    protected function after_images($html, $path, $plain) { return $html; }
    protected function after_font_swap($html, $path, $plain) { return $html; }
    protected function before_resource_hints($html, $path, $plain) { return $html; }
    protected function before_minify($html, $path, $plain) { return $html; }


    protected function optimize_images_and_iframes($html, $path) {
        $device = delonixpe_current_device_bucket();
        // Bound per-render disk/DB image work so huge pages never stall first load;
        // remaining images serve their original URL and are queued for background cron.
        $budget_ms = (int) apply_filters('delonixpe_image_optimize_budget_ms', 350);
        $this->image_budget_deadline = $budget_ms > 0 ? (microtime(true) + ($budget_ms / 1000.0)) : 0.0;
        $this->image_budget_hit = false;
        $this->image_enqueues = 0;
        $this->image_enqueue_cap = max(0, (int) apply_filters('delonixpe_image_enqueue_cap', 30));
        // The page's LCP image when an add-on knows it; none by default.
        $state = $this->image_state($html, $path, $device);
        $count = 0;
        $eager_count = (int) DELONIXPE_Settings::get('eager_image_count', 1);

        $html = $this->preg_cb('#<picture\b[^>]*>.*?</picture>|<img\b[^>]*>#is', function($m) use (&$count, $eager_count, &$state, $path, $device) {
            if (0 === stripos($m[0], '<picture')) {
                $picture_mode = false === stripos($m[0], '<source') ? 'inject' : false;
                $block = $this->preg_cb('/<img\b[^>]*>/i', function($im) use (&$count, $eager_count, &$state, $picture_mode, $path, $device) {
                    return $this->optimize_img_tag($im[0], $count, $eager_count, $state, $picture_mode, $path, $device);
                }, $m[0]);
                return $this->finish_picture($block);
            }
            return $this->optimize_img_tag($m[0], $count, $eager_count, $state, true, $path, $device);
        }, $html);

        $html = $this->after_image_tags($html, $state);

        if (DELONIXPE_Settings::get('lazy_iframes')) {
            $lazy_exclusions = (array) DELONIXPE_Settings::get('lazy_exclusions', array());
            $html = $this->preg_cb('/<iframe\b[^>]*>/i', function($m) use ($lazy_exclusions) {
                if (stripos($m[0], 'delonixpe-facade') !== false) { return $m[0]; }
                if (DELONIXPE_Assets::matches_exclusion($m[0], $lazy_exclusions)) { return $m[0]; }
                return $this->set_attr($m[0], 'loading', 'lazy');
            }, $html);
            // Non-autoplay <video> tags (e.g. story modals, product clips) with
            // preload="metadata" or "auto" can download tens of megabytes during
            // initial load, starving fonts and tanking Speed Index.
            $html = $this->preg_cb('/<video\b[^>]*>/i', function($m) use ($lazy_exclusions) {
                $tag = $m[0];
                if (preg_match('/\b(?:autoplay|data-no-lazy)\b/i', $tag)) { return $tag; }
                if (DELONIXPE_Assets::matches_exclusion($tag, $lazy_exclusions)) { return $tag; }
                if ('none' === strtolower($this->attr($tag, 'preload'))) { return $tag; }
                return $this->set_attr($tag, 'preload', 'none');
            }, $html);
        }
        if (DELONIXPE_Settings::get('image_delivery', 1) && DELONIXPE_Settings::get('nextgen_markup') && method_exists($this->images, 'variant_url')) {
            $html = $this->preg_cb('/<video\b[^>]*\bposter=(["\'])(.*?)\1[^>]*>/i', function($m) {
                $tag = $m[0];
                $poster = html_entity_decode(trim($m[2]), ENT_QUOTES | ENT_HTML5);
                if ('' === $poster || !preg_match('/\.(jpe?g|png)(\?.*)?$/i', $poster) || !delonixpe_same_origin_url($poster)) {
                    return $tag;
                }
                $webp = $this->images->variant_url($poster, 'webp');
                if ($webp) {
                    return $this->set_attr($tag, 'poster', $webp);
                }
                if (method_exists($this->images, 'queue_missing_conversion') && $this->can_enqueue_image()) {
                    $this->images->queue_missing_conversion($poster);
                }
                return $tag;
            }, $html);
        }
        return $html;
    }

    // --- Image steps a subclass may extend. $state is whatever image_state()
    // returned for this page and is passed to every later step.

    protected function image_state($html, $path, $device) {
        return array();
    }

    /** Loading hints for one <img>, or null for the standard lazy/eager rules. */
    protected function loading_hints($tag, $identity_src, $count, $eager_count, $existing_loading, $existing_priority, &$state) {
        return null;
    }

    /** One of the first images of the page, after the standard eager rules. */
    protected function early_image($tag, $identity_src, $existing_loading, $existing_priority, $state) {
        return $tag;
    }

    /** A <picture> was built; $first is its first source as array(format, srcset). */
    protected function picture_built($tag, $src, $first, $sizes, &$state) {}

    /** One <picture> block after its <img> was optimized. */
    protected function finish_picture($block) {
        return $block;
    }

    /** Runs once every <img> was optimized. */
    protected function after_image_tags($html, $state) {
        return $html;
    }

    protected function optimize_img_tag($tag, &$count, $eager_count, &$state, $allow_picture, $path, $device) {
        $src = $this->attr($tag, 'src');
        if (!$src || strpos($src, 'data:') === 0) { return $tag; }
        $count++;
        $over_budget = $this->image_budget_exceeded();
        $identity_src = (!$over_budget && function_exists('delonixpe_asset_origin_url')) ? delonixpe_asset_origin_url($src) : $src;
        $track_image = delonixpe_same_origin_url($identity_src) && !preg_match('/\.(?:svg|gif)(\?.*)?$/i', $identity_src);
        if ($track_image) { $this->readiness['images_total']++; }
        if (!$over_budget) {
            $tag = $this->img_sources($tag, $src, $identity_src, $path, $device);
        }

        $is_motion = $this->is_motion_element($tag);
        // A header logo or icon is almost always the first <img> on the page. It
        // must not use up the eager slot, or the hero that follows is lazy-loaded
        // and the page's LCP waits for the scroll observer. Logos and icons ahead
        // of the first content image stay eager; later ones (footer) are lazy.
        $is_chrome_image = $this->is_chrome_image($tag);
        if ($is_chrome_image) { $count--; }
        $is_early = $is_chrome_image ? 0 === $count : $count <= $eager_count;
        $existing_loading = strtolower( $this->attr( $tag, 'loading' ) );
        $existing_priority = strtolower( $this->attr( $tag, 'fetchpriority' ) );
        // Administrator exclusions (file name, class, domain fragments, as in WP Rocket).
        $lazy_excluded = DELONIXPE_Assets::matches_exclusion($tag, (array) DELONIXPE_Settings::get('lazy_exclusions', array()));
        $author_eager = 'eager' === $existing_loading || 'high' === $existing_priority || $is_motion || $lazy_excluded;
        $hinted = $this->loading_hints($tag, $identity_src, $count, $eager_count, $existing_loading, $existing_priority, $state);
        if (null !== $hinted) {
            $tag = $hinted;
        } elseif (DELONIXPE_Settings::get('lazy_images') && !$is_early && !$author_eager) {
            $tag = $this->set_attr($tag, 'loading', 'lazy');
            $tag = $this->set_attr($tag, 'decoding', 'async');
            if ( '' === $existing_priority ) {
                $tag = $this->set_attr( $tag, 'fetchpriority', 'low' );
            }
        } elseif ($is_early) {
            // Preserve author intent.
            if ( '' === $existing_loading ) {
                $tag = $this->set_attr($tag, 'loading', 'eager');
            }
            $tag = $this->early_image($tag, $identity_src, $existing_loading, $existing_priority, $state);
            if ( !$this->attr( $tag, 'decoding' ) ) {
                $tag = $this->set_attr($tag, 'decoding', 'async');
            }
        }

        if ($over_budget) {
            return $tag;
        }

        if (DELONIXPE_Settings::get('image_dimensions') && (!$this->attr($tag, 'width') || !$this->attr($tag, 'height'))) {
            $local = delonixpe_url_to_local_path($identity_src);
            if ($local) {
                $size = function_exists('delonixpe_cached_image_size') ? delonixpe_cached_image_size($local) : delonixpe_getimagesize($local);
                if ($size && !empty($size[0]) && !empty($size[1])) {
                    $tag = $this->set_attr($tag, 'width', (string) $size[0]);
                    $tag = $this->set_attr($tag, 'height', (string) $size[1]);
                }
            }
        }

        $srcset_attr = $this->attr($tag, 'srcset');
        $has_legacy_src = (bool) preg_match('/\.(jpe?g|png)(\?.*)?$/i', $src);
        $legacy_srcset_urls = array();
        if ($srcset_attr !== '') {
            foreach (explode(',', $srcset_attr) as $candidate) {
                $bits = preg_split('/\s+/', trim($candidate), 2);
                if (!empty($bits[0]) && preg_match('/\.(jpe?g|png)(\?.*)?$/i', $bits[0])) {
                    $legacy_srcset_urls[] = $bits[0];
                }
            }
        }

        $needs_nextgen = $has_legacy_src || !empty($legacy_srcset_urls);
        if ($allow_picture && !$is_motion && !$this->attr($tag, 'data-delonixpe-precision') && DELONIXPE_Settings::get('image_delivery', 1) && DELONIXPE_Settings::get('nextgen_markup') && $needs_nextgen) {
            $probe_src = $has_legacy_src ? $src : $legacy_srcset_urls[0];
            $formats = method_exists( $this->images, 'preferred_format_order' ) ? $this->images->preferred_format_order( $probe_src ) : DELONIXPE_Images::enabled_formats();
            if ( ! $formats ) { $formats = DELONIXPE_Images::enabled_formats(); }
            $sources = '';
            $sizes = $this->attr($tag, 'sizes');
            $sizes_attr = $sizes ? ' sizes="' . esc_attr($sizes) . '"' : '';
            $first = null;
            foreach ( $formats as $format ) {
                if ( ! in_array( $format, DELONIXPE_Images::enabled_formats(), true ) ) { continue; }
                $variant = $this->variant_srcset( $tag, $src, $format );
                if ( $variant ) {
                    $sources .= '<source type="image/' . esc_attr( $format ) . '" srcset="' . esc_attr( $variant ) . '"' . $sizes_attr . '>';
                    if ( null === $first ) { $first = array( $format, $variant ); }
                }
            }
            if ( $legacy_srcset_urls && method_exists( $this->images, 'queue_missing_conversion' ) && method_exists( $this->images, 'variant_url' ) ) {
                foreach ( $legacy_srcset_urls as $legacy_url ) {
                    $has_variant = false;
                    foreach ( DELONIXPE_Images::enabled_formats() as $format ) {
                        if ( $this->images->variant_url( $legacy_url, $format ) ) { $has_variant = true; break; }
                    }
                    if ( ! $has_variant && $this->can_enqueue_image() ) { $this->images->queue_missing_conversion( $legacy_url ); }
                }
            }
            if ( $sources ) {
                if ($track_image) { $this->readiness['images_ready']++; }
                $this->picture_built($tag, $src, $first, $sizes, $state);
                if (delonixpe_same_origin_url($identity_src)) { $tag = $this->set_attr($tag, 'data-delonixpe-origin-src', $identity_src); }
                return 'inject' === $allow_picture
                    ? ( $sources . $tag )
                    : ( '<picture class="delonixpe-picture">' . $sources . $tag . '</picture>' );
            }
            // No next-gen copy yet: queue one. Covers files the media-library batch
            // never sees, such as Elementor's uploads/elementor/thumbs crops.
            $pending_conversion = false;
            $can_check_settled = method_exists( 'DELONIXPE_Images', 'conversion_settled' );
            if ( method_exists( $this->images, 'queue_missing_conversion' ) ) {
                if ( $has_legacy_src ) {
                    $local_src = $can_check_settled ? delonixpe_url_to_local_path( $identity_src ) : '';
                    $settled = $can_check_settled && ( ! $local_src || ! is_file( $local_src ) || DELONIXPE_Images::conversion_settled( $local_src ) );
                    if ( ! $settled ) {
                        $pending_conversion = true;
                        if ( $this->can_enqueue_image() ) { $this->images->queue_missing_conversion( $identity_src ); }
                    }
                }
                foreach ( $legacy_srcset_urls as $legacy_url ) {
                    $local_cand = $can_check_settled ? delonixpe_url_to_local_path( $legacy_url ) : '';
                    $settled = $can_check_settled && ( ! $local_cand || ! is_file( $local_cand ) || DELONIXPE_Images::conversion_settled( $local_cand ) );
                    if ( ! $settled ) {
                        $pending_conversion = true;
                        if ( $this->can_enqueue_image() ) { $this->images->queue_missing_conversion( $legacy_url ); }
                    }
                }
            }
            if ( $track_image && ! $pending_conversion ) {
                $this->readiness['images_ready']++;
            }
        } elseif ($track_image && (!$needs_nextgen || !$allow_picture || $is_motion || $this->attr($tag, 'data-delonixpe-precision') || !DELONIXPE_Settings::get('image_delivery', 1) || !DELONIXPE_Settings::get('nextgen_markup'))) {
            $this->readiness['images_ready']++;
        }
        return $tag;
    }

    /**
     * srcset/sizes repair for one <img>: Media Library images get WordPress's
     * candidates, and single-file theme image caches get local width rungs.
     */
    protected function img_sources($tag, $src, $identity_src, $path, $device) {
        if (!DELONIXPE_Settings::get('responsive_images', 1) || !method_exists($this->images, 'responsive_attributes')) { return $tag; }
        $known_width = (int) $this->attr($tag, 'width');
        // Tiny fixed-size thumbnails (e.g. 48x48 mega-menu icons) never need a
        // multi-rung responsive srcset; generating one bloats HTML and burns I/O.
        if ($known_width > 0 && $known_width <= 64) { return $tag; }
        $existing_srcset = $this->attr($tag, 'srcset');
        $existing_sizes = $this->attr($tag, 'sizes');
        $responsive = array();
        if (!$existing_srcset || !$existing_sizes) {
            $responsive = $this->images->responsive_attributes($src, $known_width);
        }
        if (!$existing_srcset && !empty($responsive['srcset'])) {
            $tag = $this->set_attr($tag, 'srcset', $responsive['srcset']);
            $existing_srcset = $responsive['srcset'];
        }
        if (!$existing_sizes && !empty($responsive['sizes'])) {
            $tag = $this->set_attr($tag, 'sizes', $responsive['sizes']);
            $existing_sizes = $responsive['sizes'];
        }
        // Theme image caches often ship a single full-bleed file (e.g. 1280w)
        // into a ~160–240px card. They are not Media Library attachments, so the
        // WordPress srcset path is empty; build/queue local width rungs and pin
        // sizes to the declared width so the browser cannot treat them as 100vw.
        if ( method_exists( 'DELONIXPE_Images', 'is_theme_image_cache_url' ) && DELONIXPE_Images::is_theme_image_cache_url( $identity_src ) ) {
            $known_width = (int) $this->attr( $tag, 'width' );
            $slot_fallback = $known_width > 0 ? $known_width : 360;
            if ( ( ! $existing_sizes || $existing_sizes === '100vw' ) && $slot_fallback > 0 ) {
                $tag = $this->set_attr( $tag, 'sizes', $slot_fallback . 'px' );
                $existing_sizes = $slot_fallback . 'px';
            }
            if ( method_exists( $this->images, 'precision_delivery' ) && $this->srcset_candidate_count( $existing_srcset ) < 2 ) {
                $precision = $this->images->precision_delivery(
                    $identity_src,
                    (int) ceil( $slot_fallback * 2.5 ),
                    $slot_fallback
                );
                if ( ! empty( $precision['srcset'] ) ) {
                    $tag = $this->set_attr( $tag, 'srcset', $precision['srcset'] );
                    $tag = $this->set_attr( $tag, 'data-delonixpe-precision', 'theme-cache' );
                    $existing_srcset = $precision['srcset'];
                } else {
                    // Ladder is still building in the background; mark so diagnostics
                    // can tell a card was seen and queued rather than ignored.
                    $tag = $this->set_attr( $tag, 'data-delonixpe-precision', 'theme-cache-pending' );
                }
            }
        }
        return $tag;
    }

    /**
     * PCRE returns null when it hits backtrack/recursion limits. A large page
     * would then be cached as an empty document, so every transformation falls
     * back to its input instead of propagating the failure.
     */
    protected function safe_replace( $result, $fallback ) {
        return ( is_string( $result ) && '' !== $result ) ? $result : $fallback;
    }

    protected function preg( $pattern, $replacement, $subject, $limit = -1 ) {
        if ( ! is_string( $subject ) ) { return $subject; }
        return $this->safe_replace( preg_replace( $pattern, $replacement, $subject, $limit ), $subject );
    }

    protected function preg_cb( $pattern, $callback, $subject, $limit = -1 ) {
        if ( ! is_string( $subject ) ) { return $subject; }
        return $this->safe_replace( preg_replace_callback( $pattern, $callback, $subject, $limit ), $subject );
    }

    /**
     * preg_replace() parses $0-$9 and \0-\9 in the replacement as backreferences,
     * so injecting CSS or JSON through it silently rewrites the payload:
     * a content:"\201C" escape collapses to "1C" and "\00a0" splices the matched
     * "</head>" into the middle of the stylesheet. Anything built from stored or
     * page-derived data must go in as a literal.
     */
    protected function preg_lit( $pattern, $literal, $subject, $limit = -1 ) {
        return $this->preg_cb( $pattern, static function () use ( $literal ) { return $literal; }, $subject, $limit );
    }


    protected function variant_srcset($tag, $fallback_src, $format) {
        $srcset = $this->attr($tag, 'srcset');
        if (method_exists($this->images, 'responsive_variant_srcset')) {
            return $this->images->responsive_variant_srcset($fallback_src, $format, $srcset);
        }
        $out = array();
        if ($srcset) {
            foreach (explode(',', $srcset) as $candidate) {
                $candidate = trim($candidate); if ($candidate === '') { continue; }
                $bits = preg_split('/\s+/', $candidate, 2);
                $url = $this->images->variant_url($bits[0], $format);
                if (!$url) { return false; }
                $out[] = $url . (isset($bits[1]) ? ' ' . $bits[1] : '');
            }
            if ($out) { return implode(', ', $out); }
        }
        $single = $this->images->variant_url($fallback_src, $format);
        return $single ?: false;
    }

    /**
     * font-display for @font-face rules printed inside <style> blocks (theme and
     * page-builder custom fonts), which never pass through the mirrored CSS files.
     */
    protected function swap_inline_font_faces($html) {
        return $this->preg_cb('#(<style\b[^>]*>)(.*?)(</style>)#is', static function($m) {
            if (stripos($m[2], '@font-face') === false) { return $m[0]; }
            return $m[1] . delonixpe_swap_font_display($m[2]) . $m[3];
        }, $html);
    }

    /**
     * Local Edge rewrites stylesheets, scripts and font preloads only. Image URLs
     * are left exactly as WordPress printed them: Google Images indexes the URL in
     * <img src>/srcset, and the hashed mirror path changed with every plugin
     * update and every asset purge, so indexed images kept turning into 404s and
     * losing their ranking. Next-gen formats are delivered through <picture>
     * sources whose variant URLs do not change. Favicons stay put for the same
     * reason, and an image preload has to keep matching its <img>.
     */
    protected function mirror_assets($html) {
        $extensions = DELONIXPE_Assets::page_asset_extensions();
        return $this->preg_cb('/<(script|link)\b[^>]*?\s(src|href)\s*=\s*(["\'])(.*?)\3[^>]*>/i', function($m) use ($extensions) {
            $tag = $m[0]; $url = $m[4];
            if (!$url || !delonixpe_same_origin_url($url) || self::opted_out($tag)) { return $tag; }
            $exclusions = (array) DELONIXPE_Settings::get('script' === strtolower($m[1]) ? 'js_minify_exclusions' : 'css_exclusions', array());
            if ($exclusions && DELONIXPE_Assets::matches_exclusion($url, $exclusions)) { return $tag; }
            if ('link' === strtolower($m[1])) {
                $rel = strtolower($this->attr($tag, 'rel'));
                $as = strtolower($this->attr($tag, 'as'));
                $is_stylesheet = false !== strpos($rel, 'stylesheet');
                $is_asset_preload = ('modulepreload' === $rel) || ('preload' === $rel && in_array($as, array('style', 'script', 'font'), true));
                if (!$is_stylesheet && !$is_asset_preload) { return $tag; }
            }
            $ext = strtolower((string) pathinfo((string) wp_parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));
            if (!in_array($ext, $extensions, true)) { return $tag; }
            $track_asset = in_array($ext, array('css', 'js'), true);
            if ($track_asset) { $this->readiness['assets_total']++; }
            $mirrored = $this->assets->mirror_url($url);
            if ($mirrored === $url) { return $tag; }
            if ($track_asset) { $this->readiness['assets_ready']++; }
            $name = preg_quote($m[2], '/');
            return $this->preg_cb('/(\s)' . $name . '\s*=\s*(["\'])' . preg_quote($url, '/') . '\2/i', static function( $mm ) use ( $m, $mirrored ) { return $mm[1] . $m[2] . '="' . esc_url($mirrored) . '"'; }, $tag, 1);
        }, $html);
    }

    /**
     * Collapse srcset candidates that name the same file more than once. A theme
     * that advertises one file under two widths tells the browser it has a choice
     * it does not have, so it can pick the entry labelled 1920w for a 360px slot.
     * Keep the largest descriptor a file was offered under, in first-appearance
     * order, and correct a width descriptor that lies about a local file.
     */
    protected function dedupe_srcset($srcset) {
        $best = array();
        $order = array();
        foreach (explode(',', (string) $srcset) as $candidate) {
            $candidate = trim($candidate);
            if ($candidate === '') { continue; }
            $bits = preg_split('/\s+/', $candidate, 2);
            $url = $bits[0];
            $descriptor = isset($bits[1]) ? trim($bits[1]) : '';
            if (preg_match('/^(\d+)w$/', $descriptor)) {
                $probe = function_exists('delonixpe_asset_origin_url') ? delonixpe_asset_origin_url($url) : $url;
                $file = function_exists('delonixpe_url_to_local_path') ? delonixpe_url_to_local_path($probe) : '';
                $size = $file ? delonixpe_image_size($file) : false;
                if ($size) { $descriptor = (int) $size[0] . 'w'; }
            }
            if (!isset($best[$url])) {
                $best[$url] = $descriptor;
                $order[] = $url;
                continue;
            }
            if (preg_match('/^(\d+(?:\.\d+)?)([wx])$/', $descriptor, $new)
                && preg_match('/^(\d+(?:\.\d+)?)([wx])$/', $best[$url], $kept)
                && $new[2] === $kept[2]
                && (float) $new[1] > (float) $kept[1]
            ) {
                $best[$url] = $descriptor;
            }
        }
        $parts = array();
        foreach ($order as $url) {
            $parts[] = $best[$url] === '' ? $url : $url . ' ' . $best[$url];
        }
        return implode(', ', $parts);
    }

    protected function dedupe_srcsets($html) {
        return $this->preg_cb('/<(img|source)\b[^>]*\bsrcset=(["\'])(.*?)\2[^>]*>/i', function($m) {
            $new = $this->dedupe_srcset($m[3]);
            if ($new === trim($m[3])) { return $m[0]; }
            return $this->preg_lit('/\bsrcset=(["\']).*?\1/i', 'srcset="' . esc_attr($new) . '"', $m[0], 1);
        }, $html);
    }

    /**
     * Administrator-listed font preloads and DNS prefetches (WP Rocket's
     * "Preload fonts" and "Prefetch DNS requests"). Fonts already preloaded on the
     * page are not added twice, and the total stays small: every font preload
     * competes with the LCP image for the first connection.
     */
    protected function inject_resource_hints($html) {
        $tags = '';
        $existing_font_preloads = preg_match_all('/<link\b[^>]*\bas=(["\'])font\1[^>]*>/i', $html, $unused);
        $slots = max(0, 3 - (int) $existing_font_preloads);
        foreach ((array) DELONIXPE_Settings::get('preload_font_urls', array()) as $font) {
            if ($slots <= 0) { break; }
            $font = trim((string) $font);
            if ($font === '' || !preg_match('/\.(woff2?|ttf|otf)(\?.*)?$/i', $font)) { continue; }
            $url = (0 === strpos($font, '/') && 0 !== strpos($font, '//')) ? home_url($font) : $font;
            if (DELONIXPE_Settings::get('asset_edge') && delonixpe_same_origin_url($url)) { $url = $this->assets->mirror_url($url, 'asset'); }
            if (false !== strpos($html, 'href="' . esc_url($url) . '"')) { continue; }
            $type = preg_match('/\.woff2(\?.*)?$/i', $font) ? 'font/woff2' : (preg_match('/\.woff(\?.*)?$/i', $font) ? 'font/woff' : (preg_match('/\.otf(\?.*)?$/i', $font) ? 'font/otf' : 'font/ttf'));
            $tags .= '<link rel="preload" as="font" type="' . $type . '" href="' . esc_url($url) . '" crossorigin>';
            $slots--;
        }
        foreach ((array) DELONIXPE_Settings::get('dns_prefetch_hosts', array()) as $host) {
            $host = trim((string) $host);
            if ($host === '') { continue; }
            if (0 !== strpos($host, '//') && !preg_match('#^https?://#i', $host)) { $host = '//' . ltrim($host, '/'); }
            $host = preg_replace('#^https?:#i', '', $host);
            $parsed = wp_parse_url('https:' . $host, PHP_URL_HOST);
            if (!$parsed || false !== stripos($html, 'dns-prefetch" href="//' . $parsed)) { continue; }
            $tags .= '<link rel="dns-prefetch" href="//' . esc_attr(strtolower($parsed)) . '">';
        }
        return $tags === '' ? $html : $this->preg_lit('/<\/head>/i', $tags . '</head>', $html, 1);
    }

    protected function inject_preconnects($html) {
        $origins = function_exists('delonixpe_third_party_preconnect_origins') ? delonixpe_third_party_preconnect_origins($html, 2) : array();
        if (!$origins) { return $html; }
        $tags = '';
        foreach ($origins as $host) {
            $href = 'https://' . $host;
            if (stripos($html, 'href="' . $href . '"') !== false && preg_match('/rel=(["\'])preconnect\1[^>]*href=(["\'])' . preg_quote($href, '/') . '\2|href=(["\'])' . preg_quote($href, '/') . '\3[^>]*rel=(["\'])preconnect\4/i', $html)) {
                continue;
            }
            $tags .= '<link rel="preconnect" href="' . esc_url($href) . '" crossorigin>';
        }
        if ($tags === '') { return $html; }
        return $this->preg_lit('/<\/head>/i', $tags . '</head>', $html, 1);
    }

    protected function inject_speculation_rules($html) {
        if (function_exists('is_user_logged_in') && is_user_logged_in()) { return $html; }
        if (stripos($html, 'type="speculationrules"') !== false || stripos($html, "type='speculationrules'") !== false) { return $html; }
        $json = function_exists('delonixpe_speculation_rules_json') ? delonixpe_speculation_rules_json() : '';
        if ($json === '') { return $html; }
        return $this->preg_lit('/<\/head>/i', '<script type="speculationrules">' . $json . '</script></head>', $html, 1);
    }

    protected function minify_html($html) {
        $preserve = array();
        $html = $this->preserve_nested_svg($html, $preserve);
        $html = $this->preg_cb('#<(pre|textarea|script|style|canvas)\b[^>]*>.*?</\1>#is', function($m) use (&$preserve) {
            $tag = strtolower($m[1]);
            $m[0] = $this->minify_inline_block($tag, $m[0]);
            $prefix = ('script' === $tag || 'style' === $tag) ? '%%DPENONINLINE' : '%%DPEPRESERVE';
            $key = $prefix . count($preserve) . '%%';
            $preserve[$key] = $m[0];
            return $key;
        }, $html);
        $html = $this->preg('/<!--(?!\[if|\s*wp:|\s*\/wp:).*?-->/s', '', $html);
        // Collapse all ASCII whitespace runs (including newlines and tabs) outside
        // preserved blocks into a single space so inline text such as
        // `<span>سلام</span> <span>دنیا</span>` is never glued together.
        $html = $this->preg('/\s+/', ' ', $html);
        // Strip the remaining single space between tags when at least one side is
        // a structural/block tag or a preserved <script>/<style> placeholder.
        $block = 'html|head|body|title|base|meta|link|noscript|template|header|footer|nav|main|section|article|aside|div|p|h[1-6]|ul|ol|li|dl|dt|dd|table|thead|tbody|tfoot|tr|td|th|colgroup|col|caption|form|fieldset|legend|hr|br|figure|figcaption|blockquote|address|details|summary|dialog';
        $html = $this->preg('/> (?=<\/?(?:' . $block . ')\b)/i', '>', $html);
        $html = $this->preg('/(<\/?(?:' . $block . ')\b[^>]*>) (?=<)/i', '$1', $html);
        $html = $this->preg('/(<!DOCTYPE\b[^>]*>) (?=<)/i', '$1', $html);
        $html = $this->preg('/> (?=%%DPENONINLINE\d+%%)/', '>', $html);
        $html = $this->preg('/(%%DPENONINLINE\d+%%) (?=<|%%DPENONINLINE\d+%%)/', '$1', $html);
        return strtr(trim($html), $preserve);
    }

    /**
     * Preserve outermost <svg>...</svg> blocks with balanced depth tracking so
     * nested <svg> elements do not terminate preservation prematurely.
     */
    protected function preserve_nested_svg($html, &$preserve) {
        if (false === stripos($html, '<svg')) { return $html; }
        if (!preg_match_all('#<(/?)svg\b[^>]*>#i', $html, $matches, PREG_OFFSET_CAPTURE)) { return $html; }
        $out = '';
        $cursor = 0;
        $depth = 0;
        $start = 0;
        foreach ($matches[0] as $idx => $full) {
            $tag = $full[0];
            $pos = $full[1];
            $is_close = '' !== $matches[1][$idx][0];
            $is_self = !$is_close && (substr(rtrim($tag), -2) === '/>');
            if ($is_self) { continue; }
            if (!$is_close) {
                if (0 === $depth) {
                    $out .= substr($html, $cursor, $pos - $cursor);
                    $start = $pos;
                }
                $depth++;
            } elseif ($depth > 0) {
                $depth--;
                if (0 === $depth) {
                    $end = $pos + strlen($tag);
                    $key = '%%DPEPRESERVE' . count($preserve) . '%%';
                    $preserve[$key] = substr($html, $start, $end - $start);
                    $out .= $key;
                    $cursor = $end;
                }
            }
        }
        if ($depth > 0) {
            // Unbalanced <svg> in document: leave original HTML untouched.
            return $html;
        }
        return $out . substr($html, $cursor);
    }

    protected function minify_inline_block($tag_name, $block) {
        $tag_name = strtolower($tag_name);
        if ('style' === $tag_name) {
            if (!DELONIXPE_Settings::get('asset_minify_css') || !function_exists('delonixpe_minify_css')) { return $block; }
            return $this->preg_cb('#(<style\b[^>]*>)(.*?)(</style>)#is', function($m) {
                return $m[1] . delonixpe_minify_css($m[2]) . $m[3];
            }, $block);
        }
        if ('script' === $tag_name) {
            if (!DELONIXPE_Settings::get('asset_minify_js') || !function_exists('delonixpe_minify_js')) { return $block; }
            if (preg_match('/<script\b[^>]*\ssrc\s*=/i', $block)) { return $block; }
            $type = '';
            if (preg_match('/<script\b[^>]*\btype\s*=\s*(["\'])(.*?)\1/i', $block, $tm)) { $type = strtolower(trim($tm[2])); }
            if (in_array($type, array('application/json', 'application/ld+json', 'speculationrules'), true)) {
                return $this->preg_cb('#(<script\b[^>]*>)(.*?)(</script>)#is', function($m) {
                    return $m[1] . trim($m[2]) . $m[3];
                }, $block);
            }
            // Only minify plain JS. type="module", type="application/json", inline
            // template dialects (text/x-template, etc.) are not JavaScript and a
            // JS tokenizer running over them could corrupt the markup.
            if ('' !== $type && !in_array($type, array('text/javascript', 'application/javascript'), true)) { return $block; }
            return $this->preg_cb('#(<script\b[^>]*>)(.*?)(</script>)#is', function($m) {
                return $m[1] . rtrim(delonixpe_minify_js($m[2]), "\r\n") . $m[3];
            }, $block);
        }
        return $block;
    }

    protected function srcset_candidate_count($srcset) {
        $srcset = trim((string) $srcset);
        if ($srcset === '') { return 0; }
        $count = 0;
        foreach (explode(',', $srcset) as $candidate) {
            if (trim($candidate) !== '') { $count++; }
        }
        return $count;
    }

    /**
     * Markup that asks optimizers to keep away (data-no-optimize, data-no-minify,
     * data-no-defer, data-cfasync="false"). The bot puzzle's verification script
     * carries these; delaying or rewriting it would stop visitors being verified.
     */
    protected static function opted_out($tag) {
        return (bool) preg_match('/\sdata-no-(?:optimize|minify|defer|delay)\s*=\s*(["\']?)1\1|\sdata-cfasync\s*=\s*(["\'])false\2|\b(?:sbp|deloseag)-verify\b/i', $tag);
    }

    protected function is_chrome_image($tag) {
        $w = (int) $this->attr($tag, 'width');
        $h = (int) $this->attr($tag, 'height');
        if ($w > 0 && $h > 0 && $w <= 96 && $h <= 96) { return true; }
        $hints = $this->attr($tag, 'class') . ' ' . $this->attr($tag, 'alt') . ' ' . basename((string) wp_parse_url($this->attr($tag, 'src'), PHP_URL_PATH));
        return (bool) preg_match('/(?:^|[\s_-])(?:custom-)?(?:logo|icon|favicon|avatar|emoji)(?:$|[\s_.-])/i', $hints);
    }

    protected function is_motion_element($tag) {
        if (preg_match('/\s+data-(?:parallax|animate|animation|float|lottie|gsap)(?:-[a-z0-9]+)?\s*=/i', $tag)) {
            return true;
        }
        if (preg_match('/\bstyle=(["\'])[^"\']*(?:animation\s*:|--float-|--parallax-)/i', $tag)) {
            return true;
        }
        $class = $this->attr($tag, 'class');
        return $class !== '' && (bool) preg_match('/\b(?:anim(?:ate|ated|ation)?|float|parallax|marquee|lottie|jelly|ken-?burns|motion)\b/i', $class);
    }

    protected function attr($tag, $name) {
        // Attributes are whitespace-delimited. Do not let a lookup for `src`
        // accidentally match the suffix of data-delonixpe-origin-src.
        if (preg_match('/\s+' . preg_quote($name, '/') . '\s*=\s*(["\'])(.*?)\1/i', $tag, $m)) { return html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5); }
        return '';
    }

    protected function set_attr($tag, $name, $value) {
        $quoted = esc_attr($value);
        $pattern = '/(\s+)' . preg_quote($name, '/') . '\s*=\s*(["\']).*?\2/i';
        if (preg_match($pattern, $tag)) {
            return $this->preg_cb($pattern, static function( $m ) use ( $name, $quoted ) { return $m[1] . $name . '="' . $quoted . '"'; }, $tag, 1);
        }
        return $this->preg_cb('/\s*\/?>(\s*)$/', static function( $m ) use ( $name, $quoted ) { return ' ' . $name . '="' . $quoted . '">' . $m[1]; }, $tag, 1);
    }

}
