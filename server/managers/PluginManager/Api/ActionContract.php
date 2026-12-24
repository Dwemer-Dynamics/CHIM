<?php

/**
 * The fixed declaration of one plugin action: who owns it, the name the model writes, and which arguments are real.
 *
 * Version 1 runs the plugin's handler on the server. A copy is stored when the action is registered.
 * The wire name and owner stay fixed. target and item bind to the dialogue's own fields; other arguments are typed and the
 * model writes them in action_args. Arguments the server cannot check are reported and left out of the prompt.
 * metadata is absent unless the provider opts in. Older declarations stay as they are.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api;

use Chim\Managers\PluginManager\Api\Payload\DialogueReplyPayload;
use InvalidArgumentException;

final class ActionContract
{
    /** The declaration shape this server knows how to run. */
    public const VERSION = 1;

    /** The handler runs inside chim. No other execution is offered. */
    public const EXECUTION_SERVER = 'server';

    /** Asked-for behaviour this server does not perform for an action. */
    public const CAPABILITY_CLIENT_RPC = 'client_rpc';

    public const CAPABILITY_HTTP_DISPATCH = 'http_dispatch';

    public const CAPABILITY_CONTEXT_MUTATION = 'context_mutation';

    public const CAPABILITY_SCRIPT = 'script';

    /** Reply field each bindable argument is read from. */
    private const REPLY_FIELDS = [
        'target' => 'action_target',
        'item' => 'action_item',
    ];

    /** @var list<ActionArgument> */
    private array $arguments;

    /** @var list<string> */
    private array $capabilities;

    /**
     * @param list<ActionArgument> $arguments
     * @param list<string> $capabilities Behaviour the author asked for. Unsupported entries are reported, not offered.
     */
    private function __construct(
        public readonly int $version,
        public readonly string $wireName,
        public readonly string $execution,
        array $arguments,
        array $capabilities,
        public readonly string $pluginId,
        public readonly ?ActionMetadataOptIn $metadata = null,
    ) {
        $this->arguments = array_values($arguments);
        $this->capabilities = array_values($capabilities);
    }

    /**
     * Declares a version-1 server action. $capabilities are recorded even when this server cannot perform them.
     *
     * @param list<ActionArgument> $arguments
     * @param list<string> $capabilities
     * @throws InvalidArgumentException When an entry is not an argument or a capability name.
     */
    public static function server(
        string $wireName,
        array $arguments = [],
        array $capabilities = [],
        ?ActionMetadataOptIn $metadata = null,
    ): self {
        return self::request(self::VERSION, $wireName, self::EXECUTION_SERVER, $arguments, $capabilities, $metadata);
    }

    /**
     * Builds a declaration of any version and execution so registration can refuse what it does not run.
     *
     * $metadata is the opt-in editable copy. Null leaves the action without owner metadata.
     *
     * @param list<ActionArgument> $arguments
     * @param list<string> $capabilities
     * @throws InvalidArgumentException When an entry is not an argument or a capability name.
     */
    public static function request(
        int $version,
        string $wireName,
        string $execution,
        array $arguments = [],
        array $capabilities = [],
        ?ActionMetadataOptIn $metadata = null,
    ): self {
        foreach ($arguments as $argument) {
            if (!$argument instanceof ActionArgument) {
                throw new InvalidArgumentException('An action argument must be an ActionArgument.');
            }
        }
        foreach ($capabilities as $capability) {
            if (!is_string($capability) || trim($capability) === '') {
                throw new InvalidArgumentException('An action capability must be a non-empty string.');
            }
        }

        return new self($version, $wireName, $execution, $arguments, $capabilities, '', $metadata);
    }

    /**
     * Returns a copy owned by one plugin. The stable id is that owner plus the wire name.
     */
    public function withOwner(string $pluginId): self
    {
        if ($this->pluginId === $pluginId) {
            return $this;
        }

        return new self(
            $this->version,
            $this->wireName,
            $this->execution,
            $this->arguments,
            $this->capabilities,
            $pluginId,
            $this->metadata,
        );
    }

    /**
     * Returns the id that stays with this plugin even though the model writes only the wire name.
     */
    public function scopedId(): string
    {
        return $this->pluginId . '/' . $this->wireName;
    }

    /**
     * Returns why registration must refuse this declaration. An empty list means it may be offered.
     *
     * @return list<string>
     */
    public function registrationProblems(): array
    {
        $problems = [];
        if ($this->version !== self::VERSION) {
            $problems[] = "Action declaration version {$this->version} is not offered. This server runs version " . self::VERSION . '.';
        }
        if ($this->execution !== self::EXECUTION_SERVER) {
            $problems[] = "Execution '{$this->execution}' is not offered. This server only runs the plugin's own handler.";
        }
        if (preg_match('/^[A-Za-z][A-Za-z0-9_]{0,63}$/', $this->wireName) !== 1) {
            $problems[] = "Wire name '{$this->wireName}' must start with a letter and hold only letters, digits and underscores.";
        }
        $seen = [];
        $typed = 0;
        foreach ($this->arguments as $argument) {
            if (isset($seen[$argument->name])) {
                $problems[] = "Argument '{$argument->name}' is declared more than once.";
            }
            if (!$argument->isBound() && ++$typed === ActionArgument::MAX_TYPED + 1) {
                $problems[] = 'At most ' . ActionArgument::MAX_TYPED . ' arguments besides target and item are offered.';
            }
            $seen[$argument->name] = true;
            if ($argument->required && $argument->rejection() !== null) {
                $problems[] = $argument->rejection() . ' A required argument the server cannot check is not registered.';
            }
        }

        return $problems;
    }

    /**
     * Returns the parts that will not be offered, including optional arguments and asked-for behaviour this server skips.
     *
     * @return list<string>
     */
    public function unsupported(): array
    {
        $notes = [];
        foreach ($this->capabilities as $capability) {
            $notes[] = match ($capability) {
                self::CAPABILITY_CLIENT_RPC => 'client_rpc is not offered: a plugin action does not call the game.',
                self::CAPABILITY_HTTP_DISPATCH => 'http_dispatch is not offered: a plugin action does not add an HTTP route.',
                self::CAPABILITY_CONTEXT_MUTATION => 'context_mutation is not offered: a plugin action does not change the dialogue context.',
                self::CAPABILITY_SCRIPT => 'script is not offered: a plugin action does not run an arbitrary script.',
                default => "'{$capability}' is not offered: server action execution does not include it.",
            };
        }
        $seen = [];
        foreach ($this->arguments as $argument) {
            if (isset($seen[$argument->name])) {
                $notes[] = "Argument '{$argument->name}' is declared more than once. Declarations with duplicates are refused.";
                continue;
            }
            $seen[$argument->name] = true;
            $rejection = $argument->rejection();
            if ($rejection !== null) {
                $notes[] = $rejection;
                continue;
            }
        }

        return $notes;
    }

    /**
     * Returns the arguments that are shown and checked, in declaration order, skipping duplicates and anything unbindable.
     *
     * @return list<ActionArgument>
     */
    public function offeredArguments(): array
    {
        $offered = [];
        foreach ($this->arguments as $argument) {
            if (isset($offered[$argument->name]) || $argument->rejection() !== null) {
                continue;
            }
            $offered[$argument->name] = $argument;
        }

        return array_values($offered);
    }

    /**
     * Returns the named lines the second call can fill.
     *
     * @return array<string, string>
     */
    public function resolverArguments(): array
    {
        $arguments = [];
        foreach ($this->offeredArguments() as $argument) {
            if ($argument->name === 'target' || $argument->name === 'item') {
                $arguments[$argument->name] = $argument->resolverText();
            }
        }

        return $arguments;
    }

    /**
     * Returns the typed arguments the model writes in action_args, as name => the line it reads.
     *
     * @return array<string, string>
     */
    public function typedArgumentLines(): array
    {
        $lines = [];
        foreach ($this->offeredArguments() as $argument) {
            if (!$argument->isBound()) {
                $lines[$argument->name] = $argument->promptText();
            }
        }

        return $lines;
    }

    /** Returns the description this turn offers, without argument instructions. */
    public function offeredDescription(?string $description): ?string
    {
        if ($description === null || trim($description) === '') {
            return null;
        }
        return preg_replace('/\s+/u', ' ', trim($description));
    }

    /**
     * Formats the single-step wire instructions on the same line as the action.
     *
     * @param array<string, string> $arguments
     */
    public static function singleStepArguments(array $arguments): string
    {
        $lines = [];
        foreach ($arguments as $name => $instruction) {
            $field = self::REPLY_FIELDS[$name] ?? null;
            if ($field !== null) {
                $lines[] = $field . ': ' . (preg_replace('/\s+/u', ' ', $instruction) ?? '');
            }
        }

        return $lines === [] ? '' : ' Reply fields: ' . implode(' ', $lines);
    }

    /**
     * Formats the typed arguments on the same line as the action: what the model writes in action_args.
     *
     * @param array<string, string> $lines typedArgumentLines() of the row.
     */
    public static function typedArguments(array $lines): string
    {
        $lines = array_filter($lines, static fn (mixed $line): bool => is_string($line) && $line !== '');

        return $lines === [] ? '' : ' ' . ActionArgument::REPLY_FIELD . ': ' . implode('; ', $lines);
    }

    /**
     * Checks the reply fields against the offered arguments. Null means the handler must not run; $problem says why.
     */
    public function bind(DialogueReplyPayload $reply, ?string &$problem = null): ?ActionCall
    {
        $problem = null;
        $values = [];
        $typed = [];
        foreach ($this->offeredArguments() as $argument) {
            if (!$argument->isBound()) {
                $typed[] = $argument;
                continue;
            }
            $field = self::REPLY_FIELDS[$argument->name];
            $raw = $reply->data[$field] ?? null;
            if ($raw === null || (is_string($raw) && trim($raw) === '')) {
                if ($argument->required) {
                    $problem = "{$field} is required.";

                    return null;
                }
                continue;
            }
            if (!is_string($raw)) {
                $problem = "{$field} is not text.";

                return null;
            }
            $value = trim($raw);
            if (strlen($value) > ActionArgument::MAX_BYTES) {
                $problem = "{$field} is longer than " . ActionArgument::MAX_BYTES . ' bytes.';

                return null;
            }
            if ($argument->type === 'enum' && !in_array($value, $argument->options(), true)) {
                $problem = "{$field} must be one of " . implode(', ', $argument->options()) . '.';

                return null;
            }
            $values[$argument->name] = $value;
        }
        $typedValues = ActionArgument::bindTyped($typed, $reply->data[ActionArgument::REPLY_FIELD] ?? null, $problem);
        if ($typedValues === null) {
            return null;
        }

        return new ActionCall($this->scopedId(), $this->wireName, $this->version, $values + $typedValues, $reply);
    }
}
