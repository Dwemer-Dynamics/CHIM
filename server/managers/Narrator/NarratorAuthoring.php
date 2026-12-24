<?php

/**
 * Checks and answers the offline ordinary narrator editor, apart from HTTP.
 *
 * GET lists playthroughs and, once a playthrough is named, the narrators the
 * editor has saved for it, and whether a witnessed sync has stored them. A POST creates one
 * (no id, no revision) or replaces one the caller still holds the revision of.
 * A create may also send a request id; the same id and settings return the
 * narrator that create already stored, and different settings are refused.
 * Settings are the six base fields and read_all_history, plus, optionally, any
 * of EXTRA_FIELDS (welcome, book, random, bored, quest, books-only and narrator
 * actions settings and the seven prompt texts) with the same types and limits
 * as a checkpoint edit. A setting left out stays as the branch has it. Nothing in
 * this table is a transcript.
 *
 * A POST {playthrough_id, narrator_id, expected_revision, action: "retire"}
 * retires one authored narrator: it is hidden from the list by default, no
 * longer counts towards the cap, and the next witnessed sync leaves it out of
 * that branch (older saves keep it). The shipped narrator cannot be retired.
 *
 * Every install also has one shipped narrator, The Narrator. Its id is the same
 * on every playthrough; the playthrough key keeps each copy separate. A list
 * with no playthrough returns that preset once, as default_narrator, and does
 * not store it. A known playthrough includes it in items, with built_in true,
 * even before a sync has stored a row. A row that already
 * owns the name takes that place, so the preset is not added beside it. GET
 * never writes. The row is stored only when an edit of that id and revision is
 * saved, or when a sync still has room for it, both under the playthrough lock.
 */
declare(strict_types=1);

namespace Chim\Managers\Narrator;

use Chim\Core\DbManager\Dao\NarratorAuthoredDAO;
use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\Profile;
use Chim\Lib\LocalAccess;
use Chim\Lib\SameOriginRequest;
use Chim\Managers\BookManager\NarratorBookSequence;
use Chim\Managers\MessageHandler\Message\MessageRequest;
use DateTimeImmutable;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use InvalidArgumentException;
use RuntimeException;

final class NarratorAuthoring
{
    public const MARKER = 'narrators';
    public const MAX_BODY_BYTES = 24576;
    public const MAX_NARRATORS = 32;

    /** The most rows a playthrough stores, retired ones included. */
    public const MAX_STORED = 128;
    public const MAX_REVISION = 2147483647;

    /** The shipped narrator. One id for every playthrough; the playthrough key scopes the row. */
    public const DEFAULT_ID = '6e617272-6174-4f72-8d65-6661756c7401';

    public const DEFAULT_NAME = 'The Narrator';

    /** The revision a playthrough list reports before the row exists, and the revision an edit of that item sends. */
    public const VIRTUAL_REVISION = 1;

    /** @var list<string> */
    public const BASE_FIELDS = ['name', 'personality', 'background', 'style', 'voice', 'profile_id'];

    /** @var list<string> */
    public const FIELDS = ['name', 'personality', 'background', 'style', 'voice', 'profile_id', 'read_all_history'];

    /** The optional settings an offline edit may also hold. @var list<string> */
    public const EXTRA_FIELDS = NarratorAuthoredDAO::EXTRA_FIELDS;

    /** The draft change that retires a narrator on the next sync. */
    public const RETIRE_CHANGE = 'retired';

    private const LIMITS = [
        'name' => 120,
        'personality' => 4000,
        'background' => 8000,
        'style' => 4000,
        'voice' => 256,
    ];

    private const UUID = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';

    /**
     * Returns why a request is refused before any database work, or null when it may go on.
     *
     * @param array<string, mixed> $server The request's $_SERVER values.
     */
    public static function refusal(array $server, string $method): ?string
    {
        if (!LocalAccess::allows($server)) {
            return 'forbidden';
        }

        return $method !== 'GET' && !SameOriginRequest::check($server, self::MARKER) ? 'invalid_origin' : null;
    }

    /**
     * Reads the optional playthrough query. Null lists playthroughs with no narrator rows.
     *
     * @param array<string, mixed> $query
     */
    public static function playthroughQuery(array $query): ?string
    {
        if ($query === []) {
            return null;
        }
        if (array_keys($query) !== ['playthrough_id'] || !is_string($query['playthrough_id'])
            || preg_match(self::UUID, $query['playthrough_id']) !== 1) {
            throw new InvalidArgumentException('The narrator list accepts only a playthrough_id.');
        }

        return $query['playthrough_id'];
    }

