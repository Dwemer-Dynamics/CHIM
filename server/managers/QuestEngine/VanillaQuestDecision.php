<?php

/**
 * Decides which offered vanilla or modded quest line, if any, a played exchange between the player and an NPC meant.
 *
 * The game lists the quest lines its own dialogue menu would offer the NPC
 * now (VanillaQuestDecisionRequest) and names the NPC reply it reported as
 * played. The exchange text is never taken from the request: the player line
 * and the NPC reply are read from the server's own confirmed context events
 * of that reply and its request. The model then gets the whole offered list,
 * so it can tell a line that sets a stage from a similar one that does not,
 * and makes one closed choice through the Quest Engine's decision connector, with
 * "none" allowed and a 0.6 confidence floor. The pick is refused when another
 * offered line has the same words and no distinct title can be confirmed, when the
 * hand-kept rules block it (VanillaQuestRules) or when it has neither a script
 * nor a follow-up choice. The rules run in the scope quest.vanilla.scope
 * names: by default only quests an allow rule names may run a line. A pick
 * below the live floor of 0.65 is not run, and live runs are capped per real
 * hour (quest.vanilla.max_runs_per_hour) from the runs the game reported as
 * dispatched (POST /api/v1/quests/vanilla-ran), so a cancelled or refused run
 * does not count. Otherwise,
 * in shadow mode (the default) the decision is only stored, and in live mode
 * the answer tells the game which info to run, the quest stage it expects, so
 * the game can refuse a stage that moved since, and whether the player is
 * asked first (quest.vanilla.confirm, by default ask). Shadow decisions go
 * through the same scope and floor, so the log shows what live would do.
 *
 * On unless quest.vanilla.enabled is stored off (it is on by default), and
 * only when the Quest Engine connector resolves to a decision connector; the other Quest Engine switches do not gate it.
 * One decision is stored per reply: a retry gets the stored one back and the
 * model is not asked again. The timeline (active playthrough and load session)
 * is checked before anything is read and again, in the same transaction, when
 * the decision is stored; no model call runs under a database lock. Nothing
 * here changes the game.
 */
declare(strict_types=1);

namespace Chim\Managers\QuestEngine;

use Chim\Core\Entities\System\ConfigSetting;
use Chim\Core\Entities\System\ContextEvent;
use Chim\Core\Entities\System\VanillaQuestDecisionLog;
use Chim\Lib\Logger;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\ContextManager\DialogueEventRecorder;
use Chim\Managers\DecisionManager\ChoiceQuestion;
use Chim\Managers\DecisionManager\ChoiceResult;
use Chim\Managers\DecisionManager\TypedChoice;
use Chim\Managers\ListenerManager\InlineNarrationReceipt;
use Chim\Managers\ReferenceResolver\RuntimeId;
use Closure;
use Throwable;

final class VanillaQuestDecision
{
    public const PURPOSE = 'quest.vanilla';

    public const OFF = 'off';
    public const NO_CANDIDATE = 'no_candidate';
    public const NONE = 'none';
    public const AMBIGUOUS = 'ambiguous';
    public const BLOCKED = 'blocked';
    public const NO_EFFECT = 'no_effect';
    public const SHADOW = 'shadow';
    public const RUN = 'run';

    public const CONFIDENCE_FLOOR = 0.6;
    // A line that changes the game needs a surer pick than the floor the model is asked with.
    public const LIVE_CONFIDENCE_FLOOR = 0.65;
    public const LOW_CONFIDENCE = 'low_confidence';
    public const RUN_CAP = 'run_cap';
    // Model failures a retry may get past; such an answer is never stored as the reply's decision.
    private const TRANSIENT_REASONS = [
        ChoiceResult::REASON_CALL_FAILED,
        ChoiceResult::REASON_TIMEOUT,
        ChoiceResult::REASON_INVALID_ANSWER,
        ChoiceResult::REASON_CANCELLED,
    ];
    private const CHOICE_TIMEOUT_MS = 4000;
    private const MAX_EXCHANGE_BYTES = 2000;
    private const MAX_DESCRIPTION_CHARS = 300;

