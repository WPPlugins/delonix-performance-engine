<?php
if (!defined('ABSPATH')) { exit; }
// phpcs:disable WordPress.WP.AlternativeFunctions -- cache and image files under wp-content are written directly for atomic renames and locking.

class DELONIXPE_Images {
    const AJAX_NONCE = 'delonixpe_image_optimizer';

    public function boot() {
        add_filter('wp_generate_attachment_metadata', array($this, 'generate_variants'), 20, 2);
        add_filter('wp_get_attachment_image_attributes', array($this, 'attachment_attributes'), 20, 3);
        add_action('delonixpe_optimize_media_batch', array($this, 'run_existing_batch'));
        add_action('delete_attachment', array($this, 'attachment_deleted'), 10, 1);
        add_action('wp_ajax_delonixpe_image_queue', array($this, 'ajax_queue'));
        add_action('wp_ajax_delonixpe_image_optimize', array($this, 'ajax_optimize'));
    }

    /** The image service; an add-on may supply a subclass. */
    public static function instance() {
        $class = function_exists('apply_filters') ? (string) apply_filters('delonixpe_images_class', __CLASS__) : __CLASS__;
        return is_subclass_of($class, __CLASS__) ? new $class() : new self();
    }

    /** Local source file for an image URL, following Local Edge source chains. */
    protected static function source_file($url) {
        $url = esc_url_raw((string) $url);
        if (!$url || !delonixpe_same_origin_url($url)) { return ''; }
        $origin = function_exists('delonixpe_asset_origin_url') ? delonixpe_asset_origin_url($url) : $url;
        $file = delonixpe_url_to_local_path($origin);
        return ($file && is_file($file)) ? (string) $file : '';
    }

    /** The page that is asking, so its cached copy can be refreshed once the image is done. */
    private static function requester() {
        if (!function_exists('delonixpe_current_url_path') || (function_exists('wp_doing_cron') && wp_doing_cron())) { return array('', ''); }
        $device = delonixpe_current_device_bucket();
        return array(delonixpe_current_url_path(), in_array($device, array('desktop','tablet','mobile'), true) ? $device : 'desktop');
    }

    /**
     * Queue an image whose variant a render did not find. Rendering never
     * encodes; the shared background queue does, once per file, no matter how
     * many visitors, pages or devices asked for it in the meantime.
     */
    public static function schedule_conversion($url, $max_width = 0) {
        if (!DELONIXPE_Settings::get('image_delivery', 1)) { return false; }
        if (function_exists('is_admin') && is_admin()) { return false; }
        // A plain render shows the unoptimised page on purpose; every image on it
        // would count as a miss.
        if (delonixpe_is_plain_render()) { return false; }
        $file = self::source_file($url);
        if (!$file) { return false; }
        $max_width = max(0, (int) $max_width);
        // Already done for this exact file: never queued again.
        if (self::conversion_settled($file) && ($max_width <= 0 || self::ladder_settled($file, $max_width))) { return false; }
        list($path, $device) = self::requester();
        return DELONIXPE_Image_Queue::enqueue($file, $max_width, $path, $device);
    }

    /**
     * One queued job: full-size variants for every enabled format, then the width
     * ladder when one was asked for. Runs only inside the queue runner, which
     * already holds the runner lock and this file's lock.
     *
     * @return bool True when a new variant was written.
     */
    public function process_job($job) {
        $file = (string) delonixpe_array_get($job, 'file', '');
        if ($file === '' || !is_file($file)) { return false; }
        $this->in_runner = true;
        try {
            $changed = false;
            $result = $this->convert_file($file, true);
            foreach ((array) $result as $entry) {
                if (is_array($entry) && !empty($entry['generated'])) { $changed = true; }
            }
            $max_width = (int) delonixpe_array_get($job, 'max_width', 0);
            if ($max_width > 0 && $this->generate_widths_for_file($file, $max_width)) { $changed = true; }
            return $changed;
        } finally {
            $this->in_runner = false;
            $this->release_decoded_source();
        }
    }

    /** Set while process_job() runs: encodes happen here and are never deferred again. */
    protected $in_runner = false;

    protected static function responsive_widths($natural_width, $max_width = 0) {
        $natural_width = max(1, (int) $natural_width);
        $max_width = $max_width > 0 ? min($natural_width, max(160, (int) $max_width)) : $natural_width;
        $base = array(128, 160, 192, 240, 288, 320, 360, 384, 420, 480, 560, 640, 720, 768, 840, 960, 1024, 1280, 1440, 1600, 1920, 2048);
        $widths = array();
        foreach ($base as $width) {
            if ($width < $natural_width && $width <= $max_width) { $widths[] = $width; }
        }
        if ($max_width < $natural_width && $max_width >= 160) { $widths[] = $max_width; }
        $widths = array_values(array_unique(array_map('intval', $widths)));
        sort($widths, SORT_NUMERIC);
        return $widths;
    }

    /**
     * Lighthouse's image-delivery insight re-encodes every image at a fixed
     * budget of one sixth of a byte per intrinsic pixel and reports the
     * difference as "increasing the image compression factor could improve this
     * image's download size", once that difference reaches 4 KiB. Encoding to
     * that budget is therefore what actually silences the audit; "smaller than
     * the source file" does not, because a 300 KB PNG passes it at 90 KB.
     */
    public static function byte_budget($width, $height) {
        $pixels = max(1, (int) $width * (int) $height);
        return (int) floor($pixels / 6) + 4096;
    }

    /**
     * Quality steps tried, in order, when the first encode lands over budget.
     * Bounded so a stubborn image cannot turn one upload into a dozen
     * encodes, and floored at 40 so chasing the budget can never render an
     * image unusable.
     */
    /**
     * A variant already on disk is only fresh if it still fits the budget. Checking
     * the budget solely at encode time meant every file written by an older, laxer
     * rule stayed forever: the audit and the reuse check are the same question, so
     * this is that question rather than a separate sweep.
     *
     * An image that already bottomed out the quality ladder is accepted as-is --
     * re-encoding it on every request would never produce a smaller file.
     */
    private static function within_budget( $file, $width, $height, $meta ) {
        if ( (int) delonixpe_array_get( $meta, 'encoded', 100 ) <= 40 ) { return true; }
        $bytes = (int) delonixpe_bytes( $file );
        return $bytes > 0 && $bytes <= self::byte_budget( $width, $height );
    }

    public static function quality_ladder($quality) {
        $steps = array();
        foreach (array(0, 12, 24) as $drop) {
            $step = max(40, (int) $quality - $drop);
            if (!in_array($step, $steps, true)) { $steps[] = $step; }
        }
        // within_budget() treats encoded<=40 as "already bottomed out". The ladder
        // must actually reach that floor or a stubborn image regenerates forever.
        if (!in_array(40, $steps, true)) { $steps[] = 40; }
        return $steps;
    }

    /**
     * Generated variants used to live next to their source file, which meant
     * automatic generation had to be refused for anything outside the uploads
     * directory: writing into a theme is not ours to do, the files vanish on the
     * next theme update, and plenty of hosts mount those directories read-only.
     * Keeping every variant in the plugin's own cache directory removes that
     * constraint, so a theme or plugin asset can be converted and resized like
     * any Media Library image while nothing is ever written outside our cache.
     */
    /**
     * Deliberately a sibling of the asset mirror, not a child of it. Mirrored assets
     * are disposable and every plugin upgrade calls purge_assets() on them; image
     * variants are minutes of encoding derived from files that did not change,
     * so putting them under assets/ meant each upgrade threw away the whole library
     * and the site restarted from unoptimised originals.
     */
    const VARIANT_DIR = '/cache/delonix-performance/variants/';

    /**
     * Ledger: one small file per source image, kept beside its variants, that
     * records what was already done for this exact file (mtime + size). Every
     * queue checks it first, so an image is optimized once and never comes back
     * -- not when its variant turned out larger than the source, not when the
     * encoder is missing, not when a setting changes. It is forgotten only when
     * the source file changes, the variant storage is cleared, or the image is
     * deleted from the Media Library (which removes the ledger with the variants).
     *
     * Format statuses: ok | not-smaller | unsupported | failed.
     */
    private static $ledger_memo = array();

    private static function ledger_path( $file, $create = false ) {
        return self::variant_storage_path( $file, '.delonixpe.done.json', $create );
    }

    private static function ledger_signature( $file ) {
        return (int) delonixpe_mtime( $file ) . '|' . (int) delonixpe_bytes( $file );
    }

