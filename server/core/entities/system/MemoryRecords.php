<?php

/** Validates administrative memory reads and middle-term summary edits, without invoking retrieval or workers. */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\MemoryRecordDAO;
use Chim\Lib\SameOriginRequest;
use InvalidArgumentException;

final class MemoryRecords
{
    public const MAX_DETAIL_BYTES = 1048576;
    // JSON body cap for creating, replacing or clearing one summary. It matches the ordinary edit cap.
    public const MAX_BODY_BYTES = 1048576;
    public const MAX_CHARACTERS = 50;
    public const MAX_DIGESTS = 100;
    public const MAX_WINDOW_EVENTS = 50;
    public const MAX_RECALLS = 50;
    // X-Chim-Request value required to create, replace or clear a middle-term summary from a page of this server.
    public const EDIT_MARKER = 'npc-middle-term-edit';

    /** Keeps both list and detail requests inside the chosen timeline and owner filters. */
    public static function read(string $scope, array $query, ?string $id = null): ?array
    {
        $options = self::filters($query, $id === null);
        if ($id !== null) {
            self::memoryId($id);
        }

        return MemoryRecordDAO::read(self::scope($scope), $options, $id);
    }

    /**
     * Lists catalog characters for the named-NPC picker after the playthrough is confirmed.
     *
     * @return array{playthrough_id: string, characters: list<array{id: string, name: string}>}|null
     */
    public static function characters(string $scope, array $query): ?array
    {
        if (array_diff(array_keys($query), ['q']) !== []) {
            throw new InvalidArgumentException('Unknown memory character query options.');
        }
        $q = $query['q'] ?? '';
        self::boundedText($q, 'Memory character search');

        return MemoryRecordDAO::characters(self::scope($scope), $q);
    }

    /**
     * Returns stored middle-term digest versions for one character.
     *
     * Null when the playthrough does not exist. An inactive playthrough or an
     * unknown character is a 404 from the DAO: digests live on the current NPC
     * row and are not a snapshot of an older timeline.
     *
     * @return array{playthrough_id: string, character_id: string, digests: list<array{gamets: string, text: string}>}|null
     */
    public static function digests(string $scope, string $characterId): ?array
    {
        self::characterId($characterId, 'Character ID must be a positive integer through 2147483647.');

        return MemoryRecordDAO::digests(self::scope($scope), $characterId);
    }

    /**
     * Refuses a latest-summary edit that is not JSON from a page of this server.
     *
     * The route checks this before reading the body.
     */
    public static function editOriginRefusal(array $server): ?string
    {
        return SameOriginRequest::check($server, self::EDIT_MARKER) ? null : 'invalid_origin';
    }

    /**
     * Replaces the latest stored middle-term summary when the caller still has that key and text.
     *
     * Null when the playthrough does not exist. An inactive playthrough, an
     * unknown character, or no text summary is a 404. A different latest key
     * or text is a 409 and writes nothing. Other summaries and the rest of
     * extended_data stay as they are. No summary is created and no key is removed.
     * A legacy JSON array is addressed by its indexes. Only a different text
     * rewrites that array as an object; the same text does not.
     *
     * @param array<string, mixed> $body
     * @return array{playthrough_id: string, character_id: string, digests: list<array{gamets: string, text: string}>}|null
     */
    public static function replaceLatestDigest(string $scope, string $characterId, array $body): ?array
    {
        self::characterId($characterId, 'Character ID must be a positive integer through 2147483647.');
        $edit = self::digestEdit($body);

        return MemoryRecordDAO::replaceLatestDigest(self::scope($scope), $characterId, $edit['expected_gamets'], $edit['expected_text'], $edit['text']);
    }

    /**
     * Stores the initial summary at key 0 when the character has no editable one.
     *
     * Null when the playthrough does not exist. An inactive playthrough or an
     * unknown character is a 404. A numeric text summary, a non-empty array,
     * any other non-object container, or any value already stored at key 0 is
     * a 409 and writes nothing. An empty array is replaced by the key-0 object
     * because it has no entries to keep. Other keys and the rest of
     * extended_data stay. The text must also fit, once JSON-escaped, in a clear
     * body of MAX_BODY_BYTES. The worker is not run; key 0 is still a numeric
     * summary key for its cursor.
     *
     * @param array<string, mixed> $body
     * @return array{playthrough_id: string, character_id: string, digests: list<array{gamets: string, text: string}>}|null
     */
    public static function createInitialDigest(string $scope, string $characterId, array $body): ?array
    {
        self::characterId($characterId, 'Character ID must be a positive integer through 2147483647.');

        return MemoryRecordDAO::createInitialDigest(self::scope($scope), $characterId, self::initialDigest($body));
    }

