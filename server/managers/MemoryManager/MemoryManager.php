<?php

/**
 * Provides an NPC's memories for the dialogue prompt, and recalls long-term memories that fit the conversation.
 *
 * The memories section of a prompt has up to three parts, in this order:
 * 1. the NPC's latest middle-term summary, written by the middle-term worker;
 * 2. the memory recalled after the NPC's previous reply: only the latest
 *    memory.recall event of that NPC, never a pile of them, so a wrong recall
 *    cannot keep feeding itself (poisoning);
 * 3. memories found now for the player's line, unless MiniMe's
 *    /memory-trigger answers NO_TRIGGER for it. Questions, unpunctuated speech
 *    and lines without an answer still search.
 *
 * A search ranks the memories the NPC remembers by a score from 0 to 1:
 * 0.7 x vector similarity + 0.3 x full-text rank when both the line and the
 * memory have an embedding, the full-text rank alone otherwise. Before the
 * reply, explicit emotion and place cues can raise a relevant match. The hybrid
 * score must reach 0.45 before the reply and 0.65 after it; full-text alone
 * must reach 0.55. An older memory must reach more: its cutoff rises by
 * AGE_TIER_STEP for each Fibonacci number of game days (AGE_TIER_DAYS) its
 * age has passed, so a weak match from long ago stays out while a strong
 * one still comes back (see agePenalty()). When nothing reaches its cutoff
 * before the reply, the best hybrid match is still taken if it clearly leads
 * (see acceptClearBest()). Those cutoffs, the age tiers, the bonus weights
 * and the 30-game-day recency half-life are fixed.
 * A routine lead can also admit one closely ranked major event. Results are
 * ordered by the score plus small weighted bonuses for the scene: how recent
 * the memory is, which NPCs of the scene were in it, whether it happened
 * here or in this hold, whether it felt like the NPC's current mood, and how
 * much it mattered and whether the player followed up.
 * After the reply has reached the game, recallAfterReply() searches again
 * with the player's line and the reply, and stores the best memory above a
 * stricter threshold as a memory.recall event for that NPC only, so it is in
 * the prompt of the next line of the conversation.
 * With memory.recall.enabled off, parts 2 and 3 are left out and nothing is
 * recalled after the reply. Part 1 stays unless memory.middle_term.enabled
 * is an explicit false for that NPC, or the prompt excludes
 * character.middle_term_memory. A missing middle-term setting leaves part 1 in.
 * While that NPC's own individual memory bank is on, shared context summaries
 * drop out of the search and out of a carried recall, and the NPC's bank rows
 * take their place. The bank flag is not inherited and is not the middle-term
 * switch. Diary, letter and other memories keep the visibility they already had.
 * After auditRequest(), every search of the dialogue request writes one row to
 * core_memory_recall_audit: MiniMe's answer, how it searched, what it found and,
 * when it found nothing or did not search, why.
 */
declare(strict_types=1);

namespace Chim\Managers\MemoryManager;

use Chim\Core\DbManager\Dao\NpcDAO;
use Chim\Core\Entities\System\ContextEvent;
use Chim\Core\Entities\System\Location;
use Chim\Core\Entities\System\Memory;
use Chim\Core\Entities\System\MemoryRecallAudit;
use Chim\Core\Entities\System\Npc;
use Chim\Core\Entities\System\Playthrough;
use Chim\Lib\Logger;
use Chim\Lib\PlayerName;
use Chim\Managers\CharacterManager\NpcVoice;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\ContextManager\ContextEventType;
use Chim\Managers\MemoryManager\MiniMe\MiniMeClient;
use Chim\Managers\MemoryManager\MiniMe\MiniMeClientInterface;
use Chim\Managers\WorldManager\WorldManager;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;

final class MemoryManager implements MemoryManagerInterface
{
    // Weights of the hybrid score; they add up to 1 so the score stays between 0 and 1.
    private const VECTOR_WEIGHT = 0.7;
    private const TEXT_WEIGHT = 0.3;
    // Candidates taken from each signal before scoring.
    private const CANDIDATES_PER_SIGNAL = 20;
    private const DEFINING_IMPORTANCE = 0.90;
    private const DEFINING_MARGIN = 0.06;
    private const PARAPHRASE_SIMILARITY = 0.30;
    // Candidates of a search kept in its audit row, best rank first.
    private const AUDITED_CANDIDATES = 10;
    // Words of a line that become full-text search terms, at most.
    private const MAX_QUERY_WORDS = 32;
    // Words this long or longer also match longer forms ("farm" finds "farms" and "farmer").
    private const PREFIX_MIN_LENGTH = 4;
    // Lowest hybrid score before the LLM call, and the stricter one after the reply.
    // tests/memory-eval.php chose 0.45 with AGE_TIER_STEP 0.01: more answers than 0.55 without age, and no more noise.
    public const HYBRID_THRESHOLD = 0.45;
    public const POST_HYBRID_THRESHOLD = 0.65;
    // Lowest full-text rank when the memory or the line has no embedding.
    public const FTS_THRESHOLD = 0.55;
    // Game days for the recency bonus to halve before importance stretches it.
    public const RECENCY_HALF_LIFE_DAYS = 30;
    // Ages in game days, Fibonacci numbers; each one a memory's age has passed raises its cutoff by AGE_TIER_STEP.
    public const AGE_TIER_DAYS = [1, 2, 3, 5, 8, 13, 21, 34, 55, 89];
    public const AGE_TIER_STEP = 0.01;
    // No cutoff rises above this, so a near-exact match is always found.
    private const MAX_THRESHOLD = 0.95;
    // Default minimum score and lead for the pre-reply fallback.
    public const BEST_MATCH_FLOOR = 0.30;
    public const BEST_MATCH_MARGIN = 0.08;
    private const EXPLICIT_CUE = 0.10;
    private const BOTH_CUES = 0.05;
    // The bonuses that order the memories that passed, each with its fixed weight.
    public const BONUS_WEIGHTS = [
        'recency' => 0.10,
        'people' => 0.10,
        'place' => 0.05,
        'emotion' => 0.05,
        'importance' => 0.20,
        'reinforcement' => 0.10,
    ];
    // A memory of the same hold, but another place in it, gets this share of the place bonus.
    private const SAME_HOLD_BONUS = 0.5;
    // Words too common to tell memories apart, in the languages players use most.
    private const STOP_WORDS = [
        'the', 'and', 'you', 'your', 'are', 'was', 'were', 'did', 'does', 'have', 'has', 'had', 'what', 'who',
        'how', 'why', 'when', 'where', 'that', 'this', 'with', 'for', 'from', 'not', 'but', 'can', 'will',
        'would', 'about', 'there', 'they', 'them', 'his', 'her', 'she', 'him', 'our', 'out', 'all', 'any',
        'que', 'los', 'las', 'del', 'por', 'con', 'una', 'uno', 'para', 'como', 'pero', 'eso', 'esto', 'esta',
        'este', 'qué', 'cómo', 'cuando', 'donde', 'dónde', 'sus', 'tus', 'mis', 'hay', 'fue', 'era', 'muy',
        // Words about remembering itself: they say a memory is wanted, not which one.
        'remember', 'remembers', 'remembered', 'remind', 'reminds', 'recall', 'memory', 'memories', 'forget', 'forgot',
        'recuerdas', 'recuerda', 'recuerdo', 'recordar', 'acuerdas', 'acuerdo', 'memoria', 'olvidaste', 'olvidado',
    ];

