<?php

/**
 * Keeps each opted-in NPC's dynamic profile: its selected profile fields and "recent developments", rewritten by an LLM from what it lived.
 *
 * The inputs of one update are captured once: the current sheet (evolved
 * values over the authored ones; the backstory marked fixed), the newest
 * middle-term summary, the events the NPC was present for since its last
 * update (ContextManager::recentHistory()),
 * how it feels about the player now (the sentiment block dialogue uses) and the
 * previous recent developments. The events are the lasting lines the NPC
 * was present for, with private types, hidden lines and switched-off context
 * left out. The summary is this NPC's own newest middle-term summary; memory
 * rows, another NPC's summary and private thoughts are not read.
 * On automatic updates the Decisions model may skip fields without evidence
 * of change. One model call per remaining field
 * (templates/field-<field>.txt) answers a new text or UNCHANGED. The new text
 * replaces the old one whole, in the form of the authored one, which is shown
 * with each text field's request, and it never tells what changed: one more
 * call corrects the sentences that do (ChangeWording). Goals answer
 * add, complete or abandon operations and are never deleted. One more call
 * writes the recent developments. The global switch is read again before each
 * call, and turning it off stops the run with nothing written.
 *
 * Everything is published together or not at all: one guarded transaction
 * copies the replaced document for revert, writes the new one into
 * core_npc.extended_data.dynamic_biography and deletes the NPC's queued
 * request. When any answer is unusable nothing is written and the unit waits
 * to retry (core_worker_unit). Authored columns are never written.
 *
 * An NPC takes part when biography.dynamic.enabled is on, its Dynamic profile
 * flag is set, its profile is not locked and it is active with an actor. It is
 * due when "Update profile now" queued it, or when a middle-term summary is
 * newer than the one its last update read or biography.dynamic.min_events
 * new events came, and in both cases biography.dynamic.min_interval_hours
 * game hours passed since its last update. Any update but a "Force update"
 * also needs biography.dynamic.min_update_events new events: with fewer, a
 * summary does not make the NPC due and an "Update profile now" is dropped
 * unanswered, so the model is never asked to evolve a profile from nothing.
 */
declare(strict_types=1);

namespace Chim\Workers\DynamicBiography;

use Chim\Core\Entities\System\BglRun;
use Chim\Core\Entities\System\NpcDynamicBiography;
use Chim\Core\Entities\System\NpcProfileValues;
use Chim\Core\Entities\System\Playthrough;
use Chim\Core\Entities\System\WorkerUnit;
use Chim\Managers\DecisionManager\DecisionBatch;
use Chim\Lib\Logger;
use Chim\Lib\PlayerName;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\SentimentManager\SentimentManager;
use Chim\Managers\ContextManager\CommentHistory;
use Chim\Managers\ContextManager\ContextEventType;
use Chim\Managers\ContextManager\ContextManager;
use Chim\Managers\ContextManager\DialogueContextRequest;
use Chim\Managers\PluginManager\Api\TurnKind;
use Chim\Managers\PluginManager\DialogueTurnHooks;
use Chim\Managers\PromptManager\PromptTemplateCatalog;
use Chim\Managers\PromptManager\PromptTokenLimits;
use Chim\Managers\PromptManager\PromptWording;
use Chim\Managers\WorldManager\WorldManager;
use Chim\Workers\LlmTextCompletion;
use Chim\Workers\TextCompletion;
use Chim\Workers\WorkerInterface;
use Chim\Workers\WorkerLimits;
use Chim\Workers\WorkerReport;
use RuntimeException;
use Throwable;

final class DynamicBiographyWorker implements WorkerInterface
{
    public const NAME = 'dynamic-biography';
    // The answer of a field call that keeps the current value.
    public const UNCHANGED = 'UNCHANGED';
    // The request_id suffix of the recent developments call.
    public const RECENT_DEVELOPMENTS = 'recent_developments';

    // Background decisions can wait longer than a player-facing choice.
    private const DECISION_TIMEOUT_SECONDS = 5.0;

    // NPCs considered per run; the rest wait for the next run.
    private const MAX_CANDIDATES = 200;
    // Labels the model reads for each field, in sheet order.
    private const LABELS = [
        'core' => 'Core identity',
        'personality' => 'Personality',
        'occupation' => 'Occupation',
        'appearance' => 'Appearance',
        'speechstyle' => 'Speech style',
        'goals' => 'Goals',
    ];

    // Each choice concerns just one field. Recent developments always gets its own writing pass.
    private const UPDATE_CRITERIA = [
        'personality' => 'Lasting change to traits, values, trust or how they treat people. Repeated patterns count, single moods do not.',
        'occupation' => 'Lasting change to job, standing at work or assigned duties. Ignore temporary tasks.',
        'speechstyle' => 'Established change to recurring vocabulary, address, accent or speaking habits. Ignore isolated quotes.',
        'goals' => 'An explicit new personal ambition, completion or abandonment of a listed goal. Ignore routine tasks and progress alone.',
        'appearance' => 'Lasting visible physical or habitual clothing change. Ignore temporary clothing.',
        'core' => 'Change in defining identity, allegiance or fundamental status. Routine job promotions alone do not count.',
    ];

    // Event types whose text somebody says.
    private const SPOKEN_TYPES = ['dialogue', 'ambient_dialogue', 'menu_dialogue'];

    /**
     * Uses the given completion, or else the large background model, or else llm.character_connector_id.
     */
    public function __construct(
        private readonly ConfigManager $config = new ConfigManager(),
        private readonly ?TextCompletion $completion = null,
        private readonly ?ContextManager $context = null,
        private readonly string $templateDirectory = __DIR__ . '/templates'
    ) {
    }

