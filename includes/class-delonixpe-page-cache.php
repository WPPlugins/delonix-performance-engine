<?php
if (!defined('ABSPATH')) { exit; }

class DELONIXPE_Page_Cache {
    private $store;
    private $optimizer;
    private $key = false;
    private $may_write = false;
    private $bypass_reason = '';
    /** Last hook that ran before DONOTCACHEPAGE appeared; names whoever set it. */
    private $donotcache_after = '';
    private $last_hook = 'plugin-load';
    /** Plugin/theme folders of the callbacks that ran just before DONOTCACHEPAGE appeared. */
    private $donotcache_owners = array();
    /** DONOTCACHEPAGE was set, but by a plugin the site owner chose to ignore. */
    private $donotcache_overridden = false;
    /** Longest life for a page cached despite DONOTCACHEPAGE: nonces in it live 12-24h. */
    const OVERRIDE_MAX_TTL = 36000;

    public function __construct(DELONIXPE_Cache_Store $store, DELONIXPE_Output_Optimizer $optimizer) {
        $this->store = $store; $this->optimizer = $optimizer;
    }

    public function boot() {
        // The bot puzzle gates requests while plugins load; by plugins_loaded it has
        // either challenged/blocked the visitor (and exited) or let them through.
        add_action('plugins_loaded', array($this, 'serve_after_gate'), 1);
        $this->watch_donotcache();
        add_action('template_redirect', array($this, 'maybe_serve_or_capture'), -9999);
        add_action('send_headers', array($this, 'send_client_hint_headers'), 1);
        add_action('shutdown', array($this, 'release_regen_lock'), PHP_INT_MAX);
    }

    /**
     * A plugin, mu-plugin or snippet that defines DONOTCACHEPAGE on every request
     * silently disables the page cache. Note when it shows up so the bypass names
     * the stage: per stage hook normally, per hook with debug headers on.
     */
    private function watch_donotcache() {
        if (defined('DONOTCACHEPAGE') && DONOTCACHEPAGE) { $this->donotcache_after = 'before-delonix'; return; }
        foreach (array('plugins_loaded', 'after_setup_theme', 'init', 'wp_loaded', 'parse_request', 'wp', 'template_redirect') as $hook) {
            add_action($hook, array($this, 'spot_donotcache'), PHP_INT_MIN);
            add_action($hook, array($this, 'watch_priorities'), PHP_INT_MIN);
        }
    }

    public function spot_donotcache() {
        $hook = (string) current_filter();
        if ('' !== $this->donotcache_after) { return; }
        if (defined('DONOTCACHEPAGE') && DONOTCACHEPAGE) {
            $this->donotcache_after = $this->last_hook;
            return;
        }
        $this->last_hook = $hook;
    }

    /**
     * Inside a stage hook, check again after every priority so the bypass names
     * the callbacks (and the plugin) that ran just before the constant appeared.
     * A checker added at a priority runs after the callbacks already queued there.
     */
    public function watch_priorities() {
        global $wp_filter;
        $hook = (string) current_filter();
        if ('' !== $this->donotcache_after || !isset($wp_filter[$hook]) || !is_object($wp_filter[$hook]) || !isset($wp_filter[$hook]->callbacks)) { return; }
        $previous = PHP_INT_MIN;
        foreach (array_keys($wp_filter[$hook]->callbacks) as $priority) {
            if ($priority === PHP_INT_MIN) { continue; }
            $from = $previous;
            add_action($hook, function () use ($hook, $from, $priority) { $this->check_priority($hook, $from, $priority); }, $priority);
            $previous = $priority;
        }
    }

