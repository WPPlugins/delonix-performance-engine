<?php
if (!defined('ABSPATH')) { exit; }
// phpcs:disable WordPress.WP.AlternativeFunctions -- page-cache hot path; WP_Filesystem is not available or too slow on front-end requests.

require_once __DIR__ . '/class-delonixpe-preload-queue.php';
require_once __DIR__ . '/class-delonixpe-preload-sources.php';

/**
 * Background cache warming.
 *
 * Every warm request is a full render of a page on this same server, so the
 * warmer is the one part of the plugin that can turn a cron tick into a CPU
 * spike. It therefore renders one page at a time, skips anything already
 * cached, and stops at a fixed time and render budget. Pages it does not reach
 * are simply rendered by their next visitor.
 *
 * URLs wait in a database queue (DELONIXPE_Preload_Queue). A WP-Cron runner takes
 * a small batch each minute, renders every active device bucket that has no
 * fresh copy, and backs off when the server is busy.
 */
class DELONIXPE_Warmer {
    /** Legacy option name retained for compatibility; locking now uses flock. */
    const LOCK_KEY = 'delonixpe_warmer_lock';

    /** Seconds after which a lock from a crashed job no longer blocks the next one. */
    const LOCK_TTL = 120;

    /** Wall-clock budget for one warm job. */
    const TIME_BUDGET = 20;

    /** Maximum full renders one job may trigger. */
    const RENDER_BUDGET = 12;

    /** Legacy event ('default', 'home' or a post id): kept so already scheduled events still work. */
    const EVENT = 'delonixpe_warm_cache_event';

    /** Recurring (every minute) and one-off runner events. */
    const RUN_HOOK  = 'delonixpe_preload_run';
    const KICK_HOOK = 'delonixpe_preload_kick';

    /** Single event that loads the sitemaps and home page links. */
    const SEED_HOOK = 'delonixpe_preload_seed';

    const SCHEDULE = 'delonixpe_minute';

    /** Wall-clock budget for one preload run. */
    const PRELOAD_TIME_BUDGET = 15;

    const BATCH = 3;

    /** Paths purged during this request, queued once at shutdown. */
    private static $purged_paths = array();
    private static $purged_hooked = false;

    public function boot() {
        add_action(self::EVENT, array($this, 'run'), 10, 1);
        add_action(self::RUN_HOOK, array(__CLASS__, 'run_queue'));
        add_action(self::KICK_HOOK, array(__CLASS__, 'run_queue'));
        add_action(self::SEED_HOOK, array(__CLASS__, 'seed'));
        add_action('delonixpe_path_purged', array(__CLASS__, 'on_path_purged'), 10, 1);
        add_filter('cron_schedules', array(__CLASS__, 'cron_schedules'));
        add_action('init', array(__CLASS__, 'ensure_cron'), 20);
    }

    public static function cron_schedules($schedules) {
        $schedules = is_array($schedules) ? $schedules : array();
        $schedules[self::SCHEDULE] = array('interval' => 60, 'display' => 'Every minute (Delonix preload)');
        return $schedules;
    }

    /** Keeps the minute runner scheduled while warmup or page-cache revalidation is on. */
    public static function ensure_cron() {
        if (!self::enabled()) {
            if (function_exists('wp_clear_scheduled_hook')) {
                wp_clear_scheduled_hook(self::KICK_HOOK);
                wp_clear_scheduled_hook(self::SEED_HOOK);
                if (!self::revalidate_enabled()) {
                    wp_clear_scheduled_hook(self::RUN_HOOK);
                }
            }
            if (!self::revalidate_enabled()) {
                return;
            }
        }
        if (function_exists('wp_schedule_event') && function_exists('wp_next_scheduled') && !wp_next_scheduled(self::RUN_HOOK)) {
            wp_schedule_event(time() + 60, self::SCHEDULE, self::RUN_HOOK);
        }
    }