    /**
     * Creates the service; tests pass their own settings, storage, records, rules and model.
     *
     * @param Closure(): array{enabled: bool, shadow: bool, connector_id: int} $settings
     * @param Closure(string, string, int): array $preflight VanillaQuestDecisionLog::preflight().
     * @param Closure(string, int, string): ?array{request_id: string, player: string, npc: string, speaker_rid: string} $exchange
     * @param Closure(): list<array<string, mixed>> $rules
     * @param Closure(ChoiceQuestion, int): ChoiceResult $ask
     * @param Closure(string, string, int, array): array $record VanillaQuestDecisionLog::record().
     * @param (Closure(string): int)|null $recentRuns Runs the game reported for the playthrough in the last hour; null counts none.
     */
    public function __construct(
        private readonly Closure $settings,
        private readonly Closure $preflight,
        private readonly Closure $exchange,
        private readonly Closure $rules,
        private readonly Closure $ask,
        private readonly Closure $record,
        private readonly ?Closure $recentRuns = null,
    ) {
    }

    /**
     * Creates the service on the stored settings, the decision log, the context events and the Quest Engine connector.
     */
    public static function createDefault(): self
    {
        return new self(
            self::settingsNow(...),
            VanillaQuestDecisionLog::preflight(...),
            self::confirmedExchange(...),
            VanillaQuestDecisionLog::rules(...),
            static fn (ChoiceQuestion $question, int $connectorId): ChoiceResult
                => TypedChoice::forDecisionConnector($connectorId)->choose($question),
            VanillaQuestDecisionLog::record(...),
            VanillaQuestDecisionLog::runsInLastHour(...),
        );
    }

    /**
     * Reads the vanilla switches and the Quest Engine connector, fresh.
     *
     * @return array{enabled: bool, shadow: bool, connector_id: int, scope: string, confirm: string, max_runs_per_hour: int}
     */
    public static function settingsNow(): array
    {
        $stored = ConfigSetting::readValues([ConfigManager::QUEST_VANILLA_ENABLED, ConfigManager::QUEST_VANILLA_SHADOW]);
        $config = new ConfigManager();

        return [
            'scope' => (string) $config->get(ConfigManager::QUEST_VANILLA_SCOPE),
            'confirm' => (string) $config->get(ConfigManager::QUEST_VANILLA_CONFIRM),
            'max_runs_per_hour' => (int) $config->get(ConfigManager::QUEST_VANILLA_MAX_RUNS_PER_HOUR),
            // On unless explicitly stored off; an absent row takes the definition's default (on).
            'enabled' => ($stored[ConfigManager::QUEST_VANILLA_ENABLED] ?? null) !== false,
            // Anything but an explicit off keeps the log-only default.
            'shadow' => ($stored[ConfigManager::QUEST_VANILLA_SHADOW] ?? null) !== false,
            'connector_id' => QuestProgression::settingsFrom(new ConfigManager())['connector_id'],
        ];
    }

