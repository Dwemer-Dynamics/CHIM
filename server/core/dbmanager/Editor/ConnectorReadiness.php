<?php

/** Reports saved connector configuration without requesting text, speech or images. */
declare(strict_types=1);

namespace Chim\Core\DbManager\Editor;

use Chim\Core\Entities\System\ApiBadge;
use Chim\Core\Entities\System\ApiKeyPolicy;
use Chim\Core\Entities\System\LlmConnector;
use Chim\Lib\SharedKeyUnavailableException;
use Chim\Core\Entities\System\TtsConnector;
use Chim\Core\Entities\System\SttConnector;
use Chim\Core\Entities\System\IttConnector;
use Chim\Drivers\Llm\LLMWrapper;
use Chim\Drivers\Llm\Exception\DriverConfigurationException;
use Chim\Drivers\Tts\TTSWrapper;
use Chim\Drivers\Tts\Exception\TTSConfigurationException;
use Chim\Drivers\Stt\STTWrapper;
use Chim\Drivers\Stt\Exception\STTConfigurationException;
use Chim\Drivers\Itt\SceneDescription;
use Doctrine\DBAL\Connection;
use InvalidArgumentException;

final class ConnectorReadiness
{
    public const TYPES = ['llm', 'tts', 'stt', 'itt'];