    /** @var array<int, int> Memories put in the last prompt built, so the recall after the reply does not repeat them. */
    private array $lastPromptMemoryIds = [];
    private int $lastPromptDigestEnd = -1;

    /** @var MemoryRecallQuery|null The scene of the last prompt built, so the recall after the reply is ordered for that same scene. */
    private ?MemoryRecallQuery $lastScene = null;

    // memory.recall.enabled, read once per manager, so a prompt and the recall after its reply agree; null until read.
    private ?bool $recallEnabled = null;

    private ?MiniMeClientInterface $miniMe;
    // The configured client is only looked up when first needed, so building a prompt without MiniMe reads no settings.
    private bool $miniMeKnown;
    // True when this manager asks the configured MiniMe, so it may collect a call prefetchIntent() started.
    private readonly bool $usesConfiguredMiniMe;

    /** @var array{text: string, client: MiniMeClient, intent: \Closure(?\Closure=): DialogueIntent}|null The line prefetchIntent() sent to MiniMe, until intentFor() takes it. */
    private static ?array $prefetched = null;

    // The client that answered the last intentFor(), the prefetching one included, so its call times can be read.
    private ?MiniMeClient $intentClient = null;

    /** @var array{request_id: string, chain_id: ?string, input_mode: ?string}|null The dialogue request audited, or null to write no audit. */
    private ?array $audit = null;

    /** @var array<string, mixed> What MiniMe answered for the player's line in intentFor(), for the audit. */
    private array $miniMeTrace = ['status' => 'not_asked'];

    /** @var array<string, mixed> How the last scoreCandidates() searched: mode, full-text query, cutoffs and exclusions. */
    private array $lastSearch = [];

    /** @var array<int, array<string, mixed>> Every candidate of the last scoreCandidates(), best rank first. */
    private array $lastScored = [];

    /**
     * Uses the given MiniMe client, or else the one configured (none when MiniMe is off).
     *
     * @param bool $useConfiguredMiniMe False with a null client means "no MiniMe", for tests.
     */
    public function __construct(?MiniMeClientInterface $miniMe = null, bool $useConfiguredMiniMe = true)
    {
        $this->miniMe = $miniMe;
        $this->miniMeKnown = $miniMe !== null || !$useConfiguredMiniMe;
        $this->usesConfiguredMiniMe = !$this->miniMeKnown;
    }

