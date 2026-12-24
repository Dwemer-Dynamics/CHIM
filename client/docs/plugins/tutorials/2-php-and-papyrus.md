# Tutorial 2: PHP and Papyrus

You build **Tavern Tunes**. NPCs who can play an instrument play a tune when the player asks. The
model picks the style and how long they play. You get:

- an action with typed arguments: a `style` from a list and a `duration` in seconds;
- a Papyrus handler that reads those arguments in game;
- a setting the player changes on Server Plugins and in game, and a page of your own;
- a **Tunes** tab in CHIM's NPC editor that loads and saves per-NPC data through your own routes;
- an `npc.saved` handler that reacts to the user's NPC edits without looping.

Do [Tutorial 1](1-content-only.md) first if you have never linked or packed a plugin.

## 1. Write the skeleton

In the DwemerDistro WSL distro (`wsl -d DwemerAI4Skyrim3`):

```text
php /opt/chim/bin/plugins.php new tavern-tunes --with action,page,npc_tab /mnt/c/Mods
```

This writes `C:\Mods\tavern-tunes\` with `build.ps1`, a cover picture and a working skeleton. Replace
the files below with this tutorial's. Delete what Tavern Tunes does not use: `migrations/`,
`web/style.css` and `src/TavernTunesAction.php`. It keeps its data on the NPC, not in a table.
The skeleton's `CHIM/Plugins/tavern-tunes/README.md` ships in the mod: write your own text there
(what the plugin does for players), or delete it.

```text
tavern-tunes/
  CHIM/Plugins/tavern-tunes/
    plugin.json
    src/TavernTunesPlugin.php
    src/PlayTuneAction.php
    web/index.php            the plugin's page
    web/npc.php              the Tunes tab
  Scripts/Source/TavernTunesChim.psc
  TavernTunes.esp            made in the Creation Kit
  build.ps1
```

## 2. plugin.json

```json
{
  "$schema": "https://raw.githubusercontent.com/Dwemer-Dynamics/CHIM/dev/client/docs/plugins/plugin.schema.json",
  "id": "tavern-tunes",
  "name": "Tavern Tunes",
  "version": "0.1.0",
  "description": "NPCs who can play an instrument play a tune when asked, in a style and for as long as the model picks.",
  "api": "^1.0.0",
  "requires": {"game_files": ["TavernTunes.esp"]},
  "entry": "TavernTunes\\TavernTunesPlugin",
  "autoload": {"psr-4": {"TavernTunes\\": "src/"}},
  "hooks": ["dialogue.context.sections", "plugin.action.completed", "npc.saved"],
  "settings": {
    "announce": {"type": "boolean", "default": true, "label": "Show A Notification When A Tune Starts",
      "group": "Tunes"}
  },
  "actions": {
    "PlayTune": {
      "cooldown_seconds": 300,
      "available_to": ["npc", "follower"],
      "game": {"script": "TavernTunesChim"}
    }
  },
  "page": {"title": "Tavern Tunes", "url": "web/index.php", "icon": "🎵"},
  "npc_tab": {"title": "Tunes", "url": "web/npc.php", "icon": "🎵"}
}
```

- `hooks` lists every hook the code uses. `action()` uses `dialogue.context.sections`. `pack` fails
  when one is missing.
- `actions.PlayTune.game.script` names the Papyrus script whose `OnChimAction` runs the action.
- `settings` is the only place the setting is declared. chim draws it on the plugin's Server Plugins
  card and in the in-game Plugins window, in a **Tunes** section. Labels and groups are in Title Case,
  or `pack` warns.
- `page` is the page **Open** shows on Server Plugins. `npc_tab` is the tab in the NPC editor.

## 3. The action

`src/PlayTuneAction.php`:

```php
<?php

/**
 * The PlayTune action: an NPC who can play (see the Tunes tab) plays a tune in a style, for a number of seconds.
 */
declare(strict_types=1);

