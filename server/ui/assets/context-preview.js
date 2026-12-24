/*
 * Prompt preview for Global Settings → Context (settings_tab=context-knowledge).
 *
 * Adds a "Prompt preview" card at the bottom of the Context tab, token estimates to the tab's cards and to the
 * top-level Prompt sections tiles. It asks POST /api/v1/context/prompt-preview (X-Chim-Request: prompt-preview) for
 * the prompt one NPC would get now with the page's unsaved Global drafts (settings.js chimPreviewDrafts()), and
 * repaints after each draft change. Nothing is saved from here. Sizes are estimates (characters / 4).
 */
(() => {
    const root = document.querySelector('.chim-settings[data-api-root]');
    const editor = root?.querySelector('[data-settings-editor]');
    if (!root || !editor || root.dataset.settingsPage !== 'globals') return;
    const endpoint = root.dataset.apiRoot + '/context/prompt-preview';

    // Colour groups of the prompt; each tag belongs to one, plugin sections and anything new to Instructions.
    const GROUPS = {
        instr: ['Instructions', ['roleplay_instructions', 'shared_roleplay_guidance', 'general_instructions', 'available_actions_list', 'context_guidance', 'turn', 'line_extras']],
        id: ['Who the NPC is', ['player_background', 'player_identity', 'standing_orders', 'quest_journal', 'letter_correspondence', 'scene_notes', 'inventory', 'character']],
        scene: ['The scene now', ['world', 'player_condition', 'nearby_actors', 'nearby_creatures', 'nearby_items', 'in_sight', 'adventuring_party', 'points_of_interest']],
        know: ['What they know', ['knowledge', 'memories', 'rumors', 'first_meeting']],
        hist: ['What happened', ['history']],
    };
    const groupOf = (tag) => Object.keys(GROUPS).find((key) => GROUPS[key][1].includes(tag)) || 'instr';
    // Context tab cards and the prompt parts each one changes, for the token chip in its heading.
    const CARD_TAGS = {
        'Events NPCs learn about': ['history'],
        'Conversation history': ['history'],
        'Items': ['nearby_items', 'inventory'],
        'Places': ['points_of_interest', 'world'],
        'NPC perception': ['in_sight'],
        'Memory in replies': ['memories', 'history'],
        'Lore in replies': ['knowledge', 'rumors'],
        'Reply instructions': ['shared_roleplay_guidance', 'general_instructions', 'turn'],
    };
    const NAMES = {history: 'Conversation history', turn: 'Your line and answer format', line_extras: 'Added when the line is sent', context_guidance: 'Grounding guidance', available_actions_list: 'Offered actions', knowledge: 'Oghma lore'};
    const fmt = (value) => Number(value).toLocaleString();
    const escape = (text) => String(text).replace(/[&<>"']/g, (c) => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]));

    let characterId = null;
    let last = null;
    let sequence = 0;
    let timer = null;
    let stale = true;

    const panel = () => editor.querySelector('.settings-panel#panel-context-knowledge');
    // Section names as the Prompt sections grid shows them, else the tag in words.
    const nameOf = (tag) => {
        if (NAMES[tag]) return NAMES[tag];
        const label = panel()?.querySelector(`label.prompt-context-card input[value="${CSS.escape(tag)}"]`)?.closest('label')?.querySelector('.prompt-context-label');
        const title = label?.firstChild?.textContent?.trim();
        if (title) return title;
        const words = tag.replace(/^plugin:/, '').replace(/[_-]+/g, ' ');
        return words.charAt(0).toUpperCase() + words.slice(1);
    };

    const mount = () => {
        const target = panel();
        if (!target || target.querySelector('[data-context-preview]')) return false;
        const card = document.createElement('section');
        card.className = 'settings-group content-section context-preview';
        card.dataset.contextPreview = '';
        card.dataset.group = 'Prompt preview';
        card.setAttribute('aria-labelledby', 'group-global-context-knowledge-Prompt-preview');
        card.innerHTML = `<h2 class="settings-group-title" id="group-global-context-knowledge-Prompt-preview">Prompt Preview</h2>
            <div class="context-preview-body">
                <p class="settings-note">An estimate of one NPC's dialogue prompt with the settings above, unsaved changes included.
                    People, items and other things the game sees at that moment come from the NPC's last real reply.</p>
                <div class="context-preview-controls">
                    <label>NPC <select data-preview-npc><option value="">Last NPC who replied</option></select></label>
                    <button type="button" data-preview-refresh>Refresh</button>
                    <span class="context-preview-status" data-preview-status role="status"></span>
                </div>
                <div class="context-preview-grid">
                    <div class="context-preview-summary" data-preview-summary></div>
                    <div class="context-preview-text" data-preview-text tabindex="0" aria-label="Prompt preview text"></div>
                </div>
            </div>`;
        target.append(card);
        card.querySelector('[data-preview-npc]').addEventListener('change', (event) => {
            characterId = event.target.value ? Number(event.target.value) : null;
            schedule(0);
        });
        card.querySelector('[data-preview-refresh]').addEventListener('click', () => schedule(0));
        // Fetch only while the card can be seen; a change on another tab marks it stale for later.
        new IntersectionObserver((seen) => { if (seen.some((item) => item.isIntersecting) && stale) schedule(0); }).observe(card);
        if (last) paint(last);
        return true;
    };

    const visible = () => {
        const target = panel();
        return Boolean(target && target.offsetParent !== null);
    };

    const schedule = (delay = 600) => {
        stale = true;
        clearTimeout(timer);
        if (!visible()) return;
        timer = setTimeout(load, delay);
    };

    const status = (text) => {
        const element = panel()?.querySelector('[data-preview-status]');
        if (element) element.textContent = text;
    };

    const load = async () => {
        const mine = ++sequence;
        stale = false;
        status('Updating…');
        let body;
        try {
            const settings = typeof editor.chimPreviewDrafts === 'function' ? editor.chimPreviewDrafts() : {};
            const response = await fetch(endpoint, {
                method: 'POST',
                cache: 'no-store',
                credentials: 'same-origin',
                headers: {Accept: 'application/json', 'Content-Type': 'application/json', 'X-Chim-Request': 'prompt-preview'},
                body: JSON.stringify({character_id: characterId, settings}),
            });
            body = await response.json().catch(() => ({}));
            if (mine !== sequence) return;
            if (response.status === 400) { status('A changed value is not valid yet. Fix it to update the preview.'); return; }
            if (!response.ok) { status('Preview unavailable. The server log has the reason.'); return; }
        } catch {
            if (mine === sequence) status('Preview unavailable. Check that the server is running.');
            return;
        }
        last = body;
        paint(body);
    };

    const paint = (data) => {
        const card = panel()?.querySelector('[data-context-preview]');
        if (!card) return;
        const select = card.querySelector('[data-preview-npc]');
        const chosen = select.value;
        select.innerHTML = '<option value="">Last NPC who replied</option>' + (data.candidates || [])
            .map((npc) => `<option value="${Number(npc.character_id)}">${escape(npc.name)}</option>`).join('');
        select.value = chosen;
        const summary = card.querySelector('[data-preview-summary]');
        const text = card.querySelector('[data-preview-text]');
        if (data.state !== 'ready') {
            status('');
            summary.innerHTML = '<p class="settings-note">No NPC has replied yet. Talk to an NPC in game, then come back.</p>';
            text.innerHTML = '';
            paintChips(null);
            return;
        }
        const sections = data.sections || [];
        const total = data.total_tokens || 0;
        const byGroup = Object.fromEntries(Object.keys(GROUPS).map((key) => [key, 0]));
        for (const section of sections) byGroup[groupOf(section.tag)] += section.tokens;
        const lastReply = data.last_reply && data.last_reply.prompt_tokens
            ? `<p class="settings-note">${escape(data.name)}'s last real prompt: <b>${fmt(data.last_reply.prompt_tokens)}</b> tokens, as the model counted it.</p>` : '';
        summary.innerHTML = `
            <div class="context-preview-total"><span>Estimated prompt for ${escape(data.name)}</span><b>${fmt(total)}</b> tokens</div>
            <div class="context-preview-split"><span>Same every turn <b>${fmt(data.stable_tokens)}</b></span><span>Changes every turn <b>${fmt(total - data.stable_tokens)}</b></span></div>
            <div class="context-preview-bar" role="img" aria-label="Prompt size by part">${Object.keys(GROUPS).map((key) =>
                `<span class="cp-${key}" style="width:${total ? byGroup[key] / total * 100 : 0}%" title="${escape(GROUPS[key][0])}: ${fmt(byGroup[key])} tokens"></span>`).join('')}</div>
            <ul class="context-preview-legend">${Object.keys(GROUPS).map((key) =>
                `<li><i class="cp-${key}"></i>${escape(GROUPS[key][0])} <b>${fmt(byGroup[key])}</b></li>`).join('')}</ul>
            <ol class="context-preview-parts">${[...sections].filter((section) => section.tokens > 0).sort((a, b) => b.tokens - a.tokens).map((section) =>
                `<li><button type="button" class="context-preview-jump" data-preview-jump="${escape(section.tag)}"><i class="cp-${groupOf(section.tag)}"></i>${escape(nameOf(section.tag))}`
                + `${section.source === 'last_reply' ? ' <small>last reply</small>' : ''}</button><span>${fmt(section.tokens)}</span></li>`).join('')}</ol>
            ${lastReply}`;
        let cacheLine = false;
        text.innerHTML = sections.map((section) => {
            let html = '';
            if (!section.stable && !cacheLine && section.tag !== 'history') {
                cacheLine = true;
                html += '<div class="context-preview-cacheline">Below here changes every turn</div>';
            }
            return html + `<div class="context-preview-block cp-border-${groupOf(section.tag)}${section.excluded ? ' is-excluded' : ''}" data-preview-block="${escape(section.tag)}">`
                + `<div class="context-preview-block-head"><span>${escape(nameOf(section.tag))}${section.source === 'last_reply' ? ' · from last reply' : ''}</span>`
                + `<span>${section.excluded ? 'left out' : fmt(section.tokens)}</span></div><pre>${escape(section.text)}</pre></div>`;
        }).join('');
        for (const button of summary.querySelectorAll('[data-preview-jump]')) {
            button.addEventListener('click', () => {
                const block = text.querySelector(`[data-preview-block="${CSS.escape(button.dataset.previewJump)}"]`);
                if (!block) return;
                text.scrollTop = block.offsetTop - text.offsetTop - 4;
                block.classList.add('is-highlighted');
                setTimeout(() => block.classList.remove('is-highlighted'), 1200);
            });
        }
        status('');
        paintChips(sections);
    };

    // Token chips in the Context cards' headings and on the top-level Prompt sections tiles.
    const paintChips = (sections) => {
        const target = panel();
        if (!target) return;
        const tokens = Object.fromEntries((sections || []).map((section) => [section.tag, section.tokens]));
        const total = (sections || []).reduce((sum, section) => sum + section.tokens, 0);
        for (const card of target.querySelectorAll('section[data-group]')) {
            const tags = card.dataset.group === 'Prompt sections' ? null : CARD_TAGS[card.dataset.group];
            // A card whose name repeats its section's is named by the section heading (settings.js groupSections).
            const own = card.querySelector(':scope > .settings-group-title');
            const heading = own?.classList.contains('is-repeat') ? card.closest('.settings-section')?.querySelector('.settings-section-title') : own;
            if (!heading || card.hasAttribute('data-context-preview') || (tags === undefined)) continue;
            let chip = heading.querySelector('.context-preview-chip');
            if (!sections) { chip?.remove(); continue; }
            if (!chip) {
                chip = document.createElement('span');
                chip.className = 'context-preview-chip';
                heading.append(chip);
            }
            const value = tags === null ? total : tags.reduce((sum, tag) => sum + (tokens[tag] || 0), 0);
            chip.textContent = tags === null ? `≈ ${fmt(value)} tokens in all` : `≈ ${fmt(value)} tokens`;
            chip.title = 'Estimated size in the preview NPC\'s prompt (characters / 4)';
        }
        for (const input of target.querySelectorAll('label.prompt-context-card input[data-value-part]')) {
            const label = input.closest('label')?.querySelector('.prompt-context-label');
            if (!label) continue;
            let badge = label.querySelector('.context-preview-tile');
            if (!sections || !(input.value in tokens)) { badge?.remove(); continue; }
            if (!badge) {
                badge = document.createElement('span');
                badge.className = 'context-preview-tile';
                label.append(badge);
            }
            badge.textContent = fmt(tokens[input.value]);
            badge.title = 'Estimated tokens in the preview NPC\'s prompt';
        }
    };

    // The editor renders its panels once settings load and again after a reload; mount whenever the card is missing.
    new MutationObserver(() => { if (mount()) schedule(0); }).observe(editor, {childList: true, subtree: true});
    editor.addEventListener('chim-settings-drafts', () => schedule());
    mount();
})();
