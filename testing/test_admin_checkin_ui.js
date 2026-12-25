const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const page = fs.readFileSync(path.join(__dirname, '../html/admin.php'), 'utf8');
const script = page.match(/<script>\s*([\s\S]*?)\s*<\/script>/)[1];
const timestamp = {dataset: {checkinTimestamp: '2000'}, textContent: ''};
const cell = {dataset: {lanternCheckin: '3'}, textContent: ''};
const requests = [];
let refresh;
let status = {fast_update_until: 2000, now: 1000, prediction: {kind: 'unknown', time: null}};
let fail = false;
let errors = 0;
const context = {
    document: {
        hidden: false,
        querySelectorAll: (selector) => selector === '[data-checkin-timestamp]' ? [timestamp] : [cell],
    },
    fetch: async (url, options) => {
        requests.push({url, options});
        if (fail) return {ok: false, status: 500};
        return {ok: true, json: async () => status};
    },
    setInterval: (callback, delay) => { assert.equal(delay, 5000); refresh = callback; },
    console: {error: () => { errors++; }},
};
const format = (seconds) => new Date(seconds * 1000).toLocaleString(undefined, {
    year: 'numeric', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit',
});
vm.runInNewContext(script, context);

(async () => {
    assert.equal(timestamp.textContent, format(2000));
    await refresh();
    assert.equal(requests[0].url, 'lantern_status.php?lantern=3');
    assert.equal(requests[0].options.cache, 'no-store');
    assert.equal(cell.textContent, `Fast update mode ending ${format(2000)}`);

    status = {fast_update_until: 2000, now: 2000, prediction: {kind: 'possible', time: 2500}};
    await refresh();
    assert.equal(cell.textContent, `Possibly around ${format(2500)} (if using the regular interval)`);

    status = {fast_update_until: 0, now: 1000, prediction: {kind: 'expected', time: 1500}};
    await refresh();
    assert.equal(cell.textContent, `Expected ${format(1500)}`);

    status = {fast_update_until: 3000, now: 1000, prediction: {kind: 'overdue', time: 900}};
    await refresh();
    assert.equal(cell.textContent, `Fast update mode ending ${format(3000)}`);
    status.fast_update_until = 0;
    await refresh();
    assert.equal(cell.textContent, 'Time uncertain');

    status.prediction = {kind: 'unknown', time: null};
    await refresh();
    assert.equal(cell.textContent, 'Not yet checked in');

    fail = true;
    await refresh();
    assert.equal(cell.textContent, 'Status unavailable');
    assert.equal(errors, 1);
    fail = false;
    await refresh();
    assert.equal(cell.textContent, 'Not yet checked in');

    context.document.hidden = true;
    const requestCount = requests.length;
    await refresh();
    assert.equal(requests.length, requestCount);
    console.log('admin check-in UI tests passed');
})().catch((error) => { console.error(error); process.exitCode = 1; });
