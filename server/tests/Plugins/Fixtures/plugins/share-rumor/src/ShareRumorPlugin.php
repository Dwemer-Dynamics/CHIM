<?php

/**
 * Example plugin: a versioned server action with one required target.
 *
 * The runnable copy of the author example. The host checks target, then execute()
 * replaces the spoken line. Outcome data is not written onto the reply.
 */
declare(strict_types=1);

namespace ExtFixtures\ShareRumor;

use Chim\Managers\PluginManager\Api\ActionArgument;
use Chim\Managers\PluginManager\Api\ActionCall;
use Chim\Managers\PluginManager\Api\ActionContract;
use Chim\Managers\PluginManager\Api\ActionOutcome;
use Chim\Managers\PluginManager\Api\ActionProvider;
use Chim\Managers\PluginManager\Api\PluginInterface;
use Chim\Managers\PluginManager\Api\PluginRegistrar;
use Chim\Managers\PluginManager\Api\Payload\ContextSectionsPayload;

final class ShareRumorPlugin implements PluginInterface
{
    /**
     * Registers the one server action.
     */
    public function register(PluginRegistrar $registrar): void
    {
        $registrar->action(new PassRumorAction());
    }
}

/**
 * PassRumor: the model names who hears the rumor, and the server handler rewrites the line.
 */
final class PassRumorAction implements ActionProvider
{
    /**
     * Returns the wire name the model writes. It is not the owner-scoped id.
     */
    public function name(): string
    {
        return 'PassRumor';
    }

    /**
     * Returns the prompt line, or null when no NPC is answering.
     */
    public function description(ContextSectionsPayload $context): ?string
    {
        return $context->npcCharacterId === null ? null : 'Pass on a rumor you heard.';
    }

    /**
     * Returns the version-1 server declaration. target is required and becomes action_target.
     */
    public function declaration(): ActionContract
    {
        return ActionContract::server('PassRumor', [
            ActionArgument::string('target', true, 'The name of the person you tell.'),
        ]);
    }

    /**
     * Rewrites the spoken line after target has been checked. The data array is not sent to the game.
     */
    public function execute(ActionCall $call): ActionOutcome
    {
        $target = $call->arguments['target'];

        return ActionOutcome::accepted($call->reply->message() . ' (' . $target . ')', ['told' => $target]);
    }
}
