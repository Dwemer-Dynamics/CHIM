<?php

/**
 * The PluginRegistrar given to one plugin while it registers: it checks every hook and hands handlers to the host.
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager;

use Chim\Core\DbManager\Dao\PluginGameDAO;
use Chim\Lib\Logger;
use Chim\Managers\ActionsManager\ActionMetadata;
use Chim\Managers\ActionsManager\ActionRegistry;
use Chim\Managers\ActionsManager\TurnActionSet;
use Chim\Managers\PluginManager\Api\ActionContract;
use Chim\Managers\PluginManager\Api\ActionOutcome;
use Chim\Managers\PluginManager\Api\ActionProvider;
use Chim\Managers\PluginManager\Api\DeferredEvent;
use Chim\Managers\PluginManager\Api\PluginContext;
use Chim\Managers\PluginManager\Api\PluginRegistrar;
use Chim\Managers\PluginManager\Api\Hooks;
use Chim\Managers\PluginManager\Api\TurnKind;
use Chim\Managers\PluginManager\Api\Payload\ContextSectionsPayload;
use Chim\Managers\PluginManager\Api\Payload\DialogueReplyPayload;
use Chim\Workers\WorkerInterface;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Throwable;

final class HostRegistrar implements PluginRegistrar
{
    // A prompt section name: lowercase snake_case, written as the section's XML tag.
    private const SECTION_PATTERN = '/^[a-z][a-z0-9_]{0,63}$/';

    /** @var array<string, true> The prompt sections this plugin already added, so a name is used once. */
    private array $sections = [];

    /**
     * @param list<string> $declaredHooks The "hooks" list of the plugin's manifest.
     * @param array<string, array{cooldown_seconds: int, cooldown_scope?: string, available_to: list<string>, confirmation: string, script: ?string}> $actions
     *     The manifest "actions" object, by wire name.
     * @param list<string> $workers The names in the manifest "workers" object.
     */
    public function __construct(
        private readonly PluginHost $host,
        private readonly PluginContext $context,
        private readonly array $declaredHooks,
        private readonly array $actions = [],
        private readonly array $workers = [],
    ) {
    }

    /**
     * Returns the plugin's services.
     */
    public function context(): PluginContext
    {
        return $this->context;
    }

    /**
     * Attaches a filter after checking that the hook is a declared filter; on a turn kind filter, only for its kinds.
     *
     * @param list<string> $turnKinds
     * @throws InvalidArgumentException When the hook is not declared, or names kinds it cannot take.
     */
    public function filter(string $hook, callable $handler, int $priority = 100, array $turnKinds = []): void
    {
        $this->check($hook, [Hooks::FILTER], 'filter()');
        if (!in_array($hook, Hooks::TURN_KIND_FILTERS, true)) {
            if ($turnKinds !== []) {
                throw new InvalidArgumentException("filter() on '{$hook}' takes no turn kinds; only "
                    . implode(', ', Hooks::TURN_KIND_FILTERS) . ' do.');
            }
            $this->host->addHandler($this->context->id(), $hook, $handler, $priority);
            return;
        }
        $this->host->addHandler($this->context->id(), $hook, self::forTurnKinds($handler, $turnKinds, 'filter()'), $priority);
    }

    /**
     * Wraps a turn kind filter so it runs only for $turnKinds (TurnKind::matches()); other turns pass it untouched.
     *
     * @param list<string> $turnKinds
     * @throws InvalidArgumentException When a kind is not one of TurnKind::ALL.
     */
    private static function forTurnKinds(callable $handler, array $turnKinds, string $where): Closure
    {
        if (!array_is_list($turnKinds) || array_filter($turnKinds, 'is_string') !== $turnKinds
            || array_diff($turnKinds, TurnKind::ALL) !== []) {
            throw new InvalidArgumentException("{$where} turn kinds must be a list of: " . implode(', ', TurnKind::ALL) . '.');
        }

        return static fn (object $payload): mixed => TurnKind::matches($turnKinds, $payload->turnKind())
            ? $handler($payload)
            : $payload;
    }

    /**
     * Attaches an event handler after checking that the hook is a declared event.
     */
    public function on(string $hook, callable $handler, int $priority = 100): void
    {
        $this->check($hook, [Hooks::EVENT, Hooks::DEFERRED_EVENT], 'on()');
        $context = $this->context;
        $this->host->addHandler($context->id(), $hook, static function (?object $event) use ($context, $handler): mixed {
            $owner = $event instanceof DeferredEvent ? ($event->toArray()['playthrough_id'] ?? null) : null;
            if ($context instanceof HostContext && is_string($owner)) {
                return $context->withNpcDataPlaythrough($owner, static fn (): mixed => $handler($event));
            }

            return $handler($event);
        }, $priority);
    }

    /**
     * Adds one prompt section through a filter on dialogue.context.sections.
     *
     * The handler's lines replace the section on each turn of its kinds; an empty list leaves it out. A handler that
     * returns anything but a list of strings fails like any other filter, and the turn keeps its other sections.
     *
     * @param list<string> $turnKinds
     * @throws InvalidArgumentException When the hook is not declared, or the name, anchor or kinds are not ones chim accepts.
     */
    public function promptSection(string $name, callable $lines, string $after = 'character', int $priority = 100, array $turnKinds = []): void
    {
        $this->check(Hooks::DIALOGUE_CONTEXT_SECTIONS, [Hooks::FILTER], 'promptSection()');
        if (preg_match(self::SECTION_PATTERN, $name) !== 1) {
            throw new InvalidArgumentException("Prompt section '{$name}' must be named in lowercase snake_case, at most 64 characters.");
        }
        if (!in_array($after, ContextSectionsPayload::ANCHORS, true)) {
            throw new InvalidArgumentException("Prompt section '{$name}' cannot follow '{$after}'; use one of: "
                . implode(', ', ContextSectionsPayload::ANCHORS) . '.');
        }
        if (isset($this->sections[$name])) {
            throw new InvalidArgumentException("Prompt section '{$name}' is added twice.");
        }
        $handler = self::forTurnKinds(
            static function (ContextSectionsPayload $payload) use ($name, $lines, $after): ContextSectionsPayload {
                $written = $lines($payload);
                if (!is_array($written) || !array_is_list($written) || array_filter($written, 'is_string') !== $written) {
                    throw new InvalidArgumentException("Prompt section '{$name}' must return a list of strings.");
                }

                return $payload->withPluginSection($name, $written, $after);
            },
            $turnKinds,
            "Prompt section '{$name}'"
        );
        $this->sections[$name] = true;

        $this->host->addHandler($this->context->id(), Hooks::DIALOGUE_CONTEXT_SECTIONS, $handler, $priority);
    }

    /**
     * Adds an HTTP route after checking its form.
     *
     * @throws InvalidArgumentException When the route is not "METHOD path/{name}".
     */
    public function route(string $method, string $pattern, callable $handler): void
    {
        $route = strtoupper($method) . ' ' . trim($pattern, '/');
        if (preg_match(ManifestReader::ROUTE_PATTERN, $route) !== 1) {
            throw new InvalidArgumentException("Route '{$route}' must look like \"GET path/{name}\".");
        }
        $this->host->addRoute($this->context->id(), $route, $handler);
    }

    /**
     * Offers an action to NPCs: it is added to the prompt's action list, and runs when the model chooses it.
     *
     * The host checks the declaration, then runs execute() after the arguments check. A name already taken is skipped.
     * A declaration this server cannot run releases that name before the error is reported. The manifest "actions"
     * entry limits who is offered it and how often.
     *
     * @throws InvalidArgumentException When a hook, the action name, or the declaration is not one this server can run.
     */
    public function action(ActionProvider $provider, int $priority = 100): void
    {
        $this->check(Hooks::DIALOGUE_CONTEXT_SECTIONS, [Hooks::FILTER], 'action()');
        $name = $provider->name();
        $declaration = $this->actions[$name] ?? null;
        if ($declaration === null) {
            throw new InvalidArgumentException("Action '{$name}' has no entry in the manifest \"actions\" object.");
        }
        $id = $this->context->id();
        // One colliding name is skipped. The plugin's other actions and hooks still register.
        if (ActionRegistry::find($name) !== null) {
            Logger::log(Logger::INFO, 'Plugins', "Plugin '{$id}' cannot register action '{$name}': a built-in action already uses that name.");

            return;
        }
        if (!$this->host->claimActionName($id, $name)) {
            return;
        }

        try {
            $contract = $provider->declaration();
            if ($contract->wireName !== $name) {
                throw new InvalidArgumentException("Action '{$name}' declared wire name '{$contract->wireName}'. The wire name and name() must match.");
            }
            $problems = $contract->registrationProblems();
            if ($problems !== []) {
                throw new InvalidArgumentException("Action '{$name}' cannot be registered. " . implode(' ', $problems));
            }
            $owned = $contract->withOwner($id);
            if ($owned->metadata !== null) {
                $metadataProblems = ActionMetadata::optInProblems($owned);
                if ($metadataProblems !== []) {
                    throw new InvalidArgumentException("Action '{$name}' cannot be registered. " . implode(' ', $metadataProblems));
                }
            }
            $unsupported = $owned->unsupported();
            if ($unsupported !== []) {
                Logger::log(Logger::INFO, 'Plugins', "Plugin '{$id}' action '{$name}' leaves out unsupported parts: " . implode(' ', $unsupported));
            }
            if ($owned->metadata !== null) {
                ActionMetadata::publishAccepted($owned);
                // Every offer of one context pass shares one fresh read of the stored overrides.
                $this->host->prepareBeforeFilter(Hooks::DIALOGUE_CONTEXT_SECTIONS, 'action_metadata', ActionMetadata::beginRead(...));
            }
            $this->host->addHandler($id, Hooks::DIALOGUE_CONTEXT_SECTIONS, function (ContextSectionsPayload $payload) use ($provider, $owned, $declaration): ContextSectionsPayload {
                // An NPC the manifest does not offer it to, or one still cooling down, gets no row this turn.
                if (!$this->offeredTo($payload->npcCharacterId, $owned->wireName, $declaration)) {
                    $actions = is_array($payload->sections['actions'] ?? null) ? $payload->sections['actions'] : [];
                    TurnActionSet::recordPlugin($owned->wireName, null, $owned->resolverArguments());

                    return $payload->withSection('actions', array_values(array_filter(
                        $actions,
                        static fn (mixed $action): bool => !is_array($action) || ($action['name'] ?? null) !== $owned->wireName
                    )));
                }

                return self::offer($payload, $provider, $owned);
            }, $priority);
            $this->host->addActionInvoker(
                $id,
                $name,
                self::invoker($provider, $owned, $this->host),
                $owned,
                self::admission($owned),
                static fn () => ActionMetadata::releaseRegistered($id, $name)
            );
        } catch (Throwable $exception) {
            $this->host->releaseAction($id, $name);
            ActionMetadata::releaseRegistered($id, $name);
            throw $exception;
        }
    }

    /**
     * Writes one offered row into the section and the turn's record, using the same description and arguments in both.
     */
    private static function offer(ContextSectionsPayload $payload, ActionProvider $provider, ActionContract $contract): ContextSectionsPayload
    {
        $state = ActionMetadata::offerState($contract);
        $arguments = $contract->resolverArguments();
        $actions = is_array($payload->sections['actions'] ?? null) ? $payload->sections['actions'] : [];
        $actions = array_values(array_filter(
            $actions,
            static fn (mixed $action): bool => !is_array($action) || ($action['name'] ?? null) !== $contract->wireName
        ));
        if ($state !== null && $state['runnable'] !== true) {
            TurnActionSet::recordPlugin($contract->wireName, null, $arguments);

            return $payload->withSection('actions', $actions);
        }
        $written = $provider->description($payload);
        $description = $state === null
            ? $contract->offeredDescription($written)
            : ($written === null ? null : $contract->offeredDescription($state['description']));
        $revision = $state['revision'] ?? null;
        $tracked = $state !== null && $description !== null && is_int($revision);
        $typed = $contract->typedArgumentLines();
        TurnActionSet::recordPlugin(
            $contract->wireName,
            $description,
            $arguments,
            $tracked ? $contract->pluginId : null,
            $tracked ? $revision : null,
            $typed,
        );
        if ($description !== null) {
            $actions[] = ['name' => $contract->wireName, 'description' => $description, 'arguments' => $arguments]
                + ($typed === [] ? [] : ['action_args' => $typed]);
        }

        return $payload->withSection('actions', $actions);
    }

    /**
     * Returns the check the host runs before a choice: may it run, given the owner and revision admitted at offer time?
     *
     * No admission runs only an action without metadata. An admission needs both fields, this contract's owner, an
     * opt-in, and a fresh read of the policy that is still runnable at that same revision.
     */
    private static function admission(ActionContract $contract): Closure
    {
        return static function (?string $trustedOwner, ?int $trustedRevision) use ($contract): bool {
            if ($trustedOwner === null && $trustedRevision === null) {
                return $contract->metadata === null;
            }
            if ($trustedOwner === null || $trustedRevision === null || $contract->metadata === null
                || $contract->pluginId === '' || $trustedOwner !== $contract->pluginId) {
                return false;
            }
            // The read this invoke phase shares; the policy must still be the revision the offer admitted.
            ActionMetadata::beginRead();
            $state = ActionMetadata::offerState($contract);

            return $state !== null && $state['runnable'] === true && $state['revision'] === $trustedRevision;
        };
    }

    /**
     * Returns the handler the host calls for a choice already on the offered list.
     *
     * The arguments are checked first. Invalid arguments clear the action, log why, and do not run the handler.
     * Outcome data is not copied onto the reply.
     */
    private static function invoker(ActionProvider $provider, ActionContract $contract, PluginHost $host): callable
    {
        return static function (DialogueReplyPayload $reply) use ($provider, $contract, $host): DialogueReplyPayload {
            $state = ActionMetadata::offerState($contract);
            $problem = null;
            $call = $state !== null && $state['runnable'] !== true ? null : $contract->bind($reply, $problem);
            if ($call === null) {
                if ($problem !== null) {
                    Logger::log(Logger::INFO, 'Plugins', "Plugin '{$contract->pluginId}' action '{$contract->wireName}' was refused: {$problem}");
                }
                $data = $reply->data;
                $data['action'] = '';

                return $reply->withData($data);
            }
            if ($state !== null) {
                $call = $call->withSettings($state['settings']);
            }
            $outcome = $provider->execute($call);
            if (!$outcome instanceof ActionOutcome) {
                throw new InvalidArgumentException('An action handler must return an ActionOutcome.');
            }
            // The checked arguments and the outcome data become the game script's argsJson.
            $host->rememberActionArguments($contract->wireName, $call->arguments + $outcome->data);

            return $outcome->applyTo($reply);
        };
    }

    /**
     * Tells whether a manifest "actions" entry lets this NPC be offered the action now: its audience and its cooldown.
     *
     * The audience is npc (not in the player's party) or follower (in it); a turn without an NPC is the narrator's.
     *
     * @param array{cooldown_seconds: int, cooldown_scope?: string, available_to: list<string>, confirmation: string, script: ?string} $declaration
     */
    private function offeredTo(?int $characterId, string $action, array $declaration): bool
    {
        $audience = $declaration['available_to'];
        if ($characterId === null) {
            return in_array('narrator', $audience, true);
        }
        if (!in_array('npc', $audience, true) || !in_array('follower', $audience, true)) {
            $follower = in_array($characterId, array_column($this->context->core()->party(), 'characterId'), true);
            if (!in_array($follower ? 'follower' : 'npc', $audience, true)) {
                return false;
            }
        }
        if ($declaration['cooldown_seconds'] > 0) {
            // cooldown_scope "all" counts the action run by any NPC.
            $all = ($declaration['cooldown_scope'] ?? 'actor') === 'all';
            $last = PluginGameDAO::lastActionAt($this->context->id(), $action, $all ? null : $characterId);
            $until = $last?->modify('+' . $declaration['cooldown_seconds'] . ' seconds');
            if ($until !== null && $until > new DateTimeImmutable('now', new DateTimeZone('UTC'))) {
                return false;
            }
        }

        return true;
    }

    /**
     * Adds a background worker, run as "php bin/worker.php <id>:<name>".
     *
     * @throws InvalidArgumentException When the worker's name has no entry in the manifest "workers" object.
     */
    public function worker(WorkerInterface $worker): void
    {
        $name = $worker->name();
        if (!in_array($name, $this->workers, true)) {
            throw new InvalidArgumentException("Worker '{$name}' has no entry in the manifest \"workers\" object.");
        }
        $this->host->addWorker($this->context->id(), $name, $worker);
    }

    /**
     * Offers an object to plugins that require or suggest this one, under a lowercase snake_case name.
     *
     * @throws InvalidArgumentException When the name is not lowercase snake_case.
     */
    public function service(string $name, object $service): void
    {
        if (preg_match(ManifestReader::SERVICE_PATTERN, $name) !== 1) {
            throw new InvalidArgumentException("Service '{$name}' must be named in lowercase snake_case.");
        }
        $this->host->addService($this->context->id(), $name, $service);
    }

    /**
     * Refuses unknown hooks, hooks of another kind, and hooks missing from plugin.json.
     *
     * @param list<string> $kinds
     * @throws InvalidArgumentException When the hook cannot be used this way.
     */
    private function check(string $hook, array $kinds, string $method): void
    {
        $kind = Hooks::kindOf($hook);
        if ($kind === null) {
            throw new InvalidArgumentException("'{$hook}' is not a hook.");
        }
        if (!in_array($kind, $kinds, true)) {
            throw new InvalidArgumentException("'{$hook}' is a {$kind} hook and cannot be used with {$method}.");
        }
        if (!in_array($hook, $this->declaredHooks, true)) {
            throw new InvalidArgumentException("'{$hook}' is used but not listed in the \"hooks\" of plugin.json.");
        }
    }
}