    /** Run the queue soon, once. An earlier pending kick is kept. */
    public static function schedule_kick($delay = 5) {
        if (!self::enabled()) { return; }
        self::ensure_cron();
        $target   = time() + max(1, (int) $delay);
        $existing = wp_next_scheduled(self::KICK_HOOK);
        if ($existing && (int) $existing <= $target + 2) { return; }
        if ($existing) { wp_unschedule_event((int) $existing, self::KICK_HOOK); }
        wp_schedule_single_event($target, self::KICK_HOOK);
    }

    /** Load sitemaps and home links in their own event, never inline on a page request. */
    public static function schedule_seed($delay = 5) {
        if (!self::enabled()) { return; }
        if (wp_next_scheduled(self::SEED_HOOK)) { return; }
        wp_schedule_single_event(time() + max(1, (int) $delay), self::SEED_HOOK);
    }

    /** Queue a path that was just purged, once per request, at shutdown. */
    public static function on_path_purged($path = '') {
        if (!self::enabled() || !is_string($path) || $path === '') { return; }
        $path = delonixpe_normalize_path($path);
        if (count(self::$purged_paths) >= 200) { return; } // A mass purge is purge_all, which re-seeds everything.
        self::$purged_paths[$path] = true;
        if (!self::$purged_hooked && function_exists('add_action')) {
            self::$purged_hooked = true;
            add_action('shutdown', array(__CLASS__, 'flush_purged'));
        }
    }

    public static function flush_purged() {
        $paths = array_keys(self::$purged_paths);
        self::$purged_paths = array();
        if (!$paths || !self::enabled()) { return 0; }
        $urls = array();
        foreach ($paths as $path) {
            // Feeds are purged for correctness but never page-cached, so warming them is wasted work.
            if (preg_match('#/feed/(?:[a-z0-9_-]+/)?$#i', $path)) { continue; }
            $urls[] = home_url($path);
        }
        DELONIXPE_Preload_Queue::ensure_table();
        $added = DELONIXPE_Preload_Queue::add($urls, 2);
        if ($added) { self::schedule_kick(5); }
        return $added;
    }

    public static function user_agent_for_device($device) {
        $agents = array(
            'desktop' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/128 Safari/537.36',
            'tablet'  => 'Mozilla/5.0 (Linux; Android 14; SM-X710) AppleWebKit/537.36 Chrome/128 Safari/537.36',
            'mobile'  => 'Mozilla/5.0 (Linux; Android 14; Pixel 8 Pro) AppleWebKit/537.36 Chrome/128 Mobile Safari/537.36',
        );
        return isset($agents[$device]) ? $agents[$device] : $agents['desktop'];
    }

    /**
     * Buckets warmed in the background. Tablets are a small share of traffic on
     * most sites; their copy is rendered by the first tablet visitor instead of
     * costing a render on every warm cycle.
     *
     * @return string[]
     */
    public static function devices() {
        $devices = apply_filters('delonixpe_warm_devices', array('mobile', 'desktop'));
        $devices = array_values(array_intersect(array('mobile', 'desktop', 'tablet'), (array) $devices));
        return $devices ? $devices : array('mobile', 'desktop');
    }

    /**
     * One blocking request. Non-blocking fan-out looked cheap from the cron side,
     * but each request is a full render on this server, and firing dozens at once
     * occupied every PHP worker and stalled real visitors.
     */
    public static function warm_url_device($url, $device, $timeout = 10, $extra_headers = array()) {
        $device     = in_array($device, array('desktop', 'tablet', 'mobile'), true) ? $device : 'desktop';
        $user_agent = self::user_agent_for_device($device);
        $headers    = array(
            'X-DelonixPE-Warmup' => '1',
            'X-DelonixPE-Device' => $device,
            'Sec-CH-UA-Mobile'   => ( 'mobile' === $device ) ? '?1' : '?0',
            'User-Agent'         => $user_agent,
        );
        if (is_array($extra_headers)) {
            foreach ($extra_headers as $k => $v) {
                if (is_string($k) && '' !== $k) { $headers[$k] = (string) $v; }
            }
        }
        return wp_remote_get($url, array(
            'timeout'     => max(1, (int) $timeout),
            'redirection' => 0,
            'headers'     => $headers,
            'user-agent'  => $user_agent,
            'sslverify'   => apply_filters('https_local_ssl_verify', false), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core/WPML filter, not ours.
        ));
    }

