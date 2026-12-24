<?php

declare(strict_types=1);

namespace Chim\Managers\TtsStudio;

use Chim\Core\DbManager\Dao\ConfigSettingDAO;
use Chim\Core\Entities\System\TtsConnector;
use Chim\Drivers\Tts\Exception\TTSConfigurationException;
use Chim\Drivers\Tts\TTSWrapper;
use Doctrine\DBAL\Exception;
use DomainException;
use LogicException;

/** Limits a Studio account voice binding to the saved connector that created it. */
final class StudioVoiceBindings
{
    public const KEY = 'tts.studio.voice_ledger';

    public static function scope(TtsConnector $connector): string
    {
        $driver = strtolower(trim((string) $connector->getDriver()));

        return hash('sha256', implode("\n", [
            $driver,
            rtrim(TTSWrapper::effectiveUrl($driver, $connector->getUrl()), '/'),
            (string) $connector->getApiBadgeId(),
            is_string($connector->getMetadata()['workspace'] ?? null) ? trim($connector->getMetadata()['workspace']) : '',
        ]));
    }

    /** @return array<string, string> */
    public static function runtimeMap(TtsConnector $connector): array
    {
        $driver = strtolower(trim((string) $connector->getDriver()));
        if (!in_array($driver, ['cartesia', 'inworld'], true) || $connector->getId() === null) {
            return [];
        }
        try {
            $ledger = ConfigSettingDAO::find(self::KEY)?->getValue();
        } catch (Exception | LogicException) {
            return [];
        }
        $rows = $ledger[(string) $connector->getId()] ?? [];
        if (!is_array($rows)) {
            return [];
        }
        $scope = self::scope($connector);
        $map = [];
        foreach ($rows as $voice => $binding) {
            if (is_string($voice) && is_array($binding) && ($binding['scope'] ?? null) === $scope
                && is_string($binding['provider_voice_id'] ?? null) && $binding['provider_voice_id'] !== '') {
                $map[$voice] = $binding['provider_voice_id'];
            }
        }

        return $map;
    }

    /**
     * Links or clones an Inworld or Cartesia voice the connector does not speak yet, from its local sample.
     *
     * Runs StudioAdmin's "sync": an account voice of the same name is linked,
     * otherwise one is cloned from the sample (a billed provider call), and the
     * binding is stored so every later line speaks it. A voice the connector
     * already speaks, through its voice map or an earlier binding, is left
     * alone. Returns true when a binding was added. Failures throw StudioAdmin's
     * codes, such as "unknown_sample", "not_configured" (no workspace) or "studio_busy".
     *
     * @param bool $lookupOnly An alternate voice may reuse an account binding but must never buy a clone.
     * @throws DomainException
     */
    public static function prepare(TtsConnector $connector, string $voiceId, bool $lookupOnly = false): bool {
        if (trim($voiceId) === '' || !in_array(strtolower(trim((string) $connector->getDriver())), ['cartesia', 'inworld'], true)) {
            return false;
        }
        try {
            if (TTSWrapper::fromConnector($connector)->speaksGameVoice($voiceId)) {
                return false;
            }
        } catch (TTSConfigurationException) {
            // The caller's own request reports the unusable connector.
            return false;
        }
        (new StudioAdmin())->prepareAccountVoice($connector, $voiceId, $lookupOnly);

        return true;
    }
}