    /**
     * Removes only the latest numeric text summary when the caller still has that key and text.
     *
     * Null when the playthrough does not exist. An inactive playthrough, an
     * unknown character, or no text summary is a 404. A different latest key
     * or text is a 409 and writes nothing, so repeating a clear cannot remove
     * the summary it just exposed. Older summaries, non-text keys and the rest
     * of extended_data stay. A legacy JSON array is rewritten as an object
     * under the same indexes, so a later index is not moved down. A stale
     * witness leaves that array as stored.
     *
     * @param array<string, mixed> $body
     * @return array{playthrough_id: string, character_id: string, digests: list<array{gamets: string, text: string}>}|null
     */
    public static function clearLatestDigest(string $scope, string $characterId, array $body): ?array
    {
        self::characterId($characterId, 'Character ID must be a positive integer through 2147483647.');
        $witness = self::digestWitness($body);

        return MemoryRecordDAO::clearLatestDigest(self::scope($scope), $characterId, $witness['expected_gamets'], $witness['expected_text']);
    }

    /**
     * Returns a memory's stored origin and exact retained memory.recall events.
     *
     * @return array{playthrough_id: string, memory_id: string, origin: array<string, mixed>, recalls: list<array{id: string, gamets: string, score: float}>}|null
     */
    public static function evidence(string $scope, string $memoryId, array $query): ?array
    {
        if (array_diff(array_keys($query), ['known_by']) !== []) {
            throw new InvalidArgumentException('Unknown memory evidence query options.');
        }
        self::memoryId($memoryId);
        $knownBy = $query['known_by'] ?? '';
        if ($knownBy !== '') {
            self::characterId($knownBy, 'known_by must be a positive character ID through 2147483647.');
        }

        return MemoryRecordDAO::evidence(self::scope($scope), $memoryId, $knownBy);
    }

    /** @return array{limit: int, offset: int, owner: string, character: string, q: string, source: string, known_by: string, status: string} */
    private static function filters(array $query, bool $page): array
    {
        $allowed = ['owner', 'character', 'q', 'source', 'known_by', 'status'];
        if (array_diff(array_keys($query), $page ? [...$allowed, 'limit', 'offset'] : $allowed) !== []) {
            throw new InvalidArgumentException('Unknown memory record query options.');
        }
        // status: active (default, what NPCs remember), forgotten (Memories page Forget) or all.
        $options = ['limit' => 50, 'offset' => 0, 'owner' => 'all', 'character' => '', 'q' => '', 'source' => '', 'known_by' => '', 'status' => 'active'];
        foreach ($options as $key => $default) {
            $value = array_key_exists($key, $query) ? $query[$key] : $default;
            if (in_array($key, ['limit', 'offset'], true)) {
                $max = $key === 'limit' ? 200 : 1000000;
                if ((!is_string($value) && !is_int($value)) || filter_var($value, FILTER_VALIDATE_INT,
                    ['options' => ['min_range' => $key === 'limit' ? 1 : 0, 'max_range' => $max]]) === false) {
                    throw new InvalidArgumentException('Memory page limit must be 1–200 and offset 0–1000000.');
                }
                $options[$key] = (int) $value;
            } else {
                self::boundedText($value, 'Memory filters');
                if ($key === 'status' && !in_array($value, ['active', 'forgotten', 'all'], true)) {
                    throw new InvalidArgumentException('Memory status must be active, forgotten or all.');
                }
                if (($key === 'owner' && !in_array($value, ['all', 'public'], true))
                    || (in_array($key, ['character', 'known_by'], true) && $value !== '')) {
                    self::characterId($value, 'Owner/participant filters need positive character IDs; owner also accepts all or public.');
                }
                $options[$key] = $value;
            }
        }

        return $options;
    }

    private static function scope(string $scope): string
    {
        if (preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $scope) !== 1) {
            throw new InvalidArgumentException('Supply a canonical lowercase playthrough UUID.');
        }

