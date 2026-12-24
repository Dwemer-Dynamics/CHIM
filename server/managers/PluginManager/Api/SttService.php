<?php

/**
 * stt(): lets a plugin turn a recording into text with one of the user's speech-to-text connectors.
 *
 * The call blocks until the provider answers, so it belongs in workers, routes and deferred hooks. Inside a filter,
 * event or action the game waits on it throws a LogicException. The call is kept in the speech, transcription and
 * vision log with the request id plugin-<id>-…; the recording itself is never stored.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api;

use Chim\Core\DbManager\Database;
use Chim\Drivers\Stt\SpeechWav;
use Chim\Drivers\Stt\STTWrapper;
use Chim\Lib\Logger;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\PluginManager\PluginHost;
use Closure;
use InvalidArgumentException;
use LogicException;
use Throwable;

final class SttService
{
    /**
     * @param Closure(string, string): int $connectorOf Returns the connector id an stt_connector setting holds; 0 means none.
     *
     * @internal Built by the plugin context; plugins call $context->stt().
     */
    public function __construct(private readonly string $pluginId, private readonly Closure $connectorOf)
    {
    }

    /**
     * Returns the words of the recording, or '' when none were heard.
     *
     * $wav is a 16 kHz mono 16-bit PCM WAV of 0.3 to 15 seconds. $connectorSetting names a setting of type
     * stt_connector; null, or a setting holding 0, uses the Global speech-to-text connector.
     *
     * @throws InvalidArgumentException When the recording or the setting is not acceptable.
     * @throws ConnectorCallFailedException When no connector is chosen, it cannot be used or the provider failed.
     * @throws LogicException When called inside a filter, event or action the game waits on.
     */
    public function transcribe(string $wav, ?string $connectorSetting = null): string
    {
        if (PluginHost::inSynchronousHook()) {
            throw new LogicException('stt()->transcribe() waits for the provider, so it cannot run in a filter, event or action the game'
                . ' waits on. Call it from a deferred event, a worker or a route.');
        }
        SpeechWav::fromBytes($wav);
        $selected = $connectorSetting === null ? 0 : ($this->connectorOf)($connectorSetting, 'stt_connector');

        Database::boot();
        $connectorId = $selected > 0 ? $selected : (int) (new ConfigManager())->get(ConfigManager::STT_CONNECTOR_ID);
        if ($connectorId <= 0) {
            throw new ConnectorCallFailedException('No speech-to-text connector is chosen.');
        }
        // The speech log row carries this id as its request, so it shows which plugin made the call.
        $outerRequestId = Logger::requestId();
        Logger::setRequestId('plugin-' . $this->pluginId . '-' . bin2hex(random_bytes(6)));
        try {
            return STTWrapper::fromConnectorId($connectorId)->transcribe($wav);
        } catch (Throwable $exception) {
            throw new ConnectorCallFailedException('The speech-to-text call failed (' . $exception::class . ').', 0, $exception);
        } finally {
            Logger::setRequestId($outerRequestId);
        }
    }
}
