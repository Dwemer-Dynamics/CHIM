<?php

/**
 * Test plugin whose second action asks for client execution, so registration must fail and release both names.
 */
declare(strict_types=1);

namespace ExtFixtures\BadAction;

use Chim\Managers\PluginManager\Api\ActionCall;
use Chim\Managers\PluginManager\Api\ActionContract;
use Chim\Managers\PluginManager\Api\ActionOutcome;
use Chim\Managers\PluginManager\Api\ActionProvider;
use Chim\Managers\PluginManager\Api\PluginInterface;
use Chim\Managers\PluginManager\Api\PluginRegistrar;
use Chim\Managers\PluginManager\Api\Payload\ContextSectionsPayload;

final class BadActionPlugin implements PluginInterface
{
    /**
     * Reserves a legacy action, then a declaration this server refuses.
     */
    public function register(PluginRegistrar $registrar): void
    {
        $registrar->action(new class implements ActionProvider {
            public function name(): string
            {
                return 'KeepMe';
            }

            public function description(ContextSectionsPayload $context): ?string
            {
                return 'Kept only until registration fails.';
            }

            public function declaration(): ActionContract
            {
                return ActionContract::server('KeepMe');
            }

            public function execute(ActionCall $call): ActionOutcome
            {
                return ActionOutcome::accepted($call->reply->message() . ' kept');
            }
        });
        $registrar->action(new class implements ActionProvider {
            public function name(): string
            {
                return 'BreakMe';
            }

            public function description(ContextSectionsPayload $context): ?string
            {
                return 'Asks the game to run it.';
            }

            public function declaration(): ActionContract
            {
                return ActionContract::request(ActionContract::VERSION, 'BreakMe', 'client');
            }

            public function execute(ActionCall $call): ActionOutcome
            {
                return ActionOutcome::accepted();
            }
        });
    }
}
