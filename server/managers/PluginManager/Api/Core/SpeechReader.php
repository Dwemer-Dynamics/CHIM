<?php

/**
 * core()->speech(): reads the newest dialogue lines of the active playthrough that were really spoken.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api\Core;

use Chim\Core\Entities\System\ContextEvent;
use Chim\Core\Entities\System\Npc;
use Chim\Lib\PlayerName;
use InvalidArgumentException;

final class SpeechReader
{
    private const MAX_LIMIT = 100;

    /**
     * Keeps the core service whose active playthrough every read uses.
     *
     * @internal Built by core(); plugins never create it.
     */
    public function __construct(private readonly CoreService $core)
    {
    }

    /**
     * Returns the newest spoken dialogue lines, newest first: the player's and NPCs' lines the game played or heard.
     *
     * $characterId keeps the lines that NPC was present for. speaker is a character id, CoreService::PLAYER, or null
     * when the speaker is not known; the names are the ones the history shows.
     *
     * @return list<array{eventId: int, gamets: int, gametm: int, speaker: int|string|null, speakerName: string|null,
     *     listenerName: string|null, text: string}>
     * @throws InvalidArgumentException When $limit is not 1 to 100.
     */
    public function recent(?int $characterId = null, int $limit = 20): array
    {
        if ($limit < 1 || $limit > self::MAX_LIMIT) {
            throw new InvalidArgumentException('recent() reads 1 to ' . self::MAX_LIMIT . ' lines.');
        }
        $playthrough = $this->core->playthrough();
        if ($playthrough === null) {
            return [];
        }
        $lines = [];
        foreach (ContextEvent::findHappened($playthrough['id'], $playthrough['gamets'], $playthrough['gametm'], null, $limit, ['dialogue'], $characterId) as $event) {
            $payload = $event->getPayload();
            $text = is_string($payload['text'] ?? null) ? trim($payload['text']) : '';
            if ($text === '') {
                continue;
            }
            [$speaker, $speakerName] = self::roleHolder($event, 'speaker', $payload['speaker_name'] ?? null);
            $lines[] = [
                'eventId' => (int) $event->getId(),
                'gamets' => $event->getGamets(),
                'gametm' => $event->getGametm(),
                'speaker' => $speaker,
                'speakerName' => $speakerName,
                'listenerName' => self::roleHolder($event, 'listener', $payload['listener_name'] ?? null)[1],
                'text' => $text,
            ];
        }

        return $lines;
    }

    /**
     * Returns who holds a role in the line, as [character id or CoreService::PLAYER or null, name or null].
     *
     * @return array{0: int|string|null, 1: string|null}
     */
    private static function roleHolder(ContextEvent $event, string $role, mixed $payloadName): array
    {
        $name = is_string($payloadName) && $payloadName !== '' ? $payloadName : null;
        foreach ($event->getCharactersPresent() as $entry) {
            if (!is_array($entry) || ($entry['role'] ?? null) !== $role) {
                continue;
            }
            if (isset($entry['player'])) {
                return [CoreService::PLAYER, $name ?? PlayerName::forDisplay()];
            }
            if (is_int($entry['character_id'] ?? null)) {
                return [$entry['character_id'], $name ?? Npc::findByCharacterId($entry['character_id'])?->getCanonicalName()];
            }
        }

        return [null, $name];
    }
}
