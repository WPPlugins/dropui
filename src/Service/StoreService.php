<?php

namespace DropUI\Service;

class StoreService
{
    // The base WooCommerce integration synchronizes store data only.
    public const WOO_MARKETING_CONSENTS_ENABLED = false;

    private const AUTH_SECRET_PREFIX = 'dropui_encrypted_v1:';
    private const AUTH_SECRET_CIPHER = 'aes-256-cbc';

    public function getStoreData(): array
    {
        $storeId = get_option('dropui_store_id');

        if (!$storeId) {
            $storeId = wp_generate_uuid4();
            update_option('dropui_store_id', $storeId);
        }

        return [
            'store_id' => $storeId,
            'store_name' => get_bloginfo('name'),
            'store_url' => get_site_url(),
            'callback_url' => admin_url('admin-post.php?action=dropui_exchange_callback'),
            'admin_email' => get_option('admin_email'),
            'platform' => $this->getPlatform(),
            'has_auth_secret' => $this->getAuthSecret() !== null && $this->getConnectedStoreId() !== null,
        ];
    }

    /**
     * Platform label DropUI uses to pick the builder features for this site.
     * WooCommerce is detected by its main class, which exists only while the
     * WooCommerce plugin is active.
     */
    public function getPlatform(): string
    {
        return class_exists('WooCommerce') ? 'woocommerce' : 'wordpress';
    }

    public function hasCommerceSync(): bool
    {
        return class_exists('WooCommerce') && get_option('dropui_commerce_sync_enabled') === '1';
    }

    public function enableCommerceSync(): void
    {
        if (class_exists('WooCommerce')) {
            update_option('dropui_commerce_sync_enabled', '1', false);
        }
    }

    public function disableCommerceSync(): void
    {
        delete_option('dropui_commerce_sync_enabled');
    }

    public function getStoreId(): ?string
    {
        $storeId = get_option('dropui_store_id');

        return is_string($storeId) && $storeId !== '' ? $storeId : null;
    }

    public function saveAuthSecret(string $authSecret): void
    {
        update_option('dropui_auth_secret', $this->encryptAuthSecret($authSecret), false);
    }

    public function getAuthSecret(): ?string
    {
        $authSecret = get_option('dropui_auth_secret');

        if (!is_string($authSecret) || $authSecret === '') {
            return null;
        }

        return $this->decryptAuthSecret($authSecret);
    }

    public function saveConnectedStoreId(string $storeId): void
    {
        update_option('dropui_connected_store_id', $storeId);
    }

    public function saveMasterScriptUrl(string $masterScriptUrl): void
    {
        update_option(
            'dropui_master_script_url',
            esc_url_raw($masterScriptUrl),
            false
        );
    }

    public function getMasterScriptUrl(): ?string
    {
        $masterScriptUrl = get_option('dropui_master_script_url');

        return is_string($masterScriptUrl) && $masterScriptUrl !== ''
            ? $masterScriptUrl
            : null;
    }

    public function saveConnectedAdminEmail(string $adminEmail): void
    {
        update_option('dropui_connected_admin_email', sanitize_email($adminEmail), false);
    }

    public function getConnectedAdminEmail(): ?string
    {
        $adminEmail = get_option('dropui_connected_admin_email');

        return is_string($adminEmail) && $adminEmail !== '' ? $adminEmail : null;
    }

    public function getConnectedStoreId(): ?string
    {
        $storeId = get_option('dropui_connected_store_id');

        return is_string($storeId) && $storeId !== '' ? $storeId : null;
    }

    public function hasCompleteConnection(): bool
    {
        return $this->getAuthSecret() !== null
            && $this->getConnectedStoreId() !== null
            && $this->getMasterScriptUrl() !== null;
    }

    public function clearConnection(): void
    {
        delete_option('dropui_mailpoet_sync_enabled');
        delete_option(WooCommerceSmsConsent::OPTION);
        $this->disableCommerceSync();
        delete_option('dropui_auth_secret');
        delete_option('dropui_connected_store_id');
        delete_option('dropui_connected_admin_email');
        delete_option('dropui_master_script_url');
    }

