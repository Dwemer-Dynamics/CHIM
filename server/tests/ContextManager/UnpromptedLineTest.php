<?php

/**
 * Tests which model lines an NPC nobody spoke to may say, how recent unprompted lines are formatted as an
 * anti-repetition note, and that spokenUnpromptedLines() reads both player-facing unprompted lines and nearby
 * background conversation openers for the speaking NPC.
 */
declare(strict_types=1);

namespace Chim\Tests\ContextManager;

use Chim\Core\Entities\System\DialogueRequest;
use Chim\Core\Entities\System\Npc;
use Chim\Managers\ContextManager\UnpromptedLine;
use Chim\Managers\ReferenceResolver\LoadOrderSynchronizer;
use Chim\Tests\SaveState\Support\PostgresTestSchema;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class UnpromptedLineTest extends TestCase
{
    private const PLAYTHROUGH = '3f2b8c1e-6a4d-4f7e-9b1a-2c5d8e0f4a77';
    private const OTHER_PLAYTHROUGH = '9a1b2c3d-0000-4000-8000-000000000001';
    private const LYDIA = '000A2C94';
    private const FAENDAL = '0001A695';

    /**
     * A line is spoken whatever its length: a limit here used to silence most comments in the game.
     */
    public function testOnlyAnEmptyLineIsRefused(): void
    {
        $long = trim(str_repeat('That bear put up a fight. You alright over there? ', 10));
        self::assertSame($long, UnpromptedLine::read($long));
        self::assertSame('One two. Three four.', UnpromptedLine::read(" One two.\nThree four. "));
        self::assertNull(UnpromptedLine::read(' ... '));
    }

    /**
     * alreadySaidNote() returns null with no recent lines and otherwise lists each capped line with the anti-repeat rule.
     */
    public function testAlreadySaidNoteListsRecentLinesWithLengthCap(): void
    {
        self::assertNull(UnpromptedLine::alreadySaidNote([]));
        self::assertNull(UnpromptedLine::alreadySaidNote(['   ', "\n"]));

        $long = str_repeat('a', 240);
        $note = UnpromptedLine::alreadySaidNote(["Did you hear\nthat noise?", $long]);
        self::assertNotNull($note);
        self::assertStringContainsString("- Did you hear that noise?\n- " . str_repeat('a', 200), $note);
        self::assertStringNotContainsString(str_repeat('a', 201), $note);
        self::assertStringContainsString('Do not bring up these subjects again or say these lines again. Speak about something else.', $note);
    }

    /**
     * Background openers are read for the opening NPC (listener_character_id), join multi-segment replies in order,
     * share recency with other unprompted lines, and exclude the addressee, non-spoken rows, follow-ups and future saves.
     */
    public function testSpokenUnpromptedLinesIncludesBackgroundOpenersForTheOpeningNpc(): void
    {
        $schema = PostgresTestSchema::create();
        if ($schema === null) {
            $this->markTestSkipped('PostgreSQL test database (CHIM_TEST_DATABASE_URL) is not available.');
        }

        try {
            (new LoadOrderSynchronizer())->synchronize(
                [['name' => 'Skyrim.esm', 'compile_index' => 0]],
                new DateTimeImmutable('2026-12-30 10:00:00')
            );
            $lydiaId = Npc::registerActor(0, 'Lydia', 'skyrim.esm', self::LYDIA, null, null, null, null, null)['character_id'];
            $faendalId = Npc::registerActor(0, 'Faendal', 'skyrim.esm', self::FAENDAL, null, null, null, null, null)['character_id'];

            $insertRequest = static function (
                string $requestId,
                string $type,
                ?string $inputMode,
                string $speakerRid,
                ?string $listenerRid,
                ?int $speakerId,
                ?int $listenerId,
                string $status,
                int $gamets
            ) use ($schema): void {
                $schema->connection->insert('core_dialogue_request', [
                    'request_id' => $requestId,
                    'request_created_at' => '2026-12-30 10:00:00+00',
                    'request_type' => $type,
                    'gamets' => $gamets,
                    'gametm' => 1,
                    'chain_id' => 'chain-' . $requestId,
                    'speaker_rid' => $speakerRid,
                    'listener_rid' => $listenerRid,
                    'speaker_character_id' => $speakerId,
                    'listener_character_id' => $listenerId,
                    'input_mode' => $inputMode,
                    'request_payload' => json_encode(['playthrough_id' => self::PLAYTHROUGH], JSON_THROW_ON_ERROR),
                    'created_at' => '2026-12-30 10:00:00+00',
                    'status' => $status,
                ]);
            };
            $insertEvent = static function (
                string $requestId,
                string $playthroughId,
                int $gamets,
                string $dialogueStatus,
                string $text
            ) use ($schema): void {
                $schema->connection->insert('core_context_event', [
                    'playthrough_id' => $playthroughId,
                    'event_type' => 'dialogue',
                    'gamets' => $gamets,
                    'gametm' => 1,
                    'recorded_at' => '2026-12-30 10:00:01+00',
                    'dialogue_status' => $dialogueStatus,
                    'characters_present' => '[]',
                    'party' => '[]',
                    'payload' => json_encode(['text' => $text], JSON_THROW_ON_ERROR),
                    'request_id' => $requestId,
                    'chain_id' => 'chain-' . $requestId,
                    'context_metadata' => '{}',
                    'updated_at' => '2026-12-30 10:00:02+00',
                ]);
            };

            // 1. Player-facing bored line by Lydia (speaker_character_id = Lydia).
            $insertRequest('req-bored', 'dialogue.npc_bored', 'npc_bored', self::LYDIA, '00000014', $lydiaId, null, 'completed', 100);
            $insertEvent('req-bored', self::PLAYTHROUGH, 100, 'spoken', 'My feet ache from all this marching.');

            // 2. Background opener by Lydia addressed to Faendal, delivered in two spoken segments plus one skipped segment.
            $insertRequest('req-bg-1', 'dialogue.background', null, self::FAENDAL, self::LYDIA, $faendalId, $lydiaId, 'completed', 110);
            $insertEvent('req-bg-1', self::PLAYTHROUGH, 110, 'spoken', 'Faendal, I worry about the bandits on this road.');
            $insertEvent('req-bg-1', self::PLAYTHROUGH, 110, 'spoken', 'Do you think they followed us from Riverwood?');
            $insertEvent('req-bg-1', self::PLAYTHROUGH, 110, 'cancelled', 'Never mind, keep your bow ready.');

            // 3. Rechat follow-up by Lydia in a background exchange: not an opener, so it must not be listed.
            $insertRequest('req-rechat', 'dialogue.rechat', null, self::FAENDAL, self::LYDIA, $faendalId, $lydiaId, 'completed', 115);
            $insertEvent('req-rechat', self::PLAYTHROUGH, 115, 'spoken', 'Good, then we agree.');

            // 4. Cancelled background opener and future-save opener must be excluded.
            $insertRequest('req-bg-cancelled', 'dialogue.background', null, self::FAENDAL, self::LYDIA, $faendalId, $lydiaId, 'cancelled', 120);
            $insertEvent('req-bg-cancelled', self::PLAYTHROUGH, 120, 'spoken', 'Cancelled opener should not appear.');
            $insertRequest('req-bg-future', 'dialogue.background', null, self::FAENDAL, self::LYDIA, $faendalId, $lydiaId, 'completed', 200);
            $insertEvent('req-bg-future', self::PLAYTHROUGH, 200, 'spoken', 'From a loaded-over future save.');

            // 5. Background opener from another playthrough must be excluded.
            $insertRequest('req-bg-other-pt', 'dialogue.background', null, self::FAENDAL, self::LYDIA, $faendalId, $lydiaId, 'completed', 125);
            $insertEvent('req-bg-other-pt', self::OTHER_PLAYTHROUGH, 125, 'spoken', 'Wrong playthrough.');

            // 6. Newer background opener by Lydia addressed to Faendal.
            $insertRequest('req-bg-2', 'dialogue.background', null, self::FAENDAL, self::LYDIA, $faendalId, $lydiaId, 'completed', 130);
            $insertEvent('req-bg-2', self::PLAYTHROUGH, 130, 'spoken', 'The fog is rolling in fast tonight.');

            // Lydia gets both her background openers (multi-segment joined in order) and her bored line, newest first.
            self::assertSame([
                'The fog is rolling in fast tonight.',
                'Faendal, I worry about the bandits on this road. Do you think they followed us from Riverwood?',
                'My feet ache from all this marching.',
            ], DialogueRequest::spokenUnpromptedLines(self::PLAYTHROUGH, $lydiaId, 150, 5));

            // Faendal was only the addressee (speaker_character_id) on Lydia's background openers, never the opener himself.
            self::assertSame([], DialogueRequest::spokenUnpromptedLines(self::PLAYTHROUGH, $faendalId, 150, 5));
        } finally {
            $schema->drop();
        }
    }
}
