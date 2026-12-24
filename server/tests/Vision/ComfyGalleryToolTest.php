<?php

/** Tests the local ComfyUI gallery workflow without contacting a server. */
declare(strict_types=1);

namespace Chim\Tests\Vision;

use Chim\Managers\VisionManager\ComfyGalleryTool;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ComfyGalleryToolTest extends TestCase
{
    /** The source, workflow prompt and output are carried through the ComfyUI API. */
    public function testRunsWorkflowAndReturnsItsOutput(): void
    {
        $calls = [];
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/aXkAAAAASUVORK5CYII=', true);
        $transport = static function (string $method, string $path, string|array|null $body, int $maxBytes, int $timeout) use (&$calls, $png): string {
            $calls[] = [$method, $path, $body];
            if ($path === '/upload/image') {
                return json_encode(['name' => $body['image']->postname, 'subfolder' => '', 'type' => 'input'], JSON_THROW_ON_ERROR);
            }
            if ($path === '/prompt') {
                return '{"prompt_id":"test-id"}';
            }
            if ($path === '/history/test-id') {
                return '{"test-id":{"status":{"completed":true},"outputs":{"9":{"images":[{"filename":"result.png","subfolder":"","type":"output"}]}}}}';
            }
            self::assertSame('/view?filename=result.png&subfolder=&type=output', $path);
            return $png;
        };
        $result = (new ComfyGalleryTool($transport))->run('source image', 'image/png', 'blue eyes', ' Keep these distinctive traits: freckles.');

        self::assertSame($png, $result['bytes']);
        self::assertCount(4, $calls);
        $workflow = json_decode($calls[1][2], true, 64, JSON_THROW_ON_ERROR)['prompt'];
        self::assertSame($calls[0][2]['image']->postname, $workflow['76']['inputs']['image']);
        self::assertStringContainsString('maintain character features', $workflow['75:74']['inputs']['text']);
        self::assertStringContainsString('freckles', $result['prompt']);
        self::assertStringContainsString('Notes from the player: blue eyes', $result['prompt']);
        self::assertSame($result['prompt'], $workflow['75:74']['inputs']['text']);
        self::assertSame('flux-2-klein-9b-fp8.safetensors', $workflow['75:70']['inputs']['unet_name']);
    }

    /** A failed workflow must not be reported as a successful gallery image. */
    public function testReportsExecutionFailure(): void
    {
        $transport = static function (string $method, string $path, string|array|null $body): string {
            return match ($path) {
                '/upload/image' => json_encode(['name' => $body['image']->postname], JSON_THROW_ON_ERROR),
                '/prompt' => '{"prompt_id":"test-id"}',
                '/history/test-id' => '{"test-id":{"status":{"status_str":"error"}}}',
            };
        };
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('failed to execute');
        (new ComfyGalleryTool($transport))->run('source image', 'image/png', '', '');
    }

    /** A completed workflow without the requested output node is an error. */
    public function testReportsMissingOutput(): void
    {
        $transport = static function (string $method, string $path, string|array|null $body): string {
            return match ($path) {
                '/upload/image' => json_encode(['name' => $body['image']->postname], JSON_THROW_ON_ERROR),
                '/prompt' => '{"prompt_id":"test-id"}',
                '/history/test-id' => '{"test-id":{"status":{"completed":true},"outputs":{}}}',
            };
        };
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('without an output image');
        (new ComfyGalleryTool($transport))->run('source image', 'image/png', '', '');
    }
}
