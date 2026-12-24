<?php

/**
 * Test plugin used by tests/Plugins: notes the turnKind each every-turn dialogue hook sees.
 */
declare(strict_types=1);

namespace ExtFixtures\TurnProbe;

use Chim\Managers\PluginManager\Api\PluginInterface;
use Chim\Managers\PluginManager\Api\PluginRegistrar;
use Chim\Managers\PluginManager\Api\Hooks;
use Chim\Managers\PluginManager\Api\Payload\ContextSectionsPayload;
use Chim\Managers\PluginManager\Api\Payload\DialogueReplyCompletedEvent;
use Chim\Managers\PluginManager\Api\Payload\PromptMessagesPayload;
use Chim\Managers\PluginManager\Api\Payload\ReplyTextPayload;
use Chim\Managers\PluginManager\Api\TurnKind;
use Chim\Tests\Plugins\Support\FixtureLog;

final class TurnProbePlugin implements PluginInterface
{
    /**
     * Registers a section that names the turn, a profile update section, a reply line filter and two handlers that note it.
     */
    public function register(PluginRegistrar $registrar): void
    {
        FixtureLog::$registered[] = 'turn-probe';
        $registrar->promptSection('turn_note', static function (ContextSectionsPayload $context): array {
            FixtureLog::$events[] = 'sections:' . $context->turnKind();

            return ['This is a <' . $context->turnKind() . '> turn.'];
        });
        $registrar->promptSection('profile_note', static function (ContextSectionsPayload $context): array {
            FixtureLog::$events[] = 'profile:' . $context->turnKind();

            return ['Keep goals short.'];
        }, turnKinds: [TurnKind::PROFILE_UPDATE]);
        $registrar->filter(Hooks::DIALOGUE_PROMPT_MESSAGES, static function (PromptMessagesPayload $prompt): PromptMessagesPayload {
            FixtureLog::$events[] = 'messages:' . $prompt->turnKind();

            return $prompt;
        });
        // Shouts every line; "fail" asks for an empty line, which the payload refuses.
        $registrar->filter(Hooks::DIALOGUE_REPLY_TEXT, static function (ReplyTextPayload $line): ReplyTextPayload {
            FixtureLog::$events[] = 'reply:' . $line->turnKind();

            return $line->withText($line->text === 'fail' ? ' ' : strtoupper($line->text));
        });
        $registrar->on(Hooks::DIALOGUE_REPLY_COMPLETED, static function (DialogueReplyCompletedEvent $reply): void {
            FixtureLog::$events[] = 'completed:' . $reply->turnKind();
        });
    }
}
