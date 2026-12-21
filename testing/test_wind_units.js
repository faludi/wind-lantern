const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const page = fs.readFileSync(path.join(__dirname, '../html/index.php'), 'utf8');
const script = page.match(/<script>\s*([\s\S]*?)\s*<\/script>/)[1];
assert.match(page, /aria-label="<\?= \$label \?> units"/);
for (const unit of ['mph', 'kph', 'knots', 'm/s']) {
    assert.ok(page.includes(`<option value="${unit}">${unit}</option>`));
}

function dashboard(storage, readings = ['10', '20']) {
    const selects = [0, 1].map(() => ({
        value: 'mph', disabled: true,
        addEventListener(event, handler) { this[event] = handler; },
    }));
    const values = readings.map((windKph) => ({dataset: {windKph}, textContent: ''}));
    const errors = [];
    vm.runInNewContext(script, {
        document: {
            querySelectorAll: (selector) => ({
                '[data-wind-unit]': selects,
                '[data-wind-kph]': values,
            }[selector] || []),
            querySelector: () => null,
            getElementById: () => null,
        },
        window: {localStorage: storage},
        console: {error: (...args) => errors.push(args)},
    });
    return {selects, values, errors};
}

let stored = null;
const storage = {
    getItem: () => stored,
    setItem: (key, value) => { assert.equal(key, 'wind-lantern-wind-unit'); stored = value; },
};
const page1 = dashboard(storage);
assert.deepEqual(page1.values.map((value) => value.textContent), ['6.21', '12.43']);
assert.ok(page1.selects.every((select) => !select.disabled));
for (const [unit, expected] of [
    ['kph', ['10', '20']],
    ['knots', ['5.4', '10.8']],
    ['m/s', ['2.78', '5.56']],
    ['mph', ['6.21', '12.43']],
]) {
    const select = page1.selects[unit === 'knots' ? 1 : 0];
    select.value = unit;
    select.change();
    assert.deepEqual(page1.values.map((value) => value.textContent), expected);
    assert.deepEqual(page1.selects.map((select) => select.value), [unit, unit]);
    assert.equal(stored, unit);
}
page1.selects[1].value = 'knots';
page1.selects[1].change();
const page2 = dashboard(storage, ['0', '36']);
assert.deepEqual(page2.selects.map((select) => select.value), ['knots', 'knots']);
assert.deepEqual(page2.values.map((value) => value.textContent), ['0', '19.44']);
stored = 'unsupported';
const invalid = dashboard(storage);
assert.deepEqual(invalid.selects.map((select) => select.value), ['mph', 'mph']);
const unavailable = dashboard({
    getItem: () => { throw new Error('storage unavailable'); },
    setItem: () => { throw new Error('storage unavailable'); },
});
unavailable.selects[0].value = 'kph';
unavailable.selects[0].change();
assert.deepEqual(unavailable.values.map((value) => value.textContent), ['10', '20']);
assert.equal(unavailable.errors.length, 2);
console.log('wind unit UI tests passed');