    /** True when an unexpired copy of $url already exists for $device. */
    public static function is_cached($url, $device, $store = null) {
        if (!class_exists('DELONIXPE_Cache_Key') || !class_exists('DELONIXPE_Cache_Store')) { return false; }
        $key = DELONIXPE_Cache_Key::build_for($url, $device);
        if (!$key) { return true; } // Not cacheable at all: warming it would be a wasted render.
        $store = $store instanceof DELONIXPE_Cache_Store ? $store : new DELONIXPE_Cache_Store();
        return (bool) $store->get($key, false);
    }

    public static function schedule_home_buckets( $delay = 5 ) {
        if ( ! self::enabled() ) {
            return;
        }
        $delay    = max( 1, (int) $delay );
        $target   = time() + $delay;
        $existing = wp_next_scheduled( 'delonixpe_warm_cache_event', array( 'home' ) );
        if ( $existing && (int) $existing > ( $target + 2 ) ) {
            wp_unschedule_event( (int) $existing, 'delonixpe_warm_cache_event', array( 'home' ) );
            $existing = false;
        }
        if ( ! $existing ) {
            wp_schedule_single_event( $target, 'delonixpe_warm_cache_event', array( 'home' ) );
        }
    }

    public static function schedule_default($delay = 15) {
        if (!self::enabled()) { return; }
        $delay    = max(1, (int) $delay);
        $target   = time() + $delay;
        $existing = wp_next_scheduled('delonixpe_warm_cache_event', array('default'));
        if ($existing && (int) $existing > ($target + 2)) {
            wp_unschedule_event((int) $existing, 'delonixpe_warm_cache_event', array('default'));
            $existing = false;
        }
        if (!$existing) {
            wp_schedule_single_event($target, 'delonixpe_warm_cache_event', array('default'));
        }
    }

    /** A changed post goes to the front of the queue: its permalink, priority 1. */
    public static function schedule_for_post($post_id) {
        if (!self::enabled()) { return; }
        $post_id = (int) $post_id;
        if ($post_id <= 0) { return; }
        if (function_exists('get_post_status') && get_post_status($post_id) !== 'publish') { return; }
        $url = get_permalink($post_id);
        if (!$url) { return; }
        DELONIXPE_Preload_Queue::ensure_table();
        if (DELONIXPE_Preload_Queue::add(array($url), 1)) { self::schedule_kick(5); }
    }

    /** URLs a warm target covers, most valuable first. */
    public static function urls_for_target($target) {
        $urls = array(home_url('/'));
        if ($target === 'home') { return $urls; }
        if ($target !== 'default' && ctype_digit((string) $target)) {
            $url = get_permalink((int) $target);
            if ($url) { $urls[] = $url; }
            return array_values(array_unique($urls));
        }
        $limit = min(20, max(1, (int) DELONIXPE_Settings::get('warmup_limit', 20)));
        $types = function_exists('get_post_types') ? array_values(array_diff(get_post_types(array('public' => true), 'names'), array('attachment'))) : array('post', 'page');
        if (!$types) { $types = array('post', 'page'); }
        $ids   = get_posts(array(
            'post_type'     => $types,
            'post_status'   => 'publish',
            'numberposts'   => $limit,
            'orderby'       => 'modified',
            'order'         => 'DESC',
            'fields'        => 'ids',
            'no_found_rows' => true,
        ));
        foreach ((array) $ids as $id) {
            $u = get_permalink($id);
            if ($u) { $urls[] = $u; }
        }
        return array_values(array_unique($urls));
    }

    /** Warming is opt-in; with it off nothing is scheduled and nothing is requested. */
    public static function enabled() {
        return DELONIXPE_Settings::get('warmup_enabled') && DELONIXPE_Settings::get('page_cache');
    }

    /** Background revalidation of stale entries runs whenever page caching is on. */
    public static function revalidate_enabled() {
        return (bool) DELONIXPE_Settings::get('page_cache');
    }

