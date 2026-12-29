(function () {
    'use strict';

    const attributeName = /^super_attribute\[(\d+)\]$/;
    const bundleName = /^bundle_option\[\d+\](?:\[\d*\])?$/;
    const swatchSelector = '[data-role="swatch-options"] .swatch-option[role="option"]';
    const isOptionId = value => /^[1-9]\d*$/.test(String(value));

    function bind(panel) {
        const form = document.getElementById('product_addtocart_form');
        const productId = panel.dataset.kkProduct;
        if (form?.elements?.namedItem('product')?.value !== productId) {
            return;
        }

        const configurable = panel.dataset.kkOptions === 'configurable';
        const optionName = configurable ? attributeName : bundleName;
        const entries = Array.from(panel.querySelectorAll('[data-kk-choice]'), node => ({
            node,
            keys: JSON.parse(node.dataset.kkChoice),
            name: node.dataset.kkName
        }));
        const status = panel.querySelector('[data-kk-status]');
        const toggle = panel.querySelector('[data-kk-toggle]');
        const title = panel.querySelector('h2');
        if (!status || !toggle || !title) {
            return;
        }
        const usesRequireJs = typeof window.requirejs === 'function';
        const adjustedSwatches = configurable && usesRequireJs ? new WeakSet() : null;
        let scheduled = false;
        let themeSelection = null;
        let showAll = false;
        let previousEntries = entries;

        function syncSwatches() {
            // Luma disables div swatches with a class, which does not announce their state.
            for (const swatch of form.querySelectorAll(swatchSelector)) {
                if (swatch.matches('.disabled')) {
                    if (!swatch.hasAttribute('aria-disabled')) {
                        swatch.setAttribute('aria-disabled', 'true');
                        adjustedSwatches.add(swatch);
                    }
                } else if (adjustedSwatches.delete(swatch)) {
                    swatch.removeAttribute('aria-disabled');
                }
            }
        }

        function readForm() {
            const selected = new Map();
            const availability = new Map();
            for (const field of form.elements) {
                const match = optionName.exec(field.name);
                if (!match) {
                    continue;
                }
                const disabled = field.matches(':disabled');
                if (configurable && themeSelection?.has(match[1])) {
                    const value = themeSelection.get(match[1]);
                    for (const option of field.options ?? [field]) {
                        if (option.value === value) {
                            const available = !disabled && !option.matches(':disabled');
                            availability.set(match[1], available || availability.get(match[1]) === true);
                        }
                    }
                }
                if (disabled || (['checkbox', 'radio'].includes(field.type) && !field.checked)) {
                    continue;
                }
                for (const option of field.selectedOptions ?? [field]) {
                    if (isOptionId(option.value) && !option.matches(':disabled')) {
                        selected.set(configurable ? match[1] : option.value, option.value);
                    }
                }
            }
            return themeSelection
                ? new Map(Array.from(themeSelection).filter(([id]) => availability.get(id) !== false))
                : selected;
        }

        function refresh() {
            if (adjustedSwatches) {
                syncSwatches();
            }
            const selection = readForm();
            const attributes = Array.from(selection);
            const matches = selection.size ? entries.filter(({keys}) => configurable
                ? attributes.every(([id, value]) => !keys[id] || keys[id] === value)
                : keys.length === 0 || keys.some(value => selection.has(value))) : entries;
            const canToggle = matches.length < entries.length;
            showAll = showAll && canToggle;
            const visible = showAll ? entries : matches;
            const visibleSet = new Set(visible);
            const changed = visible.length !== previousEntries.length
                || visible.some((entry, index) => entry !== previousEntries[index]);

            const active = document.activeElement;
            toggle.hidden = !canToggle;
            const label = showAll ? toggle.dataset.showMatching : toggle.dataset.showAll;
            if (toggle.textContent.trim() !== label) {
                toggle.textContent = label;
            }
            if (active === toggle && !canToggle) {
                title.focus();
            }
            for (const entry of entries) {
                const hide = !visibleSet.has(entry);
                if (hide && !entry.node.hidden && entry.node.contains(active)) {
                    toggle.focus();
                }
                if (entry.node.hidden !== hide) {
                    entry.node.hidden = hide;
                }
            }

            const {all, one, many, empty} = status.dataset;
            let message = '';
            if (!selection.size || showAll) {
                message = status.textContent || showAll ? all : '';
            } else if (matches.length === 0) {
                message = empty;
            } else {
                message = matches.length === 1 && matches[0].name
                    ? one.replace('%1', () => matches[0].name)
                    : many.replace('%1', () => String(matches.length));
            }
            if (changed || message !== status.textContent) {
                status.textContent = message;
            }
            previousEntries = visible;
        }

        function schedule() {
            if (scheduled) {
                return;
            }
            scheduled = true;
            window.setTimeout(() => {
                scheduled = false;
                refresh();
            }, 0);
        }

        function onChange(event) {
            if (event.target.form === form && optionName.test(event.target.name)) {
                themeSelection = null;
                schedule();
            }
        }

        // A control owned by the form can sit outside it, as in Hyvä's bundle options.
        document.addEventListener('change', onChange, true);
        form.addEventListener('reset', () => {
            themeSelection = null;
            schedule();
        });
        window.addEventListener('pageshow', event => {
            if (event.persisted) {
                themeSelection = null;
            }
            schedule();
        });
        toggle.addEventListener('click', () => {
            showAll = !showAll;
            refresh();
        });

        if (configurable) {
            window.addEventListener('configurable-selection-changed', event => {
                const {productId: sourceId, selectedValues} = event.detail ?? {};
                if (String(sourceId) === productId && selectedValues && typeof selectedValues === 'object'
                    && !Array.isArray(selectedValues)) {
                    themeSelection = new Map(Object.entries(selectedValues)
                        .filter(([id, value]) => isOptionId(id) && isOptionId(value))
                        .map(([id, value]) => [id, String(value)]));
                    schedule();
                }
            });
        }

        if (usesRequireJs) {
            // Luma's swatch widget updates its form input through jQuery's synthetic change.
            window.requirejs(['jquery'], $ => {
                $(form).on('change', event => {
                    if (!event.originalEvent) {
                        onChange(event);
                    }
                });
                schedule();
            });
            if (configurable) {
                form.addEventListener('keydown', event => {
                    const swatch = event.target.closest(swatchSelector);
                    if (event.key === ' ' && swatch && !event.defaultPrevented) {
                        event.preventDefault();
                        if (!event.repeat && !swatch.matches('.disabled, :disabled, [aria-disabled="true"]')) {
                            swatch.click();
                        }
                    }
                });
            }
        }

        // Luma populates defaults silently. Other themes can disable or replace option controls.
        const optionObserver = new MutationObserver(records => {
            if (records.some(({target, attributeName}) => !panel.contains(target)
                && (attributeName !== 'class' || target.matches(swatchSelector)))) {
                schedule();
            }
        });
        const mutations = {
            childList: true,
            subtree: true,
            attributes: true,
            attributeFilter: ['disabled', 'selected', 'checked', 'value']
        };
        if (adjustedSwatches) {
            mutations.attributeFilter.push('class');
        }
        optionObserver.observe(form, mutations);
        for (const field of form.elements) {
            if (optionName.test(field.name) && !form.contains(field)) {
                optionObserver.observe(field.closest('fieldset') ?? field, mutations);
            }
        }
        refresh();
    }

    function start() {
        document.querySelectorAll('[data-kk-options]').forEach(bind);
    }
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start, {once: true});
    } else {
        start();
    }
}());
