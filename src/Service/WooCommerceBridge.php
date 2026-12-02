<?php

namespace DropUI\Service;

/**
 * The authenticated commerce bridge for the connected DropUI account.
 */
class WooCommerceBridge
{
    public const REQUEST_NONCE_PREFIX = 'dropui_wc_request_';

    private const MAX_PAGE_SIZE = 50;
    private const MAX_AGE = 300;

    public function captureCartToken($order): void
    {
        if (!($order instanceof \WC_Order) || !(new StoreService())->hasCommerceSync()) {
            return;
        }
        $token = isset($_COOKIE['dropui_cc']) ? sanitize_text_field(wp_unslash($_COOKIE['dropui_cc'])) : '';
        if (preg_match('/^[a-zA-Z0-9_-]{1,64}$/', $token)) {
            $order->update_meta_data('_dropui_cart_token', $token);
        } else {
            $order->delete_meta_data('_dropui_cart_token');
        }
    }

    public function handle(): void
    {
        nocache_headers();
        if (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST') {
            wp_send_json_error(['code' => 'method_not_allowed'], 405);
        }
        if (!is_ssl()) {
            wp_send_json_error(['code' => 'https_required'], 403);
        }
        $raw = file_get_contents('php://input', false, null, 0, 8193);
        if (!is_string($raw) || strlen($raw) > 8192) {
            wp_send_json_error(['code' => 'invalid_request'], 400);
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            wp_send_json_error(['code' => 'invalid_request'], 400);
        }
        $store = new StoreService();
        $storeId = $store->getConnectedStoreId();
        $secret = $store->getAuthSecret();
        $timestamp = isset($data['timestamp']) ? (string) $data['timestamp'] : '';
        $nonce = isset($data['nonce']) ? (string) $data['nonce'] : '';
        $signature = isset($_SERVER['HTTP_X_DROPUI_SIGNATURE'])
            ? filter_var(wp_unslash($_SERVER['HTTP_X_DROPUI_SIGNATURE']), FILTER_VALIDATE_REGEXP, [
                'options' => ['regexp' => '/^[a-f0-9]{64}$/D'],
            ])
            : false;
        if (
            !$store->hasCompleteConnection() || !$store->hasCommerceSync() || !$storeId || !$secret ||
            ($data['store_id'] ?? '') !== $storeId ||
            !preg_match('/^[0-9]+$/D', $timestamp) || abs(time() - (int) $timestamp) > self::MAX_AGE ||
            !preg_match('/^[a-f0-9]{32}$/', $nonce) ||
            $signature === false
        ) {
            wp_send_json_error(['code' => 'unauthorized'], 401);
        }
        $expected = hash_hmac('sha256', $raw, $secret);
        if (!hash_equals($expected, $signature)) {
            wp_send_json_error(['code' => 'unauthorized'], 401);
        }
        $nonceKey = self::REQUEST_NONCE_PREFIX . hash('sha256', $storeId . ':' . $nonce);
        global $wpdb;
        // The unique option key reserves the nonce atomically across concurrent requests.
        // add_option() can update an existing row on a duplicate key.
        $claimed = $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, %s)",
            $nonceKey,
            (string) (time() + self::MAX_AGE * 2),
            'no'
        ));
        if ($claimed !== 1) {
            wp_send_json_error(['code' => 'unauthorized'], 401);
        }
        if (random_int(0, 63) === 0) {
            // These private rows are never read through the options cache.
            $wpdb->query($wpdb->prepare(
                "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND CAST(option_value AS UNSIGNED) < %d LIMIT 500",
                $wpdb->esc_like(self::REQUEST_NONCE_PREFIX) . '%',
                time()
            ));
        }
        if (!class_exists('WooCommerce') || !function_exists('wc_get_orders')) {
            wp_send_json_error(['code' => 'woocommerce_unavailable'], 409);
        }
        $resource = $data['resource'] ?? '';
        $page = filter_var($data['page'] ?? null, FILTER_VALIDATE_INT);
        $limit = filter_var($data['limit'] ?? null, FILTER_VALIDATE_INT);
        if (!in_array($resource, ['products', 'orders', 'product_lookup', 'email_consents', 'email_consent_withdrawal'], true) || !$page || $page < 1 ||
            !$limit || $limit < 1 || $limit > self::MAX_PAGE_SIZE) {
            wp_send_json_error(['code' => 'invalid_request'], 400);
        }
        $ids = $data['ids'] ?? [];
        if ($resource === 'product_lookup') {
            if (!is_array($ids) || count($ids) < 1 || count($ids) > self::MAX_PAGE_SIZE) {
                wp_send_json_error(['code' => 'invalid_request'], 400);
            }
            foreach ($ids as $id) {
                if (!is_string($id) || !preg_match('/^[1-9][0-9]{0,17}$/', $id)) {
                    wp_send_json_error(['code' => 'invalid_request'], 400);
                }
            }
            if (count(array_unique($ids)) !== count($ids)) {
                wp_send_json_error(['code' => 'invalid_request'], 400);
            }
        }
        $updatedAfter = isset($data['updated_after']) ? (string) $data['updated_after'] : '';
        if ($updatedAfter !== '' && !preg_match('/^\d{1,12}$/', $updatedAfter)) {
            wp_send_json_error(['code' => 'invalid_request'], 400);
        }
        try {
            if ($resource === 'email_consents') {
                $result = (new MailPoetConsent())->page($page, $limit);
            } elseif ($resource === 'email_consent_withdrawal') {
                $email = $data['email'] ?? '';
                $expected = $data['subscribed_at'] ?? null;
                $requested = $data['requested_at'] ?? null;
                if (!is_string($email) || strlen($email) > 254 || !is_email($email) ||
                    !is_int($expected) || !is_int($requested) || $expected <= 0 ||
                    $expected > $requested || $requested > time() + self::MAX_AGE) {
                    wp_send_json_error(['code' => 'invalid_request'], 400);
                }
                $result = [
                    'items' => [], 'has_more' => false,
                    'withdrawn' => (new MailPoetConsent())->withdraw($email, $expected, $requested),
                ];
            } elseif ($resource === 'orders') {
                $result = $this->orders($page, $limit, $updatedAfter);
            } elseif ($resource === 'product_lookup') {
                $result = $this->productLookup($ids);
            } else {
                $result = $this->products($page, $limit, $updatedAfter);
            }
        } catch (\Throwable $exception) {
            wp_send_json_error(['code' => 'read_failed'], 500);
        }
        wp_send_json_success($result);
    }

    private function productLookup(array $ids): array
    {
        global $wpdb;
        $items = [];
        foreach ($ids as $id) {
            $product = wc_get_product((int) $id);
            if (!$product) {
                $post = get_post((int) $id);
                if ($wpdb->last_error !== '' || ($post && in_array($post->post_type, ['product', 'product_variation'], true))) {
                    throw new \RuntimeException('Product lookup could not be verified.');
                }
            }
            $items[] = $product ? $this->product($product) : ['id' => $id, 'deleted' => true];
        }
        return ['items' => $items, 'has_more' => false];
    }

    private function products(int $page, int $limit, string $updatedAfter): array
    {
        $args = [
            'limit' => $limit, 'page' => $page, 'paginate' => true,
            'orderby' => 'ID', 'order' => 'ASC',
            'status' => ['publish', 'private', 'draft', 'pending', 'trash'],
            'type' => array_unique(array_merge(array_keys(wc_get_product_types()), ['variation'])),
        ];
        if ($updatedAfter !== '') {
            $args['date_modified'] = '>=' . $updatedAfter;
        }
        $result = wc_get_products($args);
        return [
            'items' => array_map([$this, 'product'], $result->products),
            'has_more' => $page < (int) $result->max_num_pages,
            'total_count' => (int) $result->total,
            'currency' => get_woocommerce_currency(),
        ];
    }

    private function product(\WC_Product $product): array
    {
        $imageId = $product->get_image_id();
        $modified = $product->get_date_modified();
        $categories = $product->get_category_ids();
        if ($product->get_parent_id()) {
            $parent = wc_get_product($product->get_parent_id());
            if ($parent) {
                $categories = $parent->get_category_ids();
                if (!$imageId) {
                    $imageId = $parent->get_image_id();
                }
            }
        }
        $categoryNames = [];
        foreach ($categories as $categoryId) {
            $term = get_term($categoryId, 'product_cat');
            if ($term && !is_wp_error($term)) {
                $categoryNames[] = $term->name;
            }
        }
        return [
            'id' => $product->get_id(), 'parent_id' => $product->get_parent_id(),
            'name' => $product->get_name(), 'sku' => $product->get_sku(),
            'url' => $product->get_permalink(),
            'image_url' => $imageId ? (wp_get_attachment_image_url($imageId, 'large') ?: '') : '',
            'category_ids' => $categories, 'category_names' => $categoryNames,
            'price' => $product->get_price(), 'regular_price' => $product->get_regular_price(),
            'currency' => get_woocommerce_currency(),
            'stock_status' => $product->get_stock_status(),
            'stock_quantity' => $product->get_stock_quantity(), 'status' => $product->get_status(),
            'updated_at' => $modified ? $modified->date('c') : '',
        ];
    }

    private function orders(int $page, int $limit, string $updatedAfter): array
    {
        $args = [
            'type' => 'shop_order', 'limit' => $limit, 'page' => $page,
            'paginate' => true, 'orderby' => 'ID', 'order' => 'ASC',
            'status' => array_merge(array_keys(wc_get_order_statuses()), ['trash']),
        ];
        if ($updatedAfter !== '') {
            $args['date_modified'] = '>=' . $updatedAfter;
        }
        $result = wc_get_orders($args);
        return [
            'items' => array_map([$this, 'order'], $result->orders),
            'has_more' => $page < (int) $result->max_num_pages,
            'total_count' => (int) $result->total,
        ];
    }

    private function order(\WC_Order $order): array
    {
        $created = $order->get_date_created();
        $modified = $order->get_date_modified();
        $items = [];
        foreach ($order->get_items() as $itemId => $item) {
            if (!$item instanceof \WC_Order_Item_Product) {
                continue;
            }
            $product = $item->get_product();
            $items[] = [
                'id' => $itemId, 'product_id' => $item->get_product_id(),
                'variant_id' => $item->get_variation_id(),
                'name' => $item->get_name(), 'quantity' => $item->get_quantity(),
                'sku' => $product ? $product->get_sku() : '',
                'subtotal' => $item->get_subtotal(), 'total' => $item->get_total(),
            ];
        }
        return [
            'id' => $order->get_id(), 'number' => $order->get_order_number(),
            'created_at' => $created ? $created->date('c') : '',
            'updated_at' => $modified ? $modified->date('c') : '',
            'status' => $order->get_status(), 'paid' => $order->is_paid(),
            'cart_token' => $order->get_meta('_dropui_cart_token', true),
            'currency' => $order->get_currency(), 'total' => $order->get_total(),
            'refunded' => $order->get_total_refunded(),
            'shipping' => $order->get_shipping_total(), 'discount' => $order->get_discount_total(),
            'coupons' => $order->get_coupon_codes(),
            'sms_checkout_consent' => StoreService::WOO_MARKETING_CONSENTS_ENABLED
                ? ($order->get_meta(WooCommerceSmsConsent::META_KEY, true) ?: null)
                : null,
            'customer' => [
                'id' => $order->get_customer_id(), 'email' => $order->get_billing_email(),
                'phone' => $order->get_billing_phone(),
                'country' => $order->get_billing_country(),
                'first_name' => $order->get_billing_first_name(),
                'last_name' => $order->get_billing_last_name(),
            ],
            'items' => $items,
        ];
    }
}
