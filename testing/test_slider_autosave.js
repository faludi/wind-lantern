const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const page = fs.readFileSync(path.join(__dirname, '../html/index.php'), 'utf8');
const script = page.match(/<script>\s*([\s\S]*?)\s*<\/script>/)[1];
assert.doesNotMatch(page, /Slider changes save automatically\. Use Update Settings for other changes\./);
assert.match(page, /<textarea id="address" name="address">[\s\S]*?<\/textarea>\s*<div class="btn-row">\s*<button class="btn btn-update" type="submit">Update Address<\/button>/);
assert.match(page, /<div class="btn-row">\s*<div class="field-hint address-default-note">Default settings =<span class="default-range-marker default-range-marker-inline" aria-hidden="true"><\/span><\/div>[\s\S]*?<button class="btn btn-default-settings" type="button" data-reset-defaults>\s*Use Default Settings\s*<\/button>\s*<\/div>/);
const listeners = new Map();
function listen(target, event, handler) {
    const key = `${target}:${event}`;
    if (!listeners.has(key)) listeners.set(key, []);
    listeners.get(key).push(handler);
}
function fire(target, event) {
    for (const handler of listeners.get(`${target}:${event}`) || []) handler({});
}
function field(name, value, type = 'number') {
    return {
        name, value, type, valid: true,
        checkValidity() { return this.valid; },
        addEventListener(event, handler) { listen(name, event, handler); },
    };
}
const brightness = field('lantern_brightness', '100');
const nightStart = field('night_start', '22', 'select-one');
const nightEnd = field('night_end', '8', 'select-one');
const slider = {
    dataset: {sliderFor: 'lantern_brightness'}, value: '100',
    addEventListener(event, handler) { listen('slider', event, handler); },
};
const color = field('color_temperature', '0', 'range');
const flicker = field('flicker_intensity', '1.0', 'hidden');
const flickerSlider = {
    value: '50',
    addEventListener(event, handler) { listen('flicker', event, handler); },
};
const status = {textContent: ''};
const saveStatus = {textContent: ''};
const saveIndicator = {hidden: true};
const retry = {hidden: true, disabled: false, addEventListener: (event, handler) => listen('retry', event, handler)};
const submit = {disabled: false};
const csrf = {value: 'token'};
const lantern = {value: '3'};
const form = {
    querySelectorAll: (selector) => ({
        '[data-slider-for]': [slider],
        '[data-autosave-setting]': [nightStart, nightEnd],
        '.btn-row button': [submit, retry],
    }[selector] || []),
    querySelector: (selector) => ({
        '[name="lantern_id"]': lantern, '[name="csrf_token"]': csrf,
        '[name="color_temperature"]': color, '[name="flicker_intensity"]': flicker,
        '[data-flicker-slider]': flickerSlider,
    }[selector] || null),
    addEventListener: (event, handler) => listen('form', event, handler),
};
let timer = null;
let nextTimer = 0;
const requests = [];
let responseHandler = async () => ({ok: true, json: async () => ({settings_revision: 2, status: 'Waiting for Lantern'})});
class FormDataStub {
    constructor() { this.values = {}; }
    set(key, value) { this.values[key] = value; }
}
const context = {
    document: {
        hidden: false,
        querySelector: (selector) => selector === '.settings-form' ? form : null,
        querySelectorAll: (selector) => ({
            '[data-slider-for]': [slider], '[data-flicker-slider]': [flickerSlider],
        }[selector] || []),
        getElementById: (id) => ({
            'settings-status': status, 'slider-save-status': saveStatus, 'slider-save-retry': retry,
            'slider-save-indicator': saveIndicator,
            lantern_brightness: brightness, flicker_intensity: flicker,
        }[id] || null),
    },
    window: {location: {href: 'https://example.test/index.php?lantern=3'}},
    FormData: FormDataStub,
    fetch: async (url, options) => {
        requests.push({url, options});
        return responseHandler();
    },
    setTimeout: (callback, delay) => { timer = {id: ++nextTimer, callback, delay}; return timer.id; },
    clearTimeout: (id) => { if (timer && timer.id === id) timer = null; },
    setInterval: () => {},
    console: {error: () => {}},
};
vm.runInNewContext(script, context);

