// A local close shell around existing server pages; never fetches, stores or forwards their contents.
(() => {
    'use strict';
    const root = document.getElementById('browser-container');
    const slot = document.getElementById('frame-slot');
    const status = document.getElementById('status');
    const confirm = document.getElementById('confirm');
    const close = document.getElementById('close');
    const cancel = document.getElementById('cancel');
    const discard = document.getElementById('discard');
    let opening = '0';
    let retired = true;
    let frame = null;
    window.chimBrowserVersion = 5;
    // The only server pages this shell frames, by path and query under the server's /ui/ path, with
    // their titles, shown in the header strip and given to the frame. The plugin builds the URL from
    // the same fixed list; anything else is refused.
    const PAGES = {
        '': 'Server Home',
        '?section=roleplay&tab=backgroundlife': 'Background Life',
        '?section=roleplay&tab=diaries#narrator': 'Narrator Diary',
        '?section=roleplay&tab=backgroundlife&bgl_tab=history': 'Background Life History',
        'configuration?tab=settings&settings_tab=global-connectors': 'Models',
        'configuration?tab=settings': 'Settings',
        'configuration?tab=profiles': 'Profiles',
        'configuration?tab=player&ingame=1&diary=1': 'Player Diary',
        'configuration?tab=player&ingame=1': 'Player',
        'configuration?tab=narration': 'Narrators',
        'configuration?tab=prompts': 'Prompts',
        'configuration?tab=npc#entity/npc': 'NPCs'
    };
    // A plugin's own web page, opened from the Plugins window: plugin/<id>/web/ and plain segments.
    const PLUGIN_PAGE = /^plugin\/[a-z][a-z0-9]*(?:-[a-z0-9]+)*\/web\/(?:[A-Za-z0-9_-][A-Za-z0-9._-]*(?:\/[A-Za-z0-9_-][A-Za-z0-9._-]*)*)?\?chim_embed=1$/;

    // Compare native decimal counters without rounding a 64-bit value through a JS number.
    function older(value) {
        return value.length < opening.length || (value.length === opening.length && value < opening);
    }

    // Removing the document also removes its private DOM and prevents reuse on the next opening.
    function clearFrame() {
        if (frame) frame.remove();
        frame = null;
        slot.textContent = '';
        confirm.hidden = true;
        close.disabled = false;
        discard.disabled = false;
    }

    // A page or receipt from an earlier opening cannot restore content after a close.
    window.chimBrowserSetState = raw => {
        let state;
        try { state = typeof raw === 'string' ? JSON.parse(raw) : raw; } catch (_) { return; }
        if (!state || typeof state.opening !== 'string' || !/^(0|[1-9][0-9]{0,19})$/.test(state.opening) ||
            !['open', 'closed'].includes(state.status) || older(state.opening)) return;
        if (state.status === 'open' && state.opening === opening) return;
        opening = state.opening;
        clearFrame();
        status.classList.remove('is-title');
        retired = state.status === 'closed';
        root.hidden = retired;
        if (retired) return;
        status.textContent = 'Opening page... If it stays blank, check the CHIM server.';
        close.focus();
        let url;
        try { url = new URL(state.url); } catch (_) { status.textContent = 'Check the Server Address in the CHIM menu.'; return; }
        // Player is tied to the loaded game. NPCs and Profiles accept a numeric record.
        const at = url.pathname.lastIndexOf('/ui/');
        let page = at < 0 ? null : url.pathname.slice(at + 4) + url.search + url.hash;
        const player = /^(configuration\?tab=player&ingame=1(?:&diary=1)?)&playthrough=[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/.exec(page);
        if (player) page = player[1];
        const diary = /^(\?section=roleplay&tab=diaries#narrator)(?:\/[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}){2}$/.exec(page);
        if (diary) page = diary[1];
        const record = /^(configuration\?tab=npc#entity\/npc\/|configuration\?tab=profiles&profile=)([1-9]\d{0,9})$/.exec(page);
        if (record && Number(record[2]) <= 2147483647) {
            page = record[1].startsWith('configuration?tab=npc') ? 'configuration?tab=npc#entity/npc' : 'configuration?tab=profiles';
        }
        const title = page !== null && Object.prototype.hasOwnProperty.call(PAGES, page) ? PAGES[page]
            : page !== null && PLUGIN_PAGE.test(page) ? 'Plugin Page' : null;
        if (url.protocol !== 'http:' || url.username || url.password || title === null) {
            status.textContent = "This page can't open in game.";
            return;
        }
        const current = opening;
        root.classList.toggle('player-browser', Boolean(player));
        frame = document.createElement('iframe');
        frame.title = 'CHIM ' + title;
        frame.setAttribute('sandbox', 'allow-same-origin allow-scripts allow-forms allow-modals');
        frame.referrerPolicy = 'no-referrer';
        frame.addEventListener('load', () => {
            // A frame load does not prove HTTP success; error pages also fire this event.
            if (!retired && current === opening) {
                status.textContent = title;
                status.classList.add('is-title');
            }
        });
        frame.src = url.href;
        slot.append(frame);
    };

    // The parent cannot inspect cross-origin drafts, so every user close asks before destroying them.
    function askClose() {
        if (retired || root.hidden) return;
        discard.disabled = false;
        confirm.hidden = false;
        if (frame) frame.style.visibility = 'hidden';
        cancel.focus();
    }

    // Cancelling keeps the exact frame alive, including any drafts and pending server operations.
    function keepOpen() {
        confirm.hidden = true;
        if (frame) frame.style.visibility = '';
        close.focus();
    }
    close.addEventListener('click', askClose);
    cancel.addEventListener('click', keepOpen);
    discard.addEventListener('click', () => {
        // Only native acknowledgement clears the frame; an unavailable listener never silently discards it.
        if (typeof window.chimBrowserCommand !== 'function') {
            status.textContent = "Couldn't close the page. Press Close again.";
            status.classList.remove('is-title');
            keepOpen();
            return;
        }
        discard.disabled = true;
        window.chimBrowserCommand(JSON.stringify({action: 'close', opening}));
    });
    document.addEventListener('keydown', event => {
        // Events within the remote frame do not bubble here; the persistent Close button remains available.
        if (root.hidden) return;
        if (event.key === 'Escape') {
            event.preventDefault();
            if (confirm.hidden) askClose(); else keepOpen();
        } else if (!confirm.hidden && event.key === 'Tab') {
            event.preventDefault();
            (document.activeElement === cancel && !discard.disabled ? discard : cancel).focus();
        }
    });
})();