    /**
     * Decides one request and returns the HTTP status and body to answer with.
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    public function decide(VanillaQuestDecisionRequest $request): array
    {
        $settings = ($this->settings)();
        if (($settings['enabled'] ?? false) !== true || !is_int($settings['connector_id'] ?? null) || $settings['connector_id'] < 1) {
            return self::answer(200, ['outcome' => self::OFF]);
        }
        $mode = ($settings['shadow'] ?? true) === false ? 'live' : 'shadow';

        $before = ($this->preflight)($request->playthroughId, $request->sessionId, $request->messageId);
        if (($before['outcome'] ?? null) !== VanillaQuestDecisionLog::ACCEPTED) {
            return self::answer(409, ['error' => self::timelineError($before['reason'] ?? null)]);
        }
        if (is_array($before['existing'] ?? null)) {
            // A decision stored under another load session belongs to that load, never to this one.
            if (($before['existing']['session_id'] ?? null) !== $request->sessionId) {
                return self::answer(409, ['error' => 'inactive_session']);
            }
            return self::answer(200, self::stored($before['existing'], true, $settings));
        }

        $exchange = ($this->exchange)($request->playthroughId, $request->messageId, $request->sessionId);
        if ($exchange === null) {
            return self::answer(409, ['error' => 'exchange_not_found']);
        }
        // The lines were listed for the NPC that spoke the recorded reply, or they are not evidence of anything.
        if ($exchange['speaker_rid'] !== $request->speaker['rid']) {
            return self::answer(409, ['error' => 'speaker_mismatch']);
        }

        $decision = $this->choose($request, $exchange, $settings, $mode);
        // A failed model call is not a decision: it is answered but not stored, so a retry asks again.
        if (in_array($decision['reason'], self::TRANSIENT_REASONS, true)) {
            Logger::log(Logger::ERROR, 'QuestEngine', sprintf(
                'Vanilla quest decision for message %d not stored: %s',
                $request->messageId,
                $decision['reason']
            ));

            return self::answer(200, ['outcome' => self::NONE, 'mode' => $mode, 'decision_id' => null, 'replayed' => false,
                'reason' => $decision['reason']]);
        }
        $stored = ($this->record)($request->playthroughId, $request->sessionId, $request->messageId, $decision);
        if (($stored['outcome'] ?? null) !== VanillaQuestDecisionLog::ACCEPTED || !is_array($stored['decision'] ?? null)) {
            return self::answer(409, ['error' => self::timelineError($stored['reason'] ?? null)]);
        }
        Logger::log(Logger::INFO, 'QuestEngine', sprintf(
            'Vanilla quest decision for message %d: %s (%s), %d options%s',
            $request->messageId,
            $decision['outcome'],
            $mode,
            $decision['options_count'],
            $decision['reason'] === null ? '' : ', reason ' . $decision['reason']
        ));

        return self::answer(200, self::stored($stored['decision'], ($stored['inserted'] ?? true) !== true, $settings));
    }

    /**
     * Runs the gates and the model, and returns the decision to store.
     *
     * @param array{request_id: string, player: string, npc: string, speaker_rid: string} $exchange
     * @param array<string, mixed> $settings settingsNow()
     * @return array{request_id: string, mode: string, outcome: string, reason: ?string, options_count: int,
     *     chosen_info: ?string, chosen_quest: ?string, probability: ?float, result: array<string, mixed>}
     */
    private function choose(VanillaQuestDecisionRequest $request, array $exchange, array $settings, string $mode): array
    {
        $connectorId = $settings['connector_id'];
        $options = $request->options;
        $decision = [
            'request_id' => $exchange['request_id'],
            'mode' => $mode,
            'outcome' => self::NONE,
            'reason' => null,
            'options_count' => count($options),
            'chosen_info' => null,
            'chosen_quest' => null,
            'probability' => null,
            'result' => [],
        ];
        // A dialogue link can lead to a later scripted choice. Both must pass the same rules.
        $scope = ($settings['scope'] ?? null) === VanillaQuestRules::SCOPE_ALL ? VanillaQuestRules::SCOPE_ALL : VanillaQuestRules::SCOPE_ALLOWLIST;
        $rules = new VanillaQuestRules(($this->rules)(), $scope);
        $actionable = array_filter($options, static fn (array $option): bool => in_array($option['fragment'], ['resolved', 'link'], true));
        if ($actionable === []) {
            return ['outcome' => self::NO_CANDIDATE] + $decision;
        }
        if (array_filter($actionable, static fn (array $option): bool => $rules->refusal($option) === null) === []) {
            return ['outcome' => self::NO_CANDIDATE, 'reason' => 'all_blocked'] + $decision;
        }

        $choiceOptions = [];
        foreach ($options as $index => $option) {
            $choiceOptions[] = ['id' => 'o' . ($index + 1), 'description' => self::describe($option)];
        }
        try {
            $result = ($this->ask)(new ChoiceQuestion(
                purpose: self::PURPOSE,
                instruction: 'The player spoke to an NPC in Skyrim and the NPC replied. Each option is a line the game\'s '
                    . 'dialogue menu offers the player for this NPC right now. Choose the option the player\'s words clearly '
                    . 'mean, taking the reply into account. Choose none for small talk, a different request, or when unsure.',
                context: [
                    'npc' => $request->speaker['name'],
                    'player_said' => $exchange['player'],
                    'npc_replied' => $exchange['npc'],
                ],
                options: $choiceOptions,
                fallback: ChoiceQuestion::NONE,
                allowNone: true,
                timeoutMs: self::CHOICE_TIMEOUT_MS,
                confidenceFloor: self::CONFIDENCE_FLOOR,
                meta: ['request_id' => $exchange['request_id']],
                maxOptions: ChoiceQuestion::EXTENDED_MAX_OPTIONS,
                noneDescription: 'The player\'s words do not clearly mean any listed menu line: small talk, a different request, or unsure.',
            ), $connectorId);
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'QuestEngine', 'Vanilla quest decision could not ask the model: ' . $exception::class);

            return ['reason' => ChoiceResult::REASON_CALL_FAILED] + $decision;
        }

