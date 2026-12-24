<?php

/**
 * Tells the game which quest NPCs, items and letters the activated AI quests need, so it can place and clean them up itself.
 *
 * The game owns the placed objects: it keeps their references in its co-save,
 * places a step's assets when that step becomes current (it knows the step,
 * because it keeps quest progress), and deletes a quest's world objects when
 * the quest completes or is no longer activated. The server only sends, once
 * per load session and whenever the activations change:
 *
 * - ai_quest.assets.sync, one call per activated quest that has assets:
 *   {playthrough_id, session_id, quest_id, revision, step_count, assets}, where
 *   every asset carries its step index and the Skyrim.esm base FormID from
 *   QuestAssetCatalog, never a value the model wrote;
 * - ai_quest.assets.retain {playthrough_id, session_id, quest_ids}: every
 *   activated quest, so the game deletes the world objects of the others. It
 *   is sent only once assets were ever used in the playthrough, and never
 *   when the activation list could not be read whole.
 *
 * A unit's signature is the SHA-1 of its params, session included, stored in
 * core_ai_quest_asset_sync once the game echoed the call. A loaded save is a
 * new session, so every unit is sent again and the game reconciles its own
 * co-save. Both calls are idempotent on the game's side. The capture is read
 * in one short transaction; the game is called with no transaction open, and
 * a receipt is written only while the same playthrough, control revision and
 * load session are still current.
 */
declare(strict_types=1);

namespace Chim\Managers\QuestEngine;

use Chim\Core\DbManager\Dao\PlaythroughDAO;
use Chim\Core\DbManager\Dao\QuestAuthoringDAO;
use Chim\Managers\GameRpc\GameRpcClient;
use Chim\Managers\QuestAuthoring\QuestAssetCatalog;
use Chim\Managers\QuestAuthoring\QuestDefinition;
use Closure;

final class QuestAssetSync
{
    public const SYNC = 'ai_quest.assets.sync';
    public const RETAIN = 'ai_quest.assets.retain';
    public const RETAIN_UNIT = 'retain';

    // The game's own limit for one call.
    public const GAME_TIMEOUT_MS = 3000;

    private const CONFIG_FILE = __DIR__ . '/../../config/config.inc.php';

    /**
     * Creates the service; $call sends one game call (method, params, game time limit in ms) and tests replace it.
     *
     * @param Closure(string, array<string, mixed>, int): array<string, mixed> $call
     */
    public function __construct(private readonly Closure $call)
    {
    }

    /**
     * Creates the service that calls the game through notify-server.
     */
    public static function createDefault(): self
    {
        return new self(static fn (string $method, array $params, int $timeoutMs): array =>
            GameRpcClient::fromConfig(require self::CONFIG_FILE)->call($method, $params, $timeoutMs));
    }

    /**
     * Captures the active playthrough, its load session and every unit not yet acknowledged in that session.
     *
     * Returns null when there is no active playthrough or no recorded load session.
     *
     * @return array{captured: array<string, mixed>, units: array<string, array{method: string, params: array<string, mixed>, signature: string}>}|null
     */
    public static function plan(): ?array
    {
        $captured = PlaythroughDAO::captureWorkerControl(static fn (array $control): ?array => $control['playthrough_id'] === null ? null : [
            'session_id' => PlaythroughDAO::findCompanionCommentSession($control['playthrough_id']),
            'quests' => QuestAuthoringDAO::listActivations($control['playthrough_id']),
            'signatures' => QuestAuthoringDAO::findAssetSyncSignatures($control['playthrough_id']),
        ]);
        $playthrough = $captured['playthrough_id'];
        $session = $captured['input']['session_id'] ?? null;
        if ($playthrough === null || $session === null) {
            return null;
        }
        // withCurrentWorkerCapture() then also requires this load session to be the current one.
        $captured['session_id'] = $session;
        $signatures = $captured['input']['signatures'];
        $quests = $captured['input']['quests'];

        $units = [];
        foreach ($quests ?? [] as $quest) {
            $definition = $quest['definition'];
            if ($definition === null || !QuestDefinition::hasAssets($definition)) {
                continue;
            }
            $units[$quest['quest_id']] = self::unit(self::SYNC, [
                'playthrough_id' => $playthrough,
                'session_id' => $session,
                'quest_id' => $quest['quest_id'],
                'revision' => $quest['revision'],
                'step_count' => count($definition['steps']),
                'assets' => self::wireAssets($definition),
            ]);
        }
        // Clearing needs the whole list; it is sent only once assets were used in this playthrough.
        if ($quests !== null && ($units !== [] || $signatures !== [])) {
            $units = [self::RETAIN_UNIT => self::unit(self::RETAIN, [
                'playthrough_id' => $playthrough,
                'session_id' => $session,
                'quest_ids' => array_map(static fn (array $quest): string => $quest['quest_id'], $quests),
            ])] + $units;
        }

        $pending = array_filter($units, static fn (array $unit, string $key): bool => ($signatures[$key] ?? null) !== $unit['signature'], ARRAY_FILTER_USE_BOTH);

        return ['captured' => $captured, 'units' => $pending];
    }