    /**
     * Reads a create or replace body. A create has a null id and a null revision; a replace has both.
     *
     * @return array{playthrough_id: string, narrator_id: ?string, expected_revision: ?int, request_id: ?string, settings: array<string, mixed>}
     */
    public static function command(string $raw): array
    {
        if ($raw === '' || strlen($raw) > self::MAX_BODY_BYTES) {
            throw new InvalidArgumentException('The narrator request is empty or too large.');
        }
        $body = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
        if (is_array($body) && !array_is_list($body) && array_key_exists('action', $body)) {
            if ($body['action'] === 'conversation') {
                if (!is_string($body['playthrough_id'] ?? null) || preg_match(self::UUID, $body['playthrough_id']) !== 1) {
                    throw new InvalidArgumentException('Choose a playthrough.');
                }
                return ['playthrough_id' => $body['playthrough_id'], 'conversation' => $body];
            }
            return self::retireCommand($body);
        }
        $fields = ['playthrough_id', 'narrator_id', 'expected_revision', 'settings'];
        if (!is_array($body) || array_is_list($body) || array_diff(array_keys($body), [...$fields, 'request_id', 'target_id', 'reapply']) !== []
            || array_diff($fields, array_keys($body)) !== []) {
            throw new InvalidArgumentException('The narrator request must name the playthrough, narrator, revision and settings.');
        }
        if (!is_string($body['playthrough_id']) || preg_match(self::UUID, $body['playthrough_id']) !== 1) {
            throw new InvalidArgumentException('A valid playthrough ID is required.');
        }
        $requestId = null;
        if (array_key_exists('request_id', $body) && $body['request_id'] !== null) {
            if (!is_string($body['request_id']) || preg_match(self::UUID, $body['request_id']) !== 1) {
                throw new InvalidArgumentException('A request id must be a UUID.');
            }
            $requestId = $body['request_id'];
        }
        $narrator = $body['narrator_id'];
        $revision = $body['expected_revision'];
        $creating = $narrator === null && $revision === null;
        $editing = is_string($narrator) && preg_match(self::UUID, $narrator) === 1
            && is_int($revision) && $revision >= 1 && $revision <= self::MAX_REVISION;
        if (!$creating && !$editing) {
            throw new InvalidArgumentException('A new narrator has no id and no revision; an edit sends both.');
        }
        if ($requestId !== null && !$creating) {
            throw new InvalidArgumentException('A request id is only for a new narrator.');
        }

        $target = $body['target_id'] ?? null;
        $reapply = $body['reapply'] ?? false;
        if (($target !== null && (!is_string($target) || preg_match(self::UUID, $target) !== 1))
            || !is_bool($reapply) || ($reapply && ($target === null || !$editing))) {
            throw new InvalidArgumentException('A deliberate reapply requires an observed target and an existing narrator.');
        }

        return [
            'target_id' => $target,
            'reapply' => $reapply,
            'playthrough_id' => $body['playthrough_id'],
            'narrator_id' => $creating ? null : $narrator,
            'expected_revision' => $creating ? null : $revision,
            'request_id' => $requestId,
            'settings' => self::settings($body['settings']),
        ];
    }

    /**
     * Copies the six base fields and any valid optional setting off a branch definition, or null when the base
     * fields are not all present and valid. An optional setting that does not pass its check is left out.
     *
     * Profile existence is not checked: a sync must be able to remember a narrator whose profile was removed later.
     *
     * @param array<string, mixed> $definition
     * @return array<string, mixed>|null
     */
    public static function snapshot(array $definition, bool $readAllHistory): ?array
    {
        $input = ['read_all_history' => $readAllHistory];
        foreach (self::BASE_FIELDS as $field) {
            $input[$field] = $definition[$field] ?? null;
        }
        try {
            $settings = self::settings($input);
        } catch (InvalidArgumentException) {
            return null;
        }
        foreach (self::EXTRA_FIELDS as $field) {
            if (!array_key_exists($field, $definition)) {
                continue;
            }
            try {
                $settings += self::extraSettings([$field => $definition[$field]]);
            } catch (InvalidArgumentException) {
                continue;
            }
        }

        return $settings;
    }

