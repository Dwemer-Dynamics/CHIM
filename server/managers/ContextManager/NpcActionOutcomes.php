<?php

/**
 * Reads what really happened to an NPC's recent dialogue actions, for its next dialogue prompt.
 *
 * Three kinds of row are read:
 * - the game's receipts (core_action_receipt): an action was sent, and the game applied, refused,
 *   cancelled, expired or failed it;
 * - the results of plugin content actions (core_plugin_request, kind action): the modder's script reported
 *   succeeded or failed with CompleteRequest, the player cancelled it, or it expired;
 * - unfulfilled intents (core_action_offer_capture.unfulfilled_intent): the model named an action on
 *   the player's direct line, the resolver ran, and no game action was sent.
 *
 * A receipt or a result carries the action's return-message template (ActionMetadata), when the user or
 * the mod set one, and the label of a plugin content action.
 *
 * Only this NPC's rows of the request's own load session and of the last WINDOW_SECONDS are read,
 * at most MAX_RECEIPTS receipts and MAX_UNFULFILLED intents, oldest first. Receipts whose outcome is
 * unknown are left out: they say nothing the NPC could use. The read holds the active playthrough
 * while the load session and the pending line are still current, as NpcTaskReminders does, so a
 * stale load reads nothing. Nothing is written into history or memory, and no reply is created:
 * the rows are only shown to the model on the NPC's next ordinary turn.
 */
declare(strict_types=1);

namespace Chim\Managers\ContextManager;

use Chim\Core\DbManager\Dao\PluginGameDAO;
use Chim\Core\Entities\System\ActionOfferCapture;
use Chim\Core\Entities\System\ActionReceipt;
use Chim\Core\Entities\System\Playthrough;
use Chim\Managers\ActionsManager\ActionMetadata;
use Chim\Managers\ActionsManager\ContentActions;
use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;

final class NpcActionOutcomes
{
    /** How far back a row is still shown, in real seconds. */
    public const WINDOW_SECONDS = 600;

    /** The most receipts one prompt shows. */
    public const MAX_RECEIPTS = 4;

    /** The most unfulfilled intents one prompt shows. */
    public const MAX_UNFULFILLED = 2;

    /**
     * Returns the NPC's recent outcomes, oldest first, while this playthrough is active, its load is
     * $sessionId and $stillCurrent() holds; else [].
     *
     * Each row is either {kind: receipt, action, outcome, reason} or {kind: unfulfilled, intent}. Any
     * failure reads nothing, so dialogue goes on without the block.
     *
     * @param callable(): bool $stillCurrent
     * @return list<array<string, string|null>>
     */
    public static function read(string $playthroughId, mixed $sessionId, int $characterId, callable $stillCurrent, ?DateTimeImmutable $now = null): array
    {
        if (!is_string($sessionId) || $sessionId === '' || $characterId < 1) {
            return [];
        }
        $since = ($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->sub(new DateInterval('PT' . self::WINDOW_SECONDS . 'S'));
        $session = strtolower($sessionId);
        $content = ContentActions::all();
        try {
            $outcome = Playthrough::withActivePlaythrough($playthroughId, static fn (): array =>
                Playthrough::companionCommentSessionMatches($playthroughId, $sessionId) && $stillCurrent() === true
                    ? [
                        ActionReceipt::recentFor($playthroughId, $session, $characterId, $since, self::MAX_RECEIPTS + 4),
                        ActionOfferCapture::recentUnfulfilled($playthroughId, $session, $characterId, $since, self::MAX_UNFULFILLED),
                        PluginGameDAO::recentActionResults($playthroughId, $session, $characterId, $since,
                            array_values(array_unique(array_column($content, 'owner'))), array_column($content, 'id'), self::MAX_RECEIPTS),
                    ]
                    : [[], [], []]);
        } catch (Throwable $exception) {
            \Chim\Lib\SoftFailure::log('NpcActionOutcomes', 'Reading recent action outcomes', $exception);
            return [];
        }
        [$receipts, $unfulfilled, $results] = is_array($outcome['result'] ?? null) ? $outcome['result'] : [[], [], []];
        foreach ($receipts as $index => $receipt) {
            $receipts[$index]['template'] = ActionMetadata::returnMessage(ActionMetadata::OWNER, $receipt['action']);
        }
        foreach ($results as $index => $result) {
            $action = ContentActions::find($result['action']);
            $values = ActionMetadata::effective($result['owner'], $result['action'])['values'] ?? [];
            $results[$index]['label'] = is_string($values['label'] ?? null) ? $values['label'] : ($action['label'] ?? $result['action']);
            $results[$index]['template'] = is_string($values['return_message'] ?? null) ? $values['return_message'] : '';
        }

        return self::merged($receipts, $unfulfilled, $results);
    }

    /**
     * Keeps the usable rows within the limits and orders them oldest first.
     *
     * Content action results count against MAX_RECEIPTS together with the receipts.
     *
     * @param list<array{action: string, outcome: string, reason: ?string, created_at: DateTimeImmutable, template?: string}> $receipts Newest first.
     * @param list<array{intent: string, created_at: DateTimeImmutable}> $unfulfilled Newest first.
     * @param list<array{action: string, status: string, detail: ?string, target: string, item: string, label?: string, template?: string, created_at: DateTimeImmutable}> $results Newest first.
     * @return list<array<string, string|null>>
     */
    public static function merged(array $receipts, array $unfulfilled, array $results = []): array
    {
        $rows = [];
        foreach ($receipts as $receipt) {
            if ($receipt['outcome'] === 'unknown') {
                continue;
            }
            $rows[] = ['kind' => 'receipt', 'action' => $receipt['action'], 'outcome' => $receipt['outcome'],
                'reason' => $receipt['reason'], 'template' => $receipt['template'] ?? '', 'at' => $receipt['created_at']];
        }
        foreach ($results as $result) {
            $rows[] = ['kind' => 'content', 'action' => $result['action'], 'label' => $result['label'] ?? $result['action'],
                'outcome' => $result['status'], 'detail' => $result['detail'], 'target' => $result['target'], 'item' => $result['item'],
                'template' => $result['template'] ?? '', 'at' => $result['created_at']];
        }
        // The newest receipts and results share the MAX_RECEIPTS places, so neither kind crowds out a newer row of the other.
        usort($rows, static fn (array $a, array $b): int => $b['at'] <=> $a['at']);
        $rows = array_slice($rows, 0, self::MAX_RECEIPTS);
        foreach (array_slice($unfulfilled, 0, self::MAX_UNFULFILLED) as $intent) {
            $rows[] = ['kind' => 'unfulfilled', 'intent' => $intent['intent'], 'at' => $intent['created_at']];
        }
        usort($rows, static fn (array $a, array $b): int => $a['at'] <=> $b['at']);

        return array_map(static function (array $row): array {
            unset($row['at']);

            return $row;
        }, $rows);
    }
}
