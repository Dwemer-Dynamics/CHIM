<?php

/**
 * Keeps each NPC's middle-term memory: a running summary of the long-term memories it remembers, with an LLM.
 *
 * The summaries live in core_npc.extended_data.middle_term_memory, keyed by
 * the gamets of the last memory each one includes, and the newest
 * MIDDLE_TERM_KEEP are kept. Because they are part of the NPC row, loading a
 * save restores them with the rest of the NPC. The newest key is the
 * worker's only progress: the next summary reads the memories after it.
 * Middle-term memory is on unless an explicit false is stored globally,
 * on the NPC defaults profile, on the NPC's profile, or on the NPC.
 * A stored memory.middle_term.llm_enabled value is ignored. Connector 0
 * leaves the worker idle and keeps that assignment.
 */
declare(strict_types=1);

namespace Chim\Workers\MiddleTerm;

use Chim\Managers\PromptManager\PromptTokenLimits;
use Chim\Managers\PromptManager\PromptWording;
use Chim\Core\Entities\System\Memory;
use Chim\Core\Entities\System\Npc;
use Chim\Core\Entities\System\Playthrough;
use Chim\Core\Entities\System\WorkerUnit;
use Chim\Lib\Logger;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\PluginManager\Api\TurnKind;
use Chim\Managers\PluginManager\DialogueTurnHooks;
use Chim\Managers\WorldManager\WorldManager;
use Chim\Workers\LlmTextCompletion;
use Chim\Workers\TextCompletion;
use Chim\Workers\WorkerInterface;
use Chim\Workers\WorkerLimits;
use Chim\Workers\WorkerReport;
use RuntimeException;
use Throwable;

final class MiddleTermMemoryWorker implements WorkerInterface
{
    public const NAME = 'middle-term';

    // Memories read for one summary, as in the old system.
    private const MAX_MEMORIES = 100;
    // NPCs considered per run; the rest wait for the next run.
    private const MAX_CANDIDATES = 200;

    /**
     * Uses the given completion, or else memory.middle_term.llm_connector_id, or else the large background model when that row is empty. A stored 0 stays off.
     *
     */
    public function __construct(
        private readonly ConfigManager $config = new ConfigManager(),
        private readonly ?TextCompletion $completion = null,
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
        return "Updates each enabled NPC's recollections from the long-term memories it remembers (LLM).";
    }

    /**
     * Counts the NPCs whose middle-term memory is due and not waiting to retry.
     */
    public function pendingUnits(): int
    {
        $playthroughId = Playthrough::findActiveId();

        return $playthroughId === null ? 0 : count($this->candidates($playthroughId, Playthrough::captureWorkerControl()));
    }

    /**
     * Updates due NPCs, the one waiting longest first, until none is left or a limit is reached.
     *
     * Each NPC's inputs are captured with the raw timeline control values in
     * one short transaction, the completion runs with no transaction or row
     * lock held (only the worker's own session lock), and the summary is
     * published only while those control values still hold. When they no
     * longer hold the run stops; the next run recomputes from fresh inputs.
     */
    public function run(WorkerLimits $limits): WorkerReport
    {
        $playthroughId = Playthrough::findActiveId();
        if ($playthroughId === null) {
            return WorkerReport::idle(self::NAME, 'no active playthrough');
        }
        // The candidates reuse this read.
        $settings = $this->settings();
        $completion = $this->completion();
        if ($completion === null) {
            return WorkerReport::idle(self::NAME, 'memory.middle_term.llm_connector_id is off, or it and llm.background.large_connector_id are not set');
        }

        $report = new WorkerReport(self::NAME);
        $attempted = 0;
        $control = Playthrough::captureWorkerControl();
        foreach ($this->candidates($playthroughId, $control, $settings) as $candidate) {
            if ($limits->reached($attempted)) {
                break;
            }
            $characterId = $candidate['character_id'];
            if (!WorkerUnit::tryLock(self::NAME, $characterId)) {
                $report->unitsSkipped++;
                continue;
            }
            $attempted++;
            $unitKey = "npc:{$characterId}";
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
                Logger::log(Logger::ERROR, 'MiddleTermMemoryWorker', "{$candidate['name']} ({$unitKey}) failed: {$exception->getMessage()}");
                if ($recorded['outcome'] !== Playthrough::ACCEPTED) {
                    // The failure belongs to an older load (or the capture itself failed); it sets no retry delay.
                    break;
                }
            } finally {
                WorkerUnit::unlock(self::NAME, $characterId);
            }
        }

