define(['mage/translate'], function ($t) {
    'use strict';

    function node(tag, text, css) {
        const element = document.createElement(tag);
        if (text) {
            element.textContent = text;
        }
        if (css) {
            element.className = css;
        }
        return element;
    }

    function field(parent, text, control, key) {
        const label = node('label', text);
        control.dataset.key = key;
        control.required = true;
        label.appendChild(control);
        parent.appendChild(label);
        return control;
    }

    function input(parent, text, key, value) {
        const control = field(parent, text, node('input'), key);
        control.value = value ?? '';
        control.maxLength = 255;
        return control;
    }

    function action(parent, label, fn) {
        const button = node('button', label);
        button.type = 'button';
        button.addEventListener('click', fn);
        parent.appendChild(button);
        return button;
    }

    function at(parent, key) {
        return parent.querySelector('[data-key="' + key + '"]');
    }

    function show(panel, visible) {
        panel.hidden = !visible;
        panel.querySelectorAll('input, select, button, textarea').forEach(control => {
            control.disabled = !visible;
        });
    }

    function condition(fieldName, value, storeCode) {
        if (fieldName.startsWith('attribute:')) {
            return {type: 'attribute', attribute: fieldName.slice(10), value: value};
        }
        return {type: fieldName, value: fieldName === 'store' ? storeCode : value};
    }

    function serialize(list, storeCode) {
        return Array.from(list.children, entry => ({
            type: 'group',
            profile_id: Number(at(entry, 'profile').value),
            priority: Number(at(entry, 'priority').value),
            source: at(entry, 'source').value,
            mode: at(entry, 'mode').value,
            conditions: Array.from(entry.querySelectorAll('.kk-condition'), row =>
                condition(at(row, 'field').value, at(row, 'value').value, storeCode))
        }));
    }

    return function (config, form) {
        const method = form.querySelector('[data-method]');
        const store = form.querySelector('[name="store_id"]');
        const source = form.querySelector('[name="source_mode"]');
        const json = form.querySelector('[name="rules"]');
        const single = form.querySelector('[name="template"]');
        const list = form.querySelector('[data-rules]');
        const options = form.querySelector('[data-field-options]').content;
        const add = form.querySelector('[data-add-rule]');
        const initial = JSON.parse(form.dataset.initial);
        let advanced = json.value;

        function storeCode() {
            return store.selectedOptions[0]?.dataset.code || '';
        }

        function renumber() {
            const count = list.children.length;
            Array.from(list.children).forEach((entry, index) => {
                entry.querySelector('h3').textContent = $t('Rule %1').replace('%1', index + 1);
                entry.querySelector('[data-remove-rule]').disabled = count < 2;
                entry.querySelector('[data-copy-rule]').disabled = count >= 50;
            });
            add.disabled = count >= 50;
            form.querySelector('[data-rule-count]').textContent = $t('%1 of 50 rules').replace('%1', count);
        }

        function addRule(seed = {}) {
            if (list.children.length >= 50) {
                return;
            }
            const entry = node('section', '', 'kk-rule');
            const bar = node('div', '', 'kk-rule-bar');
            const target = node('div', '', 'kk-target');
            const conditions = node('div', '', 'kk-conditions');
            const mode = node('select');
            const actions = node('div', '', 'kk-rule-buttons');
            const header = node('h3');
            entry.append(bar, target, conditions);
            bar.append(header, actions);
            action(actions, $t('Duplicate'), function () {
                const index = Array.from(list.children).indexOf(entry);
                addRule(serialize(list, storeCode())[index]);
            }).dataset.copyRule = '';
            action(actions, $t('Remove rule'), function () {
                if (list.children.length > 1) {
                    const nearby = entry.nextElementSibling || entry.previousElementSibling;
                    entry.remove();
                    renumber();
                    at(nearby, 'profile').focus();
                }
            }).dataset.removeRule = '';
            const profile = input(target, $t('Template profile ID'), 'profile', seed.profile_id);
            profile.setAttribute('list', 'kk-profiles');
            profile.pattern = '[1-9][0-9]{0,9}';
            profile.inputMode = 'numeric';
            const priority = input(target, $t('Priority'), 'priority', seed.priority ?? list.children.length * 10);
            priority.type = 'number';
            priority.min = '0';
            priority.max = '10000';
            input(target, $t('Source reference'), 'source', seed.source);
            mode.add(new Option($t('All conditions'), 'all'));
            mode.add(new Option($t('Any condition'), 'any'));
            field(target, $t('Match'), mode, 'mode').value = seed.mode || 'all';
            const addCondition = action(entry, $t('Add condition'), () => appendTest({type: 'sku'}, true));

            function updateTests() {
                addCondition.disabled = conditions.children.length >= 10;
                conditions.querySelectorAll('button').forEach(button => {
                    button.disabled = conditions.children.length === 1;
                });
            }

            function appendTest(test, focus = false) {
                const row = node('div', '', 'kk-condition');
                const select = field(row, $t('Field'), options.querySelector('select').cloneNode(true), 'field');
                const value = input(row, $t('Equals'), 'value', test.value);
                const selected = test.attribute ? 'attribute:' + test.attribute : test.type;
                select.value = selected;
                if (!select.value && test.attribute) {
                    select.add(new Option(test.attribute, selected));
                    select.value = selected;
                }
                function setKind() {
                    const all = select.value === 'store';
                    value.parentElement.hidden = all;
                    value.required = !all;
                }
                setKind();
                select.addEventListener('change', () => {
                    value.value = '';
                    setKind();
                });
                action(row, $t('Remove condition'), function () {
                    if (conditions.children.length > 1) {
                        const nearby = row.nextElementSibling || row.previousElementSibling;
                        row.remove();
                        updateTests();
                        at(nearby, 'field').focus();
                    }
                });
                conditions.appendChild(row);
                updateTests();
                if (focus) {
                    select.focus();
                }
            }

            const tests = seed.conditions || [seed.type ? seed : {type: list.children.length ? 'sku' : 'store'}];
            tests.forEach(test => appendTest(test));
            list.appendChild(entry);
            renumber();
            if (document.activeElement && form.contains(document.activeElement)) {
                profile.focus();
            }
        }

        function applySource() {
            form.querySelectorAll('[data-source]').forEach(panel => show(panel, panel.dataset.source === source.value));
        }

        function applyMethod() {
            form.querySelectorAll('[data-method-panel]').forEach(panel =>
                show(panel, panel.dataset.methodPanel === method.value));
            single.required = method.value === 'single';
            json.required = method.value === 'json';
            json.value = method.value === 'json' ? advanced : '';
            if (method.value === 'visual') {
                renumber();
                list.querySelectorAll('.kk-conditions').forEach(group => {
                    group.querySelectorAll('button').forEach(button => {
                        button.disabled = group.children.length === 1;
                    });
                    group.nextElementSibling.disabled = group.children.length >= 10;
                });
            }
        }

        function filterProfiles() {
            form.querySelectorAll('#kk-profiles option').forEach(option => {
                option.disabled = option.dataset.store !== store.value;
            });
        }

        (initial.length ? initial : [{}]).forEach(rule => addRule(rule));
        form.querySelectorAll('[data-builder-only]').forEach(element => { element.hidden = false; });
        applySource();
        applyMethod();
        filterProfiles();
        add.addEventListener('click', () => addRule());
        source.addEventListener('change', applySource);
        store.addEventListener('change', filterProfiles);
        method.addEventListener('change', applyMethod);
        json.addEventListener('input', () => { advanced = json.value; });
        form.addEventListener('submit', function () {
            json.disabled = false;
            if (method.value === 'visual') {
                json.value = JSON.stringify(serialize(list, storeCode()));
            } else {
                json.value = method.value === 'json' ? advanced : '';
            }
        });
    };
});
