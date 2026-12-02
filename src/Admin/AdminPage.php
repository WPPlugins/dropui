<?php

namespace DropUI\Admin;

use DropUI\Service\DropuiService;
use DropUI\Service\StoreService;
use DropUI\Service\WooCommerceSmsConsent;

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
        $isWooCommerce = $storeService->getPlatform() === 'woocommerce';
        $wasCommerceSyncEnabled = $isConnected && $storeService->hasCommerceSync();
        $wasConnected = $isConnected;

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

        $connectButtonLabel = $isWooCommerce ? __('Connect your store', 'dropui') : __('Connect to DropUI', 'dropui');
        $submitButtonLabel = $connectButtonLabel;

        if (StoreService::WOO_MARKETING_CONSENTS_ENABLED && isset($_POST['dropui_save_woo_sms'])) {
            $nonce = isset($_POST['dropui_woo_sms_nonce']) ? sanitize_text_field(wp_unslash($_POST['dropui_woo_sms_nonce'])) : '';
            if (!current_user_can('manage_options') || !wp_verify_nonce($nonce, 'dropui_save_woo_sms') ||
                !$isConnected || !$storeService->hasCommerceSync()) {
                $result = ['status' => 'error', 'message' => __('Form security check failed.', 'dropui')];
            } else {
                update_option(WooCommerceSmsConsent::OPTION, isset($_POST['dropui_woo_sms_checkout']) ? '1' : '0', false);
                $result = ['status' => 'success', 'message' => __('Settings saved.', 'dropui')];
            }
        }

        if (StoreService::WOO_MARKETING_CONSENTS_ENABLED && isset($_POST['dropui_save_mailpoet'])) {
            $nonce = isset($_POST['dropui_mailpoet_nonce']) ? sanitize_text_field(wp_unslash($_POST['dropui_mailpoet_nonce'])) : '';
            if (!current_user_can('manage_options') || !wp_verify_nonce($nonce, 'dropui_save_mailpoet') ||
                !$isConnected || !$storeService->hasCommerceSync() || !class_exists('MailPoet\\API\\API')) {
                $result = ['status' => 'error', 'message' => __('Form security check failed.', 'dropui')];
            } elseif (isset($_POST['dropui_mailpoet_sync']) && !isset($_POST['dropui_mailpoet_confirm'])) {
                $result = ['status' => 'error', 'message' => __('Confirm the marketing permission before enabling synchronization.', 'dropui')];
            } else {
                $enabled = isset($_POST['dropui_mailpoet_sync']);
                update_option('dropui_mailpoet_sync_enabled', $enabled ? '1' : '0', false);
                $result = ['status' => 'success', 'message' => __('Settings saved.', 'dropui')];
            }
        }

        if ($isConnected) {
            $submitButtonLabel = __('Open DropUI dashboard', 'dropui');
            if ($isWooCommerce && !$storeService->hasCommerceSync()) {
                $submitButtonLabel = __('Open DropUI and start synchronization', 'dropui');
            }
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
                    $submitButtonLabel = $connectButtonLabel;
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
                    $commerceSyncEnabled = $isConnected && $storeService->hasCommerceSync();
                    ExchangeCallbackHandler::enqueueCompletionScript();

                    ?>
                    <div
                        class="wrap dropui-admin"
                        data-dropui-exchange-callback
                        data-dropui-redirect-url="<?php echo esc_url($result['redirect_url']); ?>"
                        data-dropui-refresh-tabs="<?php echo esc_attr($wasCommerceSyncEnabled !== $commerceSyncEnabled ? '1' : '0'); ?>"
                    >
                        <h1><?php esc_html_e('Redirecting to DropUI...', 'dropui'); ?></h1>
                        <p>
                            <a class="dropui-button dropui-button--primary" href="<?php echo esc_url($result['redirect_url']); ?>">
                                <?php esc_html_e('Open DropUI', 'dropui'); ?>
                            </a>
                        </p>
                    </div>
                    <?php
                    return;
                }
            }
        }

        $dropuiStatus = isset($_GET['dropui_status'])
            ? sanitize_text_field(wp_unslash($_GET['dropui_status']))
            : '';
        if (!empty($result['notice'])) {
            $dropuiStatus = $result['notice'];
            $submitButtonLabel = __('Open DropUI and start synchronization', 'dropui');
        }

        $dropuiStatusMessages = [
            'connected' => [
                'tone' => 'success',
                'message' => __('The WordPress site has been connected to DropUI.', 'dropui'),
            ],
            'connected_login_failed' => [
                'tone' => 'warning',
                'message' => __('The WordPress site has been connected to DropUI, but automatic login failed. Try going to DropUI again.', 'dropui'),
            ],
            DropuiService::WOOCOMMERCE_SCOPE_CONFLICT => [
                'tone' => 'error',
                'message' => __('This domain already has a WooCommerce store connected to DropUI. Use a separate domain or subdomain for this store.', 'dropui'),
            ],
            DropuiService::WOOCOMMERCE_BRIDGE_UNAVAILABLE => [
                'tone' => 'error',
                'message' => __('WooCommerce synchronization could not start. Try again or contact your account manager.', 'dropui'),
            ],
            'missing_exchange_params' => [
                'tone' => 'error',
                'message' => __('The callback data from DropUI is missing.', 'dropui'),
            ],
            'store_mismatch' => [
                'tone' => 'error',
                'message' => __('The site identifier does not match this WordPress site.', 'dropui'),
            ],
            'exchange_failed' => [
                'tone' => 'error',
                'message' => __('Could not retrieve complete connection data from DropUI.', 'dropui'),
            ],
        ];

        $dropuiStatusNotice = $dropuiStatusMessages[$dropuiStatus] ?? null;
        $formUrl = admin_url('admin.php?page=dropui');
        $pluginFile = dirname(__DIR__, 2) . '/dropui-wordpress-app.php';
        $logoUrl = plugins_url('assets/images/dropui-logo.svg', $pluginFile);
        $panelIconsUrl = plugins_url('assets/images/panel-icons.svg', $pluginFile);
        $accountManagerName = 'Kornel Szwaja';
        $accountManagerPhotoUrl = plugins_url('assets/images/kornel-szwaja.png', $pluginFile);
        $commerceSyncEnabled = $isConnected && $storeService->hasCommerceSync();
        $connectionChanged = $wasConnected !== $isConnected || $wasCommerceSyncEnabled !== $commerceSyncEnabled;
        if ($connectionChanged) {
            ExchangeCallbackHandler::enqueueCompletionScript();
        }

        if ($isConnected) {
            $connectionState = 'connected';
            $heading = $isWooCommerce && $commerceSyncEnabled
                ? __('Your WooCommerce store is connected', 'dropui')
                : __('Your WordPress site is connected', 'dropui');
            $summary = '';
        } elseif ($isConnectionIncomplete) {
            $connectionState = 'incomplete';
            $heading = __('Complete your connection', 'dropui');
            $summary = __('Some connection details are missing. Your website is not fully connected to DropUI yet.', 'dropui');
        } else {
            $connectionState = 'disconnected';
            $heading = $isWooCommerce
                ? __('Grow sales in your WooCommerce store', 'dropui')
                : __('Collect contacts on your WordPress site', 'dropui');
            $summary = $isWooCommerce
                ? __('Connect your store to DropUI to recommend products based on purchase history and encourage repeat orders.', 'dropui')
                : __('Add a newsletter signup form. You will see new signups in DropUI.', 'dropui');
        }

        ?>
        <div
            class="wrap dropui-admin"
            data-dropui-admin
            <?php if ($connectionChanged): ?>data-dropui-exchange-callback<?php endif; ?>
            data-connection-state="<?php echo esc_attr($connectionState); ?>"
            data-refresh-opener="<?php echo esc_attr(in_array($dropuiStatus, ['connected', 'connected_login_failed'], true) ? '1' : '0'); ?>"
        >
            <header class="dropui-intro">
                <img class="dropui-brand" src="<?php echo esc_url($logoUrl); ?>" width="100" height="30" alt="DropUI">
                <h1><?php echo esc_html($heading); ?></h1>
                <?php if ($summary !== ''): ?>
                    <p class="dropui-intro-summary"><?php echo esc_html($summary); ?></p>
                <?php endif; ?>
            </header>

            <?php if ($dropuiStatusNotice): ?>
                <div class="dropui-feedback dropui-feedback--<?php echo esc_attr($dropuiStatusNotice['tone']); ?>" role="status">
                    <p><?php echo esc_html($dropuiStatusNotice['message']); ?></p>
                </div>
            <?php endif; ?>

            <?php if ($hasAdminEmailChanged): ?>
                <div class="dropui-feedback dropui-feedback--warning" role="status">
                    <p><?php esc_html_e('The WordPress administrator email address has changed since the site was connected to DropUI.', 'dropui'); ?></p>
                    <p>
                        <?php esc_html_e('Email used when connecting:', 'dropui'); ?>
                        <strong><?php echo esc_html($connectedAdminEmail); ?></strong>
                    </p>
                    <p>
                        <?php esc_html_e('Current WordPress email:', 'dropui'); ?>
                        <strong><?php echo esc_html($currentAdminEmail); ?></strong>
                    </p>
                    <p><?php esc_html_e('If this change was intentional, disconnect the integration and reconnect the WordPress site.', 'dropui'); ?></p>
                </div>
            <?php endif; ?>

            <?php if ($result && !empty($result['message'])): ?>
                <?php $resultIsError = ($result['status'] ?? '') === 'error'; ?>
                <div class="dropui-feedback dropui-feedback--<?php echo esc_attr($resultIsError ? 'error' : 'success'); ?>" role="<?php echo esc_attr($resultIsError ? 'alert' : 'status'); ?>">
                    <p><?php echo esc_html($result['message']); ?></p>
                </div>
            <?php endif; ?>

            <div class="dropui-page-flow">
                <section class="dropui-section" aria-labelledby="dropui-site-heading">
                    <h2 id="dropui-site-heading"><?php echo esc_html($isWooCommerce ? __('Your store', 'dropui') : __('Website', 'dropui')); ?></h2>
                    <dl class="dropui-columns dropui-data-fields">
                        <div>
                            <dt><?php esc_html_e('Site name', 'dropui'); ?></dt>
                            <dd><?php echo esc_html(get_bloginfo('name')); ?></dd>
                        </div>
                        <div>
                            <dt><?php esc_html_e('Site address', 'dropui'); ?></dt>
                            <dd><?php echo esc_html(home_url('/')); ?></dd>
                        </div>
                    </dl>

                    <?php if ($isWooCommerce && !$commerceSyncEnabled): ?>
                        <?php if ($isConnected): ?>
                            <p class="dropui-sync-help"><?php esc_html_e('Start synchronization to import products, orders and customer contact details.', 'dropui'); ?></p>
                        <?php else: ?>
                            <div class="dropui-woo-summary">
                                <p>
                                    <strong><?php esc_html_e('WooCommerce detected.', 'dropui'); ?></strong>
                                    <?php esc_html_e('After you connect, DropUI imports products, orders and customer contact details.', 'dropui'); ?>
                                </p>
                            </div>
                        <?php endif; ?>
                    <?php endif; ?>

                    <div class="dropui-connection-actions">
                        <form action="<?php echo esc_url($formUrl); ?>" method="post" target="_blank">
                            <?php wp_nonce_field('dropui_connect_store', 'dropui_nonce'); ?>
                            <input type="hidden" name="connect_store" value="1">
                            <button class="dropui-button dropui-button--primary dropui-connect-button" type="submit" aria-describedby="dropui-connection-note">
                                <?php echo esc_html($submitButtonLabel); ?>
                            </button>
                            <span class="screen-reader-text" id="dropui-connection-note">
                                <?php esc_html_e('Opens in a new tab. Your WordPress panel stays open.', 'dropui'); ?>
                            </span>
                        </form>
                        <?php if ($isConnected): ?>
                            <form action="<?php echo esc_url($formUrl); ?>" method="post">
                                <?php wp_nonce_field('dropui_disconnect_store', 'dropui_disconnect_nonce'); ?>
                                <button type="submit" name="disconnect_store" value="1" class="dropui-button dropui-button--disconnect"
                                    data-dropui-disconnect-confirm="<?php esc_attr_e('Are you sure you want to disconnect this WordPress site from your DropUI account?', 'dropui'); ?>">
                                    <?php esc_html_e('Disconnect DropUI integration', 'dropui'); ?>
                                </button>
                            </form>
                        <?php endif; ?>
                    </div>
                </section>

                <?php if (StoreService::WOO_MARKETING_CONSENTS_ENABLED && $commerceSyncEnabled): ?>
                    <section class="dropui-section" aria-labelledby="dropui-consents-heading">
                        <h2 id="dropui-consents-heading"><?php esc_html_e('Marketing consents', 'dropui'); ?></h2>
                        <div class="dropui-columns dropui-settings">
                            <form method="post" aria-labelledby="dropui-sms-heading">
                                <h3 id="dropui-sms-heading"><?php esc_html_e('SMS at checkout', 'dropui'); ?></h3>
                                <?php wp_nonce_field('dropui_save_woo_sms', 'dropui_woo_sms_nonce'); ?>
                                <label class="dropui-check">
                                    <input type="checkbox" name="dropui_woo_sms_checkout" value="1" <?php checked(get_option(WooCommerceSmsConsent::OPTION), '1'); ?>>
                                    <span><?php esc_html_e('Ask for SMS marketing consent at checkout', 'dropui'); ?></span>
                                </label>
                                <p class="dropui-help"><?php esc_html_e('Customers decide whether to subscribe. DropUI supports Polish phone numbers for SMS marketing.', 'dropui'); ?></p>
                                <?php if (!function_exists('woocommerce_register_additional_checkout_field')): ?>
                                    <p class="dropui-help"><?php esc_html_e('Update WooCommerce to collect SMS consent in the Checkout block.', 'dropui'); ?></p>
                                <?php endif; ?>
                                <button type="submit" name="dropui_save_woo_sms" value="1" class="dropui-button"><?php esc_html_e('Save SMS settings', 'dropui'); ?></button>
                            </form>

                            <?php if (class_exists('MailPoet\\API\\API')): ?>
                                <form method="post" aria-labelledby="dropui-mailpoet-heading">
                                    <h3 id="dropui-mailpoet-heading"><?php esc_html_e('Email from MailPoet', 'dropui'); ?></h3>
                                    <?php wp_nonce_field('dropui_save_mailpoet', 'dropui_mailpoet_nonce'); ?>
                                    <label class="dropui-check">
                                        <input type="checkbox" name="dropui_mailpoet_sync" value="1" <?php checked(get_option('dropui_mailpoet_sync_enabled'), '1'); ?>>
                                        <span><?php esc_html_e('Synchronize MailPoet newsletter subscriptions', 'dropui'); ?></span>
                                    </label>
                                    <label class="dropui-check">
                                        <input type="checkbox" name="dropui_mailpoet_confirm" value="1">
                                        <span><?php esc_html_e('I confirm that these lists contain permission to send this store’s marketing emails.', 'dropui'); ?></span>
                                    </label>
                                    <button type="submit" name="dropui_save_mailpoet" value="1" class="dropui-button"><?php esc_html_e('Save MailPoet settings', 'dropui'); ?></button>
                                </form>
                            <?php endif; ?>
                        </div>
                    </section>
                <?php endif; ?>
            </div>

            <details class="dropui-account-manager" data-dropui-account-manager>
                <summary class="dropui-button dropui-account-manager__trigger" aria-controls="dropui-account-manager-card">
                    <img src="<?php echo esc_url($accountManagerPhotoUrl); ?>" alt="" width="44" height="44">
                    <span class="dropui-account-manager__identity">
                        <strong><?php echo esc_html($accountManagerName); ?></strong>
                        <span><?php esc_html_e('Your account manager', 'dropui'); ?></span>
                    </span>
                </summary>
                <section class="dropui-account-manager__card" id="dropui-account-manager-card" aria-labelledby="dropui-account-manager-name">
                    <header class="dropui-account-manager__header">
                        <img src="<?php echo esc_url($accountManagerPhotoUrl); ?>" alt="" width="48" height="48">
                        <h2 id="dropui-account-manager-name"><?php echo esc_html($accountManagerName); ?></h2>
                    </header>
                    <p><?php esc_html_e('I can help you connect your store, choose a plan or launch a campaign. Email me.', 'dropui'); ?></p>
                    <div class="dropui-account-manager__links">
                        <a href="mailto:kornel@dropui.com">
                            <svg class="dropui-icon" width="20" height="20" aria-hidden="true" focusable="false">
                                <use href="<?php echo esc_url($panelIconsUrl . '#email'); ?>"></use>
                            </svg>
                            <span>kornel@dropui.com</span>
                        </a>
                    </div>
                </section>
            </details>
        </div>
        <?php
    }
}
