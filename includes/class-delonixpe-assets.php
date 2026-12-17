<?php
if (!defined('ABSPATH')) { exit; }
// phpcs:disable WordPress.WP.AlternativeFunctions -- cache and image files under wp-content are written directly for atomic renames and locking.

class DELONIXPE_Assets {
    private $store;

    public function __construct(DELONIXPE_Cache_Store $store) { $this->store = $store; }

    public function boot() {
        add_action('wp_enqueue_scripts', array($this, 'apply_script_strategies'), 999);
        add_action('wp_print_scripts', array($this, 'apply_script_strategies'), 1);
        add_filter('script_loader_tag', array($this, 'legacy_defer_filter'), 20, 3);
        add_filter('style_loader_tag', array($this, 'font_display_hint'), 20, 4);
        // Precompression is queued on the visitor's request but runs here, off it.
        add_action('delonixpe_precompress_batch', 'delonixpe_run_precompress_batch');
    }

    /**
     * Script handles or source fragments that must keep their original loading
     * order. The built-in entries are widely used motion libraries whose scripts
     * break when execution is reordered; anything site-specific belongs in the
     * settings list or on the filter, never hard-coded here, because this plugin
     * ships to sites whose themes it has never seen.
     *
     * @param string $context 'defer' or 'delay'.
     * @return string[]
     */
    /**
     * WP Rocket-compatible exclusion matching: an entry is a regular expression
     * when it is a valid one (Rocket's own lists contain "gtag\(" or "ga\( '"),
     * and a plain case-insensitive substring otherwise.
     */
    public static function matches_exclusion( $subject, $patterns ) {
        $subject = (string) $subject;
        foreach ( (array) $patterns as $pattern ) {
            $pattern = trim( (string) $pattern );
            if ( $pattern === '' ) { continue; }
            if ( false !== stripos( $subject, $pattern ) ) { return true; }
            if ( preg_match( '/[\\\\()\[\]*+?^$|]/', $pattern ) ) {
                $regex = '#' . str_replace( '#', '\\#', $pattern ) . '#i';
                // An administrator's pattern may not be a valid expression; it then matches nothing.
                if ( delonixpe_attempt( static function () use ( $regex, $subject ) { return preg_match( $regex, $subject ); } ) ) { return true; }
            }
        }
        return false;
    }

    public static function loading_exclusions( $context ) {
        // sbp-verify: Delonix Strong Bot Puzzle's verification script.
        $built_in = array( 'lenis', 'gsap', 'lottie', 'anime', 'three', 'smooth-scroll', 'scrolltrigger', 'sbp-verify', 'deloseag-verify' );
        $own = 'defer' === $context ? (array) DELONIXPE_Settings::get( 'defer_exclusions', array() ) : array();
        $list = array_merge( $built_in, $own );

        /**
         * Lets a theme or plugin exclude its own scripts without the site owner
         * having to know the handle names.
         *
         * @param string[] $list    Handles or source fragments to leave alone.
             * @param string   $context 'defer', or another loading strategy an add-on applies.
         */
        $list = apply_filters( 'delonixpe_loading_exclusions', $list, $context );

        return array_values( array_filter( array_map( 'strval', (array) $list ), 'strlen' ) );
    }

    public function apply_script_strategies() {
        if (!DELONIXPE_Settings::get('defer_js') || is_admin()) { return; }
        if (!function_exists('wp_script_add_data')) { return; }
        global $wp_scripts;
        if (!($wp_scripts instanceof WP_Scripts)) { return; }
        $ex = array_map('strtolower', self::loading_exclusions('defer'));
        // Add-ons may ask for deferred scripts to load at low priority, so they
        // contend less with the LCP image and stylesheets (WordPress 6.8+).
        $low_priority = (bool) apply_filters( 'delonixpe_deferred_scripts_low_priority', false );
        $supports_fetchpriority = version_compare( get_bloginfo( 'version' ), '6.8', '>=' );
        // Walk queued scripts and their registered dependencies so late-enqueued
        // handles (added after wp_enqueue_scripts:999) and dependencies are covered.
        $queue = (array) $wp_scripts->queue;
        $seen = array();
        $stack = $queue;
        while ($stack) {
            $handle = array_pop($stack);
            if (!is_string($handle) || '' === $handle || isset($seen[$handle])) { continue; }
            $seen[$handle] = true;
            if (isset($wp_scripts->registered[$handle]) && !empty($wp_scripts->registered[$handle]->deps)) {
                foreach ((array) $wp_scripts->registered[$handle]->deps as $dep) {
                    if (is_string($dep) && !isset($seen[$dep])) { $stack[] = $dep; }
                }
            }
        }
        foreach (array_keys($seen) as $handle) {
            if (isset($wp_scripts->registered[$handle]) && !empty($wp_scripts->registered[$handle]->extra['strategy'])) {
                continue;
            }
            $low = strtolower($handle);
            $skip = false;
            foreach ($ex as $needle) {
                if ($needle !== '' && strpos($low, $needle) !== false) { $skip = true; break; }
            }
            // Exclusions imported from WP Rocket name script URLs, not handles.
            $src = isset($wp_scripts->registered[$handle]) ? (string) $wp_scripts->registered[$handle]->src : '';
            if (!$skip && $src !== '' && self::matches_exclusion($src, $ex)) { $skip = true; }
            if (!$skip) {
                wp_script_add_data($handle, 'strategy', 'defer');
                if ( $low_priority && $supports_fetchpriority ) {
                    wp_script_add_data( $handle, 'fetchpriority', 'low' );
                }
            }
        }
    }

