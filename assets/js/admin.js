document.addEventListener('DOMContentLoaded', function () {
    const adminPage = document.querySelector('[data-dropui-admin]');

    if (!adminPage) {
        return;
    }

    window.addEventListener('storage', function (event) {
        if (event.key === 'dropui_connection_updated') {
            window.location.reload();
        }
    });

    if (
        adminPage.dataset.refreshOpener === '1'
        && window.opener
        && !window.opener.closed
    ) {
        window.opener.location.reload();
    }

    const accountManager = adminPage.querySelector('[data-dropui-account-manager]');
    if (accountManager) {
        const closeOutside = function (event) {
            if (accountManager.open && !accountManager.contains(event.target)) {
                accountManager.open = false;
            }
        };
        document.addEventListener('pointerdown', closeOutside);
        document.addEventListener('focusin', closeOutside);
        accountManager.addEventListener('keydown', function (event) {
            if (event.key !== 'Escape' || !accountManager.open) {
                return;
            }
            event.preventDefault();
            event.stopPropagation();
            accountManager.open = false;
            accountManager.querySelector('summary').focus({ preventScroll: true });
        });
    }

    const disconnectButton = adminPage.querySelector(
        '[data-dropui-disconnect-confirm]'
    );

    if (disconnectButton) {
        disconnectButton.addEventListener('click', function (event) {
            const message = disconnectButton.dataset.dropuiDisconnectConfirm;

            if (message && !window.confirm(message)) {
                event.preventDefault();
            }
        });
    }
});