    public function clearAllData(): void
    {
        $this->clearConnection();

        delete_option('dropui_store_id');

        // Remove all remaining replay protection rows for this site, including unexpired ones.
        global $wpdb;
        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
            $wpdb->esc_like(WooCommerceBridge::REQUEST_NONCE_PREFIX) . '%'
        ));
    }

    private function encryptAuthSecret(string $authSecret): string
    {
        $ivLength = openssl_cipher_iv_length(self::AUTH_SECRET_CIPHER);

        if (!is_int($ivLength) || $ivLength <= 0) {
            throw new \RuntimeException(esc_html__('Unable to initialize DropUI auth secret encryption.', 'dropui'));
        }

        $iv = random_bytes($ivLength);

        $encrypted = openssl_encrypt(
            $authSecret,
            self::AUTH_SECRET_CIPHER,
            $this->getAuthSecretEncryptionKey(),
            OPENSSL_RAW_DATA,
            $iv
        );

        if (!is_string($encrypted)) {
            throw new \RuntimeException(esc_html__('Unable to encrypt DropUI auth secret.', 'dropui'));
        }

        $ivEncoded = base64_encode($iv);
        $encryptedEncoded = base64_encode($encrypted);
        $mac = hash_hmac(
            'sha256',
            $ivEncoded . ':' . $encryptedEncoded,
            $this->getAuthSecretMacKey()
        );

        $payload = wp_json_encode([
            'iv' => $ivEncoded,
            'value' => $encryptedEncoded,
            'mac' => $mac,
        ]);

        if (!is_string($payload)) {
            throw new \RuntimeException(esc_html__('Unable to encode DropUI auth secret.', 'dropui'));
        }

        return self::AUTH_SECRET_PREFIX . base64_encode($payload);
    }

    private function decryptAuthSecret(string $storedAuthSecret): ?string
    {
        if (strpos($storedAuthSecret, self::AUTH_SECRET_PREFIX) !== 0) {
            $this->saveAuthSecret($storedAuthSecret);

            return $storedAuthSecret;
        }

        $encodedPayload = substr($storedAuthSecret, strlen(self::AUTH_SECRET_PREFIX));
        $payloadJson = base64_decode($encodedPayload, true);

        if (!is_string($payloadJson)) {
            return null;
        }

        $payload = json_decode($payloadJson, true);

        if (
            !is_array($payload)
            || !isset($payload['iv'], $payload['value'], $payload['mac'])
            || !is_string($payload['iv'])
            || !is_string($payload['value'])
            || !is_string($payload['mac'])
        ) {
            return null;
        }

        $expectedMac = hash_hmac(
            'sha256',
            $payload['iv'] . ':' . $payload['value'],
            $this->getAuthSecretMacKey()
        );

        if (!hash_equals($expectedMac, $payload['mac'])) {
            return null;
        }

        $iv = base64_decode($payload['iv'], true);
        $encrypted = base64_decode($payload['value'], true);

        if (!is_string($iv) || !is_string($encrypted)) {
            return null;
        }

        $decrypted = openssl_decrypt(
            $encrypted,
            self::AUTH_SECRET_CIPHER,
            $this->getAuthSecretEncryptionKey(),
            OPENSSL_RAW_DATA,
            $iv
        );

        return is_string($decrypted) && $decrypted !== '' ? $decrypted : null;
    }

    private function getAuthSecretEncryptionKey(): string
    {
        return hash('sha256', $this->getAuthSecretKeyMaterial() . '|encryption', true);
    }

    private function getAuthSecretMacKey(): string
    {
        return hash('sha256', $this->getAuthSecretKeyMaterial() . '|mac', true);
    }

    private function getAuthSecretKeyMaterial(): string
    {
        return implode('|', [
            wp_salt('auth'),
            wp_salt('secure_auth'),
            wp_salt('logged_in'),
            wp_salt('nonce'),
        ]);
    }
}
