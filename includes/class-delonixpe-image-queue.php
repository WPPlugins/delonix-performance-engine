<?php
if (!defined('ABSPATH')) { exit; }
// phpcs:disable WordPress.WP.AlternativeFunctions -- cache and image files under wp-content are written directly for atomic renames and locking.

/**
 * The single background queue for image optimization.
 *
 * Every request path (page renders, RUM beacons, uploads, the media batch) only
 * calls enqueue(). Nothing encodes on a visitor's request and nothing writes the
 * WP-Cron option per visit.
 *
 * One job per source file: queue/<sha1(file)>.json, created with fopen('x').
 * Twenty concurrent visitors asking for the same image produce exactly one job;
 * the others see the file and stop. One runner processes jobs under a flock()
 * that the operating system releases if the process dies, so two runners never
 * encode at once and a crash can never leave the queue locked.
 *
 * A job is claimed (attempts + 1, written to disk) before it is encoded. A job
 * whose process dies -- memory limit, time limit, an encoder crash on a huge
 * image -- has still used an attempt, and after MAX_ATTEMPTS the image is
 * recorded as failed in the ledger and never queued again. That is what ends the
 * crash -> re-queue -> crash loop.
 */
class DELONIXPE_Image_Queue {
    const HOOK = 'delonixpe_image_queue_run';
    const MAX_ATTEMPTS = 3;
    const MAX_REQUESTERS = 5;

    /** Files already handled in this request, so a page with the same image twice costs one stat. */
    private static $seen = array();

    public function boot() {
        add_action(self::HOOK, array(__CLASS__, 'run'));
    }

    public static function dir() {
        return WP_CONTENT_DIR . '/cache/delonix-performance/queue';
    }

    /**
     * Locks live beside the jobs, not in locks/: a full cache purge renames
     * locks/ away, which would let a second runner take a fresh lock while the
     * first still held the old one.
     */
    private static function lock_dir() {
        return self::dir() . '/.locks';
    }

    public static function job_path($file) {
        return self::dir() . '/' . sha1((string) $file) . '.json';
    }

    /**
     * Queue a local image file. Returns true when the image is (now) queued.
     *
     * @param string $file      Absolute path of the source image.
     * @param int    $max_width Widest slot the image needs a width ladder for (0 = full-size variants only).
     * @param string $path      Page path that asked, so its cached copy can be refreshed afterwards.
     * @param string $device    Device bucket of that page.
     * @param bool   $heavy     Expensive encode: at most one per runner pass.
     */
    public static function enqueue($file, $max_width = 0, $path = '', $device = '', $heavy = false) {
        $file = (string) $file;
        if ($file === '' || !is_file($file)) { return false; }
        $max_width = max(0, (int) $max_width);
        $memo = $file . '|' . $max_width;
        if (isset(self::$seen[$memo])) { return self::$seen[$memo]; }
        if (count(self::$seen) > 500) { self::$seen = array(); }

        $dir = self::dir();
        if (!is_dir($dir) && !wp_mkdir_p($dir)) { return self::$seen[$memo] = false; }
        $job_file = self::job_path($file);
        $requester = $path !== '' ? array('path' => delonixpe_normalize_path($path), 'device' => (string) $device) : null;

        $handle = delonixpe_open($job_file, 'x');
        if ($handle) {
            $job = array(
                'file' => $file, 'max_width' => $max_width, 'heavy' => (bool) $heavy, 'attempts' => 0,
                'requesters' => $requester ? array($requester) : array(), 'created' => time(),
            );
            fwrite($handle, wp_json_encode($job));
            fclose($handle);
            self::schedule_runner();
            return self::$seen[$memo] = true;
        }

        // Already queued by someone else. Only widen it when this request needs
        // more than the job asks for; the common case is a read and nothing else.
        $job = self::read($job_file);
        if (is_array($job) && ($max_width > (int) $job['max_width'] || ($heavy && empty($job['heavy'])) || ($requester && count($job['requesters']) < self::MAX_REQUESTERS && !in_array($requester, $job['requesters'], true)))) {
            self::update($job_file, static function ($job) use ($max_width, $heavy, $requester) {
                $job['max_width'] = max((int) $job['max_width'], $max_width);
                $job['heavy'] = !empty($job['heavy']) || $heavy;
                if ($requester && count($job['requesters']) < self::MAX_REQUESTERS && !in_array($requester, $job['requesters'], true)) {
                    $job['requesters'][] = $requester;
                }
                return $job;
            });
        }
        return self::$seen[$memo] = true;
    }

    /** One runner event at a time; only touches the cron option when none exists. */
    public static function schedule_runner($delay = 5) {
        if (!function_exists('wp_next_scheduled') || !function_exists('wp_schedule_single_event')) { return; }
        if (!wp_next_scheduled(self::HOOK)) {
            wp_schedule_single_event(time() + max(1, (int) $delay), self::HOOK);
        }
    }