    /**
     * The definition fields a sync writes: the base fields and the optional settings the row holds. read_all_history
     * stays on the checkpoint sidecar, not in the definition.
     *
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    public static function definitionSettings(array $settings): array
    {
        return [
            'name' => $settings['name'],
            'personality' => $settings['personality'],
            'background' => $settings['background'],
            'style' => $settings['style'],
            'voice' => $settings['voice'],
            'profile_id' => $settings['profile_id'],
        ] + array_intersect_key($settings, array_flip(self::EXTRA_FIELDS));
    }

    /**
     * Lists playthroughs, and one playthrough's authored narrators.
     *
     * observed is present only once a playthrough is named. It is false until a witnessed sync has
     * confirmed a checkpoint. An item's origin is
     * created when the editor made it and discovered when a sync copied it. observed_revision is the
     * authored revision on that confirmed parent, or null when that parent had none. built_in is true
     * only for the shipped narrator. branch_synced is true when a witnessed checkpoint holds exactly that
     * revision, and retired marks a retired row, which the page hides unless asked. selected_id is the narrator
     * the last witnessed checkpoint had selected, or null; it is chosen per save in CHIM Chat, never here.
     * A draft saved before any checkpoint was reported has draft_status
     * next_load: the next witnessed sync applies it. With no playthrough, items stay empty and default_narrator
     * carries that preset for a read-only preview. This read never inserts or updates a row.
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    public static function read(?string $playthrough): array
    {
        $connection = Database::getEntityManager()->getConnection();
        $listed = NarratorAuthoredDAO::playthroughs($connection);
        if ($playthrough === null) {
            return ['status' => 200, 'body' => [
                'playthroughs' => $listed,
                'items' => [],
                'default_narrator' => self::defaultNarrator(),
            ]];
        }
        if (!NarratorAuthoredDAO::playthroughExists($connection, $playthrough)) {
            return ['status' => 404, 'body' => ['error' => 'not_found']];
        }
        $store = new NarratorAuthoredDAO($connection, $playthrough);
        $seen = $store->observation();
        $applied = $seen === null ? [] : self::storedApplied($seen['applied']);

        $items = self::withShippedDefault($store->items($applied));
        $target = $store->authoringTarget();
        foreach ($items as &$item) {
            $draft = $store->draft($item['id']);
            if ($draft === null) {
                continue;
            }
            if ($draft['applied']) {
                $item['draft_status'] = $item['observed_revision'] === $draft['revision'] ? 'applied' : 'other_branch';
            } elseif ($draft['target_id'] === null && $draft['next_sync']) {
                $item['draft_status'] = 'next_load';
            } elseif ($draft['target_id'] === null) {
                $item['draft_status'] = 'untargeted';
            } elseif ($target === null || $target['parent_token'] !== $draft['parent_token']
                || ($draft['prepared_token'] !== null && $target['observed_session'] !== $draft['prepared_session'])) {
                $item['draft_status'] = 'other_branch';
            } else {
                $item['draft_status'] = $draft['prepared_token'] === null ? 'pending' : 'awaiting_ack';
            }
        }
        unset($item);

        return ['status' => 200, 'body' => [
            'playthroughs' => $listed,
            'items' => $items,
            'target_id' => $target['target_id'] ?? null,
            'observed' => $seen !== null,
            'preferences' => NarratorConversation::forMenu(NarratorConversation::read($playthrough), $target),
            'selected_id' => $seen['selected_id'] ?? null,
        ]];
    }

    /**
     * The shipped narrator as the unscoped preview reports it. Nothing is stored.
     *
     * @return array{id: string, revision: int, settings: array<string, mixed>, built_in: true}
     */
    public static function defaultNarrator(): array
    {
        return [
            'id' => self::DEFAULT_ID,
            'revision' => self::VIRTUAL_REVISION,
            'settings' => self::defaultSettings(),
            'built_in' => true,
        ];
    }

    /**
     * The settings of the shipped narrator: a private, concise, spoiler-free voice, with no provider or voice chosen.
     *
     * profile_id null and an empty voice keep the install's profile and voice fallback. read_all_history is off.
     * Welcome, random, bored and quest commentary are not part of this editor, so they stay off. The texts name
     * the player in words; they do not use profile macros.
     *
     * @return array{name: string, personality: string, background: string, style: string, voice: string, profile_id: null, read_all_history: false}
     */
    public static function defaultSettings(): array
    {
        $settings = self::settings([
            'name' => self::DEFAULT_NAME,
            'personality' => 'Detached, observant, and dryly witty. A private voice only the player can hear. '
                . 'You speak as yourself, using your own name if you name yourself, and answer the player directly, '
                . 'as a voice in their mind, rather than as third-person scene narration.',
            'background' => 'Comment on the player\'s playthrough and on the quests and events just past. '
                . 'Occasionally offer a hint. Never give spoilers.',
            'style' => 'Speak clearly and directly, in concise evocative phrases, with occasional dry wit. '
                . 'Use plain spoken dialogue. Avoid stage directions, scene description, and text in asterisks.',
            'voice' => '',
            'profile_id' => null,
            'read_all_history' => false,
        ]);

        return $settings;
    }

