'use strict';
const assert = require('assert');
const fs = require('fs');
const vm = require('vm');
const source = fs.readFileSync(__dirname + '/../views/js/microform.js', 'utf8');
const events = {};
const requests = [];
const loaded = [];
function element(id) {
    return { id: id, dataset: {}, disabled: false, hidden: false, value: '', textContent: '',
        addEventListener: function (type, callback) { events[id + ':' + type] = callback; },
        reset: function () {}, remove: function () {} };
}
const nodes = {};
['cybersource-microform', 'cybersource-form', 'cybersource-status', 'cybersource-submit',
    'cybersource-reload', 'cybersource-name', 'cybersource-month', 'cybersource-year',
    'cybersource-number', 'cybersource-security'].forEach(function (id) { nodes[id] = element(id); });
nodes['cybersource-microform'].dataset = { api: '/microform', csrf: 'csrf', loading: 'loading',
    ready: 'ready', error: 'error', expired: 'expired', invalid: 'invalid', success: 'success' };
nodes['cybersource-name'].value = 'Sandbox User';
nodes['cybersource-month'].value = '12';
nodes['cybersource-year'].value = String(new Date().getFullYear() + 1);
const document = {
    getElementById: function (id) { return nodes[id]; },
    createElement: function () { return element('script'); },
    head: { appendChild: function (script) {
        assert.strictEqual(script.integrity, 'sha256-test');
        assert.strictEqual(script.crossOrigin, 'anonymous');
        setImmediate(script.onload);
    } }
};
function Flex(context) {
    assert.strictEqual(context, 'capture-context');
    this.microform = function () { return {
        createField: function (name) { return { load: function () { loaded.push(name); }, unload: function () {} }; },
        createToken: function (options, callback) {
            assert.strictEqual(options.expirationMonth, '12');
            callback(null, 'transient-token');
        }
    }; };
}
function fetch(url, options) {
    const body = new URLSearchParams(options.body);
    requests.push(body);
    const data = body.get('operation') === 'context'
        ? { captureContext: 'capture-context', clientLibrary: 'https://stageflex.cybersource.com/bundle.js',
            clientLibraryIntegrity: 'sha256-test', expiration: Math.floor(Date.now() / 1000) + 60 }
        : { received: true };
    return Promise.resolve({ ok: true, json: function () { return Promise.resolve(data); } });
}
const environment = { document: document, window: { Flex: Flex }, fetch: fetch, URLSearchParams: URLSearchParams,
    Promise: Promise, Date: Date, setImmediate: setImmediate };
vm.runInNewContext(source, environment);
vm.runInNewContext(source, environment);
setTimeout(function () {
    assert.deepStrictEqual(loaded, ['number', 'securityCode']);
    assert.strictEqual(requests.length, 1);
    events['cybersource-form:submit']({ preventDefault: function () {} });
    setTimeout(function () {
        assert.strictEqual(requests.length, 2);
        assert.strictEqual(requests[1].get('transientToken'), 'transient-token');
        assert.strictEqual(requests[1].get('csrf'), 'csrf');
        assert.strictEqual(Array.from(requests[1].keys()).sort().join(','), 'csrf,operation,transientToken');
        assert.strictEqual(nodes['cybersource-status'].textContent, 'success');
        console.log('Microform frontend test passed.');
    }, 20);
}, 20);