    public static function read($job_file) {
        $raw = delonixpe_read($job_file);
        $job = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($job) || empty($job['file'])) { return null; }
        $job['max_width'] = (int) delonixpe_array_get($job, 'max_width', 0);
        $job['attempts'] = (int) delonixpe_array_get($job, 'attempts', 0);
        $job['requesters'] = array_values((array) delonixpe_array_get($job, 'requesters', array()));
        return $job;
    }

    /** Read-modify-write a job under an exclusive lock on the job file itself. */
    private static function update($job_file, $mutate) {
        $handle = delonixpe_open($job_file, 'c+');
        if (!$handle) { return null; }
        $job = null;
        if (flock($handle, LOCK_EX)) {
            $raw = stream_get_contents($handle);
            $job = is_string($raw) ? json_decode($raw, true) : null;
            if (is_array($job) && !empty($job['file'])) {
                $job['requesters'] = array_values((array) delonixpe_array_get($job, 'requesters', array()));
                $job['max_width'] = (int) delonixpe_array_get($job, 'max_width', 0);
                $job['attempts'] = (int) delonixpe_array_get($job, 'attempts', 0);
                $job = $mutate($job);
                ftruncate($handle, 0);
                rewind($handle);
                fwrite($handle, wp_json_encode($job));
                fflush($handle);
            } else {
                $job = null;
            }
            flock($handle, LOCK_UN);
        }
        fclose($handle);
        return $job;
    }

    /** @return string[] Job files, oldest first. */
    public static function jobs() {
        $files = glob(self::dir() . '/*.json') ?: array();
        usort($files, static function ($a, $b) { return (int) delonixpe_mtime($a) <=> (int) delonixpe_mtime($b); });
        return $files;
    }

    public static function pending_count() {
        return count(glob(self::dir() . '/*.json') ?: array());
    }

    /**
     * Take an exclusive, crash-safe lock. Returns the open handle, or null when
     * someone else holds it.
     */
    public static function lock($name) {
        $dir = self::lock_dir();
        if (!is_dir($dir) && !wp_mkdir_p($dir)) { return null; }
        $handle = delonixpe_open($dir . '/' . $name . '.lock', 'c');
        if (!$handle) { return null; }
        if (!flock($handle, LOCK_EX | LOCK_NB)) { fclose($handle); return null; }
        return $handle;
    }

    public static function unlock($handle) {
        if ($handle) { flock($handle, LOCK_UN); fclose($handle); }
    }

    public static function file_lock_name($file) {
        return 'img-' . sha1((string) $file);
    }

    /** Seconds this runner may spend: never more than half of PHP's own limit. */
    private static function time_budget() {
        $limit = (int) ini_get('max_execution_time');
        $budget = 20;
        if ($limit > 0) { $budget = min($budget, max(5, (int) floor($limit / 2))); }
        return (int) apply_filters('delonixpe_image_queue_budget', $budget);
    }

    /**
     * Process queued jobs until the budget is spent.
     *
     * @return array{processed:int, failed:int, remaining:int}
     */
    public static function run($recovery_deadline = null) {
        $stats = array('processed' => 0, 'failed' => 0, 'remaining' => 0);
        $runner = self::lock('image-runner');
        if (!$runner) { return $stats; } // Another runner is working.
        if (function_exists('update_option')) { update_option('delonixpe_image_queue_last_run', time(), false); }
        $deadline = $recovery_deadline === null ? microtime(true) + self::time_budget() : (float) $recovery_deadline;
        $heavy_done = false;
        $images = DELONIXPE_Images::instance();
        try {
            foreach (self::jobs() as $job_file) {
                if (microtime(true) >= $deadline) { break; }
                $job = self::read($job_file);
                if (!$job) {
                    // A job is written right after it is created; give the writer a moment.
                    if (time() - (int) delonixpe_mtime($job_file) > 30) { delonixpe_unlink($job_file); }
                    continue;
                }
                if (!empty($job['heavy']) && $heavy_done) { continue; }
                if (!is_file($job['file'])) { delonixpe_unlink($job_file); continue; }

                // The administrator's bulk optimizer may be working on this file.
                $file_lock = self::lock(self::file_lock_name($job['file']));
                if (!$file_lock) { continue; }
                try {
                    // Claim first: a process that dies below has still used an attempt.
                    $job = self::update($job_file, static function ($job) { $job['attempts']++; return $job; });
                    if (!$job) { continue; }
                    if ($job['attempts'] > self::MAX_ATTEMPTS) {
                        DELONIXPE_Images::ledger_give_up($job['file'], $job['max_width'], 'crashed');
                        delonixpe_unlink($job_file);
                        $stats['failed']++;
                        continue;
                    }
                    if (!empty($job['heavy'])) { $heavy_done = true; }
                    do_action('delonixpe_image_job_start', $job);
                    $changed = $images->process_job($job);
                    delonixpe_unlink($job_file);
                    $stats['processed']++;
                    if ($changed && class_exists('DELONIXPE_Cache_Store')) {
                        $store = new DELONIXPE_Cache_Store();
                        foreach ($job['requesters'] as $requester) {
                            if (!empty($requester['path'])) {
                                $store->mark_stale_path($requester['path'], (string) delonixpe_array_get($requester, 'device', ''));
                            }
                        }
                    }
                } finally {
                    self::unlock($file_lock);
                }
            }
        } finally {
            self::unlock($runner);
        }
        $stats['remaining'] = self::pending_count();
        if ($stats['remaining'] > 0) { self::schedule_runner(30); }
        return $stats;
    }
}