    /**
     * Sends a player's line to the configured MiniMe now, so a later intentFor() of the same line only collects the answer.
     *
     * The call keeps its dialogue budget, counted from now. Nothing is sent while MiniMe is off or for a
     * blank line. intentFor() of any other line ignores it and asks MiniMe as before.
     */
    public static function prefetchIntent(string $playerText): void
    {
        self::$prefetched = null;
        try {
            $miniMe = trim($playerText) === '' ? null : MiniMeClient::fromConfig();
            if ($miniMe !== null) {
                self::$prefetched = ['text' => $playerText, 'client' => $miniMe, 'intent' => $miniMe->start($playerText)];
            }
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'MemoryManager', 'MiniMe failed: ' . $exception->getMessage());
        }
    }

    /**
     * Asks MiniMe about the player's line; without MiniMe the intent has no answers, which keeps the plain behaviour.
     *
     * MiniMe's memory answer decides whether the line searches memories, and its embedding is used for that
     * search. A negative answer only suppresses a completed statement or exclamation.
     * MiniMe never decides actions, so the intent always offers them.
     * An empty line and a disabled MiniMe make no call. A call prefetchIntent() started for the same line is collected
     * instead of asking again; $whileWaiting is then called between short waits while MiniMe answers.
     */
    public function intentFor(string $playerText, ?\Closure $whileWaiting = null): DialogueIntent
    {
        try {
            $prefetched = self::$prefetched;
            self::$prefetched = null;
            $miniMe = $this->miniMe();
            if ($miniMe === null || trim($playerText) === '') {
                $this->miniMeTrace = ['status' => $miniMe === null ? $this->miniMeOffStatus() : 'blank_line'];
                return new DialogueIntent();
            }

            $usesPrefetched = $this->usesConfiguredMiniMe && $prefetched !== null && $prefetched['text'] === $playerText;
            $intent = $usesPrefetched ? ($prefetched['intent'])($whileWaiting) : $miniMe->analyze($playerText);
            $this->intentClient = $usesPrefetched ? $prefetched['client'] : ($miniMe instanceof MiniMeClient ? $miniMe : null);
            // The classifier misses spoken questions when transcription drops their punctuation.
            $memoryTrigger = $intent->memoryTrigger;
            if ($memoryTrigger === false && (str_contains($playerText, '?') || !preg_match('/[.!]$/', rtrim($playerText)))) {
                $memoryTrigger = null;
            }
            $calls = $this->intentClient?->lastCalls() ?? [];
            $this->miniMeTrace = [
                'status' => 'asked',
                'prefetched' => $usesPrefetched,
                // The label MiniMe gave, also when it was not one the dialogue understands.
                'trigger' => array_key_exists('label', $calls['memory'] ?? [])
                    ? $calls['memory']['label']
                    : match ($intent->memoryTrigger) { true => 'TRIGGER', false => 'NO_TRIGGER', null => null },
                'memory_trigger' => $memoryTrigger,
                'trigger_overridden' => $intent->memoryTrigger === false && $memoryTrigger === null,
                'embedding' => $intent->embedding !== null,
                'calls' => $calls,
            ];

            return new DialogueIntent($memoryTrigger, null, $intent->embedding);
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'MemoryManager', 'MiniMe failed: ' . $exception->getMessage());
            $this->miniMeTrace = ['status' => 'failed', 'error' => $exception->getMessage()];
            return new DialogueIntent();
        }
    }

    /**
     * Writes an audit row (core_memory_recall_audit) for every memory search this manager makes for one dialogue request.
     *
     * Without this call nothing is audited, so previews, tests and other readers of memories write no rows.
     *
     * @param string $requestId The server's request ID, as in core_dialogue_request and core_llm_request_log.correlation_id.
     */
    public function auditRequest(string $requestId, ?string $chainId, ?string $inputMode): void
    {
        $this->audit = ['request_id' => $requestId, 'chain_id' => $chainId, 'input_mode' => $inputMode];
    }

    /**
     * Returns how long MiniMe's calls of the last intentFor() took in milliseconds (memory, embed); empty without a call.
     *
     * @return array<string, float>
     */
    public function miniMeDurationsMs(): array
    {
        return $this->intentClient?->lastDurationsMs() ?? [];
    }

    /**
     * Returns the NPC's memories for a prompt at a game moment, each as {text, gamets}.
     *
     * Without $recall only the middle-term summary is returned; with it,
     * also the last recalled memory and the memories found for the line.
     * Without $includeMiddleTerm the summary is not read, and the prompt's
     * coverage has no digest, so older scene episodes are not taken as told.
     *
     * @return array<int, array<string, mixed>>
     */
    public function memoriesFor(int $characterId, int $gamets, ?MemoryRecallQuery $recall = null, bool $includeMiddleTerm = true): array
    {
        // The leaf exclusion and an explicit off each leave the summary unread. Missing stays on.
        $memories = $includeMiddleTerm && $this->middleTermEnabled($characterId)
            ? $this->middleTermMemory($characterId, $gamets) : [];
        $this->lastPromptMemoryIds = [];
        $this->lastPromptDigestEnd = $memories[0]['gamets'] ?? -1;
        $this->lastScene = $recall;
        if ($recall === null) {
            return $memories;
        }
        $audit = fn (string $outcome, string $reason, array $foundIds = [], ?int $searchMs = null, ?string $error = null)
            => $this->auditSearch(MemoryRecallAudit::PHASE_PROMPT, $recall->playthroughId, $characterId, $recall->gamets,
                $recall->playerText, $this->miniMeTrace, $outcome, $reason, $foundIds, $searchMs, $error);
        if (!$this->recallEnabled()) {
            $audit(MemoryRecallAudit::OUTCOME_DISABLED, 'memory.recall.enabled is off: no long-term memory is searched or carried.');
            return $memories;
        }

        $this->lastSearch = [];
        $this->lastScored = [];
        $searchMs = null;
        $passed = 0;
        try {
            $found = [];
            $carried = $this->lastRecall($recall->playthroughId, $characterId, $recall->gamets, $recall->gametm);
            if ($carried !== null) {
                $found[] = $carried;
            }
            if ($recall->intent->searchesMemories()) {
                $started = hrtime(true);
                $fresh = $this->bestMatches(
                    $recall->playthroughId,
                    $characterId,
                    min($recall->newestGamets, $recall->gamets),
                    $recall->playerText,
                    $recall->intent->embedding,
                    self::HYBRID_THRESHOLD,
                    array_column($found, 'id'),
                    $recall
                );
                $searchMs = (int) round((hrtime(true) - $started) / 1_000_000);
                $passed = count($fresh);
                $found = [...$found, ...array_slice($fresh, 0, ConfigManager::getMemoryRecallLimit())];
            }
        } catch (Throwable $exception) {
            // A failing search must not stop the dialogue; the prompt goes without recalled memories.
            Logger::log(Logger::ERROR, 'MemoryManager', 'Memory recall failed: ' . $exception->getMessage());
            $audit(MemoryRecallAudit::OUTCOME_FAILED, 'The search failed, so the prompt has no recalled memories.', [], $searchMs,
                $exception->getMessage());
            return $memories;
        }

        $foundIds = array_column($found, 'id');
        if ($this->audit !== null) {
            $carriedNote = $carried === null ? '' : " Memory #{$carried['id']}, recalled after the previous reply, was carried in.";
            if (!$recall->intent->searchesMemories()) {
                $audit(
                    $carried === null ? MemoryRecallAudit::OUTCOME_SKIPPED : MemoryRecallAudit::OUTCOME_FOUND,
                    'MiniMe answered NO_TRIGGER for a finished statement, so the line did not search memories.' . $carriedNote,
                    $foundIds
                );
            } elseif ($passed === 0) {
                $audit(
                    $carried === null ? MemoryRecallAudit::OUTCOME_NONE : MemoryRecallAudit::OUTCOME_FOUND,
                    $this->whyNothingPassed(false) . $carriedNote,
                    $foundIds,
                    $searchMs
                );
            } else {
                $kept = count($found) - ($carried === null ? 0 : 1);
                $audit(
                    MemoryRecallAudit::OUTCOME_FOUND,
                    "{$passed} of " . count($this->lastScored) . " candidates passed; {$kept} went into the prompt"
                        . ($kept < $passed ? ' (memory.recall.limit ' . ConfigManager::getMemoryRecallLimit() . ')' : '') . '.' . $carriedNote,
                    $foundIds,
                    $searchMs
                );
            }
        }

        $this->lastPromptMemoryIds = $foundIds;
        foreach ($found as $memory) {
            $memories[] = ['text' => $memory['text'], 'gamets' => $memory['gamets']];
        }

        return $memories;
    }

    /**
     * Returns which material the last prompt's normal memory section already covers.
     *
     * @return array{digestEnd: int, recalledIds: list<int>}
     */
    public function promptMemoryCoverage(): array
    {
        return ['digestEnd' => $this->lastPromptDigestEnd, 'recalledIds' => $this->lastPromptMemoryIds];
    }

    /**
     * Records memories the caller added to the last prompt itself, so the recall after the reply does not carry them again.
     *
     * @param list<int> $memoryIds
     */
    public function notePromptMemories(array $memoryIds): void
    {
        $this->lastPromptMemoryIds = array_values(array_unique([...$this->lastPromptMemoryIds, ...$memoryIds]));
    }

    /**
     * Searches again with the player's line and the NPC's reply, and keeps the best new memory for the NPC's next line.
     *
     * The memory must reach POST_HYBRID_THRESHOLD (FTS_THRESHOLD without an
     * embedding) and must not be one the last prompt already had.
     * Among the memories that qualify, the best is chosen with the same
     * bonuses as the prompt's search, for the scene of the last prompt built
     * when it was of this playthrough, with the mood of this reply ($replyMood)
     * as the NPC's current mood when the reply gave one; without a scene the
     * score alone decides.
     * It is stored as a memory.recall context event of that NPC at the moment
     * of the line, so loading an earlier save removes it like any other event.
     * Returns the recalled memory's ID, or null if none qualified or the timeline changed during recall.
     */
    public function recallAfterReply(
        string $playthroughId,
        int $characterId,
        int $gamets,
        int $gametm,
        string $playerText,
        string $replyText,
        ?string $requestId,
        ?string $chainId,
        string $replyMood = '',
        ?string $sessionId = null
    ): ?int {
        $text = trim($playerText . "\n" . $replyText);
        $miniMeTrace = ['status' => 'not_asked'];
        $searchMs = null;
        $audit = function (string $outcome, string $reason, array $foundIds = [], ?string $error = null)
            use ($playthroughId, $characterId, $gamets, $text, &$miniMeTrace, &$searchMs): void {
            $this->auditSearch(MemoryRecallAudit::PHASE_AFTER_REPLY, $playthroughId, $characterId, $gamets, $text,
                $miniMeTrace, $outcome, $reason, $foundIds, $searchMs, $error);
        };
        if (!$this->recallEnabled()) {
            $audit(MemoryRecallAudit::OUTCOME_DISABLED, 'memory.recall.enabled is off: nothing is recalled after the reply.');
            return null;
        }
        $this->lastSearch = [];
        $this->lastScored = [];
        try {
            // Capture before embedding. A playthrough with no recorded session still has a timeline revision.
            $capture = Playthrough::captureTimelineSession();
            if ($capture['playthrough_id'] !== $playthroughId
                || ($sessionId !== null && $capture['session_id'] !== null && $capture['session_id'] !== $sessionId)) {
                $audit(MemoryRecallAudit::OUTCOME_SKIPPED, 'The reply belongs to a different playthrough or load.');
                return null;
            }
            $miniMe = $this->miniMe();
            $embedding = $miniMe === null || $text === '' ? null : $miniMe->embed($text);
            $miniMeTrace = $miniMe === null
                ? ['status' => $this->miniMeOffStatus()]
                : ['status' => 'asked', 'embedding' => $embedding !== null,
                    'calls' => $miniMe instanceof MiniMeClient ? $miniMe->lastCalls() : []];
            $started = hrtime(true);
            $best = $this->bestMatches(
                $playthroughId,
                $characterId,
                $gamets,
                $text,
                $embedding,
                self::POST_HYBRID_THRESHOLD,
                $this->lastPromptMemoryIds,
                $this->afterReplyScene($playthroughId, $replyMood)
            )[0] ?? null;
            $searchMs = (int) round((hrtime(true) - $started) / 1_000_000);
            if ($best === null) {
                $audit(MemoryRecallAudit::OUTCOME_NONE, $this->whyNothingPassed(true));
                return null;
            }

            // Only the insert needs the shared timeline lock. A load may have removed the match during the search.
            $stored = Playthrough::withCurrentWorkerCapture($capture, static fn () => ContextEvent::record(
                $playthroughId,
                ContextEventType::MemoryRecall->value,
                $gamets,
                $gametm,
                null,
                [['character_id' => $characterId, 'role' => 'recaller']],
                null,
                [],
                ['memory_id' => $best['id'], 'text' => $best['text'], 'memory_gamets' => $best['gamets'], 'score' => round($best['score'], 4)],
                [],
                $requestId,
                $chainId,
                new DateTimeImmutable('now', new DateTimeZone('UTC'))
            ));
            if ($stored['outcome'] !== Playthrough::ACCEPTED) {
                $audit(MemoryRecallAudit::OUTCOME_SKIPPED, 'The timeline changed during recall. No memory was carried forward.');
                return null;
            }
            $audit(
                MemoryRecallAudit::OUTCOME_FOUND,
                sprintf('Memory #%d (score %.3f) is the best of %d candidates that passed the after-reply cutoff; it is stored '
                    . 'as a memory.recall event for the NPC\'s next line.', $best['id'], $best['score'],
                    count(array_filter($this->lastScored, static fn (array $memory): bool => $memory['passes']))),
                [$best['id']]
            );

            return $best['id'];
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'MemoryManager', 'Recall after reply failed: ' . $exception->getMessage());
            $audit(MemoryRecallAudit::OUTCOME_FAILED, 'The search after the reply failed; nothing is carried to the next line.', [],
                $exception->getMessage());
            return null;
        }
    }

    /**
     * Writes one audit row for a search of the audited dialogue request; does nothing when no request is audited.
     *
     * The row holds what MiniMe answered, how the last scoreCandidates() searched, its best candidates and the outcome
     * with its reason. Audit failures are logged by MemoryRecallAudit and never reach the dialogue.
     *
     * @param array<string, mixed> $miniMe What MiniMe answered for this search's text.
     * @param list<int> $foundIds The memories the search gave the prompt or carried to the next line.
     */
    private function auditSearch(
        string $phase,
        string $playthroughId,
        int $characterId,
        int $gamets,
        string $text,
        array $miniMe,
        string $outcome,
        string $reason,
        array $foundIds,
        ?int $searchMs,
        ?string $error
    ): void {
        if ($this->audit === null) {
            return;
        }
        // The best candidates, with the signals that decided them, so a missing memory can be traced.
        $candidates = array_map(static fn (array $memory): array => [
            'id' => $memory['id'],
            'gamets' => $memory['gamets'],
            'score' => round($memory['score'], 4),
            'threshold' => round($memory['threshold'], 4),
            'passes' => $memory['passes'],
            'passed_by' => $memory['passed_by'],
            'dropped' => $memory['dropped'],
            'rank' => round($memory['rank'], 4),
            'similarity' => $memory['similarity'] === null ? null : round($memory['similarity'], 4),
            'text_rank' => round($memory['text_rank'], 4),
            'age_penalty' => round($memory['age_penalty'], 4),
            'importance' => $memory['importance'],
            'text' => mb_substr($memory['text'], 0, MemoryRecallAudit::MAX_EXCERPT_CHARS),
        ], array_slice($this->lastScored, 0, self::AUDITED_CANDIDATES));
        MemoryRecallAudit::record([
            'request_id' => $this->audit['request_id'],
            'chain_id' => $this->audit['chain_id'],
            'playthrough_id' => $playthroughId,
            'character_id' => $characterId,
            'gamets' => $gamets,
            'phase' => $phase,
            'input_mode' => $this->audit['input_mode'],
            'query_text' => $text,
            'minime' => $miniMe,
            'search' => $this->lastSearch === [] ? ['searched' => false] : ['searched' => true] + $this->lastSearch,
            'outcome' => $outcome,
            'reason' => $reason,
            'memory_ids' => array_values($foundIds),
            'candidate_count' => count($this->lastScored),
            'candidates' => $candidates,
            'search_ms' => $searchMs,
            'error_message' => $error,
        ]);
    }

    /**
     * Explains, in one or two sentences, why the last search gave no memory.
     *
     * It names the case: nothing to search with, no candidate at all, or candidates that all stayed under their
     * cutoff (with the best one's score, cutoff and age rise) or that passed and were dropped as unclear.
     */
    private function whyNothingPassed(bool $afterReply): string
    {
        $search = $this->lastSearch;
        $scored = $this->lastScored;
        $excluded = $search['excluded_ids'] ?? [];
        $excludedNote = $excluded === [] ? '' : ' Memories already in the prompt (#' . implode(', #', $excluded) . ') were not searched.';
        if ($scored === []) {
            if (($search['fts_query'] ?? '') === '' && !($search['embedding'] ?? false)) {
                return 'Nothing to search with: no word of the text is left once names and common words are removed, '
                    . 'and there is no embedding.' . $excludedNote;
            }
            if ($search['embedding'] ?? false) {
                return 'No candidate: up to game time ' . ($search['newest_gamets'] ?? '?') . ' the NPC remembers no active '
                    . 'memory with a ' . Memory::EMBEDDING_MODEL . ' vector, and none shares a word of the full-text query "'
                    . ($search['fts_query'] ?? '') . '".' . $excludedNote;
            }

            return 'No candidate: no memory the NPC remembers shares a word of the full-text query "' . $search['fts_query']
                . '", and without an embedding a memory cannot match on meaning alone.' . $excludedNote;
        }
        $dropped = count(array_filter($scored, static fn (array $memory): bool => $memory['dropped'] !== null));
        if ($dropped > 0) {
            return "{$dropped} candidates passed their cutoff but were dropped: several major events matched the same weak "
                . 'clues and none led the others clearly.' . $excludedNote;
        }
        $best = array_reduce($scored, static fn (?array $top, array $memory): array =>
            $top === null || $memory['score'] > $top['score'] ? $memory : $top);
        $hybrid = $best['similarity'] !== null;
        $base = $hybrid ? (float) ($search['cutoff'] ?? self::HYBRID_THRESHOLD) : self::FTS_THRESHOLD;
        $reason = sprintf(
            '%d candidates, none reached its cutoff%s. Best: memory #%d with a %s of %.3f against %.3f (%.2f + %.2f for its age).',
            count($scored),
            $afterReply ? ' after the reply' : '',
            $best['id'],
            $hybrid ? 'hybrid score' : 'full-text rank (no vector to compare)',
            $best['score'],
            $best['threshold'],
            $base,
            $best['age_penalty']
        );
        if (!$afterReply && $hybrid) {
            $reason .= sprintf(' No clear lead either: that needs %.2f plus its age and a lead of %.2f over the next.',
                self::BEST_MATCH_FLOOR, self::BEST_MATCH_MARGIN);
        }

        return $reason . $excludedNote;
    }

    /**
     * Names why this manager asks no MiniMe: switched off, or not used for this line (voice input or a test).
     */
    private function miniMeOffStatus(): string
    {
        if ($this->usesConfiguredMiniMe) {
            return 'off';
        }

        return ($this->audit['input_mode'] ?? null) === 'voice' ? 'voice' : 'not_used';
    }

    /**
     * Returns the scene of the last prompt built, for this playthrough, with the reply's own mood when it has one.
     *
     * Null when the last prompt had no scene or was of another playthrough.
     */
    private function afterReplyScene(string $playthroughId, string $replyMood): ?MemoryRecallQuery
    {
        $scene = $this->lastScene;
        if ($scene === null || $scene->playthroughId !== $playthroughId) {
            return null;
        }
        if (trim($replyMood) === '') {
            return $scene;
        }

        return new MemoryRecallQuery(
            $scene->playthroughId,
            $scene->gamets,
            $scene->gametm,
            $scene->playerText,
            $scene->intent,
            $scene->newestGamets,
            $scene->locationId,
            $scene->sceneCharacterIds,
            $replyMood
        );
    }

    /**
     * Tells whether long-term recall is on, reading memory.recall.enabled the first time.
     *
     * A setting that cannot be read counts as on, the default, so a config failure never stops the dialogue.
     */
    private function recallEnabled(): bool
    {
        if ($this->recallEnabled === null) {
            try {
                $this->recallEnabled = (new ConfigManager())->get(ConfigManager::MEMORY_RECALL_ENABLED) !== false;
            } catch (Throwable $exception) {
                Logger::log(Logger::ERROR, 'MemoryManager', 'Reading memory.recall.enabled failed: ' . $exception->getMessage());
                $this->recallEnabled = true;
            }
        }

        return $this->recallEnabled;
    }

    /**
     * Returns the MiniMe client, looking up the configured one the first time.
     */
    private function miniMe(): ?MiniMeClientInterface
    {
        if (!$this->miniMeKnown) {
            $this->miniMe = MiniMeClient::fromConfig();
            $this->miniMeKnown = true;
        }

        return $this->miniMe;
    }

    /**
     * Tells whether this NPC's prompt keeps its middle-term summary.
     *
     * The NPC's own value wins, then its profile, then the NPC defaults
     * profile, then global. Missing means on. A failed read counts as on,
     * so a config problem never strips the summary from the prompt.
     */
    private function middleTermEnabled(int $characterId): bool
    {
        try {
            return (new ConfigManager())->isOn(ConfigManager::MIDDLE_TERM_ENABLED, $characterId);
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'MemoryManager', 'Reading memory.middle_term.enabled failed: ' . $exception->getMessage());

            return true;
        }
    }

    /**
     * Returns the newest middle-term summary that does not reach past the game moment.
     *
     * @return array<int, array<string, mixed>>
     */
    private function middleTermMemory(int $characterId, int $gamets): array
    {
        $summaries = array_filter(
            Npc::findMiddleTermMemory($characterId),
            static fn (int $reachedGamets): bool => $reachedGamets <= $gamets,
            ARRAY_FILTER_USE_KEY
        );
        if ($summaries === []) {
            return [];
        }

        return [['text' => end($summaries), 'gamets' => (int) array_key_last($summaries)]];
    }

    /**
     * Returns the memory recalled for the NPC most recently up to this moment, as {id, text, gamets}, or null.
     *
     * @return array{id: int, text: string, gamets: int}|null
     */
    private function lastRecall(string $playthroughId, int $characterId, int $gamets, int $gametm): ?array
    {
        $event = ContextEvent::findHappened(
            $playthroughId,
            $gamets,
            $gametm,
            null,
            1,
            [ContextEventType::MemoryRecall->value],
            $characterId
        )[0] ?? null;
        $payload = $event?->getPayload() ?? [];
        if (!is_int($payload['memory_id'] ?? null) || !is_string($payload['text'] ?? null)) {
            return null;
        }
        if (!Memory::allowsCarriedRecall($playthroughId, $characterId, $payload['memory_id'])) {
            return null;
        }

        return ['id' => $payload['memory_id'], 'text' => $payload['text'], 'gamets' => (int) ($payload['memory_gamets'] ?? 0)];
    }

    /**
     * Scores every candidate memory of a search, says whether it reaches its threshold, and orders them, best first.
     *
     * This is the whole search the dialogue does, before any memory is left
     * out: bestMatches() keeps only the ones that pass, and
     * tests/search-memory.php prints them all at these fixed thresholds.
     * A minime-384 memory, searched with an embedding of that same size, gets
     * the hybrid score, compared with $hybridThreshold. Any other memory
     * (no embedding for the text, a memory the worker has not embedded yet,
     * or a vector stored under another model name) gets its full-text rank,
     * compared with FTS_THRESHOLD. The other vector is not compared.
     *
     * The NPC's and the player's names are left out of the full-text query,
     * because nearly all of the NPC's memories contain them.
     *
     * Thresholds account for effective age since the event or its last follow-up, measured at
     * the scene's game time, or $newestGamets without a scene, up to
     * MAX_THRESHOLD.
     * At the threshold before the reply, a clear best match passes even
     * below it (acceptClearBest()).
     *
     * The order is by rank: the score plus the fixed weighted bonuses of $scene
     * (see withRank()). Without a scene the rank is the score; on equal ranks
     * the newer memory wins. A routine lead may admit one closely ranked major event.
     *
     * passed_by names the rule that let a memory in (cutoff, clear_best, paraphrase, major_event, cue) and
     * dropped the one that took it out again (shared_clues). The search and its candidates are kept for the
     * audit row of the dialogue request.
     *
     * @param array<int, float>|null $embedding
     * @param array<int, int> $excludeIds
     * @param MemoryRecallQuery|null $scene The moment, place, NPCs and mood the memories are ordered for.
     * @return array<int, array{id: int, text: string, gamets: int, reinforced_at: int|null, strength: int, similarity: float|null, text_rank: float,
     *     location_id: int|null, character_ids: array<int, int>, emotion: string, importance: float, memory_type: string,
     *     score: float, age_penalty: float, threshold: float, passes: bool, passed_by: string|null, dropped: string|null,
     *     bonuses: array<string, float>, rank: float}>
     */
    public function scoreCandidates(
        string $playthroughId,
        int $characterId,
        int $newestGamets,
        string $text,
        ?array $embedding,
        float $hybridThreshold = self::HYBRID_THRESHOLD,
        array $excludeIds = [],
        ?MemoryRecallQuery $scene = null
    ): array {
        $dimensions = Memory::EMBEDDING_DIMENSIONS;
        if ($embedding !== null && count($embedding) !== $dimensions) {
            $embedding = null;
        }
        // Follow the configured reply language. Automatic keeps non-ASCII words intact.
        $connector = false;
        $language = NpcVoice::replyLanguage(new ConfigManager(), $characterId, $connector);
        $english = $language === 'en' || ($language === 'auto' && !preg_match('/(?![a-zA-Z])\p{L}/u', $text));
        $ftsQuery = self::textQuery($text, self::namesOf($characterId));
        $candidates = Memory::search(
            $playthroughId,
            $characterId,
            $newestGamets,
            $embedding,
            $dimensions,
            $ftsQuery,
            $excludeIds,
            self::CANDIDATES_PER_SIGNAL,
            $english
        );
        $this->lastSearch = [
            'mode' => $embedding === null ? 'fulltext' : 'hybrid',
            'embedding' => $embedding !== null,
            'fts_query' => $ftsQuery,
            'dictionary' => $english ? 'english' : 'simple',
            'cutoff' => $hybridThreshold,
            'fts_cutoff' => self::FTS_THRESHOLD,
            'newest_gamets' => $newestGamets,
            'excluded_ids' => array_values($excludeIds),
            'scene' => $scene === null ? null : [
                'location_id' => $scene->locationId,
                'character_ids' => $scene->sceneCharacterIds,
                'mood' => $scene->currentMood,
            ],
        ];
        $textThreshold = self::FTS_THRESHOLD;
        $now = $scene?->gamets ?? $newestGamets;

        $scored = array_map(static function (array $candidate) use ($hybridThreshold, $textThreshold, $now): array {
            // Apply the normal threshold first. The strongest pre-reply match
            // gets a separate relevance check once all competitors are known.
            $age = $now - ($candidate['reinforced_at'] ?? $candidate['gamets']);
            $agePenalty = self::agePenalty($age, $candidate['importance']);
            $scored = $candidate + ['age_penalty' => $agePenalty] + ($candidate['similarity'] === null
                ? ['score' => $candidate['text_rank'], 'threshold' => min(self::MAX_THRESHOLD, $textThreshold + $agePenalty)]
                : [
                    'score' => self::VECTOR_WEIGHT * max(0.0, $candidate['similarity']) + self::TEXT_WEIGHT * $candidate['text_rank'],
                    'threshold' => min(self::MAX_THRESHOLD, $hybridThreshold + $agePenalty),
                ]);

            $passes = $scored['score'] >= $scored['threshold'];

            // passed_by names the rule that let a memory in, dropped the one that took it out again.
            return $scored + ['passes' => $passes, 'passed_by' => $passes ? 'cutoff' : null, 'dropped' => null];
        }, $candidates);
        $scored = self::withRank($scored, $scene, $characterId);
        if ($hybridThreshold === self::HYBRID_THRESHOLD) {
            $scored = self::acceptClearBest($scored);
            $scored = self::applyExplicitCues($scored, $text);
        }
        // Best rank first; on equal ranks the newer memory wins.
        usort($scored, static fn (array $a, array $b): int => [$b['rank'], $b['gamets']] <=> [$a['rank'], $a['gamets']]);

        // Several significant events can share the same keywords. Below the full age cutoff,
        // keep only a clear leader among them, regardless of how old those events are.
        if ($hybridThreshold === self::HYBRID_THRESHOLD) {
            $major = array_filter($scored, static fn (array $m): bool =>
                $m['passes'] && $m['similarity'] !== null && $m['importance'] > 0.5);
            if (count($major) > 1) {
                $first = array_key_first($major);
                $runnerUp = array_keys($major)[1];
                foreach ($major as $key => $match) {
                    if ($match['score'] < self::HYBRID_THRESHOLD + count(self::AGE_TIER_DAYS) * self::AGE_TIER_STEP
                        && ($key !== $first || $match['rank'] - $major[$runnerUp]['rank'] < self::BEST_MATCH_MARGIN)) {
                        $scored[$key]['passes'] = false;
                        $scored[$key]['dropped'] = 'shared_clues';
                    }
                }
            }
        }

        $this->lastScored = $scored;

        return $scored;
    }

    /**
     * Consider the leading hybrid and semantic matches before discarding an old defining memory.
     * Only rescue weaker paraphrases when nothing qualifies. Keep keyword-only searches separate.
     *
     * @param array<int, array<string, mixed>> $scored
     * @return array<int, array<string, mixed>>
     */
    private static function acceptClearBest(array $scored): array {
        $hasMatch = array_filter($scored, static fn (array $memory): bool => $memory['passes']) !== [];
        $hybrid = array_filter($scored, static fn (array $memory): bool => $memory['similarity'] !== null);
        uasort($hybrid, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);
        $keys = array_keys($hybrid);
        if ($keys === []) {
            return $scored;
        }
        $best = $hybrid[$keys[0]];
        $next = isset($keys[1]) ? $hybrid[$keys[1]]['score'] : 0.0;
        $margin = $best['importance'] >= self::DEFINING_IMPORTANCE ? self::DEFINING_MARGIN : self::BEST_MATCH_MARGIN;
        if (!$hasMatch && $best['score'] >= self::BEST_MATCH_FLOOR + $best['age_penalty'] && $best['score'] - $next >= $margin) {
            $scored[$keys[0]]['passes'] = true;
            $scored[$keys[0]]['passed_by'] = 'clear_best';
        } elseif (!$hasMatch) {
            // With no clear hybrid match, a paraphrase can still lead on meaning alone.
            uasort($hybrid, static fn (array $a, array $b): int => $b['similarity'] <=> $a['similarity']);
            $semantic = array_keys($hybrid);
            $winner = $hybrid[$semantic[0]];
            $runnerUp = isset($semantic[1]) ? $hybrid[$semantic[1]]['similarity'] : 0.0;
            if ($winner['importance'] >= 0.7 && $winner['similarity'] >= self::PARAPHRASE_SIMILARITY
                && $winner['similarity'] - $runnerUp >= self::BEST_MATCH_MARGIN) {
                $scored[$semantic[0]]['passes'] = true;
                $scored[$semantic[0]]['passed_by'] = 'paraphrase';
            }
        }

        // Routine encounters can share words with a major event. Allow one competing
        // event within the normal rank margin. Prefer the closest meaning over repeated words.
        if ($best['importance'] < 0.5 && $scored[$keys[0]]['passes']) {
            $choice = null;
            foreach ($hybrid as $key => $alternative) {
                if ($alternative['importance'] >= 0.8 && $alternative['score'] >= 0.4 && $alternative['similarity'] >= 0.35
                    && $alternative['rank'] + self::BEST_MATCH_MARGIN >= $best['rank']
                    && ($choice === null || $alternative['similarity'] > $scored[$choice]['similarity'])) {
                    $choice = $key;
                }
            }
            if ($choice !== null && !$scored[$choice]['passes']) {
                $scored[$choice]['passes'] = true;
                $scored[$choice]['passed_by'] = 'major_event';
            }
        }

        return $scored;
    }

    /**
     * Apply the same age tiers to every recall path.
     * Taper the penalty to zero for defining experiences.
     */
    public static function agePenalty(int $ageGamets, float $importance): float {
        $importance = max(0.0, min(1.0, $importance));
        $ageDays = max(0, $ageGamets) / WorldManager::GAMETS_PER_DAY / (0.5 + $importance);
        $tiers = count(array_filter(self::AGE_TIER_DAYS, static fn (int $days): bool => $ageDays >= $days));
        $scale = $importance > 0.5
            ? max(0.0, (self::DEFINING_IMPORTANCE - $importance) / (self::DEFINING_IMPORTANCE - 0.5))
            : 1.0;

        return $tiers * self::AGE_TIER_STEP * $scale;
    }

    /**
     * Gives every scored memory its bonuses, each from 0 to 1, and its rank: the score plus each bonus times its weight.
     *
     * - recency: halves every 30 effective game days, adjusted by importance.
     * - people: 0.5 with one NPC of the scene in the memory, 0.75 with two, 0.875 with three, and so on; the
     *   NPC who remembers does not count.
     * - place: 1 when the memory happened at the scene's location, 0.5 in another place of the same hold.
     * - emotion: 1 when the memory felt like the mood the NPC last answered in, read with Memory::emotionOf().
     * - importance: the memory's importance.
     * - reinforcement: each distinct active follow-up window adds half the remaining bonus.
     *
     * Without a scene, nothing is read and the rank is the score itself.
     * The holds are read, in one query, when the scene has a location.
     *
     * @param array<int, array<string, mixed>> $scored
     * @return array<int, array<string, mixed>>
     */
    private static function withRank(array $scored, ?MemoryRecallQuery $scene, int $characterId): array
    {
        if ($scored === [] || $scene === null) {
            $none = array_fill_keys(array_keys(self::BONUS_WEIGHTS), 0.0);

            return array_map(static fn (array $memory): array => $memory + ['bonuses' => $none, 'rank' => $memory['score']], $scored);
        }

        $mood = Memory::emotionOf($scene->currentMood);
        $others = array_values(array_diff($scene->sceneCharacterIds, [$characterId]));
        // The holds of the scene's place and of the memories' places, in one read.
        $holds = $scene->locationId === null ? [] : Location::findHoldIds(array_values(array_unique(
            [$scene->locationId, ...array_filter(array_column($scored, 'location_id'), 'is_int')]
        )));

        return array_map(static function (array $memory) use ($scene, $mood, $others, $holds): array {
            $importance = max(0.0, min(1.0, $memory['importance']));
            $ageDays = max(0, $scene->gamets - ($memory['reinforced_at'] ?? $memory['gamets'])) / WorldManager::GAMETS_PER_DAY;
            $bonuses = [
                'recency' => 0.5 ** ($ageDays / (self::RECENCY_HALF_LIFE_DAYS * (0.5 + $importance))),
                'people' => 1 - 0.5 ** count(array_intersect($others, $memory['character_ids'])),
                'place' => self::placeBonus($scene->locationId, $memory['location_id'], $holds),
                'emotion' => $mood !== '' && $memory['emotion'] === $mood ? 1.0 : 0.0,
                'importance' => $importance,
                'reinforcement' => 1.0 - 0.5 ** $memory['strength'],
            ];
            $rank = $memory['score'];
            foreach (self::BONUS_WEIGHTS as $bonus => $weight) {
                $rank += $weight * $bonuses[$bonus];
            }

            return $memory + ['bonuses' => $bonuses, 'rank' => $rank];
        }, $scored);
    }

    /**
     * Explicit details in the player's line can rescue a relevant near miss before the reply.
     * Keep the ordinary fallback independent so a bonus cannot make a weak match look decisive.
     */
    private static function applyExplicitCues(array $scored, string $text): array {
        // Do not turn a denied detail into positive evidence.
        if ($scored === [] || preg_match('/\b(?:not|never|no)\b|n[’\x27]t\b/iu', $text)) {
            return $scored;
        }
        $line = mb_strtolower($text);
        preg_match_all('/[\p{L}]+/u', $line, $words);
        $emotions = array_unique(array_filter(array_map(Memory::emotionOf(...), $words[0])));
        $people = [mb_strtolower(PlayerName::configured()) => true];
        foreach ($scored as $key => $memory) {
            if ($memory['score'] < self::BEST_MATCH_FLOOR) {
                continue;
            }
            $emotion = count($emotions) === 1 && in_array($memory['emotion'], $emotions, true);
            $name = trim($memory['location_name']);
            $place = $name !== '' && preg_match('/(?<![\p{L}\p{N}])' . preg_quote($name, '/') . '(?![\p{L}\p{N}])/iu', $line);
            // For unlocated memories only, require both a matching feeling and a tag used as a place.
            if ($memory['location_id'] === null && $emotion) {
                foreach (explode(',', $memory['tags']) as $tag) {
                    $tag = trim($tag);
                    $pattern = '/\b(?:at|in|near|inside) (?:the )?' . preg_quote($tag, '/') . '\b/iu';
                    if (mb_strlen($tag) >= 4 && preg_match($pattern, $line) && preg_match($pattern, $memory['text'])) {
                        // "Angry at Lydia" names a person. Check each plausible tag only once per search.
                        $keyName = mb_strtolower($tag);
                        $people[$keyName] ??= NpcDAO::listNames($tag, true, 1, 0) !== [];
                        if (!$people[$keyName]) {
                            $place = true;
                            break;
                        }
                    }
                }
            }
            $bonus = self::EXPLICIT_CUE * ((int) $emotion + (int) $place) + ($emotion && $place ? self::BOTH_CUES : 0.0);
            $score = min(1.0, $memory['score'] + $bonus);
            $scored[$key]['rank'] += $score - $memory['score'];
            $scored[$key]['score'] = $score;
            $scored[$key]['passes'] = $memory['passes'] || $score >= $memory['threshold'];
            $scored[$key]['passed_by'] ??= $scored[$key]['passes'] ? 'cue' : null;
        }

        return $scored;
    }

    /**
     * Returns how close a memory's place is to the scene's: 1 for the same location, 0.5 for the same hold, else 0.
     *
     * @param array<int, int|null> $holds The hold of each known location, by location ID.
     */
    private static function placeBonus(?int $sceneLocationId, ?int $memoryLocationId, array $holds): float
    {
        if ($sceneLocationId === null || $memoryLocationId === null) {
            return 0.0;
        }
        if ($sceneLocationId === $memoryLocationId) {
            return 1.0;
        }
        $sceneHold = $holds[$sceneLocationId] ?? null;

        return $sceneHold !== null && $sceneHold === ($holds[$memoryLocationId] ?? null) ? self::SAME_HOLD_BONUS : 0.0;
    }

    /**
     * Returns the names every memory of this NPC tends to contain: its own and the player's.
     *
     * @return array<int, string>
     */
    private static function namesOf(int $characterId): array
    {
        return array_values(array_filter([Npc::findByCharacterId($characterId)?->getCanonicalName() ?? '', PlayerName::configured()]));
    }

    /**
     * Returns the memories of a search that reach their threshold, best rank first, and logs the best candidates.
     *
     * @param array<int, float>|null $embedding
     * @param array<int, int> $excludeIds
     * @param MemoryRecallQuery|null $scene What the passing memories are ordered for; null orders by score alone.
     * @return array<int, array{id: int, text: string, gamets: int, score: float}>
     */
    private function bestMatches(
        string $playthroughId,
        int $characterId,
        int $newestGamets,
        string $text,
        ?array $embedding,
        float $hybridThreshold,
        array $excludeIds,
        ?MemoryRecallQuery $scene = null
    ): array {
        $scored = $this->scoreCandidates(
            $playthroughId, $characterId, $newestGamets, $text, $embedding, $hybridThreshold, $excludeIds, $scene
        );
        self::logScores($characterId, $text, $scored);

        return array_values(array_map(
            static fn (array $memory): array => [
                'id' => $memory['id'],
                'text' => $memory['text'],
                'gamets' => $memory['gamets'],
                'score' => $memory['score'],
            ],
            array_filter($scored, static fn (array $memory): bool => $memory['passes'])
        ));
    }

    /**
     * Turns a line into a full-text query that matches any of its meaningful words: "dragon:* | watchtower:*".
     *
     * A conversational line rarely contains every word of a memory, so the
     * words are joined with OR; the rank then prefers memories with more of
     * them. Words of PREFIX_MIN_LENGTH letters or more also match longer
     * words with either the English or the language-neutral index. Common
     * words and the words of $names are left out. Only letters and digits
     * are kept, so the query is always valid.
     *
     * @param array<int, string> $names
     */
    public static function textQuery(string $text, array $names = []): string
    {
        preg_match_all('/[\p{L}\p{N}]{3,}/u', mb_strtolower($text), $matches);
        preg_match_all('/[\p{L}\p{N}]+/u', mb_strtolower(implode(' ', $names)), $nameWords);
        $words = array_diff(array_unique($matches[0]), self::STOP_WORDS, $nameWords[0]);
        $terms = array_map(
            static fn (string $word): string => mb_strlen($word) >= self::PREFIX_MIN_LENGTH ? "{$word}:*" : $word,
            array_slice(array_values($words), 0, self::MAX_QUERY_WORDS)
        );

        return implode(' | ', $terms);
    }

    /**
     * Logs the five best candidates of a search with their signals.
     *
     * @param array<int, array<string, mixed>> $scored
     */
    private static function logScores(int $characterId, string $text, array $scored): void
    {
        $lines = array_map(static fn (array $memory): string => sprintf(
            '#%d score=%.3f/%.2f rank=%.3f sim=%s fts=%.3f %s',
            $memory['id'],
            $memory['score'],
            $memory['threshold'],
            $memory['rank'],
            $memory['similarity'] === null ? '-' : sprintf('%.3f', $memory['similarity']),
            $memory['text_rank'],
            mb_substr($memory['text'], 0, 60)
        ), array_slice($scored, 0, 5));
        Logger::log(Logger::DEBUG, 'MemoryManager', "Search for NPC {$characterId}: " . mb_substr($text, 0, 80)
            . ($lines === [] ? ' -> no candidates' : "\n  " . implode("\n  ", $lines)));
    }
}