async function runTimer() {
    const current = timer;
    assert.ok(current, 'expected a scheduled save');
    timer = null;
    await current.callback();
}

(async () => {
    slider.value = '60';
    fire('slider', 'input');
    slider.value = '70';
    fire('slider', 'input');
    assert.equal(timer.delay, 700);
    assert.equal(saveStatus.textContent, '');
    assert.equal(saveIndicator.hidden, false);
    assert.equal(submit.disabled, true);
    await runTimer();
    assert.equal(requests.length, 1);
    assert.equal(requests[0].options.body.values.action, 'autosave_settings');
    assert.equal(requests[0].options.body.values['values[lantern_brightness]'], '70');
    assert.equal(requests[0].options.body.values.csrf_token, 'token');
    assert.equal(requests[0].options.body.values['values[address]'], undefined);
    assert.equal(requests[0].options.body.values['values[settings_endpoint]'], undefined);
    assert.equal(status.textContent, 'Waiting for Lantern');
    assert.equal(submit.disabled, false);
    assert.equal(saveIndicator.hidden, true);

    flickerSlider.value = '100';
    fire('flicker', 'input');
    assert.equal(flicker.value, '5.0');
    await runTimer();
    assert.equal(requests[1].options.body.values['values[flicker_intensity]'], '5.0');

    brightness.value = '999';
    brightness.valid = false;
    fire('lantern_brightness', 'input');
    assert.equal(timer, null);
    assert.equal(saveStatus.textContent, 'Enter a valid setting value.');
    assert.equal(saveIndicator.hidden, true);

    responseHandler = async () => ({ok: false, status: 422, json: async () => ({error: 'Invalid value.'})});
    color.value = '4';
    fire('color_temperature', 'input');
    await runTimer();
    assert.match(saveStatus.textContent, /Invalid value/);
    assert.equal(retry.hidden, false);
    assert.equal(submit.disabled, false);
    assert.equal(saveIndicator.hidden, true);
    responseHandler = async () => ({ok: true, json: async () => ({settings_revision: 3, status: 'Applied'})});
    fire('retry', 'click');
    assert.equal(saveIndicator.hidden, false);
    await runTimer();
    assert.equal(requests[3].options.body.values['values[color_temperature]'], '4');
    assert.equal(saveStatus.textContent, 'Enter a valid setting value.');

    let finishRequest;
    responseHandler = () => new Promise((resolve) => { finishRequest = resolve; });
    brightness.valid = true;
    slider.value = '30';
    fire('slider', 'input');
    const firstSave = runTimer();
    assert.equal(saveIndicator.hidden, false);
    slider.value = '40';
    fire('slider', 'input');
    await runTimer();
    let blocked = false;
    listeners.get('form:submit')[0]({
        preventDefault: () => { blocked = true; },
        stopImmediatePropagation: () => {},
    });
    assert.equal(blocked, true);
    finishRequest({ok: true, json: async () => ({settings_revision: 4, status: 'Waiting for Lantern'})});
    await firstSave;
    assert.equal(saveIndicator.hidden, false);
    assert.ok(timer, 'newer change is queued after the in-flight save');
    responseHandler = async () => ({ok: true, json: async () => ({settings_revision: 5, status: 'Waiting for Lantern'})});
    await runTimer();
    assert.equal(requests[4].options.body.values['values[lantern_brightness]'], '30');
    assert.equal(requests[5].options.body.values['values[lantern_brightness]'], '40');
    assert.equal(submit.disabled, false);
    assert.equal(saveIndicator.hidden, true);

    nightStart.value = '21';
    fire('night_start', 'change');
    nightEnd.value = '7';
    fire('night_end', 'change');
    assert.equal(timer.delay, 700);
    assert.equal(requests.length, 6);
    await runTimer();
    assert.equal(requests[6].options.body.values['values[night_start]'], '21');
    assert.equal(requests[6].options.body.values['values[night_end]'], '7');
    console.log('settings autosave UI tests passed');
})().catch((error) => { console.error(error); process.exitCode = 1; });
