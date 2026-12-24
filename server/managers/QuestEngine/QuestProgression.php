<?php

/**
 * Lets one confirmed dialogue line move at most one active AI quest one step forward.
 *
 * Off unless the Quest Engine, its dialogue intent switch and AI progression
 * are all on and the quest, global decision or Small background model is available.
 * An explicit 0 on the quest setting is off.
 * With player-only advancement on (the default) only player lines count.
 *
 * prepare() captures the timeline (control revision, active playthrough and
 * its load session) together with the quest settings, read fresh, before
 * anything is evaluated. evaluate() then reads, through the authoring
 * bridge, every quest the creation side activated for the line's NPC (at
 * most 32), asks the game for all of their exact progress in one batch,
 * skips the line when the game already consumed it or a later event, keeps
 * only quests whose current step's trigger names that NPC, and asks the
 * capture's resolved connector one closed choice over all of them (with
 * "none"). Only a model answer is used, once per event, and the game is
 * asked to apply it as one compare-and-advance.
 *
 * The capture and the settings are checked again, in one short transaction
 * each, before the definitions are read, before the model, before the
 * advance and before its one retry: a save, load or switch, any quest switch
 * turned off or another Quest Engine connector ends the evaluation. No
 * provider or game call runs under a database lock. Nothing is written to
 * the database and no native Skyrim quest or journal is touched.
 */
declare(strict_types=1);

namespace Chim\Managers\QuestEngine;

use Chim\Core\Entities\System\ConfigSetting;
use Chim\Core\Entities\System\Playthrough;
use Chim\Core\Entities\System\QuestAuthoring;
use Chim\Lib\Logger;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\DecisionManager\ChoiceQuestion;
use Chim\Managers\DecisionManager\ChoiceResult;
use Chim\Managers\DecisionManager\TypedChoice;
use Chim\Managers\PromptManager\PromptWording;
use Closure;
use Throwable;

final class QuestProgression
{
    public const PURPOSE = 'quest.progress';

    // Why an evaluation ended without asking the game to advance; the advance outcomes are QuestProgressRpc's.
    public const OFF = 'off';
    public const ALREADY_EVALUATED = 'already_evaluated';
    public const STALE_LOAD = 'stale_load';
    // A quest switch was turned off, or the Quest Engine connector changed, since the capture.
    public const SETTINGS_CHANGED = 'settings_changed';
    public const DEFINITIONS_UNAVAILABLE = 'definitions_unavailable';
    public const PROGRESS_UNAVAILABLE = 'progress_unavailable';
    // The game's last consumed event is this one, or a later one, so this line moves nothing.
    public const EVENT_ALREADY_APPLIED = 'event_already_applied';
    public const EVENT_SUPERSEDED = 'event_superseded';
    public const NO_CANDIDATE = 'no_candidate';
    public const ABSTAINED = 'abstained';

    // The whole evaluation, game reads, model and advance included, ends within this time.
    private const BUDGET_NS = 12_000_000_000;
    // Every active definition one NPC can have is read in one batch and can be one option.
    private const MAX_DEFINITIONS = QuestProgressRpc::MAX_READ_QUESTS;
    private const MAX_OPTIONS = ChoiceQuestion::EXTENDED_MAX_OPTIONS;
    private const CHOICE_TIMEOUT_MS = 4000;
    private const CONFIDENCE_FLOOR = 0.5;
    private const MAX_TITLE_BYTES = 512;
    private const MAX_STEP_TEXT_BYTES = 2000;
    // An option names its quest by a title of at most this many characters, then the condition, in one bounded line.
    private const MAX_OPTION_TITLE_CHARS = 80;
    private const MAX_DESCRIPTION_CHARS = 300;
    private const UUID = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';
    private const STEP_ID = '/\A[a-z0-9][a-z0-9_-]{0,63}\z/';
    private const SETTING_KEYS = ['engine', 'dialogue_intent', 'ai_progression', 'player_only', 'connector_id', 'small_id'];

    /** @var array<int, true> Events this instance already evaluated; a model answer is used once per event. */
    private array $evaluated = [];

