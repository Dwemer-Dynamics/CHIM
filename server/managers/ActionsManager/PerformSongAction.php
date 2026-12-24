<?php

/** A server-performed song needs a live game offer and a choice from the normal dialogue resolver. */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\DecisionManager\ChoiceQuestion;
use Closure;

final class PerformSongAction
{
    public const ACTION = 'perform_song';

    /** One argument-free choice. Only the server selects the provider and musical direction. */
    public static function actions(): array
    {
        return [[
            'name' => self::ACTION,
            'description' => 'Perform a sung ballad now when asked for a song. Introduce its subject in one short spoken sentence using relevant public details you know. '
                . 'Do not write the lyrics, just indicate your intention to sing. Never select this for talk about music or a future performance.',
        ]];
    }

    /** Only the game can report a safe performer. An explicit profile choice overrides occupation. */
    public static function allowed(ConfigManager $config, int $npcId, ?string $role): bool
    {
        if (!in_array($role, ['bard', 'other'], true) || !self::hasMusicConnector($config)) {
            return false;
        }
        return match ($config->getForCharacter('bard.performer', $npcId)) {
            'allow' => true,
            'auto' => $role === 'bard' || !$config->isOn('bard.restrict'),
            default => false,
        };
    }

    /** Songs need the one global music connector; 0 is Off. The Actions page reads the same check. */
    public static function hasMusicConnector(ConfigManager $config): bool
    {
        return $config->get(ConfigManager::MUSIC_CONNECTOR_ID) !== 0;
    }

    /** Confirm a request separately from the NPC's willingness before using paid generation. */
    public static function requested(string $line, Closure $cancelled): bool
    {
        if ($cancelled() || trim($line) === '') {
            return false;
        }
        try {
            $answer = ActionResolver::forDecisions()->chooseClosed(new ChoiceQuestion(
                purpose: 'dialogue.song_request',
                instruction: 'Did the speaker ask for a musical performance now? Accept a natural request in any language. '
                    . 'Decline negations, quoted speech, comments about music, future plans and requests to stop.',
                context: ['line' => mb_substr($line, 0, 1000)],
                options: [['id' => 'sing', 'description' => 'A request for a song now']],
                fallback: ChoiceQuestion::NONE,
                allowNone: true,
                timeoutMs: 8000,
                cancelWhen: $cancelled
            ));
        } catch (\Throwable) {
            // A failed decision never authorizes a song or discards the ordinary spoken reply.
            return false;
        }
        return $answer?->isFromModel() === true && $answer->chosen === 'sing' && !$cancelled();
    }
}