        return $scope;
    }

    private static function boundedText(mixed $value, string $label): void
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > 128 || str_contains($value, "\0")) {
            throw new InvalidArgumentException($label . ' must be bounded UTF-8 text.');
        }
    }

    private static function characterId(mixed $value, string $message): void
    {
        if (!is_string($value) || preg_match('/\A[1-9][0-9]*\z/', $value) !== 1 || filter_var($value, FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1, 'max_range' => 2147483647]]) === false) {
            throw new InvalidArgumentException($message);
        }
    }

    /**
     * Accepts only the three edit strings, each bounded before the row is locked.
     *
     * @param array<string, mixed> $body
     * @return array{expected_gamets: string, expected_text: string, text: string}
     */
    private static function digestEdit(array $body): array
    {
        $expected = ['expected_gamets', 'expected_text', 'text'];
        if (array_diff(array_keys($body), $expected) !== [] || array_diff($expected, array_keys($body)) !== []) {
            throw new InvalidArgumentException('Memory digest edits require exactly expected_gamets, expected_text and text.');
        }
        $gamets = $body['expected_gamets'];
        if (!is_string($gamets) || preg_match('/\A[0-9]{1,19}\z/', $gamets) !== 1 || (strlen($gamets) === 19 && $gamets > '9223372036854775807')) {
            throw new InvalidArgumentException('expected_gamets must be the stored summary key.');
        }

        return [
            'expected_gamets' => $gamets,
            'expected_text' => self::digestText($body['expected_text']),
            'text' => self::digestText($body['text']),
        ];
    }

    /**
     * Accepts only the initial summary string, bounded before the row is locked.
     *
     * @param array<string, mixed> $body
     */
    private static function initialDigest(array $body): string
    {
        if (array_keys($body) !== ['text']) {
            throw new InvalidArgumentException('The first version of recollections requires exactly text.');
        }

        $text = self::digestText($body['text']);
        self::assertInitialTextCanBeCleared($text);

        return $text;
    }

    /**
     * Refuses a new summary whose clear witness would exceed the edit body cap.
     *
     * The witness is the compact JSON a clear request can send for key 0.
     * Quotes, backslashes and controls count in their escaped form. UTF-8 and
     * slashes stay as themselves, which is the smallest witness a client can send.
     */
    private static function assertInitialTextCanBeCleared(string $text): void
    {
        $witness = json_encode(
            ['expected_gamets' => '0', 'expected_text' => $text],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        );
        if (strlen($witness) > self::MAX_BODY_BYTES) {
            throw new InvalidArgumentException('The first version of recollections must fit in one clear request.');
        }
    }

    /**
     * Accepts only the latest key and its exact text, bounded before the row is locked.
     *
     * @param array<string, mixed> $body
     * @return array{expected_gamets: string, expected_text: string}
     */
    private static function digestWitness(array $body): array
    {
        $expected = ['expected_gamets', 'expected_text'];
        if (array_diff(array_keys($body), $expected) !== [] || array_diff($expected, array_keys($body)) !== []) {
            throw new InvalidArgumentException('Clearing the latest version of recollections requires exactly expected_gamets and expected_text.');
        }
        $gamets = $body['expected_gamets'];
        if (!is_string($gamets) || preg_match('/\A[0-9]{1,19}\z/', $gamets) !== 1 || (strlen($gamets) === 19 && $gamets > '9223372036854775807')) {
            throw new InvalidArgumentException('expected_gamets must be the stored summary key.');
        }

        return ['expected_gamets' => $gamets, 'expected_text' => self::digestText($body['expected_text'])];
    }

    /** Returns digest text that is bounded UTF-8, or refuses it. */
    private static function digestText(mixed $value): string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || str_contains($value, "\0") || strlen($value) > self::MAX_DETAIL_BYTES) {
            throw new InvalidArgumentException('Memory digest text must be bounded UTF-8.');
        }

        return $value;
    }

    private static function memoryId(string $id): void
    {
        if (preg_match('/\A[1-9][0-9]*\z/', $id) !== 1 || filter_var($id, FILTER_VALIDATE_INT) === false) {
            throw new InvalidArgumentException('Memory ID must be a positive supported 64-bit integer.');
        }
    }
}
