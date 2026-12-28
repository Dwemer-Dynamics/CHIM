<?php

/**
 * Lists the background workers by their command-line name: chim's own, then those of enabled plugins.
 *
 * Plugin workers are named "<plugin id>:<worker name>" and are only
 * loaded when created.
 */
declare(strict_types=1);

namespace Chim\Workers;

use Chim\Managers\PluginManager\PluginHost;
use Chim\Workers\Assistant\AssistantWorker;
use Chim\Workers\AutoPortraits\AutoPortraitsWorker;
use Chim\Workers\BglEnroll\BglEnrollWorker;
use Chim\Workers\BglLetters\BglLettersWorker;
use Chim\Workers\BglLife\BglLifeWorker;
use Chim\Workers\BglTrack\BglTrackWorker;
use Chim\Workers\BiographyAutofill\BiographyAutofillWorker;
use Chim\Workers\DynamicBiography\DynamicBiographyWorker;
use Chim\Workers\NpcPlan\NpcPlanWorker;
use Chim\Workers\NpcSchedule\NpcScheduleWorker;
use Chim\Workers\PluginEvents\PluginEventsWorker;
use Chim\Workers\GameplayOghma\GameplayOghmaWorker;
use Chim\Workers\IndividualMemory\IndividualMemoryWorker;
use Chim\Workers\ItemPictures\ItemPicturesWorker;
use Chim\Workers\MemoryContext\MemoryContextWorker;
use Chim\Workers\MemoryEmbedding\MemoryEmbeddingWorker;
use Chim\Workers\MemorySources\MemorySourcesWorker;
use Chim\Workers\MiddleTerm\MiddleTermMemoryWorker;
use Chim\Workers\QuestAssets\QuestAssetsWorker;
use Chim\Workers\RumorJudge\RumorJudgeWorker;
use Chim\Workers\RumorScanner\RumorScannerWorker;
use Chim\Workers\Sentiments\SentimentWorker;
use Chim\Workers\WaitDiary\WaitDiaryWorker;
use InvalidArgumentException;

final class WorkerRegistry
{
    // Every core worker, by name. A new core worker is added here and nowhere else.
    private const WORKERS = [
        AssistantWorker::NAME => AssistantWorker::class,
        AutoPortraitsWorker::NAME => AutoPortraitsWorker::class,
        BglEnrollWorker::NAME => BglEnrollWorker::class,
        BglLettersWorker::NAME => BglLettersWorker::class,
        BglLifeWorker::NAME => BglLifeWorker::class,
        BglTrackWorker::NAME => BglTrackWorker::class,
        BiographyAutofillWorker::NAME => BiographyAutofillWorker::class,
        DynamicBiographyWorker::NAME => DynamicBiographyWorker::class,
        NpcPlanWorker::NAME => NpcPlanWorker::class,
        NpcScheduleWorker::NAME => NpcScheduleWorker::class,
        PluginEventsWorker::NAME => PluginEventsWorker::class,
        GameplayOghmaWorker::NAME => GameplayOghmaWorker::class,
        IndividualMemoryWorker::NAME => IndividualMemoryWorker::class,
        ItemPicturesWorker::NAME => ItemPicturesWorker::class,
        MemoryContextWorker::NAME => MemoryContextWorker::class,
        MemoryEmbeddingWorker::NAME => MemoryEmbeddingWorker::class,
        MemorySourcesWorker::NAME => MemorySourcesWorker::class,
        MiddleTermMemoryWorker::NAME => MiddleTermMemoryWorker::class,
        QuestAssetsWorker::NAME => QuestAssetsWorker::class,
        RumorJudgeWorker::NAME => RumorJudgeWorker::class,
        RumorScannerWorker::NAME => RumorScannerWorker::class,
        SentimentWorker::NAME => SentimentWorker::class,
        WaitDiaryWorker::NAME => WaitDiaryWorker::class,
    ];

    /**
     * Returns the names of every worker.
     *
     * @return array<int, string>
     */
    public static function names(): array
    {
        return [...array_keys(self::WORKERS), ...PluginHost::shared()->workerNames()];
    }

    /**
     * Creates the worker with this name, with its default settings.
     *
     * @throws InvalidArgumentException When no worker has this name.
     */
    public static function create(string $name): WorkerInterface
    {
        if (isset(self::WORKERS[$name])) {
            $class = self::WORKERS[$name];
            return new $class();
        }

        return PluginHost::shared()->worker($name) ?? throw new InvalidArgumentException(
            "Unknown worker '{$name}'. Known workers: " . implode(', ', self::names()) . '.'
        );
    }
}
