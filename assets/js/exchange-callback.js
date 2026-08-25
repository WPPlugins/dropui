const callbackPage = document.querySelector(
    '[data-dropui-exchange-callback]'
);

if (callbackPage) {
    try {
        localStorage.setItem(
            'dropui_connection_updated',
            String(Date.now())
        );
    } catch (error) {
        // Ignore localStorage errors.
    }

    if (window.opener && !window.opener.closed) {
        window.opener.location.reload();
    }

    const redirectUrl = callbackPage.dataset.dropuiRedirectUrl;

    if (redirectUrl) {
        window.location.href = redirectUrl;
    }
}
