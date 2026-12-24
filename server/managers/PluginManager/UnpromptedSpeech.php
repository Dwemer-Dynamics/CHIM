<?php

/**
 * Decides, before core speaks without the player asking, whether the line goes ahead or is skipped.
 *
 * Every unprompted source calls decide() once, before it admits its line:
 * idle (bored) lines, Rechat follow-ups, narrator welcome/random/bored lines,
 * companion, event and quest comments, Director moments, Background Life
 * conversations, combat barks and greetings. Three things can stop the line:
 *
 * 0. Spectator mode (player.spectator): lines said to the player, idle lines,
 *    comments and greetings, are skipped while the player is not there.
 * 1. NPC overrides: a muted or busy NPC (ActorOverrides) is taken out of the
 *    candidates, and a line core already gave to such an NPC is skipped.
 * 2. dialogue.unprompted.decide: a plugin may narrow the candidates or
 *    skip the line. To speak in its place, it skips and calls
 *    game()->startTurn() with the length it wants: one way to start a turn.
 *
 * A failure here never stops core's line: the host skips a failing handler.
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager;

use Chim\Core\Entities\System\Npc;
use Chim\Lib\Logger;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\PluginManager\Api\Hooks;
use Chim\Managers\PluginManager\Api\Payload\UnpromptedDecisionPayload;

final class UnpromptedSpeech
{
    public const SPEAK = 'speak';
    public const SKIP = 'skip';
    // The kinds whose line is said to the player; spectator mode skips them.
    private const TO_PLAYER_KINDS = ['idle', 'core_comment', 'greeting'];

    /**
     * Returns what happens to one unprompted line, and the candidates and speaker core may still use.
     *
     * @param string $kind One of UnpromptedDecisionPayload::KINDS.
     * @param list<int> $candidateIds The NPCs core may pick from; [] when core already picked or a narrator speaks.
     * @param int|null $speakerId Core's pick, when it has one.
     * @return array{outcome: string, candidates: list<int>, speaker: ?int, reason: ?string}
     */
    public static function decide(
        string $kind,
        string $playthroughId,
        int $gamets,
        array $candidateIds,
        ?int $speakerId,
        ?PluginHost $host = null,
    ): array {
        if (in_array($kind, self::TO_PLAYER_KINDS, true) && (new ConfigManager())->get(ConfigManager::PLAYER_SPECTATOR) === true) {
            return self::answer(self::SKIP, $candidateIds, null, 'spectator', $kind);
        }
        $hadCandidates = $candidateIds !== [];
        $silenced = ActorOverrides::silenced(array_values(array_filter([...$candidateIds, $speakerId], 'is_int')));
        $candidateIds = array_values(array_diff($candidateIds, $silenced));
        if ($speakerId !== null && in_array($speakerId, $silenced, true)) {
            return self::answer(self::SKIP, $candidateIds, null, 'override', $kind);
        }
        if ($hadCandidates && $candidateIds === [] && $speakerId === null) {
            return self::answer(self::SKIP, [], null, 'override', $kind);
        }

        $host ??= PluginHost::shared();
        if (!$host->isUsed(Hooks::DIALOGUE_UNPROMPTED_DECIDE)) {
            return self::answer(self::SPEAK, $candidateIds, $speakerId, null, $kind);
        }
        $decision = $host->filter(Hooks::DIALOGUE_UNPROMPTED_DECIDE, new UnpromptedDecisionPayload(
            $kind, $playthroughId, $gamets, self::named($candidateIds), $speakerId
        ));
        if ($decision->skipReason !== null) {
            return self::answer(self::SKIP, $candidateIds, null, $decision->skipReason, $kind);
        }
        $kept = array_column($decision->candidates, 'characterId');
        if (($speakerId !== null && $decision->speakerCharacterId === null) || ($hadCandidates && $kept === [] && $decision->speakerCharacterId === null)) {
            return self::answer(self::SKIP, $kept, null, 'narrowed', $kind);
        }

        return self::answer(self::SPEAK, $kept, $decision->speakerCharacterId, null, $kind);
    }

    /**
     * Builds decide()'s answer and logs every line that does not go ahead.
     *
     * @param list<int> $candidates
     * @return array{outcome: string, candidates: list<int>, speaker: ?int, reason: ?string}
     */
    private static function answer(string $outcome, array $candidates, ?int $speaker, ?string $reason, string $kind): array
    {
        if ($outcome !== self::SPEAK) {
            Logger::log(Logger::INFO, 'Plugins', "Unprompted {$kind} line {$outcome} ({$reason}).");
        }

        return ['outcome' => $outcome, 'candidates' => array_values($candidates), 'speaker' => $speaker, 'reason' => $reason];
    }

    /**
     * Returns the candidates with their names, as the payload lists them.
     *
     * @param list<int> $characterIds
     * @return list<array{characterId: int, name: string}>
     */
    private static function named(array $characterIds): array
    {
        $named = [];
        foreach ($characterIds as $characterId) {
            $named[] = ['characterId' => $characterId, 'name' => Npc::findByCharacterId($characterId)?->getCanonicalName() ?? ''];
        }

        return $named;
    }
}