    private function check_priority($hook, $from, $priority) {
        global $wp_filter;
        if ('' !== $this->donotcache_after || !(defined('DONOTCACHEPAGE') && DONOTCACHEPAGE)) { return; }
        $names = array();
        foreach ((array) $wp_filter[$hook]->callbacks as $p => $callbacks) {
            if ($p <= $from || $p > $priority) { continue; }
            foreach ((array) $callbacks as $cb) {
                $name = self::callback_label(isset($cb['function']) ? $cb['function'] : null);
                if ('' !== $name && false === strpos($name, 'DELONIXPE_') && false === strpos($name, '(' . basename(DELONIXPE_DIR) . ')')) {
                    $names[] = $name;
                    if (preg_match('/\((?:themes-|mu-plugins-)?([^()]+)\)$/', $name, $m)) { $this->donotcache_owners[] = strtolower($m[1]); }
                }
            }
        }
        $this->donotcache_after = $hook . ' ' . $priority . ($names ? ' by ' . implode(' + ', array_slice(array_unique($names), 0, 4)) : '');
    }

    /** "Class-method (plugin slug)" for a hooked callback, readable in a header. */
    private static function callback_label($cb) {
        try {
            if (is_string($cb) && false !== strpos($cb, '::')) { $cb = explode('::', $cb, 2); }
            if (is_array($cb) && 2 === count($cb)) {
                $ref = new ReflectionMethod($cb[0], $cb[1]);
                $label = $ref->getDeclaringClass()->getName() . '-' . $ref->getName();
            } elseif ($cb instanceof Closure || is_string($cb)) {
                $ref = new ReflectionFunction($cb);
                $label = $cb instanceof Closure ? 'closure' : $ref->getName();
            } else {
                return '';
            }
            $file = str_replace('\\', '/', (string) $ref->getFileName());
            if (preg_match('#/(plugins|mu-plugins|themes)/([^/]+)#', $file, $m)) {
                $label .= ' (' . ('plugins' === $m[1] ? '' : $m[1] . '-') . preg_replace('/\.php$/', '', $m[2]) . ')';
            } elseif (false !== strpos($file, 'eval()')) {
                $label .= ' (snippet)';
            }
            return $label;
        } catch (Throwable $e) {
            return '';
        }
    }

    /** A plugin seen setting DONOTCACHEPAGE is one the site owner chose to ignore. */
    private function donotcache_ignored() {
        $ignore = array_map('strtolower', array_map('trim', (array) DELONIXPE_Settings::get('ignore_donotcache_from', array())));
        $ignore = array_filter($ignore, 'strlen');
        if (!$ignore || !$this->donotcache_owners) { return false; }
        // The suspects are every callback at that priority. Others there, such as
        // Woodmart's quick buy, act only on add-to-cart requests, which are never a
        // cacheable GET; a listed plugin among them is the one that set it.
        return (bool) array_intersect(array_unique($this->donotcache_owners), $ignore);
    }

    public function send_client_hint_headers() {
        if (is_admin() || (function_exists('wp_doing_ajax') && wp_doing_ajax()) || (function_exists('wp_doing_cron') && wp_doing_cron())) { return; }
        delonixpe_send_page_cache_hint_headers();
    }

    public function maybe_serve_or_capture() {
        if (!$this->request_cacheable()) {
            $this->warm_result('uncacheable');
            $this->store->bump('bypasses');
            $this->record_diagnostic('BYPASS', $this->bypass_reason ?: 'request-policy');
            $this->debug_header('BYPASS' . ($this->bypass_reason ? '; ' . $this->bypass_reason : ''));
            // Not cached and not optimized; an add-on may still act on this render.
            do_action('delonixpe_page_not_cached', $this->optimizer);
            return;
        }
        $this->key = DELONIXPE_Cache_Key::build();
        if (!$this->key) { $this->store->bump('bypasses'); $this->record_diagnostic('BYPASS','cache-key'); $this->debug_header('BYPASS; key'); return; }

        $paths = $this->store->paths($this->key);
        $hit = $this->store->get($this->key, true);
        $owned = $paths && isset($GLOBALS['delonixpe_regen_handles'][$paths['lock']]);
        if ($hit && empty($hit['meta']['stale']) && !$owned) { $this->serve_file($hit); }
        if ($hit && !empty($hit['meta']['stale']) && !$owned && delonixpe_server_text('HTTP_X_DELONIXPE_WARMUP') === '') {
            $revalidate_url = !empty($hit['meta']['url']) ? (string) $hit['meta']['url'] : home_url(delonixpe_current_url_path());
            $revalidate_device = !empty($hit['meta']['device']) ? (string) $hit['meta']['device'] : delonixpe_current_device_bucket();
            delonixpe_enqueue_revalidate($this->key, $revalidate_url, $revalidate_device);
            $this->serve_file($hit, 'STALE');
        }
        $this->may_write = $paths && delonixpe_claim_regen_lock($paths['lock']);
        if (!$this->may_write) {
            if ($hit) { $this->serve_file($hit, 'STALE'); }
            $wait = max(1, min(10, (int) apply_filters('delonixpe_regen_wait_seconds', 3)));
            $deadline = microtime(true) + $wait;
            do {
                usleep(50000);
                $hit = $this->store->get($this->key, false);
                if ($hit) { $this->serve_file($hit); }
            } while (microtime(true) < $deadline);
        }
        $this->store->bump('misses');
        $this->record_diagnostic('MISS', 'cache-entry-missing;device=' . delonixpe_current_device_bucket());
        $this->debug_header('MISS; device=' . delonixpe_current_device_bucket());
        // WordPress owns, opens and closes this buffer. Last in line, so the stored
        // page includes what core and other plugins change in it (since 6.9 core
        // moves late-printed styles into <head> through the same filter).
        add_filter('wp_template_enhancement_output_buffer', array($this, 'capture_callback'), PHP_INT_MAX);
    }