    /**
     * Handler of the legacy warm event. 'home' renders the home page's buckets
     * right away (one page, used on a fresh install); a post id queues that
     * post's permalink; 'default' queues the home page and recent posts, then
     * loads sitemaps and home links in a separate event.
     */
    public function run($target = 'default') {
        if (!self::enabled()) { return; }
        if ($target === 'home') {
            if (!self::lock()) { return; }
            try {
                self::warm_urls(self::urls_for_target('home'));
            } finally {
                self::unlock();
            }
            return;
        }
        DELONIXPE_Preload_Queue::ensure_table();
        if ($target !== 'default' && ctype_digit((string) $target)) {
            self::schedule_for_post((int) $target);
            return;
        }
        $urls = self::urls_for_target('default');
        $home = array_shift($urls);
        DELONIXPE_Preload_Queue::add(array($home), 2);
        DELONIXPE_Preload_Queue::add($urls, 4);
        self::schedule_seed(5);
        self::schedule_kick(10);
    }

    /** Non-blocking, process-owned lock shared by cron, recovery and CLI. */
    private static $runner_handle;
    private static function lock() {
        if (self::$runner_handle) { return false; }
        $fh = delonixpe_control_open('preload.lock');
        if (!$fh) { return false; }
        if (!flock($fh, LOCK_EX | LOCK_NB)) { fclose($fh); return false; }
        self::$runner_handle = $fh;
        return true;
    }

    private static function unlock() {
        if (self::$runner_handle) { flock(self::$runner_handle, LOCK_UN); fclose(self::$runner_handle); self::$runner_handle = null; }
    }

    /** Queue the home page, its links and the sitemaps. Returns URLs submitted. */
    public static function seed() {
        if (!self::enabled()) { return 0; }
        DELONIXPE_Preload_Queue::ensure_table();
        $deadline = microtime(true) + 40;
        $added  = DELONIXPE_Preload_Queue::add(array(home_url('/')), 2);
        $added += DELONIXPE_Preload_Queue::add(DELONIXPE_Preload_Sources::home_page_links(), 3);
        $added += DELONIXPE_Preload_Queue::add(DELONIXPE_Preload_Sources::sitemap_urls($deadline), 5);
        self::schedule_kick(5);
        return $added;
    }

    public static function recover_seed($deadline) {
        if (!self::enabled() || microtime(true) + 1 >= $deadline || !self::lock()) { return; }
        try {
            if (!DELONIXPE_Preload_Queue::ensure_table()) { return; }
            $state = get_option('delonixpe_seed_recovery', array());
            if (!$state) {
                DELONIXPE_Preload_Queue::add(self::urls_for_target('default'), 2);
                $state = array('pending' => DELONIXPE_Preload_Sources::sitemap_candidates(), 'seen' => array(), 'urls' => 0);
            }
            if (!empty($state['remaining'])) {
                $state['urls'] += DELONIXPE_Preload_Queue::add(array_splice($state['remaining'], 0, 100), 5);
                update_option('delonixpe_seed_recovery', $state, false);
                return;
            }
            if (!$state['pending'] || $state['urls'] >= 5000) { return; }
            $url = $state['pending'][0];
            $body = DELONIXPE_Preload_Sources::fetch($url, $deadline);
            if ($body === null) {
                $state['attempts'] = isset($state['attempts']) ? $state['attempts'] + 1 : 1;
                if ($state['attempts'] >= 3) { array_shift($state['pending']); $state['attempts'] = 0; }
                update_option('delonixpe_seed_recovery', $state, false);
                return;
            }
            $state['attempts'] = 0;
            array_shift($state['pending']);
            $state['seen'][] = $url;
            $parsed = DELONIXPE_Preload_Sources::parse_sitemap($body);
            if ($parsed['type'] === 'index') {
                foreach ($parsed['locs'] as $child) {
                    if (count($state['seen']) + count($state['pending']) >= 60) { break; }
                    if (delonixpe_url_path_on_site($child) !== null && !in_array($child, $state['seen'], true) && !in_array($child, $state['pending'], true)) { $state['pending'][] = $child; }
                }
            } elseif ($parsed['type'] === 'urlset') {
                $urls = array_slice($parsed['locs'], 0, max(0, 5000 - $state['urls']));
                // Small SQL chunks fit within the recovery budget; unfinished URLs persist.
                $state['urls'] += DELONIXPE_Preload_Queue::add(array_slice($urls, 0, 100), 5);
                $state['remaining'] = array_slice($urls, 100);
            }
            update_option('delonixpe_seed_recovery', $state, false);
        } finally { self::unlock(); }
    }