    /**
     * Creates the service; tests pass their own settings, definitions, game calls, timeline checks and model.
     *
     * @param Closure(): mixed $settings Reads the quest settings fresh (settingsFrom()), for the cheap allows() gate.
     * @param Closure(string, int): mixed $definitions The active quest revisions of a playthrough that name an NPC.
     * @param Closure(QuestEvidence): mixed $capture Captures the timeline when the line's playthrough and load are
     *        current, with the settings read in the same check: {timeline: array, settings: array}, or null.
     * @param Closure(array, QuestEvidence): mixed $recheck Returns the settings read fresh in a check that the
     *        timeline capture still holds, or null when it does not.
     * @param Closure(ChoiceQuestion, int): ChoiceResult $ask Asks the Quest Engine model of the given connector.
     */
    public function __construct(
        private readonly Closure $settings,
        private readonly Closure $definitions,
        private readonly QuestProgressRpc $progress,
        private readonly Closure $capture,
        private readonly Closure $recheck,
        private readonly Closure $ask,
    ) {
    }

    /**
     * Creates the service on the stored quest settings, the authoring bridge, the game and the Quest Engine connector.
     */
    public static function createDefault(): self
    {
        return new self(
            static fn (): array => self::settingsFrom(new ConfigManager()),
            static fn (string $playthroughId, int $characterId): array => QuestAuthoring::listActiveDefinitions($playthroughId, $characterId),
            QuestProgressRpc::createDefault(),
            self::captureTimeline(...),
            self::recheckTimeline(...),
            self::askConnector(...),
        );
    }

    /**
     * Reads the quest switches and the connector the model may use, in one fresh read of the settings table.
     *
     * No stored quest connector inherits a decision connector. An explicit 0 is off, including when
     * Decisions has a connector. A stored chat ID is not a connector and is not rewritten. $config keeps
     * the call shape used by prepare(); the table read is what separates a missing row from a stored 0.
     *
     * @return array{engine: bool, dialogue_intent: bool, ai_progression: bool, player_only: bool, connector_id: int, small_id: ?int}
     */
    public static function settingsFrom(ConfigManager $config): array
    {
        $stored = ConfigSetting::readValues([
            ConfigManager::QUEST_ENGINE_ENABLED,
            ConfigManager::QUEST_DIALOGUE_INTENT_ENABLED,
            ConfigManager::QUEST_AI_PROGRESSION_ENABLED,
            ConfigManager::QUEST_PLAYER_ONLY_ADVANCEMENT,
            ConfigManager::QUEST_ENGINE_CONNECTOR_ID,
            ConfigManager::LLM_DECISIONS,
            ConfigManager::LLM_BACKGROUND_SMALL,
            ConfigManager::SINGLE_MODEL_MODE,
            ConfigManager::DECISIONS_ENABLED,
        ]);
        $value = static fn (string $key): mixed => array_key_exists($key, $stored) ? $stored[$key] : null;
        $connector = ConfigManager::decisionFromSettings($stored, ConfigManager::QUEST_ENGINE_CONNECTOR_ID) ?? 0;

        return [
            'engine' => $value(ConfigManager::QUEST_ENGINE_ENABLED) === true,
            'dialogue_intent' => $value(ConfigManager::QUEST_DIALOGUE_INTENT_ENABLED) === true,
            'ai_progression' => $value(ConfigManager::QUEST_AI_PROGRESSION_ENABLED) === true,
            // Anything but an explicit off keeps the safer player-only rule.
            'player_only' => $value(ConfigManager::QUEST_PLAYER_ONLY_ADVANCEMENT) !== false,
            'connector_id' => $connector,
            'small_id' => ConfigManager::smallModelId($stored),
        ];
    }

    /**
     * Tells whether a line from this origin may move a quest under the settings stored now; a cheap gate before any work.
     */
    public function allows(bool $fromPlayer): bool
    {
        try {
            return self::settingsAllow(($this->settings)(), $fromPlayer);
        } catch (Throwable $exception) {
            \Chim\Lib\SoftFailure::log('QuestProgression', 'Reading quest progression settings', $exception);
            return false;
        }
    }

