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
