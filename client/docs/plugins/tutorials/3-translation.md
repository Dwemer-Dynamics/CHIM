# Tutorial 3: a language plugin

You build **Reply Language**. NPCs and the narrator answer in the language the player picks, and a
word list fixes words in every spoken line. It has two parts:

- a **prompt section** that asks the model to write in the target language;
- a **`dialogue.reply.text`** filter that fixes words in each line, fast and without a model.

It is a server half only: no ESP and no Papyrus.

## 1. Write the skeleton

In the DwemerDistro WSL distro (`wsl -d DwemerAI4Skyrim3`):

```text
php /opt/chim/bin/plugins.php new reply-language --with section /mnt/c/Mods
```

Replace `plugin.json` and `src/ReplyLanguagePlugin.php` with the files below. The skeleton's
`CHIM/Plugins/reply-language/README.md` ships in the mod: write your own text there (what the plugin
does for players), or delete it.

## 2. plugin.json

```json
{
  "$schema": "https://raw.githubusercontent.com/Dwemer-Dynamics/CHIM/dev/client/docs/plugins/plugin.schema.json",
  "id": "reply-language",
  "name": "Reply Language",
  "version": "0.1.0",
  "description": "NPCs and the narrator answer in the language you pick, with a word list for quick fixes.",
  "api": "^1.0.0",
  "entry": "ReplyLanguage\\ReplyLanguagePlugin",
  "autoload": {"psr-4": {"ReplyLanguage\\": "src/"}},
  "hooks": ["dialogue.context.sections", "dialogue.reply.text"],
  "settings": {
    "language": {"type": "string", "default": "German", "label": "Language NPCs Answer In"},
    "word_fixes": {
      "type": "text",
      "default": "Whiterun=Weißlauf\nRiften=Rifton",
      "label": "Word Fixes",
      "description": "One per line: wrong=right. Applied to every spoken line, whole words, any case."
    }
  }
}
```

`promptSection()` uses `dialogue.context.sections`; the filter uses `dialogue.reply.text`. The player
changes both settings on the plugin's card in **Settings > Tools > Server Plugins**, or in game in
**Plugins** from the CHIM menu. Labels are in Title Case, or `pack` warns.

## 3. The entry class

`src/ReplyLanguagePlugin.php`:

```php
<?php

/**
 * Reply Language: asks the model to answer in one language, then fixes words in each spoken line.
 */
declare(strict_types=1);

namespace ReplyLanguage;

use Chim\Managers\PluginManager\Api\Hooks;
use Chim\Managers\PluginManager\Api\Payload\ContextSectionsPayload;
use Chim\Managers\PluginManager\Api\Payload\ReplyTextPayload;
use Chim\Managers\PluginManager\Api\PluginContext;
use Chim\Managers\PluginManager\Api\PluginInterface;
use Chim\Managers\PluginManager\Api\PluginRegistrar;
use Chim\Managers\PluginManager\Api\TurnKind;

final class ReplyLanguagePlugin implements PluginInterface {
    // The prompts that get the language line: the player's own talk, Rechat, the narrator, plugin turns,
    // and three background prompts, which a section only joins by naming them.
    private const PROMPT_KINDS = [
        TurnKind::PLAYER, TurnKind::RECHAT, TurnKind::NARRATOR, TurnKind::PLUGIN_TURN,
        TurnKind::BGL_CONVERSATION, TurnKind::MEMORY_SUMMARY, TurnKind::PROFILE_UPDATE,
    ];
    // The spoken lines the word list fixes. Background prompts are not spoken, so they are left out.
    private const LINE_KINDS = [TurnKind::PLAYER, TurnKind::RECHAT, TurnKind::NARRATOR, TurnKind::PLUGIN_TURN];

    public function register(PluginRegistrar $registrar): void {
        $context = $registrar->context();

        $registrar->promptSection('reply_language', fn (ContextSectionsPayload $turn): array => [
            'Write every reply, line and summary in ' . trim((string) $context->setting('language')) . '.',
        ], after: 'general_instructions', turnKinds: self::PROMPT_KINDS);
        $registrar->filter(Hooks::DIALOGUE_REPLY_TEXT, fn (ReplyTextPayload $line) => $this->fixWords($context, $line), turnKinds: self::LINE_KINDS);
    }

    /**
     * Replaces each "wrong=right" word of the word_fixes setting in one line. Runs while the player waits, so it
     * only does quick text work: a model call here is refused. $line->npcCharacterId is null for the narrator.
     */
    private function fixWords(PluginContext $context, ReplyTextPayload $line): ReplyTextPayload {
        $text = $line->text;
        foreach (preg_split('/\R/', (string) $context->setting('word_fixes')) ?: [] as $rule) {
            [$wrong, $right] = array_pad(array_map('trim', explode('=', $rule, 2)), 2, '');
            if ($wrong !== '' && $right !== '') {
                $text = preg_replace('/\b' . preg_quote($wrong, '/') . '\b/iu', $right, $text) ?? $text;
            }
        }

        return $text === $line->text ? $line : $line->withText($text);
    }
}
```