    /**
     * Captures the timeline the line belongs to and the settings, before any evaluation; null when the line cannot count.
     *
     * @return array{timeline: array<string, mixed>, settings: array<string, mixed>}|null
     */
    public function prepare(QuestEvidence $evidence): ?array
    {
        try {
            $captured = ($this->capture)($evidence);
        } catch (Throwable $exception) {
            \Chim\Lib\SoftFailure::log('QuestProgression', 'Capturing quest evidence', $exception);
            return null;
        }

        return self::isCapture($captured) && self::settingsAllow($captured['settings'], $evidence->fromPlayer) ? $captured : null;
    }

    /**
     * Evaluates the line against the NPC's active quests and returns what happened, for the log and tests.
     *
     * @param array<string, mixed> $captured What prepare() returned.
     */
    public function evaluate(QuestEvidence $evidence, array $captured): string
    {
        if (!self::isCapture($captured) || !self::settingsAllow($captured['settings'], $evidence->fromPlayer)) {
            return self::OFF;
        }
        if (isset($this->evaluated[$evidence->eventId])) {
            return self::ALREADY_EVALUATED;
        }
        $this->evaluated[$evidence->eventId] = true;
        $deadline = hrtime(true) + self::BUDGET_NS;
        $stop = $this->check($captured, $evidence);
        if ($stop !== null) {
            return $stop;
        }

        try {
            $entries = ($this->definitions)($evidence->playthroughId, $evidence->characterId);
        } catch (Throwable $exception) {
            \Chim\Lib\SoftFailure::log('QuestProgression', 'Reading quest definitions', $exception);
            return self::DEFINITIONS_UNAVAILABLE;
        }
        if (!is_array($entries)) {
            return self::DEFINITIONS_UNAVAILABLE;
        }
        $quests = self::quests($entries, $evidence->characterId);
        if ($quests === []) {
            return self::NO_CANDIDATE;
        }
        $candidates = $this->candidates($quests, $evidence, $deadline);
        if (is_string($candidates)) {
            return $candidates;
        }
        if ($candidates === []) {
            return self::NO_CANDIDATE;
        }

        // A busy model is not a vote for "none". Keep the same evidence and deadline across waits.
        do {
            $stop = $this->check($captured, $evidence);
            if ($stop !== null) {
                return $stop;
            }
            $result = $this->choose($evidence, $candidates, $captured['settings']['connector_id'], $deadline);
            if ($result?->reason !== ChoiceResult::REASON_BUSY) {
                break;
            }
            if ($deadline - hrtime(true) <= 100_000_000) {
                return self::ABSTAINED;
            }
            usleep(100_000);
        } while (hrtime(true) < $deadline);
        if (!$result?->isFromModel() || $result->chosen === ChoiceQuestion::NONE || !isset($candidates[$result->chosen])) {
            return self::ABSTAINED;
        }
        $chosen = $result->chosen;

        $stop = $this->check($captured, $evidence);
        if ($stop !== null) {
            return $stop;
        }
        $candidate = $candidates[$chosen];
        $eventId = $evidence->eventIdString();
        $result = $this->progress->advance(
            $candidate['scope'],
            $candidate['expected_step'],
            QuestProgressRpc::actionId($eventId, $candidate['scope']['quest_id'], $candidate['scope']['revision']),
            $eventId,
            $candidate['step_count'],
            $deadline,
            fn (): bool => $this->check($captured, $evidence) === null
        );
        Logger::log(Logger::INFO, 'QuestEngine', sprintf(
            'Request %s: quest %s revision %d step %d advance %s%s',
            $evidence->requestId,
            $candidate['scope']['quest_id'],
            $candidate['scope']['revision'],
            $candidate['expected_step'],
            $result['outcome'],
            $result['retried'] ? ' after one retry' : ''
        ));

        return $result['outcome'];
    }

