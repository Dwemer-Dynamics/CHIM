<?php

/** One optional Decisions question after a standard Background Life reflection. */
declare(strict_types=1);

namespace Chim\Managers\ScheduleManager;

use Chim\Core\DbManager\Database;
use Chim\Lib\SoftFailure;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\DecisionManager\ChoiceQuestion;
use Chim\Managers\DecisionManager\TypedChoice;
use Chim\Managers\WorldManager\WorldManager;
use Throwable;

final class RoutineReview {
    /** The first successful standard reflection of the game day gets the opportunity. */
    private static function eligible(array $run, ConfigManager $config): bool
    {
        $settings = $config->valuesForCharacterNow($run['character_id'], ConfigManager::SCHEDULE_BACKGROUND,
            ConfigManager::BGL_CONTROL, ConfigManager::BGL_AUTO_ACTIONS);
        if (!$settings[ConfigManager::SCHEDULE_BACKGROUND] || !$settings[ConfigManager::BGL_AUTO_ACTIONS]
            || $settings[ConfigManager::BGL_CONTROL] !== 'drive') {
            return false;
        }
        $time = $run['gamets'];
        $start = $time - (($time % WorldManager::GAMETS_PER_DAY + WorldManager::startOffset()) % WorldManager::GAMETS_PER_DAY);

        return !Database::getEntityManager()->getConnection()->fetchOne(
            "SELECT 1 FROM core_bgl_run WHERE playthrough_id = ? AND character_id = ? AND mode = 'standard'
             AND status = 'done' AND gamets BETWEEN ? AND ? LIMIT 1",
            [$run['playthrough_id'], $run['character_id'], $start, $time]
        );
    }

    /** Freeze the same actor-specific choices used by conversation before generating the reflection. */
    public static function prepare(string $play, int $npc, int $time, ConfigManager $config): ?array {
        try {
            $run = ['character_id' => $npc, 'gamets' => $time, 'playthrough_id' => $play];
            $view = ScheduleManager::offer($play, $npc, $config, SkyrimRoutines::read($play, $npc), $time, 'background');
            $view['review'] = self::eligible($run, $config);
            return $view;
        } catch (Throwable $exception) {
            SoftFailure::log('RoutineReview', 'Reading the NPC timetable', $exception);
            return null;
        }
    }

    /** The regular thought supplies a specific change. Decisions can accept it or keep the existing plan. */
    public static function propose(array $run, array $view, array $result, ConfigManager $config): ?array {
        $change = $result['routine'] ?? null;
        if (!is_array($change) || !is_string($change['action'] ?? null) || !is_string($change['item'] ?? null)) {
            return null;
        }
        try {
            $proposal = ScheduleManager::propose($change['action'], $change['item'], $view, $run['playthrough_id']);
            $connector = $config->decisionConnectorId();
            if (!$proposal || $connector === null) {
                return null;
            }
            $answer = TypedChoice::forDecisionConnector($connector, record: false)->choose(new ChoiceQuestion(
                purpose: 'schedule.review',
                instruction: 'Accept only if the thought clearly supports the requested time and frequency. Keep for a conflicting duty, lost promise or uncertainty.',
                context: ['thought' => mb_substr($result['thought'], 0, 750), 'change' => $change['action'] . ' ' . $change['item'],
                    'timetable' => mb_substr(implode("\n", $view['lines']), 0, 2200)],
                options: [['id' => 'keep', 'description' => 'Keep the current plan.'],
                    ['id' => 'accept', 'description' => 'Make this change.']],
                fallback: 'keep', timeoutMs: 6000
            ));
            return $answer->isFromModel() && $answer->chosen === 'accept' ? $proposal : null;
        } catch (Throwable $exception) {
            SoftFailure::log('RoutineReview', 'Choosing a schedule', $exception);
            return null;
        }
    }

    /** A rejected change must not lose the reflection. The caller holds the current worker capture. */
    public static function apply(array $run, array $change, ConfigManager $config): void {
        try {
            Database::getEntityManager()->getConnection()->transactional(static function () use ($run, $change, $config): void {
                if (self::eligible($run, $config)) {
                    ScheduleManager::apply($run['playthrough_id'], $run['character_id'], $change, 'background', $config);
                }
            });
        } catch (Throwable $exception) {
            SoftFailure::log('RoutineReview', 'Applying a schedule', $exception);
        }
    }
}