namespace TavernTunes;

use Chim\Managers\PluginManager\Api\ActionArgument;
use Chim\Managers\PluginManager\Api\ActionCall;
use Chim\Managers\PluginManager\Api\ActionContract;
use Chim\Managers\PluginManager\Api\ActionOutcome;
use Chim\Managers\PluginManager\Api\ActionProvider;
use Chim\Managers\PluginManager\Api\Payload\ContextSectionsPayload;
use Chim\Managers\PluginManager\Api\PluginContext;

final class PlayTuneAction implements ActionProvider {
    public function __construct(private readonly PluginContext $context) {
    }

    public function name(): string {
        return 'PlayTune';
    }

    /**
     * Two typed arguments the model fills in: the style (one of three) and the length in seconds (10 to 120).
     */
    public function declaration(): ActionContract {
        return ActionContract::server('PlayTune', [
            ActionArgument::enum('style', true, 'The kind of tune to play.', ['cheerful', 'sad', 'martial']),
            ActionArgument::integer('duration', false, 'How long to play, in seconds.', 10, 120, 30),
        ]);
    }

    /**
     * Offers the action only to NPCs whose Tunes tab says they can play.
     */
    public function description(ContextSectionsPayload $context): ?string {
        $npc = $context->npcCharacterId;
        if ($npc === null || ($this->context->npcData($npc)['plays'] ?? false) !== true) {
            return null;
        }

        return 'Play a tune on your instrument when someone asks for music.';
    }

    /**
     * Accepts the checked arguments; they and the announce setting reach OnChimAction as argsJson.
     */
    public function execute(ActionCall $call): ActionOutcome {
        return ActionOutcome::accepted(null, ['announce' => (bool) $this->context->setting('announce')]);
    }
}
```

- `ActionArgument::enum($name, $required, $instruction, $options, $default)` and
  `ActionArgument::integer($name, $required, $instruction, $min, $max, $default)` declare typed
  arguments. The model writes them; CHIM checks type, options and range before `execute()` runs. A
  value out of range refuses the action, with a log line.
- `description()` returning null hides the action from this NPC on this line.
- `execute()` must be quick: the game waits. The checked arguments plus the outcome's data (at most
  8 entries, 1 KiB) become `argsJson` in game.

More: [server-api.md](../server-api.md#actions), [actions.md](../actions.md#arguments-the-model-fills-in).

## 4. The entry class

`src/TavernTunesPlugin.php`:

```php
<?php

/**
 * Tavern Tunes: the PlayTune action, the Tunes tab's routes and an npc.saved handler.
 */
declare(strict_types=1);

namespace TavernTunes;

use Chim\Lib\Logger;
use Chim\Managers\PluginManager\Api\Hooks;
use Chim\Managers\PluginManager\Api\Payload\ActionCompletedPayload;
use Chim\Managers\PluginManager\Api\Payload\ApiResponse;
use Chim\Managers\PluginManager\Api\Payload\NpcSavedEvent;
use Chim\Managers\PluginManager\Api\PluginContext;
use Chim\Managers\PluginManager\Api\PluginInterface;
use Chim\Managers\PluginManager\Api\PluginRegistrar;
use Chim\Managers\PluginManager\Api\PluginRoute;

final class TavernTunesPlugin implements PluginInterface {
    private const STYLES = ['cheerful', 'sad', 'martial'];

    public function register(PluginRegistrar $registrar): void {
        $context = $registrar->context();

        $registrar->action(new PlayTuneAction($context));
        $registrar->filter(Hooks::PLUGIN_ACTION_COMPLETED, fn (ActionCompletedPayload $done) => $this->afterTune($context, $done));
        $registrar->route('GET', 'npc/{characterId}', fn (PluginRoute $route) => new ApiResponse(200, self::tunes($context, (int) $route->parameters['characterId'])));
        $registrar->route('PUT', 'npc/{characterId}', fn (PluginRoute $route) => $this->saveTunes($context, $route));
        $registrar->on(Hooks::NPC_SAVED, fn (NpcSavedEvent $saved) => $this->learnFromOccupation($context, $saved));
    }

