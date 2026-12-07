const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const page = fs.readFileSync(path.join(__dirname, '../html/index.php'), 'utf8');
const script = page.match(/<script>\s*([\s\S]*?)\s*<\/script>/)[1];
const listeners = {};
const fields = {enabled: {value: '1'}, lantern_id: {value: '3'}};
const form = {
    dataset: {serverNow: '1000', lastCheckin: '900', interval: '900', duration: '28800'},
    querySelector: (selector) => fields[selector.match(/name="([^"]+)"/)[1]],
};
const toggle = {
    checked: false,
    disabled: false,
    addEventListener: (event, callback) => { listeners[event] = callback; },
};
const message = {textContent: ''};
let confirmResult = false;
let confirmation = '';
const requests = [];

class FormDataStub {
    constructor() { this.values = {enabled: fields.enabled.value}; }
    set(key, value) { this.values[key] = value; }
}

const context = {
    document: {
        hidden: false,
        querySelector: (selector) => selector === '.fast-update-form' ? form : null,
        getElementById: (id) => ({'fast-update-switch': toggle, 'fast-update-message': message}[id] || null),
        querySelectorAll: () => [],
    },
    window: {
        location: {href: 'https://example.test/index.php?lantern=3'},
        confirm: (text) => { confirmation = text; return confirmResult; },
    },
    performance: {now: () => 0},
    FormData: FormDataStub,
    fetch: async (url, options) => {
        requests.push({url, options});
        return {ok: true, json: async () => ({fast_update_until: 29800, now: 1000, message: 'Fast update requested.'})};
    },
    setInterval: () => {},
    console,
};
vm.runInNewContext(script, context);

(async () => {
    toggle.checked = true;
    await listeners.change();
    assert.equal(toggle.checked, false);
    assert.equal(requests.length, 0);
    assert.match(confirmation, /expires at approximately/);

    confirmResult = true;
    toggle.checked = true;
    await listeners.change();
    assert.equal(requests.length, 1);
    assert.equal(requests[0].options.body.values.enabled, '1');
    assert.equal(requests[0].options.body.values.ajax, '1');
    assert.equal(message.textContent, 'Fast update requested.');
    assert.equal(toggle.checked, true);

    confirmResult = false;
    toggle.checked = false;
    await listeners.change();
    assert.equal(toggle.checked, true);
    assert.match(confirmation, /Disable fast update mode/);
    console.log('fast update UI tests passed');
})().catch((error) => { console.error(error); process.exitCode = 1; });