    /**
     * Returns the worker's command-line name.
     */
    public function name(): string
    {
        return self::NAME;
    }

    /**
     * Describes the worker for "bin/worker.php list".
     */
    public function description(): string
    {
        return 'Updates the selected profile fields and recent developments of NPCs with a dynamic profile from what they lived (LLM); the backstory is never changed.';
    }

    /**
     * Counts the NPCs whose dynamic profile is due and not waiting to retry.
     */
    public function pendingUnits(): int
    {
        $playthroughId = Playthrough::findActiveId();

        return $playthroughId === null ? 0 : count($this->candidates($playthroughId));
    }

    /**
     * Updates due NPCs, queued requests first, until none is left or a limit is reached.
     *
     * Each NPC's inputs are captured with the timeline control values in one
     * short transaction, the model calls run with no transaction or row lock
     * held, and the result is published only while those control values
     * still hold. When they no longer hold, or the switch was turned off,
     * the run stops and the next run starts from fresh inputs.
     */
    public function run(WorkerLimits $limits): WorkerReport
    {
        $playthroughId = Playthrough::findActiveId();
        if ($playthroughId === null) {
            return WorkerReport::idle(self::NAME, 'no active playthrough');
        }
        if (!$this->settings()['enabled']) {
            return WorkerReport::idle(self::NAME, 'biography.dynamic.enabled is off');
        }
        $completion = $this->completion();
        if ($completion === null) {
            return WorkerReport::idle(self::NAME, 'llm.background.large_connector_id and llm.character_connector_id are not set');
        }

        $report = new WorkerReport(self::NAME);
        $attempted = 0;
        foreach ($this->candidates($playthroughId) as $candidate) {
            if ($limits->reached($attempted)) {
                break;
            }
            $characterId = $candidate['character_id'];
            if (!WorkerUnit::tryLock(self::NAME, $characterId)) {
                $report->unitsSkipped++;
                continue;
            }
            $unitKey = "npc:{$characterId}";
            if ($this->tooFewEvents($candidate)) {
                // An "Update profile now" asked before enough happened: it is answered by nothing, so nothing is invented.
                NpcDynamicBiography::dropUnforcedRequest($characterId, $playthroughId);
                WorkerUnit::unlock(self::NAME, $characterId);
                Logger::log(Logger::INFO, 'DynamicBiographyWorker', "{$candidate['name']} ({$unitKey}) skipped: {$candidate['pending']} new events, "
                    . $this->settings()['min_update_events'] . ' needed; use Force update to update anyway');
                $report->unitsSkipped++;
                continue;
            }
            $attempted++;
            $capture = null;
            try {
                $capture = $this->capture($candidate);
                if ($capture['playthrough_id'] !== $playthroughId) {
                    // Another playthrough or load is current now: stop, the next run starts fresh.
                    $report->unitsSkipped++;
                    break;
                }
                $outcome = $this->update($capture, $completion);
                if ($outcome === null) {
                    $report->unitsSkipped++;
                    break;
                }
                if ($outcome) {
                    $report->unitsDone++;
                } else {
                    $report->unitsSkipped++;
                }
            } catch (\Chim\Drivers\Llm\Exception\ModelDeferred) {
                return $report->deferred();
            } catch (Throwable $exception) {
                $recorded = $capture === null ? ['outcome' => Playthrough::REJECTED] : Playthrough::withCurrentWorkerCapture(
                    $capture,
                    static fn () => WorkerUnit::recordFailure(self::NAME, $unitKey, $exception->getMessage())
                );
                $report->addFailure($unitKey, $exception->getMessage());
                Logger::log(Logger::ERROR, 'DynamicBiographyWorker', "{$candidate['name']} ({$unitKey}) failed: {$exception->getMessage()}");
                if ($recorded['outcome'] !== Playthrough::ACCEPTED) {
                    // The failure belongs to an older load (or the capture itself failed); it sets no retry delay.
                    break;
                }
            } finally {
                WorkerUnit::unlock(self::NAME, $characterId);
            }
        }

        return $report->finish(count($this->candidates($playthroughId)));
    }

    /**
     * Returns the due NPCs that are not waiting to retry after a failure; none while the feature is off.
     *
     * @return list<array{character_id: int, name: string, requested: bool, forced: bool, pending: int}>
     */
    private function candidates(string $playthroughId): array
    {
        $settings = $this->settings();
        $moment = BglRun::findNewestMoment($playthroughId);
        if (!$settings['enabled'] || $moment === null) {
            return [];
        }
        $waiting = WorkerUnit::findWaitingKeys(self::NAME);

        return array_values(array_filter(
            NpcDynamicBiography::findCandidates(
                $playthroughId,
                $moment['gamets'],
                $settings['min_events'],
                $settings['min_update_events'],
                self::intervalGamets($settings['min_interval_hours']),
                self::MAX_CANDIDATES
            ),
            static fn (array $candidate): bool => !in_array("npc:{$candidate['character_id']}", $waiting, true)
        ));
    }