    /** Uses the editor's connection; no separate database or credential store is created. */
    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * Lists existing shared key records, never their values or fragments.
     *
     * source is local or global. A local badge is configured when its value is
     * not blank; a linked one when its global key is listed as active for the
     * provider it was bound for. A linked badge's retained local value never counts.
     */
    public function badges(): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT id, label, CASE WHEN api_key IS NOT NULL AND LENGTH(TRIM(api_key, ?)) > 0 THEN 1 ELSE 0 END AS configured, '
            . 'shared_key_id, shared_provider FROM core_api_badge ORDER BY label, id', [" \t\n\r\v"]
        );
        return ApiBadge::validating(fn (): array => array_map(fn (array $row): array => [
            'id' => (int) $row['id'], 'label' => $row['label'], 'configured' => $this->configured($row, null),
            'source' => $row['shared_key_id'] === null ? 'local' : 'global',
        ], $rows));
    }

    /**
     * Tells whether a badge row can give a key: a non-blank local value, or a listed global key at $origin when given.
     */
    private function configured(array $row, ?string $origin): bool
    {
        if ($row['shared_key_id'] === null) {
            return (bool) $row['configured'];
        }
        try {
            return ApiBadge::listedKey(strtolower((string) $row['shared_key_id']), (string) $row['shared_provider'], $origin) !== null;
        } catch (SharedKeyUnavailableException) {
            return false;
        }
    }

    /**
     * Checks the selected record with the same constructors used by runtime, without opening a request.
     *
     * $decision is a typed-choice assignment: a chat connector is incomplete, and a decision connector is
     * checked with the decisions driver rather than a chat wrapper.
     */
    public function inspect(string $type, ?int $id, bool $dialogue = false, bool $decision = false): array
    {
        if (!in_array($type, self::TYPES, true)) {
            throw new InvalidArgumentException('Unknown connector type.');
        }
        $result = ['label' => null, 'model' => null, 'missing' => false, 'badge' => null,
            'readiness' => ['status' => 'disabled', 'message' => 'Disabled.', 'provider_tested' => false]];
        if ($id === null) {
            return $result;
        }
        $entity = match ($type) {
            'llm' => LlmConnector::findById($id),
            'tts' => TtsConnector::findById($id),
            'stt' => SttConnector::findById($id),
            'itt' => IttConnector::findById($id),
        };
        $result['readiness'] = ['status' => 'incomplete', 'message' => 'The selected connector is missing.', 'provider_tested' => false];
        if ($entity === null) {
            $result['missing'] = true;
            return $result;
        }
        $fields = $type === 'llm' ? 'label, model, api_badge_id, url, driver' : 'label, metadata, api_badge_id, url, driver';
        $record = $this->connection->fetchAssociative("SELECT {$fields} FROM core_{$type}_connector WHERE id = ?", [$id]);
        if ($record === false) {
            $result['missing'] = true;
            return $result;
        }
        $result['label'] = $record['label'];
        $metadata = json_decode($record['metadata'] ?? '{}', true) ?? [];
        $model = $type === 'llm' ? $record['model'] : ($metadata['model'] ?? null);
        $result['model'] = is_string($model) ? $model : null;
        $url = trim((string) $record['url']);
        $parts = parse_url($url);
        $decisionOnly = $type === 'llm' && LLMWrapper::isDecisionOnly($result['model'], $parts ?: []);
        if ($decision && !$decisionOnly) {
            $result['readiness']['message'] = 'The selected connector is not a decision router.';
            return $result;
        }
        if ($dialogue && $decisionOnly) {
            $result['readiness']['message'] = 'The selected connector is a decision router.';
            return $result;
        }
        $badgeId = $record['api_badge_id'] === null ? null : (int) $record['api_badge_id'];
        // On servers with Global defaults, inspect only catalog metadata. Never resolve a credential for this response.
        if (method_exists(ApiBadge::class, 'connectorKey')) {
            try {
                $result['global_key_configured'] = ApiBadge::validating(
                    fn (): bool => ApiBadge::connectorKey(null, $type, $record + ['model' => $result['model']]) === ApiBadge::VALIDATION_PLACEHOLDER
                );
            } catch (SharedKeyUnavailableException) {
                $result['global_key_configured'] = false;
            }
        }

        if ($badgeId !== null) {
            // Fetch a presence flag, not the key, for display. Drivers resolve the selected badge themselves.
            $badge = $this->connection->fetchAssociative(
                'SELECT id, label, CASE WHEN api_key IS NOT NULL AND LENGTH(TRIM(api_key, ?)) > 0 THEN 1 ELSE 0 END AS configured, '
                . 'shared_key_id, shared_provider FROM core_api_badge WHERE id = ?', [" \t\n\r\v", $badgeId]
            );
            $linked = $badge !== false && $badge['shared_key_id'] !== null;
            $use = ApiKeyPolicy::connectorUse($type, ['driver' => $record['driver'], 'url' => $record['url'], 'model' => $result['model']]);
            $result['badge'] = ['id' => $badgeId, 'label' => $badge['label'] ?? null,
                'configured' => $badge !== false && ApiBadge::validating(fn (): bool => $this->configured($badge, $use['origin'])),
                'source' => $linked ? 'global' : 'local'];
            if ($linked && !$result['badge']['configured']) {
                $result['readiness']['message'] = 'The linked global key is unavailable for this connector. Check it in DwemerDistro or choose another key.';
                return $result;
            }
            // An empty local key is filled from the matching DwemerDistro global key when there is exactly one.
            if (!$result['badge']['configured'] && !$linked && $badge !== false && ($result['global_key_configured'] ?? false)) {
                $result['badge']['source'] = 'global_default';
            } elseif (!$result['badge']['configured']) {
                $result['readiness']['message'] = 'The selected shared API key is empty or missing. Choose an existing populated key record.';
                return $result;
            }
        }
        // Some compatible LLM drivers only check the scheme; this check also needs a full address.
        if (!($type === 'tts' && $url === '') && ((!$dialogue && filter_var($url, FILTER_VALIDATE_URL) === false)
            || !is_array($parts) || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            || empty($parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment']))) {
            $result['readiness']['message'] = 'Use a full HTTP or HTTPS endpoint without embedded credentials or a fragment.';
            return $result;
        }
        try {
            // These constructors validate only. Never call open/run/transcribe/describe/listVoices here.
            // A linked badge is checked from global key metadata; no secret is resolved.
            ApiBadge::validating(static fn () => $decision
                ? LLMWrapper::forDecisionConnector($entity)
                : match ($type) {
                    'llm' => LLMWrapper::fromConnector($entity),
                    'tts' => TTSWrapper::fromConnector($entity),
                    'stt' => STTWrapper::fromConnector($entity),
                    'itt' => SceneDescription::validateConfiguration($entity),
                });
            $result['readiness'] = ['status' => 'configured', 'message' => 'Configuration valid; provider not tested.', 'provider_tested' => false];
        } catch (DriverConfigurationException | TTSConfigurationException | STTConfigurationException | InvalidArgumentException) {
            // Exceptions can contain user-entered URLs/options. Return fixed text, never raw details.
            $result['readiness']['message'] = 'Check the driver, endpoint, model, options and required shared API key.';
        }
        return $result;
    }
}
