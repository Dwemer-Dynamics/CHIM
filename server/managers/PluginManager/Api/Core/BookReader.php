<?php

/**
 * core()->books(): reads the books, notes and letters the player read in the active playthrough.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api\Core;

use Chim\Core\Entities\System\ContextEvent;
use InvalidArgumentException;

final class BookReader
{
    private const MAX_LIMIT = 50;

    /**
     * Keeps the core service whose active playthrough every read uses.
     *
     * @internal Built by core(); plugins never create it.
     */
    public function __construct(private readonly CoreService $core)
    {
    }

    /**
     * Returns the newest reads, newest first. kind is book or note; readFrom is world or inventory.
     *
     * @return list<array{eventId: int, gamets: int, bookId: int|null, title: string, kind: string, readFrom: string}>
     * @throws InvalidArgumentException When $limit is not 1 to 50.
     */
    public function recent(int $limit = 10): array
    {
        if ($limit < 1 || $limit > self::MAX_LIMIT) {
            throw new InvalidArgumentException('recent() reads 1 to ' . self::MAX_LIMIT . ' books.');
        }
        $playthrough = $this->core->playthrough();
        if ($playthrough === null) {
            return [];
        }

        return array_map(static function (ContextEvent $event): array {
            $payload = $event->getPayload();

            return [
                'eventId' => (int) $event->getId(),
                'gamets' => $event->getGamets(),
                'bookId' => is_int($payload['book_id'] ?? null) ? $payload['book_id'] : null,
                'title' => (string) ($payload['title'] ?? ''),
                'kind' => (string) ($payload['kind'] ?? ''),
                'readFrom' => (string) ($payload['read_from'] ?? ''),
            ];
        }, ContextEvent::findHappened($playthrough['id'], $playthrough['gamets'], $playthrough['gametm'], null, $limit, ['book.read']));
    }
}
