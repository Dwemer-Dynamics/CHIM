<?php

/**
 * What a plugin receives in register(): the way to attach handlers to hooks, prompt sections, actions, routes,
 * workers and services.
 *
 * Every hook used here must be listed in the "hooks" field of plugin.json
 * and must be a hook of the right kind (see Hooks). Actions and workers must
 * have an entry in the manifest's "actions" or "workers" object. Anything else
 * stops the plugin from loading, so its manifest always tells the truth.
 * Routes, services and prompt sections are declared by registering them.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api;

use Chim\Workers\WorkerInterface;

interface PluginRegistrar
{
    /**
     * Returns the plugin's own services: settings, logging, identity.
     */
    public function context(): PluginContext;

    /**
     * Attaches a filter: the handler receives the hook's value object and returns an object of the same class.
     *
     * Handlers with a lower priority run first; the result of one is the input of the next. On the filters of
     * Hooks::TURN_KIND_FILTERS, $turnKinds names the TurnKind kinds the handler runs for; [] runs it for every kind
     * but TurnKind::BACKGROUND. Other hooks take no kinds.
     *
     * @param list<string> $turnKinds
     */
    public function filter(string $hook, callable $handler, int $priority = 100, array $turnKinds = []): void;

    /**
     * Attaches an event handler: the handler is told something happened, and its return value is ignored.
     */
    public function on(string $hook, callable $handler, int $priority = 100): void;

    /**
     * Adds one prompt section to the AI turns it names, or to every dialogue turn: the one way to add prompt text.
     *
     * $name is the section's lowercase snake_case name, written as an XML tag after the core section $after (see
     * ContextSectionsPayload::ANCHORS). $lines receives the turn's ContextSectionsPayload and returns the section's
     * plain text lines; [] leaves the section out for that turn. It runs through the dialogue.context.sections hook,
     * which the manifest must list. For anything more (forced emotion or listener, hidden actions, core sections),
     * filter dialogue.context.sections yourself. $turnKinds names the TurnKind kinds the section is written into;
     * [] writes it into every kind but TurnKind::BACKGROUND (Background Life talk, memory summaries and profile
     * updates), which a section joins only by naming them. Diary entries are no turn kind and never get it.
     *
     * @param callable(Payload\ContextSectionsPayload): list<string> $lines
     * @param list<string> $turnKinds
     */
    public function promptSection(string $name, callable $lines, string $after = 'character', int $priority = 100, array $turnKinds = []): void;

    /**
     * Answers HTTP requests at /api/v1/plugin/<id>/<pattern>.
     *
     * The route is "METHOD pattern", such as "GET relationships/{characterId}", with {name} for a variable part.
     * The handler receives a PluginRoute and returns a Payload\ApiResponse.
     */
    public function route(string $method, string $pattern, callable $handler): void;

    /**
     * Offers an action to NPCs (see ActionProvider).
     *
     * The plugin must declare dialogue.context.sections and give the wire name an entry in the manifest
     * "actions" object. The host checks the declaration's named arguments and runs execute() on the server.
     */
    public function action(ActionProvider $provider, int $priority = 100): void;

    /**
     * Adds a background worker, run with "php bin/worker.php <id>:<name>".
     *
     * The worker implements Api\WorkerInterface (an alias of Chim\Workers\WorkerInterface), and its name() must
     * have an entry in the manifest "workers" object. Its exceptions count as
     * failures of the plugin.
     */
    public function worker(WorkerInterface $worker): void;

    /**
     * Offers an object to the plugins that list this one in "requires" or "suggests".
     *
     * The name is lowercase snake_case. Others get it with context()->service(<this id>, <name>). Keep its methods
     * small and stable: it is this plugin's public API.
     */
    public function service(string $name, object $service): void;
}
