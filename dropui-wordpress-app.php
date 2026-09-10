<?php

/*
Plugin Name: DropUI – Popups, Lead Generation & Marketing Automation
Plugin URI: https://dropui.com/integrations/wordpress
Description: Connect your WordPress site to DropUI and manage your campaigns from your DropUI account.
Version: 1.0.6
Requires at least: 6.3
Requires PHP: 7.4
Author: DropUI
Author URI: https://dropui.com/
License: GPL v2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html
Text Domain: dropui
Domain Path: /languages
*/

if (!defined('ABSPATH')) {
    exit;
}

if (!defined('DROPUI_VERSION')) {
    define('DROPUI_VERSION', '1.0.6');
}

require_once __DIR__ . '/vendor/autoload.php';

use DropUI\Admin\AdminPage;
use DropUI\Admin\ExchangeCallbackHandler;
use DropUI\Frontend\MasterScriptLoader;

(new MasterScriptLoader())->register();

add_action('admin_enqueue_scripts', function ($hook) {
    if ($hook !== 'toplevel_page_dropui') {
        return;
    }

    wp_enqueue_style(
        'dropui-admin',
        plugin_dir_url(__FILE__) . 'assets/css/admin.css',
        ['dashicons'],
        DROPUI_VERSION
    );

    wp_enqueue_script(
        'dropui-admin',
        plugin_dir_url(__FILE__) . 'assets/js/admin.js',
        [],
        DROPUI_VERSION,
        true
    );
});

add_action('admin_menu', function () {

    add_menu_page(
        'DropUI',
        'DropUI',
        'manage_options',
        'dropui',
        [AdminPage::class, 'render']
    );

});

register_activation_hook(__FILE__, function () {
    add_option('dropui_activation_redirect', '1');
});

// Send the administrator to the DropUI screen the first time they load the
// admin after activating the plugin, so the connection step is in front of
// them instead of hidden behind a menu item. The flag is removed on the first
// run, so this happens once and never again.
add_action('admin_init', function () {
    if (!get_option('dropui_activation_redirect')) {
        return;
    }

    delete_option('dropui_activation_redirect');

    // Activating several plugins at once must not be hijacked.
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended
    if (isset($_GET['activate-multi'])) {
        return;
    }

    if (wp_doing_ajax() || is_network_admin()) {
        return;
    }

    if (!current_user_can('manage_options')) {
        return;
    }

    wp_safe_redirect(admin_url('admin.php?page=dropui'));
    exit;
});

add_action('admin_post_dropui_exchange_callback', function () {
    wp_enqueue_script(
        'dropui-exchange-callback',
        plugin_dir_url(__FILE__) . 'assets/js/exchange-callback.js',
        [],
        DROPUI_VERSION,
        true
    );

    (new ExchangeCallbackHandler())->handle();
});
