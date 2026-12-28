<?php

/** Validates reusable authored templates; names never identify actors. */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\NpcBiographyTemplateDAO;
use Chim\Core\DbManager\Editor\EditError;
use InvalidArgumentException;

final class NpcBiographyTemplate
{
    public const TEXT_FIELDS = ['core', 'npc_static_bio', 'appearance', 'personality', 'sentiments', 'occupation',
        'speechstyle', 'voiceid', 'gender', 'race', 'refid', 'oghma_knowledge_tags', 'tts_filter_preset'];
    public const MAX_BATCH = 2000;
    public const MAX_TRANSFER_BYTES = 4194304;
    public const TRANSFER_FORMAT = 'chim-npc-biography-templates-1';

    /** Rejects unknown properties so import cannot silently lose authored values. */
    public static function keys(array $values, array $allowed): void
    {
        if (array_diff(array_keys($values), $allowed) !== []) {
            throw new InvalidArgumentException('Unknown biography template properties.');
        }
    }

    /** Normalizes a complete document, leaving unbound imports disabled until explicitly mapped. */
    public static function validate(array $values): array
    {
        self::keys($values, ['name', 'target', 'fields', 'enabled']);
        $name = $values['name'] ?? null;
        if (!is_string($name) || trim($name) !== $name || $name === '' || !mb_check_encoding($name, 'UTF-8')
            || mb_strlen($name) > 128 || mb_strlen(mb_strtolower($name)) > 128 || str_contains($name, "\0")) {
            throw new InvalidArgumentException('Template name must be nonblank UTF-8 text of at most 128 characters, without surrounding whitespace.');
        }
        $enabled = $values['enabled'] ?? false;
        if (!is_bool($enabled)) {
            throw new InvalidArgumentException('enabled must be a boolean.');
        }
        $target = $values['target'] ?? null;
        if ($target !== null) {
            if (!is_array($target) || !in_array($target['kind'] ?? null, ['actor', 'base'], true)) {
                throw new InvalidArgumentException('Target needs kind actor or base.');
            }
            $keys = $target['kind'] === 'actor' ? ['kind', 'plugin', 'formid', 'base_plugin', 'base_formid'] : ['kind', 'plugin', 'formid'];
            self::keys($target, $keys);
            foreach ($keys as $key) {
                $value = $target[$key] ?? null;
                if ($key === 'kind') {
                    continue;
                }
                if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
                    throw new InvalidArgumentException('Target identity fields must be UTF-8 text.');
                }
                if (str_contains($key, 'plugin')) {
                    $value = mb_strtolower(trim($value));
                    if (strlen($value) > 255 || !preg_match('/\A[^\x00-\x1F\/\\\\:]+\.(?:esm|esp|esl)\z/u', $value)) {
                        throw new InvalidArgumentException('Target plugins must be stable plugin filenames.');
                    }
                } else {
                    $value = strtoupper($value);
                    if (!preg_match('/\A00[0-9A-F]{6}\z/', $value) || $value === '00000000') {
                        throw new InvalidArgumentException('Target FormIDs must be eight local hexadecimal digits starting with 00, not runtime IDs.');
                    }
                }
                $target[$key] = $value;
            }
            // The player's reference is never an NPC target.
            if ($target['kind'] === 'actor' && $target['plugin'] === 'skyrim.esm' && $target['formid'] === '00000014') {
                throw new InvalidArgumentException('The player cannot be a biography target.');
            }
            $target = array_replace(array_fill_keys($keys, null), $target);
        } elseif ($enabled) {
            throw new InvalidArgumentException('Bind an explicit actor or base identity before enabling this template.');
        }
        $fields = $values['fields'] ?? [];
        if (!is_array($fields)) {
            throw new InvalidArgumentException('fields must be an object.');
        }
        unset($fields['skills']); // Ignore the retired field in older transfers.
        self::keys($fields, [...self::TEXT_FIELDS, 'goals']);
        foreach ($fields as $key => $value) {
            if ($key === 'goals') {
                $fields[$key] = NpcProfileValues::validateGoals($value);
                foreach ($fields[$key] ?? [] as $goal) {
                    if (str_contains($goal['text'], "\0")) {
                        throw new InvalidArgumentException('Goal text must not contain NUL characters.');
                    }
                }
            } elseif ($value !== null && (!is_string($value) || !mb_check_encoding($value, 'UTF-8')
                || str_contains($value, "\0") || mb_strlen($value) > 20000)) {
                throw new InvalidArgumentException('Biography text fields must be UTF-8 text of at most 20000 characters, or null.');
            } elseif ($key === 'sentiments') {
                // Kept as text; checked here so applying the template can write it to core_npc.sentiments.
                NpcProfileValues::validateSentimentSeed($value);
            }
        }
        ksort($fields);
        return ['name' => $name, 'target' => $target, 'fields' => $fields, 'enabled' => $enabled];
    }

    /** Computes the stable matching key; placed actors still require the separate exact base witness. */
    public static function targetKey(?array $target): ?string
    {
        return $target === null ? null : hash('sha256', $target['kind'] . "\n" . $target['plugin'] . "\n" . $target['formid']);
    }

    /** Validates paging and bounded text search before querying authored templates. */
    public static function page(array $query): array
    {
        $options = self::pageOptions($query);
        return NpcBiographyTemplateDAO::page($options['limit'], $options['offset'], $options['q'], $options['deleted'], $options['prefix'], $options['order']);
    }

    /** Shares bounded paging and literal name filters between authored and bundled biographies. */
    public static function pageOptions(array $query, bool $allowDeleted = true): array
    {
        self::keys($query, $allowDeleted ? ['limit', 'offset', 'q', 'deleted', 'prefix', 'order'] : ['limit', 'offset', 'q', 'prefix', 'order']);
        $order = $query['order'] ?? 'asc';
        if (!is_string($order) || ($order !== 'asc' && $order !== 'desc')) {
            throw new InvalidArgumentException('order must be asc or desc.');
        }
        $limit = filter_var($query['limit'] ?? '50', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 200]]);
        $offset = filter_var($query['offset'] ?? '0', FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        $q = $query['q'] ?? '';
        $prefix = $query['prefix'] ?? '';
        if ($limit === false || $offset === false || !is_string($q) || !mb_check_encoding($q, 'UTF-8') || str_contains($q, "\0") || mb_strlen($q) > 128
            || !is_string($prefix) || preg_match('/\A[a-zA-Z]?\z/', $prefix) !== 1
            || !in_array($query['deleted'] ?? 'false', ['true', 'false'], true)) {
            throw new InvalidArgumentException('Invalid biography paging, search or deleted filter.');
        }
        return ['limit' => $limit, 'offset' => $offset, 'q' => mb_strtolower($q),
            'deleted' => ($query['deleted'] ?? 'false') === 'true', 'prefix' => strtolower($prefix), 'order' => $order];
    }

    /** Checks opaque IDs before any detail or mutation lookup. */
    public static function id(string $id): string
    {
        if (!preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $id)) {
            throw new InvalidArgumentException('Invalid biography template ID.');
        }
        return $id;
    }

    /** Reads a template through the persistence boundary, including its recovery state. */
    public static function read(string $id): array
    {
        return NpcBiographyTemplateDAO::read(self::id($id));
    }

    /** Creates one fully validated authored template. */
    public static function create(array $body): array
    {
        return NpcBiographyTemplateDAO::createBatch([self::validate($body)])[0];
    }

    /** Uses one revision witness for content replacement, soft deletion and recovery. */
    public static function change(string $id, array $body, string $operation): array
    {
        self::id($id);
        self::keys($body, $operation === 'replace' ? ['expected_revision', 'document'] : ['expected_revision']);
        $revision = $body['expected_revision'] ?? null;
        if (!is_int($revision) || $revision < 1 || $revision > 2147483646) {
            throw new InvalidArgumentException('expected_revision must be an integer between 1 and 2147483646.');
        }
        $stored = self::read($id);
        if ($operation === 'replace') {
            if ($stored['deleted']) {
                throw EditError::conflict('Restore this template before editing it.');
            }
            if (!is_array($body['document'] ?? null)) {
                throw new InvalidArgumentException('document must be an object.');
            }
            $document = self::validate($body['document']);
        } else {
            $document = array_intersect_key($stored, array_flip(['name', 'target', 'fields', 'enabled']));
        }
        return NpcBiographyTemplateDAO::replace($id, $revision, $document, $operation === 'delete');
    }

    /** Creates a bounded, all-or-nothing batch; preview and commit use the same normalized content. */
    public static function import(array $body, bool $apply): array
    {
        self::keys($body, $apply ? ['items', 'preview_digest'] : ['items']);
        $items = $body['items'] ?? null;
        if (!is_array($items) || !array_is_list($items) || count($items) < 1 || count($items) > self::MAX_BATCH) {
            throw new InvalidArgumentException('Import needs between 1 and 2000 templates.');
        }
        $normalized = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                throw new InvalidArgumentException('Each template must be an object.');
            }
            $normalized[] = self::validate($item);
        }
        $encoded = json_encode($normalized, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        if (strlen($encoded) > self::MAX_TRANSFER_BYTES) {
            throw new InvalidArgumentException('Normalized biography import exceeds 4 MiB.');
        }
        $digest = hash('sha256', $encoded);
        if ($apply && ($body['preview_digest'] ?? null) !== $digest) {
            throw EditError::conflict('Import content changed. Preview it again.');
        }
        return $apply ? ['items' => NpcBiographyTemplateDAO::createBatch($normalized, 'import')] : ['items' => $normalized, 'preview_digest' => $digest, 'operation' => 'create_only'];
    }

    /** Validates an automatic import batch and inserts only templates that do not already exist. */
    public static function importAuto(array $items): array
    {
        if (!array_is_list($items) || count($items) < 1 || count($items) > self::MAX_BATCH) {
            throw new InvalidArgumentException('Import needs between 1 and 2000 templates.');
        }
        $normalized = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                throw new InvalidArgumentException('Each template must be an object.');
            }
            $normalized[] = self::validate($item);
        }
        $encoded = json_encode($normalized, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        if (strlen($encoded) > self::MAX_TRANSFER_BYTES) {
            throw new InvalidArgumentException('Normalized biography import exceeds 4 MiB.');
        }

        return NpcBiographyTemplateDAO::createMissingBatch($normalized);
    }

    /** Exports one consistent set of saved, undeleted authored documents without local row IDs. */
    public static function export(): array
    {
        return ['format' => self::TRANSFER_FORMAT, 'items' => NpcBiographyTemplateDAO::exportDocuments()];
    }

    /** Reviews the complete deletion/recovery set, then applies only that unchanged revision snapshot. */
    public static function bulk(array $body, bool $apply): array
    {
        self::keys($body, $apply ? ['operation', 'preview_digest'] : ['operation']);
        $operation = $body['operation'] ?? null;
        if (!in_array($operation, ['delete', 'restore'], true)) {
            throw new InvalidArgumentException('Bulk biography operation must be delete or restore.');
        }
        $digest = $body['preview_digest'] ?? null;
        if ($apply && (!is_string($digest) || !preg_match('/\A[0-9a-f]{64}\z/', $digest))) {
            throw new InvalidArgumentException('Bulk biography apply needs the reviewed preview digest.');
        }
        return NpcBiographyTemplateDAO::bulk($operation, $apply ? $digest : null);
    }
}
