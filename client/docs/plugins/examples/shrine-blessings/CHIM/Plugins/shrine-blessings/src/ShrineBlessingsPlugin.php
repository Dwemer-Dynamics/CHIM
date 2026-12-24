<?php

/**
 * Shrine Blessings: the server half of the sample plugin in docs/plugins/examples/shrine-blessings.
 *
 * It records prayers the game reports, shows recent blessings in NPC prompts, writes the line a nearby NPC says
 * after a prayer, and offers NPCs a GrantBlessing action that runs in the game. Its page is web/index.php.
 * Started from "php bin/plugins.php new shrine-blessings --with section,action,page,event,papyrus".
 */
declare(strict_types=1);

namespace ShrineBlessings;

use Chim\Lib\Logger;
use Chim\Managers\PluginManager\Api\Hooks;
use Chim\Managers\PluginManager\Api\Payload\ActionCompletedPayload;
use Chim\Managers\PluginManager\Api\Payload\ApiResponse;
use Chim\Managers\PluginManager\Api\Payload\ContextSectionsPayload;
use Chim\Managers\PluginManager\Api\Payload\GameEventRecordedEvent;
use Chim\Managers\PluginManager\Api\Payload\SaveEvent;
use Chim\Managers\PluginManager\Api\Payload\TurnRequestedPayload;
use Chim\Managers\PluginManager\Api\PluginContext;
use Chim\Managers\PluginManager\Api\PluginInterface;
use Chim\Managers\PluginManager\Api\PluginRegistrar;
use Chim\Managers\PluginManager\Api\PluginRoute;

final class ShrineBlessingsPlugin implements PluginInterface {
    // The context event the game half sends; plugin.json declares it as "prayed".
    private const PRAYED_EVENT = 'plugin.shrine-blessings.prayed';
    // gamets counts game days times 10,000,000, so one game hour is a 24th of that.
    private const GAMETS_PER_HOUR = 10000000 / 24;

    /**
     * Attaches every handler. register() runs once per PHP process and must not read the database.
     */
    public function register(PluginRegistrar $registrar): void {
        $context = $registrar->context();

        $registrar->on(Hooks::SAVE_LOADED, fn (SaveEvent $save) => $this->forgetFuture($context, $save));
        $registrar->promptSection('recent_blessings', fn (ContextSectionsPayload $turn) => $this->sectionLines($context, $turn), after: 'world');
        $registrar->on(Hooks::GAME_EVENT_RECORDED, fn (GameEventRecordedEvent $event) => $this->recordPrayer($context, $event));
        $registrar->filter(Hooks::PLUGIN_TURN_REQUESTED, fn (TurnRequestedPayload $turn) => $this->answerTurn($context, $turn));
        $registrar->action(new GrantBlessingAction($context));
        $registrar->filter(Hooks::PLUGIN_ACTION_COMPLETED, fn (ActionCompletedPayload $done) => $this->afterBlessing($context, $done));
        $registrar->route('GET', 'blessings', fn (PluginRoute $route) => new ApiResponse(200, ['blessings' => self::recent($context, 50)]));
    }

    /**
     * Deletes the blessings a loaded save made untrue: those recorded after the loaded moment of that playthrough.
     */
    private function forgetFuture(PluginContext $context, SaveEvent $save): void {
        $database = $context->database();
        $database->execute(
            'DELETE FROM ' . $database->table('log') . ' WHERE playthrough_id = ? AND gamets > ?',
            [$save->playthroughId, $save->gamets],
        );
    }