    public function capture_callback($html) {
        $optimized = $this->optimizer->optimize($html);
        if (!$this->key || !$this->may_write) { return $optimized; }
        if (!$this->response_cacheable($optimized)) {
            $this->warm_result('uncacheable');
            $this->store->bump('bypasses');
            $this->record_diagnostic('BYPASS', 'response-' . ($this->bypass_reason ?: 'policy'));
            return $optimized;
        }
        $status = (int) http_response_code();
        $not_found = 404 === $status;
        $tags = $not_found ? array('not-found') : $this->current_tags();
        $decision = $not_found ? DELONIXPE_Cache_Policy::not_found_ttl_decision() : DELONIXPE_Cache_Policy::ttl_decision(
            $this->ttl_context(),
            (int) DELONIXPE_Settings::get('cache_ttl'),
            (int) DELONIXPE_Settings::get('stale_ttl'),
            (bool) DELONIXPE_Settings::get('smart_ttl')
        );
        // An add-on that left work unfinished this render (for example an
        // unindexed stylesheet) shortens the lifetime of this copy.
        $decision = (array) apply_filters('delonixpe_cache_decision', $decision);
        if ($this->donotcache_overridden) {
            $decision['ttl'] = min((int) $decision['ttl'], self::OVERRIDE_MAX_TTL);
            $decision['stale_ttl'] = min((int) $decision['stale_ttl'], 600);
            $decision['reason'] = trim($decision['reason'] . ' donotcache-ignored');
        }
        $ok = $this->store->put($this->key, $optimized, (int) $decision['ttl'], (int) $decision['stale_ttl'], $tags, array(
            'ttl_class' => $decision['class'],
            'ttl_reason' => $decision['reason'],
            'status' => $not_found ? 404 : 200,
            'readiness' => method_exists($this->optimizer, 'last_readiness') ? $this->optimizer->last_readiness() : null,
        ));
        if ($ok) {
            $this->store->bump('writes');
            $this->record_diagnostic('WRITE', 'cache-created;ttl=' . $decision['class'] . ':' . (int) $decision['ttl']);
        } else {
            $this->record_diagnostic('ERROR', 'cache-write-failed');
        }
        return $optimized;
    }