    /**
     * Returns an NPC's tune settings, with the defaults filled in.
     *
     * @return array{plays: bool, style: string}
     */
    private static function tunes(PluginContext $context, int $characterId): array {
        $data = $context->npcData($characterId);

        return ['plays' => ($data['plays'] ?? false) === true, 'style' => (string) ($data['style'] ?? 'cheerful')];
    }

    /**
     * Saves the Tunes tab: {"plays": true, "style": "sad"}.
     */
    private function saveTunes(PluginContext $context, PluginRoute $route): ApiResponse {
        $body = $route->json();
        if (!is_bool($body['plays'] ?? null) || !in_array($body['style'] ?? null, self::STYLES, true)) {
            return new ApiResponse(400, ['error' => 'Send {"plays": true or false, "style": "cheerful", "sad" or "martial"}.']);
        }
        $characterId = (int) $route->parameters['characterId'];
        $data = ['plays' => $body['plays'], 'style' => $body['style']] + $context->npcData($characterId);
        if (!$context->setNpcData($characterId, $data)) {
            return new ApiResponse(409, ['error' => 'The NPC is missing, or a save was loaded meanwhile. Reload the tab.']);
        }

        return new ApiResponse(200, self::tunes($context, $characterId));
    }

    /**
     * When the user gives an NPC an occupation with "bard" in it, marks the NPC as one who plays.
     *
     * It acts only when the occupation changed, writes only when "plays" is not set yet, and writes with
     * setNpcData(), which sends no npc.saved. So it never loops.
     */
    private function learnFromOccupation(PluginContext $context, NpcSavedEvent $saved): void {
        if (!in_array('occupation', $saved->fields, true)) {
            return;
        }
        $data = $context->npcData($saved->characterId);
        if (array_key_exists('plays', $data)) {
            return;
        }
        $occupation = (string) ($context->core()->npcs()->get($saved->characterId)['occupation'] ?? '');
        if (stripos($occupation, 'bard') !== false) {
            $context->setNpcData($saved->characterId, ['plays' => true] + $data);
        }
    }

    /**
     * Logs a tune the game could not play.
     */
    private function afterTune(PluginContext $context, ActionCompletedPayload $done): ActionCompletedPayload {
        if ($done->action === 'PlayTune' && $done->status !== 'succeeded') {
            $context->log(Logger::INFO, "PlayTune ended as {$done->status}: {$done->detail}");
        }

        return $done;
    }
}
```

- `npcData()` and `setNpcData()` keep your data on the NPC, in your own key. It follows saves and
  loads by itself.
- Routes answer at `/api/v1/plugin/tavern-tunes/<path>`. `{characterId}` is a variable part.
- `npc.saved` is a deferred event: it runs in the plugin-events worker, usually a few seconds after the save
  (longer while another background job is running).
  `fields` lists the NPC fields that changed (`occupation`, `npc_static_bio`, `appearance`,
  `speechstyle`, `plugins_data`, ...).

**Avoid loops.** `npc.saved` fires for the NPC editor's Save, the edit API, MCP edits and
another plugin's `core()->profiles()->update()`. Your own `profiles()->update()` is not sent
back to you. Two plugins can still answer each other's saves, so:

- return at once unless a field you watch is in `fields`;
- write only when the value really changes;
- keep your own data in `setNpcData()`: it does not send `npc.saved`.

## 5. The plugin page

`web/index.php`:

```php
<?php

/**
 * Tavern Tunes's page (Server Plugins → Open). The settings are not here: chim draws them from plugin.json.
 */
