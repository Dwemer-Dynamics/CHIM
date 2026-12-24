<?php

/**
 * Runs the Slim/Twig administration UI under the application's /ui path.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\ConfigSetting;
use Chim\Lib\DashboardGlobalKeys;
use Chim\Managers\PluginManager\Api\PluginWebRequest;
use Chim\Managers\PluginManager\PluginHost;
use Chim\Managers\PluginManager\PluginManager;
use Chim\Managers\PluginManager\PluginSync;
use Chim\Managers\PluginManager\PluginWebFolder;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpNotFoundException;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Views\Twig;
use Slim\Views\TwigMiddleware;

require_once __DIR__ . '/../../vendor/autoload.php';

$requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '/ui/', PHP_URL_PATH);
$requestPath = is_string($requestPath) ? $requestPath : '/ui/';
$uiPosition = strpos($requestPath, '/ui');
$uiBasePath = $uiPosition === false ? '/ui' : substr($requestPath, 0, $uiPosition) . '/ui';
$applicationBasePath = $uiPosition === false ? '' : substr($requestPath, 0, $uiPosition);
$apiRootPath = rtrim($applicationBasePath, '/') . '/api/v1';
$apiBasePath = $apiRootPath . '/edit';
$ttsApiPath = $apiRootPath . '/tts';
$uiBasePath = rtrim($uiBasePath, '/');

$app = AppFactory::create();
$app->setBasePath($uiBasePath);

$twig = Twig::create(__DIR__ . '/../templates', ['cache' => false]);
// The enabled plugins with their page and web folder, from the compiled registry (no database read); the /plugin
// routes below serve them and the plugins' assets.
$pluginManager = PluginManager::createDefault();
$pluginPages = $pluginManager->loadRegistry()->pages($pluginManager->pluginsDirectory());
// Every tab list (top bar, CHIM row, hub, Settings, Control Panel, Roleplay, TTS and TTS Studio) lives in ui/nav.php.
// Templates draw it as `nav`; the router takes its valid tab keys from the same lists.
$navigation = require __DIR__ . '/../nav.php';
$twig->getEnvironment()->addGlobal('nav', $navigation);
// Presentation only: the top bar menu that holds a tab (components/top-nav.twig marks it and chim-nav.twig draws its
// pages): the `menu` of the nav.chim section that holds it, 'control' for a Control Panel tab, or null for a page
// with no tab (/entity/*).
$navMenuOf = static function (?string $current, bool $control) use ($navigation): ?string {
    if ($control) {
        return 'control';
    }
    foreach ($navigation['chim'] as $group) {
        if (in_array($current, array_column($group['items'], 'key'), true)) {
            return $group['menu'];
        }
    }
    return null;
};
// Distro Home (home.twig): the DwemerDistro dashboard on port 8081 of the host this page was loaded from,
// as connectors.js builds its LLM Studio link. The Host header is the browser's; only a plain host name or IP literal
// is used, otherwise the link points at this machine.
$distroHost = '127.0.0.1';
$requestHost = parse_url('http://' . (string) ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST);
if (is_string($requestHost) && preg_match('/^(?:[A-Za-z0-9](?:[A-Za-z0-9.-]{0,251}[A-Za-z0-9])?|\[[0-9A-Fa-f:.]+\])$/D', $requestHost) === 1) {
    $distroHost = $requestHost;
}
$twig->getEnvironment()->addGlobal('distro_home_url', 'http://' . $distroHost . ':8081/Dwemer-Dashboard/index.php');
// The distro assistant widget (components/distro-assistant.twig) on every page of both shells talks to these routes.
$twig->getEnvironment()->addGlobal('assistant_api_path', $apiRootPath . '/assistant');
// The search dialog (components/settings-search.twig) on every page of the HerikaServer shell reads these APIs.
$twig->getEnvironment()->addGlobal('search_api_base', $apiBasePath);
$twig->getEnvironment()->addGlobal('search_api_root', $apiRootPath);
$app->add(TwigMiddleware::create($app, $twig));

// Old bookmarks the UI still answers. Each redirects (302, Cache-Control: no-store) before any page is chosen; query
// arguments not named in the table travel along unchanged unless it says they are dropped.
//
//   Old URL                                                   Opens
//   /configuration?tab=settings&scope=profile|profiles        /configuration?tab=profiles, with a valid numeric profile=
//     [&profile=N]                                            kept (a malformed one is dropped) and profile_tab kept
//   /configuration?tab=settings&scope=npc&profile=N           /configuration?tab=profiles&profile=N (the retired
//     (N other than default)                                  Settings > NPC page opened for one profile)
//   /configuration?tab=settings&scope=npc [&profile_tab=C]    /configuration?tab=settings [&settings_tab=C]; an existing
//                                                             settings_tab wins over profile_tab
//   /configuration?tab=settings|profiles&profile=default      /configuration?tab=settings, the category kept as above
//   /configuration?tab=player_narration [&section=…]          tab=narration for section=narration, otherwise tab=player
//   /configuration?tab=narrator                               /configuration?tab=narration
//   /configuration?tab=narrators                              /configuration?tab=narration (playthrough, entity, view kept)
//   /configuration?tab=xtts                                   /tts-studio (arguments dropped)
//   /configuration?tab=playthrough|dbmgr                      /?section=control&tab=storage (arguments dropped)
//   /?section=control&tab=latency                             /?section=control&tab=requests (arguments dropped)
//   /?section=control&tab=automations                         /configuration?tab=automations (arguments dropped)
//   /?section=roleplay&tab=eventlog                           /?section=roleplay&tab=events (all kept)
//   /?section=roleplay&tab=adventure                          /?section=roleplay&tab=events&view=adventure (all kept)
//   /?section=roleplay&tab=quests                             /configuration?tab=player#active-quests (arguments dropped)
//   /?section=roleplay&tab=books [&playthrough=P]             /configuration?tab=player[&playthrough=P]#player-books (a valid
//                                                             playthrough kept; offset and record dropped)
//
// Hash links (#entity/<name>, #setting-profile-…, #narration-inline) never reach the server: app.js, chim-shell.js,
// settings-page.js and the page scripts resolve them in the browser.
$legacyRedirect = static function (ServerRequestInterface $request) use ($uiBasePath): ?string {
    $query = $request->getQueryParams();
    $path = $request->getUri()->getPath();
    $tab = $query['tab'] ?? null;
    $onConfiguration = $path === $uiBasePath . '/configuration';
    // Settings are Global first: named profiles have their own page, tab=profiles with an optional numeric profile=.
    // The retired Settings > NPC page (tab=settings&scope=npc) and the profile=default alias open Global Settings,
    // which shows any kept NPC exceptions.
    if ($onConfiguration && in_array($tab, ['settings', 'profiles'], true)) {
        $scope = $query['scope'] ?? null;
        $profile = $query['profile'] ?? null;
        $legacyScope = $tab === 'settings' && in_array($scope, ['profile', 'profiles'], true);
        $npcProfile = $tab === 'settings' && $scope === 'npc' && $profile !== null && $profile !== 'default';
        $npcDefaults = $tab === 'settings' && $scope === 'npc';
        $defaultAlias = $profile === 'default';
        // Old scope=profile(s) and numeric NPC-section links open the named Profiles page with their selection,
        // list page and category; a malformed profile value is dropped, so the page opens its first profile.
        // NPC Defaults links open Global Settings in the category they named (profile_tab on the old page).
        if ($legacyScope || $npcProfile || $npcDefaults || $defaultAlias) {
            $rest = array_diff_key($query, ['tab' => true, 'scope' => true, 'profile' => true, 'profile_tab' => true]);
            $category = $query['settings_tab'] ?? $query['profile_tab'] ?? null;
            $destination = ['tab' => 'settings'] + (is_string($category) ? ['settings_tab' => $category] : []) + $rest;
            if ($profile !== 'default' && ($npcProfile || !$npcDefaults)) {
                $valid = is_string($profile) && preg_match('/^[1-9][0-9]{0,9}$/', $profile) === 1 && (int) $profile <= 2147483647;
                $destination = ['tab' => 'profiles'] + ($valid ? ['profile' => $profile] : [])
                    + array_diff_key($query, ['tab' => true, 'scope' => true, 'profile' => true]);
            }
            return $uiBasePath . '/configuration?' . http_build_query($destination, '', '&', PHP_QUERY_RFC3986);
        }
    }
    // Voice, Memory and Lore were merged into Conversations, Context & Memory and World & Lore (ui/nav.php); their old
    // Global and profile category links open the category that now holds those settings. A row fragment is kept by the browser.
    $mergedCategories = ['voice' => 'prompt-rechat', 'ai-memory' => 'context-knowledge', 'lore' => 'world'];
    foreach (['settings' => 'settings_tab', 'globals' => 'settings_tab', 'profiles' => 'profile_tab'] as $categoryTab => $parameter) {
        $category = $query[$parameter] ?? null;
        if ($onConfiguration && $tab === $categoryTab && is_string($category) && isset($mergedCategories[$category])) {
            return $uiBasePath . '/configuration?' . http_build_query([$parameter => $mergedCategories[$category]] + $query, '', '&', PHP_QUERY_RFC3986);
        }
    }
    // Retired configuration tabs open the fixed pages that replaced them.
    if ($onConfiguration && in_array($tab, ['player_narration', 'narrator', 'narrators', 'xtts', 'playthrough', 'dbmgr'], true)) {
        if ($tab === 'xtts') {
            // TTS Studio has no per-provider tabs to select, and the donor hub never named one.
            return $uiBasePath . '/tts-studio';
        }
        if ($tab === 'playthrough' || $tab === 'dbmgr') {
            // The donor's playthrough saves and database manager both sit behind Playthrough Management, which makes and
            // restores playthrough copies; it offers no cleanup, full backup, database import or database restore.
            return $uiBasePath . '/?section=control&tab=storage';
        }
        if ($tab === 'narrators') {
            // The retired Narrators hub tab: its directory and entity pages are Settings > Narration now, with
            // the same playthrough and entity arguments.
            return $uiBasePath . '/configuration?' . http_build_query(['tab' => 'narration'] + array_diff_key($query, ['tab' => true]), '', '&', PHP_QUERY_RFC3986);
        }
        // The combined Player & Narration shell: section=narration opens Narration, any other section Player.
        $section = 'player';
        if ($tab === 'narrator' || ($query['section'] ?? null) === 'narration') {
            $section = 'narration';
        }
        $destination = ['tab' => $section] + array_diff_key($query, ['tab' => true, 'section' => true]);
        return $uiBasePath . '/configuration?' . http_build_query($destination, '', '&', PHP_QUERY_RFC3986);
    }
    // The retired Latency tab: its bookmarks open Request Logs, which still records every model call. Its own
    // limit/reply parameters mean nothing there, so they are dropped.
    if (in_array($path, [$uiBasePath, $uiBasePath . '/'], true)
        && ($query['section'] ?? null) === 'control' && $tab === 'latency') {
        return $uiBasePath . '/?section=control&tab=requests';
    }
    // Automations moved from the Control Panel to Configuration's Settings group; its old view argument means nothing there.
    if (in_array($path, [$uiBasePath, $uiBasePath . '/'], true)
        && ($query['section'] ?? null) === 'control' && $tab === 'automations') {
        return $uiBasePath . '/configuration?tab=automations';
    }
    if (in_array($path, [$uiBasePath, $uiBasePath . '/'], true)
        && ($query['section'] ?? null) === 'roleplay' && $tab === 'eventlog') {
        $query['tab'] = 'events';
        return $uiBasePath . '/?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }
    // The retired Adventure Log tab: it is now the Adventure subtab of Events. Its playthrough, clock, month,
    // date, day and offset arguments mean the same there, so every argument travels along.
    if (in_array($path, [$uiBasePath, $uiBasePath . '/'], true)
        && ($query['section'] ?? null) === 'roleplay' && $tab === 'adventure') {
        $destination = ['section' => 'roleplay', 'tab' => 'events', 'view' => 'adventure']
            + array_diff_key($query, ['section' => true, 'tab' => true, 'view' => true]);
        return $uiBasePath . '/?' . http_build_query($destination, '', '&', PHP_QUERY_RFC3986);
    }
    // The retired Active Quests tab: the loaded save's quests are on Home (a short card) and on Settings > Player
    // (the full list). The journal is read from the loaded save only, so a playthrough argument means nothing there.
    if (in_array($path, [$uiBasePath, $uiBasePath . '/'], true)
        && ($query['section'] ?? null) === 'roleplay' && $tab === 'quests') {
        return $uiBasePath . '/configuration?tab=player#active-quests';
    }
    // The retired Books tab: the playthrough's book reads are a section of Settings > Player now. A valid playthrough
    // ID still selects that playthrough there; the old page and open-record arguments have no meaning on Player.
    if (in_array($path, [$uiBasePath, $uiBasePath . '/'], true)
        && ($query['section'] ?? null) === 'roleplay' && $tab === 'books') {
        $playthrough = $query['playthrough'] ?? null;
        $valid = is_string($playthrough)
            && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $playthrough) === 1;
        $destination = ['tab' => 'player'] + ($valid ? ['playthrough' => strtolower($playthrough)] : []);
        return $uiBasePath . '/configuration?' . http_build_query($destination, '', '&', PHP_QUERY_RFC3986) . '#player-books';
    }
    return null;
};

// The pages, one entry each. /configuration pages are chosen by ?tab= and the root pages by ?section= (no section is
// Home); anything else, every /entity/* URL included, is the existing editor (app.twig). Hub tabs and their labels are
// in ui/nav.php. An entry may name:
//   no_store   the page can hold the current load session or a token, so the browser must not cache it;
//   loader     the one data read the page needs, from $dataLoaders below;
//   connector  the connector menu's entity, title and description.
$configurationPages = [
    'settings' => ['template' => 'settings.twig'],
    'globals' => ['template' => 'settings.twig'],
    'profiles' => ['template' => 'settings.twig'],
    // Settings › Player: the page can contain the current load session.
    'player' => ['template' => 'app.twig', 'no_store' => true, 'loader' => 'playerDiary'],
    // Settings › Narration: the directory and entity pages are routed by narrators-roster.js from the query.
    'narration' => ['template' => 'narration.twig'],
    'keys' => ['template' => 'keys.twig', 'no_store' => true],
    'serverplugins' => ['template' => 'plugins.twig'],
    'automations' => ['template' => 'automations.twig'],
    'llm' => ['template' => 'connectors.twig', 'connector' => ['entity' => 'llm-connector', 'title' => 'LLM Connectors', 'description' => 'Language model connectors for NPC replies and tasks']],
    'ttscfg' => ['template' => 'tts-connectors.twig', 'connector' => ['entity' => 'tts-connector', 'title' => 'TTS Connectors', 'description' => 'Text-to-speech connectors for NPC voices']],
    'sttcfg' => ['template' => 'connectors.twig', 'connector' => ['entity' => 'stt-connector', 'title' => 'STT Connectors', 'description' => 'Speech-to-text connectors for the player\'s microphone']],
    'ittcfg' => ['template' => 'itt-connector.twig', 'connector' => ['entity' => 'itt-connector', 'title' => 'ITT Connectors', 'description' => 'Image-to-text connectors for Soulgaze and vision']],
    'musiccfg' => ['template' => 'connectors.twig', 'connector' => ['entity' => 'music-connector', 'title' => 'Music Connectors', 'description' => 'Music connectors for bard songs']],
    'npcbio' => ['template' => 'biographies.twig'],
    'oghma' => ['template' => 'knowledge.twig'],
    'items' => ['template' => 'descriptions.twig'],
    'animations' => ['template' => 'animations.twig', 'loader' => 'gestureCatalog'],
    'actions' => ['template' => 'action-catalog.twig', 'loader' => 'actionCatalog'],
    'prompts' => ['template' => 'prompts-manager.twig', 'loader' => 'promptCatalog'],
    'locations' => ['template' => 'locations.twig'],
    'factions' => ['template' => 'factions.twig'],
];
$sectionPages = [
    'home' => ['template' => 'home.twig', 'loader' => 'versions'],
    'roleplay' => ['template' => 'roleplay.twig', 'loader' => 'requestedDiary'],
    'control' => ['template' => 'control.twig', 'loader' => 'audioCache'],
];
// The existing editor: CHIM NPCs (the Configuration landing page), /entity/* and every unknown route.
$editorPage = ['template' => 'app.twig', 'loader' => 'npcDiary'];

// The data a page reads while it renders, by name. Each gets the request and the route facts the page was chosen
// with, and returns the template variables it sets plus no_store when its result must not be cached. A loader that
// does not apply to this URL (another tab of the same page) returns no variables.
// $localBrowser is always true (LocalAccess): every page works from any machine that reaches the server.
$localBrowser = static fn (): bool => \Chim\Lib\LocalAccess::allows($_SERVER);
$dataLoaders = [
    // CHIM Diaries: offered to any browser, only for the active
    // playthrough's current load; an earlier playthrough (any ?playthrough=) never opens the database here.
    'requestedDiary' => static function (ServerRequestInterface $request, array $route) use ($localBrowser): array {
        if ($route['roleplay_tab'] !== 'diaries' || $route['roleplay_scope_present']) {
            return [];
        }
        $requestedDiary = ['local' => $localBrowser()];
        if ($requestedDiary['local']) {
            try {
                \Chim\Core\DbManager\Database::boot();
                $activeSession = \Chim\Core\Entities\System\Playthrough::findActiveSession();
                $requestedDiary['playthrough_id'] = $activeSession['playthrough_id'] ?? null;
                $requestedDiary['session_id'] = $activeSession['session_id'] ?? null;
            } catch (\Throwable) {
                // No database: the page says diaries cannot be read now instead of offering a request.
                $requestedDiary['unavailable'] = true;
            }
            // Production capability: this build writes after_wait/after_sleep entries, so the panel lists them too.
            $requestedDiary['include_automatic'] = \Chim\Lib\ServerBuild::TIME_SKIP_NEARBY === true;
        }
        return ['vars' => ['requested_diary' => $requestedDiary]];
    },
    // Player diary (Settings › Player): the active playthrough and its load session, as for CHIM Diaries above.
    // player_name is the configured fallback for that same Player page (PlayerName::configured()).
    'playerDiary' => static function () use ($localBrowser): array {
        $playerDiary = ['state' => 'remote'];
        $playerName = '';
        if ($localBrowser()) {
            $playerName = \Chim\Lib\PlayerName::configured();
            try {
                \Chim\Core\DbManager\Database::boot();
                $activeSession = \Chim\Core\Entities\System\Playthrough::findActiveSession();
                $playerDiary['playthrough_id'] = $activeSession['playthrough_id'] ?? null;
                $playerDiary['session_id'] = $activeSession['session_id'] ?? null;
                $playerDiary['state'] = $playerDiary['playthrough_id'] !== null && $playerDiary['session_id'] !== null ? 'local-active' : 'inactive';
            } catch (\Throwable) {
                // No database: the panel says the diary cannot be read now instead of offering a request.
                $playerDiary = ['state' => 'unavailable'];
            }
        }
        return ['vars' => ['player_diary' => $playerDiary, 'player_name' => $playerName]];
    },
    // Home's version line, as CHIM 3 showed it: this server's version and release date, and the plugin version the
    // game last sent with plugins/sync (SKSE writes it as 4.0.0.0; a zero fourth part is dropped), else N/A.
    'versions' => static function (): array {
        $pluginVersion = 'N/A';
        try {
            Database::boot();
            $stored = ConfigSetting::readValues([PluginSync::REPORTED_DLL_KEY])[PluginSync::REPORTED_DLL_KEY] ?? null;
            if (is_string($stored) && $stored !== '') {
                $pluginVersion = preg_replace('/^(\d+\.\d+\.\d+)\.0$/D', '$1', $stored) ?? $stored;
            }
        } catch (\Throwable) {
            // No database: the plugin version is not known.
        }
        return ['vars' => ['server_version' => \Chim\Lib\ServerBuild::PRODUCT_VERSION,
            'server_release_date' => \Chim\Lib\ServerBuild::RELEASE_DATE, 'plugin_version' => $pluginVersion]];
    },
    // Read cache metadata only when the cache tab is open.
    'audioCache' => static function (ServerRequestInterface $request, array $route) use ($localBrowser): array {
        if ($route['control_tab'] !== 'cache') {
            return [];
        }
        $audioCache = ['state' => 'remote'];
        if ($localBrowser()) {
            $audioCache = \Chim\Drivers\Tts\Storage\AudioCacheInventory::scan(
                \Chim\Drivers\Tts\Storage\AudioCache::getDefaultDirectory()
            );
        }
        return ['vars' => ['audio_cache' => $audioCache], 'no_store' => true];
    },
    // The NPC editor needs the current load only for automatic-diary consent.
    'npcDiary' => static function (ServerRequestInterface $request, array $route) use ($localBrowser): array {
        if ($route['route_entity'] !== 'npc' && $route['config_tab'] !== 'npc') {
            return [];
        }
        $npcDiary = ['state' => 'remote'];
        if ($localBrowser()) {
            try {
                \Chim\Core\DbManager\Database::boot();
                $activeSession = \Chim\Core\Entities\System\Playthrough::findActiveSession();
                $npcDiary = ['state' => 'inactive'];
                if (isset($activeSession['playthrough_id'], $activeSession['session_id'])) {
                    $npcDiary = [
                        'state' => 'local-active',
                        'playthrough_id' => $activeSession['playthrough_id'],
                        'session_id' => $activeSession['session_id'],
                    ];
                }
            } catch (\Throwable) {
                $npcDiary = ['state' => 'unavailable'];
            }
        }
        return ['vars' => ['npc_diary' => $npcDiary], 'no_store' => true];
    },
    // Animations (World & Behavior): one bounded read of the global gesture catalog, only for this page. The page is
    // grouped by cue key in alphabetical order with stock records first inside each cue.
    // A failed read is "unavailable", which the page shows apart from a catalog that has no rows.
    'gestureCatalog' => static function (): array {
        $gestureCatalog = ['state' => 'unavailable', 'cues' => [], 'totals' => [], 'capped' => false];
        try {
            \Chim\Core\DbManager\Database::boot();
            $variants = \Chim\Core\Entities\System\GestureVariant::all();
            $cues = [];
            $totals = ['cues' => 0, 'variants' => count($variants), 'offered' => 0, 'editor_id' => 0, 'event_only' => 0,
                'equivalent' => 0, 'absent' => 0, 'qualified' => 0, 'enabled' => 0, 'playable' => 0, 'chosen' => 0];
            foreach ($variants as $variant) {
                $cue = $variant->getCueKey();
                $match = $variant->getRecordMatch();
                $status = $variant->getQualificationStatus();
                $row = [
                    'donor_row' => $variant->getDonorRow(),
                    'identity' => $variant->getDonorIdentity(),
                    'event' => $variant->getDonorEvent(),
                    'match' => $match,
                    'editor_id' => $variant->getRecordEditorId(),
                    'plugin' => $variant->getPlugin(),
                    'form_id' => $variant->getLocalFormId(),
                    'conditions' => $variant->getRecordConditions(),
                    'status' => $status,
                    'note' => $variant->getQualificationNote(),
                    'enabled' => $variant->isEnabled(),
                    // The author switched this variant away from its stock default; the page lists it as Manual.
                    'chosen' => $variant->hasChoice(),
                    'can_enable' => $variant->canEnable(),
                    'playable' => $variant->isPlayable(),
                ];
                $cues[$cue] ??= ['key' => $cue, 'category' => null, 'offered' => false, 'variants' => []];
                if ($row['can_enable']) {
                    $cues[$cue]['category'] = \Chim\Managers\DialogueManager\ResolvedGesture::categoryLabel($cue);
                }
                $cues[$cue]['offered'] = $cues[$cue]['offered'] || $row['playable'];
                $cues[$cue]['variants'][] = $row;
                if (isset($totals[$match])) {
                    $totals[$match]++;
                }
                $totals['qualified'] += $status === \Chim\Core\Entities\System\GestureVariant::STATUS_QUALIFIED ? 1 : 0;
                $totals['enabled'] += $row['enabled'] ? 1 : 0;
                $totals['playable'] += $row['playable'] ? 1 : 0;
                $totals['chosen'] += $row['chosen'] ? 1 : 0;
            }
            $packs = [];
            foreach (\Chim\Core\Entities\System\GesturePack::clips() as $clip) {
                $cue = $clip['category'];
                $packs[$clip['mod']] = true;
                $cues[$cue] ??= ['key' => $cue, 'offered' => false, 'variants' => []];
                $cues[$cue]['category'] = \Chim\Managers\DialogueManager\ResolvedGesture::categoryLabel($cue);
                $cues[$cue]['offered'] = $cues[$cue]['offered'] || $clip['enabled'];
                $cues[$cue]['variants'][] = $clip + [
                    'identity' => 'custom:' . $clip['id'], 'can_enable' => true, 'chosen' => false,
                    'playable' => $clip['enabled'], 'plugin' => null, 'form_id' => null, 'editor_id' => null,
                    'status' => 'pending', 'match' => 'clip', 'event' => $clip['id'],
                ];
                $totals['variants']++;
                $totals['enabled'] += (int) $clip['enabled'];
                $totals['playable'] += (int) $clip['enabled'];
            }
            ksort($cues, SORT_STRING);
            $totals['cues'] = count($cues);
            $totals['offered'] = count(array_filter($cues, static fn (array $cue): bool => $cue['offered']));
            $gestureCatalog = [
                'state' => $cues === [] ? 'empty' : 'ok',
                'presets' => \Chim\Core\Entities\System\GesturePack::presets(),
                'packs' => array_keys($packs),
                'cues' => array_values($cues),
                'totals' => $totals,
                // all() stops at MAX_VARIANTS, so a full read may be missing rows; the page says so.
                'capped' => count($variants) >= \Chim\Core\Entities\System\GestureVariant::MAX_VARIANTS,
            ];
        } catch (\Throwable) {
            // No database or no catalog table: the page says the catalog cannot be read now.
        }
        return ['vars' => ['gesture_catalog' => $gestureCatalog]];
    },
    // Read-only; only this page reads the installed plugins.
    'actionCatalog' => static fn (): array => ['vars' => [
        'action_catalog' => \Chim\Managers\ActionsManager\ActionCatalog::forInstallation()->read(),
    ]],
    // Read-only shipped templates; edit permission is asked of /api/v1/prompt-templates by the page.
    'promptCatalog' => static fn (): array => ['vars' => [
        'prompt_catalog' => (new \Chim\Managers\PromptManager\PromptTemplateCatalog())->catalog(),
    ]],
];

$render = static function (
    ServerRequestInterface $request,
    ResponseInterface $response,
    array $arguments = []
) use ($twig, $apiBasePath, $apiRootPath, $uiBasePath, $navigation, $navMenuOf, $legacyRedirect, $configurationPages, $sectionPages, $editorPage, $dataLoaders, $pluginPages): ResponseInterface {
    $location = $legacyRedirect($request);
    if ($location !== null) {
        return $response->withStatus(302)
            ->withHeader('Location', $location)
            ->withHeader('Cache-Control', 'no-store');
    }
    $query = $request->getQueryParams();
    $path = $request->getUri()->getPath();
    $tab = $query['tab'] ?? null;
    $section = $query['section'] ?? null;
    $onConfiguration = $path === $uiBasePath . '/configuration';
    $onRoot = in_array($path, [$uiBasePath, $uiBasePath . '/'], true);

    // Only the bare dashboard entry opens setup. Explicit Home and deep links always stay reachable.
    if ($onRoot && $query === [] && \Chim\Lib\LocalAccess::allows($request->getServerParams())) {
        try {
            Database::boot();
            if (ConfigSetting::isStored('internal.quickstart.pending')) {
                return $response->withStatus(302)
                    ->withHeader('Location', $uiBasePath . '/?section=home&quickstart=1')
                    ->withHeader('Cache-Control', 'no-store');
            }
        } catch (Throwable) {
            // Home can still display diagnostics while the database is unavailable or being installed.
        }
    }
    // Choose the page. Every other route, including an unknown section or tab, falls back to the existing editor, and
    // its hub section is Configuration.
    $page = $editorPage;
    $currentSection = 'configuration';
    if ($onConfiguration && is_string($tab) && isset($configurationPages[$tab])) {
        $page = $configurationPages[$tab];
    } elseif ($onRoot && $section === null) {
        $page = $sectionPages['home'];
        $currentSection = 'home';
    } elseif ($onRoot && is_string($section) && isset($sectionPages[$section])) {
        $page = $section === 'home' && ($query['quickstart'] ?? null) === '1'
            ? ['template' => 'quickstart.twig', 'no_store' => true]
            : $sectionPages[$section];
        $currentSection = $section;
    }
    $template = $page['template'];
    $connectorPage = $page['connector'] ?? null;

    $settingsPage = null;
    if ($onConfiguration && $tab === 'profiles') {
        $settingsPage = 'profiles';
    } elseif ($onConfiguration && in_array($tab, ['settings', 'globals'], true)) {
        $settingsPage = 'globals';
    }
    $keysPage = $onConfiguration && $tab === 'keys';
    // The Control Panel tabs, keyed, from nav.control in ui/nav.php (which also holds their groups and order).
    $controlTabs = array_column(array_merge(...array_column($navigation['control'], 'items')), null, 'key');
    // Bare Control Panel opens the ported Request Logs; Server Logs stays reachable through its own tab link.
    $controlTab = is_string($tab) && isset($controlTabs[$tab]) ? $tab : 'requests';
    // The Roleplay tabs, keyed, from nav.roleplay in ui/nav.php.
    $roleplayTabs = array_column(array_merge(...array_column($navigation['roleplay'], 'items')), null, 'key');
    $roleplayTab = is_string($tab) && isset($roleplayTabs[$tab]) ? $tab : 'events';
    $roleplayScope = $query['playthrough'] ?? null;
    // Any playthrough key, even empty, "0" or an array, makes the page historical, so CHIM Diaries never offers a request.
    $roleplayScopePresent = array_key_exists('playthrough', $query);
    // The existing editor's first placeholder names what its URL opens; app.js then loads the entity itself.
    $routeEntity = $arguments['entity'] ?? null;
    if ($routeEntity !== null) {
        $loadingLabel = $routeEntity === 'npc' ? 'Loading NPCs…' : 'Loading records…';
    } elseif ($section !== null) {
        $loadingLabel = 'Loading…';
    } elseif ($tab === 'player') {
        $loadingLabel = 'Loading player…';
    } else {
        $loadingLabel = $tab === null || $tab === 'npc' ? 'Loading NPCs…' : 'Loading records…';
    }
    // Presentation only: the Configuration hub tab this URL opens, so the server marks it before any script runs.
    // Page scripts may still re-mark it; app.js corrects it when a legacy #entity hash opens another editor.
    $configTab = null;
    if ($onConfiguration) {
        // Profiles, Narration and Player are Settings sections, so the outer Settings tab stays marked on their pages.
        if ($settingsPage !== null || in_array($tab, ['player', 'narration'], true)) {
            $configTab = 'settings';
        } elseif ($tab === null) {
            $configTab = 'npc';
        } elseif (in_array($tab, array_column(array_merge(...array_column($navigation['hub'], 'items')), 'key'), true)) {
            // Any other hub tab of nav.hub in ui/nav.php marks itself.
            $configTab = $tab;
        }
    }
    // Presentation only: the CHIM row marks this page's Settings section (settings.js re-marks global categories).
    $settingsSection = null;
    if ($settingsPage === 'profiles') {
        $settingsSection = $settingsPage;
    } elseif ($settingsPage === 'globals') {
        $requestedCategory = $query['settings_tab'] ?? null;
        // The Global categories are the nav.settings sections that are not pages of their own (ui/nav.php).
        $settingsCategories = array_column(array_filter($navigation['settings'], static fn (array $section): bool => !($section['page'] ?? false)), 'key');
        // Without a category the page opens the first one, as settings.js does.
        $settingsSection = in_array($requestedCategory, $settingsCategories, true)
            ? $requestedCategory : $settingsCategories[0];
    } elseif ($onConfiguration && in_array($tab, ['player', 'narration'], true)) {
        $settingsSection = $tab;
    }

    // Presentation only: the tab this page shows in the top bar menus and the CHIM row (components/chim-nav.twig).
    // Home, the Roleplay or Control Panel tab, the Settings section (a Global category, Profiles, Narrators or Player),
    // else the Configuration hub tab; none on /entity/* (app.js marks it there).
    if ($currentSection === 'home') {
        $navCurrent = 'home';
    } elseif ($currentSection === 'roleplay') {
        $navCurrent = $roleplayTab;
    } elseif ($currentSection === 'control') {
        $navCurrent = $controlTab;
    } else {
        $navCurrent = $settingsSection ?? $configTab;
    }

    // The page's own data read, if it has one; it may also forbid caching.
    $loaded = ['vars' => []];
    if (isset($page['loader'])) {
        $loaded = $dataLoaders[$page['loader']]($request, [
            'route_entity' => $routeEntity,
            'config_tab' => $configTab,
            'control_tab' => $controlTab,
            'roleplay_tab' => $roleplayTab,
            'roleplay_scope_present' => $roleplayScopePresent,
        ]);
    }
    if (($page['no_store'] ?? false) || ($loaded['no_store'] ?? false)) {
        $response = $response->withHeader('Cache-Control', 'no-store');
    }
    return $twig->render($response, $template, ($loaded['vars'] ?? []) + [
        'global_api_path' => $keysPage ? $uiBasePath . '/global-keys' : '',
        'global_csrf' => $keysPage ? DashboardGlobalKeys::token($request->getServerParams()) : '',
        'api_base_path' => $apiBasePath,
        'api_root_path' => $apiRootPath,
        'ui_base_path' => $uiBasePath,
        'request_path' => (string) $path,
        'current_section' => $currentSection,
        'config_tab' => $configTab,
        'loading_label' => $loadingLabel,
        'settings_page' => $settingsPage,
        'settings_section' => $settingsSection,
        'nav_current' => $navCurrent,
        'nav_menu' => $navMenuOf($navCurrent, $currentSection === 'control'),
        'knowledge_catalog_page' => ($query['view'] ?? null) === 'catalog-admin',
        'knowledge_authored_page' => ($query['view'] ?? null) === 'authored-admin',
        'knowledge_dynamic_page' => ($query['view'] ?? null) === 'dynamic',
        'knowledge_gameplay_page' => ($query['view'] ?? null) === 'gameplay',
        // Dynamic Oghma's list: what was learned (the default) or the rumors made, one per happening.
        'knowledge_rumors_list' => ($query['view'] ?? null) === 'gameplay' && ($query['list'] ?? null) === 'rumors',
        'player_page' => $onConfiguration && $tab === 'player',
        'embedded' => $onConfiguration && $tab === 'player' && ($query['ingame'] ?? null) === '1',
        'player_name' => '',
        'music_models' => ($connectorPage['entity'] ?? null) === 'music-connector' ? \Chim\Core\Entities\System\MusicConnector::MODELS : [],
        'connector_entity' => $connectorPage['entity'] ?? null,
        'connector_title' => $connectorPage['title'] ?? null,
        'connector_description' => $connectorPage['description'] ?? null,
        'connector_tab' => $connectorPage === null ? null : $tab,
        'control_tabs' => $controlTabs,
        'control_tab' => $controlTab,
        'roleplay_tab' => $roleplayTab,
        // The selected subtab of Events: Events (inspection, the default) or Adventure (the story by day).
        'event_log_view' => $roleplayTab === 'events' && ($query['view'] ?? null) === 'adventure' ? 'adventure' : 'events',
        'roleplay_scope' => is_string($roleplayScope) ? $roleplayScope : null,
        'roleplay_scope_present' => $roleplayScopePresent,
        'roleplay_title' => $roleplayTabs[$roleplayTab]['label'],
        'roleplay_gap' => $roleplayTabs[$roleplayTab]['gap'] ?? null,
        'action_catalog' => null,
        'prompt_catalog' => null,
        'narrators_view' => null,
        'narration' => [],
        'requested_diary' => [],
        'gesture_catalog' => null,
        'player_diary' => [],
        'audio_cache' => null,
        'npc_diary' => [],
        // The enabled plugins' tabs in the NPC editor, in load order; npc-editor.js adds the NPC's character id.
        'plugin_npc_tabs' => array_values(array_filter(array_map(static fn (string $id, array $plugin): ?array => $plugin['npc_tab'] === null ? null : [
            'id' => $id,
            'plugin' => $plugin['name'],
            'title' => $plugin['npc_tab']['title'],
            'icon' => $plugin['npc_tab']['icon'],
            'url' => $uiBasePath . '/plugin/' . $id . '/web/' . $plugin['npc_tab']['url'],
        ], array_keys($pluginPages), $pluginPages))),
    ]);
};

// The TTS Studio is its own page with its own script, apart from the entity editor (app.js).
$renderStudio = static function (
    ServerRequestInterface $request,
    ResponseInterface $response
) use ($twig, $ttsApiPath, $apiBasePath, $uiBasePath, $navigation, $navMenuOf): ResponseInterface {
    $template = match ($request->getUri()->getPath()) {
        $uiBasePath . '/tts-studio/pronunciations' => 'pronunciations.twig',
        $uiBasePath . '/tts-studio/fillers' => 'tts-fillers.twig',
        default => 'tts-studio.twig',
    };
    // The Voice Management tab opened by /tts-studio?tab=...; tts-studio-providers.js switches tabs in place after that.
    $studioTab = (string) ($request->getQueryParams()['tab'] ?? 'samples');
    // Every nav.studio tab but those with a page of their own (Pronunciations) is a ?tab= of /tts-studio (ui/nav.php).
    $studioTabs = array_column(array_filter($navigation['studio'], static fn (array $item): bool => !($item['own_page'] ?? false)), 'key');
    return $twig->render($response, $template, [
        'studio_tab' => in_array($studioTab, $studioTabs, true) ? $studioTab : 'samples',
        'tts_api_path' => $ttsApiPath,
        'api_base_path' => $apiBasePath,
        'ui_base_path' => $uiBasePath,
        // TTS Studio is a sub-tab of TTS: the hub marks TTS and the TTS row marks Studio.
        'config_tab' => 'ttscfg',
        'nav_current' => 'ttscfg',
        'nav_menu' => $navMenuOf('ttscfg', false),
    ]);
};

// A plugin's web folder (web/) at /plugin/<id>/web/<path>, any method. Static files are sent with their type; a .php
// file runs with $web (PluginWebRequest) and $context, the context its routes get, and answers whatever it likes: a
// whole HTML page, JSON, a redirect, the result of a form POST. A folder serves its index.php or index.html.
// PluginWebFolder keeps every path inside the folder. When the URL is the manifest "page", its frame applies:
// "shell" (the default: the page shell around the page's HTML) or "none" (the page is the whole document); any other
// URL is sent as it is. Only a 200 HTML answer is framed. A disabled plugin's URLs answer 404.
$renderPluginWeb = static function (
    ServerRequestInterface $request,
    ResponseInterface $response,
    array $arguments
) use ($twig, $pluginPages, $apiRootPath, $uiBasePath, $navMenuOf): ResponseInterface {
    $id = (string) $arguments['id'];
    $path = (string) ($arguments['path'] ?? '');
    $plugin = $pluginPages[$id] ?? null;
    $folder = $plugin === null ? null : PluginWebFolder::open($plugin['directory'], $plugin['web']);
    $found = $folder?->resolve($path);
    $base = $uiBasePath . '/plugin/' . $id . '/web/';
    if ($folder === null || $found === null) {
        $response->getBody()->write('Page not found.');
        return $response->withStatus(404)->withHeader('Content-Type', 'text/plain; charset=utf-8');
    }
    // A folder asked without its closing slash (the web root included) moves to it, so its index's relative links work.
    if (isset($found['folder']) || !isset($arguments['path'])) {
        $query = $request->getUri()->getQuery();
        $folderPath = trim($path, '/') === '' ? '' : trim($path, '/') . '/';
        return $response->withStatus(302)->withHeader('Location', $base . $folderPath . ($query === '' ? '' : '?' . $query));
    }

    // The manifest page gives the frame and the title when its url leads to this file.
    $page = null;
    $candidate = $plugin['page'];
    if ($candidate !== null) {
        $target = $folder->resolve($candidate['url']);
        if ($target !== null && isset($target['folder'])) {
            $target = $folder->resolve($candidate['url'] . '/');
        }
        if ($target !== null && ($target['file'] ?? null) === $found['file']) {
            $page = $candidate;
        }
    }
    // The manifest npc_tab is shown inside the core NPC editor: always in the page shell, without menus or page head.
    $npcTab = null;
    if ($page === null && $plugin['npc_tab'] !== null) {
        $target = $folder->resolve($plugin['npc_tab']['url']);
        if ($target !== null && isset($target['folder'])) {
            $target = $folder->resolve($plugin['npc_tab']['url'] . '/');
        }
        if ($target !== null && ($target['file'] ?? null) === $found['file']) {
            $npcTab = $plugin['npc_tab'];
            $page = ['title' => $npcTab['title'], 'url' => $npcTab['url'], 'frame' => 'shell', 'icon' => $npcTab['icon']];
        }
    }
    $frame = $page['frame'] ?? 'none';
    $navCurrent = 'serverplugins';
    $urls = [
        'id' => $id,
        'name' => $plugin['name'],
        'version' => $plugin['version'],
        'base' => $base,
        'api_base' => $apiRootPath . '/plugin/' . $id . '/',
        'assets_base' => $uiBasePath . '/plugin/' . $id . '/assets/',
        'ui_base' => $uiBasePath,
    ];
    $variables = [
        'plugin' => ['id' => $id, 'name' => $plugin['name'], 'version' => $plugin['version']],
        'page' => $page ?? ['title' => $plugin['name'], 'frame' => 'none'],
        'plugin_urls' => $urls,
        'ui_base_path' => $uiBasePath,
        'api_root_path' => $apiRootPath,
        'current_section' => 'configuration',
        'config_tab' => null,
        'nav_current' => $navCurrent,
        'nav_menu' => $navMenuOf($navCurrent, false),
        // Server Plugins → Open frames the page under its own menus (chim_embed=1): the shell then draws no menus.
        'embedded' => $npcTab !== null || ($request->getQueryParams()['chim_embed'] ?? null) === '1',
        'npc_tab' => $npcTab !== null,
    ];

    if (!PluginWebFolder::isPhp($found['file'])) {
        // A framed file changes with chim's top bar, so its ETag (the file's own hash) is not offered for revalidation.
        $fileRequest = $frame === 'none' ? $request : $request->withoutHeader('If-None-Match');
        $answer = $folder->sendFile($found['file'], $fileRequest, $response);
    } else {
        $host = PluginHost::shared();
        $context = $host->contextOf($id);
        if ($context === null) {
            $error = "Plugin '{$id}' could not load: " . ($host->lastFailure() ?? 'it was switched off.');
            return $twig->render($response->withStatus(503), 'plugin-page-error.twig', ['error' => $error] + $variables);
        }
        $web = new PluginWebRequest(
            $id,
            $plugin['name'],
            $plugin['version'],
            $found['path'],
            $page,
            $request,
            $base,
            $urls['api_base'],
            $urls['assets_base'],
            $uiBasePath,
            $context,
            static fn (): string => $twig->fetch('components/plugin-nav.twig', $variables)
        );
        try {
            $answer = $folder->runPhp($found['file'], $web, $context, $response);
        } catch (\Throwable $exception) {
            $error = $exception::class . ': ' . $exception->getMessage();
            $host->reportFailure($id, 'web ' . $found['path'], $error);
            return $twig->render($response->withStatus(500), 'plugin-page-error.twig', ['error' => $error] + $variables);
        }
        if (!$answer->hasHeader('Cache-Control')) {
            $answer = $answer->withHeader('Cache-Control', 'no-store');
        }
    }

    $type = $answer->getHeaderLine('Content-Type');
    $isHtml = $type === '' || str_starts_with(strtolower($type), 'text/html');
    if ($frame === 'none' || $answer->getStatusCode() !== 200 || !$isHtml) {
        return $answer;
    }
    // Framed: chim's document around the page's HTML, keeping the other headers the page set (cookies, for one).
    // A fresh body: the page's own answer was written into the stream $response shares.
    $framed = $twig->render(
        $response->withBody((new StreamFactory())->createStream())->withHeader('Cache-Control', 'no-store'),
        'plugin-web-shell.twig',
        ['body' => (string) $answer->getBody()] + $variables
    );
    foreach ($answer->getHeaders() as $name => $values) {
        if (!in_array(strtolower($name), ['content-type', 'content-length', 'etag', 'cache-control'], true)) {
            $framed = $framed->withHeader($name, $values);
        }
    }
    return $framed;
};

$app->get('', $render);
$app->get('/', $render);
$app->get('/configuration', $render);
$app->get('/entity/{entity}', $render);
$app->get('/entity/{entity}/new', $render);
$app->get('/tts-studio', $renderStudio);
$app->get('/tts-studio/pronunciations', $renderStudio);
$app->get('/tts-studio/fillers', $renderStudio);
$app->any('/plugin/{id:[a-z][a-z0-9-]*}/web[/{path:.*}]', $renderPluginWeb);
$app->post('/global-keys', [DashboardGlobalKeys::class, 'respond']);
$app->get('/assets/key-icons/{provider:[a-z-]+}.png', static function (
    ServerRequestInterface $request,
    ResponseInterface $response,
    array $arguments
): ResponseInterface {
    $provider = $arguments['provider'];
    if (!in_array($provider, ['cartesia', 'deepgram', 'elevenlabs', 'google', 'groq',
        'inworld', 'nano-gpt', 'openai', 'openrouter', 'ploofy', 'replicate'], true)) {
        return $response->withStatus(404);
    }
    $icon = file_get_contents(__DIR__ . '/../assets/key-icons/' . $provider . '.png');
    if ($icon === false) {
        return $response->withStatus(404);
    }
    $response->getBody()->write($icon);
    return $response->withHeader('Content-Type', 'image/png')->withHeader('Cache-Control', 'public, max-age=3600')
        ->withHeader('X-Content-Type-Options', 'nosniff');
});
// Bundled HerikaServer race art for NPC cards. app.js maps races onto these names.
$app->get('/assets/npc-races/{race:[a-z]+}.png', static function (
    ServerRequestInterface $request,
    ResponseInterface $response,
    array $arguments
): ResponseInterface {
    $race = $arguments['race'];
    if (!in_array($race, ['argonian', 'breton', 'highelf', 'khajit', 'orc'], true)) {
        return $response->withStatus(404);
    }
    $path = __DIR__ . '/../assets/npc-races/' . $race . '.png';
    $image = is_file($path) ? file_get_contents($path) : false;
    if ($image === false) {
        return $response->withStatus(404);
    }
    $response->getBody()->write($image);
    return $response->withHeader('Content-Type', 'image/png')->withHeader('Cache-Control', 'public, max-age=3600')
        ->withHeader('X-Content-Type-Options', 'nosniff');
});
// Every other UI asset: a file under ui/assets with a type listed in $assetTypes, addressed by its path there
// (/assets/app.css, /assets/lib/dom.js). There is no list to edit when a file is added.
//
// This is a security boundary. A request path is only served when:
//   - every segment is letters, digits, "_", "-" and ".", and starts with neither "." nor nothing, so "..", hidden
//     files, empty segments, backslashes, drive letters, absolute paths, encoded separators and NUL never match;
//   - its extension is in $assetTypes, which also gives the Content-Type (unknown types and directories are 404);
//   - realpath() of the file lies inside realpath(ui/assets), so a symbolic link cannot lead outside it.
// The flat names the templates have always used for files in subfolders stay as aliases: an exact name in
// $assetAliases (fixed paths, the STT test clip being the API's own fixture) or a prefix in $assetPrefixes that stands
// for a folder. A prefixed name is resolved only when no file of that name sits in ui/assets itself.
$assetRoot = realpath(__DIR__ . '/../assets');
$assetTypes = [
    'css' => 'text/css; charset=utf-8',
    'js' => 'application/javascript; charset=utf-8',
    'png' => 'image/png',
    'jpg' => 'image/jpeg',
    'webp' => 'image/webp',
    'ttf' => 'font/ttf',
    'ico' => 'image/x-icon',
    'wav' => 'audio/wav',
];
$assetAliases = [
    'stt-test.wav' => __DIR__ . '/../../api/v1/speech/fixtures/stt-test.wav',
    // The Background Life map (roleplay-bgl.js), the HerikaServer data/maps/Map_of_Skyrim.png.
    'bgl-skyrim-map.png' => __DIR__ . '/../assets/maps/skyrim.png',
    // Shared design tokens (ui/assets/css/tokens.css), under the flat name the shells link to.
    'tokens.css' => __DIR__ . '/../assets/css/tokens.css',
];
$assetPrefixes = [
    // HerikaServer 47eaae92 shell and API Keys styles (MIT, assets/herika/LICENSE-HerikaServer): herika-main.css.
    'herika-' => 'herika/',
    'llm-icon-' => 'herika/llm/',
    'connector-icon-' => 'connector-icons/',
    // Shared page library (ui/assets/lib, window.ChimUi): lib-dom.js.
    'lib-' => 'lib/',
];
$app->get('/assets/{path:.+}', static function (
    ServerRequestInterface $request,
    ResponseInterface $response,
    array $arguments
) use ($assetRoot, $assetTypes, $assetAliases, $assetPrefixes): ResponseInterface {
    $path = (string) ($arguments['path'] ?? '');
    $segments = '#^[A-Za-z0-9_-][A-Za-z0-9._-]*(?:/[A-Za-z0-9_-][A-Za-z0-9._-]*)*$#D';
    if ($assetRoot === false || preg_match($segments, $path) !== 1) {
        return $response->withStatus(404);
    }
    $extension = pathinfo($path, PATHINFO_EXTENSION);
    if (!isset($assetTypes[$extension])) {
        return $response->withStatus(404);
    }
    $file = $assetAliases[$path] ?? null;
    if ($file === null) {
        $relative = $path;
        if (!str_contains($path, '/') && !is_file($assetRoot . DIRECTORY_SEPARATOR . $path)) {
            foreach ($assetPrefixes as $prefix => $folder) {
                if (str_starts_with($path, $prefix)) {
                    $relative = $folder . substr($path, strlen($prefix));
                    break;
                }
            }
        }
        // Check the expanded path too: "lib-.hidden.js" must not reach lib/.hidden.js.
        if (preg_match($segments, $relative) !== 1) {
            return $response->withStatus(404);
        }
        $resolved = realpath($assetRoot . DIRECTORY_SEPARATOR . $relative);
        if ($resolved === false || !str_starts_with($resolved, $assetRoot . DIRECTORY_SEPARATOR)) {
            return $response->withStatus(404);
        }
        $file = $resolved;
    }
    $contents = is_file($file) ? file_get_contents($file) : false;
    if ($contents === false) {
        return $response->withStatus(404);
    }
    $response->getBody()->write($contents);
    return $response->withHeader('Content-Type', $assetTypes[$extension])->withHeader('X-Content-Type-Options', 'nosniff');
});

// An enabled plugin's assets/ folder, read-only at /plugin/<id>/assets/<path>, for its pages. The same rules as the core
// assets above keep a request inside that folder: plain segments only, then realpath() inside assets/. The ETag is the
// file's SHA-256, so a browser fetches a file again only after it changed.
$pluginAssetTypes = [
    'css' => 'text/css; charset=utf-8',
    'js' => 'application/javascript; charset=utf-8',
    'mjs' => 'application/javascript; charset=utf-8',
    'json' => 'application/json; charset=utf-8',
    'png' => 'image/png',
    'jpg' => 'image/jpeg',
    'jpeg' => 'image/jpeg',
    'gif' => 'image/gif',
    'webp' => 'image/webp',
    'svg' => 'image/svg+xml',
    'woff' => 'font/woff',
    'woff2' => 'font/woff2',
    'txt' => 'text/plain; charset=utf-8',
    'csv' => 'text/csv; charset=utf-8',
];
$app->get('/plugin/{id:[a-z][a-z0-9-]*}/assets/{path:.+}', static function (
    ServerRequestInterface $request,
    ResponseInterface $response,
    array $arguments
) use ($pluginPages, $pluginAssetTypes): ResponseInterface {
    $plugin = $pluginPages[(string) $arguments['id']] ?? null;
    $path = (string) ($arguments['path'] ?? '');
    $root = $plugin === null ? false : realpath($plugin['directory'] . '/assets');
    $file = $root === false || preg_match('#^[A-Za-z0-9_-][A-Za-z0-9._-]*(?:/[A-Za-z0-9_-][A-Za-z0-9._-]*)*$#D', $path) !== 1
        ? false
        : realpath($root . DIRECTORY_SEPARATOR . $path);
    if ($file === false || !str_starts_with($file, $root . DIRECTORY_SEPARATOR) || !is_file($file)) {
        return $response->withStatus(404);
    }
    $etag = '"' . hash_file('sha256', $file) . '"';
    $response = $response->withHeader('ETag', $etag)->withHeader('Cache-Control', 'no-cache')
        ->withHeader('X-Content-Type-Options', 'nosniff');
    if (in_array($etag, array_map('trim', explode(',', $request->getHeaderLine('If-None-Match'))), true)) {
        return $response->withStatus(304);
    }
    $contents = file_get_contents($file);
    if ($contents === false) {
        return $response->withStatus(404);
    }
    $response->getBody()->write($contents);
    $type = $pluginAssetTypes[strtolower(pathinfo($file, PATHINFO_EXTENSION))] ?? 'application/octet-stream';
    return $response->withHeader('Content-Type', $type);
});

try {
    $app->run();
} catch (HttpNotFoundException) {
    // An unknown UI URL answers 404, as a missing plugin page does, instead of an uncaught error (500).
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Page not found.';
}