    public function legacy_defer_filter($tag, $handle, $src) {
        if (!DELONIXPE_Settings::get('defer_js') || is_admin() || version_compare(get_bloginfo('version'), '6.3', '>=')) { return $tag; }
        $low = strtolower($handle);
        $legacy_ex = self::loading_exclusions('defer');
        foreach ($legacy_ex as $needle) {
            if ($needle !== '' && strpos($low, strtolower($needle)) !== false) { return $tag; }
        }
        if (stripos($tag, ' defer') === false && stripos($tag, ' async') === false) {
            $tag = preg_replace('/<script\b/i', '<script defer', $tag, 1);
        }
        return $tag;
    }

    public function font_display_hint($html, $handle, $href, $media) {
        return $html; // Actual font-display rewriting is done on local CSS copies in mirror().
    }

    /**
     * Local Edge must not duplicate multi‑megabyte story/hero videos. Copying a
     * 30–40MB mp4 into the asset mirror wastes disk and still leaves the browser
     * downloading the same bytes; keep the origin URL instead.
     *
     * @param string $ext Lowercase file extension.
     * @return int Max bytes to mirror, or 0 for no size cap.
     */
    public static function mirror_max_bytes_for_ext( $ext ) {
        $ext = strtolower( (string) $ext );
        if ( in_array( $ext, array( 'mp4', 'webm', 'ogv' ), true ) ) {
            /**
             * Cap for mirrored video files. Return 0 to refuse all video mirroring,
             * or a higher value to allow short clips. Non-video types ignore this.
             *
             * @param int    $max_bytes Default 2 MiB.
             * @param string $ext       Lowercase extension.
             */
            return max( 0, (int) apply_filters( 'delonixpe_video_mirror_max_bytes', 2 * 1024 * 1024, $ext ) );
        }
        return 0;
    }

    /** Extensions Local Edge serves when rewriting page markup. */
    public static function page_asset_extensions() {
        return array('css', 'js', 'woff', 'woff2', 'ttf', 'otf', 'eot');
    }

    /**
     * How long a processed stylesheet is trusted before it is rebuilt. CSS output
     * also depends on which image variants exist, which the source mtime cannot
     * reflect, so the manifest expires instead of living forever.
     */
    const MANIFEST_TTL = 21600;

