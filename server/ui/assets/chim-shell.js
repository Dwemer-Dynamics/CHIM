/** Keeps the shared shell's keyboard navigation separate from editor hash routes. */
(() => {
    'use strict';
    // Legacy entity hashes still address the existing editor, even on a newly ported hub URL.
    const dedicated = document.querySelector('main[data-settings-page], main.keys-page, main.connectors-page, main.knowledge-page, main.control-page, main.roleplay-page, main.home-page, main.plugins-page, main.biographies-page, main.descriptions-page, .herika-embed > .plugins-page[data-ui-base], .herika-embed > .home-page[data-ui-base]');
    const legacyEntity = window.location.hash.match(/^#entity\/([^/?#]+)/);
    if (dedicated && legacyEntity) {
        window.ChimEditorRedirecting = true;
        try {
            const entity = encodeURIComponent(decodeURIComponent(legacyEntity[1]));
            window.location.replace(dedicated.dataset.uiBase + '/entity/' + entity + window.location.hash);
        } catch {
            dedicated.textContent = 'Invalid editor link. Choose a destination from the navigation above.';
        }
        return;
    }
    // The Herika pilot shell owns its own navigation (herika-shell.js); only the bookmark redirect above is shared.
    if (dedicated?.parentElement?.classList.contains('herika-embed')) return;
    document.querySelector('.skip-link')?.addEventListener('click', (event) => {
        event.preventDefault();
        const content = document.querySelector('#main-content');
        content?.focus();
        content?.scrollIntoView({ block: 'start' });
    });
    // The server chose the first placeholder from the URL; a hash may open another entity in the existing editor.
    const placeholder = document.querySelector('[data-loading-placeholder]');
    if (placeholder && legacyEntity && legacyEntity[1] !== 'npc') placeholder.textContent = 'Loading records…';
})();