    /** The ledger for the file as it is now, or an empty one if it changed. */
    public static function ledger( $file ) {
        $file = (string) $file;
        if ( isset( self::$ledger_memo[ $file ] ) ) { return self::$ledger_memo[ $file ]; }
        $empty = array( 'sig' => self::ledger_signature( $file ), 'formats' => array(), 'widths' => array() );
        $path = self::ledger_path( $file );
        $ledger = ( $path && is_file( $path ) ) ? json_decode( (string) delonixpe_read( $path ), true ) : null;
        if ( ! is_array( $ledger ) || (string) delonixpe_array_get( $ledger, 'sig', '' ) !== $empty['sig'] ) {
            $ledger = $empty;
        }
        $ledger['formats'] = (array) delonixpe_array_get( $ledger, 'formats', array() );
        $ledger['widths'] = (array) delonixpe_array_get( $ledger, 'widths', array() );
        if ( count( self::$ledger_memo ) > 500 ) { self::$ledger_memo = array(); }
        return self::$ledger_memo[ $file ] = $ledger;
    }

    private static function ledger_save( $file, $ledger ) {
        $path = self::ledger_path( $file, true );
        if ( ! $path ) { return; }
        $ledger['sig'] = self::ledger_signature( $file );
        $ledger['at'] = time();
        delonixpe_atomic_write( $path, wp_json_encode( $ledger ) );
        self::$ledger_memo[ (string) $file ] = $ledger;
    }

    public static function ledger_record_format( $file, $format, $status ) {
        $ledger = self::ledger( $file );
        $ledger['formats'][ $format ] = $status;
        self::ledger_save( $file, $ledger );
    }

    public static function ledger_record_width( $file, $format, $width ) {
        $ledger = self::ledger( $file );
        $done = isset( $ledger['widths'][ $format ] ) ? array_map( 'intval', (array) $ledger['widths'][ $format ] ) : array();
        $done[] = (int) $width;
        $ledger['widths'][ $format ] = array_values( array_unique( $done ) );
        self::ledger_save( $file, $ledger );
    }

    /** Formats switched on in settings. */
    public static function enabled_formats() {
        $formats = DELONIXPE_Settings::get( 'generate_webp' ) ? array( 'webp' ) : array();
        // Add-ons may add formats; the most compatible format stays first.
        $formats = function_exists( 'apply_filters' ) ? (array) apply_filters( 'delonixpe_variant_formats', $formats ) : $formats;
        return array_values( array_unique( array_filter( array_map( 'sanitize_key', $formats ) ) ) );
    }

    /** Has every enabled format been tried for this exact file? */
    public static function conversion_settled( $file ) {
        // Full-size conversion only applies to JPEG and PNG. An already-WebP
        // source (theme image caches) has nothing to settle here, and treating it
        // as unsettled re-queued it as a no-op job on every render.
        if ( ! preg_match( '/\.(?:jpe?g|png)$/i', (string) $file ) ) { return true; }
        $ledger = self::ledger( $file );
        foreach ( self::enabled_formats() as $format ) {
            if ( empty( $ledger['formats'][ $format ] ) ) { return false; }
        }
        return true;
    }

    /** Has the width ladder up to $max_width been tried for every enabled format? */
    public static function ladder_settled( $file, $max_width ) {
        $size = delonixpe_image_size( $file );
        if ( ! $size ) { return true; }
        $wanted = self::responsive_widths( (int) $size[0], (int) $max_width );
        if ( ! $wanted ) { return true; }
        $ledger = self::ledger( $file );
        foreach ( self::enabled_formats() as $format ) {
            $done = isset( $ledger['widths'][ $format ] ) ? array_map( 'intval', (array) $ledger['widths'][ $format ] ) : array();
            if ( array_diff( $wanted, $done ) ) { return false; }
        }
        return true;
    }

    /** Generation stamp stored on attachments; bumped when variant storage is cleared. */
    public static function storage_generation() {
        return (string) get_option( 'delonixpe_variant_generation', '1' );
    }

    public static function mark_attachment_optimized( $attachment_id ) {
        if ( (int) $attachment_id > 0 && function_exists( 'update_post_meta' ) ) {
            update_post_meta( (int) $attachment_id, '_delonixpe_optimized', self::storage_generation() );
        }
    }

    /**
     * Removing an image from the Media Library removes everything this plugin
     * derived from it: variants, width ladders, metadata and the ledger.
     */
    public function attachment_deleted( $attachment_id ) {
        $file = function_exists( 'get_attached_file' ) ? get_attached_file( $attachment_id ) : '';
        if ( ! $file ) { return; }
        $files = array( $file );
        $meta = function_exists( 'wp_get_attachment_metadata' ) ? wp_get_attachment_metadata( $attachment_id ) : array();
        foreach ( (array) delonixpe_array_get( $meta, 'sizes', array() ) as $size ) {
            if ( ! empty( $size['file'] ) ) { $files[] = dirname( $file ) . '/' . $size['file']; }
        }
        if ( ! empty( $meta['original_image'] ) ) { $files[] = dirname( $file ) . '/' . $meta['original_image']; }
        foreach ( array_unique( $files ) as $source ) { self::delete_derivatives( $source ); }
    }

    public static function delete_derivatives( $source ) {
        $probe = self::variant_storage_path( $source, '.delonixpe.probe', false );
        $patterns = array();
        $patterns[] = (string) $source . '.delonixpe*';
        if ( $probe ) { $patterns[] = substr( $probe, 0, -strlen( '.delonixpe.probe' ) ) . '.delonixpe*'; }
        foreach ( $patterns as $pattern ) {
            foreach ( glob( $pattern ) ?: array() as $derived ) {
                if ( is_file( $derived ) ) { delonixpe_unlink( $derived ); }
            }
        }
        unset( self::$ledger_memo[ (string) $source ] );
        self::$variant_path_memo = array();
    }

    /** Per-request memo of existing_variant_path() to avoid repeating disk stat() calls across duplicate images. */
    private static $variant_path_memo = array();

    /**
     * Variants written before they moved into the plugin cache still sit beside
     * their source file. Reads have to keep finding those: relocating the write
     * path alone invalidated every variant a live site had already generated, so
     * the upgrade served unoptimised originals until a background pass caught up.
     * Writes always go to the new location; only lookups fall back.
     */
    private static function existing_variant_path( $file, $suffix ) {
        $memo_key = (string) $file . '|' . (string) $suffix;
        if ( isset( self::$variant_path_memo[ $memo_key ] ) ) {
            return self::$variant_path_memo[ $memo_key ];
        }
        if ( count( self::$variant_path_memo ) > 4000 ) { self::$variant_path_memo = array(); }
        // A lookup must not create directories: this runs for every image candidate
        // on every render, and a miss used to leave an empty directory tree behind.
        $current = self::variant_storage_path( $file, $suffix, false );
        if ( $current && is_file( $current ) ) { return self::$variant_path_memo[ $memo_key ] = $current; }

        // Legacy files were written by an encoder that flattened transparency, and
        // nothing on disk says which of them are affected. Serving them back is only
        // safe for a source that cannot carry alpha in the first place; for anything
        // that can, report a miss so the source is served intact and a correct
        // variant is regenerated in the background.
        if ( self::source_may_have_alpha( $file ) ) { return self::$variant_path_memo[ $memo_key ] = ''; }
        $legacy = (string) $file . $suffix;
        return self::$variant_path_memo[ $memo_key ] = ( is_file( $legacy ) ? $legacy : '' );
    }

    /**
     * Cheap, extension-level answer to "could this file be transparent". JPEG is the
     * only common source format that never can, and it is also the bulk of a photo
     * site's bytes, so this keeps the legacy fallback useful without risking a
     * flattened logo. Anything unknown is treated as possibly transparent.
     */
    /**
     * A silently flattened logo is worse than an unoptimised one, and the encoders
     * are where that happens: Imagick's thumbnail fill, a GD canvas that starts out
     * opaque, a build whose WebP delegate drops the alpha plane. Fixing the calls is
     * not a guarantee, so every generated variant is checked against its source and
     * discarded when transparency did not survive. Losing the size win is an
     * acceptable failure; shipping a broken image is not.
     *
     * Verification needs a decoder that reports the alpha channel. Without Imagick
     * there is nothing to check with, so the variant is accepted -- the same
     * behaviour as before, no worse.
     */
    private static function alpha_survived( $source, $variant ) {
        // JPEG has no alpha channel; decoding both files to check it was pure cost.
        if ( ! self::source_may_have_alpha( $source ) ) { return true; }
        if ( ! class_exists( 'Imagick' ) ) { return true; }
        try {
            $src = new Imagick( $source );
            $had = $src->getImageAlphaChannel();
            $src->clear();
            if ( ! $had ) { return true; }
            $out = new Imagick( $variant );
            $kept = $out->getImageAlphaChannel();
            $out->clear();
            return (bool) $kept;
        } catch ( Throwable $e ) {
            // An unreadable file is a separate failure; do not also fail it for alpha.
            return true;
        }
    }

    private static function source_may_have_alpha( $file ) {
        return ! preg_match( '/\.jpe?g$/i', (string) $file );
    }

