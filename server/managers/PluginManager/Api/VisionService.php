<?php

/**
 * vision(): lets a plugin describe an image with one of the user's vision connectors.
 *
 * The call blocks until the provider answers, so it belongs in workers, routes and deferred hooks. Inside a filter,
 * event or action the game waits on it throws a LogicException. The call is kept in the speech, transcription and
 * vision log with the request id plugin-<id>-…; the image itself is never stored.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api;

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\IttConnector;
use Chim\Drivers\Itt\SceneDescription;
use Chim\Lib\Logger;
use Chim\Managers\CharacterManager\NpcVision;
use Chim\Managers\PluginManager\PluginHost;
use Closure;
use InvalidArgumentException;
use LogicException;
use Throwable;

final class VisionService
{
    private const MAX_INSTRUCTION_CHARACTERS = 2000;

    /**
     * @param Closure(string, string): int $connectorOf Returns the connector id a vision_connector setting holds; 0 means none.
     *
     * @internal Built by the plugin context; plugins call $context->vision().
     */
    public function __construct(private readonly string $pluginId, private readonly Closure $connectorOf)
    {
    }

    /**
     * Returns the model's short text about the image, following the instruction.
     *
     * $jpeg is a JPEG of at most 512 KiB and 1280 pixels per side. $instruction is 1 to 2,000 characters.
     * $connectorSetting names a setting of type vision_connector; null, or a setting holding 0, uses the Global vision
     * connector.
     *
     * @throws InvalidArgumentException When the image, the instruction or the setting is not acceptable.
     * @throws ConnectorCallFailedException When no connector is chosen, it cannot be used or the provider failed.
     * @throws LogicException When called inside a filter, event or action the game waits on.
     */
    public function describe(string $jpeg, string $instruction, ?string $connectorSetting = null): string
    {
        if (PluginHost::inSynchronousHook()) {
            throw new LogicException('vision()->describe() waits for the provider, so it cannot run in a filter, event or action the game'
                . ' waits on. Call it from a deferred event, a worker or a route.');
        }
        SceneDescription::validateImage($jpeg);
        $instruction = trim($instruction);
        if ($instruction === '' || !mb_check_encoding($instruction, 'UTF-8') || mb_strlen($instruction) > self::MAX_INSTRUCTION_CHARACTERS) {
            throw new InvalidArgumentException('An instruction takes 1 to ' . self::MAX_INSTRUCTION_CHARACTERS . ' characters of valid UTF-8.');
        }
        $selected = $connectorSetting === null ? 0 : ($this->connectorOf)($connectorSetting, 'vision_connector');

        Database::boot();
        $connectorId = $selected > 0 ? $selected : NpcVision::connectorFor(null)['connector_id'];
        $connector = $connectorId === null ? null : IttConnector::findById($connectorId);
        if ($connector === null) {
            throw new ConnectorCallFailedException('No vision connector is chosen, or the chosen one no longer exists.');
        }
        // The vision log row carries this id as its request, so it shows which plugin made the call.
        $outerRequestId = Logger::requestId();
        Logger::setRequestId('plugin-' . $this->pluginId . '-' . bin2hex(random_bytes(6)));
        try {
            return SceneDescription::describe($connector, $jpeg, $instruction);
        } catch (Throwable $exception) {
            throw new ConnectorCallFailedException('The vision call failed (' . $exception::class . ').', 0, $exception);
        } finally {
            Logger::setRequestId($outerRequestId);
        }
    }
}
