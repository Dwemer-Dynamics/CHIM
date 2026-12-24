/** Mounts the shared Settings editor and guards links that replace its current scope. */
(() => {
    'use strict';
    if (window.ChimEditorRedirecting) return;
    const container = document.querySelector('[data-settings-page]');
    if (!container) return;
    let editor = null;
    let disposeConnectorTest = null;
    let unloaded = false;
    window.addEventListener('pagehide', (event) => {
        if (event.persisted) return;
        unloaded = true;
        disposeConnectorTest?.();
        disposeConnectorTest = null;
        editor?.dispose();
    });
    // A restored copy reloads if it discarded drafts, or if it is a clean page of a profile a later Apply changed.
    window.addEventListener('pageshow', (event) => {
        if (event.persisted && (editor?.discarded() || editor?.stale())) window.location.reload();
    });

    // Keep modifier clicks native so opening another tab leaves the original drafts intact.
    document.addEventListener('click', event => {
        const link = event.target.closest('a');
        if (!link?.matches('[data-settings-destination], .config-navigation a, .chim-top-nav a, .chim-settings-nav a')) return;
        if (!editor || !link || event.defaultPrevented || event.button !== 0 ||
            event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) return;
        event.preventDefault();
        const destination = new URL(link.href);
        // A Settings link naming its own category keeps it; others carry the current category, so Back and reloads return to it.
        // Player, Narration and the outer navigation are other pages and keep their own URLs.
        const query = new URLSearchParams(window.location.search);
        const category = query.get('settings_tab');
        const settingsLink = destination.searchParams.get('tab') === 'settings';
        if (settingsLink && category && !destination.searchParams.has('settings_tab')) destination.searchParams.set('settings_tab', category);
        const profileCategory = query.get('profile_tab');
        if (profileCategory && destination.searchParams.get('tab') === 'profiles' && !destination.searchParams.has('profile_tab')) destination.searchParams.set('profile_tab', profileCategory);
        editor.navigate(destination.href, link);
    });
    // Row links of the retired Settings > NPC page (redirected here) name the same setting's Global row.
    if (container.dataset.settingsPage === 'globals' && location.hash.startsWith('#setting-profile-')) {
        history.replaceState(history.state, '', '#setting-global-' + location.hash.slice('#setting-profile-'.length));
    }
    const linkedHash = location.hash;
    window.ChimSettings.mount(container.querySelector('[data-settings-editor]'), {
        apiBase: container.dataset.apiBase,
        apiRoot: container.dataset.apiRoot || '',
        uiBase: container.dataset.uiBase,
        page: container.dataset.settingsPage,
        toolbar: container.querySelector('[data-settings-toolbar]'),
    }).then((mounted) => {
        editor = mounted;
        addConnectorTest();
        // A Global row link opens its control in the selected category.
        // #narration-inline (the retired Narration card's links, from Player and Prompts Manager) opens the Inline
        // narration card in Prompt & Rechat at its heading.
        const page = container.dataset.settingsPage;
        if (page === 'globals' && linkedHash === '#narration-inline') {
            const card = document.getElementById('narration-inline');
            const heading = card && container.contains(card) ? card.querySelector('.settings-group-title') : null;
            if (heading) {
                card.scrollIntoView({block:'start'});
                heading.focus({preventScroll:true});
            }
        } else if (page === 'globals' && linkedHash.startsWith('#setting-global-')) {
            const control = document.getElementById(linkedHash.slice(1));
            if (control && container.contains(control)) {
                // Rows edited on another page (Prompts Manager) open there.
                const home = control.closest('form')?.dataset.settingsHome;
                if (home) {
                    location.replace(container.dataset.uiBase + '/configuration?' + home + linkedHash);
                    return;
                }
                const group = control.closest('details');
                if (group) group.open = true;
                control.scrollIntoView({block:'center'});
                control.focus({preventScroll:true});
            }
        }
    });

    // Global only: Test Global Connectors joins the compact toolbar before Save All. Nothing is read until it is
    // pressed; the dialog then tests every saved global route and marks each one.
    function addConnectorTest() {
        if (unloaded || disposeConnectorTest || container.dataset.settingsPage !== 'globals' || !window.ChimGlobalConnectorTest) return;
        const toolbar = container.querySelector('[data-settings-toolbar]');
        if (!toolbar || !container.dataset.apiRoot) return;
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'btn-action-blue';
        button.textContent = 'Test Global Connectors';
        button.setAttribute('aria-haspopup', 'dialog');
        const saveAll = toolbar.querySelector('[data-save-all]');
        if (saveAll?.parentNode === toolbar) toolbar.insertBefore(button, saveAll); else toolbar.append(button);
        disposeConnectorTest = window.ChimGlobalConnectorTest.bind(button, container.dataset.apiRoot);
    }
})();