        if (!$result instanceof ChoiceResult || $result->source !== ChoiceResult::SOURCE_MODEL || $result->chosen === ChoiceQuestion::NONE) {
            $reason = $result instanceof ChoiceResult ? ($result->reason ?? 'model_none') : ChoiceResult::REASON_INVALID_ANSWER;

            return ['reason' => $reason] + $decision;
        }
        $index = (int) substr($result->chosen, 1) - 1;
        $option = $options[$index] ?? null;
        if ($option === null) {
            return ['reason' => ChoiceResult::REASON_INVALID_ANSWER] + $decision;
        }
        $picked = [
            'chosen_info' => VanillaQuestDecisionRequest::formKey($option['info']),
            'chosen_quest' => VanillaQuestDecisionRequest::formKey($option['quest']),
            'probability' => $result->probabilityOf($result->chosen),
        ] + $decision;

        if (self::isAmbiguous($options, $index, ($settings['confirm'] ?? 'ask') === 'ask')) {
            return ['outcome' => self::AMBIGUOUS, 'reason' => 'duplicate_prompt'] + $picked;
        }
        $refusal = $rules->refusal($option);
        if ($refusal !== null) {
            return ['outcome' => self::BLOCKED, 'reason' => $refusal] + $picked;
        }
        if (!isset($actionable[$index])) {
            return ['outcome' => self::NO_EFFECT, 'reason' => 'fragment_' . $option['fragment']] + $picked;
        }
        if (!is_float($picked['probability']) || $picked['probability'] < self::LIVE_CONFIDENCE_FLOOR) {
            return ['reason' => self::LOW_CONFIDENCE] + $picked;
        }
        if ($mode === 'live') {
            $cap = (int) ($settings['max_runs_per_hour'] ?? 0);
            $runs = $this->recentRuns === null ? 0 : ($this->recentRuns)($request->playthroughId);
            if ($runs >= $cap) {
                return ['outcome' => self::BLOCKED, 'reason' => self::RUN_CAP] + $picked;
            }
        }

        $result = [
            'info' => $option['info'],
            'topic' => $option['topic'],
            'quest' => [
                'plugin' => $option['quest']['plugin'],
                'form_id' => $option['quest']['form_id'],
                'editor_id' => $option['quest']['editor_id'],
            ],
            // The game refuses to run the line when the quest's stage is no longer this one.
            'expected_stage' => $option['quest']['stage'],
            'sets_stages' => $option['sets_stages'],
            'action_id' => self::actionId($request->playthroughId, $request->messageId, $picked['chosen_info']),
        ];