    public function mirror_url($url, $type = '') {
        if (!DELONIXPE_Settings::get('asset_edge') || !delonixpe_same_origin_url($url)) { return $url; }
        $path = delonixpe_url_to_local_path($url);
        if (!$path || !is_readable($path)) { return $url; }
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        // Images referenced from mirrored CSS (backgrounds, sprites) are still
        // mirrored with it; page <img> URLs never reach this point (see
        // Output_Optimizer::mirror_assets) so their indexed URLs stay stable.
        $allowed = array('css','js','woff','woff2','ttf','otf','eot','svg','png','jpg','jpeg','gif','webp','avif','mp4','webm','ogv','mp3','ogg','m4a');
        if (!in_array($ext, $allowed, true)) { return $url; }

        $mtime = (int) delonixpe_mtime($path);
        $size = (int) delonixpe_bytes($path);
        $max_bytes = self::mirror_max_bytes_for_ext( $ext );
        if ( $max_bytes > 0 && $size > $max_bytes ) {
            return $url;
        }
        // A zero cap for video means "never mirror this type".
        if ( $max_bytes === 0 && in_array( $ext, array( 'mp4', 'webm', 'ogv' ), true ) ) {
            return $url;
        }

        // Re-reading, rebasing, minifying and hashing every stylesheet on every
        // render was the largest fixed cost of a cache miss. The manifest maps the
        // source file's identity to the mirrored copy so the work happens once.
        // Kept beside the locks rather than in the public assets tree.
        $manifest_file = $this->store->root() . '/locks/manifest/' . substr(hash('sha256', $path), 0, 40) . '.json';
        $signature = $this->mirror_signature($ext);
        $manifest = is_file($manifest_file) ? json_decode((string) delonixpe_read($manifest_file), true) : null;
        if (is_array($manifest)
            && (int) delonixpe_array_get($manifest, 'mtime', -1) === $mtime
            && (int) delonixpe_array_get($manifest, 'size', -1) === $size
            && (string) delonixpe_array_get($manifest, 'sig', '') === $signature
            && (time() - (int) delonixpe_array_get($manifest, 'at', 0)) < self::MANIFEST_TTL
            && is_file($this->store->assets_dir() . '/' . ltrim((string) delonixpe_array_get($manifest, 'rel', '-'), '/'))
        ) {
            return (string) $manifest['url'];
        }
        $root_url = function_exists('delonixpe_asset_origin_url') ? delonixpe_asset_origin_url($url) : $url;
        $prepared = null;
        $prepared_hash = '';
        if ($ext === 'css' || ($ext === 'js' && DELONIXPE_Settings::get('asset_minify_js'))) {
            $prepared = delonixpe_read($path);
            if ($prepared === false) { return $url; }
            $had_bytes = '' !== trim($prepared);
            if ($ext === 'css') {
                // URL rebasing is required for mirrored CSS even when minification is disabled.
                $prepared = $this->rewrite_css_urls($prepared, $url);
                if (!is_string($prepared)) { return $url; }
                if (DELONIXPE_Settings::get('asset_minify_css')) { $prepared = $this->minify_css($prepared); }
                if (DELONIXPE_Settings::get('font_display_swap')) {
                    $prepared = delonixpe_swap_font_display($prepared);
                }
            } elseif ($ext === 'js') {
                $prepared = function_exists('delonixpe_minify_js') ? delonixpe_minify_js($prepared) : (trim($prepared) . "\n");
            }
            if (!is_string($prepared) || ($had_bytes && '' === trim($prepared))) {
                return $url;
            }
            // CSS output depends on generated image variants, so fingerprint the processed payload too.
            $prepared_hash = hash('sha256', $prepared);
        }
        $key = hash('sha256', $path . '|' . $mtime . '|' . $size . '|' . DELONIXPE_VERSION . '|' . $prepared_hash);
        $dir = $this->store->assets_dir() . '/' . substr($key, 0, 2);
        $target = $dir . '/' . $key . '.' . $ext;
        if (!is_file($target)) {
            if (!is_dir($dir)) { wp_mkdir_p($dir); }
            $contents = $prepared;
            if ($contents === null) { $contents = delonixpe_read($path); }
            if ($contents === false) { return $url; }
            if (!delonixpe_atomic_write($target, $contents)) { return $url; }
        }
        if (in_array($ext, array('css', 'js'), true) && function_exists('delonixpe_queue_precompress')) {
            delonixpe_queue_precompress($target);
        }

        // Keep a reversible source chain beside every Local Edge object. Themes
        // commonly rewrite Media Library URLs into their own image caches before
        // this plugin sees the final HTML. Recording the immediate and root
        // upstream URLs lets later cache renders resolve a
        // hashed DelonixPE asset without guessing the original attachment.
        if (!is_file($target . '.source.json')) {
            $source_meta = wp_json_encode(array(
                'source_url' => esc_url_raw($url),
                'root_url'   => esc_url_raw($root_url),
                'source_mtime' => $mtime,
                'source_size'  => $size,
            ));
            if ($source_meta) { delonixpe_atomic_write($target . '.source.json', $source_meta); }
        }

        $rel = str_replace(WP_CONTENT_DIR, '', $target);
        $mirrored = content_url(str_replace(DIRECTORY_SEPARATOR, '/', $rel));
        delonixpe_atomic_write($manifest_file, wp_json_encode(array(
            'mtime' => $mtime, 'size' => $size, 'sig' => $signature, 'at' => time(),
            'rel' => ltrim(substr($target, strlen($this->store->assets_dir())), '/'), 'url' => $mirrored,
        )));
        return $mirrored;
    }

