<?php

namespace DropUI\Admin;

use DropUI\Service\DropuiService;
use DropUI\Service\StoreService;

class AdminPage
{
    public static function render()
    {
        $result = null;
        $storeService = new StoreService();

        $authSecret = $storeService->getAuthSecret();
        $connectedStoreId = $storeService->getConnectedStoreId();
        $masterScriptUrl = $storeService->getMasterScriptUrl();
        $currentAdminEmail = get_option('admin_email');
        $connectedAdminEmail = $storeService->getConnectedAdminEmail();

        $isConnected = $storeService->hasCompleteConnection();

        if (
            $isConnected
            && $connectedAdminEmail === null
            && is_string($currentAdminEmail)
            && $currentAdminEmail !== ''
        ) {
            $storeService->saveConnectedAdminEmail($currentAdminEmail);
            $connectedAdminEmail = $currentAdminEmail;
        }

        $hasAdminEmailChanged = (
            $isConnected
            && $connectedAdminEmail !== null
            && is_string($currentAdminEmail)
            && $currentAdminEmail !== ''
            && $connectedAdminEmail !== $currentAdminEmail
        );
        $isConnectionIncomplete = (
            !$isConnected
            && (
                $authSecret !== null
                || $connectedStoreId !== null
                || $masterScriptUrl !== null
            )
        );

        $submitButtonLabel = __('Connect to DropUI', 'dropui');

        if ($isConnected) {
            $submitButtonLabel = __('Open DropUI', 'dropui');
        } elseif ($isConnectionIncomplete) {
            $submitButtonLabel = __('Reconnect to DropUI', 'dropui');
        }

        if (isset($_POST['disconnect_store'])) {
            if (
                !isset($_POST['dropui_disconnect_nonce']) ||
                !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['dropui_disconnect_nonce'])), 'dropui_disconnect_store')
            ) {
                $result = [
                    'status' => 'error',
                    'message' => __('Form security check failed.', 'dropui'),
                ];
            } elseif (!$isConnected) {
                $result = [
                    'status' => 'error',
                    'message' => __('The WordPress site is not currently connected to DropUI.', 'dropui'),
                ];
            } else {
                $dropuiService = new DropuiService();
                $result = $dropuiService->disconnectStore($connectedStoreId, $authSecret);

                if (($result['status'] ?? '') === 'disconnected') {
                    $storeService->clearConnection();

                    $connectedStoreId = null;
                    $authSecret = null;
                    $masterScriptUrl = null;
                    $connectedAdminEmail = null;
                    $hasAdminEmailChanged = false;
                    $isConnected = false;
                    $isConnectionIncomplete = false;
                    $submitButtonLabel = __('Connect to DropUI', 'dropui');
                }
            }
        }


        if (isset($_POST['connect_store'])) {
            if (
                !isset($_POST['dropui_nonce']) ||
                !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['dropui_nonce'])), 'dropui_connect_store')
            ) {
                $result = [
                    'status' => 'error',
                    'message' => __('Form security check failed.', 'dropui'),
                ];
            } else {
                $dropuiService = new DropuiService();

                $storeData = $storeService->getStoreData();

                if ($isConnected) {
                    $result = $dropuiService->signedLogin($connectedStoreId, $authSecret);

                    if (
                        ($result['status'] ?? '') === 'error'
                        && !empty($result['requires_reconnect'])
                    ) {
                        $storeData['has_auth_secret'] = false;
                        $result = $dropuiService->connectStore($storeData);
                    }
                } else {
                    $storeData['has_auth_secret'] = false;
                    $result = $dropuiService->connectStore($storeData);
                }

                if (($result['status'] ?? '') === 'redirect' && !empty($result['redirect_url'])) {
                    wp_add_inline_script(
                        'dropui-admin',
                        'window.location.href = ' . wp_json_encode($result['redirect_url']) . ';'
                    );

                    echo '<p>' . esc_html__('Redirecting to DropUI...', 'dropui') . '</p>';
                    return;
                }
            }
        }

        $dropuiStatus = isset($_GET['dropui_status'])
            ? sanitize_text_field(wp_unslash($_GET['dropui_status']))
            : '';

        $dropuiStatusMessages = [
            'connected' => [
                'class' => 'notice-success',
                'message' => __('The WordPress site has been connected to DropUI.', 'dropui'),
            ],
            'connected_login_failed' => [
                'class' => 'notice-warning',
                'message' => __('The WordPress site has been connected to DropUI, but automatic login failed. Try going to DropUI again.', 'dropui'),
            ],
            'missing_exchange_params' => [
                'class' => 'notice-error',
                'message' => __('The callback data from DropUI is missing.', 'dropui'),
            ],
            'store_mismatch' => [
                'class' => 'notice-error',
                'message' => __('The site identifier does not match this WordPress site.', 'dropui'),
            ],
            'exchange_failed' => [
                'class' => 'notice-error',
                'message' => __('Could not retrieve complete connection data from DropUI.', 'dropui'),
            ],
        ];

        $dropuiStatusNotice = $dropuiStatusMessages[$dropuiStatus] ?? null;

        ?>
        <div
            class="wrap"
            data-dropui-admin
            data-refresh-opener="<?php echo esc_attr(in_array($dropuiStatus, ['connected', 'connected_login_failed'], true) ? '1' : '0'); ?>"
        >
            <h1>DropUI</h1>

            <?php if ($dropuiStatusNotice): ?>
                <div class="notice <?php echo esc_attr($dropuiStatusNotice['class']); ?> is-dismissible">
                    <p><?php echo esc_html($dropuiStatusNotice['message']); ?></p>
                </div>
            <?php endif; ?>

            <?php if ($hasAdminEmailChanged): ?>
                <div class="notice notice-warning">
                    <p>
                        <strong><?php esc_html_e('Warning:', 'dropui'); ?></strong>
                        <?php esc_html_e('The WordPress administrator email address has changed since the site was connected to DropUI.', 'dropui'); ?>
                    </p>
                    <p>
                        <?php esc_html_e('Email used when connecting:', 'dropui'); ?>
                        <strong><?php echo esc_html($connectedAdminEmail); ?></strong><br>
                        <?php esc_html_e('Current WordPress email:', 'dropui'); ?>
                        <strong><?php echo esc_html($currentAdminEmail); ?></strong>
                    </p>
                    <p>
                        <?php esc_html_e('If this change was intentional, disconnect the integration and reconnect the WordPress site.', 'dropui'); ?>
                    </p>
                </div>
            <?php endif; ?>

            <?php if ($result && !empty($result['message'])): ?>
                <div class="notice <?php echo esc_attr(($result['status'] ?? '') === 'error' ? 'notice-error' : 'notice-success'); ?> is-dismissible">
                    <p><?php echo esc_html($result['message']); ?></p>
                </div>
            <?php endif; ?>

            <form method="post" target="_blank">
                <?php wp_nonce_field('dropui_connect_store', 'dropui_nonce'); ?>
                <input type="hidden" name="connect_store" value="1">
                <?php submit_button($submitButtonLabel); ?>
            </form>

            <?php if ($isConnected): ?>
                <p><strong><?php esc_html_e('Status:', 'dropui'); ?></strong> <?php esc_html_e('The WordPress site is connected to DropUI.', 'dropui'); ?></p>
            <?php elseif ($isConnectionIncomplete): ?>
                <p><strong><?php esc_html_e('Status:', 'dropui'); ?></strong> <?php esc_html_e('The DropUI connection is incomplete. Reconnect the WordPress site.', 'dropui'); ?></p>
            <?php else: ?>
                <p><strong><?php esc_html_e('Status:', 'dropui'); ?></strong> <?php esc_html_e('The WordPress site is not connected to DropUI yet.', 'dropui'); ?></p>
            <?php endif; ?>

            <?php if ($isConnected): ?>
                <form method="post">
                    <?php wp_nonce_field('dropui_disconnect_store', 'dropui_disconnect_nonce'); ?>
                    <?php submit_button(
                        __('Disconnect DropUI integration', 'dropui'),
                        'secondary',
                        'disconnect_store',
                        false,
                        [
                            'data-dropui-disconnect-confirm' => __('Are you sure you want to disconnect this WordPress site from your DropUI account?', 'dropui'),
                        ]
                    ); ?>
                </form>
            <?php endif; ?>
        </div>
        <?php
    }
}
