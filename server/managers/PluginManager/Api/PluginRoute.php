<?php

/**
 * An HTTP request to one of a plugin's routes, under /api/v1/plugin/<id>/.
 *
 * The plugin's own SKSE plugin can call its routes through CHIM's connection
 * (ChimApiV1::callRoute, POST /api/v1/plugins/route). Such a request carries $game: the load it came from.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api;

final class PluginRoute
{
    /**
     * @param string $path The path after /api/v1/plugin/<id>/, such as "relationships/12".
     * @param array<string, string> $parameters Values of the {name} parts of the route pattern.
     * @param array<string, string> $query
     * @param array{playthrough_id: string, session_id: string}|null $game The load the game sent the call from, for a
     *     call forwarded by CHIM for the plugin's own plugin; null for a call to /api/v1/plugin/<id>/.
     */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $parameters,
        public readonly string $body,
        public readonly array $query = [],
        public readonly ?array $game = null,
    ) {
    }

    /**
     * Tells whether CHIM forwarded this call from the game for the plugin's own plugin.
     */
    public function fromGame(): bool
    {
        return $this->game !== null;
    }

    /**
     * Returns the body decoded as a JSON object, or null when it is not one.
     *
     * @return array<string, mixed>|null
     */
    public function json(): ?array
    {
        $data = json_decode($this->body, true);

        return is_array($data) ? $data : null;
    }
}
