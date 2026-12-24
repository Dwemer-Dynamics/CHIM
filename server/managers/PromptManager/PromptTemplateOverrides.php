<?php

/**
 * Stores revisioned server wording for an allowlisted prompt. A NULL value uses the default.
 *
 * Existing first-meeting additions keep their original behavior, including preview and scope.
 * New saves replace the editable text only. Shipped text digests guard against stale overrides,
 * and failures fall back to the owning feature's default.
 */
declare(strict_types=1);

namespace Chim\Managers\PromptManager;

use Chim\Core\DbManager\Database;
use Chim\Lib\Logger;
use Closure;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Throwable;

final class PromptTemplateOverrides
{
    public const TABLE = 'core_prompt_template_override';

    // Changes whenever the label, the allowed placeholders or the escaping rule change; older rows become inactive.
    public const CONTRACT_VERSION = 2;
    private const LEGACY_APPEND_VERSION = 1;

    public const MAX_CHARACTERS = 4000;

    // The placeholders an addition may use; both are optional.
    public const PLACEHOLDERS = ['npc', 'player'];

    // Written before every addition in the prompt and in the effective preview.
    public const LABEL = 'Style note from the server owner (wording only; where it differs from the instructions above, follow the instructions above):';

    // Validation failures, by code, with the text shown to the operator.
    public const INVALID = [
        'blank' => 'Write some text, or reset to use the shipped text alone.',
        'too_long' => 'The addition is longer than 4,000 characters.',
        'control_character' => 'The addition holds a control character; only tabs and line breaks are allowed.',
        'unknown_placeholder' => 'Only variables listed for this prompt may be used.',
        'malformed_placeholder' => 'Use double braces only around a listed variable.',
        'invalid_encoding' => 'The addition is not valid UTF-8 text.',
        'wording_marker' => 'Keep {{wording}} exactly once, where the prompt wording goes.',
    ];

    private ?Connection $connection = null;

    /**
     * @param Closure(): Connection|null $connect Gives the connection; the default is the shared EntityManager's.
     */
    public function __construct(
        private readonly PromptTemplateCatalog $catalog = new PromptTemplateCatalog(),
        private readonly ?Closure $connect = null,
    ) {
    }

    /**
     * Normalizes line endings and surrounding whitespace and checks an addition; returns [text, null] or [null, code].
     *
     * @return array{0: string|null, 1: string|null} The code is a key of INVALID.
     */
    public static function validate(string $text, array $placeholders = self::PLACEHOLDERS): array
    {
        if (!mb_check_encoding($text, 'UTF-8')) {
            return [null, 'invalid_encoding'];
        }
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        // Controls are checked before trimming, so one at either end is refused rather than dropped.
        $error = preg_match('/[^\P{Cc}\t\n]/u', $text) === 1 ? 'control_character' : null;
        // Trims what JavaScript's trim() does, so the page and the server agree on blank and on length.
        $text = (string) preg_replace('/^[\s\p{Z}\x{FEFF}]+|[\s\p{Z}\x{FEFF}]+$/u', '', $text);
        $error ??= match (true) {
            $text === '' => 'blank',
            mb_strlen($text, 'UTF-8') > self::MAX_CHARACTERS => 'too_long',
            default => self::placeholderError($text, $placeholders),
        };
        // Fixed instructions around wording must say once where that wording goes.
        if ($error === null && in_array('wording', $placeholders, true) && substr_count($text, PromptWording::WORDING_MARKER) !== 1) {
            $error = 'wording_marker';
        }

        return $error === null ? [$text, null] : [null, $error];
    }

    /**
     * Writes the labeled block that follows the shipped text: escaped text, then names in one pass.
     *
     * Without names the placeholders stay literal, as in the effective preview.
     *
     * @param array{npc: string, player: string}|null $names Raw names; they are escaped here.
     */
    public static function block(string $addition, ?array $names = null): string
    {
        $text = self::escape($addition);
        if ($names !== null) {
            $text = strtr($text, ['{{npc}}' => self::escape($names['npc']), '{{player}}' => self::escape($names['player'])]);
        }

        return self::LABEL . "\n" . $text;
    }