    /**
     * Reads every quest's progress in one batch and returns those whose current step this line may complete, or why none may.
     *
     * The game's last consumed event is the load's checkpoint: when it is this
     * line's event the line already moved a quest, and when it is a later one
     * this older line comes too late; either way it moves nothing.
     *
     * @param array<string, array{quest_id: string, revision: int, title: string,
     *     steps: list<array{objective: string, trigger: array{character_id: int, intent: string}}>}> $quests By quest ID.
     * @return array<string, array{scope: array<string, mixed>, expected_step: int, step_count: int, title: string, intent: string}>|string
     */
    private function candidates(array $quests, QuestEvidence $evidence, int $deadline): array|string
    {
        $read = $this->progress->readBatch($evidence->playthroughId, $evidence->sessionId, array_values(array_map(
            static fn (array $quest): array => ['quest_id' => $quest['quest_id'], 'revision' => $quest['revision'], 'step_count' => count($quest['steps'])],
            $quests
        )), $deadline);
        if ($read === null) {
            return self::PROGRESS_UNAVAILABLE;
        }
        $order = QuestProgressRpc::compareEventIds($read['last_consumed_event_id'], $evidence->eventIdString());
        if ($order === 0) {
            return self::EVENT_ALREADY_APPLIED;
        }
        if ($order > 0) {
            return self::EVENT_SUPERSEDED;
        }
        $candidates = [];
        foreach ($quests as $questId => $quest) {
            $progress = $read['quests'][$questId];
            $step = $quest['steps'][$progress['current_step']] ?? null;
            if ($step === null || $step['trigger']['character_id'] !== $evidence->characterId) {
                continue;
            }
            $candidates[$questId] = [
                'scope' => [
                    'playthrough_id' => $evidence->playthroughId,
                    'session_id' => $evidence->sessionId,
                    'quest_id' => $questId,
                    'revision' => $quest['revision'],
                ],
                'expected_step' => $progress['current_step'],
                'step_count' => count($quest['steps']),
                'title' => $quest['title'],
                'intent' => $step['trigger']['intent'],
            ];
        }

        return $candidates;
    }

    /**
     * Keep the reason for a missing choice so a busy queue can be distinguished from an abstention.
     *
     * Each option is one bounded line naming its quest and the condition of
     * its current step, so nothing is repeated in the context, which holds
     * only the line.
     *
     * @param array<string, array{title: string, intent: string}> $candidates
     */
    private function choose(QuestEvidence $evidence, array $candidates, int $connectorId, int $deadline): ?ChoiceResult
    {
        $remainingMs = intdiv($deadline - hrtime(true), 1_000_000);
        if ($remainingMs < ChoiceQuestion::MIN_TIMEOUT_MS) {
            return null;
        }
        $options = [];
        foreach ($candidates as $questId => $candidate) {
            $options[] = ['id' => $questId, 'description' => self::optionLine($candidate['title'], $candidate['intent'])];
        }
        try {
            $result = ($this->ask)(new ChoiceQuestion(
                purpose: self::PURPOSE,
                instruction: PromptWording::resolve('quest_progression', PromptWording::QUEST_PROGRESSION) . ' '
                    . 'Each option names a quest and what completes its current step. Choose none unless the line clearly does it.',
                context: ['line' => ['speaker' => $evidence->fromPlayer ? 'player' : 'npc', 'text' => $evidence->text]],
                options: $options,
                fallback: ChoiceQuestion::NONE,
                allowNone: true,
                timeoutMs: min(self::CHOICE_TIMEOUT_MS, $remainingMs),
                confidenceFloor: self::CONFIDENCE_FLOOR,
                cancelWhen: static fn (): bool => hrtime(true) >= $deadline,
                meta: ['request_id' => $evidence->requestId],
                maxOptions: self::MAX_OPTIONS,
                noneDescription: 'No listed quest step is completed by this line: it only promises, asks, refuses, mentions or partly progresses it.',
            ), $connectorId);
        } catch (Throwable $exception) {
            \Chim\Lib\SoftFailure::log('QuestProgression', 'Asking which quest step was reached', $exception);
            return null;
        }
        return $result instanceof ChoiceResult ? $result : null;
    }

