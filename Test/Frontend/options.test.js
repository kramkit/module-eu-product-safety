'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../../view/frontend/web/js/options.js'), 'utf8');

function control(properties) {
    return {
        matches: function (selector) {
            assert.equal(selector, ':disabled');
            return Boolean(this.disabled || this.disabledContainer);
        },
        ...properties
    };
}

function fixture(type, fields, choices, {luma = false, formProduct = '42', swatches = []} = {}) {
    const entries = choices.map((keys, index) => ({
        dataset: {kkChoice: JSON.stringify(keys), kkName: `Option ${index + 1}`},
        documentLink: {},
        hidden: false,
        contains: function (node) { return node === this.documentLink; }
    }));
    const handlers = new Map();
    const listen = scope => (name, callback) => handlers.set(`${scope}:${name}`, callback);
    const timers = [];
    const elements = [control({name: 'product', value: formProduct}), ...fields];
    elements.namedItem = name => elements.find(field => field.name === name);
    const form = {
        elements,
        addEventListener: listen('form'),
        querySelectorAll: () => swatches,
        contains: field => elements.includes(field) && !field.external
    };
    fields.forEach(field => { field.form = form; });
    const status = {textContent: '', dataset: {all: 'All', one: 'For %1', many: 'Showing %1', empty: 'No match'}};
    const document = {
        getElementById: () => form,
        querySelectorAll: () => [panel],
        addEventListener: listen('document')
    };
    const title = {focus: () => { document.activeElement = title; }};
    const toggle = {
        textContent: 'Show all',
        dataset: {showAll: 'Show all', showMatching: 'Show matching'},
        addEventListener: listen('toggle'),
        focus: () => { document.activeElement = toggle; }
    };
    const selectors = {'h2': title, '[data-kk-status]': status, '[data-kk-toggle]': toggle};
    const panel = {
        dataset: {kkOptions: type, kkProduct: '42'},
        hidden: false,
        querySelectorAll: () => entries,
        querySelector: selector => selectors[selector],
        contains: element => Object.values(selectors).includes(element)
    };
    const window = {addEventListener: listen('window'), setTimeout: callback => timers.push(callback)};
    const observed = [];
    let inspectSelects;
    if (luma) {
        window.requirejs = (dependencies, callback) => {
            assert.deepEqual([...dependencies], ['jquery']);
            callback(target => {
                assert.equal(target, form);
                return {on: listen('jquery')};
            });
        };
    }
    vm.runInNewContext(source, {
        document,
        window,
        MutationObserver: class {
            constructor(callback) {
                inspectSelects = callback;
            }

            observe(field) {
                observed.push(field);
            }
        }
    });
    const flush = () => {
        while (timers.length) {
            timers.shift()();
        }
    };
    flush();
    return {
        panel,
        observed,
        flush,
        mutate: (target, attributeName) => inspectSelects([{target, attributeName}]),
        status,
        title,
        toggle,
        entries,
        document,
        emit: (scope, name, event) => handlers.get(`${scope}:${name}`)?.(event),
        change: field => handlers.get('document:change')?.({target: field}),
        select: (productId, selectedValues) => handlers.get('window:configurable-selection-changed')?.({
            detail: {productId, selectedValues}
        }),
        visible: () => entries.map(node => !node.hidden)
    };
}

test('Unselected and partial variant choices retain each matching warning', () => {
    const shade = control({name: 'super_attribute[93]', value: ''});
    const size = control({name: 'super_attribute[95]', value: ''});
    const view = fixture('configurable', [shade, size], [
        {93: '4', 95: '7'}, {93: '4', 95: '8'}, {93: '5', 95: '7'}
    ]);
    assert.deepEqual(view.visible(), [true, true, true]);
    shade.value = '4';
    view.change(shade);
    view.flush();
    assert.deepEqual(view.visible(), [true, true, false]);
    size.value = '8';
    view.change(size);
    view.flush();
    assert.deepEqual(view.visible(), [false, true, false]);
    view.emit('form', 'reset');
    shade.value = size.value = '';
    view.flush();
    assert.deepEqual(view.visible(), [true, true, true]);
});

