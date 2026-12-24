<?php

/**
 * Reads one page of recent context events for one saved NPC in one playthrough.
 *
 * GET /api/v1/edit/npc-history/{playthrough_id}/{character_id}?limit=25&offset=0
 * answers:
 * {"playthrough_id", "character_id", "items", "total", "limit", "offset"}
 * and each recorded item is exactly {"id", "event_type", "gamets", "gametm", "recorded_at", "text"}.
 * An editor.event item adds recipient_count, the number of NPCs the note names.
 *
 * text is the stored narrative line the dialogue history already shows
 * (payload.text), and only when that line is not hidden from history and is
 * not the pending placeholder. Private event types other than editor.event,
 * pending and cancelled lines, party-only presence, raw payloads, notes,
 * metadata and prompts are not selected. The query only reads.
 */
declare(strict_types=1);

namespace Chim\Managers\ContextManager;

use Chim\Core\DbManager\Database;
use Chim\Managers\ContextManager\Normalizer\DialogueEventNormalizer;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use InvalidArgumentException;
use UnexpectedValueException;

final class NpcRecentHistory
{
    public const DEFAULT_LIMIT = 25;
    public const MAX_LIMIT = 100;
    public const MAX_OFFSET = 1000000;
    public const CHARACTER_ID_MAX = 2147483647;

    // Only core events with a player-facing history presentation are listed.
    private const HISTORY_TYPES = [
        ContextEventType::Dialogue->value,
        ContextEventType::AmbientDialogue->value,
        ContextEventType::MenuDialogue->value,
        ContextEventType::Location->value,
        ContextEventType::NpcAction->value,
        ContextEventType::PlayerAction->value,
        ContextEventType::BookRead->value,
        ContextEventType::TimeSkip->value,
    ];

    // The editor list adds notes written for named NPCs.
    private const PAGE_TYPES = [
        ...self::HISTORY_TYPES,
        ContextEventType::EditorEvent->value,
    ];

    /**
     * Reads limit and offset. Absent or blank values use the defaults.
     *
     * @param array<mixed> $query
     * @return array{limit: int, offset: int}
     */
    public static function readQuery(array $query): array
    {
        if (array_diff(array_keys($query), ['limit', 'offset']) !== []) {
            throw new InvalidArgumentException('This route accepts only limit and offset.');
        }

        return [
            'limit' => self::readPage($query, 'limit', self::DEFAULT_LIMIT, 1, self::MAX_LIMIT),
            'offset' => self::readPage($query, 'offset', 0, 0, self::MAX_OFFSET),
        ];
    }

