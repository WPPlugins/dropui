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
            $submitButtonLabel = __('Open DropUI dashboard', 'dropui');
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

                    ?>
                    <div class="wrap dropui-admin" data-dropui-admin>
                        <h1>DropUI</h1>
                        <div class="dropui-connection">
                            <h2><?php esc_html_e('Redirecting to DropUI...', 'dropui'); ?></h2>
                            <p>
                                <a class="button button-primary" href="<?php echo esc_url($result['redirect_url']); ?>">
                                    <?php esc_html_e('Open DropUI', 'dropui'); ?>
                                </a>
                            </p>
                        </div>
                    </div>
                    <?php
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
        $isPolish = substr(determine_locale(), 0, 2) === 'pl';
        $pricingUrl = $isPolish ? 'https://dropui.com/pl/cennik' : 'https://dropui.com/en/pricing';
        $scenariosUrl = $isPolish ? 'https://dropui.com/pl/scenariusze' : 'https://dropui.com/en/scenarios';
        $formUrl = admin_url('admin.php?page=dropui');
        $iconUrl = plugins_url('assets/images/dropui-icon.png', dirname(__DIR__, 2) . '/dropui-wordpress-app.php');

        if ($isConnected) {
            $connectionState = 'connected';
            $statusLabel = __('Connected', 'dropui');
            $heading = __('Your website is connected', 'dropui');
            $summary = __('Open the DropUI dashboard to create and publish campaigns.', 'dropui');
        } elseif ($isConnectionIncomplete) {
            $connectionState = 'incomplete';
            $statusLabel = __('Connection incomplete', 'dropui');
            $heading = __('Complete your connection', 'dropui');
            $summary = __('Some connection details are missing. Your website is not fully connected to DropUI yet.', 'dropui');
        } else {
            $connectionState = 'disconnected';
            $statusLabel = __('Not connected', 'dropui');
            $heading = __('Connect your website', 'dropui');
            $summary = __('Sign in or create a free DropUI account to connect your website.', 'dropui');
        }

        ?>
        <div
            class="wrap dropui-admin"
            data-dropui-admin
            data-connection-state="<?php echo esc_attr($connectionState); ?>"
            data-refresh-opener="<?php echo esc_attr(in_array($dropuiStatus, ['connected', 'connected_login_failed'], true) ? '1' : '0'); ?>"
        >
            <header class="dropui-intro">
                <h1 class="dropui-brand">
                    <img src="<?php echo esc_url($iconUrl); ?>" width="40" height="40" alt="">
                    <span><?php esc_html_e('DropUI - More Sales from the Traffic You Already Have', 'dropui'); ?></span>
                </h1>
                <p class="dropui-intro-summary"><?php esc_html_e('Capture leads, recover abandoned carts and grow sales. Reach visitors with relevant offers while they browse your site and after they leave.', 'dropui'); ?></p>
            </header>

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

            <section class="dropui-connection" aria-labelledby="dropui-heading">
                <div class="dropui-connection-main">
                    <p class="dropui-status dropui-status--<?php echo esc_attr($connectionState); ?>">
                        <span class="dashicons <?php echo esc_attr($isConnected ? 'dashicons-yes-alt' : 'dashicons-admin-links'); ?>" aria-hidden="true"></span>
                        <?php echo esc_html($statusLabel); ?>
                    </p>
                    <h2 id="dropui-heading"><?php echo esc_html($heading); ?></h2>
                    <?php if ($summary): ?>
                        <p class="dropui-summary"><?php echo esc_html($summary); ?></p>
                    <?php endif; ?>

                    <dl class="dropui-site">
                        <dt><?php esc_html_e('Website', 'dropui'); ?></dt>
                        <dd><?php echo esc_html(get_bloginfo('name')); ?></dd>
                        <dd class="dropui-site-url"><?php echo esc_html(home_url('/')); ?></dd>
                    </dl>

                    <form action="<?php echo esc_url($formUrl); ?>" method="post" target="_blank">
                        <?php wp_nonce_field('dropui_connect_store', 'dropui_nonce'); ?>
                        <input type="hidden" name="connect_store" value="1">
                        <button class="button button-primary dropui-connect-button" type="submit" aria-describedby="<?php echo esc_attr($isConnected ? 'dropui-connection-note' : 'dropui-free-note dropui-connection-note'); ?>">
                            <?php echo esc_html($submitButtonLabel); ?>
                            <span class="dashicons dashicons-external" aria-hidden="true"></span>
                        </button>
                        <?php if (!$isConnected): ?>
                            <p class="dropui-free" id="dropui-free-note"><span class="dashicons dashicons-yes" aria-hidden="true"></span><?php esc_html_e('No credit card required', 'dropui'); ?></p>
                        <?php endif; ?>
                        <p class="description" id="dropui-connection-note">
                            <?php esc_html_e('Opens in a new tab. Your WordPress panel stays open.', 'dropui'); ?>
                        </p>
                    </form>
                </div>

                <aside class="dropui-account" aria-labelledby="dropui-account-heading">
                    <?php if ($isConnected): ?>
                        <h3 id="dropui-account-heading"><?php esc_html_e('Campaigns and results', 'dropui'); ?></h3>
                        <ul class="dropui-checklist">
                            <li><span class="dashicons dashicons-layout" aria-hidden="true"></span><?php esc_html_e('Campaign editor and AI Assistant', 'dropui'); ?></li>
                            <li><span class="dashicons dashicons-filter" aria-hidden="true"></span><?php esc_html_e('Audiences and display rules', 'dropui'); ?></li>
                            <li><span class="dashicons dashicons-chart-bar" aria-hidden="true"></span><?php esc_html_e('Statistics and A/B tests', 'dropui'); ?></li>
                        </ul>
                    <?php else: ?>
                        <h3 id="dropui-account-heading"><?php esc_html_e('Start with the Free plan', 'dropui'); ?></h3>
                        <p class="description"><?php esc_html_e('Free plan limits apply. WhatsApp is billed separately.', 'dropui'); ?></p>
                    <?php endif; ?>
                    <a href="<?php echo esc_url($pricingUrl); ?>" target="_blank" rel="noopener noreferrer">
                        <?php esc_html_e('Plans and limits', 'dropui'); ?>
                        <span class="screen-reader-text"><?php esc_html_e('(opens in a new tab)', 'dropui'); ?></span>
                    </a>
                </aside>
            </section>

            <div class="dropui-guidance">
                <section aria-labelledby="dropui-first-campaign-heading">
                    <h2 id="dropui-first-campaign-heading"><?php esc_html_e('Start with one campaign', 'dropui'); ?></h2>
                    <?php if (!$isConnected): ?>
                        <p><?php esc_html_e('After connecting your website, you will create and publish campaigns in the DropUI dashboard.', 'dropui'); ?></p>
                    <?php endif; ?>
                    <p>
                        <?php
                        /* translators: %s: link to the ready-made campaign scenarios. */
                        printf(
                            esc_html__('Choose a %s, use the AI Assistant or create your own campaign. Based on your description, the Assistant suggests copy, a layout and calls to action.', 'dropui'),
                            '<a href="' . esc_url($scenariosUrl) . '" target="_blank" rel="noopener noreferrer">'
                            . esc_html__('ready-made scenario', 'dropui')
                            . '<span class="screen-reader-text"> ' . esc_html__('(opens in a new tab)', 'dropui') . '</span></a>'
                        );
                        ?>
                    </p>
                </section>
                <section aria-labelledby="dropui-onboarding-heading">
                    <h2 id="dropui-onboarding-heading"><?php esc_html_e('Help from an onboarding specialist', 'dropui'); ?></h2>
                    <p><?php esc_html_e('On the Start plan and above, a specialist helps you set up DropUI, create and launch campaigns, and review results. You also get advice on improvements and next steps.', 'dropui'); ?></p>
                </section>
            </div>

            <footer class="dropui-support">
                <div>
                    <h2><?php esc_html_e('Support', 'dropui'); ?></h2>
                    <a href="mailto:support@dropui.com">support@dropui.com</a>
                </div>
                <?php if ($isConnected): ?>
                    <form action="<?php echo esc_url($formUrl); ?>" method="post">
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
            </footer>
        </div>
        <?php
    }
}