## 4. Which prompts get the language line

`turnKinds` names the [turn kinds](../server-api.md#turn-kinds) a section or filter runs for.

| Kind | What it is | Here |
|---|---|---|
| `player` | The player spoke to an NPC | yes |
| `rechat` | NPCs talk on among themselves | yes |
| `narrator` | A narrator line | yes |
| `plugin_turn` | A turn a plugin or the game asked for | yes |
| `bgl_conversation`, `memory_summary`, `profile_update` | Background prompts: Background Life talk, memory summaries, the dynamic biography rewriting a profile | yes, named |
| `companion`, `bored`, `event_comment`, `quest_comment`, `director`, `bark`, `greeting` | Other spoken turns | add them if you want them |

- With no `turnKinds`, a section runs for every kind **except** the three background kinds. A
  background prompt gets your section only when you name its kind.
- Diary entries are no turn kind. Plugins neither read nor change them.

The same works without PHP: a [prompt fragment](../layout.md#prompt-fragments) with
`"kinds": ["player", "rechat", "narrator", "profile_update"]`. A fragment cannot read settings, so its
language is fixed in its text, and players change it in the Prompts Manager.

## 5. Fix lines with dialogue.reply.text

The filter gets each line of a reply before CHIM shows, voices and stores it. What `withText()` sets
is the line everywhere: subtitle, voice, history, memories and `dialogue.reply.completed`.

- **No model calls.** The filter runs while the player waits, once per line. `llm()->chat()` inside
  it is refused. Keep to quick text work: word lists, replacements, trimming. To translate with a
  model, ask for the language in the prompt, as step 3 does.
- **The narrator has no NPC.** `$line->npcCharacterId` is null for narrator lines. Do not look up an
  NPC without checking.
- **One line at a time.** A streamed reply sends its first lines while the model still writes. Keep
  `*stage directions*` and their asterisks.
- **Limits.** `withText()` takes 1 to 2,000 characters. A rewrite that breaks the line's own limits is
  dropped with a warning, and the original line is used. A filter that throws keeps the line as it was.
- A book read aloud word for word is never rewritten.

## 6. Check, link and test

```text
php /opt/chim/bin/plugins.php pack /mnt/c/Mods/reply-language/CHIM/Plugins/reply-language
php /opt/chim/bin/plugins.php link /mnt/c/Mods/reply-language/CHIM/Plugins/reply-language
```

- `pack` must end with `"warnings": []`.
- While linked, a change to the PHP file shows on the next line an NPC says. A change to
  `plugin.json` links the folder again by itself. A changed setting applies at once.
- Open **Settings > Tools > Server Plugins** (`<ApiUrl>/ui/configuration?tab=serverplugins`). The
  card shows **Dev (linked folder)** and the two settings. `<ApiUrl>` is the `ApiUrl` in
  `Data\SKSE\Plugins\chim.ini`, such as `http://192.168.1.20:8100/chim`.
- Talk to an NPC. The answer comes in German, and "Whiterun" in a line becomes "Weißlauf".

## 7. Ship it

From Windows PowerShell in `C:\Mods\reply-language`:

```text
.\build.ps1 -ModFolder "<MO2 folder>\mods\Reply Language"
```

1. Run `php /opt/chim/bin/plugins.php unlink reply-language` so the game's copy runs.
2. Tick the mod in MO2 and start Skyrim through SKSE. CHIM uploads the plugin on connect and turns
   it on.
3. Check the card on Server Plugins says **Enabled**.

## 8. Logs

| Log | Where | Look for |
|---|---|---|
| chim's log | `/opt/chim-runtime/log/php-errors.log` in WSL, or Server Logs (`<ApiUrl>/ui/?section=control&tab=srvlogs`, view **Application**) | `[Plugins]` lines: a filter that failed or ran over its time; `A dialogue.reply.text rewrite of line … broke the line rules` |
| Server Plugins card | `<ApiUrl>/ui/configuration?tab=serverplugins` | State and last error |
| `chim.dll` log | `Documents\My Games\Skyrim Special Edition\SKSE\chim.log` | `plugin_scanned id=reply-language`, `plugin_sync_done` |

```text
grep -E 'reply-language|\[Plugins\]' /opt/chim-runtime/log/php-errors.log | tail -20
```
