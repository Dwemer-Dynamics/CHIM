<?php

/**
 * The GrantBlessing action: a priest or follower blesses the player. The game half casts the spell.
 *
 * The scaffold names this class ShrineBlessingsAction; the sample renames it after its wire name.
 */
declare(strict_types=1);

namespace ShrineBlessings;

use Chim\Managers\PluginManager\Api\ActionCall;
use Chim\Managers\PluginManager\Api\ActionContract;
use Chim\Managers\PluginManager\Api\ActionOutcome;
use Chim\Managers\PluginManager\Api\ActionProvider;
use Chim\Managers\PluginManager\Api\Payload\ContextSectionsPayload;
use Chim\Managers\PluginManager\Api\PluginContext;

final class GrantBlessingAction implements ActionProvider {
    /**
     * Keeps the plugin's services, to read the last prayer when the action runs.
     */
    public function __construct(private readonly PluginContext $context) {
    }

    /**
     * Returns the wire name the model writes; it must match the manifest "actions" key.
     */
    public function name(): string {
        return 'GrantBlessing';
    }

    /**
     * Declares a server action with no arguments: the server picks the god, the game casts the spell.
     */
    public function declaration(): ActionContract {
        return ActionContract::server('GrantBlessing');
    }

    /**
     * Returns the line the prompt's action list shows; core applies the manifest's cooldown and available_to first.
     */
    public function description(ContextSectionsPayload $context): ?string {
        return 'Bless the player in the name of the Divines, when they ask for it or clearly need it.';
    }

    /**
     * Chooses the god for the blessing and hands it to the game half.
     */
    public function execute(ActionCall $call): ActionOutcome {
        // The data reaches OnChimAction as argsJson. The game casts the blessing of the last shrine
        // the player prayed at, or of Arkay.
        $database = $this->context->database();
        $playthroughId = $this->context->core()->playthrough()['id'] ?? '';
        $last = $database->fetchOne(
            'SELECT deity FROM ' . $database->table('log') . ' WHERE playthrough_id = ? ORDER BY gamets DESC LIMIT 1',
            [$playthroughId],
        );

        return ActionOutcome::accepted(null, ['deity' => (string) ($last['deity'] ?? 'Arkay')]);
    }
}
