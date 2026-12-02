<?php

namespace DropUI\Service;

class DropuiService
{
    public const WOOCOMMERCE_SCOPE_CONFLICT = 'woocommerce_scope_conflict';
    public const WOOCOMMERCE_BRIDGE_UNAVAILABLE = 'woocommerce_bridge_unavailable';

    private function getConfig(): array
    {
        $pluginRoot = dirname(__DIR__, 2);

        $configPath = $pluginRoot . '/config/dropui.php';
        $exampleConfigPath = $pluginRoot . '/config/dropui.example.php';

        if (file_exists($configPath)) {
            return require $configPath;
        }

        if (file_exists($exampleConfigPath)) {
            return require $exampleConfigPath;
        }

        return [
            'base_url' => '',
        ];
    }

    private function getEffectivePort(array $urlParts): int
    {
        if (!empty($urlParts['port'])) {
            return (int) $urlParts['port'];
        }

        return strtolower($urlParts['scheme'] ?? '') === 'https' ? 443 : 80;
    }

    private function isDropuiUrlAllowed(?string $url, string $baseUrl): bool
    {
        if (empty($url) || empty($baseUrl)) {
            return false;
        }

        $urlParts = wp_parse_url($url);
        $baseUrlParts = wp_parse_url($baseUrl);

        if (!is_array($urlParts) || !is_array($baseUrlParts)) {
            return false;
        }

        if (
            empty($urlParts['scheme'])
            || empty($urlParts['host'])
            || empty($baseUrlParts['scheme'])
            || empty($baseUrlParts['host'])
        ) {
            return false;
        }

        if (!empty($urlParts['fragment'])) {
            return false;
        }

        return strtolower($urlParts['scheme']) === strtolower($baseUrlParts['scheme'])
            && strtolower($urlParts['host']) === strtolower($baseUrlParts['host'])
            && $this->getEffectivePort($urlParts) === $this->getEffectivePort($baseUrlParts);
    }

    private function shouldReconnectAfterSignedLoginError(int $httpCode, array $data): bool
    {
        if ($httpCode !== 400) {
            return false;
        }

        $message = $data['error'] ?? $data['message'] ?? '';

        return in_array($message, [
            'WordPress site is not connected',
            'Invalid signed login signature',
            'Invalid signed request signature',
        ], true);
    }

    public function connectStore(array $storeData): array
    {
        $config = $this->getConfig();

        $baseUrl = rtrim($config['base_url'] ?? '', '/');

        if (empty($baseUrl)) {
            return [
                'status' => 'error',
                'message' => __('Missing DropUI base_url configuration.', 'dropui'),
                'payload' => $storeData,
            ];
        }

        $launchUrl = $baseUrl . '/wordpress/launch/';

        $payload = [
            'store_id' => $storeData['store_id'],
            'store_name' => $storeData['store_name'],
            'store_url' => $storeData['store_url'],
            'callback_url' => $storeData['callback_url'],
            'admin_email' => $storeData['admin_email'],
            'platform' => $storeData['platform'] ?? 'wordpress',
            'has_auth_secret' => !empty($storeData['has_auth_secret']),
        ];

        $headers = [
            'Content-Type' => 'application/json',
        ];

        $response = wp_remote_post(
            $launchUrl,
            [
                'headers' => $headers,
                'body' => wp_json_encode($payload),
                'timeout' => 15,
            ]
        );

        if (is_wp_error($response)) {
            return [
                'status' => 'error',
                'message' => $response->get_error_message(),
                'launch_url' => $launchUrl,
                'payload' => $payload,
            ];
        }

        $httpCode = wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body, true);

        if (!is_array($data)) {
            return [
                'status' => 'error',
                'message' => __('Invalid JSON response from DropUI.', 'dropui'),
                'http_code' => $httpCode,
                'launch_url' => $launchUrl,
                'payload' => $payload,
                'raw_body' => $body,
            ];
        }

        $redirectUrl = $data['redirect_url'] ?? $data['redirect'] ?? null;

        if ($httpCode >= 200 && $httpCode < 300 && !empty($redirectUrl)) {
            if (!$this->isDropuiUrlAllowed($redirectUrl, $baseUrl)) {
                return [
                    'status' => 'error',
                    'message' => __('Invalid redirect URL from DropUI.', 'dropui'),
                    'http_code' => $httpCode,
                    'launch_url' => $launchUrl,
                    'payload' => $payload,
                    'data' => $data,
                ];
            }

            return [
                'status' => 'redirect',
                'redirect_url' => $redirectUrl,
                'http_code' => $httpCode,
                'launch_url' => $launchUrl,
                'payload' => $payload,
                'data' => $data,
            ];
        }