    private function request_cacheable() {
        if (!DELONIXPE_Settings::get('page_cache')) { $this->bypass_reason='disabled'; return false; }
        if (DELONIXPE_Compat::should_avoid_page_cache()) { $this->bypass_reason='foreign-dropin'; return false; }
        if (is_admin() || wp_doing_ajax() || wp_doing_cron() || (defined('REST_REQUEST') && REST_REQUEST)) { $this->bypass_reason='wp-context'; return false; }
        if (is_user_logged_in()) { $this->bypass_reason='logged-in-user'; return false; }
        $security_reason = DELONIXPE_Cache_Key::security_bypass_reason();
        if ($security_reason !== '') { $this->bypass_reason=$security_reason; return false; }
        $cookie_reason = DELONIXPE_Cache_Key::bypass_cookie_reason();
        if ($cookie_reason !== '') { $this->bypass_reason=$cookie_reason; return false; }
        $ua_reason = DELONIXPE_Cache_Key::bypass_user_agent_reason();
        if ($ua_reason !== '') { $this->bypass_reason=$ua_reason; return false; }
        $method = delonixpe_request_method();
        if (!in_array($method, array('GET','HEAD'), true)) { $this->bypass_reason='method'; return false; }
        if (defined('DONOTCACHEPAGE') && DONOTCACHEPAGE) {
            if ('' === $this->donotcache_after) { $this->spot_donotcache(); }
            if ($this->donotcache_ignored()) {
                $this->donotcache_overridden = true;
            } else {
                $this->bypass_reason = 'constant' . ('' !== $this->donotcache_after ? '; set-during ' . $this->donotcache_after : '');
                return false;
            }
        }
        if (is_feed() || is_trackback() || is_robots() || is_search()) { $this->bypass_reason='special'; return false; }
        return true;
    }

    private function response_cacheable($html, $headers = null, $status = null) {
        $headers = is_array($headers) ? $headers : headers_list();
        $status = $status === null ? http_response_code() : (int) $status;
        $decision = DELONIXPE_Cache_Policy::response_decision($html, $status, $headers);
        if (empty($decision['cacheable'])) {
            $this->bypass_reason = isset($decision['reason']) ? (string) $decision['reason'] : 'response-policy';
            return false;
        }
        return true;
    }

    private function ttl_context() {
        $context = array(
            'kind' => 'singular',
            'post_type' => '',
            'modified_gmt' => '',
            'comments_open' => false,
        );
        if (is_front_page()) {
            $context['kind'] = 'home';
            return $context;
        }
        if (is_home() || is_archive()) {
            $context['kind'] = 'archive';
            return $context;
        }
        if (is_singular()) {
            $post = get_queried_object();
            if ($post instanceof WP_Post) {
                $context['post_type'] = $post->post_type;
                $context['modified_gmt'] = $post->post_modified_gmt;
                $context['comments_open'] = comments_open($post->ID);
            }
        }
        return $context;
    }

    /**
     * Tags decide what a content change purges, so they name only what the page
     * shows; see DELONIXPE_Invalidator for the vocabulary. An archive page of a
     * term and a single post that merely displays the term carry different tags,
     * so editing one post removes the term's archive without touching every other
     * post in it.
     */
    private function current_tags() {
        $tags = array();
        if (is_front_page() || is_home()) { $tags[] = 'home'; }
        if (is_archive()) { $tags[] = 'archives'; }
        if (is_post_type_archive()) {
            $type = get_query_var('post_type');
            foreach ((array) $type as $name) { if (is_string($name) && $name !== '') { $tags[] = 'archive:' . sanitize_key($name); } }
        }
        if (is_author()) { $tags[] = 'author:' . (int) get_queried_object_id(); }
        $qid = get_queried_object_id();
        if ($qid && is_singular()) {
            $tags[] = 'post:' . (int) $qid;
        } elseif ($qid && (is_category() || is_tag() || is_tax())) {
            $tags[] = 'termarchive:' . (int) $qid;
        }
        if (is_singular()) {
            global $post;
            if ($post instanceof WP_Post) {
                $tags[] = 'type:' . $post->post_type;
                // get_the_terms() reads the term cache the main query already primed;
                // wp_get_object_terms() issued a fresh query per taxonomy per render.
                foreach (get_object_taxonomies($post->post_type, 'objects') as $tax => $object) {
                    if (empty($object->public)) { continue; }
                    $terms = get_the_terms($post, $tax);
                    if (is_array($terms)) { foreach ($terms as $term) { $tags[] = 'term:' . (int) $term->term_id; } }
                }
            }
        }
        return array_values(array_unique($tags));
    }