    /**
     * Returns the strong ETag of a template's override state at a revision.
     */
    public function etag(string $id, int $revision): ?string
    {
        $freshness = $this->freshness($id);

        return $freshness === null ? null : sprintf('"pt%d-%s-r%d-%s"', self::CONTRACT_VERSION, $id, $revision, $freshness);
    }

    /**
     * Returns the revision an If-Match value names when it matches the current contract and shipped text, else null.
     */
    public function revisionFromEtag(string $id, string $ifMatch): ?int
    {
        $freshness = $this->freshness($id);
        $pattern = sprintf('/^"pt%d-%s-r(0|[1-9][0-9]{0,17})-%s"$/D', self::CONTRACT_VERSION, preg_quote($id, '/'), $freshness ?? 'x');

        return $freshness !== null && preg_match($pattern, trim($ifMatch), $match) === 1 ? (int) $match[1] : null;
    }

    /**
     * Tells whether the store can be used: 'ready', 'missing' (migration not run) or 'unsupported'.
     */
    public function storeStatus(): string
    {
        try {
            $connection = $this->connection();
            if (!$connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
                return 'unsupported';
            }

            $exists = $connection->fetchOne(
                "SELECT EXISTS (SELECT 1 FROM pg_attribute WHERE attrelid = to_regclass(?) AND attname = 'previous_wording_mode' AND NOT attisdropped)",
                ['public.' . self::TABLE]
            );

            return in_array($exists, [true, 't', 1, '1'], true) ? 'ready' : 'missing';
        } catch (Throwable $exception) {
            self::logFailure('checked', $exception);

            return 'unsupported';
        }
    }

    /**
     * Reads one template's stored state: revision, addition, previous value and whether the addition is active.
     *
     * @return array{revision: int, addition: string|null, previous: string|null, state: string}
     *     state: shipped (no addition), active, stale (other contract or shipped text) or invalid.
     */
    public function read(string $id): array
    {
        return $this->readMany([$id])[$id];
    }

    /** Reads catalog status for the requested IDs in one database round trip. */
    public function readMany(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $rows = $this->connection()->fetchAllAssociativeIndexed(
            'SELECT template_id, addition, previous_addition, previous_wording_mode, revision, contract_version, shipped_digest, wording_mode '
            . 'FROM ' . self::TABLE . ' WHERE template_id IN (?)',
            [$ids],
            [ArrayParameterType::STRING]
        );
        $result = [];
        foreach ($ids as $id) {
            $row = $rows[$id] ?? null;
            $result[$id] = [
                'revision' => (int) ($row['revision'] ?? 0),
                'addition' => $row['addition'] ?? null,
                'previous' => $row['previous_addition'] ?? null,
                'previous_wording_mode' => $row['previous_wording_mode'] ?? null,
                'wording_mode' => $row['wording_mode'] ?? 'replace',
                'state' => $row === null ? 'shipped' : $this->state($id, $row),
            ];
        }

        return $result;
    }

    /**
     * Saves a checked addition if the stored revision is still the expected one; returns the new revision or null when stale.
     */
    public function save(string $id, string $addition, int $expectedRevision): ?int
    {
        $digest = $this->catalog->sourceDigest($id);
        if ($digest === null || !PromptTemplateCatalog::isEditable($id)) {
            return null;
        }
        $values = ['id' => $id, 'addition' => $addition, 'expected' => $expectedRevision,
            'contract' => self::CONTRACT_VERSION, 'digest' => $digest];
        // Revision zero has no row: the insert loses to any other first save that committed.
        $revision = $expectedRevision === 0
            ? $this->connection()->fetchOne(
                'INSERT INTO ' . self::TABLE . ' (template_id, addition, previous_addition, revision, contract_version, shipped_digest, wording_mode) '
                . "VALUES (:id, :addition, NULL, 1, :contract, :digest, 'replace') ON CONFLICT (template_id) DO NOTHING RETURNING revision",
                array_diff_key($values, ['expected' => true])
            )
            : $this->connection()->fetchOne(
                'UPDATE ' . self::TABLE . ' SET previous_wording_mode = CASE WHEN addition IS NULL THEN previous_wording_mode ELSE wording_mode END, '
                . 'previous_addition = COALESCE(addition, previous_addition), addition = :addition, '
                . "wording_mode = 'replace', revision = revision + 1, contract_version = :contract, shipped_digest = :digest, updated_at = CURRENT_TIMESTAMP "
                . 'WHERE template_id = :id AND revision = :expected RETURNING revision',
                $values
            );

        return $revision === false ? null : (int) $revision;
    }

