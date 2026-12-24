<?php

/**
 * Locks the playthrough-copy route contract without a database.
 *
 * Access, path, body and the public fields are checked here. Creating a row
 * and Playthrough::restoreNpcRuntime are not run: those need the authoritative
 * database, and the restore rules already have coverage in SaveStateManagerTest.
 * GET uses the same same-origin JSON marker as POST, including Content-Type
 * application/json, because every method on this route requires it.
 */
declare(strict_types=1);

namespace Chim\Tests\Edit;

use Chim\Core\DbManager\Dao\PlaythroughCopyDAO;
use Chim\Managers\PlaythroughCopies\PlaythroughCopyEditor;
use InvalidArgumentException;
use JsonException;
use PHPUnit\Framework\TestCase;

final class PlaythroughCopyEditorTest extends TestCase
{
    private const PLAYTHROUGH = '0f8e6b9a-2c41-4d1e-9b7a-5c3d2e1f0a9b';

    private const COPY = 'abcdef01-2222-4333-8444-555555555555';

    /**
     * A loopback page with the marker may read and write. Anything else is refused.
     */
    public function testEveryMethodNeedsALocalSameOriginJsonPage(): void
    {
        $local = ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'localhost:8081'];
        $page = $local + [
            'HTTP_X_CHIM_REQUEST' => PlaythroughCopyEditor::MARKER,
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ORIGIN' => 'http://localhost:8081',
            'HTTP_SEC_FETCH_SITE' => 'same-origin',
        ];

