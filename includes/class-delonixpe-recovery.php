<?php
if (!defined('ABSPATH')) { exit; }
// phpcs:disable WordPress.WP.AlternativeFunctions -- page-cache hot path; WP_Filesystem is not available or too slow on front-end requests.

/** Traffic-driven, authenticated recovery. Scheduling is not proof of execution. */
class DELONIXPE_Recovery {
    const ACTION = 'delonixpe_recover';
    /** Recovery rotates four lanes, so eight attempts give maintenance two turns. */
    const ATTEMPTS_BEFORE_NOTICE = 8;

    public function boot() {
        add_action('shutdown', array($this, 'dispatch'));
        add_action('wp_ajax_' . self::ACTION, array($this, 'run'));
        add_action('wp_ajax_nopriv_' . self::ACTION, array($this, 'run'));
        add_action('admin_notices', array($this, 'notice'));
    }

    public function dispatch() {
        if (wp_doing_cron() || wp_doing_ajax() || (defined('WP_CLI') && WP_CLI)) { return; }
        $now = time();
        if ($now - (int) get_option('delonixpe_recovery_dispatch', 0) < 60) { return; }
        $preload = DELONIXPE_Warmer::enabled() && $now - (int) get_option('delonixpe_preload_last_run', 0) > 180;
        $maintenance = $now - (int) get_option('delonixpe_maintenance_last_run', 0) > 3600;
        $images = $now - (int) get_option('delonixpe_image_queue_last_run', 0) > 180 && DELONIXPE_Image_Queue::pending_count() > 0;
        if (!$preload && !$maintenance && !$images) { return; }
        $fh = delonixpe_control_open('recovery-dispatch.lock');
        if (!$fh) { return; }
        if (!flock($fh, LOCK_EX | LOCK_NB)) { fclose($fh); return; }
        try {
            // Read the shared throttle under the lock, independent of option caches.
            rewind($fh);
            if ($now - (int) stream_get_contents($fh) < 60) { return; }
            ftruncate($fh, 0); rewind($fh); fwrite($fh, (string) $now); fflush($fh);
            $token = bin2hex(random_bytes(32));
            update_option('delonixpe_recovery_token', hash('sha256', $token), false);
            update_option('delonixpe_recovery_dispatch', $now, false);
            // Only late maintenance counts, so a quiet site starts from zero; maintenance() clears it.
            if (self::overdue()) { update_option('delonixpe_recovery_attempts', (int) get_option('delonixpe_recovery_attempts', 0) + 1, false); }
            $response = wp_remote_post(admin_url('admin-ajax.php'), array(
                'timeout' => 0.2, 'blocking' => false, 'redirection' => 0,
                'sslverify' => apply_filters('https_local_ssl_verify', false), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core/WPML filter, not ours.
                'body' => array('action' => self::ACTION, 'token' => $token),
            ));
            update_option('delonixpe_recovery_error', is_wp_error($response) ? $response->get_error_message() : '', false);
        } finally { flock($fh, LOCK_UN); fclose($fh); }
    }

    public function run() {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nopriv loopback request authenticated by a one-time hashed token (hash_equals below), not a nonce.
        $token = isset($_POST['token']) && is_string($_POST['token']) ? sanitize_text_field(wp_unslash($_POST['token'])) : '';
        $expected = (string) get_option('delonixpe_recovery_token', '');
        if (strlen($token) !== 64 || $expected === '' || !hash_equals($expected, hash('sha256', $token)) || time() - (int) get_option('delonixpe_recovery_dispatch', 0) > 120) {
            wp_die('Forbidden', '', array('response' => 403));
        }
        $fh = delonixpe_control_open('recovery-runner.lock');
        if (!$fh) { wp_die(); }
        if (!flock($fh, LOCK_EX | LOCK_NB)) { fclose($fh); wp_die(); }
        try {
            // Persist replay protection in the locked file; concurrent PHP option caches may be stale.
            rewind($fh);
            if (trim(stream_get_contents($fh)) === $expected) { return; }
            ftruncate($fh, 0); rewind($fh); fwrite($fh, $expected); fflush($fh);
            delete_option('delonixpe_recovery_token');
            update_option('delonixpe_recovery_last_run', time(), false);
            $deadline = microtime(true) + 5;
            $lane = (int) get_option('delonixpe_recovery_lane', 0) % 4;
            update_option('delonixpe_recovery_lane', $lane + 1, false);
            if ($lane === 0) {
                DELONIXPE_Warmer::run_batch(2, max(1, (int) floor($deadline - microtime(true))));
            } elseif ($lane === 1) {
                DELONIXPE_Plugin::instance()->maintenance(4);
            } elseif ($lane === 2) {
                DELONIXPE_Image_Queue::run($deadline);
            } else {
                DELONIXPE_Warmer::recover_seed($deadline);
            }
        } finally { flock($fh, LOCK_UN); fclose($fh); }
        wp_die();
    }

    private static function overdue() {
        return max((int) get_option('delonixpe_maintenance_last_run', 0), (int) get_option('delonixpe_maintenance_recovery_last_run', 0)) < time() - 7200;
    }

    /** Late work alone is normal after a quiet period; warn only once recovery had its chance and failed. */
    public function notice() {
        if (!DELONIXPE_Admin::may_show_notice()) { return; }
        if (!self::overdue() || (int) get_option('delonixpe_recovery_attempts', 0) < self::ATTEMPTS_BEFORE_NOTICE) { return; }
        $error = (string) get_option('delonixpe_recovery_error', '');
        echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html__('Delonix Performance Engine: cache cleanup has not run for over two hours and automatic retries did not help. Pages are still served and still expire on time. Please ask your host to run wp-cron.php every five minutes, and check that a firewall or password does not block the site from calling its own admin-ajax.php.', 'delonix-performance-engine')
            . ($error !== '' ? ' <code>' . esc_html($error) . '</code>' : '') . '</p></div>';
    }
}
