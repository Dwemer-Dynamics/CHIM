<?php

/**
 * Checks the playthrough-copy routes of /api/v1/edit/playthrough-copies, apart from HTTP.
 *
 * Every method, including GET, must be machine-local and carry same-origin JSON
 * with X-Chim-Request: playthrough-copies. The client names a playthrough and a
 * short label, or the ids of copies to clean up. The runtime document stays on
 * the server. Cleanup moves named archives, including a copy of the active
 * playthrough, and does not delete that playthrough.
 */
declare(strict_types=1);

namespace Chim\Managers\PlaythroughCopies;

use Chim\Core\DbManager\Dao\PlaythroughCopyDAO;
use Chim\Lib\LocalAccess;
use Chim\Managers\PluginManager\Api\Hooks;
use Chim\Managers\PluginManager\Api\Payload\PlaythroughCopiedEvent;
use Chim\Managers\PluginManager\PluginHost;
use Chim\Lib\SameOriginRequest;
use InvalidArgumentException;
use LogicException;

final class PlaythroughCopyEditor
{
    public const MARKER = 'playthrough-copies';

    public const LABEL_MAX = 128;

    public const MAX_BODY_BYTES = 4096;

    public const COPY_LIMIT = PlaythroughCopyDAO::COPY_LIMIT;

    private const UUID = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';

    /**
     * Returns why a request is refused before any database work, or null when it may go on.
     *
     * GET is included: SameOriginRequest also requires Content-Type application/json.
     *
     * @param array<string, mixed> $server The request's $_SERVER values.
     */
    public static function refusal(array $server, string $method): ?string
    {
        if ($method === '' || !LocalAccess::allows($server)) {
            return 'forbidden';
        }

        return SameOriginRequest::check($server, self::MARKER) ? null : 'invalid_origin';
    }

    /**
     * Reads the path after /edit/playthrough-copies.
     *
     * @param list<string> $key
     * @return array{kind: 'collection'}|array{kind: 'cleanup-preview'}|array{kind: 'cleanup'}|array{kind: 'restore', copy_id: string}|array{kind: 'recover', copy_id: string}|null
     */
    public static function readPath(array $key): ?array
    {
        if ($key === []) {
            return ['kind' => 'collection'];
        }
        if ($key === ['cleanup-preview']) {
            return ['kind' => 'cleanup-preview'];
        }
        if ($key === ['cleanup']) {
            return ['kind' => 'cleanup'];
        }
        if (count($key) === 2 && preg_match(self::UUID, $key[0]) === 1 && ($key[1] === 'restore' || $key[1] === 'recover')) {
            return ['kind' => $key[1], 'copy_id' => $key[0]];
        }

        return null;
    }

    /**
     * Returns the methods one accepted path allows.
     *
     * @param array{kind: 'collection'}|array{kind: 'cleanup-preview'}|array{kind: 'cleanup'}|array{kind: 'restore', copy_id: string}|array{kind: 'recover', copy_id: string} $path
     * @return list<string>
     */
    public static function methods(array $path): array
    {
        return $path['kind'] === 'collection' ? ['GET', 'POST'] : ['POST'];
    }

    /**
     * Reads a create, preview, cleanup, restore or recover body.
     *
     * A create body is only playthrough_id and label. Cleanup names a preview
     * token, not a playthrough. One copy is a one-element copy_ids list.
     *
     * @param array{kind: 'collection'}|array{kind: 'cleanup-preview'}|array{kind: 'cleanup'}|array{kind: 'restore', copy_id: string}|array{kind: 'recover', copy_id: string} $path
     * @return array{playthrough_id: string, label: string}|array{copy_ids: list<string>}|array{preview_token: string}|array{}
     * @throws InvalidArgumentException When the body is the wrong shape.
     * @throws JsonException When the body is not JSON.
     */
    public static function readBody(string|false $raw, array $path): array
    {
        if ($raw === false || $raw === '') {
            throw new InvalidArgumentException('The playthrough copy request must be a JSON object.');
        }
        if (strlen($raw) > self::MAX_BODY_BYTES) {
            throw new InvalidArgumentException('too_large');
        }
        $document = json_decode($raw, false, 8, JSON_THROW_ON_ERROR);
        if (!$document instanceof \stdClass) {
            throw new InvalidArgumentException('The playthrough copy request must be a JSON object.');
        }
        if ($path['kind'] === 'restore' || $path['kind'] === 'recover') {
            if (get_object_vars($document) !== []) {
                $name = $path['kind'] === 'restore' ? 'Restore' : 'Recover';
                throw new InvalidArgumentException($name . ' takes an empty JSON object.');
            }

            return [];
        }
        if ($path['kind'] === 'cleanup-preview') {
            return ['copy_ids' => self::copyIds($document)];
        }
        if ($path['kind'] === 'cleanup') {
            return ['preview_token' => self::previewToken($document)];
        }
        $fields = get_object_vars($document);
        $names = array_keys($fields);
        sort($names);
        if ($names !== ['label', 'playthrough_id']) {
            throw new InvalidArgumentException('The request must have exactly playthrough_id and label.');
        }
        if (!is_string($fields['playthrough_id']) || preg_match(self::UUID, $fields['playthrough_id']) !== 1) {
            throw new InvalidArgumentException('The playthrough ID must be a lowercase UUID.');
        }

        return ['playthrough_id' => $fields['playthrough_id'], 'label' => self::label($fields['label'])];
    }

