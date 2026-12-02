<?php

/*
Plugin Name: DropUI for WooCommerce
Plugin URI: https://dropui.com/integrations/wordpress
Description: Connect your WordPress site to DropUI and manage your campaigns from your DropUI account.
Version: 1.0.8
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
    define('DROPUI_VERSION', '1.0.8');
}

require_once __DIR__ . '/vendor/autoload.php';

use DropUI\Admin\AdminPage;
use DropUI\Admin\ExchangeCallbackHandler;
use DropUI\Frontend\MasterScriptLoader;
use DropUI\Service\WooCommerceBridge;
use DropUI\Service\WooCommerceSmsConsent;

(new MasterScriptLoader())->register();

add_action('admin_post_nopriv_dropui_commerce_read', [new WooCommerceBridge(), 'handle']);
add_action('admin_post_dropui_commerce_read', [new WooCommerceBridge(), 'handle']);
add_action('woocommerce_checkout_create_order', [new WooCommerceBridge(), 'captureCartToken']);
add_action('woocommerce_store_api_checkout_update_order_meta', [new WooCommerceBridge(), 'captureCartToken']);
$dropuiSmsConsent = new WooCommerceSmsConsent();
add_action('woocommerce_init', [$dropuiSmsConsent, 'registerBlockField']);
add_action('woocommerce_after_order_notes', [$dropuiSmsConsent, 'renderClassicField']);
add_action('woocommerce_checkout_create_order', [$dropuiSmsConsent, 'captureClassic']);
add_action('woocommerce_store_api_checkout_update_order_from_request', [$dropuiSmsConsent, 'readBlockSubmission'], 10, 2);
add_action('woocommerce_store_api_checkout_order_processed', [$dropuiSmsConsent, 'captureBlock']);
add_filter('wp_consent_api_registered_' . plugin_basename(__FILE__), '__return_true');
add_action('before_woocommerce_init', function () {
    if (class_exists('Automattic\\WooCommerce\\Utilities\\FeaturesUtil')) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
            'custom_order_tables', __FILE__, true
        );
    }
});

function dropui_load_bundled_polish_translations(?string $locale = null): void
{
    if (($locale ?? determine_locale()) === 'pl_PL') {
        // Keep WordPress.org translations and supplement them with bundled Polish strings.
        get_translations_for_domain('dropui');
        load_textdomain('dropui', __DIR__ . '/languages/dropui-pl_PL.mo', 'pl_PL');
    }
}

// WooCommerce registers checkout fields at init priority 0.
add_action('init', 'dropui_load_bundled_polish_translations', -1, 0);
add_action('change_locale', 'dropui_load_bundled_polish_translations');

add_action('admin_enqueue_scripts', function ($hook) {
    if ($hook !== 'toplevel_page_dropui') {
        return;
    }

    wp_enqueue_style(
        'dropui-admin',
        plugin_dir_url(__FILE__) . 'assets/css/admin.css',
        [],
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
    if ((defined('WP_CLI') && WP_CLI) || wp_doing_ajax() || is_network_admin() ||
        !current_user_can('manage_options') || !get_option('dropui_activation_redirect')) {
        return;
    }

    delete_option('dropui_activation_redirect');

    // Activating several plugins at once must not be hijacked.
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended
    if (isset($_GET['activate-multi'])) {
        return;
    }

    wp_safe_redirect(admin_url('admin.php?page=dropui'));
    exit;
});

add_action('admin_post_dropui_exchange_callback', function () {
    (new ExchangeCallbackHandler())->handle();
});
