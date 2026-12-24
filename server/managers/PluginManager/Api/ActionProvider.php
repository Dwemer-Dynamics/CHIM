<?php

/**
 * An action a plugin offers to NPCs: it appears in the prompt's list of available actions, and runs when chosen.
 *
 * Registered with PluginRegistrar::action(). The plugin declares the dialogue.context.sections hook and gives
 * the wire name an entry in the manifest "actions" object ({} keeps the defaults). The host checks the named
 * arguments of declaration() against the model's reply, then calls execute() on the server. declaration() may opt
 * into metadata; without that opt-in the action keeps its own description and has nothing to edit.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api;

use Chim\Managers\PluginManager\Api\Payload\ContextSectionsPayload;

interface ActionProvider
{
    /**
     * Returns the action name the model writes in the "action" field, such as "ShareRumor".
     */
    public function name(): string;

    /**
     * Returns what the action does, for the prompt, or null when this NPC cannot use it in this dialogue.
     */
    public function description(ContextSectionsPayload $context): ?string;

    /**
     * Returns the declaration registered with this action. The wire name must equal name().
     */
    public function declaration(): ActionContract;

    /**
     * Runs after the offered arguments have been checked. Quick work only: the game waits for the reply.
     *
     * The outcome's data stays on the server, and becomes the game script's argsJson when the manifest action names
     * one. Slow work belongs in the deferred dialogue.reply.completed event.
     */
    public function execute(ActionCall $call): ActionOutcome;
}
