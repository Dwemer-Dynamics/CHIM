<?php

/**
 * A checked plugin.json: everything chim needs to know about a plugin before running its code.
 *
 * Instances are created only by ManifestReader, so every field here is valid.
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager;

use Chim\Lib\GameProfile;

final class PluginManifest
{
    /**
     * @param array<string, string> $autoload PSR-4 prefix => absolute directory.
     * @param list<string> $hooks
     * @param array<string, string> $requires Plugin id => version range.
     * @param array<string, string> $conflicts Plugin id => version range.
     * @param array<string, list<string>> $provides What the plugin offers, derived from its objects: "actions",
     *     "workers" and "context_event_types" name lists; a key is absent when the list is empty.
     * @param array<string, array<string, mixed>> $settings Setting name => declaration with "type" and "default",
     *     including the include_<event type> switches chim derives.
     * @param array<string, array<string, mixed>> $eventTypes Event type name => declaration with "description",
     *     "fields", "roles", "visible_to_npcs" and "lifetime_hours".
     * @param array{title: string, url: string, frame: string, icon: string}|null $page The one page Server Plugins
     *     opens: a url below the web folder and its frame; null when none.
     * @param array<string, array{cooldown_seconds: int, cooldown_scope?: string, available_to: list<string>, confirmation: string, script: ?string}> $actions
     *     The "actions" object by wire name, defaults filled in.
     * @param array<string, int> $workerIntervals Worker name => interval_seconds from the "workers" object.
     * @param array<string, string> $content Content kind ("lore" or "bios") => JSON file path under assets/.
     * @param ?string $web "web" when the plugin has a web/ folder, served at /ui/plugin/<id>/web/; null when none.
     * @param ?string $homepage The optional "homepage" link the Server Plugins page shows; null when none.
     * @param ?string $image The picture the Server Plugins page shows, a path under assets/; null when none.
     * @param array<string, string> $suggests Optional plugin id => version range; never blocks anything.
     * @param list<string> $persistentWorkers The workers of kind "persistent", which the supervisor keeps running.
     * @param ?int $gameApiLevel "requires.game_api_level", which only the game checks; null when none.
     * @param list<string> $gameEvents "game_events": core happenings announced to the game as mod events.
     * @param list<string> $games "games": the game keys the plugin is made for, ["skyrim"] when the manifest has none.
     * @param array{title: string, url: string, icon: string}|null $npcTab "npc_tab": the plugin's tab in the core NPC
     *     editor, a url below the web folder; null when none.
     * @param ?string $ingamePage "ingame_page": the page the in-game Plugins window shows for the plugin, an .html file
     *     path under ingame/ that the game loads from the mod folder; null when none.
     */
    public function __construct(
        public readonly string $directory,
        public readonly string $id,
        public readonly string $name,
        public readonly string $version,
        public readonly string $description,
        public readonly string $api,
        public readonly ?string $php,
        public readonly string $entry,
        public readonly array $autoload,
        public readonly array $hooks,
        public readonly array $requires,
        public readonly array $conflicts,
        public readonly array $provides,
        public readonly array $settings,
        public readonly array $eventTypes = [],
        public readonly ?array $page = null,
        public readonly array $actions = [],
        public readonly array $workerIntervals = [],
        public readonly array $content = [],
        public readonly ?string $web = null,
        public readonly ?string $homepage = null,
        public readonly ?string $image = null,
        public readonly array $suggests = [],
        public readonly array $persistentWorkers = [],
        public readonly ?int $gameApiLevel = null,
        public readonly array $gameEvents = [],
        public readonly array $games = [GameProfile::DEFAULT_GAME],
        public readonly ?array $npcTab = null,
        public readonly ?string $ingamePage = null,
    ) {
    }

    /**
     * Returns the default value of every declared setting, by name.
     *
     * @return array<string, mixed>
     */
    public function defaultSettings(): array
    {
        return array_map(static fn (array $setting): mixed => $setting['default'], $this->settings);
    }

    /**
     * Returns the names of the settings declared with the type "secret", which never leave the server.
     *
     * @return list<string>
     */
    public function secretSettings(): array
    {
        return array_keys(array_filter($this->settings, static fn (array $setting): bool => $setting['type'] === 'secret'));
    }

    /**
     * Tells why the plugin cannot run for the game this chim serves, or returns null when it is made for that game.
     */
    public function gameProblem(GameProfile $game): ?string
    {
        if (in_array($game->key(), $this->games, true)) {
            return null;
        }

        return 'It is made for ' . implode(', ', $this->games) . "; this chim serves {$game->name()} ({$game->key()}).";
    }

    /**
     * Tells why this chim cannot run the plugin, or returns null when it can.
     */
    public function incompatibility(string $apiVersion, string $phpVersion): ?string
    {
        if (!VersionConstraint::parse($this->api)->allows($apiVersion)) {
            return "It needs plugin API {$this->api}; this chim provides {$apiVersion}.";
        }
        if ($this->php !== null && !VersionConstraint::parse($this->php)->allows($phpVersion)) {
            return "It needs PHP {$this->php}; this server runs {$phpVersion}.";
        }

        return null;
    }
}
