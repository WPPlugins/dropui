<?php

namespace DropUI\Service;

class WooCommerceSmsConsent
{
    public const OPTION = 'dropui_woo_sms_checkout';
    public const META_KEY = '_dropui_sms_checkout_consent';

    private const BLOCK_FIELD = 'dropui/sms-marketing';
    private const CLASSIC_FIELD = 'dropui_sms_marketing';

    private $blockOrderId = null;

    private function isEnabled(): bool
    {
        $store = new StoreService();
        return StoreService::WOO_MARKETING_CONSENTS_ENABLED && get_option(self::OPTION) === '1' &&
            $store->hasCommerceSync() && $store->hasCompleteConnection();
    }

    private function label(): string
    {
        return __('I agree to receive marketing text messages from this store at the phone number provided.', 'dropui');
    }

    public function registerBlockField(): void
    {
        if ($this->isEnabled() && function_exists('woocommerce_register_additional_checkout_field')) {
            woocommerce_register_additional_checkout_field([
                'id' => self::BLOCK_FIELD,
                'label' => $this->label(),
                'location' => 'order',
                'type' => 'checkbox',
                'required' => false,
            ]);
        }
    }

    public function renderClassicField(): void
    {
        if ($this->isEnabled()) {
            woocommerce_form_field(self::CLASSIC_FIELD, [
                'type' => 'checkbox',
                'label' => $this->label(),
                'required' => false,
            ], false);
        }
    }

    public function captureClassic($order): void
    {
        // WooCommerce has verified the checkout nonce. Only the submitted checkbox value counts.
        if ($this->isEnabled() && filter_input(INPUT_POST, self::CLASSIC_FIELD) === '1') {
            $this->capture($order, 'classic');
        }
    }

    public function readBlockSubmission($order, \WP_REST_Request $request): void
    {
        $fields = $request->get_param('additional_fields');
        if ($request->get_method() === 'POST' && is_array($fields) && ($fields[self::BLOCK_FIELD] ?? null) === true &&
            $order instanceof \WC_Order && function_exists('woocommerce_register_additional_checkout_field') &&
            $this->isEnabled()) {
            $this->blockOrderId = $order->get_id();
        }
    }

    public function captureBlock($order): void
    {
        // The same hook also fires when paying an existing order. Require the checkbox from this request.
        if ($order instanceof \WC_Order && $this->blockOrderId === $order->get_id() && $this->capture($order, 'blocks')) {
            $order->save();
        }
    }

    private function capture($order, string $checkout): bool
    {
        if (!$order instanceof \WC_Order || $order->meta_exists(self::META_KEY)) {
            return false;
        }
        $phone = trim($order->get_billing_phone());
        if ($phone === '' || strlen($phone) > 64) {
            return false;
        }
        $order->add_meta_data(self::META_KEY, [
            'phone' => $phone,
            'country' => $order->get_billing_country(),
            'changed_at' => gmdate('c'),
            'checkout' => $checkout,
            'version' => 1,
        ], true);
        return true;
    }
}