test('Hyvä selection events require a matching product and do not outlive a reset', () => {
    const view = fixture('configurable', [], [{93: '4'}, {93: '5'}]);
    view.select(41, {93: 4});
    view.flush();
    assert.deepEqual(view.visible(), [true, true]);
    view.select(42, {93: 5});
    view.flush();
    assert.deepEqual(view.visible(), [false, true]);
    view.select(42, {93: 9});
    view.flush();
    assert.deepEqual(view.visible(), [false, false]);
    assert.equal(view.panel.hidden, false);
    assert.equal(view.status.textContent, 'No match');
    view.select(42, {93: 0});
    view.flush();
    assert.equal(view.panel.hidden, false);
    assert.deepEqual(view.visible(), [true, true]);
    view.select(42, {93: 4});
    view.emit('form', 'reset');
    view.flush();
    assert.deepEqual(view.visible(), [true, true]);
});

test('A form for another product leaves the server-rendered warnings visible', () => {
    const color = control({name: 'super_attribute[93]', value: '4'});
    const view = fixture('configurable', [color], [{93: '4'}, {93: '5'}], {formProduct: '84'});
    view.change(color);
    view.select(42, {93: 5});
    view.flush();
    assert.deepEqual(view.visible(), [true, true]);
});

test('Bundle changes read every associated option and discard stale, disabled and empty selections', () => {
    const group = control({name: 'bundle_option[1][]', selectedOptions: [control({value: '13'}), control({value: '14'})]});
    const extra = control({name: 'bundle_option[2][15]', type: 'checkbox', checked: false, value: '15'});
    const radio = control({name: 'bundle_option[3]', type: 'radio', checked: true, value: '0'});
    const view = fixture('bundle', [group, extra, radio], [['12', '13'], ['14'], ['15']]);
    assert.deepEqual(view.visible(), [true, true, false]);
    extra.checked = true;
    view.change(extra);
    view.flush();
    assert.deepEqual(view.visible(), [true, true, true]);
    group.selectedOptions = [control({value: '12'}), control({value: '14', disabledContainer: true})];
    view.change(group);
    view.flush();
    assert.deepEqual(view.visible(), [true, false, true]);
    extra.disabledContainer = true;
    view.change(group);
    view.flush();
    assert.deepEqual(view.visible(), [true, false, false]);
    group.selectedOptions = [control({value: '99'})];
    view.change(group);
    view.flush();
    assert.deepEqual(view.visible(), [false, false, false]);
    assert.equal(view.panel.hidden, false);
    view.emit('form', 'reset');
    group.selectedOptions = [];
    view.flush();
    assert.deepEqual(view.visible(), [true, true, true]);
});

test('Events on unrelated product or quantity fields cannot refresh the panel', () => {
    const option = control({name: 'bundle_option[1]', value: '13'});
    const qty = control({name: 'bundle_option_qty[1]', value: '1'});
    const view = fixture('bundle', [option, qty], [['13'], ['14']]);
    option.value = '14';
    view.change(qty);
    view.change(control({name: option.name, value: '14', form: {}}));
    view.flush();
    assert.deepEqual(view.visible(), [true, false]);
    view.emit('window', 'pageshow', {persisted: true});
    view.flush();
    assert.deepEqual(view.visible(), [false, true]);
});

test('Luma swatch synthetic changes and Space activation update and clear warnings', () => {
    const attribute = control({name: 'super_attribute[93]', value: ''});
    const view = fixture('configurable', [attribute], [{93: '4'}, {93: '5'}], {luma: true});
    const selectColor = value => {
        attribute.value = value;
        view.emit('jquery', 'change', {target: attribute});
    };
    selectColor('5');
    view.flush();
    assert.deepEqual(view.visible(), [false, true]);
    selectColor('0');
    view.flush();
    assert.deepEqual(view.visible(), [true, true]);

    let clicks = 0;
    let prevented = false;
    const swatch = {
        matches: () => false,
        click: () => { clicks++; selectColor('4'); }
    };
    const press = (key, repeat = false) => view.emit('form', 'keydown', {
        key,
        repeat,
        target: {closest: () => swatch},
        preventDefault: () => { prevented = true; }
    });
    press('Enter');
    assert.equal(prevented, false);
    press(' ');
    press(' ', true);
    assert.equal(prevented, true);
    assert.equal(clicks, 1);
    view.flush();
    assert.deepEqual(view.visible(), [true, false]);
});