declare(strict_types=1);
?>
<p>Mark the NPCs who can play on the <strong>Tunes</strong> tab of the NPC editor.</p>
<p>Change <strong>Show A Notification When A Tune Starts</strong> on this plugin's card, or in game in
<strong>Plugins</strong> from the CHIM menu.</p>
```

The page is for your own UI. It needs no settings form: chim draws every `settings` entry of
`plugin.json` on the plugin's Server Plugins card and in the in-game Plugins window, from the same
declaration ([layout.md](../layout.md#one-declaration-two-forms)).

## 6. The NPC editor tab

`web/npc.php`:

```php
<?php

/**
 * The Tunes tab in chim's NPC editor: loads and saves the open NPC's tune settings through the plugin's own routes.
 */
declare(strict_types=1);

use Chim\Managers\PluginManager\Api\PluginWebRequest;

/** @var PluginWebRequest $web */

$characterId = (int) ($_GET['character_id'] ?? 0);
$h = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
if ($characterId < 1) {
    echo '<p class="muted">Open an NPC in the NPC editor to use this tab.</p>';
    return;
}
?>
<section class="tavern-tunes-npc" data-api-base="<?= $h($web->apiBase) ?>" data-character-id="<?= $characterId ?>">
    <label><input type="checkbox" data-plays> Can play an instrument</label>
    <label>Favourite style
        <select data-style>
            <option value="cheerful">Cheerful</option>
            <option value="sad">Sad</option>
            <option value="martial">Martial</option>
        </select>
    </label>
    <button type="button" data-save>Save</button>
    <span data-status role="status"></span>
</section>
<script>
(() => {
    const root = document.querySelector('.tavern-tunes-npc');
    const url = root.dataset.apiBase + 'npc/' + root.dataset.characterId;
    const plays = root.querySelector('[data-plays]');
    const style = root.querySelector('[data-style]');
    const status = root.querySelector('[data-status]');
    fetch(url, {headers: {Accept: 'application/json'}})
        .then((response) => response.json())
        .then((data) => { plays.checked = data.plays; style.value = data.style; });
    root.querySelector('[data-save]').addEventListener('click', async () => {
        const response = await fetch(url, {
            method: 'PUT',
            headers: {'Content-Type': 'application/json', Accept: 'application/json'},
            body: JSON.stringify({plays: plays.checked, style: style.value}),
        });
        const answer = await response.json().catch(() => ({}));
        status.textContent = response.ok ? 'Saved.' : 'Not saved: ' + (answer.error || response.status);
    });
})();
</script>
```

- The editor opens the tab with `?character_id=<id>`, inside chim's page shell.
- The editor's own **Save** does not save your tab. The tab saves through your routes.
- `$web->apiBase` is a path, such as `/chim/api/v1/plugin/tavern-tunes/`. The browser calls it on the
  address it already uses, so the tab works from any machine that reaches the server. Never write a
  host such as `127.0.0.1` into a page. The rules for calling routes are in
  [author-kit.md](../author-kit.md#call-your-routes-from-a-page).

## 7. The Papyrus handler

`Scripts/Source/TavernTunesChim.psc`:

```papyrus
Scriptname TavernTunesChim Hidden
{Game half of Tavern Tunes: plays the PlayTune action.}

; Called by chim.dll for each PlayTune the server accepted (plugin.json actions.PlayTune.game.script).
; argsJson is like {"style":"sad","duration":45,"announce":true}.
Function OnChimAction(String requestId, String asAction, Actor akActor, ObjectReference akTarget, Float value, String argsJson) Global
    If asAction != "PlayTune"
        CHIM_API.CompleteRequest(requestId, "skipped", "unknown action")
        Return
    EndIf
    String style = CHIM_API.GetArgString(argsJson, "style")
    Int duration = CHIM_API.GetArgInt(argsJson, "duration", 30)
    If CHIM_API.GetArgBool(argsJson, "announce", True)
        Debug.Notification(akActor.GetDisplayName() + " plays a " + style + " tune.")
    EndIf
    ; TODO: start your instrument idle or music here.
    CHIM_API.CompleteRequest(requestId, "succeeded", "playing " + style + " for " + duration + " seconds")
    Utility.Wait(duration as Float)
    ; TODO: stop the idle or music here.
