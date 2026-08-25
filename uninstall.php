<?php

use DropUI\Service\DropuiService;
use DropUI\Service\StoreService;

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

require_once __DIR__ . '/vendor/autoload.php';

function dropui_uninstall_current_site(): void
{
    $storeService = new StoreService();

    try {
        $connectedStoreId = $storeService->getConnectedStoreId();
        $authSecret = $storeService->getAuthSecret();

        if (
            $connectedStoreId !== null
            && $authSecret !== null
        ) {
            (new DropuiService())->disconnectStore(
                $connectedStoreId,
                $authSecret
            );
        }
    } catch (\Throwable $exception) {
        // Remote disconnect is best-effort during uninstall; local data is always cleared in finally.
        unset($exception);
    } finally {
        $storeService->clearAllData();
    }
}

if (is_multisite()) {
    $dropui_sites = get_sites([
        'number' => 0,
    ]);

    foreach ($dropui_sites as $dropui_site) {
        switch_to_blog((int) $dropui_site->blog_id);

        try {
            dropui_uninstall_current_site();
        } finally {
            restore_current_blog();
        }
    }

    return;
}

dropui_uninstall_current_site();