    public static function variant_storage_path( $file, $suffix, $create = true ) {
        $source = function_exists( 'wp_normalize_path' ) ? wp_normalize_path( (string) $file ) : str_replace( '\\', '/', (string) $file );
        $root   = rtrim( function_exists( 'wp_normalize_path' ) ? wp_normalize_path( WP_CONTENT_DIR ) : WP_CONTENT_DIR, '/' ) . '/';

        // A variant of a variant would nest forever and can never be wanted.
        if ( false !== strpos( $source, self::VARIANT_DIR ) ) { return ''; }

        // The source path is mirrored under the variant root rather than hashed,
        // so a rendered variant URL maps straight back to the file it came from
        // (DELONIXPE_RUM::canonical_image_url depends on that) and the cache stays
        // readable on disk. Anything outside wp-content keeps its basename behind
        // a digest of the full path so two same-named files cannot collide.
        if ( 0 === strpos( $source, $root ) ) {
            $relative = substr( $source, strlen( $root ) );
        } else {
            $relative = 'external/' . substr( hash( 'sha256', $source ), 0, 16 ) . '/' . basename( $source );
        }

        $target = rtrim( $root, '/' ) . self::VARIANT_DIR . $relative . $suffix;
        $dir    = dirname( $target );
        if ( $create && ! is_dir( $dir ) ) {
            wp_mkdir_p( $dir );
        }
        return $target;
    }

    private function resized_target($file, $format, $width) {
        return self::variant_storage_path( $file, '.delonixpe-' . (int) $width . '.' . $format );
    }

    /** Set when the last encode was queued as a background job instead of running. */
    protected $last_deferred = false;

    /** Short reason the last encode failed, captured from encoder warnings instead of the PHP log. */
    private $last_reason = '';

    /**
     * What this server can actually encode, asked once a day. Without it, a host
     * whose Imagick has no WebP delegate threw an exception for every image on
     * every attempt and the error log filled up.
     *
     * @return array{imagick: array, gd: array}
     */
    private static $caps = null;

    public static function capabilities() {
        if (null !== self::$caps) { return self::$caps; }
        $cached = function_exists('get_transient') ? get_transient('delonixpe_image_caps') : false;
        if (is_array($cached) && isset($cached['imagick'], $cached['gd'])) {
            $caps = $cached;
        } else {
            $caps = array('imagick' => array('webp' => false, 'read' => false), 'gd' => array(
                'webp' => function_exists('imagewebp'),
                'jpeg' => function_exists('imagecreatefromjpeg'), 'png' => function_exists('imagecreatefrompng'),
            ));
            if (class_exists('Imagick')) {
                try {
                    $caps['imagick']['webp'] = (bool) Imagick::queryFormats('WEBP');
                    $caps['imagick']['read'] = (bool) Imagick::queryFormats('JPEG');
                } catch (Throwable $e) {
                    // Leave Imagick marked as unable; GD is still tried.
                }
            }
            if (function_exists('set_transient')) { set_transient('delonixpe_image_caps', $caps, DAY_IN_SECONDS); }
        }
        // An add-on that encodes other formats reports what it can do here.
        return self::$caps = function_exists('apply_filters') ? (array) apply_filters('delonixpe_image_capabilities', $caps) : $caps;
    }

    private static function imagick_can($format) {
        $caps = self::capabilities();
        return !empty($caps['imagick'][$format]) && !empty($caps['imagick']['read']);
    }

    private static function gd_can($format, $mime) {
        $caps = self::capabilities();
        if (empty($caps['gd'][$format])) { return false; }
        if ('image/jpeg' === $mime) { return !empty($caps['gd']['jpeg']); }
        if ('image/png' === $mime) { return !empty($caps['gd']['png']); }
        return function_exists('imagecreatefrom' . substr((string) $mime, 6));
    }

    public static function can_encode($format) {
        $caps = self::capabilities();
        return self::imagick_can($format) || !empty($caps['gd'][$format]);
    }

    /**
     * Imagick runs outside PHP's memory_limit and on every core. Left
     * unbounded, one large image could take the server's CPU and memory with it.
     */
    private static function limit_imagick() {
        static $done = false;
        if ($done || !class_exists('Imagick')) { return; }
        $done = true;
        $limits = array(
            'RESOURCETYPE_THREAD' => 1,
            'RESOURCETYPE_MEMORY' => 256 * 1024 * 1024,
            'RESOURCETYPE_MAP'    => 512 * 1024 * 1024,
            'RESOURCETYPE_TIME'   => 60,
        );
        foreach ($limits as $constant => $value) {
            if (defined('Imagick::' . $constant)) {
                try { Imagick::setResourceLimit(constant('Imagick::' . $constant), $value); } catch (Throwable $e) {}
            }
        }
    }

    /**
     * GD decodes the whole image into PHP memory, and running out there is a
     * fatal error no try/catch can stop. Refuse before decoding.
     */
    private static function gd_fits($width, $height, $out_width, $out_height) {
        $limit = ini_get('memory_limit');
        if ($limit === false || $limit === '' || (int) $limit < 0) { return true; }
        $bytes = function_exists('wp_convert_hr_to_bytes') ? wp_convert_hr_to_bytes($limit) : (int) $limit;
        if ($bytes <= 0) { return true; }
        $need = (int) ((($width * $height) + ($out_width * $out_height)) * 5 * 1.3);
        return ($bytes - memory_get_usage(true)) > $need;
    }

    /** Run an encoder with its warnings captured as a reason instead of logged. */
    private function quietly($callback) {
        $this->last_reason = '';
        $reason = &$this->last_reason;
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- captures an image library's warning as the reason shown in the optimization report; restored right after.
        set_error_handler(static function ($errno, $message) use (&$reason) {
            if ($reason === '') { $reason = substr(trim((string) $message), 0, 160); }
            return true;
        });
        try {
            return $callback();
        } catch (Throwable $e) {
            if ($this->last_reason === '') { $this->last_reason = substr($e->getMessage(), 0, 160); }
            return false;
        } finally {
            restore_error_handler();
        }
    }

    /**
     * The decoded source, kept for one job: a width ladder resizes the same
     * source many times, and decoding it again for every rung and format was most
     * of the cost. Callers get a clone and may modify it freely.
     */
    private $decoded = array('key' => '', 'image' => null);

    private function decoded_source($file) {
        $key = $file . '|' . (int) delonixpe_mtime($file);
        if ($this->decoded['key'] !== $key || !$this->decoded['image']) {
            $this->release_decoded_source();
            self::limit_imagick();
            $image = new Imagick($file);
            $image->setIteratorIndex(0);
            if (method_exists($image, 'autoOrient')) { $image->autoOrient(); }
            $this->decoded = array('key' => $key, 'image' => $image);
        }
        return clone $this->decoded['image'];
    }

    private function release_decoded_source() {
        if ($this->decoded['image'] instanceof Imagick) { $this->decoded['image']->clear(); }
        $this->decoded = array('key' => '', 'image' => null);
    }

    /** Per-encode scratch file, unique so two processes can never write the same one. */
    private static function scratch_path($target) {
        return $target . '.try-' . substr(md5(uniqid('', true)), 0, 10);
    }

    // --- Encoder steps a subclass may extend -----------------------------------

    /** Quality steps tried for a format, best first. */
    protected function ladder_for($format, $quality) {
        return self::quality_ladder($quality);
    }

    /** Format-specific Imagick options. */
    protected function imagick_options($image, $format) {
        if ('webp' !== $format) { return; }
        $image->setOption('webp:method', '6');
        $image->setOption('webp:lossless', 'false');
    }

    /** Write a GD image in a format. */
    protected function gd_write($image, $target, $format, $quality) {
        return 'webp' === $format ? imagewebp($image, $target, $quality) : false;
    }

    /** Decode a source file with GD. */
    protected function gd_read($file, $mime) {
        if ('image/jpeg' === $mime) { return imagecreatefromjpeg($file); }
        if ('image/png' === $mime) { return imagecreatefrompng($file); }
        if ('image/webp' === $mime) { return imagecreatefromwebp($file); }
        return false;
    }

    /**
     * Why an encode should not run now: '' (run it), 'too-large', or 'deferred'
     * (queued for the background runner instead).
     */
    protected function encode_refusal($file, $format, $natural_width, $natural_height, $out_pixels, $width) {
        return '';
    }

    /** Give up on a file whose job kept dying, so it is never queued again. */
    public static function ledger_give_up($file, $max_width, $reason) {
        $ledger = self::ledger($file);
        foreach (self::enabled_formats() as $format) {
            if (empty($ledger['formats'][$format])) { $ledger['formats'][$format] = 'failed'; }
            $ledger['reasons'][$format] = (string) $reason;
            $size = delonixpe_image_size($file);
            if ($size && (int) $max_width > 0) {
                $done = isset($ledger['widths'][$format]) ? (array) $ledger['widths'][$format] : array();
                $ledger['widths'][$format] = array_values(array_unique(array_merge(array_map('intval', $done), self::responsive_widths((int) $size[0], (int) $max_width))));
            }
        }
        self::ledger_save($file, $ledger);
    }

