<?php

/**
 * Turns a plugin row into the status the game reads (sync.md "States" and "Reasons").
 *
 * chim keeps its own PluginState; the game sees a smaller set of wire
 * states, each with the code CHIM_API.GetPluginStatus returns, plus a
 * reason code and a short message for the player.
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager;

use Chim\Core\Entities\System\Plugin;

final class PluginStatus
{
    // Wire state => GetPluginStatus code.
    public const CODES = [
        'disabled' => 0,
        'pending' => 1,
        'enabled' => 2,
        'user_disabled' => 3,
        'incompatible' => 4,
        'failed' => 5,
        'missing_game_file' => 6,
    ];

    private const MAX_MESSAGE_LENGTH = 200;

    /**
     * Returns the wire status of one plugin row.
     *
     * @return array{state: string, code: int, version: string, source: string, reason: string|null, message: string}
     */
    public static function of(Plugin $row): array
    {
        $reason = $row->getStateReason();
        [$state, $reason] = match (PluginState::tryFrom($row->getState())) {
            PluginState::Enabled => ['enabled', null],
            PluginState::Disabled => $row->isUserDisabled() ? ['user_disabled', 'user'] : ['disabled', $reason],
            PluginState::Missing => ['disabled', $reason],
            PluginState::NeedsUpgrade => ['pending', $reason],
            PluginState::Incompatible => [$reason === 'missing_game_file' ? 'missing_game_file' : 'incompatible', $reason ?? 'needs_newer_server_api'],
            PluginState::AutoDisabled => ['failed', 'auto_disabled'],
            default => ['failed', $reason ?? 'bad_manifest'],
        };

        return self::make($state, $row->getVersion(), $row->getSource(), $reason, $state === 'enabled' ? '' : (string) $row->getLastError());
    }

    /**
     * Builds a wire status from its parts, shortening the message to what the game shows.
     *
     * @return array{state: string, code: int, version: string, source: string, reason: string|null, message: string}
     */
    public static function make(string $state, string $version, string $source, ?string $reason, string $message = ''): array
    {
        $message = trim((string) preg_replace('/\s+/', ' ', $message));
        if (mb_strlen($message) > self::MAX_MESSAGE_LENGTH) {
            $message = mb_substr($message, 0, self::MAX_MESSAGE_LENGTH - 3) . '...';
        }

        return [
            'state' => $state,
            'code' => self::CODES[$state],
            'version' => $version,
            'source' => $source,
            'reason' => $reason,
            'message' => $message,
        ];
    }
}
