<?php

/**
 * The narrator's two NPC actions: narrator_teleport_npc and narrator_spawn_npc. NarratorActions offers, chooses and
 * publishes them like its other actions; this class holds what is particular to them.
 *
 * Teleport NPC. The options are registered NPCs (one actor link, not reported essential) that the player's line
 * names by full name or given name, at most MAX_NPC_OPTIONS, with two NPCs of one name both left out. An NPC moved in
 * the last cooldown_minutes, or any NPC once max_per_playthrough moves were applied, is not offered. The game checks
 * the rest before it moves anyone (protected, combat, scene, sleeping, dead, other worldspace, see
 * client docs/design/narrator-actions.md). An applied receipt writes the ledger row and tells the NPC it was moved.
 *
 * Spawn NPC. The option exists only when the player's line asks for someone (a creation verb and a person word),
 * and only while the per-playthrough, per-hour and active caps leave room. When it is chosen, the Create Character
 * generator drafts the character from the player's line (CharacterDraft::forRole: one bounded call to the configured
 * background large model connector, never the decision model), and the draft is checked again here: normal
 * protection, not hostile, no fixed place, a name no NPC has. Any failure publishes nothing. The draft waits in the
 * server-only request of the narrator.action; on Allow the game posts spawn_npc to the checkpoint route, and spawn()
 * imports the profile, records its provenance and places it through CharacterCreation::spawn(), the same placement
 * Create Character uses (at the player, a persistent actor the save keeps). The narrator never places anything the
 * player did not allow, and a model reply is never trusted beyond the closed choices the generator validates.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

use Chim\Core\DbManager\Dao\ActionReceiptDAO;
use Chim\Core\DbManager\Dao\NarratorNpcActionDAO;
use Chim\Core\DbManager\Dao\PlaythroughDAO;
use Chim\Core\DbManager\Editor\CharacterCreation;
use Chim\Core\DbManager\Editor\EditError;
use Chim\Core\DbManager\Editor\EntityEditor;
use Chim\Core\Entities\System\ContextEvent;
use Chim\Lib\Logger;
use Chim\Managers\CharacterManager\CharacterCatalog;
use Chim\Managers\CharacterManager\CharacterDraft;
use Chim\Managers\ContextManager\ContextEventType;
use Chim\Managers\GameRpc\GameRpcClient;
use Chim\Managers\MessageHandler\Message\MessageStatus;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;

final class NarratorNpcActions
{
    /** Metadata cap fields. Their defaults and limits are NarratorActions::CAP_FIELDS. */
    public const PER_PLAYTHROUGH_FIELD = 'max_per_playthrough';
    public const COOLDOWN_FIELD = 'cooldown_minutes';
    public const PER_HOUR_FIELD = 'max_per_hour';
    public const ACTIVE_FIELD = 'max_active';

    /** The checkpoint route action the game posts on Allow, and the request field holding the draft. */
    public const SPAWN_ROUTE_ACTION = 'spawn_npc';
    public const DRAFT_FIELD = 'narrator_npc_draft';

    /** At most this many NPCs reach one choice. */
    public const MAX_NPC_OPTIONS = 8;

    /** The idea is the player's line, cut to this many characters. */
    public const MAX_IDEA_CHARS = 300;

    /** Display limits of the published fields, the same the game checks. */
    public const MAX_NAME_BYTES = 80;
    private const MAX_OCCUPATION_CHARS = 150;

    /** Words that ask for a character to be made or brought, and words that name a person. Both must appear. */
    private const SPAWN_VERBS = ['spawn', 'summon', 'conjure', 'create', 'send', 'bring', 'introduce', 'make', 'find'];
    private const PERSON_WORDS = [
        'someone', 'somebody', 'person', 'character', 'npc', 'stranger', 'traveller', 'traveler', 'visitor', 'companion',
        'man', 'woman', 'merchant', 'bard', 'courier', 'guard', 'hunter', 'mage', 'priest', 'warrior', 'adventurer',
        'new', 'a', 'an',
    ];

    /** The exact fields of a spawn_npc request. */
    private const ROUTE_KEYS = ['action', 'playthrough_id', 'session_id', 'operation_id', 'message_id', 'request_id'];

    /**
     * The teleport options of a line: registered NPCs it names, not cooling down. Pure: the candidates are passed in.
     *
     * An NPC is named when the line has every word of its name, or its given name (the first name word). Two
     * candidates of one name cannot be told apart on the confirmation, so neither is offered.
     *
     * @param list<string> $lineWords NarratorActions::words() of the player's line.
     * @param list<array{character_id: int, name: string, plugin: string, refid: string}> $candidates
     * @param list<int> $cooling Characters moved within the cooldown.
     * @return list<array{id: string, description: string, action: string, fields: array<string, mixed>}>
     */
    public static function teleportOptions(array $lineWords, array $candidates, array $cooling): array
    {
        $byName = [];
        $ambiguous = [];
        foreach ($candidates as $npc) {
            $name = trim($npc['name']);
            $nameWords = NarratorActions::words($name);
            if ($nameWords === [] || strlen($name) > self::MAX_NAME_BYTES || preg_match('/\p{C}/u', $name) === 1
                || (array_diff($nameWords, $lineWords) !== [] && !in_array($nameWords[0], $lineWords, true))) {
                continue;
            }
            $key = mb_strtolower($name, 'UTF-8');
            if (isset($byName[$key])) {
                $ambiguous[$key] = true;
                continue;
            }
            $byName[$key] = $npc + ['name' => $name];
        }
        $options = [];
        foreach (array_diff_key($byName, $ambiguous) as $npc) {
            if (in_array($npc['character_id'], $cooling, true)) {
                continue;
            }
            $options[] = [
                'id' => 'npc_' . (count($options) + 1),
                'description' => "Move {$npc['name']} to the player's side.",
                'action' => NarratorActions::TELEPORT_NPC,
                'fields' => [NarratorActions::TELEPORT_NPC => [
                    'name' => $npc['name'],
                    'character_id' => $npc['character_id'],
                    'plugin' => $npc['plugin'],
                    'refid' => $npc['refid'],
                ]],
            ];
            if (count($options) === self::MAX_NPC_OPTIONS) {
                break;
            }
        }

        return $options;
    }

    /**
     * The spawn option of a line, or null when the line does not ask for someone. Pure.
     *
     * The option carries the idea only; the character is drafted after the option is chosen.
     *
     * @return array{id: string, description: string, action: string, fields: array<string, mixed>}|null
     */
    public static function spawnOption(string $playerLine): ?array
    {
        $tokens = preg_split('/[^\p{L}]+/u', mb_strtolower($playerLine, 'UTF-8'), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (array_intersect($tokens, self::SPAWN_VERBS) === [] || array_intersect($tokens, self::PERSON_WORDS) === []) {
            return null;
        }
        $idea = self::idea($playerLine);
        if ($idea === '') {
            return null;
        }

        return [
            'id' => 'new_character',
            'description' => 'Bring a new character the player asked for near the player: "' . $idea . '".',
            'action' => NarratorActions::SPAWN_NPC,
            'fields' => [NarratorActions::SPAWN_NPC => ['idea' => $idea]],
        ];
    }

    /**
     * The NPC options the policies allow for this line: teleport and spawn, each only within its caps.
     *
     * @param list<string> $offered
     * @param array<string, array<string, int>> $policies Only the enabled, offered actions.
     * @return list<array{id: string, description: string, action: string, fields: array<string, mixed>}>
     */
    public static function options(array $offered, string $playerLine, array $policies, string $playthroughId, ?DateTimeImmutable $now = null): array
    {
        $now ??= new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $options = [];
        $teleport = $policies[NarratorActions::TELEPORT_NPC] ?? null;
        if (in_array(NarratorActions::TELEPORT_NPC, $offered, true) && $teleport !== null) {
            $words = NarratorActions::words($playerLine);
            $used = NarratorNpcActionDAO::counts($playthroughId, NarratorActions::TELEPORT_NPC, $now->format(DATE_ATOM));
            if ($words !== [] && $used['total'] < $teleport[self::PER_PLAYTHROUGH_FIELD]) {
                $since = $now->modify('-' . $teleport[self::COOLDOWN_FIELD] . ' minutes')->format(DATE_ATOM);
                $cooling = $teleport[self::COOLDOWN_FIELD] === 0
                    ? [] : NarratorNpcActionDAO::charactersSince($playthroughId, NarratorActions::TELEPORT_NPC, $since);
                $options = self::teleportOptions($words, NarratorNpcActionDAO::namedActors($words, 64), $cooling);
            }
        }
        $spawn = $policies[NarratorActions::SPAWN_NPC] ?? null;
        if (in_array(NarratorActions::SPAWN_NPC, $offered, true) && $spawn !== null
            && self::spawnRefusal($playthroughId, $spawn, $now) === null) {
            $option = self::spawnOption($playerLine);
            if ($option !== null) {
                $options[] = $option;
            }
        }

        return $options;
    }

    /**
     * Why a spawn would pass a cap now (cap_playthrough, cap_hour or cap_active), or null when it may happen.
     *
     * The total and hourly counts keep every narrator-made character, also one a loaded save took away again: a
     * rollback never gives a spawn back. Only the active count follows the timeline.
     *
     * @param array<string, int> $policy
     */
    public static function spawnRefusal(string $playthroughId, array $policy, DateTimeImmutable $now): ?string
    {
        $counts = NarratorNpcActionDAO::counts($playthroughId, NarratorActions::SPAWN_NPC, $now->modify('-1 hour')->format(DATE_ATOM));

        return match (true) {
            $counts['total'] >= $policy[self::PER_PLAYTHROUGH_FIELD] => 'cap_playthrough',
            $counts['since'] >= $policy[self::PER_HOUR_FIELD] => 'cap_hour',
            NarratorNpcActionDAO::activeSpawns($playthroughId, NarratorActions::SPAWN_NPC) >= $policy[self::ACTIVE_FIELD] => 'cap_active',
            default => null,
        };
    }

    /**
     * Turns a chosen spawn option into the published one: drafts the character and checks the draft.
     *
     * Returns null, after logging why, when no model is configured, the call fails, or the draft is refused.
     *
     * @param array{id: string, description: string, action: string, fields: array<string, mixed>} $chosen
     * @param array<string, mixed> $input
     * @return array{id: string, description: string, action: string, fields: array<string, mixed>, request: array<string, mixed>}|null
     */
    public static function drafted(array $chosen, array $input, ?CharacterDraft $generator = null): ?array
    {
        $idea = $chosen['fields'][NarratorActions::SPAWN_NPC]['idea'] ?? '';
        try {
            $catalog = self::catalog();
            $draft = ($generator ?? new CharacterDraft())->forRole($idea, $catalog, '', (string) $input['operation_id']);
            $fields = self::checkedDraft($draft, $catalog, $idea);
            if (self::nameTaken($fields['name'])) {
                throw EditError::conflict('An NPC already has this name.');
            }
        } catch (Throwable $failure) {
            Logger::log(Logger::WARN, 'NarratorActions', "Operation {$input['operation_id']}: narrator_spawn_npc not sent: draft refused ("
                . ($failure instanceof EditError ? $failure->getMessage() : $failure::class) . ')');

            return null;
        }

        return [
            'id' => $chosen['id'],
            'description' => $chosen['description'],
            'action' => NarratorActions::SPAWN_NPC,
            'fields' => [NarratorActions::SPAWN_NPC => $fields],
            'request' => [self::DRAFT_FIELD => ['name' => $draft['name'], 'document' => $draft['document']]],
        ];
    }

    /**
     * Checks a generator draft the way a narrator spawn needs it and returns the published fields.
     *
     * forRole() already validated every model value against the catalog; this refuses what Create Character would
     * allow but a narrator may not: a protected or essential recipe, a hostile one, a fixed place or destination, a
     * Background Life flag, or a name the confirmation cannot show.
     *
     * @param array{name: mixed, document: mixed} $draft
     * @return array{name: string, occupation: string, race: string, sex: string, idea: string}
     */
    public static function checkedDraft(array $draft, array $catalog, string $idea): array
    {
        $document = $draft['document'] ?? null;
        $recipe = is_array($document) ? ($document['creation'] ?? null) : null;
        $name = $draft['name'] ?? null;
        $occupation = is_array($document) ? ($document['occupation'] ?? null) : null;
        if (!is_array($recipe) || !is_string($name) || !is_string($occupation)) {
            throw EditError::invalid('The draft is incomplete.');
        }
        $recipe = CharacterCatalog::validate($recipe, $catalog);
        $face = $catalog['faces'][$recipe['face']] ?? null;
        $plain = static fn (string $text, int $limit): bool => trim($text) !== '' && strlen($text) <= $limit && preg_match('/\p{C}/u', $text) !== 1;
        if ($recipe['protection'] !== 'normal' || $recipe['disposition'] === 'hostile' || $recipe['location'] !== null
            || $recipe['destination'] !== null || $recipe['background'] !== false || ($document['npc_name'] ?? null) !== $name
            || !$plain($name, self::MAX_NAME_BYTES) || !$plain($occupation, self::MAX_OCCUPATION_CHARS)
            || !is_array($face) || !in_array($face[1] ?? null, ['Male', 'Female'], true) || !is_string($face[0] ?? null)
            || !$plain($face[0], 40)) {
            throw EditError::invalid('The draft is not one a narrator may place.');
        }

        return ['name' => trim($name), 'occupation' => trim($occupation), 'race' => $face[0], 'sex' => $face[1], 'idea' => $idea];
    }

    /**
     * True when a published narrator NPC action has exactly its documented fields.
     *
     * @param array<string, mixed> $fields
     */
    public static function publishedFields(string $action, array $fields): bool
    {
        $plain = static fn (mixed $text, int $limit): bool => is_string($text) && trim($text) !== '' && strlen($text) <= $limit
            && preg_match('/\p{C}/u', $text) !== 1;
        if ($action === NarratorActions::TELEPORT_NPC) {
            return array_keys($fields) === ['name', 'character_id', 'plugin', 'refid']
                && $plain($fields['name'], self::MAX_NAME_BYTES)
                && is_int($fields['character_id']) && $fields['character_id'] >= 1 && $fields['character_id'] <= 2147483647
                && is_string($fields['plugin']) && ($fields['plugin'] === '' || ($fields['plugin'] === strtolower(trim($fields['plugin']))
                    && strlen($fields['plugin']) <= 255 && preg_match('/[\x00-\x1F\/\\\\]/', $fields['plugin']) !== 1))
                && is_string($fields['refid']) && preg_match('/\A[0-9A-F]{8}\z/', $fields['refid']) === 1
                && ($fields['plugin'] !== '' || str_starts_with($fields['refid'], 'FF'));
        }

        return array_keys($fields) === ['name', 'occupation', 'race', 'sex', 'idea']
            && $plain($fields['name'], self::MAX_NAME_BYTES) && $plain($fields['occupation'], self::MAX_OCCUPATION_CHARS)
            && $plain($fields['race'], 40) && in_array($fields['sex'], ['Male', 'Female'], true)
            && $plain($fields['idea'], self::MAX_IDEA_CHARS * 4) && mb_strlen($fields['idea'], 'UTF-8') <= self::MAX_IDEA_CHARS;
    }

    /**
     * Places the character of an allowed narrator_spawn_npc: the checkpoint route's spawn_npc action.
     *
     * The message must be the delivered narrator_spawn_npc of that operation, session and playthrough, and the
     * action still enabled within its caps. The first call imports the drafted profile and records its provenance;
     * a repeated call for the same message places that same character again (Create Character never doubles it).
     * Answers {spawned: true, character_id, rid, complete} or {spawned: false, reason}.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function spawn(array $input, ?GameRpcClient $client = null, ?EntityEditor $editor = null): array
    {
        $keys = array_keys($input);
        sort($keys);
        $expected = self::ROUTE_KEYS;
        sort($expected);
        $uuid = static fn (mixed $value): bool => is_string($value)
            && preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $value) === 1;
        if ($keys !== $expected || !is_int($input['message_id']) || $input['message_id'] < 1 || !$uuid($input['playthrough_id'])
            || !$uuid($input['session_id']) || !$uuid($input['operation_id']) || !$uuid($input['request_id'])) {
            throw new \InvalidArgumentException('Invalid narrator spawn request.');
        }
        $refuse = static function (string $reason) use ($input): array {
            Logger::log(Logger::INFO, 'NarratorActions', "Message {$input['message_id']}: narrator_spawn_npc refused ({$reason})");

            return ['spawned' => false, 'reason' => $reason];
        };
        if (PlaythroughDAO::findActiveSession() !== ['playthrough_id' => $input['playthrough_id'], 'session_id' => $input['session_id']]) {
            return $refuse('session_mismatch');
        }
        $policy = NarratorActions::policy(NarratorActions::SPAWN_NPC);
        if ($policy === null) {
            return $refuse('disabled');
        }
        $db = NarratorNpcActionDAO::connection();
        $published = $db->transactional(static function () use ($input): ?array {
            $message = ActionReceiptDAO::lockMessage($input['message_id']);
            $payload = $message?->getPayload();
            $request = $message?->getRequestPayload();
            $result = is_array($payload) ? ($payload['result'] ?? null) : null;
            if ($message === null || !is_array($request) || !is_array($result)
                || $message->getMessageType() !== NarratorActions::MESSAGE_TYPE
                || !in_array($message->getStatus(), [MessageStatus::Delivered, MessageStatus::Completed], true)
                || ($result['action'] ?? null) !== NarratorActions::SPAWN_NPC || !NarratorActions::published($result)
                || ($payload['chain_id'] ?? null) !== $input['operation_id'] || ($request['operation_id'] ?? null) !== $input['operation_id']
                || ($payload['session_id'] ?? null) !== $input['session_id'] || ($request['playthrough_id'] ?? null) !== $input['playthrough_id']
                || !is_array($request[self::DRAFT_FIELD] ?? null)) {
                return null;
            }

            return ['payload' => $payload, 'draft' => $request[self::DRAFT_FIELD]];
        });
        if ($published === null) {
            return $refuse('binding_mismatch');
        }
        $payload = $published['payload'];
        $fields = $payload['result'][NarratorActions::SPAWN_NPC];
        $catalog = self::catalog();
        $characterId = NarratorNpcActionDAO::characterOf($input['message_id']);
        if ($characterId === null) {
            $refusal = self::spawnRefusal($input['playthrough_id'], $policy, new DateTimeImmutable('now', new DateTimeZone('UTC')));
            if ($refusal !== null) {
                return $refuse($refusal);
            }
            try {
                // The stored draft is checked again exactly as at publication; it never left the server.
                if (self::checkedDraft($published['draft'], $catalog, $fields['idea']) !== $fields) {
                    return $refuse('binding_mismatch');
                }
                $imported = ($editor ?? EntityEditor::createDefault())->importCatalogNpc($published['draft'], false, $catalog);
            } catch (EditError $error) {
                return $refuse($error->getStatus() === 409 ? 'name_taken' : 'draft_invalid');
            }
            $characterId = (int) $imported['character_id'];
            NarratorNpcActionDAO::record($input['playthrough_id'], NarratorActions::SPAWN_NPC, $input['message_id'], $characterId,
                (string) $payload['narrator_id'], (string) $payload['narrator_name'], $fields['idea']);
            self::tell($input['playthrough_id'], $characterId, "{$payload['narrator_name']} brought {$fields['name']} near the player,"
                . " who had asked for someone: \"{$fields['idea']}\".", 'narrator_spawn');
        }
        try {
            $state = CharacterCreation::state($db, $characterId);
            $placed = CharacterCreation::spawn($db, $characterId, [
                'session' => $input['session_id'], 'request_id' => $input['request_id'],
                'revision' => $state['revision'], 'name' => $state['name'],
            ], $client, $catalog);
        } catch (EditError $error) {
            Logger::log(Logger::WARN, 'NarratorActions', "Message {$input['message_id']}: narrator_spawn_npc not placed ({$error->getMessage()})");

            return ['spawned' => false, 'reason' => 'place_failed', 'character_id' => $characterId];
        }

        return ['spawned' => true, 'character_id' => $characterId, 'rid' => $placed['rid'], 'complete' => $placed['complete']];
    }

    /**
     * After a narrator NPC receipt was recorded: an applied move writes the ledger row and tells the NPC.
     *
     * Runs outside the receipt transaction; a failure is logged and changes nothing the receipt answered.
     *
     * @param array{action_message_id: int, playthrough_id: string, action: string, outcome: string} $receipt
     * @param array<string, mixed> $payload The delivered narrator.action payload.
     */
    public static function afterReceipt(array $receipt, array $payload): void
    {
        $fields = $payload['result'][NarratorActions::TELEPORT_NPC] ?? null;
        if ($receipt['action'] !== NarratorActions::TELEPORT_NPC || $receipt['outcome'] !== 'applied' || !is_array($fields)) {
            return;
        }
        try {
            $narrator = is_string($payload['narrator_name'] ?? null) ? $payload['narrator_name'] : 'The narrator';
            if (NarratorNpcActionDAO::record($receipt['playthrough_id'], NarratorActions::TELEPORT_NPC, $receipt['action_message_id'],
                $fields['character_id'], (string) ($payload['narrator_id'] ?? ''), $narrator, null)) {
                self::tell($receipt['playthrough_id'], $fields['character_id'],
                    "{$narrator} moved {$fields['name']} to the player's side in an instant, by the player's wish.", 'narrator_teleport');
            }
        } catch (Throwable $failure) {
            Logger::log(Logger::ERROR, 'NarratorActions', 'Narrator NPC move not recorded: ' . $failure::class);
        }
    }

    /**
     * The idea text of a line: one line of plain text, at most MAX_IDEA_CHARS characters.
     */
    private static function idea(string $playerLine): string
    {
        $text = trim((string) preg_replace('/[\p{C}\s]+/u', ' ', $playerLine));

        return trim(mb_substr($text, 0, self::MAX_IDEA_CHARS, 'UTF-8'));
    }

    /**
     * The catalog narrator drafts use: the bundled faces, outfits and items, with item overrides, locations and the
     * voices other NPCs use. Installed asset packs are known only to an open Create Character menu, so they are
     * not offered here.
     *
     * @return array<string, mixed>
     */
    private static function catalog(): array
    {
        return CharacterCatalog::forDraft(NarratorNpcActionDAO::connection(), CharacterCatalog::load());
    }

    /**
     * True when an NPC already has this name, ignoring case; the import would refuse it.
     */
    private static function nameTaken(string $name): bool
    {
        return NarratorNpcActionDAO::connection()->fetchOne(
            'SELECT 1 FROM core_npc WHERE LOWER(TRIM(canonical_name)) = LOWER(?) LIMIT 1',
            [trim($name)]
        ) !== false;
    }

    /**
     * Gives one NPC a short event of what the narrator did to it, at the newest game time of the playthrough.
     *
     * Events after a loaded save point are discarded with the rest of that timeline.
     */
    private static function tell(string $playthroughId, int $characterId, string $text, string $source): void
    {
        ContextEvent::record($playthroughId, ContextEventType::EditorEvent->value, ContextEvent::findLatestGamets($playthroughId) ?? 0, 0,
            null, [['character_id' => $characterId, 'role' => 'recipient']], null, [], ['text' => $text], ['source' => $source],
            null, null, new DateTimeImmutable('now', new DateTimeZone('UTC')));
    }
}
