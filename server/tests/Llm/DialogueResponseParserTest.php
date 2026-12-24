<?php

/**
 * Tests that dialogue replies are validated and that speech fields become available early.
 */
declare(strict_types=1);

namespace Chim\Tests\Llm;

use Chim\Drivers\Llm\Exception\ResponseParseException;
use Chim\Drivers\Llm\Response\ActionResolutionParser;
use Chim\Drivers\Llm\Response\DialogueResponseParser;
use PHPUnit\Framework\TestCase;

final class DialogueResponseParserTest extends TestCase
{
    public function testRentalResolutionRejectsAnUndeclaredFee(): void
    {
        $parser = new ActionResolutionParser(['rent_room', 'inspect'], 'rent_room');
        $parser->feed('{"cost_gold":25,"action":"rent_room"}');

        $this->expectException(ResponseParseException::class);
        $parser->finish();
    }

    public function testRentalResolutionKeepsExistingHandlingForOtherActions(): void
    {
        $parser = new ActionResolutionParser(['rent_room', 'inspect'], 'rent_room');
        $parser->feed('{"action":"inspect","target":"Tonhir","unknown":25}');

        $this->assertSame(['action' => 'inspect', 'target' => 'Tonhir'], $parser->finish());
        $rental = clone $parser;
        $rental->feed('{"action":"rent_room"}');
        $this->assertSame(['action' => 'rent_room'], $rental->finish());
    }

    public function testTwoStrictActionsRejectUndeclaredFieldsForEither(): void
    {
        $parser = new ActionResolutionParser(
            ['rent_room', 'hire_carriage', 'inspect'],
            ['rent_room', 'hire_carriage']
        );
        $parser->feed('{"action":"inspect","target":"Tonhir","trade_gold":20}');
        $this->assertSame(['action' => 'inspect', 'target' => 'Tonhir'], $parser->finish());

        $carriage = clone $parser;
        $carriage->feed('{"action":"hire_carriage","target":"Whiterun","item":"","amount":0}');
        $this->assertSame(
            ['action' => 'hire_carriage', 'target' => 'Whiterun', 'item' => '', 'amount' => 0],
            $carriage->finish()
        );

        $rental = clone $parser;
        $rental->feed('{"cost_gold":25,"action":"rent_room"}');
        try {
            $rental->finish();
            $this->fail('A rental fee field should be rejected.');
        } catch (ResponseParseException) {
            $this->assertTrue(true);
        }

        $fare = clone $parser;
        $fare->feed('{"action":"hire_carriage","target":"Whiterun","trade_gold":20}');
        $this->expectException(ResponseParseException::class);
        $fare->finish();
    }

    /**
     * Each speech field is reported as soon as its value closes, before the reply ends.
     */
    public function testSpeechFieldsAreAvailableBeforeTheReplyEnds(): void
    {
        $parser = new DialogueResponseParser();

        $update = $parser->feed('{"character": "Xana", "listener": "Varek", "emotion": "calm", ');
        $this->assertSame(['character' => 'Xana', 'listener' => 'Varek', 'emotion' => 'calm'], $update->fields);

        $update = $parser->feed('"emotion_intensity": "mild", "message": "Hello the');
        $this->assertSame(['emotion_intensity' => 'mild'], $update->fields);
        $this->assertSame(['message' => 'Hello the'], $update->fragments);

        $update = $parser->feed('re.", "action": "talk"');
        $this->assertSame(['message' => 'Hello there.', 'action' => 'talk'], $update->fields);
        $this->assertSame(['message' => 're.'], $update->fragments);

        $parser->feed(', "gesture": ""}');
        $this->assertSame(
            [
                'character' => 'Xana',
                'listener' => 'Varek',
                'emotion' => 'calm',
                'emotion_intensity' => 'mild',
                'message' => 'Hello there.',
                'action' => 'talk',
                'gesture' => '',
            ],
            $parser->finish()
        );
    }

    /**
     * Missing optional fields stay absent, and unknown fields are not reported.
     */
    public function testOptionalAndUnknownFields(): void
    {
        $parser = new DialogueResponseParser();
        $update = $parser->feed(
            '{"character": "A", "listener": "", "emotion": "", "emotion_intensity": "", "message": "Hi", '
            . '"gesture": "", "secret": 1}'
        );

        $this->assertArrayNotHasKey('secret', $update->fields);
        $data = $parser->finish();
        $this->assertSame('', $data['gesture']);
        $this->assertSame('', $data['listener']);
    }

