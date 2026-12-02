document.addEventListener('DOMContentLoaded', function () {
    var countdown = document.getElementById('redenlace-qr-countdown');
    var expiredMessage = document.getElementById('redenlace-qr-expired');
    var payment = document.getElementById('redenlace-payment');
    var statusMessage = document.getElementById('redenlace-payment-status');
    var qrImage = document.getElementById('redenlace-qr-image');
    var qrDownload = document.getElementById('redenlace-qr-download');
    var retry = document.getElementById('redenlace-qr-retry');
    var expiry = document.getElementById('redenlace-qr-expiry');
    var waiting = document.getElementById('redenlace-qr-waiting');

    // If PHP could not send a Location header, leave the POST history entry
    // through a same-origin GET so a refresh does not resubmit checkout.
    var recoveryUrl = payment ? payment.getAttribute('data-recovery-url') : '';
    if (recoveryUrl) {
        window.location.replace(recoveryUrl);
        return;
    }

    if (!countdown) {
        return;
    }

    var expiresAt = parseInt(countdown.getAttribute('data-expires-at'), 10);
    if (isNaN(expiresAt)) {
        return;
    }

    var timer = null;
    var statusTimer = null;
    var finished = false;

    var showStatus = function (status) {
        if (status === 'CONFIRMANDO') {
            statusMessage.textContent = 'Estamos confirmando tu pago. Por favor espera un momento.';
            statusMessage.hidden = false;
            payment.className = payment.className.replace(/\s*redenlace-payment--\S+/g, '') + ' redenlace-payment--confirmando';
            return;
        }
        var messages = {
            PAGADO: 'Pago confirmado. Serás redirigido a la confirmación de tu pedido.',
            REVISION: 'Recibimos una confirmación de pago que requiere revisión. Contacta a la tienda antes de intentar otro pago.',
            CANCELADO: 'El pago fue cancelado. Contacta a la tienda para revisar tu pedido.',
            EXPIRADO: 'El código QR venció. Puedes generar uno nuevo para pagar tu pedido.',
            ERROR: 'No fue posible confirmar el pago. Contacta a la tienda para revisar tu pedido.'
        };
        if (!messages[status]) {
            return;
        }

        finished = true;
        payment.className = payment.className.replace(/\s*redenlace-payment--\S+/g, '') + ' redenlace-payment--' + status.toLowerCase();
        statusMessage.textContent = messages[status];
        statusMessage.hidden = false;
        if (qrImage) {
            qrImage.hidden = true;
        }
        if (qrDownload) {
            qrDownload.hidden = true;
        }
        if (retry && status === 'EXPIRADO') {
            retry.hidden = false;
        }
        if (expiry) {
            expiry.hidden = true;
        }
        if (waiting) {
            waiting.hidden = true;
        }
        if (expiredMessage) {
            expiredMessage.hidden = true;
        }
        if (timer !== null) {
            window.clearInterval(timer);
        }
        if (statusTimer !== null) {
            window.clearInterval(statusTimer);
        }

        if (status === 'PAGADO') {
            window.setTimeout(function () {
                window.location.assign(statusMessage.getAttribute('data-confirmation-url'));
            }, 1500);
        }
    };

    var fetchStatus = function () {
        var statusUrl = statusMessage ? statusMessage.getAttribute('data-status-url') : '';
        if (finished || !statusUrl || !window.fetch) {
            return;
        }
        window.fetch(statusUrl, {
            credentials: 'same-origin',
            headers: {'Accept': 'application/json'}
        }).then(function (response) {
            if (!response.ok) {
                throw new Error('Unable to retrieve payment status.');
            }
            return response.json();
        }).then(function (result) {
            if (result && typeof result.status === 'string') {
                if (result.status === 'PAGADO' && typeof result.confirmation_url === 'string' && result.confirmation_url) {
                    statusMessage.setAttribute('data-confirmation-url', result.confirmation_url);
                }
                showStatus(result.status);
            }
        }).catch(function () {
            // Keep the payment screen usable. The next polling attempt may succeed.
        });
    };

    var render = function () {
        var remaining = Math.max(0, Math.ceil(expiresAt - (Date.now() / 1000)));
        var hours = Math.floor(remaining / 3600);
        var minutes = Math.floor((remaining % 3600) / 60);
        var seconds = remaining % 60;
        var pad = function (value) {
            return value < 10 ? '0' + value : String(value);
        };

        countdown.textContent = pad(hours) + ':' + pad(minutes) + ':' + pad(seconds);
        if (remaining === 0) {
            if (qrImage) {
                qrImage.hidden = true;
            }
            if (qrDownload) {
                qrDownload.hidden = true;
            }
            if (expiredMessage) {
                expiredMessage.hidden = false;
            }
        }
    };

    render();
    timer = window.setInterval(render, 1000);
    fetchStatus();
    statusTimer = window.setInterval(fetchStatus, 4000);
});