    /**
     * Adds built_in to each stored item and, when the name is still free and the list has room, the shipped narrator.
     *
     * A stored row with the shipped id is that narrator, even after it has been renamed. Another row or one of
     * $otherNames that already uses the shipped name suppresses the virtual item. Stored rows are not removed.
     * The virtual item uses the revision an edit sends, and id order, which is the order a later insert has.
     *
     * @param list<array{id: string, revision: int, origin: string, observed_revision: ?int, settings: array<string, mixed>}> $items
     * @param list<mixed> $otherNames Names of ordinary narrator definitions already claimed outside the authored rows.
     * @return list<array<string, mixed>>
     */
    public static function withShippedDefault(array $items, array $otherNames = []): array
    {
        $hasDefault = false;
        $nameOwned = self::nameTaken($otherNames);
        $listed = [];
        $active = 0;
        foreach ($items as $item) {
            if (($item['retired'] ?? false) !== true) {
                $active++;
            }
            $builtIn = ($item['id'] ?? null) === self::DEFAULT_ID;
            $hasDefault = $hasDefault || $builtIn;
            if (!$builtIn && self::sameNarratorName((string) ($item['settings']['name'] ?? ''), self::DEFAULT_NAME)) {
                $nameOwned = true;
            }
            $item['built_in'] = $builtIn;
            $listed[] = $item;
        }
        if ($hasDefault || $nameOwned || $active >= self::MAX_NARRATORS) {
            return $listed;
        }
        $listed[] = [
            'id' => self::DEFAULT_ID,
            'revision' => self::VIRTUAL_REVISION,
            'origin' => 'created',
            'observed_revision' => null,
            'built_in' => true,
            'pending_seed' => true,
            'branch_synced' => false,
            'retired' => false,
            'settings' => self::defaultSettings(),
        ];
        usort($listed, static fn (array $left, array $right): int => $left['id'] <=> $right['id']);

        return $listed;
    }

    /**
     * Stores the shipped narrator at its virtual revision when the id and the name are both free and the table has room.
     *
     * The caller holds the playthrough lock. 'inserted' is a new row, 'present' means the id is already stored,
     * 'named' means another narrator already owns the name, and 'full' means the 32-row cap. Nothing is written
     * in the last three cases.
     *
     * @param list<mixed> $otherNames
     * @return 'inserted'|'present'|'named'|'full'
     */
    public static function materializeDefault(NarratorAuthoredDAO $store, array $otherNames = []): string
    {
        $rows = $store->rows();
        $named = false;
        foreach ($rows as $row) {
            if ($row['id'] === self::DEFAULT_ID) {
                return 'present';
            }
            $named = $named || self::sameNarratorName((string) ($row['settings']['name'] ?? ''), self::DEFAULT_NAME);
        }
        if ($named || self::nameTaken($otherNames)) {
            return 'named';
        }
        if (count(array_filter($rows, static fn (array $row): bool => !$row['retired'])) >= self::MAX_NARRATORS
            || count($rows) >= self::MAX_STORED) {
            return 'full';
        }
        $store->insert(self::DEFAULT_ID, null, self::defaultSettings());

        return 'inserted';
    }

    /**
     * Selects the shipped narrator only while this sync has no parent checkpoint.
     *
     * A null parent is an empty branch: the installed client has not applied one, so the shipped narrator
     * becomes the selection when it is an ordinary entry. Any parent token keeps the selection exactly,
     * including when that selection is null. A selection that is already set is also left alone.
     *
     * @param array<string, mixed> $manifest
     */
    public static function selectShippedDefault(?string $parent, array &$manifest): bool
    {
        if ($parent !== null) {
            return false;
        }
        $narrators = $manifest['narrators'] ?? null;
        $entry = is_array($narrators) ? ($narrators[self::DEFAULT_ID] ?? null) : null;
        if (!is_array($entry) || ($manifest['selected'] ?? null) !== null) {
            return false;
        }
        $manifest['selected'] = self::DEFAULT_ID;

        return true;
    }