        return [
            'status' => 'error',
            'message' => $data['error'] ?? $data['message'] ?? __('Missing redirect URL from DropUI.', 'dropui'),
            'http_code' => $httpCode,
            'launch_url' => $launchUrl,
            'payload' => $payload,
            'data' => $data,
        ];
    }
    
    public function exchangeAuthSecret(string $storeId, string $exchangeCode): array
    {
        $config = $this->getConfig();

        $baseUrl = rtrim($config['base_url'] ?? '', '/');

        if (empty($baseUrl)) {
            return [
                'status' => 'error',
                'message' => __('Missing DropUI base_url configuration.', 'dropui'),
            ];
        }

        $exchangeUrl = $baseUrl . '/wordpress/exchange/';

        $payload = [
            'store_id' => $storeId,
            'exchange_code' => $exchangeCode,
        ];

        $response = wp_remote_post(
            $exchangeUrl,
            [
                'headers' => [
                    'Content-Type' => 'application/json',
                ],
                'body' => wp_json_encode($payload),
                'timeout' => 15,
            ]
        );

        if (is_wp_error($response)) {
            return [
                'status' => 'error',
                'message' => $response->get_error_message(),
                'exchange_url' => $exchangeUrl,
            ];
        }

        $httpCode = wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body, true);

        if (!is_array($data)) {
            return [
                'status' => 'error',
                'message' => __('Invalid JSON response from DropUI.', 'dropui'),
                'http_code' => $httpCode,
                'exchange_url' => $exchangeUrl,
                'raw_body' => $body,
            ];
        }

        $masterScriptUrl = $data['master_script_url'] ?? null;

        if (
            $httpCode >= 200
            && $httpCode < 300
            && ($data['status'] ?? '') === 'ok'
            && !empty($data['store_id'])
            && !empty($data['auth_secret'])
            && is_string($masterScriptUrl)
            && $masterScriptUrl !== ''
        ) {
            if (!$this->isDropuiUrlAllowed($masterScriptUrl, $baseUrl)) {
                return [
                    'status' => 'error',
                    'message' => __('Invalid master script URL from DropUI.', 'dropui'),
                    'http_code' => $httpCode,
                    'exchange_url' => $exchangeUrl,
                    'data' => $data,
                ];
            }

            return [
                'status' => 'ok',
                'store_id' => $data['store_id'],
                'auth_secret' => $data['auth_secret'],
                'master_script_url' => $masterScriptUrl,
                'http_code' => $httpCode,
                'exchange_url' => $exchangeUrl,
            ];
        }

        return [
            'status' => 'error',
            'message' => $data['error'] ?? $data['message'] ?? __('Failed to exchange the DropUI connection code.', 'dropui'),
            'http_code' => $httpCode,
            'exchange_url' => $exchangeUrl,
            'data' => $data,
        ];
    }

    public function signedLogin(string $storeId, string $authSecret): array
    {
        $config = $this->getConfig();

        $baseUrl = rtrim($config['base_url'] ?? '', '/');

        if (empty($baseUrl)) {
            return [
                'status' => 'error',
                'message' => __('Missing DropUI base_url configuration.', 'dropui'),
            ];
        }

        if (empty($storeId) || empty($authSecret)) {
            return [
                'status' => 'error',
                'message' => __('Missing signed login credentials for the WordPress site.', 'dropui'),
            ];
        }

        $loginUrl = $baseUrl . '/wordpress/login/';

        $timestamp = (string) time();

        try {
            $nonce = bin2hex(random_bytes(16));
        } catch (\Exception $exception) {
            $nonce = wp_generate_uuid4();
        }

        $action = 'login';

        $message = implode("\n", [
            $action,
            $storeId,
            $timestamp,
            $nonce,
        ]);

        $signature = hash_hmac('sha256', $message, $authSecret);

        // Report the current platform on every admin login so DropUI relabels
        // the site when WooCommerce is installed or removed after connecting.
        // The backend verifies it with a second signature over the same
        // message extended by a version marker and the platform value.
        $storeService = new StoreService();
        $platform = $storeService->getPlatform();
        $platformSignature = hash_hmac(
            'sha256',
            $message . "\n2\n" . $platform,
            $authSecret
        );

        $payload = [
            'action' => $action,
            'store_id' => $storeId,
            'timestamp' => $timestamp,
            'nonce' => $nonce,
            'signature' => $signature,
            'platform' => $platform,
            'platform_signature' => $platformSignature,
        ];
        if ($platform === 'woocommerce') {
            $payload['commerce_bridge'] = '1';
            $payload['commerce_bridge_signature'] = hash_hmac(
                'sha256',
                $message . "\n2\n" . $platform . "\ncommerce_bridge:1",
                $authSecret
            );
        }

        $response = wp_remote_post(
            $loginUrl,
            [
                'headers' => [
                    'Content-Type' => 'application/json',
                ],
                'body' => wp_json_encode($payload),
                'timeout' => 15,
            ]
        );

        if (is_wp_error($response)) {
            return [
                'status' => 'error',
                'message' => $response->get_error_message(),
                'login_url' => $loginUrl,
            ];
        }

        $httpCode = wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body, true);

        if (!is_array($data)) {
            return [
                'status' => 'error',
                'message' => __('Invalid JSON response from DropUI.', 'dropui'),
                'http_code' => $httpCode,
                'login_url' => $loginUrl,
                'raw_body' => $body,
            ];
        }

        $code = $data['code'] ?? '';
        if ($httpCode === 409 && in_array($code, [self::WOOCOMMERCE_SCOPE_CONFLICT, self::WOOCOMMERCE_BRIDGE_UNAVAILABLE], true)) {
            $storeService->disableCommerceSync();
            return [
                'status' => 'error',
                'notice' => $code,
            ];
        }

        $redirectUrl = $data['login_url'] ?? null;

        if (
            $httpCode >= 200
            && $httpCode < 300
            && ($data['status'] ?? '') === 'ok'
            && !empty($redirectUrl)
        ) {
            if (!$this->isDropuiUrlAllowed($redirectUrl, $baseUrl)) {
                return [
                    'status' => 'error',
                    'message' => __('Invalid login URL from DropUI.', 'dropui'),
                    'http_code' => $httpCode,
                    'login_url' => $loginUrl,
                    'data' => $data,
                ];
            }

            if ($platform === 'woocommerce') {
                if (($data['commerce_bridge_ready'] ?? null) === true) {
                    $storeService->enableCommerceSync();
                } elseif (array_key_exists('commerce_bridge_ready', $data) || !$storeService->hasCommerceSync()) {
                    $storeService->disableCommerceSync();
                    return [
                        'status' => 'error',
                        'notice' => self::WOOCOMMERCE_BRIDGE_UNAVAILABLE,
                    ];
                }
            } else {
                $storeService->disableCommerceSync();
            }

            return [
                'status' => 'redirect',
                'redirect_url' => $redirectUrl,
                'http_code' => $httpCode,
                'login_url' => $loginUrl,
                'data' => $data,
            ];
        }

        $message = $data['error'] ?? $data['message'] ?? __('Failed to create a signed login URL for the WordPress site.', 'dropui');

        $result = [
            'status' => 'error',
            'message' => $message,
            'http_code' => $httpCode,
            'login_url' => $loginUrl,
            'data' => $data,
        ];

        if ($this->shouldReconnectAfterSignedLoginError($httpCode, $data)) {
            $result['requires_reconnect'] = true;
        }

        return $result;
    }

    public function disconnectStore(string $storeId, string $authSecret): array
    {
        $config = $this->getConfig();

        $baseUrl = rtrim($config['base_url'] ?? '', '/');

        if (empty($baseUrl)) {
            return [
                'status' => 'error',
                'message' => __('Missing DropUI base_url configuration.', 'dropui'),
            ];
        }

        if (empty($storeId) || empty($authSecret)) {
            return [
                'status' => 'error',
                'message' => __('Missing disconnect credentials for the WordPress site.', 'dropui'),
            ];
        }

        $disconnectUrl = $baseUrl . '/wordpress/disconnect/';

        $timestamp = (string) time();

        try {
            $nonce = bin2hex(random_bytes(16));
        } catch (\Exception $exception) {
            $nonce = wp_generate_uuid4();
        }

        $action = 'disconnect';

        $message = implode("\n", [
            $action,
            $storeId,
            $timestamp,
            $nonce,
        ]);

        $signature = hash_hmac('sha256', $message, $authSecret);

        $payload = [
            'action' => $action,
            'store_id' => $storeId,
            'timestamp' => $timestamp,
            'nonce' => $nonce,
            'signature' => $signature,
        ];

        $response = wp_remote_post(
            $disconnectUrl,
            [
                'headers' => [
                    'Content-Type' => 'application/json',
                ],
                'body' => wp_json_encode($payload),
                'timeout' => 15,
            ]
        );

        if (is_wp_error($response)) {
            return [
                'status' => 'error',
                'message' => $response->get_error_message(),
                'disconnect_url' => $disconnectUrl,
            ];
        }

        $httpCode = wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body, true);

        if (!is_array($data)) {
            return [
                'status' => 'error',
                'message' => __('Invalid JSON response from DropUI.', 'dropui'),
                'http_code' => $httpCode,
                'disconnect_url' => $disconnectUrl,
                'raw_body' => $body,
            ];
        }

        if (
            $httpCode >= 200
            && $httpCode < 300
            && ($data['status'] ?? '') === 'ok'
            && !empty($data['disconnected'])
        ) {
            return [
                'status' => 'disconnected',
                'message' => __('The DropUI integration has been disconnected.', 'dropui'),
                'http_code' => $httpCode,
                'disconnect_url' => $disconnectUrl,
                'data' => $data,
            ];
        }

        return [
            'status' => 'error',
            'message' => $data['error'] ?? $data['message'] ?? __('Failed to disconnect the WordPress site from DropUI.', 'dropui'),
            'http_code' => $httpCode,
            'disconnect_url' => $disconnectUrl,
            'data' => $data,
        ];
    }
}
