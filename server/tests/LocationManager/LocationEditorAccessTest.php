<?php

/**
 * Tests the location editor's access checks before any database work: reads answer any browser, a change needs
 * this machine (or a logged-in user) and a page of this server with the editor's marker.
 */
declare(strict_types=1);

namespace Chim\Tests\LocationManager;

use Chim\Managers\LocationManager\LocationEditor;
use PHPUnit\Framework\TestCase;

final class LocationEditorAccessTest extends TestCase
{
    /**
     * A browser on another machine, a hostname or behind a proxy still reads the lists.
     */
    public function testReadsAnswerAnyBrowser(): void
    {
        $this->assertNull(LocationEditor::refusal(['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'localhost'], 'GET'));
        $this->assertNull(LocationEditor::refusal(['REMOTE_ADDR' => '192.168.1.20', 'HTTP_HOST' => '192.168.1.10:8081'], 'GET'));
        $this->assertNull(LocationEditor::refusal(['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'localhost', 'HTTP_X_FORWARDED_FOR' => '10.0.0.5'], 'GET'));
    }

    /**
     * A change stays local or logged in, and must come from a page of this server with the marker.
     */
    public function testChangesNeedALocalSameOriginPage(): void
    {
        $local = ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'localhost:8081'];
        $page = $local + [
            'HTTP_X_CHIM_REQUEST' => LocationEditor::MARKER,
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ORIGIN' => 'http://localhost:8081',
            'HTTP_SEC_FETCH_SITE' => 'same-origin',
        ];

        $this->assertNull(LocationEditor::refusal($page, 'PATCH'));
        $this->assertSame('invalid_origin', LocationEditor::refusal($local, 'PATCH'));
        $this->assertSame('invalid_origin', LocationEditor::refusal(['HTTP_ORIGIN' => 'http://evil.example'] + $page, 'PATCH'));
        $this->assertNotSame('forbidden', LocationEditor::refusal(['REMOTE_ADDR' => '192.168.1.20', 'HTTP_HOST' => '192.168.1.10:8081',
            'HTTP_ORIGIN' => 'http://192.168.1.10:8081'] + $page, 'PATCH'));
    }
}
