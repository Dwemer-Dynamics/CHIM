<?php

/**
 * Verifies query validation and access/method guards of the batch private thought viewer endpoint.
 */
declare(strict_types=1);

namespace {
    if (!function_exists('sendJsonResponse')) {
        /**
         * Captures JSON status and payload emitted by the editing leaf during tests.
         *
         * @param array<string, mixed> $payload
         */
        function sendJsonResponse(int $status, array $payload): void
        {
            $GLOBALS['__chim_test_json_response'] = ['status' => $status, 'payload' => $payload];
        }
    }
}

namespace Chim\Tests\Edit {

    use Chim\Managers\PrivateThoughts\PrivateThoughts;
    use PHPUnit\Framework\TestCase;

    final class PrivateThoughtBatchTest extends TestCase
    {
        /**
         * Loads the private-thought leaf once for direct handler testing.
         */
        public static function setUpBeforeClass(): void
        {
            require_once __DIR__ . '/../../api/v1/editing/private-thought.php';
        }

        /**
         * Resets captured response and superglobals before each test.
         */
        protected function setUp(): void
        {
            $GLOBALS['__chim_test_json_response'] = null;
            $_GET = [];
            $_SERVER = [];
        }

        /**
         * Ensures non-exact batch paths are refused with 404 before checking method or query.
         */
        public function testBatchRejectsNonExactPath(): void
        {
            \handlePrivateThoughtBatchRead('GET', false);

            $response = $GLOBALS['__chim_test_json_response'];
            self::assertSame(404, $response['status']);
            self::assertSame('not_found', $response['payload']['code']);
        }

        /**
         * Ensures non-GET methods are refused with 405.
         */
        public function testBatchRejectsPostMethod(): void
        {
            \handlePrivateThoughtBatchRead('POST', true);

            $response = $GLOBALS['__chim_test_json_response'];
            self::assertSame(405, $response['status']);
            self::assertSame('method_not_allowed', $response['payload']['code']);
        }

        /**
         * Ensures missing, malformed, extra, or oversized ID lists return 400 invalid_query.
         */
        public function testBatchValidatesQueryParameters(): void
        {
            $uuid = '11111111-2222-3333-4444-555555555555';

            // Missing ids parameter.
            $_GET = ['playthrough_id' => $uuid];
            \handlePrivateThoughtBatchRead('GET', true);
            self::assertSame(400, $GLOBALS['__chim_test_json_response']['status']);
            self::assertSame('invalid_query', $GLOBALS['__chim_test_json_response']['payload']['code']);

            // Leading zero or non-numeric ID.
            $_GET = ['playthrough_id' => $uuid, 'ids' => '1,02'];
            \handlePrivateThoughtBatchRead('GET', true);
            self::assertSame(400, $GLOBALS['__chim_test_json_response']['status']);

            // Extra unexpected query parameter.
            $_GET = ['playthrough_id' => $uuid, 'ids' => '1,2', 'extra' => '1'];
            \handlePrivateThoughtBatchRead('GET', true);
            self::assertSame(400, $GLOBALS['__chim_test_json_response']['status']);

            // Over MAX_VIEWER_BATCH IDs.
            $_GET = ['playthrough_id' => $uuid, 'ids' => implode(',', range(1, PrivateThoughts::MAX_VIEWER_BATCH + 1))];
            \handlePrivateThoughtBatchRead('GET', true);
            self::assertSame(400, $GLOBALS['__chim_test_json_response']['status']);
        }

        /**
         * Ensures positive 64-bit event ID validation accepts valid IDs and rejects invalid forms.
         */
        public function testPositiveEventIdValidation(): void
        {
            self::assertTrue(\isPositiveEventId('1'));
            self::assertTrue(\isPositiveEventId((string) PHP_INT_MAX));
            self::assertFalse(\isPositiveEventId('0'));
            self::assertFalse(\isPositiveEventId('-5'));
            self::assertFalse(\isPositiveEventId('01'));
            self::assertFalse(\isPositiveEventId('9223372036854775808'));
            self::assertFalse(\isPositiveEventId('abc'));
            self::assertFalse(\isPositiveEventId(null));
        }

        /**
         * Ensures empty or invalid batch inputs short-circuit without touching the database.
         */
        public function testForViewerBatchShortCircuitsEmptyAndInvalidInputs(): void
        {
            self::assertSame([], PrivateThoughts::forViewerBatch('', [1, 2]));
            self::assertSame([], PrivateThoughts::forViewerBatch('11111111-2222-3333-4444-555555555555', []));
            self::assertSame([], PrivateThoughts::forViewerBatch('11111111-2222-3333-4444-555555555555', [0, -1, 'abc']));
        }
    }
}