    /** Everything besides the source file that changes the mirrored output. */
    private function mirror_signature($ext) {
        // The minifier revision rebuilds mirrored copies whose source did not change
        // (2: kept the descendant space before ":is()/:not()/::before";
        // 3: zero lengths keep their unit, font-display auto/block become swap;
        // 5: ignore url( inside CSS strings, attribute selectors and comments;
        // 6: normalize and mirror same-origin absolute/root-relative url() assets).
        $parts = array(defined('DELONIXPE_VERSION') ? DELONIXPE_VERSION : '', $ext, 'min6');
        if ('css' === $ext) {
            foreach (array('asset_minify_css', 'font_display_swap', 'image_delivery') as $key) {
                $parts[] = (int) DELONIXPE_Settings::get($key);
            }
            // Add-ons that change mirrored CSS (see rewrite_css_urls) add their switches.
            $parts = (array) apply_filters('delonixpe_mirror_signature', $parts, $ext);
        } elseif ('js' === $ext) {
            $parts[] = (int) DELONIXPE_Settings::get('asset_minify_js');
        }
        return implode('|', $parts);
    }

    /**
     * Single-pass CSS tokenizer for url() functions: consumes comments and
     * quoted strings verbatim so substrings like [style*="url("] or
     * content:"url(x)" are never rewritten as relative URLs.
     */
    const CSS_URL_PATTERN = '~(?:/\*.*?\*/|"(?:\\\\.|[^"\\\\\r\n])*"|\'(?:\\\\.|[^\'\\\\\r\n])*\'|(?<![a-zA-Z0-9_-])url\(\s*(?:"((?:\\\\.|[^"\\\\\r\n])*)"|\'((?:\\\\.|[^\'\\\\\r\n])*)\'|([^\s"\'(){};]+))\s*\))~is';

    private $last_written_file = '';

    /** File behind the URL the last write_content_css() call returned. */
    public function last_written_file() { return $this->last_written_file; }

