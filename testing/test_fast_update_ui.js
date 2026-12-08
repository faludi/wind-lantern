const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const page = fs.readFileSync(path.join(__dirname, '../html/index.php'), 'utf8');
const script = page.match(/<script>\s*([\s\S]*?)\s*<\/script>/)[1];
const listeners = {};
const fields = {enabled: {value: '1'}, lantern_id: {value: '3'}};
const form = {
    dataset: {serverNow: '1000', predictionKind: 'expected', predictionTime: '1800', duration: '7200'},
    querySelector: (selector) => fields[selector.match(/name="([^"]+)"/)[1]],
};
const toggle = {
    checked: false,
    disabled: false,
    addEventListener: (event, callback) => { listeners[event] = callback; },
};
const message = {textContent: ''};
const settingsStatus = {textContent: ''};
const lastCheckin = {textContent: ''};
let confirmResult = false;
let confirmation = '';
let refreshStatus;
const requests = [];

class FormDataStub {
    constructor() { this.values = {enabled: fields.enabled.value}; }
    set(key, value) { this.values[key] = value; }
}

const context = {
    document: {
        hidden: false,
        querySelector: (selector) => selector === '.fast-update-form' ? form : null,
        getElementById: (id) => ({'fast-update-switch': toggle, 'fast-update-message': message,
            'settings-status': settingsStatus, 'last-checkin': lastCheckin}[id] || null),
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
        if (url.startsWith('lantern_status.php')) {
            return {ok: true, json: async () => ({
                status: 'Waiting for Lantern', settings_revision: 1, last_checkin: 900,
                prediction: {kind: 'possible', time: 1800}, fast_update_until: 0, now: 1000,
            })};
        }
        return {ok: true, json: async () => ({fast_update_until: 8200, now: 1000})};
    },
    setInterval: (callback) => { refreshStatus = callback; },
    console,
};
vm.runInNewContext(script, context);

(async () => {
    toggle.checked = true;
    await listeners.change();
    assert.equal(toggle.checked, false);
    assert.equal(requests.length, 0);
    assert.match(confirmation, /start at approximately/);
    assert.match(confirmation, /expires at approximately/);

    await refreshStatus();
    assert.equal(settingsStatus.textContent, 'Waiting for Lantern');
    assert.equal(lastCheckin.textContent, new Date(900000).toLocaleString(undefined, {
        year: 'numeric', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit',
    }));
    toggle.checked = true;
    await listeners.change();
    assert.match(confirmation, /possibly around .* if the lantern is using its regular interval/);
    assert.equal(requests.length, 1);

    form.dataset.predictionKind = 'overdue';
    form.dataset.predictionTime = '900';
    toggle.checked = true;
    await listeners.change();
    assert.match(confirmation, /next check-in \(time uncertain\)/);
    assert.doesNotMatch(confirmation, /offline/);

    form.dataset.predictionKind = 'unknown';
    form.dataset.predictionTime = '0';
    toggle.checked = true;
    await listeners.change();
    assert.match(confirmation, /next check-in \(time uncertain\)/);

    form.dataset.predictionKind = 'expected';
    form.dataset.predictionTime = '1000';
    toggle.checked = true;
    await listeners.change();
    assert.match(confirmation, /next check-in \(time uncertain\)/);

    confirmResult = true;
    toggle.checked = true;
    await listeners.change();
    assert.equal(requests.length, 2);
    assert.equal(requests[1].options.body.values.enabled, '1');
    assert.equal(requests[1].options.body.values.ajax, '1');
    assert.equal(message.textContent, '');
    assert.equal(toggle.checked, true);

    confirmResult = false;
    toggle.checked = false;
    await listeners.change();
    assert.equal(toggle.checked, true);
    assert.match(confirmation, /Disable fast update mode/);
    console.log('fast update UI tests passed');
})().catch((error) => { console.error(error); process.exitCode = 1; });
