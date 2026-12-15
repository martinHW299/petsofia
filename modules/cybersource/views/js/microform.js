(function () {
    'use strict';
    var root = document.getElementById('cybersource-microform');
    if (!root || root.dataset.initialized) { return; }
    root.dataset.initialized = '1';
    var form = document.getElementById('cybersource-form');
    var status = document.getElementById('cybersource-status');
    var submit = document.getElementById('cybersource-submit');
    var reload = document.getElementById('cybersource-reload');
    var microform = null;
    var fields = [];
    var expiry = 0;
    var busy = false;
    var generation = 0;
    var script = null;

    function message(name) { status.textContent = root.dataset[name]; }
    function request(data) {
        data.csrf = root.dataset.csrf;
        return fetch(root.dataset.api, {
            method: 'POST', credentials: 'same-origin', cache: 'no-store',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8' },
            body: new URLSearchParams(data).toString()
        }).then(function (response) {
            if (!response.ok) { throw new Error('request'); }
            return response.json();
        });
    }
    function clearFields() {
        fields.forEach(function (field) { try { field.unload(); } catch (ignore) {} });
        fields = [];
        microform = null;
        document.getElementById('cybersource-number').textContent = '';
        document.getElementById('cybersource-security').textContent = '';
    }
    function fail(name) { submit.disabled = true; reload.hidden = false; message(name); }
    function initialize() {
        if (busy) { return; }
        busy = true;
        var current = ++generation;
        clearFields();
        submit.disabled = true;
        reload.hidden = true;
        message('loading');
        request({ operation: 'context' }).then(function (data) {
            if (current !== generation || !data.captureContext || !data.clientLibrary || !data.clientLibraryIntegrity || !data.expiration) {
                throw new Error('context');
            }
            expiry = Number(data.expiration) * 1000;
            return new Promise(function (resolve, reject) {
                if (script) { script.remove(); script = null; }
                script = document.createElement('script');
                script.src = data.clientLibrary;
                script.integrity = data.clientLibraryIntegrity;
                script.crossOrigin = 'anonymous';
                script.onload = function () { resolve(data.captureContext); };
                script.onerror = reject;
                document.head.appendChild(script);
            });
        }).then(function (context) {
            if (current !== generation || Date.now() >= expiry || typeof window.Flex !== 'function') { throw new Error('expired'); }
            var flex = new window.Flex(context);
            microform = flex.microform({});
            var number = microform.createField('number', { placeholder: '•••• •••• •••• ••••' });
            var security = microform.createField('securityCode', { placeholder: '•••' });
            fields = [number, security];
            number.load('#cybersource-number');
            security.load('#cybersource-security');
            submit.disabled = false;
            message('ready');
        }).catch(function () { clearFields(); fail('error'); }).then(function () { busy = false; });
    }
    reload.addEventListener('click', initialize);
    form.addEventListener('submit', function (event) {
        event.preventDefault();
        if (busy || !microform) { return; }
        if (Date.now() >= expiry) { clearFields(); fail('expired'); return; }
        var name = document.getElementById('cybersource-name').value.trim();
        var month = document.getElementById('cybersource-month').value.trim();
        var year = document.getElementById('cybersource-year').value.trim();
        var now = new Date();
        if (!name || !/^(0[1-9]|1[0-2])$/.test(month) || !/^\d{4}$/.test(year)
            || Number(year) < now.getFullYear() || (Number(year) === now.getFullYear() && Number(month) < now.getMonth() + 1)) {
            message('invalid'); return;
        }
        busy = true;
        submit.disabled = true;
        try {
            microform.createToken({ expirationMonth: month, expirationYear: year }, function (error, token) {
            if (error || !token) {
                busy = false;
                if (Date.now() >= expiry || (error && error.reason === 'CREATE_TOKEN_XHR_ERROR')) {
                    clearFields(); fail(Date.now() >= expiry ? 'expired' : 'error');
                } else {
                    submit.disabled = false;
                    message('invalid');
                }
                return;
            }
            request({ operation: 'token', transientToken: token }).then(function () {
                clearFields();
                form.reset();
                reload.hidden = false;
                message('success');
            }).catch(function () { clearFields(); fail('error'); }).then(function () { busy = false; });
            });
        } catch (error) {
            busy = false;
            clearFields();
            fail('error');
        }
    });
    initialize();
}());
