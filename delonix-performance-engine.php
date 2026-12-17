<?php
/**
 * Plugin Name: Delonix Performance Engine
 * Plugin URI: https://delonix.biz/products/performance-engine
 * Description: Self-hosted WordPress performance engine with device-aware full-page caching, responsive WebP delivery, Local Edge, local RUM and compatibility guards.
 * Version: 1.0.10
 * Author: Delonix
 * Author URI: https://delonix.biz/
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Requires at least: 6.9
 * Requires PHP: 7.4
 * Text Domain: delonix-performance-engine
 */

/*
 * Delonix Performance Engine is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 2 of the License, or
 * any later version.
 *
 * Delonix Performance Engine is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with Delonix Performance Engine. If not, see https://www.gnu.org/licenses/gpl-2.0.html.
 */

if (!defined('ABSPATH')) {
    exit;
}

const DELONIXPE_VERSION = '1.0.10';
define('DELONIXPE_FILE', __FILE__);
define('DELONIXPE_DIR', plugin_dir_path(__FILE__));
define('DELONIXPE_URL', plugin_dir_url(__FILE__));
define('DELONIXPE_BASENAME', plugin_basename(__FILE__));

require_once DELONIXPE_DIR . 'includes/helpers.php';
require_once DELONIXPE_DIR . 'includes/class-delonixpe-settings.php';
require_once DELONIXPE_DIR . 'includes/class-delonixpe-cache-key.php';
require_once DELONIXPE_DIR . 'includes/class-delonixpe-cache-policy.php';
require_once DELONIXPE_DIR . 'includes/class-delonixpe-cache-store.php';
require_once DELONIXPE_DIR . 'includes/class-delonixpe-compat.php';
require_once DELONIXPE_DIR . 'includes/class-delonixpe-exclusions.php';
require_once DELONIXPE_DIR . 'includes/class-delonixpe-assets.php';
require_once DELONIXPE_DIR . 'includes/class-delonixpe-image-queue.php';
require_once DELONIXPE_DIR . 'includes/class-delonixpe-images.php';
require_once DELONIXPE_DIR . 'includes/class-delonixpe-output-optimizer.php';
require_once DELONIXPE_DIR . 'includes/class-delonixpe-page-cache.php';
require_once DELONIXPE_DIR . 'includes/class-delonixpe-invalidator.php';
require_once DELONIXPE_DIR . 'includes/class-delonixpe-rum.php';
require_once DELONIXPE_DIR . 'includes/class-delonixpe-preload-queue.php';
require_once DELONIXPE_DIR . 'includes/class-delonixpe-preload-sources.php';
require_once DELONIXPE_DIR . 'includes/class-delonixpe-warmer.php';
require_once DELONIXPE_DIR . 'includes/class-delonixpe-dropin-manager.php';
require_once DELONIXPE_DIR . 'includes/class-delonixpe-server-rewrite.php';
require_once DELONIXPE_DIR . 'includes/class-delonixpe-settings-importer.php';
require_once DELONIXPE_DIR . 'includes/class-delonixpe-admin.php';
require_once DELONIXPE_DIR . 'includes/class-delonixpe-admin-bar.php';
require_once DELONIXPE_DIR . 'includes/class-delonixpe-cli.php';
require_once DELONIXPE_DIR . 'includes/class-delonixpe-recovery.php';
require_once DELONIXPE_DIR . 'includes/class-delonixpe-agentic.php';
require_once DELONIXPE_DIR . 'includes/class-delonixpe-plugin.php';

// Translations load just in time from WordPress.org language packs (WP 4.6+).

register_activation_hook(__FILE__, array('DELONIXPE_Plugin', 'activate'));
register_deactivation_hook(__FILE__, array('DELONIXPE_Plugin', 'deactivate'));

DELONIXPE_Plugin::instance()->boot();