        return ['outcome' => $mode === 'live' ? self::RUN : self::SHADOW, 'result' => $result] + $picked;
    }

    /**
     * Identical prompts may only be offered for confirmation under a unique, nonempty quest title.
     *
     * @param list<array<string, mixed>> $options
     */
    private static function isAmbiguous(array $options, int $chosen, bool $ask): bool
    {
        $words = self::normalizedWords($options[$chosen]['prompt']);
        $title = self::normalizedWords($options[$chosen]['quest']['name']);
        foreach ($options as $index => $option) {
            if ($index !== $chosen && self::normalizedWords($option['prompt']) === $words
                && (!$ask || $title === '' || self::normalizedWords($option['quest']['name']) === $title)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns a line's words in lowercase, without punctuation, joined by single spaces.
     */
    private static function normalizedWords(string $text): string
    {
        $letters = (string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($text));

        return trim((string) preg_replace('/\s+/u', ' ', $letters));
    }

    /**
     * Describes one option for the model: the line the player would say and how the NPC answers it, in one bounded line.
     *
     * @param array<string, mixed> $option
     */
    private static function describe(array $option): string
    {
        $line = 'Player: "' . self::oneLine($option['prompt']) . '"';
        if (isset($option['response'])) {
            $line .= ' NPC answers: "' . self::oneLine($option['response']) . '"';
        }
        if ($option['quest']['name'] !== '') {
            $line .= ' (quest: ' . self::oneLine($option['quest']['name']) . ')';
        }

        return mb_strlen($line) <= self::MAX_DESCRIPTION_CHARS
            ? $line
            : rtrim(mb_substr($line, 0, self::MAX_DESCRIPTION_CHARS - 1)) . '…';
    }

    /**
     * Joins the text into one line with single spaces.
     */
    private static function oneLine(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * Returns the action ID of one reply running one info: the same UUID every time, so a retried run is recognised.
     */
    public static function actionId(string $playthroughId, int $messageId, string $infoKey): string
    {
        $hash = sha1("chim.vanilla_quest.run\n{$playthroughId}\n{$messageId}\n" . strtolower($infoKey));
        // Shaped as a name-based (version 5, RFC 4122 variant) UUID.
        $hash[12] = '5';
        $hash[16] = dechex(8 | (hexdec($hash[16]) & 3));

        return substr($hash, 0, 8) . '-' . substr($hash, 8, 4) . '-' . substr($hash, 12, 4) . '-'
            . substr($hash, 16, 4) . '-' . substr($hash, 20, 12);
    }

    /**
     * Returns the player line and the NPC reply of a played reply from the server's own confirmed context events, or null.
     *
     * The reply is the newest dialogue line recorded for the queued message, played and confirmed, said to the player;
     * the player line is the first event of its request, the confirmed player input. Text over 2000 bytes is not used.
     * The reply must have been played in $sessionId (its playback_session_id), so a reply of an earlier load
     * is not evidence for this one. The reply's speaker is returned as its canonical runtime ID.
     *
     * @return array{request_id: string, player: string, npc: string, speaker_rid: string}|null
     */
    public static function confirmedExchange(string $playthroughId, int $messageId, string $sessionId): ?array
    {
        $reply = ContextEvent::findDialogueByMessageId($messageId);
        if ($reply === null) {
            return null;
        }
        $meta = $reply->getContextMetadata();
        $payload = $reply->getPayload();
        $requestId = $reply->getRequestId();
        $proof = $meta['inline_narration_proof'] ?? null;
        // A multipart line counts by the NPC's own words, never by a stage direction.
        $npcText = is_array($proof) ? InlineNarrationReceipt::npcSpeechText($proof) : ($payload['text'] ?? null);
        if ($reply->getPlaythroughId() !== $playthroughId || $reply->getEventType() !== 'dialogue'
            || $reply->getDialogueStatus() !== 'spoken' || ($meta['reason'] ?? null) !== 'played'
            || ($meta['speech_confirmation'] ?? null) !== 'confirmed' || ($meta['message_id'] ?? null) !== $messageId
            || ($meta['playback_session_id'] ?? null) !== $sessionId
            || array_key_exists('source', $payload) || !is_string($requestId) || $requestId === ''
            || !self::isExchangeText($npcText) || !self::partyIsPlayer($reply->getCharactersPresent(), 'listener')
        ) {
            return null;
        }
        $speakers = array_values(array_filter(
            $reply->getCharactersPresent(),
            static fn (mixed $party): bool => is_array($party) && ($party['role'] ?? null) === 'speaker'
        ));
        $speakerRid = count($speakers) === 1 ? RuntimeId::tryParse($speakers[0]['rid'] ?? null) : null;
        if ($speakerRid === null || $speakerRid->value === RuntimeId::PLAYER) {
            return null;
        }

        $asked = ContextEvent::findFirstByRequestId($playthroughId, $requestId);
        if ($asked === null) {
            return null;
        }
        $askedMeta = $asked->getContextMetadata();
        $askedPayload = $asked->getPayload();
        $playerText = $askedPayload['text'] ?? null;
        if ($asked->getEventType() !== 'dialogue' || $asked->getDialogueStatus() !== 'spoken'
            || ($askedMeta['reason'] ?? null) !== DialogueEventRecorder::PLAYER_INPUT
            || ($askedMeta['speech_confirmation'] ?? null) !== 'confirmed'
            || array_key_exists('source', $askedPayload) || !self::isExchangeText($playerText)
            || !self::partyIsPlayer($asked->getCharactersPresent(), 'speaker')
        ) {
            return null;
        }

        return ['request_id' => $requestId, 'player' => $playerText, 'npc' => $npcText, 'speaker_rid' => $speakerRid->value];
    }

    /**
     * Tells whether exactly one party holds the role and it is the player.
     *
     * @param array<mixed> $parties
     */
    private static function partyIsPlayer(array $parties, string $role): bool
    {
        $holders = array_values(array_filter(
            $parties,
            static fn (mixed $party): bool => is_array($party) && ($party['role'] ?? null) === $role
        ));

        return count($holders) === 1 && ($holders[0]['player'] ?? null) === true && !isset($holders[0]['character_id']);
    }

    /**
     * Tells whether the value is non-blank text short enough to weigh.
     */
    private static function isExchangeText(mixed $value): bool
    {
        return is_string($value) && trim($value) !== '' && strlen($value) <= self::MAX_EXCHANGE_BYTES;
    }

    /**
     * Returns the answer body of a stored decision.
     *
     * A run also says whether the game asks the player first; that is read from the settings when answering,
     * never stored, so a retried answer follows the setting as it is now.
     *
     * @param array{decision_id: int, mode: string, outcome: string, reason: ?string, result: array<string, mixed>} $stored
     * @param array<string, mixed> $settings settingsNow()
     * @return array<string, mixed>
     */
    private static function stored(array $stored, bool $replayed, array $settings): array
    {
        $body = [
            'outcome' => $stored['outcome'],
            'mode' => $stored['mode'],
            'decision_id' => $stored['decision_id'],
            'replayed' => $replayed,
        ];
        if ($stored['reason'] !== null) {
            $body['reason'] = $stored['reason'];
        }
        // Only a live run tells the game what to run; a shadow decision says what would have run.
        if ($stored['outcome'] === self::RUN) {
            $body['run'] = $stored['result'] + ['confirm' => ($settings['confirm'] ?? null) === 'none' ? 'none' : 'ask'];
        } elseif ($stored['outcome'] === self::SHADOW) {
            $body['would_run'] = $stored['result'];
        }

        return $body;
    }

    /**
     * Returns the stable error of a timeline refusal.
     */
    private static function timelineError(mixed $reason): string
    {
        return $reason === 'inactive_session' ? 'inactive_session' : 'inactive_playthrough';
    }

    /**
     * Builds an answer.
     *
     * @param array<string, mixed> $body
     * @return array{status: int, body: array<string, mixed>}
     */
    private static function answer(int $status, array $body): array
    {
        return ['status' => $status, 'body' => $body];
    }
}
