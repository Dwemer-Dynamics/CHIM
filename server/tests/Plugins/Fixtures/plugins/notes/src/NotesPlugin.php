<?php

/**
 * Test plugin used by tests/Plugins: a prompt section, an extra answer field and HTTP routes.
 */
declare(strict_types=1);

namespace ExtFixtures\Notes;

use Chim\Managers\PluginManager\Api\PluginInterface;
use Chim\Managers\PluginManager\Api\PluginRegistrar;
use Chim\Managers\PluginManager\Api\PluginRoute;
use Chim\Managers\PluginManager\Api\Hooks;
use Chim\Managers\PluginManager\Api\Payload\ApiResponse;
use Chim\Managers\PluginManager\Api\Payload\ContextSectionsPayload;
use Chim\Managers\PluginManager\Api\Payload\ResponseSchemaPayload;
use Chim\Tests\Plugins\Support\FixtureLog;

final class NotesPlugin implements PluginInterface
{
    /**
     * Registers the test section, field and routes.
     */
    public function register(PluginRegistrar $registrar): void
    {
        FixtureLog::$registered[] = 'notes';
        $registrar->promptSection(
            'mood_notes',
            static fn (ContextSectionsPayload $context): array => $context->npcCharacterId === null ? [] : ["NPC {$context->npcCharacterId} feels <calm>."]
        );
        $registrar->filter(
            Hooks::DIALOGUE_RESPONSE_SCHEMA,
            static fn (ResponseSchemaPayload $schema): ResponseSchemaPayload => $schema->withField('mood_change', 'calmer, angrier or an empty string')
        );
        $registrar->route('GET', 'notes/{name}', static fn (PluginRoute $route): ApiResponse => new ApiResponse(200, ['note' => 'Hello ' . $route->parameters['name']]));
        $registrar->route('POST', 'notes', static fn (PluginRoute $route): ApiResponse => new ApiResponse(201, ['saved' => $route->json()]));
        $registrar->route('GET', 'fails', static function (PluginRoute $route): ApiResponse {
            throw new \RuntimeException('route broken on purpose');
        });
    }
}