    /**
     * Returns the recent_blessings section's lines: blessings from the last few game hours, newest first.
     *
     * @return list<string>
     */
    private function sectionLines(PluginContext $context, ContextSectionsPayload $turn): array {
        $hours = (int) $context->setting('remember_hours');
        $since = $turn->gamets - (int) round($hours * self::GAMETS_PER_HOUR);
        $database = $context->database();
        $rows = $database->fetchAll(
            'SELECT deity, granted_by FROM ' . $database->table('log')
                . ' WHERE playthrough_id = ? AND gamets BETWEEN ? AND ? ORDER BY gamets DESC LIMIT 3',
            [$turn->playthroughId, $since, $turn->gamets],
        );

        return array_map(
            static fn (array $row): string => $row['granted_by'] === null
                ? "The player carries a blessing of {$row['deity']}."
                : "{$row['granted_by']} blessed the player in the name of {$row['deity']}.",
            $rows,
        );
    }

    /**
     * Stores one row per prayer. Runs later in the plugin-events worker, at least once per event.
     */
    private function recordPrayer(PluginContext $context, GameEventRecordedEvent $event): void {
        if ($event->eventType !== self::PRAYED_EVENT) {
            return;
        }
        // The event id makes a second delivery of the same event harmless.
        $database = $context->database();
        $database->execute(
            'INSERT INTO ' . $database->table('log') . ' (event_id, playthrough_id, gamets, deity, granted_by)'
                . ' VALUES (?, ?, ?, ?, NULL) ON CONFLICT (event_id) DO NOTHING',
            [$event->eventId, $event->playthroughId, $event->gamets, (string) ($event->payload['deity'] ?? 'an unknown god')],
        );
    }

    /**
     * Answers the turn the game asked for after a prayer (CHIM_API.RequestTurn): one short line, or a skip when
     * the player switched comments off.
     */
    private function answerTurn(PluginContext $context, TurnRequestedPayload $turn): TurnRequestedPayload {
        if ($turn->name() !== 'prayed') {
            return $turn->skip('unknown_event');
        }
        if ($context->setting('comment_on_prayer') !== true) {
            return $turn->skip('comments_off');
        }
        $deity = (string) ($turn->details['deity'] ?? 'the gods');

        return $turn->speak("React briefly to the player praying at a shrine of {$deity}.", [
            'situation' => "The player just knelt at a shrine of {$deity} and received its blessing.",
            'max_words' => 25,
        ]);
    }

    /**
     * Logs a blessing the game confirmed and lets the NPC say one line about it.
     */
    private function afterBlessing(PluginContext $context, ActionCompletedPayload $done): ActionCompletedPayload {
        if ($done->action !== 'GrantBlessing') {
            return $done;
        }
        if ($done->status !== 'succeeded') {
            $context->log(Logger::INFO, "GrantBlessing ended as {$done->status}: {$done->detail}");

            return $done;
        }
        // The game reports the god it cast as the detail; the NPC's name goes in the log.
        $npc = $done->actorCharacterId === null ? null : $context->core()->npcs()->get($done->actorCharacterId);
        $playthrough = $context->core()->playthrough();
        if ($playthrough !== null) {
            $database = $context->database();
            $database->execute(
                'INSERT INTO ' . $database->table('log') . ' (event_id, playthrough_id, gamets, deity, granted_by) VALUES (NULL, ?, ?, ?, ?)',
                [$playthrough['id'], $playthrough['gamets'], $done->detail !== '' ? $done->detail : 'the Divines', $npc['name'] ?? 'Someone'],
            );
        }

        return $done->followUp('Tell the player, in one short sentence, that the blessing has taken hold.');
    }

    /**
     * Returns the newest blessings of the active playthrough, for the route and for web/index.php.
     *
     * @return list<array<string, mixed>>
     */
    public static function recent(PluginContext $context, int $limit): array {
        $playthrough = $context->core()->playthrough();
        if ($playthrough === null) {
            return [];
        }
        $database = $context->database();

        return $database->fetchAll(
            'SELECT deity, granted_by, gamets FROM ' . $database->table('log')
                . ' WHERE playthrough_id = ? ORDER BY gamets DESC LIMIT ' . max(1, min($limit, 200)),
            [$playthrough['id']],
        );
    }
}