    /**
     * A reply missing a required speech field fails final validation and names the field.
     */
    public function testMissingRequiredFieldFailsValidation(): void
    {
        $parser = new DialogueResponseParser();
        $parser->feed('{"character": "Xana", "listener": "Varek", "emotion": "calm", "message": "Hi"}');

        try {
            $parser->finish();
            $this->fail('Validation should have failed.');
        } catch (ResponseParseException $exception) {
            $this->assertSame(
                [
                    'Required field "emotion_intensity" is missing.',
                    'Required field "gesture" is missing.',
                ],
                $exception->getErrors()
            );
        }
    }

    /**
     * A field with the wrong type is rejected as soon as it arrives.
     */
    public function testWrongTypeIsRejectedImmediately(): void
    {
        $parser = new DialogueResponseParser();

        $this->expectException(ResponseParseException::class);
        $this->expectExceptionMessageIsOrContains('Field "message" must be a string, but the reply contains a int.');
        $parser->feed('{"character": "Xana", "message": 42,');
    }

    /**
     * An empty message is not accepted as speech.
     */
    public function testEmptyMessageIsRejected(): void
    {
        $parser = new DialogueResponseParser();

        $this->expectException(ResponseParseException::class);
        $this->expectExceptionMessageIsOrContains('Field "message" must not be empty.');
        $parser->feed('{"message": ""}');
    }

    /**
     * An end order may come without words, written as the action name or as a free-text intent.
     */
    public function testEndOrderAcceptsEmptyMessage(): void
    {
        foreach ([new DialogueResponseParser(), new DialogueResponseParser(freeAction: 'Free text.')] as $template) {
            foreach (['end order', 'end_order', 'End Order'] as $action) {
                $parser = clone $template;
                $parser->feed('{"character":"Geraldine Shoal","listener":"","emotion":"calm","emotion_intensity":"weak",'
                    . '"gesture":"","lang":"en","action":"' . $action . '","message":"","action_item":""}');

                $this->assertSame('', $parser->finish()['message']);
            }
        }
    }

    /**
     * Another action, or an end order written after the message, still needs words.
     */
    public function testEmptyMessageAfterOtherActionIsRejected(): void
    {
        $parser = new DialogueResponseParser();

        $this->expectException(ResponseParseException::class);
        $this->expectExceptionMessageIsOrContains('Field "message" must not be empty.');
        $parser->feed('{"action": "follow_player", "message": ""}');
    }

    /**
     * A speech-only reply never goes without words, whatever its action.
     */
    public function testSpeechOnlyEndOrderStillNeedsWords(): void
    {
        $parser = new DialogueResponseParser(speechOnly: true, onlyAction: 'end_order or empty');

        $this->expectException(ResponseParseException::class);
        $parser->feed('{"action": "end_order", "message": ""}');
    }

    /**
     * A copy does not inherit the action of the reply it was copied from.
     */
    public function testCloneForgetsEndOrder(): void
    {
        $parser = new DialogueResponseParser();
        $parser->feed('{"action": "end_order", ');

        $copy = clone $parser;
        $this->expectException(ResponseParseException::class);
        $copy->feed('{"message": ""}');
    }

    /**
     * A copied parser starts with no decoding state, so one parser can be used as a template.
     */
    public function testCloneStartsFresh(): void
    {
        $parser = new DialogueResponseParser();
        $parser->feed('{"character": "Xana", ');

        $copy = clone $parser;
        $update = $copy->feed('{"character": "Varek", ');

        $this->assertSame(['character' => 'Varek'], $update->fields);
    }

    /**
     * The submitted schema lists the speech fields as required and describes every field.
     */
    /**
     * A Rechat sleep reply adds one action field and keeps gesture, mode and target off.
     */
    public function testSpeechOnlySleepActionStaysSpecific(): void
    {
        $plain = new DialogueResponseParser(speechOnly: true);
        $this->assertArrayNotHasKey('action', $plain->getFieldDefinitions());
        $this->assertArrayNotHasKey('gesture', $plain->getFieldDefinitions());

        $sleep = new DialogueResponseParser(speechOnly: true, onlyAction: 'go_to_sleep or empty');
        $fields = $sleep->getFieldDefinitions();
        $this->assertArrayHasKey('action', $fields);
        $this->assertArrayNotHasKey('gesture', $fields);
        $this->assertArrayNotHasKey('mode', $fields);
        $this->assertArrayNotHasKey('action_target', $fields);
        $this->assertSame(
            ['character', 'listener', 'emotion', 'emotion_intensity', 'message'],
            $sleep->getJsonSchema()['schema']['required']
        );
    }

    public function testJsonSchema(): void
    {
        $schema = (new DialogueResponseParser())->getJsonSchema();

        $this->assertSame('dialogue_response', $schema['name']);
        $this->assertSame(
            ['character', 'listener', 'emotion', 'emotion_intensity', 'gesture', 'message'],
            $schema['schema']['required']
        );
        $this->assertCount(11, $schema['schema']['properties']);
        $this->assertFalse($schema['schema']['additionalProperties']);
    }
}