    /**
     * Outcome counts across ledgers, for the Media screen. Bounded in time so a
     * very large library cannot stall the admin page; partial results say so.
     *
     * @return array{counts: array, reasons: array, complete: bool}
     */
    public static function ledger_summary($budget_seconds = 2) {
        $root = rtrim(WP_CONTENT_DIR, '/') . self::VARIANT_DIR;
        $out = array('counts' => array(), 'reasons' => array(), 'complete' => true);
        if (!is_dir($root)) { return $out; }
        $deadline = microtime(true) + $budget_seconds;
        $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
        foreach ($items as $item) {
            if (microtime(true) > $deadline) { $out['complete'] = false; break; }
            if (!$item->isFile() || '.done.json' !== substr($item->getFilename(), -10)) { continue; }
            $ledger = json_decode((string) delonixpe_read($item->getPathname()), true);
            if (!is_array($ledger)) { continue; }
            foreach ((array) delonixpe_array_get($ledger, 'formats', array()) as $format => $status) {
                $key = $format . ':' . $status;
                $out['counts'][$key] = (isset($out['counts'][$key]) ? $out['counts'][$key] : 0) + 1;
            }
            foreach ((array) delonixpe_array_get($ledger, 'reasons', array()) as $format => $reason) {
                if (count($out['reasons']) < 8 && !in_array($format . ': ' . $reason, $out['reasons'], true)) { $out['reasons'][] = $format . ': ' . $reason; }
            }
        }
        ksort($out['counts']);
        return $out;
    }

    /** Record why a format failed, once, where the Media screen can show it. */
    private function ledger_reason($file, $format) {
        if ($this->last_reason === '') { return; }
        $ledger = self::ledger($file);
        $ledger['reasons'][$format] = $this->last_reason;
        self::ledger_save($file, $ledger);
    }

    /**
     * One width rung, at most once per source file. Returns the variant path only
     * when it was newly written, so a batch that finds everything already done
     * reports "nothing changed" and does not invalidate the page again.
     */
    private function generate_resized_variant($file, $format, $width, $quality, $force = false) {
        if (!is_file($file) || $format === '') { return false; }
        $ledger = self::ledger($file);
        $done = isset($ledger['widths'][$format]) ? array_map('intval', (array) $ledger['widths'][$format]) : array();
        if (in_array((int) $width, $done, true)) { return false; }
        if (!self::can_encode($format)) { self::ledger_record_width($file, $format, (int) $width); return false; }
        $this->last_deferred = false;
        $result = $this->quietly(function () use ($file, $format, $width, $quality, $force) {
            return $this->encode_resized_variant($file, $format, $width, $quality, $force);
        });
        if (!$this->last_deferred) {
            self::ledger_record_width($file, $format, (int) $width);
            if (!$result) { $this->ledger_reason($file, $format); }
        }
        return $result;
    }

    private function encode_resized_variant($file, $format, $width, $quality, $force = false) {
        $size = delonixpe_image_size($file);
        if (!$size || empty($size[0]) || empty($size[1])) { return false; }
        $natural_width = (int) $size[0];
        $natural_height = (int) $size[1];
        $width = min($natural_width - 1, max(120, (int) $width));
        if ($width < 120 || $width >= $natural_width) { return false; }
        $height = max(1, (int) round($natural_height * ($width / $natural_width)));
        $quality = min(95, max(40, (int) $quality));
        $target = $this->resized_target($file, $format, $width);
        if (!$target) { return false; }
        $meta_file = $target . '.meta.json';
        $source_mtime = (int) delonixpe_mtime($file);
        if (is_file($target) && delonixpe_mtime($target) >= $source_mtime && is_file($meta_file)) {
            $meta = json_decode((string) delonixpe_read($meta_file), true);
            if (is_array($meta) && (int) delonixpe_array_get($meta,'quality',0) === $quality && '2' === (string) delonixpe_array_get($meta,'recipe','') && (int) delonixpe_array_get($meta,'width',0) === $width
                && self::within_budget($target, $width, $height, $meta)) {
                return $target;
            }
        }
        $refusal = $this->encode_refusal($file, $format, $natural_width, $natural_height, $width * $height, $width);
        if ('' !== $refusal) { $this->last_deferred = 'deferred' === $refusal; return false; }
        delonixpe_unlink($target); delonixpe_unlink($meta_file);
        $imagick_ok = self::imagick_can($format);

        $budget = self::byte_budget($width, $height);
        $written_quality = 0;
        // Each attempt writes to a scratch file and is promoted only once it is
        // known good, so a failed lower-quality pass cannot overwrite the usable
        // file an earlier pass already produced.
        $attempt_target = self::scratch_path($target);
        foreach ($this->ladder_for($format, $quality) as $try_quality) {
        $ok = false;
        if ($imagick_ok) {
            try {
                $img = $this->decoded_source($file);
                // thumbnailImage()'s fill flag pads the canvas out to the exact
                // box with the background colour, which is opaque white by
                // default: a transparent PNG mascot came back sitting on a white
                // card. The box is already computed from the source aspect ratio,
                // so there is nothing to pad and the flag only ever destroys alpha.
                $img->setBackgroundColor(new ImagickPixel('transparent'));
                $img->setImageBackgroundColor(new ImagickPixel('transparent'));
                $img->thumbnailImage($width, $height, true);
                $img->setImageFormat($format);
                $this->imagick_options($img, $format);
                $img->setImageCompressionQuality($try_quality);
                $img->stripImage();
                $ok = $img->writeImage($attempt_target);
                $img->clear();
            } catch (Throwable $e) {
                $ok = false;
                $imagick_ok = false;
                if ($this->last_reason === '') { $this->last_reason = substr($e->getMessage(), 0, 160); }
            }
            if ($ok && is_file($attempt_target) && !self::alpha_survived($file, $attempt_target)) {
                delonixpe_unlink($attempt_target);
                $ok = false;
            }
        }
        if (!$ok) {
            $mime = isset($size['mime']) ? $size['mime'] : '';
            if (!self::gd_can($format, $mime) || !self::gd_fits($natural_width, $natural_height, $width, $height)) { break; }
            $src = $this->gd_read($file, $mime);
            if ($src && 'image/png' === $mime && function_exists('imagepalettetotruecolor')) { imagepalettetotruecolor($src); }
            if ($src && function_exists('imagecreatetruecolor')) {
                $dst = imagecreatetruecolor($width, $height);
                // A fresh truecolor canvas is opaque black. Any source can carry
                // alpha -- WebP as much as PNG -- so clear it for all of
                // them rather than for PNG alone.
                imagealphablending($dst, false); imagesavealpha($dst, true);
                $transparent = imagecolorallocatealpha($dst, 0, 0, 0, 127); imagefilledrectangle($dst, 0, 0, $width, $height, $transparent);
                imagecopyresampled($dst, $src, 0, 0, 0, 0, $width, $height, $natural_width, $natural_height);
                $ok = $this->gd_write($dst, $attempt_target, $format, $try_quality);
                imagedestroy($dst); imagedestroy($src);
            }
            if ($ok && is_file($attempt_target) && !self::alpha_survived($file, $attempt_target)) {
                delonixpe_unlink($attempt_target);
                $ok = false;
            }
        }
        $bytes = ($ok && is_file($attempt_target)) ? (int) delonixpe_bytes($attempt_target) : 0;
        if ($bytes <= 0) { delonixpe_unlink($attempt_target); continue; }
        if (!delonixpe_rename($attempt_target, $target)) { delonixpe_unlink($attempt_target); continue; }
        $written_quality = $try_quality;
        if ($bytes <= $budget) { break; }
        }
        delonixpe_unlink($attempt_target);
        if (!$written_quality || !is_file($target) || (int) delonixpe_bytes($target) <= 0) { delonixpe_unlink($target); return false; }
        $payload = wp_json_encode(array('quality'=>$quality,'encoded'=>$written_quality,'recipe'=>'2','width'=>$width));
        if ($payload) { delonixpe_atomic_write($meta_file, $payload); }
        return $target;
    }

    private function generate_widths_for_file($file, $max_width) {
        if (!$file || !is_file($file)) { return false; }
        $size = delonixpe_image_size($file);
        if (!$size || empty($size[0])) { return false; }
        $quality = (int) DELONIXPE_Settings::get('image_quality', 82);
        $formats = self::enabled_formats();
        $changed = false;
        foreach ($this->responsive_widths((int)$size[0], (int)$max_width) as $width) {
            foreach ($formats as $format) {
                if ($this->generate_resized_variant($file, $format, $width, $quality)) { $changed = true; }
            }
        }
        return $changed;
    }