    /**
     * Lists copies or stores or restores one, after the route checks have passed.
     *
     * @param array{kind: 'collection'}|array{kind: 'cleanup-preview'}|array{kind: 'cleanup'}|array{kind: 'restore', copy_id: string}|array{kind: 'recover', copy_id: string} $path
     * @param array{playthrough_id: string, label: string}|array{copy_ids: list<string>}|array{preview_token: string}|array{}|null $command Null on GET.
     * @return array{status: int, body: array<string, mixed>}
     */
    public static function answer(array $path, ?array $command): array
    {
        if ($path['kind'] === 'collection' && $command === null) {
            $rows = PlaythroughCopyDAO::listCopies();

            return ['status' => 200, 'body' => [
                'playthroughs' => array_map(self::playthroughView(...), $rows['playthroughs']),
                'copies' => array_map(self::copyView(...), $rows['copies']),
                'deleted_copies' => array_map(self::deletedCopyView(...), $rows['deleted_copies']),
            ]];
        }
        if ($path['kind'] === 'collection') {
            if (!isset($command['playthrough_id'], $command['label'])) {
                throw new LogicException('Create requires a playthrough and a label.');
            }
            $created = PlaythroughCopyDAO::create($command['playthrough_id'], $command['label']);
            if ($created === null) {
                return ['status' => 404, 'body' => ['error' => 'not_found']];
            }
            // Plugins may snapshot their own playthrough data under the copy id.
            PluginHost::shared()->defer(Hooks::PLAYTHROUGH_COPIED, new PlaythroughCopiedEvent(
                (string) $created['playthrough_id'], (string) $created['copy_id'], (string) $created['label'], PlaythroughCopiedEvent::CREATED
            ));

            return ['status' => 201, 'body' => self::copyView($created)];
        }
        if ($path['kind'] === 'cleanup-preview') {
            if (!isset($command['copy_ids'])) {
                throw new LogicException('Cleanup preview requires copy_ids.');
            }
            $preview = PlaythroughCopyDAO::previewCleanup($command['copy_ids']);
            if ($preview === null) {
                return ['status' => 404, 'body' => ['error' => 'not_found']];
            }

            return ['status' => 200, 'body' => [
                'preview_token' => $preview['preview_token'],
                'expires_at' => $preview['expires_at'],
                'copies' => array_map(self::copyView(...), $preview['copies']),
            ]];
        }
        if ($path['kind'] === 'cleanup') {
            if (!isset($command['preview_token'])) {
                throw new LogicException('Cleanup requires a preview token.');
            }
            $result = PlaythroughCopyDAO::cleanup($command['preview_token']);

            return match ($result['result']) {
                'cleaned' => ['status' => 200, 'body' => $result['body']],
                'not_found' => ['status' => 404, 'body' => ['error' => 'not_found']],
                'expired', 'stale' => ['status' => 409, 'body' => ['error' => $result['result']]],
            };
        }
        if ($path['kind'] === 'recover') {
            return match (PlaythroughCopyDAO::recover($path['copy_id'])) {
                'recovered' => ['status' => 200, 'body' => ['recovered' => true]],
                'not_found' => ['status' => 404, 'body' => ['error' => 'not_found']],
                'unrecoverable' => ['status' => 409, 'body' => ['error' => 'unrecoverable']],
            };
        }
        $result = PlaythroughCopyDAO::restore($path['copy_id']);
        if ($result === 'restored') {
            // Plugins may put back their own snapshot of this copy. The header is read after the restore.
            foreach (PlaythroughCopyDAO::listCopies()['copies'] as $copy) {
                if ($copy['copy_id'] === $path['copy_id']) {
                    PluginHost::shared()->defer(Hooks::PLAYTHROUGH_COPIED, new PlaythroughCopiedEvent(
                        $copy['playthrough_id'], $copy['copy_id'], $copy['label'], PlaythroughCopiedEvent::RESTORED
                    ));
                    break;
                }
            }
        }

        return match ($result) {
            'restored' => ['status' => 200, 'body' => ['restored' => true]],
            'not_found' => ['status' => 404, 'body' => ['error' => 'not_found']],
            'refused' => ['status' => 409, 'body' => ['error' => 'refused']],
        };
    }

