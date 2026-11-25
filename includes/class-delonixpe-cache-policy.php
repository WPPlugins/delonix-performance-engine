<?php
if (!defined('ABSPATH')) { exit; }

class DELONIXPE_Cache_Policy {
    public static function response_decision($html, $status, $headers) {
        $html = (string) $html;
        $status = (int) $status;
        $headers = is_array($headers) ? $headers : array();
        // 404s are cached briefly: bots probing for missing URLs otherwise get a full
        // render each time, and the stored copy keeps its 404 status.
        if ($status !== 200 && $status !== 404) { return array('cacheable'=>false, 'reason'=>'status-' . $status); }
        if ($html === '' || stripos($html, '<html') === false) { return array('cacheable'=>false, 'reason'=>'not-html-document'); }
        // Never persist a response that contains WordPress' logged-in toolbar or
        // its viewport-offset classes/styles. This is a final safety net on top of
        // cookie/user bypass rules and prevents an admin-rendered page from ever
        // becoming an anonymous cache object.
        if ( preg_match( '/(?:id=["\']wpadminbar["\']|class=["\'][^"\']*\badmin-bar\b|#wpadminbar|html\s*\{[^}]*margin-top\s*:\s*(?:32|46)px)/i', $html ) ) {
            return array( 'cacheable' => false, 'reason' => 'admin-bar-markup' );
        }
        foreach ($headers as $header) {
            if (stripos($header, 'Content-Type:') === 0 && stripos($header, 'text/html') === false) {
                return array('cacheable'=>false, 'reason'=>'content-type');
            }
            if (stripos($header, 'Cache-Control:') === 0) {
                // WordPress itself sends nocache_headers() with every 404. That is
                // core's default, not a plugin marking the page personal, and it made
                // the short 404 cache unreachable on every site.
                if ($status === 404 && self::is_core_nocache($header)) { continue; }
                if (preg_match('/\bprivate\b/i', $header)) { return array('cacheable'=>false, 'reason'=>'cache-control-private'); }
                if (preg_match('/\bno-store\b/i', $header)) { return array('cacheable'=>false, 'reason'=>'cache-control-no-store'); }
            }
            if (stripos($header, 'Set-Cookie:') === 0) {
                $cookie_line = trim(substr($header, strlen('Set-Cookie:')));
                $cookie_name = trim((string) strtok($cookie_line, '='));
                $sensitive_prefixes = array(
                    'wordpress_logged_in_', 'wordpress_sec_', 'wp-postpass_', 'woocommerce_items_in_cart',
                    'woocommerce_cart_hash', 'wp_woocommerce_session_', 'edd_items_in_cart', 'PHPSESSID'
                );
                foreach ($sensitive_prefixes as $prefix) {
                    if ($cookie_name !== '' && stripos($cookie_name, $prefix) === 0) {
                        return array('cacheable'=>false, 'reason'=>'set-cookie-sensitive');
                    }
                }
            }
        }
        return array('cacheable'=>true, 'reason'=> $status === 404 ? 'not-found' : 'public-html');
    }

    /** The exact Cache-Control value of WordPress' nocache_headers(), in any order. */
    public static function is_core_nocache($header) {
        $value = strtolower(trim(substr((string) $header, strlen('Cache-Control:'))));
        $tokens = array_filter(array_map('trim', explode(',', $value)), 'strlen');
        sort($tokens);
        return $tokens === array('max-age=0', 'must-revalidate', 'no-cache', 'no-store', 'private');
    }

    /** Short, fixed lifetime for cached 404s so a newly published URL appears quickly. */
    public static function not_found_ttl_decision() {
        return array('ttl' => 300, 'stale_ttl' => 60, 'class' => 'not-found', 'reason' => 'not-found:fixed');
    }

    /**
     * Compute a per-page fresh TTL from the site-wide base.
     *
     * $context keys: kind (home|archive|singular), post_type, modified_gmt, comments_open.
     * No WordPress calls — this is unit-testable in isolation.
     */
    public static function ttl_decision($context, $base_ttl, $stale_ttl, $smart = true) {
        $base_ttl = (int) $base_ttl;
        $stale_ttl = max(0, (int) $stale_ttl);
        $context = is_array($context) ? $context : array();

        if (!$smart) {
            return array(
                'ttl' => $base_ttl,
                'stale_ttl' => $stale_ttl,
                'class' => 'global',
                'reason' => 'fixed',
            );
        }

        $kind = isset($context['kind']) ? (string) $context['kind'] : 'singular';
        $post_type = isset($context['post_type']) ? (string) $context['post_type'] : '';
        $comments_open = !empty($context['comments_open']);

        $class = 'cpt';
        $type_factor = 1.00;
        $recency_tag = 'fixed';
        $recency_factor = 1.00;
        $comments_factor = 1.00;

        if ($kind === 'home') {
            $class = 'home';
            $type_factor = 0.25;
        } elseif ($kind === 'archive') {
            $class = 'archive';
            $type_factor = 0.50;
        } else {
            if ($post_type === 'product') {
                $class = 'product';
                $type_factor = 0.33;
            } elseif ($post_type === 'post') {
                $class = 'post';
                $type_factor = 1.00;
            } elseif ($post_type === 'page' || $post_type === 'attachment') {
                $class = 'page';
                $type_factor = 2.00;
            } else {
                $class = 'cpt';
                $type_factor = 1.00;
            }
            $recency = self::recency_factor($context);
            $recency_factor = $recency['factor'];
            $recency_tag = $recency['tag'];
            if ($comments_open) {
                $comments_factor = 0.75;
            }
        }

        $week = defined('WEEK_IN_SECONDS') ? (int) WEEK_IN_SECONDS : 604800;
        $computed = (int) round($base_ttl * $type_factor * $recency_factor * $comments_factor);
        $ttl = (int) max(60, min($week, $base_ttl * 4, $computed));

        $reason = $class . ':' . $recency_tag;
        if ($comments_open && $kind !== 'home' && $kind !== 'archive') {
            $reason .= ':comments';
        }

        return array(
            'ttl' => $ttl,
            'stale_ttl' => $stale_ttl,
            'class' => $class,
            'reason' => $reason,
        );
    }

    private static function recency_factor($context) {
        $modified = isset($context['modified_gmt']) ? $context['modified_gmt'] : '';
        $ts = 0;
        if (is_numeric($modified) && (string) $modified !== '') {
            $ts = (int) $modified;
        } elseif (is_string($modified) && $modified !== '') {
            $parsed = strtotime($modified . ' UTC');
            $ts = $parsed !== false ? (int) $parsed : 0;
        }

        if ($ts <= 0) {
            return array('factor' => 1.00, 'tag' => 'recency-30d');
        }

        $age = max(0, time() - $ts);
        if ($age < 3600) { return array('factor' => 0.10, 'tag' => 'recency-1h'); }
        if ($age < 86400) { return array('factor' => 0.25, 'tag' => 'recency-24h'); }
        if ($age < 7 * 86400) { return array('factor' => 0.50, 'tag' => 'recency-7d'); }
        if ($age < 30 * 86400) { return array('factor' => 1.00, 'tag' => 'recency-30d'); }
        return array('factor' => 1.50, 'tag' => 'recency-old');
    }
}