EndFunction
```

- `GetArgString`, `GetArgInt`, `GetArgFloat` and `GetArgBool` read one top-level value of
  `argsJson`. The number versions take a default for a missing value.
- Call `CompleteRequest` exactly once, with `succeeded`, `failed`, `skipped` or `unknown`. Its result
  reaches `plugin.action.completed` on the server. Report before a long wait.

## 8. Check, link and test

```text
php /opt/chim/bin/plugins.php pack /mnt/c/Mods/tavern-tunes/CHIM/Plugins/tavern-tunes
php /opt/chim/bin/plugins.php link /mnt/c/Mods/tavern-tunes/CHIM/Plugins/tavern-tunes
```

- `pack` must end with `"warnings": []`. A hook used but not in `hooks` fails it.
- While linked, PHP and `web/` files reload on the next request. A change to `plugin.json` links the
  folder again by itself. Papyrus needs a compile and a save load. The full list is in
  [author-kit.md](../author-kit.md#link-dev-mode).

Try the tab: open **Roleplay > Characters > CHIM NPCs** (`<ApiUrl>/ui/configuration?tab=npc`), open
an NPC, and use **Tunes** after the core tabs. Tick **Can play** and save.

## 9. Build, install and enable

From Windows PowerShell in `C:\Mods\tavern-tunes`:

```text
.\build.ps1 -ModFolder "<MO2 folder>\mods\Tavern Tunes" -Compile -CompilerPath "<Skyrim>\Papyrus Compiler\PapyrusCompiler.exe" -ImportDirs "<CHIM mod folder>\Source\Scripts;<Skyrim>\Data\Scripts\Source;<Skyrim>\Data\Source\Scripts"
```

`build.ps1` runs `pack`, compiles the Papyrus, and copies the plugin folder, the `.pex` files and the
`.esp` into the MO2 mod. Where to get `CHIM_API.psc`: [author-kit.md](../author-kit.md#get-the-api-files).

1. Run `php /opt/chim/bin/plugins.php unlink tavern-tunes` so the game's copy runs.
2. Tick the mod and `TavernTunes.esp` in MO2. Start Skyrim through SKSE.
3. CHIM uploads the plugin on connect. Open **Settings > Tools > Server Plugins**
   (`<ApiUrl>/ui/configuration?tab=serverplugins`). The card should say **Enabled**; switch it on if
   you turned it off. **Settings** on the card shows the setting; **Open** shows your page. In game,
   **Plugins** in the CHIM menu shows the same setting.
4. Ask an NPC who plays for a sad song.

## 10. Logs

| Log | Where | Look for |
|---|---|---|
| chim's log | `/opt/chim-runtime/log/php-errors.log` in WSL, or Server Logs (`<ApiUrl>/ui/?section=control&tab=srvlogs`, view **Application**) | `[Plugin:tavern-tunes]` (your `$context->log()` lines), `[Plugins]` (hook errors, why a plugin was switched off) |
| Server Plugins card | `<ApiUrl>/ui/configuration?tab=serverplugins` | State, last error, problems |
| `chim.dll` log | `Documents\My Games\Skyrim Special Edition\SKSE\chim.log` | `plugin_scanned id=tavern-tunes`, `plugin_sync_done` |
| Papyrus log | `Documents\My Games\Skyrim Special Edition\Logs\Script\Papyrus.0.log` (`bEnableLogging=1` under `[Papyrus]` in `Skyrim.ini`) | Script errors |

```text
grep -E 'Plugin:tavern-tunes|\[Plugins\]' /opt/chim-runtime/log/php-errors.log | tail -20
```

Next: [Tutorial 3](3-translation.md) changes the language NPCs answer in.
