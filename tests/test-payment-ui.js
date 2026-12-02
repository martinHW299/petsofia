const assert = require('assert');
const fs = require('fs');
const vm = require('vm');

const elements = {};
['redenlace-qr-countdown', 'redenlace-qr-expired', 'redenlace-payment',
    'redenlace-payment-status', 'redenlace-qr-image', 'redenlace-qr-expiry',
    'redenlace-qr-waiting', 'redenlace-qr-download', 'redenlace-qr-retry'].forEach(function (id) {
    elements[id] = {hidden: false, className: '', textContent: '', getAttribute: function () { return ''; }};
});
elements['redenlace-qr-countdown'].getAttribute = function () { return '1'; };
elements['redenlace-qr-expired'].hidden = true;

const context = {
    document: {
        getElementById: function (id) { return elements[id]; },
        addEventListener: function (event, callback) { callback(); }
    },
    window: {setInterval: function () { return 1; }, clearInterval: function () {}},
    Date: Date,
    Math: Math,
    parseInt: parseInt,
    isNaN: isNaN
};
vm.runInNewContext(fs.readFileSync('modules/redenlace/views/js/payment.js', 'utf8'), context);
assert.strictEqual(elements['redenlace-qr-image'].hidden, true, 'An expired QR must not remain visible');
assert.strictEqual(elements['redenlace-qr-download'].hidden, true, 'An expired QR must not remain downloadable');
assert.strictEqual(elements['redenlace-qr-expired'].hidden, false, 'The expiry warning must be displayed');
assert.strictEqual(elements['redenlace-qr-countdown'].textContent, '00:00:00');

let redirectedTo = null;
elements['redenlace-payment'].getAttribute = function (name) {
    return name === 'data-recovery-url' ? '/module/redenlace/payment?id_order=1' : '';
};
context.window.location = {replace: function (url) { redirectedTo = url; }};
vm.runInNewContext(fs.readFileSync('modules/redenlace/views/js/payment.js', 'utf8'), context);
assert.strictEqual(redirectedTo, '/module/redenlace/payment?id_order=1', 'The POST fallback must navigate to the recovery GET');
console.log('Payment UI expiry test passed.');

async function testVerifiedExpiration() {
    elements['redenlace-payment'].getAttribute = function () { return ''; };
    elements['redenlace-payment-status'].getAttribute = function (name) {
        return name === 'data-status-url' ? '/status' : '';
    };
    elements['redenlace-qr-retry'].hidden = true;
    context.window.fetch = function () {
        return Promise.resolve({ok: true, json: function () { return Promise.resolve({status: 'EXPIRADO'}); }});
    };
    vm.runInNewContext(fs.readFileSync('modules/redenlace/views/js/payment.js', 'utf8'), context);
    await new Promise(function (resolve) { setImmediate(resolve); });
    assert.strictEqual(elements['redenlace-qr-retry'].hidden, false, 'Verified expiration must enable retry');
    assert.strictEqual(elements['redenlace-qr-download'].hidden, true, 'Verified expiration must hide the download');
    console.log('Payment UI verified expiration test passed.');
}
testVerifiedExpiration().catch(function (error) { console.error(error); process.exitCode = 1; });
