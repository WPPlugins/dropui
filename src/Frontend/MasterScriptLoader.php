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
    }
}