    /**
     * Captures the timeline control values with one NPC's inputs in one short transaction.
     *
     * The input is null when the feature was switched off, nothing is
     * recorded yet or the NPC no longer qualifies. Otherwise it holds the
     * NPC's captured values ("work"), the events since its last update, its
     * feelings toward the player, the game moment now and the settings used.
     *
     * @param array{character_id: int, name: string, requested: bool, forced: bool, pending: int} $candidate
     * @return array<string, mixed>
     */
    private function capture(array $candidate): array
    {
        return Playthrough::captureWorkerControl(function (array $control) use ($candidate): ?array {
            $settings = $this->settings();
            if ($control['playthrough_id'] === null || !$settings['enabled']) {
                return null;
            }
            $playthroughId = (string) $control['playthrough_id'];
            $moment = BglRun::findNewestMoment($playthroughId);
            $work = $moment === null ? null : NpcDynamicBiography::captureWork($candidate['character_id'], $playthroughId);
            if ($work === null) {
                return null;
            }

            return [
                'work' => $work,
                'events' => $this->eventsAfter($playthroughId, $work['character_id'], $moment, $work['document']['event_gamets'], $settings),
                'player' => $this->playerAttitude($playthroughId, $work['character_id'], (int) $moment['gamets'], (string) $work['name']),
                'moment' => $moment,
                'settings' => $settings,
            ];
        });
    }

    /**
     * Writes one new dynamic profile from its capture; false when it no longer qualifies, null when stale or switched off.
     *
     * One call per selected field, then one for the recent developments, all
     * with no transaction open. Any unusable answer throws, so nothing is
     * written. The document is published, the replaced one copied and the
     * unit's retry state cleared, in one guarded transaction where the
     * captured control values still hold, the settings read there are the
     * captured ones, and NpcDynamicBiography::commitWork() finds the NPC as
     * captured.
     *
     * @param array<string, mixed> $capture What capture() returned.
     * @throws RuntimeException When an answer is empty, too long or not what was asked.
     */
    private function update(array $capture, TextCompletion $completion): ?bool
    {
        $input = $capture['input'];
        if ($input === null) {
            return false;
        }
        $work = $input['work'];
        $characterId = $work['character_id'];
        $current = $this->currentValues($work);
        $profile = $work['document']['profile'];
        $values = ['{{npc}}' => $work['name']];
        // Log rows newer than this one are the calls of this update; their IDs are kept so the editor can show each prompt.
        $logsBefore = NpcDynamicBiography::latestPromptLogId();
        $called = [];
        // Plugins that name the profile_update turn kind add prompt text and filter each call's messages; the
        // request id names the field ("npc:<id>:<field>").
        $turnHooks = new DialogueTurnHooks(
            TurnKind::PROFILE_UPDATE, (string) $capture['playthrough_id'], (int) $input['moment']['gamets'], (int) $characterId, (string) $work['name']
        );

        foreach ($this->fieldsToUpdate($input, $current) as $field) {
            if (!$this->settings()['enabled']) {
                return null;
            }
            $limit = NpcDynamicBiography::maxLengthOf($field);
            $template = $this->fieldTemplate($field);
            if ($field !== 'goals') {
                $written = trim((string) $current[$field]) !== '';
                $template .= "\n" . PromptWording::worker('biography_field_rules', $this->template('field-rules'))
                    . "\n" . $this->template($written ? 'field-unchanged' : 'field-empty');
            }
            $fieldValues = $values + [
                '{{max_characters}}' => (string) $limit,
                '{{max_new_goals}}' => (string) NpcDynamicBiography::MAX_NEW_GOALS,
                '{{unchanged}}' => self::UNCHANGED,
            ];
            $called[] = $field;
            $messages = [
                ...$this->contextMessages($work, $current, $input, $field),
                ...self::fieldMessages($work, $field),
                ['role' => 'user', 'content' => strtr($template, $fieldValues)],
            ];
            $meta = ['purpose' => 'worker.' . self::NAME, 'request_id' => "npc:{$characterId}:{$field}"];
            $messages = $turnHooks->prompt($meta['request_id'], $messages);
            $fieldCompletion = $this->completionFor($field, $completion);
            $answer = $fieldCompletion->complete($messages, $field === 'goals', $meta);
            $next = $field === 'goals'
                ? self::applyGoalOperations($answer, $current['goals'], (int) $input['moment']['gamets'], "npc:{$characterId}")
                : self::parseText($answer, $field, $limit, "npc:{$characterId}");
            if (is_string($next)) {
                $next = $this->withoutChanges($next, self::authoredText($work, $field), $limit, $messages, $fieldValues, $fieldCompletion, $meta);
            }
            if ($next !== null) {
                $profile[$field] = $next;
            } elseif ($field !== 'goals' && isset($profile[$field]) && self::lastText($work, $field) === null) {
                // The model kept the authored text, the only one it was shown: the last text that tells changes goes.
                unset($profile[$field]);
            }
        }

        if (!$this->settings()['enabled']) {
            return null;
        }
        $request = strtr(PromptWording::worker('biography_recent_developments', $this->template('request')), $values + [
            '{{max_characters}}' => (string) NpcDynamicBiography::MAX_TEXT_LENGTH,
            '{{unchanged}}' => self::UNCHANGED,
        ]);
        $requestId = "npc:{$characterId}:" . self::RECENT_DEVELOPMENTS;
        $answer = $completion->complete(
            $turnHooks->prompt($requestId, [...$this->contextMessages($work, $current, $input), ['role' => 'user', 'content' => $request]]),
            false,
            ['purpose' => 'worker.' . self::NAME, 'request_id' => $requestId]
        );
        $text = self::limit(trim(str_replace("\0", '', $answer)));
        if (strtoupper(rtrim($text, '.')) === self::UNCHANGED) {
            // Nothing new to tell: the previous note stays (none stays none), rather than an invented one.
            $text = $work['document']['text'];
        } elseif ($text === '') {
            throw new RuntimeException('The recent developments answer is empty.');
        }

        $playthroughId = (string) $capture['playthrough_id'];
        $updatedGamets = (int) $input['moment']['gamets'];
        $called[] = self::RECENT_DEVELOPMENTS;
        $document = [
            'text' => $text,
            'profile' => (object) $profile,
            'event_gamets' => $updatedGamets,
            'middle_term_key' => $work['middle_term']['key'],
            'updated_gamets' => $updatedGamets,
            // Field (or recent_developments) => its core_llm_request_log row; a call the log did not record is left out.
            'prompts' => (object) NpcDynamicBiography::promptLogIds($characterId, $called, $logsBefore),
        ];
        $published = Playthrough::withCurrentWorkerCapture($capture, function () use ($input, $work, $document, $updatedGamets, $playthroughId, $characterId): bool {
            $written = $this->settings() === $input['settings']
                && NpcDynamicBiography::commitWork($work, $playthroughId, $document, $updatedGamets);
            if ($written) {
                WorkerUnit::clear(self::NAME, "npc:{$characterId}");
            }

            return $written;
        });
        // A load, or an NPC or setting that changed during the calls, makes the answers stale: they are dropped and the run stops.
        if ($published['outcome'] !== Playthrough::ACCEPTED || $published['result'] !== true) {
            return null;
        }

        return true;
    }

