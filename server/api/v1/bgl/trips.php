<?php

/**
 * Lists where the scheduled NPCs of the active playthrough are going now, for the Background Life map.
 *
 * GET /api/v1/bgl/trips takes no parameters. Each NPC with an enabled
 * schedule has its current trip, or its next one within
 * ScheduleTrips::UPCOMING_HOURS game hours (see ScheduleTrips::forPlaythrough()
 * for the fields). as_of is the newest game time the server has seen, which can
 * be behind the game. Nothing asks the game or runs a route search: a route
 * line is listed only when it is already in the route cache.
 *
 * Like the other Background Life reads it needs no login, so the page works
 * from another machine that can reach the server.
 *
 *   200  {"type": "bgl.trips", "playthrough_id": string|null, "as_of": {date, time, gamets}|null, "trips": [...]}
 *   400  any query parameter
 *   503  server failure
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\Playthrough;
use Chim\Lib\Logger;
use Chim\Managers\ScheduleManager\ScheduleTrips;

require_once __DIR__ . '/../../../vendor/autoload.php';

try {
    if ($_GET !== []) {
        throw new InvalidArgumentException('bgl/trips takes no parameters.');
    }

    Database::boot();
    $playthroughId = Playthrough::findActiveId();
    $list = $playthroughId === null ? ['as_of' => null, 'trips' => []]
        : (new ScheduleTrips(Database::getEntityManager()->getConnection()))->forPlaythrough($playthroughId);

    header('Cache-Control: no-store');
    sendJsonResponse(200, ['type' => 'bgl.trips', 'playthrough_id' => $playthroughId] + $list);
} catch (InvalidArgumentException $exception) {
    sendJsonResponse(400, ['error' => $exception->getMessage()]);
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'BglApi', $exception->getMessage());
    sendJsonResponse(503, ['error' => 'Service unavailable']);
}