    /**
     * Whether any of these names is the shipped narrator's name, ignoring case and surrounding space.
     *
     * @param list<mixed> $names
     */
    public static function nameTaken(array $names): bool
    {
        foreach ($names as $name) {
            if (is_string($name) && self::sameNarratorName($name, self::DEFAULT_NAME)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The shipped name and another narrator name, compared without case or surrounding space.
     */
    public static function sameNarratorName(string $left, string $right): bool
    {
        return strcasecmp(trim($left), trim($right)) === 0;
    }

    /**
     * Creates or replaces one authored narrator. The playthrough need not be the active load.
     *
     * @param array{playthrough_id: string, narrator_id: ?string, expected_revision: ?int, request_id: ?string, settings: array<string, mixed>} $command
     * @return array{status: int, body: array<string, mixed>}
     */
    public static function save(array $command): array
    {
        $connection = Database::getEntityManager()->getConnection();
        try {
            return $connection->transactional(static function () use ($connection, $command): array {
                if (!NarratorAuthoredDAO::lockPlaythrough($connection, $command['playthrough_id'])) {
                    return ['status' => 404, 'body' => ['error' => 'not_found']];
                }
                if (isset($command['conversation'])) {
                    return NarratorConversation::save($command['conversation']);
                }
                $chosen = $command['settings']['profile_id'];
                if (is_int($chosen) && Profile::findById($chosen) === null) {
                    throw new InvalidArgumentException('The narrator profile does not exist.');
                }
                $store = new NarratorAuthoredDAO($connection, $command['playthrough_id']);
                $digest = $command['request_id'] === null ? null : self::creationDigest($command);
                if ($digest !== null && ($existing = $store->createdByRequest($command['request_id'])) !== null) {
                    return self::sameCreate($existing, $digest, $command['settings']);
                }
                $target = null;
                if (($command['target_id'] ?? null) !== null) {
                    $target = $store->authoringTarget();
                    if ($target === null || $target['target_id'] !== $command['target_id']) {
                        return ['status' => 409, 'body' => ['error' => 'stale_target']];
                    }
                }
                if ($target !== null && $store->targetAwaitingAck($target['parent_token'], $target['observed_session'], $command['narrator_id'])) {
                    return ['status' => 409, 'body' => ['error' => 'awaiting_ack']];
                }
                // With no checkpoint reported yet, an edit goes to the next load of this playthrough instead of waiting.
                $nextSync = $target === null && $store->authoringTarget() === null;
                if ($command['narrator_id'] === null) {
                    if ($store->count() >= self::MAX_NARRATORS || $store->totalCount() >= self::MAX_STORED) {
                        return ['status' => 409, 'body' => ['error' => 'narrator_limit']];
                    }
                    $id = MessageRequest::generate('narrator', new DateTimeImmutable())->requestId;
                    $store->insert($id, null, $command['settings'], $command['request_id'], $digest);
                    $store->stageDraft($id, 1, $command['settings'], $target, $nextSync);

                    return self::created($id, $command['settings']);
                }
                $current = $store->revision($command['narrator_id']);
                $stored = null;
                if ($current === null && $command['narrator_id'] === self::DEFAULT_ID
                    && $command['expected_revision'] === self::VIRTUAL_REVISION) {
                    // The list offered this revision before any row existed. Store it, then apply the edit.
                    // A failure later in this transaction rolls the insert back, so a retry still sends revision 1.
                    $stored = self::materializeDefault($store);
                    if ($stored === 'full') {
                        return ['status' => 409, 'body' => ['error' => 'narrator_limit']];
                    }
                    if ($stored === 'inserted') {
                        $current = self::VIRTUAL_REVISION;
                    } elseif ($stored === 'present') {
                        $current = $store->revision(self::DEFAULT_ID);
                    }
                }
                if ($current === null) {
                    return ['status' => 404, 'body' => ['error' => 'not_found']];
                }
                if ($store->isRetired($command['narrator_id'])) {
                    return ['status' => 409, 'body' => ['error' => 'retired']];
                }
                if ($current !== $command['expected_revision']) {
                    return ['status' => 409, 'body' => ['error' => 'stale_revision']];
                }
                if ($current >= self::MAX_REVISION) {
                    return ['status' => 409, 'body' => ['error' => 'stale_revision']];
                }
                $draft = $store->draft($command['narrator_id']);
                $reapply = ($command['reapply'] ?? false) === true;
                if ($reapply && $draft === null) {
                    return ['status' => 409, 'body' => ['error' => 'no_draft']];
                }
                if ($draft !== null && !$draft['applied'] && $draft['prepared_token'] !== null
                    && (!$reapply || ($target['parent_token'] === $draft['parent_token']
                        && $target['observed_session'] === $draft['prepared_session']))) {
                    return ['status' => 409, 'body' => ['error' => 'awaiting_ack']];
                }
                if ($draft !== null && !$draft['applied'] && $draft['target_id'] !== null
                    && ($target['target_id'] ?? null) !== $draft['target_id'] && !$reapply) {
                    return ['status' => 409, 'body' => ['error' => 'different_target']];
                }
                $revision = $store->replace($command['narrator_id'], $current, $command['settings']);
                if ($revision === null) {
                    // The row was inserted in this transaction. Returning would commit it without the edit.
                    if ($stored === 'inserted') {
                        throw new RuntimeException('The shipped narrator was stored but the edit did not apply.');
                    }

                    return ['status' => 409, 'body' => ['error' => 'stale_revision']];
                }

                foreach ($store->rows() as $row) {
                    if ($row['id'] !== $command['narrator_id']) {
                        continue;
                    }
                    $changed = array_filter($row['field_revisions'], static fn (mixed $at): bool => $at === $revision);
                    $changes = array_intersect_key($command['settings'], $changed);
                    if ($draft !== null && ($reapply || !$draft['applied'])) {
                        $changes = array_replace($draft['changes'], $changes);
                    }
                    if ($changes !== []) {
                        $store->stageDraft($row['id'], $revision, $changes, $target, $nextSync);
                    }
                    break;
                }

                $item = [
                    'id' => $command['narrator_id'],
                    'revision' => $revision,
                    'settings' => $command['settings'],
                ];
                if ($command['narrator_id'] === self::DEFAULT_ID) {
                    $item['built_in'] = true;
                }

                return ['status' => 200, 'body' => ['item' => $item]];
            });
        } catch (UniqueConstraintViolationException) {
            if ($command['request_id'] !== null) {
                $existing = (new NarratorAuthoredDAO($connection, $command['playthrough_id']))->createdByRequest($command['request_id']);
                if ($existing !== null) {
                    return self::sameCreate($existing, self::creationDigest($command), $command['settings']);
                }
            }

            return ['status' => 409, 'body' => ['error' => 'stale_revision']];
        } catch (DriverException $exception) {
            if ($exception->getSQLState() === '23514') {
                return ['status' => 409, 'body' => ['error' => 'narrator_limit']];
            }
            throw $exception;
        }
    }

    /**
     * Retires one authored narrator offline; see the class comment. The row keeps its settings and revision, and
     * a draft that the next witnessed sync of this playthrough applies replaces any unapplied edit.
     *
     * @param array{playthrough_id: string, narrator_id: string, expected_revision: int} $command
     * @return array{status: int, body: array<string, mixed>}
     */
    public static function retire(array $command): array
    {
        if ($command['narrator_id'] === self::DEFAULT_ID) {
            return ['status' => 409, 'body' => ['error' => 'built_in']];
        }
        $connection = Database::getEntityManager()->getConnection();

        return $connection->transactional(static function () use ($connection, $command): array {
            if (!NarratorAuthoredDAO::lockPlaythrough($connection, $command['playthrough_id'])) {
                return ['status' => 404, 'body' => ['error' => 'not_found']];
            }
            $store = new NarratorAuthoredDAO($connection, $command['playthrough_id']);
            $current = $store->revision($command['narrator_id']);
            if ($current === null) {
                return ['status' => 404, 'body' => ['error' => 'not_found']];
            }
            if ($current !== $command['expected_revision']) {
                return ['status' => 409, 'body' => ['error' => 'stale_revision']];
            }
            $draft = $store->draft($command['narrator_id']);
            if ($draft !== null && !$draft['applied'] && $draft['prepared_token'] !== null && !$draft['next_sync']) {
                return ['status' => 409, 'body' => ['error' => 'awaiting_ack']];
            }
            if (!$store->isRetired($command['narrator_id'])) {
                // The retire gets a revision of its own, so a checkpoint that already holds the current one does not
                // count it as applied.
                $settings = null;
                foreach ($store->rows() as $row) {
                    if ($row['id'] === $command['narrator_id']) {
                        $settings = $row['settings'];
                    }
                }
                $current = $settings === null ? null : $store->replace($command['narrator_id'], $current, $settings);
                if ($current === null) {
                    return ['status' => 409, 'body' => ['error' => 'stale_revision']];
                }
                $store->markRetired($command['narrator_id'], true);
                $store->stageDraft($command['narrator_id'], $current, [self::RETIRE_CHANGE => true], null, true);
            }

            return ['status' => 200, 'body' => ['item' => ['id' => $command['narrator_id'], 'revision' => $current, 'retired' => true]]];
        });
    }

    /**
     * Marks the authored row of a narrator the game just retired, inside the checkpoint's transaction, so the page
     * hides it too. A playthrough or narrator without a row changes nothing.
     */
    public static function markRetiredInGame(string $playthrough, string $narrator): void
    {
        (new NarratorAuthoredDAO(Database::getEntityManager()->getConnection(), $playthrough))->markRetired($narrator, true);
    }

    /**
     * Checks the optional settings of an offline edit with the limits a checkpoint edit uses, trimming texts.
     *
     * @param array<string, mixed> $input Only keys of EXTRA_FIELDS.
     * @return array<string, mixed>
     */
    public static function extraSettings(array $input): array
    {
        $ranges = [
            'welcome_cooldown' => [NarratorCheckpoints::WELCOME_COOLDOWN_MIN, NarratorCheckpoints::WELCOME_COOLDOWN_MAX],
            'book_lines_per_batch' => [1, NarratorCheckpoints::BOOK_LINES_PER_BATCH_MAX],
            'random_chance' => [NarratorCheckpoints::TRIGGER_CHANCE_MIN, NarratorCheckpoints::TRIGGER_CHANCE_MAX],
            'random_cooldown' => [NarratorCheckpoints::RANDOM_COOLDOWN_MIN, NarratorCheckpoints::RANDOM_COOLDOWN_MAX],
            'bored_chance' => [NarratorCheckpoints::TRIGGER_CHANCE_MIN, NarratorCheckpoints::TRIGGER_CHANCE_MAX],
            'quest_comment_chance' => [NarratorCheckpoints::QUEST_CHANCE_MIN, NarratorCheckpoints::QUEST_CHANCE_MAX],
            'quest_comment_cooldown' => [NarratorCheckpoints::QUEST_COOLDOWN_MIN, NarratorCheckpoints::QUEST_COOLDOWN_MAX],
        ];
        $checked = [];
        foreach ($input as $field => $value) {
            if (!in_array($field, self::EXTRA_FIELDS, true)) {
                throw new InvalidArgumentException('Narrator settings contain an unknown field.');
            }
            if (isset(NarratorCheckpoints::CONTEXT_SETTINGS[$field])) {
                if (!is_string($value) || strlen($value) > NarratorCheckpoints::CONTEXT_SETTINGS[$field] || str_contains($value, "\0")) {
                    throw new InvalidArgumentException('A narrator prompt text has the wrong type or is too long.');
                }
                $checked[$field] = trim($value);
            } elseif ($field === 'book_mode') {
                if (!in_array($value, [NarratorBookSequence::MODE_AUTO, NarratorBookSequence::MODE_STOP], true)) {
                    throw new InvalidArgumentException('The book reading mode must be auto or stop.');
                }
                $checked[$field] = $value;
            } elseif (isset($ranges[$field])) {
                if (!is_int($value) || $value < $ranges[$field][0] || $value > $ranges[$field][1]) {
                    throw new InvalidArgumentException('A narrator number is outside its range.');
                }
                $checked[$field] = $value;
            } elseif (!is_bool($value)) {
                throw new InvalidArgumentException('A narrator switch must be true or false.');
            } else {
                $checked[$field] = $value;
            }
        }

        return $checked;
    }

    /**
     * Reads a retire body: exactly the playthrough, the narrator, the revision the caller read and action retire.
     *
     * @param array<string, mixed> $body
     * @return array{retire: true, playthrough_id: string, narrator_id: string, expected_revision: int}
     */
    private static function retireCommand(array $body): array
    {
        $fields = ['action', 'expected_revision', 'narrator_id', 'playthrough_id'];
        $keys = array_keys($body);
        sort($keys);
        if ($keys !== $fields || $body['action'] !== 'retire') {
            throw new InvalidArgumentException('A retire names the playthrough, the narrator, its revision and action retire.');
        }
        foreach (['playthrough_id', 'narrator_id'] as $field) {
            if (!is_string($body[$field]) || preg_match(self::UUID, $body[$field]) !== 1) {
                throw new InvalidArgumentException('A valid playthrough and narrator ID are required.');
            }
        }
        if (!is_int($body['expected_revision']) || $body['expected_revision'] < 1 || $body['expected_revision'] > self::MAX_REVISION) {
            throw new InvalidArgumentException('A retire needs the revision you read.');
        }

        return ['retire' => true, 'playthrough_id' => $body['playthrough_id'], 'narrator_id' => $body['narrator_id'],
            'expected_revision' => $body['expected_revision']];
    }

    /**
     * The authored revisions recorded on a confirmed parent, keyed by narrator id.
     *
     * Values that are not a whole revision are left out. This is the parent's own map, so a child
     * prepared later does not raise it.
     *
     * @param array<string, mixed> $manifest
     * @return array<string, int>
     */
    public static function confirmedApplied(array $manifest): array
    {
        $applied = $manifest['authored_applied'] ?? null;

        return self::revisionMap(is_array($applied) ? $applied : []);
    }

    /**
     * Reads a stored applied-revision map, dropping anything that is not a narrator revision.
     *
     * @param array<mixed> $applied
     * @return array<string, int>
     */
    public static function storedApplied(array $applied): array
    {
        return self::revisionMap($applied);
    }

    /**
     * The answer a create stored, including one repeated with the same request id.
     *
     * @param array<string, mixed> $settings
     * @return array{status: int, body: array{item: array{id: string, revision: int, settings: array<string, mixed>}}}
     */
    private static function created(string $id, array $settings): array
    {
        return ['status' => 200, 'body' => ['item' => ['id' => $id, 'revision' => 1, 'settings' => $settings]]];
    }

    /** A create retry is exact only when its originally chosen branch is also unchanged. */
    private static function creationDigest(array $command): string
    {
        $settings = NarratorAuthoredDAO::payloadDigest($command['settings']);
        $target = $command['target_id'] ?? null;

        return $target === null ? $settings : hash('sha256', $settings . ':' . $target);
    }

    /**
     * Returns the original create when the digest matches, and a conflict when it does not.
     *
     * @param array{id: string, digest: string} $existing
     * @param array<string, mixed> $settings
     * @return array{status: int, body: array<string, mixed>}
     */
    private static function sameCreate(array $existing, string $digest, array $settings): array
    {
        if (strlen($existing['digest']) === strlen($digest) && hash_equals($existing['digest'], $digest)) {
            return self::created($existing['id'], $settings);
        }

        return self::requestConflict();
    }

    /**
     * A repeated create whose settings are not the ones already stored for that request id.
     *
     * The answer names the conflict and does not return either set of settings.
     *
     * @return array{status: int, body: array{error: string, message: string}}
     */
    private static function requestConflict(): array
    {
        return ['status' => 409, 'body' => [
            'error' => 'request_conflict',
            'message' => 'That create request was already saved with different settings.',
        ]];
    }

    /**
     * @param array<mixed> $applied
     * @return array<string, int>
     */
    private static function revisionMap(array $applied): array
    {
        if (array_is_list($applied)) {
            return [];
        }
        $kept = [];
        foreach ($applied as $id => $revision) {
            $id = is_string($id) || is_int($id) ? (string) $id : '';
            if (preg_match(self::UUID, $id) !== 1 || !is_int($revision) || $revision < 1 || $revision > self::MAX_REVISION) {
                continue;
            }
            $kept[$id] = $revision;
        }
        ksort($kept);

        return array_slice($kept, 0, self::MAX_NARRATORS, true);
    }

    /**
     * Checks the seven authored fields and any optional settings. A profile id is only checked for type and range here.
     *
     * @return array<string, mixed>
     */
    private static function settings(mixed $input): array
    {
        if (!is_array($input) || array_is_list($input)) {
            throw new InvalidArgumentException('Narrator settings must contain only the six base fields and read_all_history.');
        }
        $extras = array_intersect_key($input, array_flip(self::EXTRA_FIELDS));
        $keys = array_keys(array_diff_key($input, $extras));
        $expected = self::FIELDS;
        sort($keys);
        sort($expected);
        if ($keys !== $expected) {
            throw new InvalidArgumentException('Narrator settings must contain the six base fields and read_all_history, and only known narrator settings.');
        }
        $extras = self::extraSettings($extras);
        $settings = ['read_all_history' => $input['read_all_history']];
        if (!is_bool($settings['read_all_history'])) {
            throw new InvalidArgumentException('A narrator setting has the wrong type or is too long.');
        }
        foreach (self::LIMITS as $field => $limit) {
            $value = $input[$field];
            if (!is_string($value) || strlen($value) > $limit || str_contains($value, "\0")) {
                throw new InvalidArgumentException('A narrator setting has the wrong type or is too long.');
            }
            $settings[$field] = trim($value);
        }
        if ($settings['name'] === '') {
            throw new InvalidArgumentException('A narrator setting has the wrong type or is too long.');
        }
        $chosen = $input['profile_id'];
        if ($chosen !== null && (!is_int($chosen) || $chosen < 1 || $chosen > self::MAX_REVISION)) {
            throw new InvalidArgumentException('A narrator setting has the wrong type or is too long.');
        }
        $settings['profile_id'] = $chosen;

        return [
            'name' => $settings['name'],
            'personality' => $settings['personality'],
            'background' => $settings['background'],
            'style' => $settings['style'],
            'voice' => $settings['voice'],
            'profile_id' => $settings['profile_id'],
            'read_all_history' => $settings['read_all_history'],
        ] + $extras;
    }
}