    /**
     * Checks the capture and the settings again; null when both still hold, otherwise why the evaluation ends.
     *
     * Both the primary and Small must still match the route captured with this line.
     *
     * @param array{timeline: array<string, mixed>, settings: array<string, mixed>} $captured
     */
    private function check(array $captured, QuestEvidence $evidence): ?string
    {
        try {
            $settings = ($this->recheck)($captured['timeline'], $evidence);
        } catch (Throwable $exception) {
            \Chim\Lib\SoftFailure::log('QuestProgression', 'Rechecking quest settings', $exception);
            return self::STALE_LOAD;
        }
        if (!is_array($settings)) {
            return self::STALE_LOAD;
        }

        return self::settingsAllow($settings, $evidence->fromPlayer)
            && $settings['connector_id'] === $captured['settings']['connector_id']
            && $settings['small_id'] === $captured['settings']['small_id']
            ? null : self::SETTINGS_CHANGED;
    }

    /**
     * Tells whether these settings let a line from this origin move a quest; anything malformed does not.
     */
    private static function settingsAllow(mixed $settings, bool $fromPlayer): bool
    {
        if (!is_array($settings) || count($settings) !== count(self::SETTING_KEYS)
            || array_diff(self::SETTING_KEYS, array_keys($settings)) !== [] || !is_int($settings['connector_id'])
            || ($settings['small_id'] !== null && !is_int($settings['small_id']))
        ) {
            return false;
        }

        return $settings['engine'] === true && $settings['dialogue_intent'] === true && $settings['ai_progression'] === true
            && $settings['connector_id'] > 0 && ($fromPlayer || $settings['player_only'] === false);
    }

    /**
     * Tells whether the value is a capture prepare() can have returned.
     */
    private static function isCapture(mixed $captured): bool
    {
        return is_array($captured) && array_keys($captured) === ['timeline', 'settings'] && is_array($captured['timeline']);
    }

    /**
     * Returns the checked active definitions naming the NPC, by quest ID, in the bridge's order; at most 32.
     *
     * @param array<mixed> $entries
     * @return array<string, array{quest_id: string, revision: int, title: string,
     *     steps: list<array{objective: string, trigger: array{character_id: int, intent: string}}>}>
     */
    private static function quests(array $entries, int $characterId): array
    {
        $quests = [];
        foreach (array_slice(array_values($entries), 0, self::MAX_DEFINITIONS) as $entry) {
            $quest = self::quest($entry, $characterId);
            // One revision per quest: a quest listed again is not read twice.
            if ($quest !== null && !isset($quests[$quest['quest_id']])) {
                $quests[$quest['quest_id']] = $quest;
            }
        }

        return $quests;
    }

    /**
     * Returns one active definition entry, checked, when one of its steps names the NPC; null otherwise.
     *
     * Only definition version 1 is understood: ordered steps, each with one
     * dialogue intent trigger naming a registered NPC, at most 32 of them.
     *
     * @return array{quest_id: string, revision: int, title: string,
     *     steps: list<array{objective: string, trigger: array{character_id: int, intent: string}}>}|null
     */
    private static function quest(mixed $entry, int $characterId): ?array
    {
        $definition = is_array($entry) ? ($entry['definition'] ?? null) : null;
        if (!is_array($definition) || !is_string($entry['quest_id'] ?? null) || preg_match(self::UUID, $entry['quest_id']) !== 1
            || !is_int($entry['revision'] ?? null) || $entry['revision'] < 1
            || ($definition['version'] ?? null) !== 1 || !self::isText($definition['title'] ?? null, self::MAX_TITLE_BYTES)
            || !is_array($definition['steps'] ?? null) || !array_is_list($definition['steps'])
            || $definition['steps'] === [] || count($definition['steps']) > QuestProgressRpc::MAX_STEPS
        ) {
            return null;
        }
        $steps = [];
        $ids = [];
        $namesNpc = false;
        foreach ($definition['steps'] as $step) {
            $trigger = is_array($step) ? ($step['trigger'] ?? null) : null;
            if (!is_array($trigger) || !is_string($step['id'] ?? null) || preg_match(self::STEP_ID, $step['id']) !== 1
                || isset($ids[$step['id']]) || !self::isText($step['objective'] ?? null, self::MAX_STEP_TEXT_BYTES)
                || ($trigger['type'] ?? null) !== 'dialogue_intent'
                || !is_int($trigger['character_id'] ?? null) || $trigger['character_id'] < 1
                || !self::isText($trigger['intent'] ?? null, self::MAX_STEP_TEXT_BYTES)
            ) {
                return null;
            }
            $ids[$step['id']] = true;
            $namesNpc = $namesNpc || $trigger['character_id'] === $characterId;
            $steps[] = [
                'objective' => $step['objective'],
                'trigger' => ['character_id' => $trigger['character_id'], 'intent' => $trigger['intent']],
            ];
        }

        return $namesNpc
            ? ['quest_id' => $entry['quest_id'], 'revision' => $entry['revision'], 'title' => $definition['title'], 'steps' => $steps]
            : null;
    }

