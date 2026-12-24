<?php

/**
 * Every tab list of the web UI, in one place.
 *
 * ui/public/index.php reads this file once and gives it to every template as the Twig global `nav`. The router also
 * takes its valid tab keys from it, so a tab added here is routed and drawn without editing another list. The rows are
 * drawn by the section_tabs macro (ui/templates/components/ui.twig), which keeps each row's existing markup.
 *
 * Hrefs are relative to the UI base path (/ui). Icons are shown in navigation only.
 *
 * settings.js keeps its own copy of the five Global category keys and labels (its `categories` object), because it
 * switches those categories in place; keep the two in step.
 *
 */
declare(strict_types=1);

// Every list below is plain data; `chim` (the CHIM menus) is built from the hub, Roleplay and Settings lists after
// them, so each tab keeps one label, icon and href.
$navigation = [
    // The Configuration hub tabs: the router's list of /configuration?tab= keys (the CHIM menus below regroup them). Donor config_hub.php groups, labels, icons and order (HerikaServer 47eaae92), with one
    // Settings entry (the Global Settings page); Profiles, Narration and Player are in the `settings` list below.
    // Actions (the Action Catalog page) keeps its chim name: it is not the donor's Action Editor. Locations and Animations have
    // no donor tab, so they follow the donor tabs. TTS Studio is a sub-tab of TTS (the `tts` row), so its pages mark TTS.
    // `entity` is the record type each tab opened in the old editor; CHIM NPCs still opens there (#entity/npc).
    'hub' => [
        ['key' => 'settings', 'label' => 'Settings', 'items' => [
            ['key' => 'settings', 'icon' => '🌐', 'label' => 'Settings', 'entity' => 'config', 'href' => '/configuration?tab=settings'],
            ['key' => 'npc', 'icon' => '🌟', 'label' => 'CHIM NPCs', 'entity' => 'npc', 'href' => '/configuration?tab=npc#entity/npc'],
            ['key' => 'serverplugins', 'icon' => '🧩', 'label' => 'Server Plugins', 'entity' => 'game-file', 'href' => '/configuration?tab=serverplugins'],
            // Triggers, saved NPC scripts and what runs now (automations.twig); it moved here from the Control Panel.
            ['key' => 'automations', 'icon' => '🔁', 'label' => 'Automations', 'href' => '/configuration?tab=automations'],
        ]],
        ['key' => 'ai-voice', 'label' => 'AI & Voice', 'items' => [
            ['key' => 'llm', 'icon' => '🧠', 'label' => 'LLM', 'entity' => 'llm-connector', 'href' => '/configuration?tab=llm'],
            ['key' => 'ttscfg', 'icon' => '🔊', 'label' => 'TTS', 'entity' => 'tts-connector', 'href' => '/configuration?tab=ttscfg'],
            ['key' => 'sttcfg', 'icon' => '🎤', 'label' => 'STT', 'entity' => 'stt-connector', 'href' => '/configuration?tab=sttcfg'],
            ['key' => 'ittcfg', 'icon' => '🖼️', 'label' => 'ITT', 'entity' => 'itt-connector', 'href' => '/configuration?tab=ittcfg'],
            ['key' => 'musiccfg', 'icon' => '🎵', 'label' => 'Music', 'entity' => 'music-connector', 'href' => '/configuration?tab=musiccfg'],
            ['key' => 'keys', 'icon' => '🔑', 'label' => 'API Keys', 'entity' => 'api-badge', 'href' => '/configuration?tab=keys'],
        ]],
        ['key' => 'world-behavior', 'label' => 'World & Behavior', 'items' => [
            ['key' => 'npcbio', 'icon' => '📇', 'label' => 'NPC Biographies', 'entity' => 'biography-template', 'href' => '/configuration?tab=npcbio'],
            ['key' => 'oghma', 'icon' => '📜', 'label' => 'Oghma Infinium', 'entity' => 'oghma-custom', 'href' => '/configuration?tab=oghma'],
            ['key' => 'items', 'icon' => '📖', 'label' => 'Items', 'entity' => 'item-descriptions', 'href' => '/configuration?tab=items'],
            ['key' => 'animations', 'icon' => '🎭', 'label' => 'Animations', 'entity' => 'animations', 'href' => '/configuration?tab=animations'],
            ['key' => 'actions', 'icon' => '⚔️', 'label' => 'Actions', 'entity' => 'actions', 'href' => '/configuration?tab=actions'],
            ['key' => 'prompts', 'icon' => '💬', 'label' => 'Prompts Manager', 'entity' => 'prompts', 'href' => '/configuration?tab=prompts'],
            ['key' => 'locations', 'icon' => '📍', 'label' => 'Locations', 'entity' => 'locations', 'href' => '/configuration?tab=locations'],
            ['key' => 'factions', 'icon' => '🛡️', 'label' => 'Factions', 'entity' => 'factions', 'href' => '/configuration?tab=factions'],
        ]],
    ],

    // The Settings sections: the five Global categories (settings_tab), then Profiles, Narrators and Player, which are
    // their own pages (`page`). The CHIM menus show the categories and Profiles in their Settings group, Narrators under
    // Roleplay's Characters and Player under Roleplay's Playthrough.
    // The category keys stay as they were so saved links keep working; Voice, Memory and Lore were merged into
    // Conversations, Context & Memory and World & Lore, and ui/public/index.php redirects their old links.
    'settings' => [
        // Common holds the starred settings (ui.favorite_settings), shared with the in-game Settings window.
        ['key' => 'common', 'icon' => '⭐', 'label' => 'Common', 'href' => '/configuration?tab=settings&settings_tab=common'],
        ['key' => 'global-connectors', 'icon' => '🔌', 'label' => 'Models', 'href' => '/configuration?tab=settings&settings_tab=global-connectors'],
        ['key' => 'prompt-rechat', 'icon' => '🗨️', 'label' => 'Conversations', 'href' => '/configuration?tab=settings&settings_tab=prompt-rechat'],
        ['key' => 'context-knowledge', 'icon' => '👁️', 'label' => 'Context & Memory', 'href' => '/configuration?tab=settings&settings_tab=context-knowledge'],
        ['key' => 'world', 'icon' => '🌍', 'label' => 'World & Lore', 'href' => '/configuration?tab=settings&settings_tab=world'],
        ['key' => 'profiles', 'icon' => '🗃️', 'label' => 'Profiles', 'href' => '/configuration?tab=profiles', 'page' => true, 'page_first' => true],
        ['key' => 'narration', 'icon' => '🗣️', 'label' => 'Narrators', 'href' => '/configuration?tab=narration', 'page' => true],
        ['key' => 'player', 'icon' => '🎮', 'label' => 'Player', 'href' => '/configuration?tab=player', 'page' => true],
    ],

    // The Control Panel row: the donor control_panel.php groups and order. The bare Control Panel opens Request Logs.
    'control' => [
        ['key' => 'diagnostics', 'label' => 'Diagnostics', 'items' => [
            ['key' => 'srvlogs', 'icon' => '🌲', 'label' => 'Server Logs', 'href' => '/?section=control&tab=srvlogs'],
            ['key' => 'requests', 'icon' => '🔍', 'label' => 'Request Logs', 'href' => '/?section=control&tab=requests'],
            ['key' => 'oghmaaudit', 'icon' => '📖', 'label' => 'Oghma Audit', 'href' => '/?section=control&tab=oghmaaudit'],
            ['key' => 'oghmadynamic', 'icon' => '🌍', 'label' => 'Playthrough Oghma', 'href' => '/?section=control&tab=oghmadynamic'],
        ]],
        ['key' => 'monitoring', 'label' => 'Monitoring', 'items' => [
            ['key' => 'audit', 'icon' => '📊', 'label' => 'Cost Breakdown', 'href' => '/?section=control&tab=audit'],
            ['key' => 'responses', 'icon' => '💬', 'label' => 'Response Queue', 'href' => '/?section=control&tab=responses'],
        ]],
        ['key' => 'data-tools', 'label' => 'Data & Tools', 'items' => [
            ['key' => 'storage', 'icon' => '🗄️', 'label' => 'Manage Saves', 'href' => '/?section=control&tab=storage'],
            ['key' => 'cache', 'icon' => '🎼', 'label' => 'Audio Cache', 'href' => '/?section=control&tab=cache'],
            ['key' => 'database', 'icon' => '💾', 'label' => 'Database', 'href' => '/?section=control&tab=database'],
        ]],
    ],

    // The Roleplay tabs (the Playthrough section of the CHIM menus' Roleplay menu): donor events_memories_navigation.php groups, labels and icons. `aria` names each group's buttons.
    // A tab with a `gap` is not available yet; the page says why. The selected playthrough travels with every tab link.
    'roleplay' => [
        ['key' => 'activity-logs', 'label' => 'Activity & Logs', 'aria' => 'Activity and log pages', 'items' => [
            ['key' => 'events', 'icon' => '📝', 'label' => 'Events', 'href' => '/?section=roleplay&tab=events'],
            ['key' => 'responselog', 'icon' => '💬', 'label' => 'AI Responses', 'href' => '/?section=roleplay&tab=responselog'],
        ]],
        ['key' => 'memories-records', 'label' => 'Memories & Records', 'aria' => 'Memory and record pages', 'items' => [
            ['key' => 'memory', 'icon' => '🧠', 'label' => 'Memories', 'href' => '/?section=roleplay&tab=memory'],
            ['key' => 'diaries', 'icon' => '📔', 'label' => 'Diaries', 'href' => '/?section=roleplay&tab=diaries'],
            ['key' => 'bardsongs', 'icon' => '🎵', 'label' => 'Songs', 'href' => '/?section=roleplay&tab=bardsongs'],
            ['key' => 'soulgaze', 'icon' => '🖼️', 'label' => 'Soulgaze', 'href' => '/?section=roleplay&tab=soulgaze'],
        ]],
        ['key' => 'world-quests', 'label' => 'World & Quests', 'aria' => 'World and quest pages', 'items' => [
            ['key' => 'backgroundlife', 'icon' => '🗺️', 'label' => 'Background Life', 'href' => '/?section=roleplay&tab=backgroundlife'],
            ['key' => 'questgen', 'icon' => '🧭', 'label' => 'AI Quests', 'href' => '/?section=roleplay&tab=questgen', 'gap' => 'AI Quests are coming soon.', 'soon' => true],
        ]],
    ],

    // TTS sections: Connectors and Studio as sibling sub-tabs below the hub's TTS tab.
    'tts' => [
        ['key' => 'connectors', 'icon' => '🔌', 'label' => 'Connectors', 'href' => '/configuration?tab=ttscfg'],
        ['key' => 'studio', 'icon' => '📢', 'label' => 'Studio', 'href' => '/tts-studio'],
    ],

    // Voice Samples comes first. Provider tabs follow the TTS connector order and use ?tab= links, which
    // tts-studio-providers.js switches in place. `provider` tabs share the provider panel and start "Not checked".
    'studio' => [
        ['key' => 'samples', 'label' => 'Voice Samples', 'href' => '/tts-studio', 'status' => 'Local', 'status_class' => 'configured', 'title' => 'Voice samples stored on this server'],
        ['key' => 'pockettts', 'label' => 'PocketTTS', 'href' => '/tts-studio?tab=pockettts', 'status' => 'Not checked', 'status_class' => 'unconfigured', 'title' => 'PocketTTS server voices', 'provider' => true],
        ['key' => 'chatterbox', 'label' => 'Chatterbox', 'href' => '/tts-studio?tab=chatterbox', 'status' => 'Not checked', 'status_class' => 'unconfigured', 'title' => 'Chatterbox server voices', 'provider' => true],
        ['key' => 'xtts', 'label' => 'XTTS', 'href' => '/tts-studio?tab=xtts', 'status' => 'Not checked', 'status_class' => 'unconfigured', 'title' => 'XTTS server voices', 'provider' => true],
        ['key' => 'higgs', 'label' => 'Higgs TTS 3', 'href' => '/tts-studio?tab=higgs', 'status' => 'Not checked', 'status_class' => 'unconfigured', 'title' => 'Higgs TTS 3 reference voices', 'provider' => true],
        ['key' => 'omnivoice', 'label' => 'OmniVoice', 'href' => '/tts-studio?tab=omnivoice', 'status' => 'Not checked', 'status_class' => 'unconfigured', 'title' => 'OmniVoice language library voices', 'provider' => true],
        ['key' => 'cartesia', 'label' => 'Cartesia', 'href' => '/tts-studio?tab=cartesia', 'status' => 'Not checked', 'status_class' => 'unconfigured', 'title' => 'Cartesia cloned voices', 'provider' => true],
        ['key' => 'inworld', 'label' => 'Inworld', 'href' => '/tts-studio?tab=inworld', 'status' => 'Not checked', 'status_class' => 'unconfigured', 'title' => 'Inworld cloned voices', 'provider' => true],
        ['key' => 'fallbacks', 'label' => 'Fallback Voices', 'href' => '/tts-studio?tab=fallbacks', 'status' => 'Global', 'status_class' => 'configured', 'title' => 'Global race and gender voice fallbacks used by every TTS connector'],
        ['key' => 'fillers', 'label' => 'Filler Lines', 'href' => '/tts-studio/fillers', 'status' => 'Global', 'status_class' => 'configured', 'title' => 'Manage short hesitations while waiting for NPC replies', 'own_page' => true],
        ['key' => 'pronunciations', 'label' => 'Pronunciations', 'href' => '/tts-studio/pronunciations', 'status' => 'Global', 'status_class' => 'configured', 'title' => 'Global pronunciation dictionary applied to spoken audio for every TTS connector', 'own_page' => true],
    ],
];