        $this->assertNull(PlaythroughCopyEditor::refusal($page, 'GET'));
        $this->assertNull(PlaythroughCopyEditor::refusal($page, 'POST'));
        $this->assertNotSame('forbidden', PlaythroughCopyEditor::refusal(
            ['REMOTE_ADDR' => '192.168.1.20', 'HTTP_HOST' => 'localhost'] + $page,
            'GET'
        ));
        $this->assertNotSame('forbidden', PlaythroughCopyEditor::refusal($page + ['HTTP_X_FORWARDED_FOR' => '203.0.113.4'], 'POST'));
        $this->assertSame('invalid_origin', PlaythroughCopyEditor::refusal($local, 'GET'));
        $this->assertSame('invalid_origin', PlaythroughCopyEditor::refusal(
            ['HTTP_X_CHIM_REQUEST' => 'npc-tasks'] + $page,
            'POST'
        ));
    }

    /**
     * The collection, cleanup and one copy's restore or recover are the routes.
     * There is no playthrough delete and no separate one-copy cleanup path.
     */
    public function testPathsAreTheCollectionAndOneRestore(): void
    {
        $collection = ['kind' => 'collection'];
        $restore = ['kind' => 'restore', 'copy_id' => self::COPY];
        $recover = ['kind' => 'recover', 'copy_id' => self::COPY];

        $this->assertSame($collection, PlaythroughCopyEditor::readPath([]));
        $this->assertSame(['kind' => 'cleanup-preview'], PlaythroughCopyEditor::readPath(['cleanup-preview']));
        $this->assertSame(['kind' => 'cleanup'], PlaythroughCopyEditor::readPath(['cleanup']));
        $this->assertSame($restore, PlaythroughCopyEditor::readPath([self::COPY, 'restore']));
        $this->assertSame($recover, PlaythroughCopyEditor::readPath([self::COPY, 'recover']));
        $this->assertNull(PlaythroughCopyEditor::readPath([self::COPY]));
        $this->assertNull(PlaythroughCopyEditor::readPath([strtoupper(self::COPY), 'restore']));
        $this->assertNull(PlaythroughCopyEditor::readPath([self::COPY, 'delete']));
        $this->assertNull(PlaythroughCopyEditor::readPath([self::COPY, 'cleanup']));
        $this->assertNull(PlaythroughCopyEditor::readPath([self::PLAYTHROUGH, 'delete']));
        $this->assertSame(['GET', 'POST'], PlaythroughCopyEditor::methods($collection));
        $this->assertSame(['POST'], PlaythroughCopyEditor::methods($restore));
        $this->assertSame(['POST'], PlaythroughCopyEditor::methods(['kind' => 'cleanup-preview']));
        $this->assertSame(['POST'], PlaythroughCopyEditor::methods(['kind' => 'cleanup']));
        $this->assertSame(['POST'], PlaythroughCopyEditor::methods($recover));
    }

    /**
     * Create takes a playthrough and a bounded label. Restore takes an empty object.
     * A client document is not a field.
     */
    public function testBodiesStaySmallAndDoNotCarryARuntimeDocument(): void
    {
        $created = PlaythroughCopyEditor::readBody(
            '{"label":"Before the siege","playthrough_id":"' . self::PLAYTHROUGH . '"}',
            ['kind' => 'collection']
        );
        $this->assertSame(['playthrough_id' => self::PLAYTHROUGH, 'label' => 'Before the siege'], $created);
        $this->assertSame([], PlaythroughCopyEditor::readBody('{}', ['kind' => 'restore', 'copy_id' => self::COPY]));
        $this->assertSame([], PlaythroughCopyEditor::readBody('{}', ['kind' => 'recover', 'copy_id' => self::COPY]));
        $this->assertSame(
            ['copy_ids' => [self::COPY]],
            PlaythroughCopyEditor::readBody('{"copy_ids":["' . self::COPY . '"]}', ['kind' => 'cleanup-preview'])
        );

        $this->expectException(InvalidArgumentException::class);
        PlaythroughCopyEditor::readBody(
            '{"playthrough_id":"' . self::PLAYTHROUGH . '","label":"Keep","payload":{"version":1}}',
            ['kind' => 'collection']
        );
    }

    /**
     * A blank, oversized or control-character label is refused, as is a non-empty restore body.
     */
    public function testLabelsAndRestoreBodiesAreBounded(): void
    {
        $collection = ['kind' => 'collection'];
        $restore = ['kind' => 'restore', 'copy_id' => self::COPY];
        $playthrough = '{"playthrough_id":"' . self::PLAYTHROUGH . '",';

        $this->assertSame(
            str_repeat('a', PlaythroughCopyEditor::LABEL_MAX),
            PlaythroughCopyEditor::readBody(
                $playthrough . '"label":"' . str_repeat('a', PlaythroughCopyEditor::LABEL_MAX) . '"}',
                $collection
            )['label']
        );

        foreach ([
            $playthrough . '"label":"' . str_repeat('a', PlaythroughCopyEditor::LABEL_MAX + 1) . '"}' => $collection,
            $playthrough . '"label":"  "}' => $collection,
            $playthrough . '"label":"line\nbreak"}' => $collection,
            '{"playthrough_id":"NOT-A-UUID","label":"Keep"}' => $collection,
            '{"restored":true}' => $restore,
            '{"recovered":true}' => ['kind' => 'recover', 'copy_id' => self::COPY],
            '{"playthrough_id":"' . self::PLAYTHROUGH . '"}' => ['kind' => 'cleanup'],
            '{"copy_ids":[]}' => ['kind' => 'cleanup-preview'],
            '{"copy_ids":["' . self::COPY . '","' . self::COPY . '"]}' => ['kind' => 'cleanup-preview'],
            '{"copy_ids":["' . strtoupper(self::COPY) . '"]}' => ['kind' => 'cleanup-preview'],
        ] as $raw => $path) {
            try {
                PlaythroughCopyEditor::readBody($raw, $path);
                $this->fail($raw);
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->expectException(JsonException::class);
        PlaythroughCopyEditor::readBody('{', $collection);
    }

    /**
     * A preview names at most 50 ids. Cleanup names the token, not a playthrough.
     */
    public function testCleanupPreviewIsBoundedToTheReviewedIds(): void
    {
        $this->assertSame(50, PlaythroughCopyDAO::COPY_LIMIT);
        $this->assertSame(15, PlaythroughCopyDAO::PREVIEW_MINUTES);
        $this->assertSame(PlaythroughCopyDAO::COPY_LIMIT, PlaythroughCopyEditor::COPY_LIMIT);

        $ids = [];
        for ($i = 0; $i < PlaythroughCopyEditor::COPY_LIMIT; $i++) {
            $ids[] = sprintf('00000000-0000-4000-8000-%012x', $i);
        }
        $accepted = PlaythroughCopyEditor::readBody(
            json_encode(['copy_ids' => $ids], JSON_THROW_ON_ERROR),
            ['kind' => 'cleanup-preview']
        );
        $this->assertSame($ids, $accepted['copy_ids']);

        $token = 'abcdef01-2222-4333-8444-555555555556';
        $this->assertSame(
            ['preview_token' => $token],
            PlaythroughCopyEditor::readBody('{"preview_token":"' . $token . '"}', ['kind' => 'cleanup'])
        );

        $ids[] = sprintf('00000000-0000-4000-8000-%012x', 50);
        try {
            PlaythroughCopyEditor::readBody(
                json_encode(['copy_ids' => $ids], JSON_THROW_ON_ERROR),
                ['kind' => 'cleanup-preview']
            );
            $this->fail('51 copy ids');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }

    /**
     * Archive reads stay behind the timeline lock on the request connection.
     * Recovery is not a child of the playthrough cascade, and previews are not purged.
     */
    public function testArchiveReadsFollowTheTimelineLockAndRecoveryStaysOutsideCascade(): void
    {
        $dao = (string) file_get_contents(dirname(__DIR__, 2) . '/core/dbmanager/dao/PlaythroughCopyDAO.php');
        $references = (string) file_get_contents(dirname(__DIR__, 2) . '/core/dbmanager/schema/references.sql');
        $this->assertStringNotContainsString('DriverManager', $dao);
        $this->assertStringNotContainsString('DELETE FROM core_playthrough WHERE', $dao);
        $this->assertStringNotContainsString('DELETE FROM core_playthrough_cleanup', $dao);
        $this->assertStringNotContainsString('DELETE FROM core_playthrough_copy_cleanup_preview', $dao);
        $this->assertSame(1, substr_count($dao, 'DELETE FROM core_playthrough_copy_recovery'));

        foreach (['previewCleanup', 'cleanup', 'restore', 'recover'] as $name) {
            $body = $this->functionBody($dao, $name);
            $lock = strpos($body, 'lockTimeline(');
            $this->assertNotFalse($lock, $name);
            $before = substr($body, 0, $lock);
            $this->assertStringNotContainsString('core_playthrough_copy', $before, $name);
            $this->assertStringNotContainsString('Playthrough::', $before, $name);
            $this->assertStringContainsString('function (Connection $connection)', $body, $name);
            $this->assertStringContainsString('lockTimeline($connection', $body, $name);
        }
        $restore = $this->functionBody($dao, 'restore');
        $this->assertGreaterThan(strpos($restore, 'lockTimeline('), strpos($restore, 'Playthrough::restoreNpcRuntime'));
        $lockBody = $this->functionBody($dao, 'lockTimeline');
        $this->assertStringContainsString('core_timeline_control', $lockBody);
        $this->assertStringContainsString('FOR UPDATE', $lockBody);
        $this->assertStringContainsString('FOR SHARE', $lockBody);
        $this->assertStringNotContainsString('core_playthrough_copy', $lockBody);

        $this->assertStringNotContainsString('ALTER TABLE ONLY core_playthrough_copy_recovery', $references);
        $this->assertStringNotContainsString('ALTER TABLE ONLY core_playthrough_copy_cleanup_preview', $references);
    }

    /**
     * Returns one function's source, from its signature through the next docblock.
     */
    private function functionBody(string $source, string $name): string
    {
        $start = strpos($source, 'function ' . $name . '(');
        $this->assertNotFalse($start, $name);
        $next = strpos($source, "\n    /**", $start + 1);
        if ($next === false) {
            $next = strlen($source);
        }

        return substr($source, $start, $next - $start);
    }

    /**
     * Published rows keep the documented keys. The runtime document is not one of them.
     */
    public function testPublishedRowsOmitTheRuntimeDocument(): void
    {
        $playthrough = PlaythroughCopyEditor::playthroughView([
            'playthrough_id' => self::PLAYTHROUGH,
            'active' => 't',
            'last_saved_gamets' => '1000',
            'player_background' => 'secret',
        ]);
        $copy = PlaythroughCopyEditor::copyView([
            'copy_id' => self::COPY,
            'playthrough_id' => self::PLAYTHROUGH,
            'label' => 'Before the siege',
            'created_at' => '2026-11-28T19:00:00.000000Z',
            'payload' => '{"version":1}',
        ]);

        $this->assertSame([
            'playthrough_id' => self::PLAYTHROUGH,
            'active' => true,
            'last_saved_gamets' => 1000,
        ], $playthrough);
        $this->assertSame([
            'copy_id' => self::COPY,
            'playthrough_id' => self::PLAYTHROUGH,
            'label' => 'Before the siege',
            'created_at' => '2026-11-28T19:00:00.000000Z',
        ], $copy);
        $this->assertArrayNotHasKey('payload', $copy);
        $this->assertArrayNotHasKey('deleted_at', $copy);
        $deleted = PlaythroughCopyEditor::deletedCopyView([
            'copy_id' => self::COPY,
            'playthrough_id' => self::PLAYTHROUGH,
            'label' => 'Before the siege',
            'created_at' => '2026-11-28T19:00:00.000000Z',
            'deleted_at' => '2026-11-28T20:00:00.000000Z',
            'payload' => '{"version":1}',
        ]);
        $this->assertSame($copy + ['deleted_at' => '2026-11-28T20:00:00.000000Z'], $deleted);
        $this->assertNull(PlaythroughCopyEditor::playthroughView([
            'playthrough_id' => self::PLAYTHROUGH,
            'active' => false,
            'last_saved_gamets' => null,
        ])['last_saved_gamets']);
    }
}
