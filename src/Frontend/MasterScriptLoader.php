<?php

namespace DropUI\Frontend;

use DropUI\Service\StoreService;

class MasterScriptLoader
{
    private const SCRIPT_HANDLE = 'dropui-master-script';

    public function register(): void
    {
        add_action('wp_enqueue_scripts', [$this, 'enqueueMasterScript']);
    }

    public function enqueueMasterScript(): void
    {
        if (is_admin()) {
            return;
        }

        $storeService = new StoreService();
        $masterScriptUrl = $storeService->getMasterScriptUrl();

        if ($masterScriptUrl === null) {
            return;
        }

        wp_enqueue_script(
            self::SCRIPT_HANDLE,
            $masterScriptUrl,
            [],
            DROPUI_VERSION,
            [
                'strategy' => 'async',
                'in_footer' => false,
            ]
        );
        if ($storeService->hasCommerceSync()) {
            $path = wp_parse_url(get_site_url(), PHP_URL_PATH);
            $cookiePath = '/' . trim((string) $path, '/');
            $config = [
                'storeId' => $storeService->getConnectedStoreId(),
                'cart' => rest_url('wc/store/v1/cart'),
                'add' => rest_url('wc/store/v1/cart/add-item'),
                'cartPage' => wc_get_cart_url(),
                'cookiePath' => $cookiePath === '/' ? '/' : $cookiePath . '/',
                'consentApiAvailable' => function_exists('wp_has_consent'),
                'orderId' => is_order_received_page() ? absint(get_query_var('order-received')) : 0,
                'productId' => is_product() ? get_queried_object_id() : 0,
            ];
            wp_add_inline_script(
                self::SCRIPT_HANDLE,
                'window.__dropuiWooCommerce = ' . wp_json_encode($config) . ';',
                'before'
            );
        }
    }
}