// The CHIM menus: Home, every Roleplay tab and every Configuration hub tab, in sections (`chim`), each belonging to a
// top bar menu (`menu`): Roleplay or Settings. Control Panel is the third menu, built from `control`. The row under the
// bar (components/chim-nav.twig) shows the sections of the page's own menu; Roleplay shows all three of its sections
// (Playthrough, Characters, Places & Lore) on every Roleplay page. The hub,
// Roleplay and Settings lists above stay the routing source; this only regroups their items by key. `label` overrides
// the source label here only. Roleplay tabs are `scoped`: the selected playthrough travels with them. Player carries
// the playthrough entity so app.js marks it on the Player page.
$pick = static function (array $groups, array $keys, array $overrides = []) use (&$navigation): array {
    $source = [];
    foreach ($groups as $list) {
        foreach ($navigation[$list] as $entry) {
            foreach ($entry['items'] ?? [$entry] as $item) {
                $source[$item['key']] = $item;
            }
        }
    }
    $items = [];
    foreach ($keys as $key) {
        if (!isset($source[$key])) {
            throw new LogicException('ui/nav.php: the CHIM menus name an unknown tab: ' . $key);
        }
        $items[] = ($overrides[$key] ?? []) + $source[$key];
    }
    return $items;
};
$scoped = ['scoped' => true];
$categories = [];
foreach ($navigation['settings'] as $section) {
    if (!($section['page'] ?? false)) {
        $categories[$section['key']] = ['settings_section' => true];
    }
}
$navigation['chim'] = [
    // Home (the CHIM landing page, also the logo) opens the Roleplay menu; Player is the playthrough's own character.
    ['key' => 'playthrough', 'menu' => 'roleplay', 'label' => 'Playthrough', 'items' => array_merge(
        [['key' => 'home', 'icon' => '🏠', 'label' => 'Home', 'href' => '/?section=home']],
        $pick(['settings'], ['player'], ['player' => ['entity' => 'playthrough']]),
        $pick(['roleplay'],
            ['events', 'responselog', 'memory', 'diaries', 'bardsongs', 'backgroundlife', 'soulgaze', 'questgen'],
            ['events' => $scoped, 'responselog' => $scoped, 'memory' => $scoped,
                'diaries' => ['label' => 'Diaries'] + $scoped, 'bardsongs' => $scoped, 'questgen' => $scoped, 'backgroundlife' => $scoped, 'soulgaze' => $scoped])
    )],
    ['key' => 'characters', 'menu' => 'roleplay', 'label' => 'Characters', 'items' => $pick(['hub', 'settings'],
        ['npc', 'narration', 'npcbio', 'factions'])],
    ['key' => 'world', 'menu' => 'roleplay', 'label' => 'Places & Lore', 'items' => $pick(['hub'],
        ['oghma', 'items', 'animations', 'actions', 'locations'])],
    // The five Global categories (tabs of /configuration?tab=settings): settings.js switches them in place on the
    // Settings page, finding them by data-settings-section. Profiles (named setting overrides) is its own page after them.
    ['key' => 'settings', 'menu' => 'settings', 'label' => 'Settings', 'items' => $pick(['settings'], [...array_keys($categories), 'profiles'], $categories)],
    ['key' => 'ai-voice', 'menu' => 'settings', 'label' => 'AI & Voice', 'items' => $pick(['hub'],
        ['llm', 'ttscfg', 'sttcfg', 'ittcfg', 'musiccfg', 'keys'])],
    // Prompts Manager, Server Plugins and Automations: their own small section, so the Settings bar fits two lines on a laptop.
    ['key' => 'tools', 'menu' => 'settings', 'label' => 'Tools', 'items' => $pick(['hub'], ['prompts', 'serverplugins', 'automations'])],
];

$navigation['chim'] = array_values(array_filter($navigation['chim'], static fn (array $section): bool => $section['items'] !== []));

// The top bar's menus in bar order (components/top-nav.twig), each with its icon and sections. The "Pages" menu of
// narrow screens lists the same sections in the same order.
$navigation['menus'] = [];
foreach ([
    'roleplay' => ['label' => 'Roleplay', 'icon' => '🐉'],
    'settings' => ['label' => 'Settings', 'icon' => '⚙️'],
    'control' => ['label' => 'Control Panel', 'icon' => '🛠️'],
] as $key => $menu) {
    $sections = $key === 'control'
        ? $navigation['control']
        : array_values(array_filter($navigation['chim'], static fn (array $section): bool => $section['menu'] === $key));
    $navigation['menus'][] = $menu + ['key' => $key, 'sections' => $sections];
}

return $navigation;
