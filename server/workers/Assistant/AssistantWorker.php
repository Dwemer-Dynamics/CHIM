<?php

/**
 * Moves distro assistant turns through the DwemerDistro assistant (AssistantRelay), outside any web request.
 *
 * One unit is one open turn answered by DwemerDistro. A run makes one pass: it submits queued turns to Core and
 * finishes those Core has answered, then exits; while turns are open it reports more_pending, so the supervisor
 * runs it again two seconds later. The web and game routes wake it at once (WorkerWake). No LLM is called here:
 * Core runs the model and calls CHIM's tools back through the tool route.
 */
declare(strict_types=1);

namespace Chim\Workers\Assistant;

use Chim\Core\Entities\System\AssistantStore;
use Chim\Managers\AssistantManager\AssistantRelay;
use Chim\Workers\WorkerInterface;
use Chim\Workers\WorkerLimits;
use Chim\Workers\WorkerReport;

final class AssistantWorker implements WorkerInterface
{
    public const NAME = AssistantRelay::WORKER;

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
        return 'Hands distro assistant questions to the DwemerDistro assistant and delivers its answers.';
    }

    /**
     * Counts the open turns answered by DwemerDistro.
     */
    public function pendingUnits(): int
    {
        return count(AssistantStore::distroTurns());
    }

    /**
     * Makes one pass over the open turns.
     */
    public function run(WorkerLimits $limits): WorkerReport
    {
        $pass = AssistantRelay::advance();

        return WorkerReport::waiting(self::NAME, $pass['done'], $pass['open']);
    }
}
