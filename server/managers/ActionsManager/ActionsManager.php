<?php

/**
 * Describes the core actions offered in NPC dialogue.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

final class ActionsManager implements ActionsManagerInterface
{
    /** The book controls; the same for every NPC. */
    private const ACTIONS = [
        ['name' => 'read_book', 'description' => 'Only when the player asks you to read a specific book aloud. In action_item put 0xXXXXXXXX:BookTitle when you already have that exact form; otherwise put only the title. Do not invent an id or quote the book. The game checks possession.'],
        ['name' => 'resume_reading', 'description' => 'Only when the player explicitly asks you to continue a paused reading.'],
        ['name' => 'stop_reading', 'description' => 'Only when the player explicitly asks you to stop the current reading.'],
    ];

    /**
     * The controls that act on this NPC's paused reading. An ordinary line leaves them off; the dialogue route adds
     * them back when CompanionReading::admit() finds that reading, the only state in which they can do anything.
     */
    public const PAUSED_READING_CONTROLS = ['resume_reading', 'stop_reading'];

    /**
     * Returns the book control an ordinary line offers: read_book. The paused-reading controls join only while
     * that reading exists. Book actions are checked against the current physical listener before execution.
     *
     * @return array<int, array<string, mixed>>
     */
    public function actionsFor(int $characterId): array
    {
        return array_values(array_filter(self::definitions(),
            static fn (array $action): bool => !in_array($action['name'], self::PAUSED_READING_CONTROLS, true)));
    }

    /**
     * Returns the book controls as written into the prompt, without choosing an NPC, for read-only listings.
     *
     * @return array<int, array<string, string>>
     */
    public static function definitions(): array
    {
        return self::ACTIONS;
    }
}