        return $report->finish(count($this->candidates($playthroughId, Playthrough::captureWorkerControl())));
    }

    /**
     * Returns the due NPCs that are not waiting to retry after a failure.
     *
     * @param array<string, mixed> $control The captured control values (control_revision and playthrough_id).
     * @param array<string, mixed>|null $settings What settings() returned, when already read; null reads them.
     * @return array<int, array{character_id: int, name: string, cursor: int, pending: int}>
     */
    private function candidates(string $playthroughId, array $control, ?array $settings = null): array
    {
        $settings ??= $this->settings();
        $waiting = WorkerUnit::findWaitingKeys(self::NAME);

        return array_values(array_filter(
            Memory::findMiddleTermCandidates(
                $playthroughId,
                $settings['enabled'],
                $settings['min_new'],
                $settings['min_first'],
                self::MAX_CANDIDATES,
                $control
            ),
            static fn (array $candidate): bool => !in_array("npc:{$candidate['character_id']}", $waiting, true)
        ));
    }

    /**
     * Captures the raw control values with one NPC's inputs in one short shared-control transaction.
     *
     * The input is null when the NPC no longer qualifies; otherwise it holds
     * the chosen endpoint and NPC values (Npc::captureMiddleTermWork()), the
     * memories after its cursor as plain values, and the global settings used,
     * read from the table inside the transaction (settings()).
     *
     * @param array{character_id: int, name: string, cursor: int, pending: int} $candidate
     * @return array<string, mixed>
     */
    private function capture(array $candidate): array
    {
        return Playthrough::captureWorkerControl(function (array $control) use ($candidate): array|null {
            if ($control['playthrough_id'] === null) {
                return null;
            }
            $settings = $this->settings();
            $work = Npc::captureMiddleTermWork($control, $candidate['character_id'], $settings['enabled'], $candidate['cursor']);
            if ($work === null) {
                return null;
            }

            return $work + [
                'memories' => $this->memoriesAfter((string) $control['playthrough_id'], $candidate['character_id'], $work['cursor']),
                'settings' => $settings,
                'min_new' => $settings['min_new'],
                'min_first' => $settings['min_first'],
                'keep' => $settings['keep'],
            ];
        });
    }

    /**
     * Writes one new summary for an NPC from its capture; false when it moved on, null when the load changed.
     *
     * The completion runs with no transaction open. The summary is published,
     * and the unit's retry state cleared, in one guarded transaction where the
     * captured control values still hold, the global settings read there
     * from the table are the captured ones, and Npc::commitMiddleTermWork()
     * finds the same endpoint, NPC values, cursor and memories.
     *
     * @param array<string, mixed> $capture What capture() returned.
     * @throws RuntimeException When the answer is empty.
     */
    private function update(array $capture, TextCompletion $completion): ?bool
    {
        $work = $capture['input'];
        if ($work === null) {
            return false;
        }
        $playthroughId = (string) $capture['playthrough_id'];
        $characterId = $work['endpoint']['character_id'];
        $summaries = $work['summaries'];
        $cursor = $work['cursor'];
        $memories = $work['memories'];
        if (count($memories) < ($cursor < 0 ? $work['min_first'] : $work['min_new'])) {
            return false;
        }

        $history = '';
        foreach ($memories as $memory) {
            $clock = WorldManager::clock($memory['gamets']);
            $history .= "===\nMemory entry, date {$clock['date']}, {$clock['time']}\n" . trim($memory['text']) . "\n\n";
        }
        $values = ['{{npc}}' => $work['name']];
        $messages = [['role' => 'system', 'content' => PromptWording::worker('middle_term_memory', $this->template('system'), $values)]];
        if ($summaries !== []) {
            $messages[] = ['role' => 'user', 'content' => "# Previous Context History Summary:\n" . end($summaries)];
        }
        $messages[] = ['role' => 'user', 'content' => "# Context History\n{$history}"];
        $messages[] = ['role' => 'user', 'content' => strtr(PromptWording::worker('middle_term_request', $this->template('request')), $values)];
        // Plugins that name the memory_summary turn kind add prompt text and filter the messages.
        $messages = (new DialogueTurnHooks(
            TurnKind::MEMORY_SUMMARY, $playthroughId, (int) $memories[count($memories) - 1]['gamets'], (int) $characterId, (string) $work['name']
        ))->prompt("npc:{$characterId}", $messages);

        $answer = trim($completion->complete($messages, false, [
            'purpose' => 'worker.' . self::NAME,
            'request_id' => "npc:{$characterId}",
        ]));
        if ($answer === '') {
            throw new RuntimeException('The LLM answer is empty.');
        }

        $summaries[$memories[count($memories) - 1]['gamets']] = $answer;
        ksort($summaries);
        $summaries = array_slice($summaries, -$work['keep'], null, true);

        $published = Playthrough::withCurrentWorkerCapture($capture, function () use ($capture, $work, $memories, $summaries, $playthroughId, $characterId, $cursor): bool {
            $settings = $this->settings();
            $written = $settings === $work['settings'] && Npc::commitMiddleTermWork(
                $capture,
                $work,
                $memories,
                fn (): array => $this->memoriesAfter($playthroughId, $characterId, $cursor),
                $settings['enabled'],
                $summaries
            );
            if ($written) {
                WorkerUnit::clear(self::NAME, "npc:{$characterId}");
            }

            return $written;
        });
        if ($published['outcome'] !== Playthrough::ACCEPTED) {
            return null;
        }

        return $published['result'];
    }

    /**
     * Returns up to MAX_MEMORIES memories the NPC remembers after the cursor, oldest first.
     *
     * While that NPC's individual memory bank is on, shared context summaries
     * are left out and the NPC's own bank rows are read instead. Diary, letter
     * and other sources stay on their existing visibility. The bank flag is
     * the NPC's alone and does not follow the middle-term switch.
     *
     * The summary's key is the gamets of its last memory, and every memory
     * at or before that key counts as included. So when the list is cut in
     * the middle of memories sharing one game time, those are left for the
     * next summary, unless they are all there is. They are returned as plain
     * values (ID, gamets, text), which is what the capture and the
     * publication compare.
     *
     * @return list<array{id: int, gamets: int, text: string}>
     */
    private function memoriesAfter(string $playthroughId, int $characterId, int $cursor): array
    {
        $memories = Memory::findRememberedAfter($playthroughId, $characterId, $cursor, self::MAX_MEMORIES + 1, true);
        if (count($memories) > self::MAX_MEMORIES) {
            $cutAt = $memories[self::MAX_MEMORIES]->getGamets();
            $complete = array_values(array_filter(
                array_slice($memories, 0, self::MAX_MEMORIES),
                static fn (Memory $memory): bool => $memory->getGamets() !== $cutAt
            ));
            $memories = $complete === [] ? array_slice($memories, 0, self::MAX_MEMORIES) : $complete;
        }

        return array_map(
            static fn (Memory $memory): array => ['id' => (int) $memory->getId(), 'gamets' => $memory->getGamets(), 'text' => $memory->getText()],
            $memories
        );
    }

    /**
     * Returns the global middle-term settings, read from the table and held until the transaction ends (ConfigManager::getLocked()).
     *
     * min_new is how many new memories an NPC with a summary needs before
     * the next one, min_first how many it needs for its first summary: half
     * the usual. The Global switch defaults to enabled.
     *
     * @return array{enabled: bool, min_new: int, min_first: int, keep: int}
     */
    private function settings(): array
    {
        [$enabled, $minNew, $keep] = $this->config->getLocked(
            ConfigManager::MIDDLE_TERM_ENABLED,
            ConfigManager::MIDDLE_TERM_MIN_MEMORIES,
            ConfigManager::MIDDLE_TERM_KEEP
        );

        return ['enabled' => $enabled === true, 'min_new' => (int) $minNew, 'min_first' => max(1, intdiv((int) $minNew, 2)), 'keep' => (int) $keep];
    }

    /**
     * Returns the completion to use, or null when no connector is configured.
     */
    private function completion(): ?TextCompletion
    {
        if ($this->completion !== null) {
            return $this->completion;
        }
        // A stored connector wins, and a stored 0 stays off. An empty row uses the large background model.
        $connectorId = ConfigManager::resolveTaskConnector(
            ConfigManager::MIDDLE_TERM_LLM_CONNECTOR_ID,
            ConfigManager::LLM_BACKGROUND_LARGE
        )['connector_id'];

        return $connectorId === null ? null : new LlmTextCompletion($connectorId, ['max_tokens' => PromptTokenLimits::get('middle_term_memory')]);
    }

    /**
     * Reads one of the worker's prompt templates.
     *
     * @throws RuntimeException When the template file is missing.
     */
    private function template(string $name): string
    {
        $text = @file_get_contents("{$this->templateDirectory}/{$name}.txt");
        if ($text === false) {
            throw new RuntimeException("Recollections template '{$name}' is missing.");
        }

        return trim($text);
    }
}