    /** Hook callback for the minute and kick events. */
    public static function run_queue() {
        self::run_batch();
    }

    public static function cpu_count() {
        static $count = null;
        if ($count !== null) { return $count; }
        $count = 0;
        $info = delonixpe_read('/proc/cpuinfo');
        if (is_string($info) && $info !== '') { $count = preg_match_all('/^processor\s*:/m', $info); }
        $count = (int) apply_filters('delonixpe_cpu_count', $count);
        if ($count < 1) { $count = 2; }
        return $count;
    }

    /** True when the 1-minute load average is above the ceiling (cores x 1.5 unless filtered). */
    public static function overloaded() {
        if (!function_exists('sys_getloadavg')) { return false; }
        $load = sys_getloadavg();
        if (!is_array($load) || !isset($load[0])) { return false; }
        $max = (float) apply_filters('delonixpe_preload_max_load', self::cpu_count() * 1.5);
        return (float) $load[0] > $max;
    }

    /**
     * Work one batch off the queue.
     *
     * @return array{claimed:int,completed:int,failed:int,renders:int,stopped:string}
     */
    public static function run_batch($batch = null, $time_budget = null) {
        $stats = array('claimed' => 0, 'completed' => 0, 'failed' => 0, 'skipped' => 0, 'renders' => 0, 'stopped' => '');
        if (!self::enabled()) {
            if (!self::revalidate_enabled()) {
                if (function_exists('wp_clear_scheduled_hook')) { wp_clear_scheduled_hook(self::RUN_HOOK); }
                $stats['stopped'] = 'disabled';
                return $stats;
            }
            if (!function_exists('delonixpe_revalidate_has_pending') || !delonixpe_revalidate_has_pending()) {
                $stats['stopped'] = 'idle';
                return $stats;
            }
            return self::run_revalidate_batch($batch, $time_budget);
        }
        update_option('delonixpe_preload_last_run', time(), false);
        if (self::overloaded()) { $stats['stopped'] = 'load'; return $stats; }
        if (!self::lock()) { $stats['stopped'] = 'locked'; return $stats; }
        try {
            if (!DELONIXPE_Preload_Queue::ensure_table()) { $stats['stopped'] = 'database'; return $stats; }
            if (function_exists('delonixpe_revalidate_has_pending') && delonixpe_revalidate_has_pending()) {
                $pending = delonixpe_drain_revalidate(50);
                $revalidate_urls = array();
                foreach ($pending as $item) {
                    if (!empty($item['url'])) { $revalidate_urls[] = $item['url']; }
                }
                if ($revalidate_urls) {
                    DELONIXPE_Preload_Queue::add($revalidate_urls, 1);
                }
            }
            $batch  = max(1, (int) ($batch === null ? apply_filters('delonixpe_preload_batch', self::BATCH) : $batch));
            $budget = max(1, (int) ($time_budget === null ? self::PRELOAD_TIME_BUDGET : $time_budget));
            $limit  = (int) ini_get('max_execution_time');
            if ($limit > 0) { $budget = max(1, min($budget, $limit - 5)); }
            $deadline = microtime(true) + $budget;
            $delay_ms = max(0, (int) apply_filters('delonixpe_preload_delay_ms', 800));
            $store    = class_exists('DELONIXPE_Cache_Store') ? new DELONIXPE_Cache_Store() : null;
            $devices  = self::devices();
            $exclusions = (array) DELONIXPE_Settings::get('warmup_exclusions', array());

            $rows = DELONIXPE_Preload_Queue::claim($batch);
            $stats['claimed'] = count($rows);
            $unworked = array();
            foreach ($rows as $row) { $unworked[(int) $row['id']] = true; }
            $requested = false;
            foreach ($rows as $row) {
                if (microtime(true) >= $deadline) { $stats['stopped'] = 'time'; break; }
                if (self::overloaded()) { $stats['stopped'] = 'load'; break; }
                $id  = (int) $row['id'];
                $url = (string) $row['url'];
                unset($unworked[$id]);
                $parts = wp_parse_url($url);
                $path  = delonixpe_normalize_path(is_array($parts) && isset($parts['path']) ? $parts['path'] : '/');
                if ($exclusions && delonixpe_url_matches_any($path, is_array($parts) && isset($parts['query']) ? (string) $parts['query'] : '', $exclusions)) {
                    DELONIXPE_Preload_Queue::skip($id, 'excluded');
                    $stats['skipped']++;
                    continue;
                }
                $error = '';
                $deferred = false;
                $skipped = false;
                foreach ($devices as $device) {
                    if (!DELONIXPE_Cache_Key::build_for($url, $device)) { $skipped = true; continue; }
                    if (self::is_cached($url, $device, $store)) { continue; }
                    $pause = $requested ? $delay_ms / 1000 : 0;
                    if (microtime(true) + $pause + 1 >= $deadline) { $deferred = true; break; }
                    if ($pause > 0) { usleep((int) ($pause * 1000000)); }
                    if (microtime(true) + 1 >= $deadline) { $deferred = true; break; }
                    $remaining = (int) floor($deadline - microtime(true));
                    $response  = self::warm_url_device($url, $device, max(1, min(10, $remaining)));
                    $requested = true;
                    $stats['renders']++;
                    if (is_wp_error($response)) { $error = $device . ': ' . $response->get_error_message(); break; }
                    $code = is_array($response) && isset($response['response']['code']) ? (int) $response['response']['code'] : 0;
                    if ($code < 200 || $code >= 300) { $error = $device . ': HTTP ' . $code; break; }
                    if (wp_remote_retrieve_header($response, 'x-delonixpe-warm-result') === 'uncacheable') { $skipped = true; continue; }
                    if (!self::is_cached($url, $device, $store)) { $error = $device . ': cache-not-created'; break; }
                }
                if ($deferred) {
                    $unworked[$id] = true;
                    $stats['stopped'] = 'time';
                    break;
                }
                if ($error === '' && $skipped) {
                    DELONIXPE_Preload_Queue::skip($id, 'uncacheable');
                    $stats['skipped']++;
                } elseif ($error === '') {
                    DELONIXPE_Preload_Queue::complete($id);
                    $stats['completed']++;
                } else {
                    DELONIXPE_Preload_Queue::fail($id, $error);
                    $stats['failed']++;
                }
            }
        } finally {
            if (!empty($unworked)) { DELONIXPE_Preload_Queue::release(array_keys($unworked)); }
            self::unlock();
        }
        return $stats;
    }