    /**
     * The playthrough list item. Only the three published fields are kept.
     *
     * @param array<string, mixed> $row
     * @return array{playthrough_id: string, active: bool, last_saved_gamets: ?int}
     */
    public static function playthroughView(array $row): array
    {
        $gamets = $row['last_saved_gamets'] ?? null;

        return [
            'playthrough_id' => (string) $row['playthrough_id'],
            'active' => $row['active'] === true || $row['active'] === 1 || $row['active'] === '1'
                || $row['active'] === 't' || $row['active'] === 'true',
            'last_saved_gamets' => $gamets === null || $gamets === '' ? null : (int) $gamets,
        ];
    }

    /**
     * The copy list item. A payload column on the row is left out.
     *
     * @param array<string, mixed> $row
     * @return array{copy_id: string, playthrough_id: string, label: string, created_at: string}
     */
    public static function copyView(array $row): array
    {
        return [
            'copy_id' => (string) $row['copy_id'],
            'playthrough_id' => (string) $row['playthrough_id'],
            'label' => (string) $row['label'],
            'created_at' => (string) $row['created_at'],
        ];
    }

    /**
     * A cleaned copy header. Same fields as a live copy, plus when it was moved.
     *
     * @param array<string, mixed> $row
     * @return array{copy_id: string, playthrough_id: string, label: string, created_at: string, deleted_at: string}
     */
    public static function deletedCopyView(array $row): array
    {
        return self::copyView($row) + ['deleted_at' => (string) $row['deleted_at']];
    }

    /**
     * Checks a label: 1 to LABEL_MAX characters, not blank, without control characters.
     */
    private static function label(mixed $value): string
    {
        if (!is_string($value) || $value === '' || trim($value) === ''
            || mb_strlen($value) > self::LABEL_MAX || preg_match('/\p{Cc}/u', $value) === 1) {
            throw new InvalidArgumentException(
                'label must be text of at most ' . self::LABEL_MAX . ' characters without control characters.'
            );
        }

        return $value;
    }

    /**
     * Reads the exact copy ids a cleanup preview may name. One id is the same list.
     *
     * @return list<string>
     */
    private static function copyIds(\stdClass $document): array
    {
        $fields = get_object_vars($document);
        if (array_keys($fields) !== ['copy_ids']) {
            throw new InvalidArgumentException('The request must have exactly copy_ids.');
        }
        $ids = $fields['copy_ids'];
        if (!is_array($ids) || !array_is_list($ids)) {
            throw new InvalidArgumentException(self::copyIdMessage());
        }
        $copyIds = [];
        foreach ($ids as $id) {
            if (!is_string($id) || preg_match(self::UUID, $id) !== 1) {
                throw new InvalidArgumentException(self::copyIdMessage());
            }
            $copyIds[] = $id;
        }
        if ($copyIds === [] || count($copyIds) > self::COPY_LIMIT || count($copyIds) !== count(array_unique($copyIds))) {
            throw new InvalidArgumentException(self::copyIdMessage());
        }

        return $copyIds;
    }

    /**
     * Reads the preview token a cleanup consumes. A playthrough id is not accepted.
     */
    private static function previewToken(\stdClass $document): string
    {
        $fields = get_object_vars($document);
        if (array_keys($fields) !== ['preview_token']) {
            throw new InvalidArgumentException('The request must have exactly preview_token.');
        }
        if (!is_string($fields['preview_token']) || preg_match(self::UUID, $fields['preview_token']) !== 1) {
            throw new InvalidArgumentException('preview_token must be a lowercase UUID.');
        }

        return $fields['preview_token'];
    }

    /**
     * The shared refusal for a copy id list.
     */
    private static function copyIdMessage(): string
    {
        return 'copy_ids must be 1 to ' . self::COPY_LIMIT . ' distinct lowercase UUIDs.';
    }
}