    /**
     * Clears the addition if the stored revision is still the expected one, keeping it as the previous value.
     *
     * Returns the revision after the reset, which is unchanged when there was nothing to clear, or null when stale.
     */
    public function reset(string $id, int $expectedRevision): ?int
    {
        $revision = $this->connection()->fetchOne(
            'UPDATE ' . self::TABLE . ' SET previous_addition = addition, previous_wording_mode = wording_mode, addition = NULL, revision = revision + 1, '
            . 'updated_at = CURRENT_TIMESTAMP WHERE template_id = ? AND revision = ? AND addition IS NOT NULL RETURNING revision',
            [$id, $expectedRevision]
        );
        if ($revision !== false) {
            return (int) $revision;
        }
        // Nothing was cleared: fine when the addition is already gone at the expected revision.
        $current = $this->read($id);

        return $current['revision'] === $expectedRevision && $current['addition'] === null ? $expectedRevision : null;
    }

    /**
     * Adds the active addition of a template to its rendered shipped text; for PromptManager::firstMeeting().
     *
     * Reads the store at most once, by primary key, and only for the two
     * templates that accept an addition. Any failure, an inactive addition or
     * no addition gives $rendered unchanged.
     *
     * @param string $rendered The shipped template with its placeholders already filled in.
     * @param string $npcName The NPC's raw name; it is escaped here.
     * @param string $playerName The player's raw display name; it is escaped here.
     */
    public function appendTo(string $id, string $rendered, string $npcName, string $playerName, bool $allowLegacy = true): string
    {
        if (!PromptTemplateCatalog::isEditable($id)) {
            return $rendered;
        }
        try {
            $row = $this->readForPrompt($id);
        } catch (Throwable $exception) {
            self::logFailure('read', $exception);

            return $rendered;
        }
        if ($row === null || $row['addition'] === null || $this->state($id, $row) !== 'active') {
            return $rendered;
        }

        if ($row['wording_mode'] === 'replace') {
            return strtr(self::escape($row['addition']), ['{{npc}}' => self::escape($npcName), '{{player}}' => self::escape($playerName)]);
        }

        return !$allowLegacy ? $rendered : $rendered . "\n\n" . self::block($row['addition'], ['npc' => $npcName, 'player' => $playerName]);
    }

    /** Reads the replacement without changing the position of runtime data or the parser contract. */
    public function wording(string $id, string $rendered, array $values, bool $escape): string
    {
        if (!PromptTemplateCatalog::isEditable($id)) {
            return $rendered;
        }
        try {
            $row = $this->readForPrompt($id);
            if ($row !== null && $row['wording_mode'] === 'replace' && $this->state($id, $row) === 'active') {
                return strtr($escape ? self::escape($row['addition']) : $row['addition'], $values);
            }
        } catch (Throwable $exception) {
            self::logFailure('read', $exception);
        }

        return $rendered;
    }

    /** Tells whether this template's stored replacement is active for the current shipped text. */
    public function hasActiveReplacement(string $id): bool
    {
        if (!PromptTemplateCatalog::isEditable($id)) {
            return false;
        }
        try {
            $row = $this->readForPrompt($id);
        } catch (Throwable $exception) {
            self::logFailure('read', $exception);

            return false;
        }

        return $row !== null && $row['wording_mode'] === 'replace' && $this->state($id, $row) === 'active';
    }