    /**
     * Revalidate stale cache entries queued by visitors when full warmup is off.
     *
     * @return array{claimed:int,completed:int,failed:int,skipped:int,renders:int,stopped:string}
     */
    private static function run_revalidate_batch($batch = null, $time_budget = null) {
        $stats = array('claimed' => 0, 'completed' => 0, 'failed' => 0, 'skipped' => 0, 'renders' => 0, 'stopped' => '');
        if (self::overloaded()) { $stats['stopped'] = 'load'; return $stats; }
        if (!self::lock()) { $stats['stopped'] = 'locked'; return $stats; }
        $unworked = array();
        try {
            $batch  = max(1, (int) ($batch === null ? apply_filters('delonixpe_preload_batch', self::BATCH) : $batch));
            $budget = max(1, (int) ($time_budget === null ? self::PRELOAD_TIME_BUDGET : $time_budget));
            $limit  = (int) ini_get('max_execution_time');
            if ($limit > 0) { $budget = max(1, min($budget, $limit - 5)); }
            $deadline   = microtime(true) + $budget;
            $delay_ms   = max(0, (int) apply_filters('delonixpe_preload_delay_ms', 800));
            $store      = class_exists('DELONIXPE_Cache_Store') ? new DELONIXPE_Cache_Store() : null;
            $exclusions = (array) DELONIXPE_Settings::get('warmup_exclusions', array());

            $items = delonixpe_drain_revalidate($batch);
            $stats['claimed'] = count($items);
            foreach ($items as $idx => $item) { $unworked[$idx] = $item; }
            $requested = false;
            foreach ($items as $idx => $item) {
                if (microtime(true) >= $deadline) { $stats['stopped'] = 'time'; break; }
                if (self::overloaded()) { $stats['stopped'] = 'load'; break; }
                unset($unworked[$idx]);
                $url = (string) $item['url'];
                $parts = wp_parse_url($url);
                $path  = delonixpe_normalize_path(is_array($parts) && isset($parts['path']) ? $parts['path'] : '/');
                if ($exclusions && delonixpe_url_matches_any($path, is_array($parts) && isset($parts['query']) ? (string) $parts['query'] : '', $exclusions)) {
                    $stats['skipped']++;
                    continue;
                }
                $device = in_array($item['device'], array('desktop', 'tablet', 'mobile'), true) ? $item['device'] : '';
                $devices = $device !== '' ? array($device) : self::devices();
                $deferred = false;
                $ok = true;
                foreach ($devices as $dev) {
                    if (!DELONIXPE_Cache_Key::build_for($url, $dev)) { continue; }
                    if (self::is_cached($url, $dev, $store)) { continue; }
                    $pause = $requested ? $delay_ms / 1000 : 0;
                    if (microtime(true) + $pause + 1 >= $deadline) { $deferred = true; break; }
                    if ($pause > 0) { usleep((int) ($pause * 1000000)); }
                    if (microtime(true) + 1 >= $deadline) { $deferred = true; break; }
                    $remaining = (int) floor($deadline - microtime(true));
                    $response  = self::warm_url_device($url, $dev, max(1, min(10, $remaining)));
                    $requested = true;
                    $stats['renders']++;
                    if (is_wp_error($response)) { $ok = false; break; }
                    $code = is_array($response) && isset($response['response']['code']) ? (int) $response['response']['code'] : 0;
                    if ($code < 200 || $code >= 300) { $ok = false; break; }
                }
                if ($deferred) {
                    $unworked[$idx] = $item;
                    $stats['stopped'] = 'time';
                    break;
                }
                if ($ok) { $stats['completed']++; } else { $stats['failed']++; }
            }
        } finally {
            foreach ($unworked as $item) {
                $key = !empty($item['key']) ? $item['key'] : ($item['url'] . '|' . $item['device']);
                delonixpe_enqueue_revalidate($key, $item['url'], $item['device']);
            }
            self::unlock();
        }
        return $stats;
    }