    public function write_content_css( $css ) {
        $css = (string) $css;
        $this->last_written_file = '';
        if ( $css === '' ) { return false; }
        $this->store->ensure_dirs();
        $css = $this->mirror_css_asset_urls( $css );
        $key = hash( 'sha256', $css );
        $dir = $this->store->assets_dir() . '/used';
        $target = $dir . '/' . $key . '.css';
        if ( ! is_file( $target ) ) {
            if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) { return false; }
            if ( ! delonixpe_atomic_write( $target, $css ) ) { return false; }
        }
        if ( function_exists( 'delonixpe_queue_precompress' ) ) {
            delonixpe_queue_precompress( $target );
        }
        $this->last_written_file = $target;
        $rel = str_replace( WP_CONTENT_DIR, '', $target );
        return content_url( str_replace( DIRECTORY_SEPARATOR, '/', $rel ) );
    }

    /**
     * CSS read back from a page has absolute URLs and used to
     * be stored verbatim, so its @font-face and background assets kept pointing at
     * the theme instead of Local Edge. Those files then missed the immutable
     * far-future headers, and a font preload aimed at the mirrored copy went unused
     * while the browser fetched the unmirrored one -- the same bytes twice.
     */
    public function mirror_css_asset_urls( $css ) {
        if ( ! DELONIXPE_Settings::get( 'asset_edge' ) ) { return $css; }
        $rewritten = preg_replace_callback( self::CSS_URL_PATTERN, function ( $m ) {
            if ( ! isset( $m[1] ) && ! isset( $m[2] ) && ! isset( $m[3] ) ) { return $m[0]; }
            $raw = isset( $m[3] ) && '' !== $m[3] ? $m[3] : ( isset( $m[2] ) && '' !== $m[2] ? $m[2] : ( isset( $m[1] ) ? $m[1] : '' ) );
            $raw = html_entity_decode( trim( $raw ), ENT_QUOTES | ENT_HTML5 );
            if ( $raw === '' || preg_match( '#^(data:|\#|var\()#i', $raw ) ) { return $m[0]; }
            $resolved = $this->normalize_css_url( $raw );
            if ( '' === $resolved || ! preg_match( '/\.(woff2?|ttf|otf|eot|png|jpe?g|gif|webp|avif|svg)(\?.*)?$/i', $resolved ) ) { return $m[0]; }
            if ( ! delonixpe_same_origin_url( $resolved ) ) { return $m[0]; }
            $mirrored = $this->mirror_url( $resolved, 'asset' );
            return $mirrored === $raw ? $m[0] : 'url("' . esc_url_raw( $mirrored ) . '")';
        }, $css );
        return is_string( $rewritten ) && '' !== $rewritten ? $rewritten : $css;
    }

    /** Resolve an absolute, scheme-relative, or root-relative URL and collapse dot segments. */
    private function normalize_css_url( $raw ) {
        if ( 0 === strpos( $raw, '//' ) ) {
            $raw = ( is_ssl() ? 'https:' : 'http:' ) . $raw;
        } elseif ( 0 === strpos( $raw, '/' ) ) {
            $raw = home_url( $raw );
        } elseif ( ! preg_match( '#^https?://#i', $raw ) ) {
            return '';
        }
        return $this->resolve_relative_url( '', $raw );
    }

    private function rewrite_css_urls($css, $source_url) {
        $clean_source = preg_replace('/[?#].*$/', '', (string) $source_url);
        $base = trailingslashit(dirname($clean_source));
        // Add-ons may rewrite the stylesheet before its URLs are rebased (for
        // example to add image-set() backgrounds); $this resolves relative URLs.
        $css = (string) apply_filters('delonixpe_mirror_css', $css, $base, $this);
        $imports_rebased = preg_replace_callback('/@import\s+(?:url\()?([\"\']?)([^\"\')\s;]+)\1\)?/i', function($m) use ($base) {
            $raw = trim($m[2]);
            if ($raw === '' || preg_match('#^(data:|https?:|//|/|\#|var\()#i', $raw)) { return $m[0]; }
            $resolved = $this->resolve_relative_url($base, $raw);
            return '@import url("' . esc_url_raw($resolved) . '")';
        }, $css);
        if (!is_string($imports_rebased)) { return false; }
        $urls_rebased = preg_replace_callback(self::CSS_URL_PATTERN, function($m) use ($base) {
            if (!isset($m[1]) && !isset($m[2]) && !isset($m[3])) { return $m[0]; }
            $raw = isset($m[3]) && '' !== $m[3] ? $m[3] : (isset($m[2]) && '' !== $m[2] ? $m[2] : (isset($m[1]) ? $m[1] : ''));
            $raw = html_entity_decode(trim($raw), ENT_QUOTES | ENT_HTML5);
            if ($raw === '' || preg_match('#^(data:|\#|var\()#i', $raw)) { return $m[0]; }
            if (preg_match('#^(https?:|//|/)#i', $raw)) {
                $resolved = $this->normalize_css_url($raw);
                if ('' === $resolved || !delonixpe_same_origin_url($resolved)) { return $m[0]; }
            } else {
                $resolved = $this->resolve_relative_url($base, $raw);
            }
            if (preg_match('/\.(woff2?|ttf|otf|eot|png|jpe?g|gif|webp|avif|svg)(\?.*)?$/i', $resolved) && delonixpe_same_origin_url($resolved)) {
                $resolved = $this->mirror_url($resolved, 'asset');
            }
            return 'url("' . esc_url_raw($resolved) . '")';
        }, $imports_rebased);
        return is_string($urls_rebased) ? $urls_rebased : false;
    }

    public function resolve_relative_url($base, $rel) {
        $parts = wp_parse_url($base . $rel);
        if (!$parts) { return $base . $rel; }
        $path = isset($parts['path']) ? $parts['path'] : '/';
        $segments = array();
        foreach (explode('/', $path) as $seg) {
            if ($seg === '' || $seg === '.') { continue; }
            if ($seg === '..') { array_pop($segments); } else { $segments[] = $seg; }
        }
        $home = wp_parse_url(home_url('/'));
        $scheme = isset($parts['scheme']) ? $parts['scheme'] : delonixpe_array_get($home, 'scheme', 'https');
        $host = isset($parts['host']) ? $parts['host'] : delonixpe_array_get($home, 'host', '');
        $port = isset($parts['port']) ? ':' . (int) $parts['port'] : '';
        $query = (isset($parts['query']) && $parts['query'] !== '') ? '?' . $parts['query'] : '';
        $fragment = (isset($parts['fragment']) && $parts['fragment'] !== '') ? '#' . $parts['fragment'] : '';
        return $scheme . '://' . $host . $port . '/' . implode('/', $segments) . $query . $fragment;
    }

    private function minify_css($css) {
        return function_exists('delonixpe_minify_css') ? delonixpe_minify_css($css) : trim((string) $css);
    }
}
