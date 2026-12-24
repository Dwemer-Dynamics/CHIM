<?php

/**
 * One offered action after its arguments have been checked, ready for the plugin's server handler.
 *
 * The reply is the one the model wrote. This object has no way to change the prompt, call the game, or open a route.
 * settings holds the declared metadata values when the provider opted in, and is empty otherwise.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api;

use Chim\Managers\PluginManager\Api\Payload\DialogueReplyPayload;

final class ActionCall
{
    /**
     * @param array<string, bool|int|float|string> $arguments Argument name => the checked value: text for target and item,
     *                                                     the typed value for the others. An absent optional argument is
     *                                                     omitted, or holds its default.
     * @param array<string, bool|int|string> $settings Declared metadata values the handler can read. Empty when none were declared.
     */
    public function __construct(
        public readonly string $id,
        public readonly string $wireName,
        public readonly int $version,
        public readonly array $arguments,
        public readonly DialogueReplyPayload $reply,
        public readonly array $settings = [],
    ) {
    }

    /**
     * Returns the same call with the declared metadata values attached.
     *
     * @param array<string, bool|int|string> $settings
     */
    public function withSettings(array $settings): self
    {
        return new self($this->id, $this->wireName, $this->version, $this->arguments, $this->reply, $settings);
    }
}