    private function resized_variant_url($url, $format, $width) {
        $file = delonixpe_url_to_local_path($url);
        if (!$file) { return false; }
        $target = self::existing_variant_path($file, '.delonixpe-' . (int) $width . '.' . $format);
        if ('' === $target) { return false; }
        $content_root = realpath(WP_CONTENT_DIR);
        $target_real = realpath($target);
        if (!$content_root || !$target_real) { return false; }
        $content_root = trailingslashit(wp_normalize_path($content_root));
        $target_real = wp_normalize_path($target_real);
        if (0 !== strpos($target_real, $content_root)) { return false; }
        return content_url(ltrim(str_replace('\\','/',substr($target_real, strlen($content_root))),'/'));
    }

    /**
     * attachment_url_to_postid() is an uncached postmeta query, run here up to
     * twice per image on every render. Answers are kept for the request and, when
     * a persistent object cache exists, for an hour across requests.
     */
    private function attachment_id_from_url($url) {
        if (!function_exists('attachment_url_to_postid')) { return 0; }
        static $memo = array();
        $clean = preg_replace('/[?#].*$/', '', (string) $url);
        if (isset($memo[$clean])) { return $memo[$clean]; }
        $cache_key = 'att_' . md5($clean);
        $cached = function_exists('wp_cache_get') ? wp_cache_get($cache_key, 'delonixpe') : false;
        if (false !== $cached) { return $memo[$clean] = (int) $cached; }
        $id = (int) attachment_url_to_postid($clean);
        if ($id <= 0) {
            $original = preg_replace('/-\d+x\d+(?=\.(?:jpe?g|png|webp|avif)$)/i', '', $clean);
            $id = $original !== $clean ? (int) attachment_url_to_postid($original) : 0;
        }
        if (function_exists('wp_cache_set')) { wp_cache_set($cache_key, $id, 'delonixpe', HOUR_IN_SECONDS); }
        if (count($memo) > 1000) { $memo = array(); }
        return $memo[$clean] = $id;
    }

    public static function eligible_count() {
        global $wpdb;
        return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(ID) FROM %i WHERE post_type='attachment' AND post_mime_type IN ('image/jpeg','image/png')", $wpdb->posts ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom plugin table.
    }

    public static function schedule_existing_batch() {
        update_option('delonixpe_media_cursor', 0, false);
        if (!wp_next_scheduled('delonixpe_optimize_media_batch')) { wp_schedule_single_event(time() + 5, 'delonixpe_optimize_media_batch'); }
    }

