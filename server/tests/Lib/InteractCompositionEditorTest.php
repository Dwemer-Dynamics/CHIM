<?php

/**
 * Locks the stock recipe authoring route: local writes, path shape, and the edit body.
 *
 * These checks do not need a database. Stored revisions are covered with the override table.
 */
declare(strict_types=1);

namespace Chim\Tests\Lib;

use Chim\Managers\InteractManager\InteractCompositionEditor;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class InteractCompositionEditorTest extends TestCase
{
    /**
     * Reads are local only. A change must come from a page of this server with the interact-compositions marker.
     */
    public function testWritesNeedALocalSameOriginPage(): void
    {
        $local = ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'localhost:8081'];
        $page = $local + [
            'HTTP_X_CHIM_REQUEST' => InteractCompositionEditor::MARKER,
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ORIGIN' => 'http://localhost:8081',
            'HTTP_SEC_FETCH_SITE' => 'same-origin',
        ];

        $this->assertNull(InteractCompositionEditor::refusal($local, 'GET'));
        $this->assertNotSame('forbidden', InteractCompositionEditor::refusal(['REMOTE_ADDR' => '192.168.1.20', 'HTTP_HOST' => 'localhost'], 'GET'));
        $this->assertSame('invalid_origin', InteractCompositionEditor::refusal($local, 'PUT'));
        $this->assertNull(InteractCompositionEditor::refusal($page, 'POST'));
        $this->assertSame('invalid_origin', InteractCompositionEditor::refusal(['HTTP_X_CHIM_REQUEST' => 'action-metadata'] + $page, 'PUT'));
    }

    /**
     * The path names one stock recipe. Plugin ids and free-text segments are not routes.
     */
    public function testPathsNameTheStockRecipe(): void
    {
        $this->assertSame(['kind' => 'list'], InteractCompositionEditor::readPath([]));
        $this->assertSame(['kind' => 'batch'], InteractCompositionEditor::readPath(['batch']));
        $recipe = ['kind' => 'composition', 'id' => 'chim:mend'];
        $this->assertSame($recipe, InteractCompositionEditor::readPath(['chim:mend']));
        $this->assertSame(['kind' => 'reset', 'id' => 'chim:revive_focus'], InteractCompositionEditor::readPath(['chim:revive_focus', 'reset']));
        $this->assertNull(InteractCompositionEditor::readPath(['custom:mend']));
        $this->assertNull(InteractCompositionEditor::readPath(['chim:unknown']));
        $this->assertNull(InteractCompositionEditor::readPath(['Chim:mend']));
        $this->assertNull(InteractCompositionEditor::readPath(['chim', 'mend']));
        $this->assertNull(InteractCompositionEditor::readPath(['heal the wounded']));
        $this->assertSame(['GET'], InteractCompositionEditor::methods(['kind' => 'list']));
        $this->assertSame(['GET', 'PUT'], InteractCompositionEditor::methods($recipe));
        $this->assertSame(['POST'], InteractCompositionEditor::methods(['kind' => 'reset']));
        $this->assertSame(['POST'], InteractCompositionEditor::methods(['kind' => 'batch']));
    }

    /**
     * A write body is the documented object. A fractional step stays a float, and free text is not a field.
     */
    public function testWriteBodiesUseTheDocumentedSchema(): void
    {
        $edit = InteractCompositionEditor::readBody(
            '{"expected_revision":0,"set":{"enabled":false,"steps":[{"effect":"heal","value":15.25,"requires":[],"narration":"The wound closes.","failure_narration":"The wound stays."}]},"clear":["label"]}',
            ['kind' => 'composition', 'id' => 'chim:mend']
        );
        $this->assertSame('chim:mend', $edit[0]['id']);
        $this->assertSame(0, $edit[0]['expected_revision']);
        $this->assertFalse($edit[0]['reset_composition']);
        $this->assertFalse($edit[0]['set']['enabled']);
        $this->assertSame(15.25, $edit[0]['set']['steps'][0]['value']);
        $this->assertIsFloat($edit[0]['set']['steps'][0]['value']);
        $this->assertSame(['label'], $edit[0]['clear']);

        $reset = InteractCompositionEditor::readBody(
            '{"expected_revision":2}',
            ['kind' => 'reset', 'id' => 'chim:mend']
        );
        $this->assertTrue($reset[0]['reset_composition']);
        $this->assertSame(2, $reset[0]['expected_revision']);

        $batch = InteractCompositionEditor::readBody(
            '{"changes":[{"id":"chim:revive_focus","expected_revision":1,"reset_composition":true}]}',
            ['kind' => 'batch']
        );
        $this->assertSame('chim:revive_focus', $batch[0]['id']);
        $this->assertTrue($batch[0]['reset_composition']);

        $bad = [
            ['{"expected_revision":"0","set":{},"clear":[]}', ['kind' => 'composition', 'id' => 'chim:mend']],
            ['{"expected_revision":0,"set":{"target":"dead"},"clear":[]}', ['kind' => 'composition', 'id' => 'chim:mend']],
            ['{"expected_revision":0,"set":{"label":"Mended"},"clear":["label"]}', ['kind' => 'composition', 'id' => 'chim:mend']],
            ['{"expected_revision":0,"set":{},"clear":[],"text":"heal him"}', ['kind' => 'composition', 'id' => 'chim:mend']],
            ['{"expected_revision":0,"set":{},"reset":[]}', ['kind' => 'composition', 'id' => 'chim:mend']],
            ['{"changes":[{"id":"custom:mend","expected_revision":0,"reset_composition":true}]}', ['kind' => 'batch']],
            ['{"changes":[{"id":"chim:mend","expected_revision":0,"set":{},"clear":[]},{"id":"chim:mend","expected_revision":1,"reset_composition":true}]}', ['kind' => 'batch']],
        ];
        foreach ($bad as [$body, $path]) {
            try {
                InteractCompositionEditor::readBody($body, $path);
                $this->fail('Accepted ' . $body);
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        try {
            InteractCompositionEditor::readBody(
                '{"changes":[{"id":"custom:mend","expected_revision":0,"reset_composition":true}]}',
                ['kind' => 'batch']
            );
            $this->fail('Accepted a plugin recipe.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame('The composition at changes[0] is not editable.', $exception->getMessage());
        }
    }
}
