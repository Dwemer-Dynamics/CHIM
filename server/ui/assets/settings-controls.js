// Settings controls edit the original field. Its owner still handles validation, drafts and saving.
window.ChimSettingControls = (() => {
    'use strict';

    // Use text nodes for all labels, including plugin options and user-entered tags.
    const node = (tag, className, text = '') => {
        const element = document.createElement(tag);
        element.className = className;
        element.textContent = text;
        return element;
    };
    // Control actions must never submit their enclosing form.
    const button = (text, label, action) => {
        const element = node('button', 'btn-linklike', text);
        element.type = 'button';
        element.setAttribute('aria-label', label);
        element.addEventListener('click', action);
        return element;
    };
    // Also notify editors that commit a choice on change, such as two switches stored together.
    const edit = (input, value) => {
        if (input.disabled) return;
        if (input.type === 'checkbox') input.checked = value;
        else input.value = value;
        input.dispatchEvent(new Event('input', {bubbles:true}));
        input.dispatchEvent(new Event('change', {bubbles:true}));
    };
    // Use the same chance descriptions for exact values and presets.
    const frequency = (n) => {
        if (n === 0) return 'Never';
        if (n <= 3) return 'Very rare';
        if (n <= 15) return 'Rare';
        if (n <= 35) return 'Sometimes';
        if (n <= 70) return 'Often';
        return n < 100 ? 'Very often' : 'Always';
    };
    // Leave unbounded plugin numbers open even when a name suggests a particular unit.
    const inferredUnit = (key, min, max) => {
        console.warn('Missing numeric setting unit:', key);
        if (/_ms$/.test(key)) return 'ms';
        if (/seconds$/.test(key)) return 'seconds';
        if (/hours$/.test(key)) return 'hours';
        if (/minutes$/.test(key)) return 'minutes';
        if (/chance|percent|volume/.test(key) || (min === 0 && max === 100)) return 'percent';
        return 'count';
    };
    // Keep a real select for the existing form, with one keyboard stop for the visible choices.
    const segments = (box, input, label) => {
        const group = node('span', 'sc-segments');
        group.setAttribute('role', 'group');
        group.setAttribute('aria-label', label);
        box.append(group);
        let buttons;
        // Chat mode choices can be added or renamed while the editor stays open.
        const rebuild = () => {
            input.hidden = input.length > 0 && input.length <= 4;
            group.hidden = !input.hidden;
            group.replaceChildren();
            buttons = [...input.options].map(option => {
                const item = button(option.text, label + ' · ' + option.text, () => edit(input, option.value));
                group.append(item);
                return item;
            });
        };
        rebuild();
        group.addEventListener('keydown', event => {
            const enabled = buttons.filter(item => !item.disabled);
            const index = enabled.indexOf(event.target);
            if (index < 0) return;
            const next = {ArrowLeft:index - 1, ArrowUp:index - 1, ArrowRight:index + 1, ArrowDown:index + 1, Home:0, End:enabled.length - 1}[event.key];
            if (next === undefined) return;
            event.preventDefault();
            const item = enabled[(next + enabled.length) % enabled.length];
            item.click();
            item.focus();
        });
        const paint = () => buttons.forEach((item, i) => {
            item.setAttribute('aria-pressed', String(i === input.selectedIndex));
            item.tabIndex = i === Math.max(0, input.selectedIndex) ? 0 : -1;
            item.disabled = input.disabled || input.options[i]?.disabled;
        });
        input.addEventListener('settings-options', () => { rebuild(); paint(); });
        return paint;
    };

    // Use the native slider for pointer and keyboard interaction. The exact number remains authoritative.
    const slider = (box, input, spec) => {
        const {label, min, max, unit, chance, integer, fallback} = spec;
        const track = node('input', 'sc-track');
        Object.assign(track, {type:'range', min, max, step:integer ? 1 : 0.01});
        track.setAttribute('aria-label', label);
        track.addEventListener('input', () => edit(input, track.value));
        box.prepend(track);
        if (unit === 'percent') box.append(node('span', 'sc-unit', '%'));
        const word = node('span', 'sc-word');
        if (chance || unit === 'readiness') box.append(word);
        const ticks = node('span', 'sc-ticks');
        if (fallback === undefined) {
            let values = [min, min + (max - min) / 3, min + 2 * (max - min) / 3, max];
            if (chance) values = [min, 5, 25, 50, max];
            if (spec.unit === 'percent' && max === 60) values = [10, 25, 40, 60];
            if (unit === 'turns') values = [0, 2, 5, 10, max];
            if (unit === 'readiness') values = [min, 25, 50, max];
            for (const n of new Set(values.map(v => Number(v.toFixed(integer ? 0 : 2))))) {
                if (n < min || n > max) continue;
                const text = n + (unit === 'percent' ? '%' : '');
                ticks.append(button(chance ? frequency(n) : text, label + ' · ' + text, () => edit(input, n)));
            }
            box.append(ticks);
        }
        return () => {
            const value = input.value === '' ? fallback : Number(input.value);
            const valid = Number.isFinite(value) && value >= min && value <= max && !input.validity.badInput;
            track.disabled = input.disabled;
            if (valid) track.value = value;
            track.setAttribute('aria-valuetext', valid ? String(value) + (unit === 'percent' ? '%' : '') : 'Not set');
            if (!valid) word.textContent = '';
            else if (chance) word.textContent = frequency(value);
            else if (unit === 'readiness') word.textContent = value === 0 ? 'Never' : value / 50 + '× each event’s chance';
            for (const tick of ticks.children) tick.disabled = input.disabled;
        };
    };

    // Presets and custom values always use the setting's stored unit, including per-event waits.
    const duration = (box, input, {label, unit, min, max, integer, fallback}) => {
        const base = {ms:1, seconds:1000, minutes:60000}[unit];
        const suffix = {ms:'ms', seconds:'s', minutes:'min'}[unit];
        const describe = n => n + ' ' + suffix;
        const amount = node('input', 'sc-amount');
        Object.assign(amount, {type:'number', step:'any', placeholder:input.placeholder});
        amount.setAttribute('aria-label', label + ' (' + suffix + ')');
        const unitLabel = node('span', 'sc-unit', suffix);
        const compact = fallback !== undefined;
        const presets = node(compact ? 'select' : 'span', 'sc-presets');
        const choices = [0, 100, 250, 500, 1000, 1500, 2000, 3000, 5000, 10000, 30000, 60000, 120000, 180000,
            300000, 600000, 900000, 1800000, 3600000, 7200000, 86400000]
            .map(ms => ms / base).filter(n => n >= min && n <= max && (!integer || Number.isInteger(n)));
        input.hidden = true;
        let editing = false;
        let previous;
        // A deliberate reset clears even an invalid custom entry whose stored field is already blank.
        input.addEventListener('settings-reset', () => { previous = undefined; });
        // Invalid fractions stay visible and block Save.
        const update = () => {
            editing = true;
            const n = amount.valueAsNumber;
            const valid = n >= min && n <= max && (!integer || Number.isInteger(n));
            amount.setCustomValidity(valid ? '' : 'Use ' + describe(min) + ' to ' + describe(max) + ' in whole ' + unit + '.');
            amount.setAttribute('aria-invalid', String(!valid));
            edit(input, valid ? n : '');
            editing = false;
        };
        amount.addEventListener('input', update);
        if (compact) {
            presets.setAttribute('aria-label', label);
            presets.add(new Option('Default (' + describe(fallback) + ')', ''));
            for (const n of choices) presets.add(new Option(describe(n), n));
            presets.add(new Option('Custom…', 'custom'));
            presets.addEventListener('change', () => {
                if (presets.value !== 'custom') {
                    previous = undefined;
                    edit(input, presets.value);
                }
                else {
                    amount.hidden = unitLabel.hidden = false;
                    amount.focus();
                    amount.select();
                }
            });
        } else {
            const popular = unit === 'ms' ? [100, 250, 500, 1000, 1500, 2000] : [60, 180, 300, 600, 3600].map(n => n * 1000 / base);
            const quick = popular.filter(n => choices.includes(n));
            const picks = quick.length >= 3 ? quick : choices;
            for (const n of picks.slice(0, 4)) {
                const chip = button(describe(n), label + ' · ' + describe(n), () => edit(input, n));
                chip.value = n;
                presets.append(chip);
            }
        }
        box.append(presets, amount, unitLabel);
        return () => {
            const value = input.value === '' ? fallback : Number(input.value);
            amount.disabled = presets.disabled = input.disabled;
            const changed = previous !== input.value;
            previous = input.value;
            if (!editing && (changed || !compact || presets.value !== 'custom') && (changed || !amount.validity.customError)) {
                amount.setCustomValidity('');
                amount.removeAttribute('aria-invalid');
                amount.value = value ?? '';
                if (compact) {
                    presets.value = choices.includes(value) || input.value === '' ? input.value : 'custom';
                    amount.hidden = unitLabel.hidden = presets.value !== 'custom';
                }
            }
            if (!compact) for (const chip of presets.children) {
                chip.disabled = input.disabled;
                chip.setAttribute('aria-pressed', String(chip.value === input.value));
            }
        };
    };

    // A fixed list uses the server's vocabulary. Free-form lists keep their original order and spelling.
    const tags = (box, input, {label, choices = [], schema}) => {
        const list = node('span', 'sc-tags');
        const add = node(choices.length ? 'select' : 'input', 'sc-add');
        add.setAttribute('aria-label', 'Add to ' + label);
        input.hidden = true;
        box.append(list, add);
        const read = () => JSON.parse(input.value);
        const commit = () => {
            const item = add.value.trim();
            if (!item || input.disabled) return;
            const values = read();
            if (!values.includes(item)) values.push(item);
            const next = choices.length ? choices.map(([key]) => key).filter(key => values.includes(key)) : values;
            add.value = '';
            edit(input, JSON.stringify(next));
        };
        if (choices.length) add.addEventListener('change', commit);
        else {
            add.placeholder = 'New item';
            add.addEventListener('change', commit);
            input.addEventListener('settings-reset', () => { add.value = ''; });
            // History supports both known event types and free-form plugin events.
            const suggestions = schema.items?.anyOf?.find(item => item.enum)?.enum;
            if (suggestions) {
                const list = node('datalist', 'sc-suggestions');
                list.id = input.id + '-suggestions';
                for (const item of suggestions) list.append(new Option(item,item));
                add.setAttribute('list',list.id);
                box.append(list);
            }
            add.addEventListener('keydown', event => {
                if (event.key === 'Enter' && !event.isComposing) {
                    event.preventDefault();
                    commit();
                }
            });
            box.append(button('+ Add', 'Add to ' + label, commit));
        }
        let last = null;
        return () => {
            if (last !== input.value) {
                last = input.value;
                const values = read();
                list.replaceChildren();
                for (const item of values) {
                    const title = choices.find(([key]) => key === item)?.[1] || item;
                    list.append(button(title + ' ×', 'Remove ' + title, () => {
                        edit(input, JSON.stringify(values.filter(value => value !== item)));
                        add.focus();
                    }));
                }
                if (choices.length) {
                    add.replaceChildren(new Option('+ Add', ''));
                    for (const [key, text] of choices) if (!values.includes(key)) add.add(new Option(text, key));
                }
            }
            add.disabled = input.disabled || list.children.length >= (schema.maxItems ?? Infinity);
            for (const item of list.children) item.disabled = input.disabled;
            if (!choices.length) box.lastElementChild.disabled = add.disabled;
        };
    };

    // Share the track while keeping the two original bounds, guards, drafts and reset actions independent.
    const range = (first, second) => {
        const dual = node('span', 'sc-dual');
        const fields = [first, second];
        const min = Math.min(...fields.map(field => Number(field.min)));
        const max = Math.max(...fields.map(field => Number(field.max)));
        first.parentElement.prepend(dual);
        for (const field of fields) {
            const track = node('input', 'sc-track');
            Object.assign(track, {type:'range', min, max});
            track.setAttribute('aria-label', field.labels[0].textContent);
            track.addEventListener('input', () => {
                const next = Math.max(Number(field.min), Math.min(Number(field.max), Number(track.value)));
                edit(field, next);
            });
            dual.append(track);
            const refresh = () => {
                track.disabled = field.disabled;
                track.value = field.value;
                track.setAttribute('aria-valuetext', field.value + ' events');
            };
            field.addEventListener('input', refresh);
            field.addEventListener('settings-refresh', refresh);
            refresh();
        }
    };

    // Enhance a field once. Form owners call the returned function after resets, imports and busy-state changes.
    const enhance = (input, spec) => {
        const {key, label, schema = {}, fallback} = spec;
        const box = node('span', 'sc-control');
        input.before(box);
        box.append(input);
        let paint;
        if (input.type === 'checkbox') {
            input.setAttribute('role', 'switch');
            const state = node('span', 'sc-state');
            state.setAttribute('aria-hidden', 'true');
            box.append(state);
            paint = () => { state.textContent = input.checked ? 'On' : 'Off'; };
        } else if (input.tagName === 'SELECT' && spec.choice && (key === 'llm.conversation_mode' || (input.length > 0 && input.length <= 4))) {
            paint = segments(box, input, label);
        } else if (spec.tags) {
            paint = tags(box, input, spec);
        } else if (input.type === 'number' || spec.numeric) {
            const min = input.min === '' ? -Infinity : Number(input.min);
            const max = input.max === '' ? Infinity : Number(input.max);
            const unit = spec.unit || inferredUnit(key, min, max);
            const integer = input.step !== 'any' && input.step !== '0.01';
            const chance = spec.control === 'chance' || (unit === 'percent' && key.includes('chance'));
            const options = {label, min, max, unit, integer, chance, fallback};
            const bounded = Number.isFinite(max - min);
            if (bounded && ['ms', 'seconds', 'minutes'].includes(unit)) {
                paint = duration(box, input, options);
            } else if (integer && max - min <= 10 && !chance) {
                const step = delta => edit(input, Math.min(max, Math.max(min, Number(input.value) + delta)));
                const less = button('−', 'Decrease ' + label, () => step(-1));
                const more = button('+', 'Increase ' + label, () => step(1));
                box.classList.add('sc-step');
                box.prepend(less);
                box.append(more);
                paint = () => {
                    less.disabled = input.disabled || Number(input.value) <= min;
                    more.disabled = input.disabled || Number(input.value) >= max;
                };
            } else if (max - min <= 1000 && spec.control !== 'number') {
                box.classList.add('sc-slider');
                paint = slider(box, input, options);
            }
            if (!['count', 'connector', 'ratio', 'readiness', 'percent'].includes(unit) && !input.hidden) {
                const suffix = node('span', 'sc-unit', unit === 'factor' ? '×' : unit);
                box.append(suffix);
                const refreshNumber = paint;
                if (unit === 'units') paint = () => {
                    refreshNumber?.();
                    suffix.textContent = input.value === '' ? 'units' : 'units ≈ ' + Math.round(Number(input.value) / 70) + ' m';
                };
            }
        }
        // Route label clicks and page-level focus back to the visible control.
        if (input.hidden && input.type !== 'hidden') {
            for (const title of input.labels || []) title.addEventListener('click', () => {
                box.querySelector('button[aria-pressed=true], .sc-add, .sc-amount:not([hidden]), .sc-presets:not(span)')?.focus();
            });
        }
        const refresh = () => {
            paint?.();
            input.dispatchEvent(new Event('settings-refresh'));
        };
        input.addEventListener('input', refresh);
        input.addEventListener('change', refresh);
        refresh();
        return refresh;
    };

    // Pages without an inheritance model stage the declared default through their usual edit handler.
    const reset = (input, label, value, changed) => {
        const link = button('Reset to default', 'Reset ' + label + ' to default', () => edit(input, value));
        link.classList.add('sc-reset');
        const paint = () => {
            link.disabled = input.disabled || !changed();
            link.classList.toggle('sc-changed', changed());
        };
        input.addEventListener('input', paint);
        input.addEventListener('change', paint);
        input.addEventListener('settings-refresh', paint);
        paint();
        return link;
    };
    return {enhance, reset, edit, range};
})();