    public function run_existing_batch() {
        global $wpdb;
        $cursor = (int) get_option('delonixpe_media_cursor', 0);
        $ids = $wpdb->get_col($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom plugin table.
            "SELECT p.ID FROM %i p WHERE p.post_type='attachment' AND p.post_mime_type IN ('image/jpeg','image/png') AND p.ID > %d
             AND NOT EXISTS (SELECT 1 FROM %i m WHERE m.post_id=p.ID AND m.meta_key='_delonixpe_optimized' AND m.meta_value=%s)
             ORDER BY p.ID ASC LIMIT 10",
            $wpdb->posts, $cursor, $wpdb->postmeta, self::storage_generation()
        ));
        if (!$ids) { delete_option('delonixpe_media_cursor'); return; }
        // The batch only queues. Encoding here, ten attachments of every size and
        // format per cron run, regularly ran past the PHP time limit.
        foreach ($ids as $id) {
            foreach (self::attachment_files((int) $id) as $file) { DELONIXPE_Image_Queue::enqueue($file); }
            self::mark_attachment_optimized((int) $id);
            $cursor = max($cursor, (int) $id);
        }
        update_option('delonixpe_media_cursor', $cursor, false);
        wp_schedule_single_event(time() + 10, 'delonixpe_optimize_media_batch');
    }

    public function ajax_queue() {
        if (!current_user_can('manage_options')) { wp_send_json_error(array( 'message' => __( 'Forbidden.', 'delonix-performance-engine' ) ), 403); }
        check_ajax_referer(self::AJAX_NONCE, 'nonce');
        global $wpdb;
        // Images already optimized for the current storage are never listed again.
        $ids = $wpdb->get_col( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom plugin table.
            "SELECT p.ID FROM %i p WHERE p.post_type='attachment' AND p.post_mime_type IN ('image/jpeg','image/png')
             AND NOT EXISTS (SELECT 1 FROM %i m WHERE m.post_id=p.ID AND m.meta_key='_delonixpe_optimized' AND m.meta_value=%s)
             ORDER BY p.ID ASC",
            $wpdb->posts, $wpdb->postmeta, self::storage_generation()
        ) );
        $ids = array_values(array_map('intval', $ids));
        wp_send_json_success(array(
            'ids' => $ids,
            'total' => count($ids),
            'formats' => self::enabled_formats(),
        ));
    }

    public function ajax_optimize() {
        if (!current_user_can('manage_options')) { wp_send_json_error(array( 'message' => __( 'Forbidden.', 'delonix-performance-engine' ) ), 403); }
        check_ajax_referer(self::AJAX_NONCE, 'nonce');
        $id = isset( $_POST['attachment_id'] ) ? absint( wp_unslash( $_POST['attachment_id'] ) ) : 0;
        if (!$id || !wp_attachment_is_image($id)) { wp_send_json_error(array( 'message' => __( 'Invalid image attachment.', 'delonix-performance-engine' ) ), 400); }
        $result = $this->optimize_attachment($id);
        if (is_wp_error($result)) { wp_send_json_error(array('message'=>$result->get_error_message()), 500); }
        wp_send_json_success($result);
    }

    public function optimize_attachment($attachment_id) {
        $attachment_id = (int) $attachment_id;
        $file = get_attached_file($attachment_id);
        if (!$file || !is_file($file)) { return new WP_Error( 'delonixpe_image_missing', __( 'Original image file is missing.', 'delonix-performance-engine' ) ); }
        $mime = get_post_mime_type($attachment_id);
        if (!in_array($mime, array('image/jpeg','image/png'), true)) {
            return array('id'=>$attachment_id, 'status'=>'skipped', 'message' => __( 'Source format does not need conversion.', 'delonix-performance-engine' ), 'saved'=>0, 'generated'=>0);
        }

        $meta = wp_get_attachment_metadata($attachment_id);
        $files = array($file);
        $base = dirname($file);
        foreach ((array) delonixpe_array_get($meta, 'sizes', array()) as $size) {
            if (!empty($size['file'])) { $files[] = $base . '/' . $size['file']; }
        }
        $files = array_values(array_unique(array_filter($files, 'is_file')));
        $original_bytes = 0;
        $best_variant_bytes = 0;
        $generated = 0;
        $unchanged = 0;
        $variants = array();

        foreach ($files as $image) {
            $source_bytes = (int) delonixpe_bytes($image);
            $original_bytes += $source_bytes;
            // The background runner may be encoding this very file; never both.
            $file_lock = DELONIXPE_Image_Queue::lock(DELONIXPE_Image_Queue::file_lock_name($image));
            if (!$file_lock) { $best_variant_bytes += $source_bytes; continue; }
            try {
                $results = $this->convert_file($image, true);
            } finally {
                DELONIXPE_Image_Queue::unlock($file_lock);
            }
            if (!$results) { $best_variant_bytes += $source_bytes; continue; }
            $best = $source_bytes;
            foreach ($results as $format => $info) {
                if (!$info || empty($info['path']) || !is_file($info['path'])) { continue; }
                $bytes = (int) delonixpe_bytes($info['path']);
                if ($bytes > 0) { $best = min($best, $bytes); }
                if (!empty($info['generated'])) { $generated++; } else { $unchanged++; }
                $variants[] = array('format'=>$format, 'bytes'=>$bytes, 'generated'=>!empty($info['generated']));
            }
            $best_variant_bytes += $best;
        }

        $saved = max(0, $original_bytes - $best_variant_bytes);
        self::mark_attachment_optimized($attachment_id);
        $thumb = wp_get_attachment_image_url($attachment_id, 'thumbnail');
        return array(
            'id' => $attachment_id,
            'title' => get_the_title($attachment_id) ?: basename($file),
            'thumbnail' => $thumb ? $thumb : '',
            'status' => $generated > 0 ? 'optimized' : 'already-optimized',
            'files' => count($files),
            'generated' => $generated,
            'unchanged' => $unchanged,
            'original_bytes' => $original_bytes,
            'optimized_bytes' => $best_variant_bytes,
            'saved' => $saved,
            'variants' => $variants,
        );
    }

    /**
     * Uploads only queue their files. Encoding every size inside
     * the upload request made large uploads time out, and the same files were
     * queued again from the front end before the upload had even finished.
     */
    public function generate_variants($metadata, $attachment_id) {
        if (!wp_attachment_is_image($attachment_id)) { return $metadata; }
        foreach (self::attachment_files($attachment_id, $metadata) as $image) { DELONIXPE_Image_Queue::enqueue($image); }
        self::mark_attachment_optimized($attachment_id);
        return $metadata;
    }

    /** The original and every generated size of an attachment that exists on disk. */
    public static function attachment_files($attachment_id, $metadata = null) {
        $file = get_attached_file($attachment_id);
        if (!$file || !is_file($file)) { return array(); }
        $metadata = is_array($metadata) ? $metadata : wp_get_attachment_metadata($attachment_id);
        $files = array($file);
        $base = dirname($file);
        foreach ((array) delonixpe_array_get($metadata, 'sizes', array()) as $size) {
            if (!empty($size['file'])) { $files[] = $base . '/' . $size['file']; }
        }
        return array_values(array_unique(array_filter($files, 'is_file')));
    }

    public function attachment_attributes($attr, $attachment, $size) {
        if (DELONIXPE_Settings::get('image_dimensions') && (empty($attr['width']) || empty($attr['height']))) {
            $src = wp_get_attachment_image_src($attachment->ID, $size);
            if ($src) { $attr['width'] = $src[1]; $attr['height'] = $src[2]; }
        }
        return $attr;
    }

    public function convert_file($file, $with_report = false) {
        $mime = function_exists('mime_content_type') ? delonixpe_mime($file) : '';
        if (!in_array($mime, array('image/jpeg','image/png'), true)) { return $with_report ? array() : null; }
        $quality = (int) DELONIXPE_Settings::get('image_quality', 82);
        $result = array();
        foreach (self::enabled_formats() as $format) { $result[$format] = $this->convert($file, $format, $quality); }
        return $with_report ? $result : null;
    }

    /**
     * Full-size conversion, at most once per source file and format. A settled
     * success reuses the variant; a settled failure or "not smaller than the
     * source" is final and is not retried on later renders or batches.
     */
    private function convert($file, $format, $quality, $force = false) {
        $ledger = self::ledger($file);
        $status = isset($ledger['formats'][$format]) ? (string) $ledger['formats'][$format] : '';
        if ('ok' === $status) {
            $existing = self::existing_variant_path( $file, '.delonixpe.' . $format );
            if ($existing !== '') { return array('path' => $existing, 'generated' => false); }
            // The variant was removed from disk on its own: produce it again.
        } elseif ('' !== $status) {
            return false;
        }
        $this->last_deferred = false;
        $this->last_failure = 'failed';
        if (!self::can_encode($format)) {
            $result = false;
            $this->last_failure = 'unsupported';
        } else {
            $result = $this->quietly(function () use ($file, $format, $quality, $force) {
                return $this->encode_variant($file, $format, $quality, $force);
            });
        }
        if (!$this->last_deferred) {
            self::ledger_record_format($file, $format, $result ? 'ok' : $this->last_failure);
            if (!$result) { $this->ledger_reason($file, $format); }
        }
        return $result;
    }

    /** Why the last encode_variant() produced nothing: not-smaller | unsupported | failed. */
    private $last_failure = 'failed';

    private function encode_variant($file, $format, $quality, $force = false) {
        $this->last_failure = 'failed';
        $target = self::variant_storage_path( $file, '.delonixpe.' . $format );
        if (!$target) { return false; }
        $meta_file = $target . '.meta.json';

        $quality = min(95, max(40, (int) $quality));
        $source_mtime = (int) delonixpe_mtime($file);

        // Downscale absurdly large originals as a baseline behavior, in every
        // preset -- not only via when a page asks for a smaller copy.
        // Quality is left untouched; the win here comes from serving fewer
        // pixels, not from lossier encoding.
        $size = delonixpe_getimagesize($file);
        $natural_width = ($size && !empty($size[0])) ? (int) $size[0] : 0;
        $natural_height = ($size && !empty($size[1])) ? (int) $size[1] : 0;
        $max_upload_width = (int) apply_filters('delonixpe_max_upload_width', 2048);
        $target_width = $natural_width > 0 ? min($natural_width, max(160, $max_upload_width)) : 0;
        $resize = $target_width > 0 && $target_width < $natural_width;
        $target_height = ($resize && $natural_width > 0) ? max(1, (int) round($natural_height * ($target_width / $natural_width))) : $natural_height;
        $final_width = $resize ? $target_width : $natural_width;

        $reuse = false;
        if (is_file($target) && delonixpe_mtime($target) >= $source_mtime) {
            $meta = array();
            if (is_file($meta_file)) {
                $raw_meta = delonixpe_read($meta_file);
                $decoded = $raw_meta !== false ? json_decode($raw_meta, true) : null;
                if (is_array($decoded)) { $meta = $decoded; }
            }

            $source_bytes = (int) delonixpe_bytes($file);
            $target_bytes = (int) delonixpe_bytes($target);
            $same_recipe = isset($meta['quality'], $meta['recipe'])
                && (int) $meta['quality'] === $quality
                && '4' === (string) $meta['recipe']
                && (!$final_width || (int) delonixpe_array_get($meta, 'width', 0) === $final_width);

            if ($same_recipe && $source_bytes > 0 && $target_bytes > 0 && $target_bytes < $source_bytes
                && self::within_budget($target, $final_width, ($resize ? $target_height : $natural_height), $meta)) {
                $reuse = true;
            }
        }

        if ($reuse) {
            return array('path'=>$target, 'generated'=>false);
        }

        // Decide before destroying an existing variant.
        $out_pixels = $final_width * ($resize ? $target_height : $natural_height);
        $refusal = $this->encode_refusal($file, $format, $natural_width, $natural_height, $out_pixels, 0);
        if ('' !== $refusal) {
            $this->last_deferred = 'deferred' === $refusal;
            $this->last_failure = $refusal;
            return false;
        }

        if (is_file($target)) {
            delonixpe_unlink($target);
            delonixpe_unlink($meta_file);
        }

        $encoded = array();
        $attempt_target = self::scratch_path($target);
        $imagick_ok = self::imagick_can($format);
        $write_meta = static function($target_path, $meta_path, $q, $encoded_q, $w) {
            $payload = wp_json_encode(array(
                'quality' => (int) $q,
                'encoded' => (int) $encoded_q,
                'recipe'  => '4',
                'width'   => (int) $w,
            ));
            if ($payload) {
                if (function_exists('delonixpe_atomic_write')) {
                    delonixpe_atomic_write($meta_path, $payload);
                } else {
                    delonixpe_put($meta_path, $payload, LOCK_EX);
                }
            }
        };
        $mime = ($size && !empty($size['mime'])) ? (string) $size['mime'] : (function_exists('mime_content_type') ? (string) delonixpe_mime($file) : '');

        // Step down the quality ladder until the encode both beats the source
        // file and lands inside Lighthouse's bytes-per-pixel budget. Bounded and
        // floored so a stubborn image can neither loop nor be crushed.
        $final_height = $resize ? $target_height : $natural_height;
        $budget = self::byte_budget($final_width, $final_height);
        foreach ($this->ladder_for($format, $quality) as $try_quality) {
            $ok = false;

            if ($imagick_ok) {
                try {
                    $img = $this->decoded_source($file);
                    $img->setBackgroundColor(new ImagickPixel('transparent'));
                    $img->setImageBackgroundColor(new ImagickPixel('transparent'));
                    if ($resize) { $img->thumbnailImage($target_width, $target_height, true); }
                    $img->setImageFormat($format);
                    $this->imagick_options($img, $format);
                    $img->setImageCompressionQuality($try_quality);
                    $img->stripImage();
                    $ok = $img->writeImage($attempt_target);
                    $img->clear();
                } catch (Throwable $e) {
                    $ok = false;
                    // One failure is enough to know; do not repeat it on every ladder step.
                    $imagick_ok = false;
                    if ($this->last_reason === '') { $this->last_reason = substr($e->getMessage(), 0, 160); }
                }
                // Flattened alpha after Imagick must fall through to GD, not abort.
                if ($ok && is_file($attempt_target) && !self::alpha_survived($file, $attempt_target)) {
                    delonixpe_unlink($attempt_target);
                    $ok = false;
                }
            }

            if (!$ok) {
                if (!self::gd_can($format, $mime)) {
                    if (!$imagick_ok && !self::imagick_can($format)) { $this->last_failure = 'unsupported'; }
                    break;
                }
                if (!self::gd_fits($natural_width, $natural_height, $final_width, $resize ? $target_height : $natural_height)) {
                    $this->last_failure = 'too-large';
                    break;
                }
                $src = in_array($mime, array('image/jpeg', 'image/png'), true) ? $this->gd_read($file, $mime) : false;
                if ($src && 'image/png' === $mime) { imagepalettetotruecolor($src); imagealphablending($src, false); imagesavealpha($src, true); }
                if ($src && function_exists('imagecreatetruecolor')) {
                    $dst = $src;
                    if ($resize) {
                        $dst = imagecreatetruecolor($target_width, $target_height);
                        imagealphablending($dst, false); imagesavealpha($dst, true);
                        $transparent = imagecolorallocatealpha($dst, 0, 0, 0, 127);
                        imagefilledrectangle($dst, 0, 0, $target_width, $target_height, $transparent);
                        imagecopyresampled($dst, $src, 0, 0, 0, 0, $target_width, $target_height, $natural_width, $natural_height);
                    }
                    $ok = $this->gd_write($dst, $attempt_target, $format, $try_quality);
                    if ($resize) { imagedestroy($dst); }
                    imagedestroy($src);
                }
                if ($ok && is_file($attempt_target) && !self::alpha_survived($file, $attempt_target)) {
                    delonixpe_unlink($attempt_target);
                    $ok = false;
                }
            }

            $source_bytes = (int) delonixpe_bytes($file);
            $target_bytes = ($ok && is_file($attempt_target)) ? (int) delonixpe_bytes($attempt_target) : 0;
            if ($target_bytes > 0 && $target_bytes >= $source_bytes) { $this->last_failure = 'not-smaller'; }
            if ($target_bytes > 0 && $source_bytes > 0 && $target_bytes < $source_bytes && delonixpe_rename($attempt_target, $target)) {
                $write_meta($target, $meta_file, $quality, $try_quality, $final_width);
                $encoded = array('path'=>$target, 'generated'=>true);
                if ($target_bytes <= $budget) { break; }
                continue;
            }
            delonixpe_unlink($attempt_target);
            if (empty($encoded)) { delonixpe_unlink($target); delonixpe_unlink($meta_file); }
        }
        delonixpe_unlink($attempt_target);
        return !empty($encoded) ? $encoded : false;
    }

    public function diagnose_url($url) {
        $file = delonixpe_url_to_local_path($url);
        if (!$file || !is_file($file)) {
            return array('url'=>$url,'local'=>false,'source_format'=>'','source_bytes'=>0,'width'=>0,'height'=>0,'preferred_format'=>'','preferred_url'=>'','preferred_bytes'=>0,'savings_percent'=>0);
        }
        $source_bytes = (int) delonixpe_bytes($file);
        $size = delonixpe_getimagesize($file);
        $delivery = $this->preferred_delivery($url, '', '');
        $preferred_url = !empty($delivery['url']) ? $delivery['url'] : $url;
        $preferred_file = delonixpe_url_to_local_path($preferred_url);
        $preferred_bytes = ($preferred_file && is_file($preferred_file)) ? (int) delonixpe_bytes($preferred_file) : $source_bytes;
        $savings = ($source_bytes > 0 && $preferred_bytes > 0 && $preferred_bytes < $source_bytes)
            ? (int) round((1 - ($preferred_bytes / $source_bytes)) * 100)
            : 0;
        return array(
            'url' => $url,
            'local' => true,
            'source_format' => strtolower(pathinfo($file, PATHINFO_EXTENSION)),
            'source_bytes' => $source_bytes,
            'width' => ($size && !empty($size[0])) ? (int) $size[0] : 0,
            'height' => ($size && !empty($size[1])) ? (int) $size[1] : 0,
            'preferred_format' => !empty($delivery['format']) ? $delivery['format'] : 'original',
            'preferred_url' => $preferred_url,
            'preferred_bytes' => $preferred_bytes,
            'savings_percent' => $savings,
        );
    }

    public function responsive_attributes($url, $known_width = 0) {
        if (!function_exists('attachment_url_to_postid') || !function_exists('wp_get_attachment_image_srcset')) {
            return array('srcset'=>'','sizes'=>'');
        }
        static $memo = array();
        $clean = preg_replace('/[?#].*$/', '', (string) $url);
        $known_width = max(0, (int) $known_width);
        $memo_key = $clean . '|' . $known_width;
        if (isset($memo[$memo_key])) { return $memo[$memo_key]; }
        if (count($memo) > 1000) { $memo = array(); }
        return $memo[$memo_key] = $this->responsive_attributes_uncached($clean, $known_width);
    }

    private function responsive_attributes_uncached($clean, $known_width = 0) {
        $attachment_id = $this->attachment_id_from_url($clean);
        if ($attachment_id <= 0) { return array('srcset'=>'','sizes'=>''); }

        // Preserve the intent of a WordPress sub-size URL instead of always
        // requesting responsive metadata for `full`. Using `full` here can make
        // a small card image advertise a 100vw/full-width sizes hint and causes
        // browsers to download a much larger candidate than the rendered slot.
        $requested_size = 'full';
        $meta = wp_get_attachment_metadata($attachment_id);
        $basename = wp_basename($clean);
        if (is_array($meta)) {
            foreach ((array) delonixpe_array_get($meta, 'sizes', array()) as $name => $info) {
                if (!empty($info['file']) && wp_basename($info['file']) === $basename) {
                    $requested_size = sanitize_key($name);
                    break;
                }
            }
        }

        $srcset = (string) wp_get_attachment_image_srcset($attachment_id, $requested_size);
        $sizes = function_exists('wp_get_attachment_image_sizes') ? (string) wp_get_attachment_image_sizes($attachment_id, $requested_size) : '';

        $known_width = max(0, (int) $known_width);
        if ($known_width > 0 && 'full' === $requested_size && $srcset) {
            // No registered sub-size matched this URL, so WordPress advertised the
            // full natural-resolution ladder with a full-width `sizes` hint. That
            // over-serves any themed slot narrower than the original upload. Cap candidates to what the
            // rendered <img> width could ever need (with DPR headroom).
            $cap = min(8000, (int) ceil($known_width * 2.5));
            $map = $this->srcset_map($srcset);
            $capped = array();
            foreach ($map as $width => $candidate_url) {
                if ($width <= $cap) { $capped[$width] = $candidate_url; }
            }
            if (!$capped && $map) {
                // Even the narrowest available candidate exceeds the cap (rare);
                // keep just the smallest one instead of dropping srcset entirely.
                $capped[key($map)] = reset($map);
            }
            if ($capped) {
                $out = array();
                foreach ($capped as $width => $candidate_url) { $out[] = $candidate_url . ' ' . (int) $width . 'w'; }
                $srcset = implode(', ', $out);
                $sizes = '(max-width: ' . $known_width . 'px) 100vw, ' . $known_width . 'px';
            }
        }

        return array('srcset'=>$srcset,'sizes'=>$sizes);
    }

    public function responsive_variant_srcset($fallback_url, $format, $existing_srcset = '') {
        if (!$this->in_runner) {
            static $memo = array();
            $memo_key = (string) $fallback_url . '|' . (string) $format . '|' . (string) $existing_srcset;
            if (array_key_exists($memo_key, $memo)) { return $memo[$memo_key]; }
            if (count($memo) > 1000) { $memo = array(); }
            return $memo[$memo_key] = $this->responsive_variant_srcset_uncached($fallback_url, $format, $existing_srcset);
        }
        return $this->responsive_variant_srcset_uncached($fallback_url, $format, $existing_srcset);
    }

    private function responsive_variant_srcset_uncached($fallback_url, $format, $existing_srcset = '') {
        $fallback_url = function_exists('delonixpe_asset_origin_url') ? delonixpe_asset_origin_url($fallback_url) : $fallback_url;
        $candidates = array();
        if ($existing_srcset) {
            foreach (explode(',', $existing_srcset) as $candidate) {
                $candidate = trim($candidate); if ($candidate === '') { continue; }
                $bits = preg_split('/\s+/', $candidate, 2);
                $url = $this->delivery_candidate_url($bits[0], $format);
                if (!$url) { continue; }
                $real = $this->pixel_width($url);
                if ($real > 0) { $candidates[$real] = $url; }
            }
        }

        $file = delonixpe_url_to_local_path($fallback_url);
        $size = $file ? delonixpe_image_size($file) : false;
        $natural = $size ? (int) $size[0] : 0;
        if ($natural > 0) {
            foreach ($this->responsive_widths($natural) as $width) {
                $url = $this->resized_variant_url($fallback_url, $format, $width);
                if ($url) { $candidates[(int)$width] = $url; }
            }
            $full = $this->delivery_candidate_url($fallback_url, $format);
            if ($full) {
                $full_w = $this->pixel_width($full);
                $candidates[$full_w > 0 ? $full_w : $natural] = $full;
            }
        }

        if (!$candidates) {
            $single = $this->delivery_candidate_url($fallback_url, $format);
            if (!$single) { return false; }
            $single_w = $this->pixel_width($single);
            return $single_w > 0 ? ($single . ' ' . $single_w . 'w') : $single;
        }
        ksort($candidates, SORT_NUMERIC);
        // When several requested widths resolve to the same file, advertising it
        // under each of them tells the browser a 768w and a 1920w candidate exist
        // where only one file does, so it can download a full-size image for a
        // small slot. Keep each file once, under its real pixel width.
        $by_url = array();
        foreach ($candidates as $width => $url) {
            $real = $this->pixel_width($url);
            $by_url[$url] = $real > 0 ? $real : (int) $width;
        }
        $deduped = array();
        foreach ($by_url as $url => $width) { $deduped[(int) $width] = $url; }
        ksort($deduped, SORT_NUMERIC);
        $out = array();
        foreach ($deduped as $width => $url) { $out[] = $url . ' ' . (int)$width . 'w'; }
        return implode(', ', $out);
    }

    /**
     * Prefer a generated next-gen variant; if the origin is already that format
     * (a theme image cache, for example), advertise the origin itself instead of
     * dropping the candidate and leaving a theme-lied srcset untouched.
     */
    public static function is_theme_image_cache_url( $url ) {
        $url = function_exists( 'delonixpe_asset_origin_url' ) ? delonixpe_asset_origin_url( $url ) : (string) $url;
        return (bool) preg_match( '#/uploads/theme-image-cache/#i', $url );
    }

    private function delivery_candidate_url($url, $format) {
        $url = function_exists('delonixpe_asset_origin_url') ? delonixpe_asset_origin_url($url) : $url;
        $variant = $this->variant_url($url, $format);
        if ($variant) { return $variant; }
        if ($this->source_format($url) === $format && delonixpe_same_origin_url($url) && delonixpe_url_to_local_path($url)) {
            return $url;
        }
        return false;
    }

    private function pixel_width($url) {
        static $memo = array();
        $url = (string) $url;
        if (isset($memo[$url])) { return $memo[$url]; }
        if (count($memo) > 2000) { $memo = array(); }
        $origin = function_exists('delonixpe_asset_origin_url') ? delonixpe_asset_origin_url($url) : $url;
        $file = delonixpe_url_to_local_path($origin);
        if (!$file) { return $memo[$url] = 0; }
        $size = delonixpe_image_size($file);
        return $memo[$url] = ($size ? (int) $size[0] : 0);
    }

    private function source_format($url) {
        $url = function_exists('delonixpe_asset_origin_url') ? delonixpe_asset_origin_url($url) : $url;
        $file = delonixpe_url_to_local_path($url);
        if (!$file) { return ''; }
        $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        if (in_array($ext, array('jpg','jpeg'), true)) { return 'jpeg'; }
        if (in_array($ext, array('png','webp','avif'), true)) { return $ext; }
        $size = delonixpe_image_size($file);
        $mime = $size && !empty($size['mime']) ? strtolower((string)$size['mime']) : '';
        if ('image/webp' === $mime) { return 'webp'; }
        if ('image/avif' === $mime) { return 'avif'; }
        if ('image/png' === $mime) { return 'png'; }
        if ('image/jpeg' === $mime) { return 'jpeg'; }
        return '';
    }

    protected function srcset_map($srcset) {
        $out = array();
        foreach (explode(',', (string)$srcset) as $candidate) {
            $candidate = trim($candidate); if ($candidate === '') { continue; }
            $bits = preg_split('/\s+/', $candidate, 2);
            if (!isset($bits[1]) || !preg_match('/^(\d+)w$/', trim($bits[1]), $m)) { continue; }
            $out[(int)$m[1]] = $bits[0];
        }
        ksort($out, SORT_NUMERIC);
        return $out;
    }

    public function precision_delivery($url, $target_width = 0, $fallback_width = 0) {
        $url = function_exists('delonixpe_asset_origin_url') ? delonixpe_asset_origin_url($url) : $url;
        if (!$url || !delonixpe_same_origin_url($url) || !delonixpe_url_to_local_path($url)) {
            return array('url'=>'','srcset'=>'','format'=>'');
        }
        // Keep the <img> fallback broadly compatible: the most compatible format first.
        $formats = self::enabled_formats();
        $source_format = $this->source_format($url);
        if ($source_format !== '' && !in_array($source_format, array('jpeg', 'png'), true) && !in_array($source_format, $formats, true)) { $formats[] = $source_format; }

        foreach ($formats as $format) {
            $srcset = $this->responsive_variant_srcset($url, $format, '');
            $map = $this->srcset_map($srcset);
            if (count($map) < 2) {
                // Bailing out silently is why a 420px slot kept receiving a 720w
                // file: the ladder had a single rung, precision declined, and the
                // theme's own one-candidate srcset survived untouched. Declining to
                // *choose* on one rung is right -- picking it could upscale -- but
                // the missing rungs have to be built, or the image is stuck forever.
                // process_job() only builds widths when max_width > 0, so a
                // zero here left already-nextgen theme-cache files stuck forever.
                $natural = $this->pixel_width($url);
                $build_to = max((int) $target_width, (int) $fallback_width, min(1280, max(160, $natural)));
                self::schedule_conversion($url, $build_to);
                continue;
            }
            $wanted = max(120, (int)($fallback_width ?: min(640, max(120, (int)$target_width))));
            $fallback = '';
            foreach ($map as $width => $candidate_url) {
                if ($width >= $wanted) { $fallback = $candidate_url; break; }
            }
            if (!$fallback) { $fallback = end($map); }
            return array('url'=>$fallback ?: '', 'srcset'=>$srcset, 'format'=>$format);
        }
        return array('url'=>'','srcset'=>'','format'=>'');
    }

    public function preferred_delivery($url, $existing_srcset = '', $sizes = '') {
        $order = $this->preferred_format_order( $url );
        if (count($order) < count(self::enabled_formats())) { $this->queue_missing_conversion( $url ); }
        foreach ($order as $format) {
            $variant = $this->variant_url($url, $format);
            if (!$variant) { continue; }
            $srcset = DELONIXPE_Settings::get('responsive_images', 1) ? $this->responsive_variant_srcset($url, $format, $existing_srcset) : false;
            return array(
                'format' => $format,
                'url' => $variant,
                'srcset' => $srcset ?: '',
                'sizes' => $sizes ?: '',
            );
        }
        return array('format'=>'original','url'=>$url,'srcset'=>$existing_srcset,'sizes'=>$sizes);
    }

    /**
     * convert_file() only handles JPEG and PNG, so anything else would queue a
     * job that can never succeed and would be re-queued on every render.
     * Also used for images that are not attachments (page-builder thumbnails such as
     * uploads/elementor/thumbs), which the media-library batch never sees.
     */
    public function queue_missing_conversion( $url ) {
        $origin = function_exists('delonixpe_asset_origin_url') ? delonixpe_asset_origin_url($url) : $url;
        $file = delonixpe_url_to_local_path($origin);
        if (!$file || !is_file($file)) { return; }
        if (!preg_match('/\.(?:jpe?g|png)$/i', $file)) { return; }
        self::schedule_conversion($origin);
    }

    public function preferred_format_order( $url ) {
        // Smallest-first ranking below; ties go to the newer format.
        $formats = array_reverse( self::enabled_formats() );
        $ranked = array();
        foreach ( $formats as $format ) {
            $variant_url = $this->variant_url( $url, $format );
            if ( ! $variant_url ) { continue; }
            $variant_path = delonixpe_url_to_local_path( $variant_url );
            $ranked[] = array(
                'format' => $format,
                'bytes'  => $variant_path && is_file( $variant_path ) ? (int) delonixpe_bytes( $variant_path ) : PHP_INT_MAX,
            );
        }
        usort( $ranked, static function( $a, $b ) { return $a['bytes'] <=> $b['bytes']; } );
        return array_values( array_map( static function( $row ) { return $row['format']; }, $ranked ) );
    }

    public function variant_url($url, $format) {
        $url = function_exists('delonixpe_asset_origin_url') ? delonixpe_asset_origin_url($url) : $url;
        if (!delonixpe_same_origin_url($url)) { return false; }
        $path = delonixpe_url_to_local_path($url);
        if (!$path) { return false; }
        $variant = self::existing_variant_path( $path, '.delonixpe.' . $format );
        if ( '' === $variant ) { return false; }

        $source_bytes = (int) delonixpe_bytes( $path );
        $variant_bytes = (int) delonixpe_bytes( $variant );
        if ( $source_bytes > 0 && ( $variant_bytes <= 0 || $variant_bytes >= $source_bytes ) ) { return false; }

        $content_root = realpath( WP_CONTENT_DIR );
        $variant_real = realpath( $variant );
        if ( ! $content_root || ! $variant_real ) { return false; }

        $content_root = trailingslashit( wp_normalize_path( $content_root ) );
        $variant_real = wp_normalize_path( $variant_real );
        if ( 0 !== strpos( $variant_real, $content_root ) ) { return false; }

        $relative = ltrim( substr( $variant_real, strlen( $content_root ) ), '/' );
        return content_url( str_replace( DIRECTORY_SEPARATOR, '/', $relative ) );
    }
}