test('Luma option population updates a late configurable default', () => {
    const select = control({tagName: 'SELECT', name: 'super_attribute[93]', value: ''});
    const view = fixture('configurable', [select], [{93: '4'}, {93: '5'}], {luma: true});
    assert.deepEqual(view.observed, [select.form]);
    assert.deepEqual(view.visible(), [true, true]);
    select.value = '4';
    view.mutate(select);
    view.flush();
    assert.deepEqual(view.visible(), [true, false]);
});

test('Luma unavailable swatches announce their state and ignore Space until enabled again', () => {
    let unavailable = true;
    let clicks = 0;
    const attributes = new Map();
    const swatch = {
        matches: selector => selector === '.disabled' ? unavailable
            : selector.startsWith('[data-role=') || unavailable || attributes.get('aria-disabled') === 'true',
        hasAttribute: name => attributes.has(name),
        setAttribute: (name, value) => attributes.set(name, value),
        removeAttribute: name => attributes.delete(name),
        click: () => { clicks++; }
    };
    const view = fixture('configurable', [], [{93: '4'}], {luma: true, swatches: [swatch]});
    const pressSpace = () => view.emit('form', 'keydown', {
        key: ' ', target: {closest: () => swatch}, preventDefault: () => {}
    });
    assert.equal(attributes.get('aria-disabled'), 'true');
    pressSpace();
    assert.equal(clicks, 0);

    unavailable = false;
    view.mutate(swatch, 'class');
    view.flush();
    assert.equal(attributes.has('aria-disabled'), false);
    pressSpace();
    assert.equal(clicks, 1);
});

test('All warnings remain accessible, with concise status updates and stable toggle focus', () => {
    const shade = control({name: 'super_attribute[93]', value: ''});
    const view = fixture('configurable', [shade], [{93: '4'}, {93: '5'}, {93: '6'}]);
    assert.equal(view.status.textContent, '');
    assert.equal(view.toggle.hidden, true);

    const choose = value => {
        shade.value = value;
        view.change(shade);
        view.flush();
    };
    view.document.activeElement = view.entries[2].documentLink;
    choose('5');
    assert.equal(view.status.textContent, 'For Option 2');
    assert.equal(view.document.activeElement, view.toggle);
    view.emit('toggle', 'click');
    assert.equal(view.toggle.textContent, 'Show matching');
    assert.equal(view.status.textContent, 'All');
    assert.deepEqual(view.visible(), [true, true, true]);
    assert.equal(shade.value, '5');

    choose('4');
    assert.deepEqual(view.visible(), [true, true, true]);
    view.emit('toggle', 'click');
    assert.deepEqual(view.visible(), [true, false, false]);
    assert.equal(view.status.textContent, 'For Option 1');
    choose('5');
    assert.equal(view.status.textContent, 'For Option 2');

    choose('');
    assert.equal(view.status.textContent, 'All');
    assert.equal(view.toggle.hidden, true);
    assert.equal(view.document.activeElement, view.title);
});

test('Theme state survives unrelated mutations and excludes options disabled in the form', () => {
    const disabledOption = control({value: '4'});
    const availableOption = control({value: '5'});
    const native = control({
        name: 'super_attribute[93]', options: [disabledOption, availableOption], selectedOptions: []
    });
    const view = fixture('configurable', [native], [{93: '4'}, {93: '5'}]);

    view.select(42, {93: 4});
    view.flush();
    view.mutate(native);
    view.flush();
    assert.deepEqual(view.visible(), [true, false]);

    disabledOption.disabled = true;
    view.mutate(disabledOption);
    view.flush();
    assert.deepEqual(view.visible(), [true, true]);
    assert.equal(view.status.textContent, 'All');
});

test('An external bundle control remains scoped to its form and observes its disabled fieldset', () => {
    const fieldset = {};
    const option = control({
        name: 'bundle_option[2][14]', type: 'checkbox', checked: true, value: '14',
        external: true, closest: () => fieldset
    });
    const view = fixture('bundle', [option], [['13'], ['14'], []]);
    assert.deepEqual(view.observed, [option.form, fieldset]);
    assert.deepEqual(view.visible(), [false, true, true]);

    option.disabledContainer = true;
    view.mutate(fieldset);
    view.flush();
    assert.deepEqual(view.visible(), [true, true, true]);
});
