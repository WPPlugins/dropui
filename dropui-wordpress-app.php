<?php

/*
Plugin Name: DropUI
Plugin URI: https://dropui.com/integrations/wordpress
Description: Connect your WordPress site to DropUI and manage your campaigns from your DropUI account.
Version: 1.0.0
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
    define('DROPUI_VERSION', '1.0.0');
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