    /**
     * Render each (url, device) pair that has no fresh copy, one at a time, until
     * the time or render budget runs out.
     *
     * @return int Number of renders triggered.
     */
    public static function warm_urls($urls, $render_budget = self::RENDER_BUDGET, $time_budget = self::TIME_BUDGET) {
        if (!self::enabled()) { return 0; }
        $deadline = microtime(true) + max(1, (int) $time_budget);
        $store    = class_exists('DELONIXPE_Cache_Store') ? new DELONIXPE_Cache_Store() : null;
        $renders  = 0;
        $exclusions = (array) DELONIXPE_Settings::get('warmup_exclusions', array());
        foreach (array_values(array_unique((array) $urls)) as $url) {
            $parts = wp_parse_url((string) $url);
            if ($exclusions && delonixpe_url_matches_any(delonixpe_normalize_path(isset($parts['path']) ? $parts['path'] : '/'), isset($parts['query']) ? (string) $parts['query'] : '', $exclusions)) { continue; }
            foreach (self::devices() as $device) {
                if ($renders >= $render_budget || microtime(true) >= $deadline) { return $renders; }
                if (self::is_cached($url, $device, $store)) { continue; }
                $remaining = (int) floor($deadline - microtime(true));
                self::warm_url_device($url, $device, max(1, min(10, $remaining)));
                $renders++;
            }
        }
        return $renders;
    }
}