    /**
     * Screens the captured evidence once, outside the publication transaction. A manual request or
     * an unavailable decision always keeps every eligible field, including on an oversized request.
     *
     * @param array<string, mixed> $input
     * @param array<string, mixed> $current
     * @return list<string>
     */
    private function fieldsToUpdate(array $input, array $current): array
    {
        $work = $input['work'];
        // Legacy free-text goals cannot take structured operations.
        $fields = array_values(array_intersect($work['fields'], array_keys($current)));
        if ($fields === [] || $work['requested']) {
            return $fields;
        }

        try {
            if ($this->config->get(ConfigManager::DECISIONS_ENABLED) !== true) {
                return $fields;
            }
            $connectorId = $this->config->decisionConnectorId();
            if ($connectorId === null || !$this->settings()['enabled']) {
                return $fields;
            }
            $questions = [];
            foreach ($fields as $field) {
                $questions[$field] = [
                    'instructions' => "Should the biography writer review {$work['name']}'s {$field} based on the new evidence compared with the current profile?",
                    'criteria' => [
                        'update' => self::UPDATE_CRITERIA[$field],
                        'skip' => 'No relevant new evidence for this specific field, or already reflected in it.',
                    ],
                ];
            }
            // Keep every event in order. Omit repeated dates and times only in the decision copy.
            $events = [];
            $lastDate = $lastTime = null;
            foreach ($input['events'] as $line) {
                if (preg_match('/^- (.+?, 4E [0-9]+), ([0-9]+:[0-9]{2} [AP]M): /', $line, $parts) !== 1) {
                    $events[] = $line;
                    $lastDate = $lastTime = null;
                    continue;
                }
                [$prefix, $date, $time] = $parts;
                $stamp = $date !== $lastDate ? "{$date}, {$time}: " : ($time !== $lastTime ? "{$time}: " : '');
                $events[] = $stamp . substr($line, strlen($prefix));
                $lastDate = $date;
                $lastTime = $time;
            }
            $state = json_encode([
                'current_profile' => $current + ['recent' => $work['document']['text']],
                'middle_term_summary' => $work['middle_term']['text'],
                'new_events' => $events,
                'player_attitude' => $input['player'],
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $answers = DecisionBatch::chooseMany($connectorId, $state, $questions, self::DECISION_TIMEOUT_SECONDS, 4096, purpose: 'worker.biography');

            // A tie keeps the writer's opportunity to decide.
            return array_values(array_filter($fields, static fn (string $field): bool => $answers[$field]['update'] >= 0.5));
        } catch (\Chim\Drivers\Llm\Exception\ModelDeferred $busy) {
            throw $busy;
        } catch (Throwable $exception) {
            Logger::log(Logger::INFO, 'DynamicBiographyWorker', 'Reviewing all fields after decision failure: ' . $exception::class);

            return $fields;
        }
    }

    /**
     * Returns a text field's new value with the sentences that tell a change written again by one more call.
     *
     * Only when ChangeWording finds such sentences, and only once: the second
     * answer is used when it is a usable text that tells fewer changes, else
     * the first one stays. Both calls carry the same request_id, so the
     * editor shows the last one, which holds the whole exchange.
     *
     * @param list<array{role: string, content: string}> $messages The messages $text answered.
     * @param array<string, string> $values
     * @param array<string, mixed> $meta
     */
    private function withoutChanges(string $text, string $original, int $limit, array $messages, array $values, TextCompletion $completion, array $meta): string
    {
        $sentences = ChangeWording::sentences($text, $original);
        if ($sentences === [] || !$this->settings()['enabled']) {
            return $text;
        }
        $request = strtr($this->template('field-correction'), $values + ['{{sentences}}' => '- ' . implode("\n- ", $sentences)]);
        $answer = trim(str_replace("\0", '', $completion->complete(
            [...$messages, ['role' => 'assistant', 'content' => $text], ['role' => 'user', 'content' => $request]],
            false,
            $meta
        )));
        $usable = $answer !== '' && strtoupper(rtrim($answer, '.')) !== self::UNCHANGED && mb_strlen($answer, 'UTF-8') <= $limit;
        $left = $usable ? ChangeWording::sentences($answer, $original) : $sentences;
        $better = count($left) < count($sentences);
        Logger::log(Logger::INFO, 'DynamicBiographyWorker', "Warning: {$meta['request_id']} told changes in " . count($sentences) . ' sentences, '
            . ($better ? count($left) . ' after the correction' : 'and the correction did not help'));

        return $better ? $answer : $text;
    }

    /**
     * Returns the text an author wrote for a field, or '' for none and for goals, which are not free text.
     *
     * @param array<string, mixed> $work
     */
    private static function authoredText(array $work, string $field): string
    {
        $authored = $field === 'goals' ? null : $work['authored'][NpcDynamicBiography::COLUMNS[$field]];

        return is_string($authored) ? trim($authored) : '';
    }

    /**
     * Returns a field's last evolved text as its call shows it, or null without one or when it must not be shown.
     *
     * A last text that tells changes is left out when there is an authored
     * one: the model copies that wording, and what the NPC lived is in the
     * summary and the events anyway.
     *
     * @param array<string, mixed> $work
     */
    private static function lastText(array $work, string $field): ?string
    {
        $last = $work['document']['profile'][$field] ?? null;
        $original = self::authoredText($work, $field);

        return is_string($last) && ($original === '' || ChangeWording::sentences($last, $original) === []) ? trim($last) : null;
    }

    /**
     * Returns the messages that show a text field's authored text, the form to follow, and its last evolved text, for facts only.
     *
     * The authored text is shown on every update, so neither the form (rules,
     * lists, example phrases) nor the character drifts away from it, one
     * rewrite after another.
     *
     * @param array<string, mixed> $work
     * @return list<array{role: string, content: string}>
     */
    private static function fieldMessages(array $work, string $field): array
    {
        if ($field === 'goals') {
            return [];
        }
        $label = self::LABELS[$field];
        $original = self::authoredText($work, $field);
        $last = self::lastText($work, $field);
        $messages = [];
        if ($original !== '') {
            $messages[] = ['role' => 'user', 'content' => "# Original \"{$label}\", as its author wrote it: the form to follow\n{$original}"];
        }
        if ($last !== null) {
            $messages[] = ['role' => 'user', 'content' => "# Last \"{$label}\" text: use it for facts about {$work['name']}, never as a model of wording or form\n{$last}"];
        }

        return $messages;
    }

    /**
     * Returns each field's value the update starts from: the evolved one when stored, else the authored one.
     *
     * Goals are a list of {id, status, text}; authored goals still kept as
     * free text, with no evolved list, leave goals out.
     *
     * @param array<string, mixed> $work
     * @return array<string, mixed>
     */
    private function currentValues(array $work): array
    {
        $values = [];
        foreach (NpcDynamicBiography::COLUMNS as $field => $column) {
            if (array_key_exists($field, $work['document']['profile'])) {
                $values[$field] = $work['document']['profile'][$field];
                continue;
            }
            if ($field === 'goals') {
                $goals = is_string($work['authored']['goals']) ? json_decode($work['authored']['goals'], true) : null;
                if ($goals === null || (is_array($goals) && array_is_list($goals))) {
                    $values['goals'] = $goals ?? [];
                }
                continue;
            }
            $values[$field] = is_string($work['authored'][$column]) ? trim($work['authored'][$column]) : '';
        }

        return $values;
    }

    /**
     * Builds the messages every call of one update shares: rules, sheet, summary, player feelings, previous text and events.
     *
     * @param array<string, mixed> $work
     * @param array<string, mixed> $current
     * The sheet leaves out the text of $field, which fieldMessages() shows with its request.
     *
     * @param array<string, mixed> $input
     * @return list<array{role: string, content: string}>
     */
    private function contextMessages(array $work, array $current, array $input, ?string $field = null): array
    {
        $values = ['{{npc}}' => $work['name']];
        $authored = $work['authored'];
        $sheet = '';
        // Facts of the game, so a first text does not have to guess them.
        foreach (['race' => 'Race', 'gender' => 'Gender', 'actor_class' => 'Class'] as $key => $label) {
            $fact = $work['actor'][$key] ?? null;
            $sheet .= is_string($fact) && trim($fact) !== '' ? "{$label}: " . trim($fact) . "
" : '';
        }
        foreach (self::LABELS as $name => $label) {
            if ($name === 'goals') {
                $goals = '';
                foreach (is_array($current['goals'] ?? null) ? $current['goals'] : [] as $goal) {
                    $goals .= "- [{$goal['id']}] ({$goal['status']}) {$goal['text']}\n";
                }
                if ($goals === '' && is_string($authored['goals']) && !array_key_exists('goals', $current)) {
                    $goals = (string) NpcProfileValues::goalsText(json_decode($authored['goals'], true)) . "\n";
                }
                $sheet .= $goals === '' ? "Goals: none\n" : "Goals:\n{$goals}";
                continue;
            }
            $value = is_string($current[$name] ?? null) ? trim($current[$name]) : '';
            $sheet .= "{$label}: " . ($value === '' ? '(not written)' : ($name === $field ? '(given below)' : $value)) . "\n";
        }
        $backstory = trim((string) NpcProfileValues::withExpertise($authored['npc_static_bio'], $authored['skills']));

        $messages = [['role' => 'system', 'content' => PromptWording::worker('dynamic_biography', $this->template('system'), $values)]];
        $messages[] = ['role' => 'user', 'content' => "# Backstory (fixed, never changes)\n" . ($backstory === '' ? 'Nothing is written.' : $backstory)];
        $messages[] = ['role' => 'user', 'content' => "# Current character sheet\n{$sheet}"];
        // Only the summary captured for this NPC. It was written from the memories that NPC may recall.
        if (is_string($work['middle_term']['text']) && trim($work['middle_term']['text']) !== '') {
            $messages[] = ['role' => 'user', 'content' => "# Latest summary of what {$work['name']} remembers\n" . trim($work['middle_term']['text'])];
        }
        // The player first, as dialogue tells it: the feelings the NPC learned toward the player.
        if (is_string($input['player'] ?? null)) {
            $messages[] = ['role' => 'user', 'content' => '# How ' . $work['name'] . ' feels about ' . PlayerName::forDisplay() . " (the player)\n" . $input['player']];
        }
        if ($work['document']['text'] !== '') {
            $messages[] = ['role' => 'user', 'content' => "# Previous recent developments\n{$work['document']['text']}"];
        }
        $few = count($input['events']) < max(1, (int) ($input['settings']['min_update_events'] ?? 1));
        $messages[] = ['role' => 'user', 'content' => "# Events since the last update\n"
            . ($input['events'] === [] ? 'None recorded.' : implode("\n", $input['events']))
            . ($few ? "\n\nVery little is recorded since the last update. Do not fill the gap: change only what the lines above clearly show, and keep everything else as it is." : '')];

        return $messages;
    }

    /**
     * Reads a text field's answer: null for UNCHANGED, else the new value, shortened to $limit characters when it is longer.
     *
     * Models count characters badly, so a somewhat longer answer loses only
     * its last sentences or list lines, which is logged, and not the whole
     * update. One over twice the limit, or without a sentence end to cut at,
     * is not the text that was asked for.
     *
     * @throws RuntimeException When the answer is empty or cannot be shortened.
     */
    private static function parseText(string $answer, string $field, int $limit, string $unitKey): ?string
    {
        $text = trim(str_replace("\0", '', $answer));
        if (strtoupper(rtrim($text, '.')) === self::UNCHANGED) {
            return null;
        }
        if ($text === '') {
            throw new RuntimeException("The '{$field}' answer is empty.");
        }
        $length = mb_strlen($text, 'UTF-8');
        if ($length <= $limit) {
            return $text;
        }
        $short = $length > 2 * $limit ? null : self::shorten($text, $limit);
        if ($short === null) {
            throw new RuntimeException("The '{$field}' answer is longer than {$limit} characters.");
        }
        Logger::log(Logger::INFO, 'DynamicBiographyWorker', "Warning: {$unitKey} '{$field}' answer cut from {$length} to " . mb_strlen($short, 'UTF-8') . ' characters');

        return $short;
    }

    /**
     * Returns the text up to the last sentence or line that ends within $limit characters, or null when none ends in the second half.
     */
    private static function shorten(string $text, int $limit): ?string
    {
        // One more character shows whether a sentence that ends exactly at the limit is complete.
        $cut = mb_substr($text, 0, $limit + 1, 'UTF-8');
        if (preg_match('/^.*(?:[.!?]["”’\')]*(?=\s)|(?=\R))/su', $cut, $match) !== 1) {
            return null;
        }
        $short = rtrim($match[0]);

        return mb_strlen($short, 'UTF-8') >= intdiv($limit, 2) ? $short : null;
    }

    /**
     * Applies a goals answer to the current goals: null for UNCHANGED or no operation, else the new list.
     *
     * The answer is UNCHANGED or a JSON object {"ops": [...]} whose
     * operations are {"op": "add", "text"}, {"op": "complete", "id"} or
     * {"op": "abandon", "id"}. A goal is never removed: completing or
     * abandoning changes the status of an active goal the list holds, and at
     * most MAX_NEW_GOALS goals are added, with new ids, while the list stays
     * within NpcProfileValues::MAX_GOALS. An operation that breaks a rule (an
     * unknown or inactive id, an unknown op, an empty or too long text, an
     * add beyond those limits) is skipped and logged with $unitKey; the
     * others still apply. With no valid operation left, goals are unchanged.
     * The result must be valid goals (NpcProfileValues::validateGoals()).
     *
     * @param list<array{id: string, status: string, text: string}> $goals
     * @return list<array{id: string, status: string, text: string}>|null
     * @throws RuntimeException When the answer is not that JSON object, or the result is still not valid goals.
     */
    private static function applyGoalOperations(string $answer, array $goals, int $gamets, string $unitKey): ?array
    {
        $skip = static function (string $reason) use ($unitKey): void {
            Logger::log(Logger::INFO, 'DynamicBiographyWorker', "Warning: {$unitKey} goals operation skipped: {$reason}");
        };
        $trimmed = trim($answer);
        if (strtoupper(rtrim($trimmed, '.')) === self::UNCHANGED) {
            return null;
        }
        $data = json_decode($trimmed, true);
        if (!is_array($data) || array_keys($data) !== ['ops'] || !is_array($data['ops']) || !array_is_list($data['ops'])) {
            throw new RuntimeException('The goals answer is not {"ops": [...]}.');
        }
        if ($data['ops'] === []) {
            return null;
        }
        $index = [];
        foreach ($goals as $position => $goal) {
            $index[$goal['id']] = $position;
        }
        $added = 0;
        $applied = 0;
        foreach ($data['ops'] as $operation) {
            $op = is_array($operation) ? ($operation['op'] ?? null) : null;
            if ($op === 'add') {
                $text = is_string($operation['text'] ?? null) ? trim($operation['text']) : '';
                if ($text === '' || mb_strlen($text, 'UTF-8') > NpcProfileValues::MAX_GOAL_TEXT_LENGTH) {
                    $skip('an added goal is empty or longer than ' . NpcProfileValues::MAX_GOAL_TEXT_LENGTH . ' characters');
                    continue;
                }
                if ($added >= NpcDynamicBiography::MAX_NEW_GOALS || count($goals) >= NpcProfileValues::MAX_GOALS) {
                    $skip('more than ' . NpcDynamicBiography::MAX_NEW_GOALS . ' new goals, or the list is full');
                    continue;
                }
                $added++;
                $id = 'dyn-' . base_convert((string) $gamets, 10, 36) . "-{$added}";
                while (isset($index[$id])) {
                    $id .= 'x';
                }
                $index[$id] = count($goals);
                $goals[] = ['id' => $id, 'status' => 'active', 'text' => $text];
            } elseif ($op === 'complete' || $op === 'abandon') {
                $id = $operation['id'] ?? null;
                if (!is_string($id) || !isset($index[$id]) || $goals[$index[$id]]['status'] !== 'active') {
                    $skip("'{$op}' names a goal that is not active (" . (is_string($id) ? $id : 'no id') . ')');
                    continue;
                }
                $goals[$index[$id]]['status'] = $op === 'complete' ? 'completed' : 'abandoned';
            } else {
                $skip('unknown operation ' . (is_string($op) ? "'{$op}'" : '(none)'));
                continue;
            }
            $applied++;
        }
        if ($applied === 0) {
            return null;
        }
        try {
            $validated = NpcProfileValues::validateGoals($goals);
        } catch (Throwable $exception) {
            throw new RuntimeException('The goals answer makes invalid goals: ' . $exception->getMessage());
        }

        return is_array($validated) ? $validated : null;
    }

    /**
     * Returns whether a queued request that is not a "Force update" has fewer new events than any update needs.
     *
     * Automatic candidates never do: findCandidates() already requires them.
     *
     * @param array{character_id: int, name: string, requested: bool, forced: bool, pending: int} $candidate
     */
    private function tooFewEvents(array $candidate): bool
    {
        return $candidate['requested'] && !$candidate['forced'] && $candidate['pending'] < $this->settings()['min_update_events'];
    }

    /**
     * Returns how the NPC feels about the player at the game time, as the dialogue prompt says it, or null.
     *
     * Null when sentiments are off for the NPC, nothing was learned yet or the read failed.
     */
    private function playerAttitude(string $playthroughId, int $characterId, int $gamets, string $name): ?string
    {
        try {
            return SentimentManager::promptBlock($this->config, $playthroughId, $characterId, $gamets, $name, PlayerName::forDisplay());
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'DynamicBiographyWorker', "npc:{$characterId} player attitude unavailable: {$exception->getMessage()}");

            return null;
        }
    }

    /**
     * Returns the events the NPC was present for after its last update, oldest first, as text lines.
     *
     * Lines that tell nothing about a person (CommentHistory::isNoise()) are left out.
     * They are read as a dialogue with this NPC reads its history, within
     * biography.dynamic.max_events and biography.dynamic.max_event_tokens.
     * A private type that must never become lasting text is left out, the
     * same set the due-count refuses.
     *
     * @param array{gamets: int, gametm: int} $moment The newest moment of the playthrough.
     * @param array<string, mixed> $settings
     * @return list<string>
     */
    private function eventsAfter(string $playthroughId, int $characterId, array $moment, int $afterGamets, array $settings): array
    {
        $history = ($this->context ?? ContextManager::createDefault())->recentHistory(new DialogueContextRequest(
            $playthroughId,
            $moment['gamets'],
            $moment['gametm'],
            // Twice what the prompt takes, so what is left out below does not use up the room of what matters.
            maxEvents: 2 * $settings['max_events'],
            maxTokens: 2 * $settings['max_event_tokens'],
            maxAge: $afterGamets < 0 ? null : max(0, $moment['gamets'] - $afterGamets),
            npcCharacterId: $characterId,
        ), withoutExpiring: true);
        return self::newestWithin(self::eventLines($history, $afterGamets), $settings['max_events'], $settings['max_event_tokens']);
    }

    /**
     * Turns history lines (ContextManager::recentHistory()) after $afterGamets into dated text lines, oldest first.
     *
     * Private types that must never become lasting text, blank lines and
     * lines that tell nothing about a person (CommentHistory::isNoise()) are
     * left out. Generate biography sends the same lines.
     *
     * @param list<array<string, mixed>> $history
     * @return list<string>
     */
    public static function eventLines(array $history, int $afterGamets = -1): array
    {
        $private = array_map(static fn (ContextEventType $type): string => $type->value, ContextEventType::NEVER_SUMMARIZED);
        $lines = [];
        foreach ($history as $line) {
            if (in_array($line['event_type'] ?? '', $private, true)) {
                continue;
            }
            if ((int) $line['gamets'] <= $afterGamets || !is_string($line['text'] ?? null) || trim($line['text']) === '') {
                continue;
            }
            $text = trim($line['text']);
            $type = (string) ($line['event_type'] ?? '');
            if (CommentHistory::isNoise($type, $text)) {
                continue;
            }
            $clock = WorldManager::clock((int) $line['gamets']);
            $speaker = is_string($line['speaker'] ?? null) ? $line['speaker'] : null;
            if ($speaker === null && in_array($type, self::SPOKEN_TYPES, true)) {
                $speaker = 'Someone';
            }
            $listener = is_string($line['listener'] ?? null) ? " (to {$line['listener']})" : '';
            // What nobody says is told as it is: "Lydia arrived at Whiterun.", without a speaker.
            $lines[] = "- {$clock['date']}, {$clock['time']}: " . ($speaker === null ? '' : "{$speaker}{$listener}: ") . $text;
        }

        return $lines;
    }

    /**
     * Keeps the newest of $lines, at most $maxEvents, that fit $maxTokens at the usual four characters per token; oldest first.
     *
     * @param list<string> $lines
     * @return list<string>
     */
    public static function newestWithin(array $lines, int $maxEvents, int $maxTokens): array
    {
        $kept = [];
        $characters = 0;
        foreach (array_reverse(array_slice($lines, -$maxEvents)) as $line) {
            $characters += mb_strlen($line, 'UTF-8');
            if ($kept !== [] && $characters > 4 * $maxTokens) {
                break;
            }
            $kept[] = $line;
        }

        return array_reverse($kept);
    }

    /**
     * Shortens a text to NpcDynamicBiography::MAX_TEXT_LENGTH characters, ending at a sentence when one ends in the second half.
     */
    private static function limit(string $text): string
    {
        if (mb_strlen($text, 'UTF-8') <= NpcDynamicBiography::MAX_TEXT_LENGTH) {
            return $text;
        }
        $cut = mb_substr($text, 0, NpcDynamicBiography::MAX_TEXT_LENGTH, 'UTF-8');
        $end = max((int) mb_strrpos($cut, '. ', 0, 'UTF-8'), (int) mb_strrpos($cut, ".\n", 0, 'UTF-8'));

        return trim($end >= intdiv(NpcDynamicBiography::MAX_TEXT_LENGTH, 2) ? mb_substr($cut, 0, $end + 1, 'UTF-8') : $cut);
    }

    /**
     * Converts game hours to gamets.
     */
    private static function intervalGamets(int $hours): int
    {
        return intdiv($hours * WorldManager::GAMETS_PER_DAY, 24);
    }

    /**
     * Returns the global settings, read from the table and held until the transaction ends (ConfigManager::getLocked()).
     *
     * @return array{enabled: bool, min_events: int, min_update_events: int, max_events: int, max_event_tokens: int, min_interval_hours: int}
     */
    private function settings(): array
    {
        [$enabled, $minEvents, $minUpdateEvents, $maxEvents, $maxTokens, $interval] = $this->config->getLocked(
            ConfigManager::BIOGRAPHY_DYNAMIC_ENABLED,
            ConfigManager::BIOGRAPHY_DYNAMIC_MIN_EVENTS,
            ConfigManager::BIOGRAPHY_DYNAMIC_MIN_UPDATE_EVENTS,
            ConfigManager::BIOGRAPHY_DYNAMIC_MAX_EVENTS,
            ConfigManager::BIOGRAPHY_DYNAMIC_MAX_EVENT_TOKENS,
            ConfigManager::BIOGRAPHY_DYNAMIC_MIN_INTERVAL_HOURS
        );

        return [
            'enabled' => $enabled === true,
            'min_events' => max(1, (int) $minEvents),
            'min_update_events' => max(0, (int) $minUpdateEvents),
            'max_events' => max(1, (int) $maxEvents),
            'max_event_tokens' => max(1, (int) $maxTokens),
            'min_interval_hours' => max(0, (int) $interval),
        ];
    }

    /**
     * Returns the connector the worker would use, or null when none is configured.
     */
    public static function connectorId(): ?int
    {
        // Dynamic biography has no task override. The workload default precedes its legacy Characters & World fallback.
        $routing = ConfigManager::resolveTaskConnector(null, ConfigManager::LLM_BACKGROUND_LARGE, [ConfigManager::LLM_CHARACTER]);

        return $routing['connector_id'] === null ? null : (int) $routing['connector_id'];
    }

    /**
     * Returns the completion for one field's call: the run's own, except a longer answer budget for personality.
     */
    private function completionFor(string $field, TextCompletion $completion): TextCompletion
    {
        // A completion given by a caller (tests) is used for every call; otherwise personality gets its own token budget.
        if ($this->completion !== null || $field !== 'personality') {
            return $completion;
        }
        $connectorId = self::connectorId();

        return $connectorId === null ? $completion : new LlmTextCompletion($connectorId, ['max_tokens' => PromptTokenLimits::get('biography_field_personality')]);
    }

    /**
     * Returns the completion to use, or null when neither the large background model nor Characters & World is configured.
     */
    private function completion(): ?TextCompletion
    {
        if ($this->completion !== null) {
            return $this->completion;
        }
        $connectorId = self::connectorId();

        return $connectorId === null ? null : new LlmTextCompletion($connectorId, ['max_tokens' => PromptTokenLimits::get('biography_recent_developments')]);
    }

    /**
     * Reads one of the worker's prompt templates.
     *
     * @throws RuntimeException When the template file is missing.
     */
    /**
     * Returns one field's template with its Prompts Manager wording; a field without an editable entry keeps its file.
     */
    private function fieldTemplate(string $field): string
    {
        $id = "biography_field_{$field}";

        return PromptTemplateCatalog::isEditable($id) ? PromptWording::worker($id, $this->template("field-{$field}"))
            : $this->template("field-{$field}");
    }

    private function template(string $name): string
    {
        $text = @file_get_contents("{$this->templateDirectory}/{$name}.txt");
        if ($text === false) {
            throw new RuntimeException("Dynamic biography template '{$name}' is missing.");
        }

        return trim($text);
    }
}
