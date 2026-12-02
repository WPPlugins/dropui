<?php

namespace DropUI\Admin;

use DropUI\Service\DropuiService;
use DropUI\Service\StoreService;

class ExchangeCallbackHandler
{
    public static function enqueueCompletionScript(): void
    {
        wp_enqueue_script(
            'dropui-exchange-callback',
            plugins_url('assets/js/exchange-callback.js', dirname(__DIR__, 2) . '/dropui-wordpress-app.php'),
            [],
            DROPUI_VERSION,
            true
        );
    }

    public function handle(): void
    {
        if (!is_user_logged_in() || !current_user_can('manage_options')) {
            wp_die(
                esc_html__('Unauthorized DropUI callback.', 'dropui'),
                esc_html__('Unauthorized', 'dropui'),
                ['response' => 403]
            );
        }

        // This is an external callback: DropUI redirects the browser back here with the params
        // below, so it is not a WordPress form submission and a nonce does not apply. Access is
        // authorized by current_user_can('manage_options') above, the single-use short-lived
        // exchange_code (validated server-side), and the local store_id match below.
        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        $storeId = isset($_GET['store_id'])
            ? sanitize_text_field(wp_unslash($_GET['store_id']))
            : '';

        $exchangeCode = isset($_GET['exchange_code'])
            ? sanitize_text_field(wp_unslash($_GET['exchange_code']))
            : '';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        if ($storeId === '' || $exchangeCode === '') {
            $this->redirectWithStatus('missing_exchange_params');
        }

        $storeService = new StoreService();
        $localStoreId = $storeService->getStoreId();

        if ($localStoreId === null || $localStoreId !== $storeId) {
            $this->redirectWithStatus('store_mismatch');
        }

        $dropuiService = new DropuiService();
        $result = $dropuiService->exchangeAuthSecret($storeId, $exchangeCode);

        if (
            ($result['status'] ?? '') !== 'ok'
            || ($result['store_id'] ?? '') !== $storeId
            || empty($result['auth_secret'])
            || !isset($result['master_script_url'])
            || !is_string($result['master_script_url'])
            || $result['master_script_url'] === ''
        ) {
            $this->redirectWithStatus('exchange_failed');
        }

        $authSecret = $result['auth_secret'];
        $masterScriptUrl = $result['master_script_url'];

        $storeService->saveAuthSecret($authSecret);
        $storeService->saveConnectedStoreId($storeId);
        $storeService->saveConnectedAdminEmail(get_option('admin_email'));
        $storeService->saveMasterScriptUrl($masterScriptUrl);

        $loginResult = $dropuiService->signedLogin($storeId, $authSecret);

        if (
            ($loginResult['status'] ?? '') === 'redirect'
            && !empty($loginResult['redirect_url'])
        ) {
            $this->redirectToDropuiWithOpenerRefresh($loginResult['redirect_url']);
        }

        $this->redirectWithStatus($loginResult['notice'] ?? 'connected_login_failed');
    }

    private function redirectToDropuiWithOpenerRefresh(string $redirectUrl): void
    {
        $safeRedirectUrl = esc_url_raw($redirectUrl);
        self::enqueueCompletionScript();

        header('Content-Type: text/html; charset=' . get_option('blog_charset'));

        ?>
        <!doctype html>
        <html>
        <head>
            <meta charset="<?php echo esc_attr(get_option('blog_charset')); ?>">
            <title><?php esc_html_e('Redirecting to DropUI', 'dropui'); ?></title>
        </head>
        <body
            data-dropui-exchange-callback
            data-dropui-redirect-url="<?php echo esc_url($safeRedirectUrl); ?>"
        >
            <p><?php esc_html_e('The WordPress site has been connected to DropUI. Redirecting...', 'dropui'); ?></p>

            <p>
                <a href="<?php echo esc_url($safeRedirectUrl); ?>"><?php esc_html_e('Open DropUI', 'dropui'); ?></a>
            </p>

            <?php wp_print_footer_scripts(); ?>
        </body>
        </html>
        <?php

        exit;
    }

    private function redirectWithStatus(string $status): void
    {
        wp_safe_redirect(
            add_query_arg(
                'dropui_status',
                $status,
                admin_url('admin.php?page=dropui')
            )
        );
        exit;
    }
}
