// Shared creator controls and the menu-wide dropdown and preview dialogs.
const ChimCreatorModules = {};

// Install the menu listeners once, even when switching between saved characters.
ChimCreatorModules.bindControls = function () {
    const panel = document.getElementById('creator-panel');
    const popup = document.getElementById('creator-options');
    const scrollPanel = panel.closest('.modal-content');
    let owner = null, active = -1, prefix = '', lastTyped = 0, openedAt = 0;

    // Remove the menu accessibility attributes when focus leaves the open list.
    function closeOptions() {
        if (!owner) return;
        owner.removeAttribute('aria-expanded');
        owner.removeAttribute('aria-controls');
        owner.removeAttribute('aria-activedescendant');
        owner = null;
        popup.hidden = true;
        popup.textContent = '';
    }

    // Keep keyboard navigation separate from the saved selection until the player confirms.
    function highlight(index) {
        const row = popup.children[index];
        if (!row) return;
        popup.children[active]?.classList.remove('active');
        active = index;
        row.classList.add('active');
        owner.setAttribute('aria-activedescendant',row.id);
        if (row.offsetTop < popup.scrollTop) popup.scrollTop = row.offsetTop;
        else if (row.offsetTop + row.offsetHeight > popup.scrollTop + popup.clientHeight) {
            popup.scrollTop = row.offsetTop + row.offsetHeight - popup.clientHeight;
        }
    }

    // Mirror the native input and change sequence only when the value changes.
    function selectOption(index) {
        const control = owner;
        closeOptions();
        if (control.matches(':disabled') || index === control.selectedIndex) return;
        control.selectedIndex = index;
        control.dispatchEvent(new Event('input',{bubbles:true}));
        control.dispatchEvent(new Event('change',{bubbles:true}));
    }

    // Render the open list in the game view so both UI hosts use the selected theme.
    function openOptions(control) {
        if (!control.options.length || control.matches(':disabled')) return;
        control.focus();
        owner = control;
        active = -1;
        prefix = '';
        const rect = control.getBoundingClientRect();
        openedAt = scrollPanel.scrollTop;
        const bounds = scrollPanel.getBoundingClientRect();
        const above = rect.top - Math.max(0,bounds.top);
        const below = Math.min(window.innerHeight,bounds.bottom) - rect.bottom;
        const width = Math.min(window.innerWidth - 24,Math.max(rect.width,220));
        popup.style.width = width+'px';
        popup.style.left = Math.max(12,Math.min(rect.left,window.innerWidth - width - 12))+'px';
        popup.style.maxHeight = Math.max(48,Math.min(400,Math.max(above,below) - 10))+'px';
        popup.style.textTransform = getComputedStyle(control).textTransform;
        popup.setAttribute('aria-label',control.getAttribute('aria-label') || control.parentNode.firstChild.textContent);
        const rows = document.createDocumentFragment();
        for (const option of control.options) {
            const row = document.createElement('div');
            row.id = 'creator-option-'+option.index;
            row.dataset.index = option.index;
            row.setAttribute('role','option');
            row.setAttribute('aria-selected',String(option.selected));
            row.textContent = option.text;
            if (option.title) row.title = option.title;
            rows.appendChild(row);
        }
        popup.appendChild(rows);
        popup.hidden = false;
        const upwards = below < popup.offsetHeight + 10 && above > below;
        popup.style.top = upwards ? 'auto' : rect.bottom + 5+'px';
        popup.style.bottom = upwards ? window.innerHeight - rect.top + 5+'px' : 'auto';
        popup.scrollTop = 0;
        control.setAttribute('aria-expanded','true');
        control.setAttribute('aria-controls',popup.id);
        highlight(Math.max(0,control.selectedIndex));
    }

    document.addEventListener('mousedown',event => {
        if (popup.contains(event.target)) {
            event.preventDefault();
            return;
        }
        const same = event.target === owner;
        closeOptions();
        if (event.button !== 0 || !panel.contains(event.target) || event.target.tagName !== 'SELECT') return;
        event.preventDefault();
        if (!same) openOptions(event.target);
    });
    popup.onmousemove = event => {
        if (owner && event.target.parentNode === popup) highlight(Number(event.target.dataset.index));
    };
    popup.onclick = event => {
        if (owner && event.target.parentNode === popup) selectOption(Number(event.target.dataset.index));
    };
    panel.addEventListener('focusout',event => { if (owner === event.target) closeOptions(); });
    scrollPanel.addEventListener('scroll',() => {
        if (owner && scrollPanel.scrollTop !== openedAt) closeOptions();
    });
    window.addEventListener('resize',closeOptions);
    window.addEventListener('blur',closeOptions);
    panel.addEventListener('keydown',event => {
        if (event.target.tagName !== 'SELECT') return;
        const key = event.keyCode === 27 ? 'Escape' : event.key;
        if (!owner) {
            if (key === 'Enter' || key === ' ' || key === 'F4' || (event.altKey && key === 'ArrowDown')) {
                event.preventDefault();
                openOptions(event.target);
            }
            return;
        }
        if (key === 'Tab') { closeOptions(); return; }
        event.stopPropagation();
        event.preventDefault();
        const last = owner.options.length - 1;
        if (key === 'Escape' || key === 'F4') closeOptions();
        else if (key === 'Enter' || key === ' ') selectOption(active);
        else if (key === 'Home') highlight(0);
        else if (key === 'End') highlight(last);
        else if (key === 'ArrowUp' || key === 'PageUp') highlight(Math.max(0,active - (key === 'ArrowUp' ? 1 : 8)));
        else if (key === 'ArrowDown' || key === 'PageDown') highlight(Math.min(last,active + (key === 'ArrowDown' ? 1 : 8)));
        else if (key && key.length === 1 && !event.ctrlKey && !event.metaKey) {
            const now = Date.now();
            prefix = (now - lastTyped < 750 ? prefix : '') + key.toLowerCase();
            lastTyped = now;
            // Typing an ID also finds an option whose ID is only in its tooltip.
            highlight(Array.from(owner.options).findIndex(option => option.text.toLowerCase().startsWith(prefix) || option.title.toLowerCase().startsWith(prefix)));
        }
    });

    // Keep the enlarged model outside the scrolling menu and return focus to its trigger.
    const viewer = document.getElementById('creator-zoom');
    const dismiss = viewer.querySelector('button');
    let zoomTrigger;

    // Discard the cloned model and restore focus without scrolling the menu.
    function closePreview() {
        viewer.hidden = true;
        viewer.querySelector('.cc-model')?.remove();
        zoomTrigger?.focus({preventScroll:true});
        zoomTrigger = null;
    }
    dismiss.onclick = closePreview;
    // Keep keyboard events inside the preview when the player clicks its title or padding.
    viewer.onmousedown = event => { if (event.target !== dismiss) event.preventDefault(); };
    viewer.onclick = event => {
        if (event.target === viewer || event.target.closest('.cc-model')) closePreview();
    };
    viewer.onkeydown = event => {
        if (event.key === 'Tab') event.preventDefault();
        if (event.key === 'Escape' || event.keyCode === 27) {
            event.preventDefault();
            event.stopPropagation();
            closePreview();
        }
    };

    // Both static and worn previews return focus to the triggering magnifier.
    function enlarge(trigger,label,frame) {
        zoomTrigger = trigger;
        document.getElementById('creator-zoom-title').textContent = label;
        viewer.querySelector('.cc-zoom-panel').append(frame.cloneNode(true));
        viewer.hidden = false;
        dismiss.focus();
    }
    return {closeOptions,closePreview,enlarge};
};

// Build the shared controls once for all creator forms.
ChimCreatorModules.controls = (() => {
    const pick = list => list[Math.floor(Math.random() * list.length)];

    // Actions must never submit a surrounding form.
    const button = (label, action) => {
        const node = document.createElement('button');
        node.type = 'button';
        node.className = 'secondary';
        node.textContent = label;
        node.onclick = action;
        return node;
    };
    // Some embedded WebKit builds predate Element.replaceChildren.
    function replaceContents(element,...nodes) {
        element.textContent = '';
        element.append(...nodes);
    }
    // An optional third value is the option's tooltip, such as an ID kept out of the visible label.
    const options = (select, pairs) => replaceContents(select,...pairs.map(([id,label,tip]) => {
        const option = new Option(label,id);
        if (tip) option.title = tip;
        return option;
    }));
    return {pick,button,replaceContents,options};
})();