    /**
     * Sends one unit and returns true when the game answered for exactly that scope.
     *
     * @param array{method: string, params: array<string, mixed>, signature: string} $unit
     * @throws \Chim\Managers\GameRpc\GameRpcException When the call fails or the game refuses it.
     */
    public function send(array $unit): bool
    {
        $result = ($this->call)($unit['method'], $unit['params'], self::GAME_TIMEOUT_MS);
        $scope = ['playthrough_id', 'session_id'];
        if ($unit['method'] === self::SYNC) {
            $scope[] = 'quest_id';
        }
        foreach ($scope as $key) {
            if (($result[$key] ?? null) !== $unit['params'][$key]) {
                return false;
            }
        }

        return true;
    }

    /**
     * Records an acknowledged unit while the capture is still current; false when a save, load or switch happened since.
     *
     * @param array<string, mixed> $captured
     */
    public static function record(array $captured, string $key, string $signature): bool
    {
        $current = PlaythroughDAO::withCurrentWorkerCapture(
            $captured,
            static fn () => QuestAuthoringDAO::recordAssetSync($captured['playthrough_id'], $key, $signature)
        );

        return $current['outcome'] === PlaythroughDAO::ACCEPTED;
    }

    /**
     * Turns a definition's assets into the wire list: step index, catalog FormID and the checked fields.
     *
     * @param array<string, mixed> $definition A normalized definition.
     * @return list<array<string, mixed>>
     */
    public static function wireAssets(array $definition): array
    {
        $wire = [];
        foreach ($definition['steps'] as $step => $stepDefinition) {
            foreach (QuestDefinition::assetsOf($stepDefinition) as $asset) {
                $entry = ['id' => $asset['id'], 'kind' => $asset['kind'], 'step' => $step, 'plugin' => QuestAssetCatalog::PLUGIN];
                if ($asset['kind'] === QuestDefinition::ASSET_NPC) {
                    $entry += ['form_id' => QuestAssetCatalog::npcFormId($asset['template']), 'name' => $asset['name']];
                } elseif ($asset['kind'] === QuestDefinition::ASSET_ITEM) {
                    $entry += ['form_id' => QuestAssetCatalog::itemFormId($asset['item']), 'count' => $asset['count'],
                        'delivery' => $asset['delivery'], 'name' => $asset['name'] ?? ''];
                } else {
                    $entry += ['form_id' => QuestAssetCatalog::LETTER_FORM_ID, 'title' => $asset['title'], 'text' => $asset['text'],
                        'delivery' => $asset['delivery']];
                }
                $wire[] = $entry;
            }
        }

        return $wire;
    }

    /**
     * Builds one unit with the signature of its params.
     *
     * @param array<string, mixed> $params
     * @return array{method: string, params: array<string, mixed>, signature: string}
     */
    private static function unit(string $method, array $params): array
    {
        $encoded = json_encode([$method, $params], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return ['method' => $method, 'params' => $params, 'signature' => sha1($encoded)];
    }
}