    /**
     * A request the early cache handed to the bot puzzle, which let it through.
     * The cached file is served now, before themes and init run, so a visitor the
     * puzzle accepts costs a plugin bootstrap instead of a full render.
     */
    public function serve_after_gate() {
        if (!defined('DELONIXPE_EARLY_GATE_DEFERRED') || defined('DELONIXPE_REGEN_LOCK')) { return; }
        $key = (string) DELONIXPE_EARLY_GATE_DEFERRED;
        if (!delonixpe_cache_id_is_valid($key) || (defined('DONOTCACHEPAGE') && DONOTCACHEPAGE)) { return; }
        $hit = $this->store->get($key, true);
        if (!$hit) { return; }
        if (!empty($hit['meta']['stale'])) {
            if (delonixpe_server_text('HTTP_X_DELONIXPE_WARMUP') !== '') {
                $paths = $this->store->paths($key);
                if ($paths && delonixpe_claim_regen_lock($paths['lock'])) {
                    define('DELONIXPE_REGEN_LOCK', $paths['lock']);
                    return; // Background warmer regenerates the stale entry.
                }
            } else {
                $revalidate_url = !empty($hit['meta']['url']) ? (string) $hit['meta']['url'] : home_url(delonixpe_current_url_path());
                $revalidate_device = !empty($hit['meta']['device']) ? (string) $hit['meta']['device'] : delonixpe_current_device_bucket();
                delonixpe_enqueue_revalidate($key, $revalidate_url, $revalidate_device);
            }
        }
        $this->store->bump('hits');
        $this->serve_file($hit, empty($hit['meta']['stale']) ? 'HIT-GATED' : 'STALE-GATED');
    }

    private function serve_file($hit, $label = 'HIT-FALLBACK') {
        $meta = isset($hit['meta']) && is_array($hit['meta']) ? $hit['meta'] : array();
        $status = isset($meta['status']) ? (int) $meta['status'] : 200;
        $encoding = !empty($hit['encoding']) ? (string) $hit['encoding'] : '';
        if (!headers_sent()) {
            if ($status !== 200) { status_header($status); }
            header('Content-Type: text/html; charset=' . get_bloginfo('charset'));
            delonixpe_send_page_cache_validators($meta, $label, null, $encoding);
            if ($status === 200 && delonixpe_if_none_match(delonixpe_representation_etag($meta, $encoding))) {
                http_response_code(304);
                exit;
            }
            if ($encoding !== '') { header('Content-Encoding: ' . $encoding); }
        }
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Body is a full cached HTML page generated by WordPress.
        if (delonixpe_request_method() !== 'HEAD') { echo $hit['body']; }
        exit;
    }

    /**
     * Per-request diagnostics cost a file read and often a write on every miss and
     * bypass, which is the traffic that is already expensive. They are recorded
     * when diagnostics are switched on; writes and errors are always kept because
     * they happen once per cache entry.
     */
    private function record_diagnostic($status, $reason) {
        if (!in_array($status, array('WRITE', 'ERROR'), true) && !DELONIXPE_Settings::get('debug_headers')) { return; }
        if (method_exists($this->store, 'record_diagnostic')) {
            $this->store->record_diagnostic(delonixpe_current_url_path(), $status, $reason);
        }
    }

    private function warm_result($result) {
        if (delonixpe_server_text('HTTP_X_DELONIXPE_WARMUP') !== '' && !headers_sent()) {
            header('X-DelonixPE-Warm-Result: ' . $result);
        }
    }

    private function debug_header($value) {
        if (!headers_sent()) {
            header('Server-Timing: delonixpe;desc="' . preg_replace('/[^A-Z0-9; _()+-]/i','', $value) . '"', false);
            if (DELONIXPE_Settings::get('debug_headers')) { header('X-DelonixPE-Cache: ' . $value); }
        }
    }

    public function release_regen_lock() {
        if (defined('DELONIXPE_REGEN_LOCK') && DELONIXPE_REGEN_LOCK) { delonixpe_release_regen_lock(DELONIXPE_REGEN_LOCK); }
    }
}