    /**
     * Reads the row a prompt needs, bounded to one more character than an addition may have.
     *
     * Inside an open transaction the read runs in a savepoint, so a missing table cannot abort the caller's transaction.
     *
     * @return array<string, mixed>|null
     */
    private function readForPrompt(string $id): ?array
    {
        $connection = $this->connection();
        $sql = 'SELECT substr(addition, 1, ' . (self::MAX_CHARACTERS + 1) . ') AS addition, contract_version, shipped_digest, wording_mode FROM '
            . self::TABLE . ' WHERE template_id = ?';
        if (!$connection->isTransactionActive()) {
            $row = $connection->fetchAssociative($sql, [$id]);

            return $row === false ? null : $row;
        }
        $savepoint = 'prompt_template_override_read';
        $connection->createSavepoint($savepoint);
        try {
            $row = $connection->fetchAssociative($sql, [$id]);
            $connection->releaseSavepoint($savepoint);
        } catch (Throwable $exception) {
            $connection->rollbackSavepoint($savepoint);
            throw $exception;
        }

        return $row === false ? null : $row;
    }

    /**
     * Tells whether a stored row's addition is active, stale or invalid under the current contract and shipped text.
     *
     * @param array<string, mixed> $row
     */
    private function state(string $id, array $row): string
    {
        if (!is_string($row['addition'] ?? null)) {
            return 'shipped';
        }
        $contract = $row['wording_mode'] === 'append' ? self::LEGACY_APPEND_VERSION : self::CONTRACT_VERSION;
        // Smart Wait changed perspective without changing placeholders. Keep replacements saved against the first editable wording.
        $previousWait = $id === 'smart_wait' && $row['wording_mode'] === 'replace'
            && $row['shipped_digest'] === '1b8e14af2e8288012ea043de713f0e5d50d2ffc3970245586e5e595ebd90327e';
        if ((int) $row['contract_version'] !== $contract
            || (!$previousWait && !hash_equals((string) $this->catalog->sourceDigest($id), (string) $row['shipped_digest']))) {
            return 'stale';
        }
        if (PromptTokenLimits::definition($id) !== null) {
            return $row['wording_mode'] === 'replace' && PromptTokenLimits::valid($row['addition']) ? 'active' : 'invalid';
        }
        [$text] = self::validate($row['addition'], $this->catalog->detail($id)['placeholders'] ?? []);

        return $text === $row['addition'] ? 'active' : 'invalid';
    }

    /**
     * Returns a short digest of the contract version and the shipped text, or null when the text is unreadable.
     */
    private function freshness(string $id): ?string
    {
        $digest = $this->catalog->sourceDigest($id);

        return $digest === null ? null : substr(hash('sha256', self::CONTRACT_VERSION . "\n" . $digest), 0, 16);
    }

    /**
     * Returns the INVALID code for a double brace that is not {{npc}} or {{player}}, or null.
     *
     * Single braces are ordinary text; three or more in a row, as in {{{npc}}}, are malformed.
     */
    private static function placeholderError(string $text, array $placeholders): ?string
    {
        if (preg_match_all('/\{\{([^{}]*)\}\}/', $text, $matches) > 0
            && array_diff($matches[1], $placeholders) !== []) {
            return 'unknown_placeholder';
        }
        $rest = str_replace(array_map(static fn (string $key): string => '{{' . $key . '}}', $placeholders), "\0", $text);

        return str_contains($rest, '{{') || str_contains($rest, '}}') || preg_match('/\{{3}|\}{3}/', $text) === 1
            ? 'malformed_placeholder' : null;
    }

    /**
     * Escapes text as XML data, as PromptManager escapes other prompt data.
     */
    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Logs that the store failed, naming only the step and the exception class; never addition text or SQL.
     */
    private static function logFailure(string $step, Throwable $exception): void
    {
        Logger::log(Logger::ERROR, 'PromptTemplateOverrides',
            "The prompt template override store could not be {$step} (" . $exception::class . '); the shipped text is used.');
    }

    /**
     * Returns the connection, from the shared EntityManager unless another was given.
     */
    private function connection(): Connection
    {
        return $this->connection ??= $this->connect !== null ? ($this->connect)() : Database::getEntityManager()->getConnection();
    }
}