    /**
     * Returns a lowercase playthrough UUID, or null when the segment is not one.
     */
    public static function parsePlaythroughId(string $playthroughId): ?string
    {
        return preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $playthroughId) === 1
            ? $playthroughId
            : null;
    }

    /**
     * Returns a positive character id within the NPC key, or null when the segment is not one.
     */
    public static function parseCharacterId(string $characterId): ?int
    {
        $max = (string) self::CHARACTER_ID_MAX;
        if (preg_match('/\A[1-9][0-9]{0,9}\z/', $characterId) !== 1
            || (strlen($characterId) === strlen($max) && strcmp($characterId, $max) > 0)
        ) {
            return null;
        }

        return (int) $characterId;
    }

    /**
     * Returns the one SELECT that checks the playthrough and NPC, then pages matching events.
     *
     * The character test compares the JSON number to the saved character id.
     * Presence in party does not count. Hidden history lines and private types stay out.
     */
    public static function boundedReadSql(): string
    {
        $text = self::historyTextSql();
        $where = self::visibleParticipantWhereSql();
        $recipients = self::recipientCountSql();

        return 'WITH matched AS ('
            . "SELECT e.id, e.event_type, e.gamets, e.gametm, e.recorded_at, {$text} AS text, {$recipients} AS recipient_count "
            . "FROM core_context_event e WHERE {$where}) "
            . 'SELECT EXISTS (SELECT 1 FROM core_playthrough p WHERE p.playthrough_id = :playthrough) AS playthrough_exists, '
            . 'EXISTS (SELECT 1 FROM core_npc n WHERE n.character_id = :character) AS character_exists, '
            . '(SELECT COUNT(*) FROM matched) AS total, '
            . 'page.id, page.event_type, page.gamets, page.gametm, page.recorded_at, page.text, page.recipient_count '
            . 'FROM (SELECT 1) AS anchor LEFT JOIN LATERAL ('
            . 'SELECT id, event_type, gamets, gametm, recorded_at, text, recipient_count FROM matched '
            . 'ORDER BY gamets DESC, gametm DESC, recorded_at DESC, id DESC '
            . 'LIMIT :limit OFFSET :offset) page ON true';
    }

    /**
     * The history-line filter the page reads.
     *
     * Party presence does not count. A hidden history line and a private event type stay out.
     */
    public static function visibleParticipantWhereSql(): string
    {
        return 'e.playthrough_id = :playthrough '
            . 'AND (e.dialogue_status IS NULL OR e.dialogue_status = :spoken) '
            . 'AND e.event_type IN (:historyTypes) '
            . 'AND (jsonb_typeof(e.payload) IS DISTINCT FROM \'object\' OR e.payload->>\'show_in_history\' IS DISTINCT FROM \'false\') '
            . 'AND EXISTS (SELECT 1 FROM jsonb_array_elements('
            . 'CASE WHEN jsonb_typeof(e.characters_present) = \'array\' THEN e.characters_present ELSE \'[]\'::jsonb END'
            . ') AS person(value) WHERE jsonb_typeof(person.value) = \'object\' '
            . 'AND jsonb_typeof(person.value->\'character_id\') = \'number\' '
            . 'AND person.value->>\'character_id\' ~ \'^[0-9]{1,10}$\' '
            . 'AND (person.value->>\'character_id\')::bigint = :character)';
    }

    /**
     * History text the page selects. Anything else in the payload stays unread.
     */
    private static function historyTextSql(): string
    {
        return 'CASE WHEN jsonb_typeof(e.payload) = \'object\' '
            . 'AND jsonb_typeof(e.payload->\'text\') = \'string\' '
            . 'AND e.payload->>\'text\' IS DISTINCT FROM :placeholder '
            . 'AND e.payload->>\'show_in_history\' IS DISTINCT FROM \'false\' '
            . 'THEN e.payload->>\'text\' ELSE NULL END';
    }

    /**
     * Reads one page after the playthrough and the NPC have both been found.
     *
     * @return array{found: false}|array{
     *     found: true,
     *     playthrough_id: string,
     *     character_id: int,
     *     items: list<array{id: int, event_type: string, gamets: int, gametm: int, recorded_at: string, text: ?string, recipient_count?: int}>,
     *     total: int,
     *     limit: int,
     *     offset: int
     * }
     */
    public static function page(string $playthroughId, int $characterId, int $limit, int $offset): array
    {
        $rows = Database::getEntityManager()->getConnection()->fetchAllAssociative(
            self::boundedReadSql(),
            [
                'playthrough' => $playthroughId,
                'character' => $characterId,
                'spoken' => DialogueStatus::Spoken->value,
                'historyTypes' => self::PAGE_TYPES,
                'placeholder' => DialogueEventNormalizer::PENDING_PLACEHOLDER,
                'limit' => $limit,
                'offset' => $offset,
            ],
            [
                'character' => ParameterType::INTEGER,
                'historyTypes' => ArrayParameterType::STRING,
                'limit' => ParameterType::INTEGER,
                'offset' => ParameterType::INTEGER,
            ]
        );
        if ($rows === []) {
            throw new UnexpectedValueException('npc_history_read_failed');
        }
        $exists = self::flag($rows[0]['playthrough_exists'] ?? null) && self::flag($rows[0]['character_exists'] ?? null);
        if (!$exists) {
            return ['found' => false];
        }

        $items = [];
        foreach ($rows as $row) {
            if ($row['id'] === null) {
                continue;
            }
            $items[] = self::itemFromRow($row);
        }

        return [
            'found' => true,
            'playthrough_id' => $playthroughId,
            'character_id' => $characterId,
            'items' => $items,
            'total' => self::wholeNumber($rows[0]['total'], false, true),
            'limit' => $limit,
            'offset' => $offset,
        ];
    }

    /**
     * Keeps the safe fields of one already filtered row.
     *
     * A recorded event stays at six fields. An editor note also reports how many
     * NPCs it names. Extra keys on $row are ignored, so a payload or note cannot ride along.
     *
     * @param array<string, mixed> $row
     * @return array{id: int, event_type: string, gamets: int, gametm: int, recorded_at: string, text: ?string, recipient_count?: int}
     */
    public static function itemFromRow(array $row): array
    {
        $eventType = $row['event_type'] ?? null;
        if (!is_string($eventType) || $eventType === '' || !in_array($eventType, self::PAGE_TYPES, true)) {
            throw new UnexpectedValueException('npc_history_row');
        }

        $item = [
            'id' => self::wholeNumber($row['id'] ?? null, false),
            'event_type' => $eventType,
            'gamets' => self::wholeNumber($row['gamets'] ?? null, true, true),
            'gametm' => self::wholeNumber($row['gametm'] ?? null, true, true),
            'recorded_at' => self::recordedAt($row['recorded_at'] ?? null),
            'text' => self::displayText($row['text'] ?? null),
        ];
        if ($eventType === ContextEventType::EditorEvent->value) {
            $count = self::wholeNumber($row['recipient_count'] ?? null, false);
            if ($count > NpcHistoryEvent::MAX_RECIPIENTS) {
                throw new UnexpectedValueException('npc_history_row');
            }
            $item['recipient_count'] = $count;
        }

        return $item;
    }

    /**
     * Counts named NPCs on an editor note, and returns null for every other type.
     */
    private static function recipientCountSql(): string
    {
        $present = 'CASE WHEN jsonb_typeof(e.characters_present) = \'array\' THEN e.characters_present ELSE \'[]\'::jsonb END';

        return 'CASE WHEN e.event_type = \'' . ContextEventType::EditorEvent->value . '\' THEN ('
            . 'SELECT COUNT(*) FROM jsonb_array_elements(' . $present . ') AS person(value) '
            . 'WHERE jsonb_typeof(person.value) = \'object\' AND person.value->>\'role\' = \'recipient\' '
            . 'AND jsonb_typeof(person.value->\'character_id\') = \'number\' '
            . 'AND person.value->>\'character_id\' ~ \'^[1-9][0-9]{0,9}$\' '
            . 'AND (person.value->>\'character_id\')::bigint BETWEEN 1 AND ' . self::CHARACTER_ID_MAX
            . ') ELSE NULL END';
    }

    /**
     * Returns the narrative line, or null when history would hide it.
     */
    public static function displayText(mixed $text): ?string
    {
        if (!is_string($text) || $text === '' || $text === DialogueEventNormalizer::PENDING_PLACEHOLDER) {
            return null;
        }

        return $text;
    }

    /**
     * @param array<mixed> $query
     */
    private static function readPage(array $query, string $name, int $default, int $min, int $max): int
    {
        if (!array_key_exists($name, $query) || $query[$name] === '') {
            return $default;
        }
        $value = $query[$name];
        $normalized = is_string($value) ? ltrim($value, '0') : null;
        if ($normalized === '') {
            $normalized = '0';
        }
        $maxText = (string) $max;
        if (!is_string($value) || preg_match('/\A[0-9]+\z/', $value) !== 1 || $normalized === null
            || strlen($normalized) > strlen($maxText)
            || (strlen($normalized) === strlen($maxText) && strcmp($normalized, $maxText) > 0)
        ) {
            throw new InvalidArgumentException("{$name} must be a whole number from {$min} to {$max}.");
        }
        $number = (int) $normalized;
        if ($number < $min) {
            throw new InvalidArgumentException("{$name} must be a whole number from {$min} to {$max}.");
        }

        return $number;
    }

    private static function flag(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 't';
    }

    private static function wholeNumber(mixed $value, bool $allowNegative, bool $allowZero = false): int
    {
        if (is_int($value)) {
            $text = (string) $value;
        } elseif (is_string($value) && preg_match('/\A-?[0-9]+\z/', $value) === 1) {
            $text = $value;
        } else {
            throw new UnexpectedValueException('npc_history_row');
        }
        $negative = str_starts_with($text, '-');
        if ($negative && !$allowNegative) {
            throw new UnexpectedValueException('npc_history_row');
        }
        $digits = ltrim($text, '-');
        $digits = ltrim($digits, '0');
        if ($digits === '') {
            $digits = '0';
        }
        $limit = (string) PHP_INT_MAX;
        if (strlen($digits) > strlen($limit) || (strlen($digits) === strlen($limit) && strcmp($digits, $limit) > 0)) {
            throw new UnexpectedValueException('npc_history_row');
        }
        if ($digits === '0' && !$allowZero) {
            throw new UnexpectedValueException('npc_history_row');
        }

        return (int) $text;
    }

    private static function recordedAt(mixed $value): string
    {
        if (!is_string($value) || $value === '') {
            throw new UnexpectedValueException('npc_history_row');
        }
        try {
            return (new DateTimeImmutable($value))
                ->setTimezone(new DateTimeZone('UTC'))
                ->format('Y-m-d\TH:i:s.uP');
        } catch (\Exception $exception) {
            throw new UnexpectedValueException('npc_history_row', 0, $exception);
        }
    }
}
