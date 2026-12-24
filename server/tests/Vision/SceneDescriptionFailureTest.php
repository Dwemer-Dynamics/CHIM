<?php

/** Tests that a failed vision call keeps the provider's facts for the vision log, without contacting a provider. */
declare(strict_types=1);

namespace Chim\Tests\Vision;

use Chim\Drivers\Itt\SceneDescription;
use Chim\Drivers\Itt\VisionProviderException;
use Chim\Lib\Logger;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class SceneDescriptionFailureTest extends TestCase
{
    private function call(string $method, mixed ...$arguments): mixed
    {
        return (new ReflectionMethod(SceneDescription::class, $method))->invoke(null, ...$arguments);
    }

    private function failure(callable $operation): VisionProviderException
    {
        try {
            Logger::withoutLogging($operation);
        } catch (VisionProviderException $error) {
            return $error;
        }
        self::fail('No VisionProviderException was thrown.');
    }

    public function testRefusalKeepsStatusAndProviderError(): void
    {
        $body = '{"error":{"message":"Gemini blocked the request: PROHIBITED_CONTENT","code":403}}';
        $error = Logger::withoutLogging(fn (): VisionProviderException => $this->call('requestFailure', 403, 0, '', $body));

        self::assertSame('Vision provider request failed.', $error->getMessage());
        self::assertSame('HTTP 403: Gemini blocked the request: PROHIBITED_CONTENT', $error->reason());
        self::assertSame(403, $error->details()['http_status']);
        self::assertSame('Gemini blocked the request: PROHIBITED_CONTENT', $error->details()['provider_error']);
        self::assertStringContainsString('PROHIBITED_CONTENT', $error->details()['response_excerpt']);
    }

    public function testConnectionFailureNamesTheCurlError(): void
    {
        $error = Logger::withoutLogging(fn (): VisionProviderException => $this->call('requestFailure', 0, 28, 'Operation timed out', ''));

        self::assertSame('connection failed (cURL 28: Operation timed out)', $error->reason());
        self::assertArrayNotHasKey('response_excerpt', $error->details());
    }

    public function testReasoningThatUsesEveryTokenIsExplained(): void
    {
        $response = ['choices' => [['finish_reason' => 'length', 'message' => ['content' => null, 'reasoning' => 'Let me look...']]]];
        $body = json_encode($response);
        $error = $this->failure(fn () => $this->call('usable', null, $body, $response, 'length'));

        self::assertSame('Vision provider returned no usable description.', $error->getMessage());
        self::assertSame('no text in the answer (finish_reason=length)', $error->reason());
        self::assertSame('length', $error->details()['finish_reason']);
        self::assertTrue($error->details()['has_reasoning']);
        self::assertSame('null', $error->details()['content_type']);
    }

    public function testErrorSentWithStatus200IsReported(): void
    {
        $response = ['error' => ['message' => 'Provider returned error', 'code' => 502]];
        $error = $this->failure(fn () => $this->call('usable', null, json_encode($response), $response, null));

        self::assertSame('provider error: Provider returned error', $error->reason());
    }

    public function testAnswerThatIsNotJsonKeepsAnExcerpt(): void
    {
        $error = $this->failure(fn () => $this->call('decode', '<html>Bad gateway</html>'));

        self::assertStringStartsWith('the answer is not JSON', $error->reason());
        self::assertSame('<html>Bad gateway</html>', $error->details()['response_excerpt']);
    }

    public function testOpenRouterIsAskedNotToReasonWithRoomToAnswer(): void
    {
        $body = $this->call('chatBody', 'openrouter', 'z-ai/glm-5.3-flash', "\xff\xd8\xff\xd9", 'Describe.');

        self::assertSame(['enabled' => false, 'exclude' => true], $body['reasoning']);
        self::assertGreaterThanOrEqual(1024, $body['max_tokens']);
        self::assertArrayNotHasKey('reasoning', $this->call('chatBody', 'openai', 'gpt-4o-mini', "\xff\xd8\xff\xd9", 'Describe.'));
    }

    public function testUsableTextIsReturnedTrimmed(): void
    {
        self::assertSame('Freckles, grey skin', $this->call('usable', "  Freckles, grey skin \n"));
    }

    public function testExcerptIsBoundedAndRedacted(): void
    {
        $clip = VisionProviderException::clip(str_repeat('x ', 2000) . 'Bearer sk-or-v1-abcdefabcdefabcdefabcdefabcdefabcdef');

        self::assertLessThanOrEqual(VisionProviderException::EXCERPT_BYTES + 3, strlen($clip));
        self::assertStringNotContainsString('sk-or-v1-abcdef', VisionProviderException::clip('key Bearer sk-or-v1-abcdefabcdefabcdefabcdefabcdefabcdef'));
    }
}