    /**
     * Tells whether the value is non-blank valid UTF-8 text of at most $maxBytes.
     */
    private static function isText(mixed $value, int $maxBytes): bool
    {
        return is_string($value) && trim($value) !== '' && strlen($value) <= $maxBytes && mb_check_encoding($value, 'UTF-8');
    }

    /**
     * Returns the option line of one quest: its title, then the condition of its current step, shortened to fit one option.
     */
    private static function optionLine(string $title, string $intent): string
    {
        $line = 'Quest "' . self::clip(self::oneLine($title), self::MAX_OPTION_TITLE_CHARS) . '": its current step is done when ' . self::oneLine($intent);

        return self::clip($line, self::MAX_DESCRIPTION_CHARS);
    }

    /**
     * Joins the text into one line with single spaces.
     */
    private static function oneLine(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * Shortens text to at most $maxChars characters, ending a shortened text with an ellipsis.
     */
    private static function clip(string $text, int $maxChars): string
    {
        return mb_strlen($text) <= $maxChars ? $text : rtrim(mb_substr($text, 0, $maxChars - 1)) . '…';
    }

    /**
     * Captures the control revision while the line's playthrough is active and its load session is the current one,
     * with the quest settings read in the same short transaction.
     *
     * @return array{timeline: array<string, mixed>, settings: array<string, mixed>}|null
     */
    private static function captureTimeline(QuestEvidence $evidence): ?array
    {
        $captured = Playthrough::captureWorkerControl(static fn (array $control): ?array =>
            $control['playthrough_id'] === $evidence->playthroughId
            && Playthrough::companionCommentSessionMatches($evidence->playthroughId, $evidence->sessionId)
                ? self::settingsFrom(new ConfigManager()) : null);

        return is_array($captured['input'] ?? null) ? ['timeline' => $captured, 'settings' => $captured['input']] : null;
    }

    /**
     * Returns the quest settings, read fresh in one short transaction that also checks no save, load or switch happened
     * since the capture and the line's load session is still current; null otherwise.
     *
     * @param array<string, mixed> $timeline
     * @return array<string, mixed>|null
     */
    private static function recheckTimeline(array $timeline, QuestEvidence $evidence): ?array
    {
        $outcome = Playthrough::withCurrentWorkerCapture($timeline, static fn (): ?array =>
            Playthrough::companionCommentSessionMatches($evidence->playthroughId, $evidence->sessionId)
                ? self::settingsFrom(new ConfigManager()) : null);

        return $outcome['outcome'] === Playthrough::ACCEPTED && is_array($outcome['result'] ?? null) ? $outcome['result'] : null;
    }

    /**
     * Recheck Decisions when asking the captured Quest Engine connector.
     * The question keeps its own time limit and confidence floor.
     */
    private static function askConnector(ChoiceQuestion $question, int $connectorId): ChoiceResult
    {
        return TypedChoice::forDecisionConnector($connectorId)->choose($question);
    }
}
