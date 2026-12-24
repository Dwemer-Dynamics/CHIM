<?php

/**
 * Tests validation of the "npc" object, session_id and request_id sent in npc.add requests.
 */
declare(strict_types=1);

namespace Chim\Tests\NpcRegistration;

use Chim\Managers\NpcRegistration\NpcActivation;
use Chim\Managers\NpcRegistration\NpcRegistrationRequest;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NpcRegistrationRequestTest extends TestCase
{
    private const SESSION = '5b0c3e2a-7d41-4f6e-9a2b-1c3d5e7f9a0b';
    private const REQUEST = 'c1d2e3f4-a5b6-4c7d-8e9f-0a1b2c3d4e5f';

    /**
     * session_id and request_id are required UUIDs, kept in the lowercase form the DLL compares.
     */
    public function testSessionAndRequestIdsAreRequiredUuids(): void
    {
        $npc = ['rid' => '0001A694', 'plugin' => 'Skyrim.esm', 'name' => 'Lydia'];
        $request = NpcRegistrationRequest::fromArray($npc, 1000, ' ' . strtoupper(self::SESSION) . ' ', strtoupper(self::REQUEST));
        $this->assertSame([self::SESSION, self::REQUEST], [$request->sessionId, $request->requestId]);

        foreach ([[null, self::REQUEST], [self::SESSION, null], ['not-a-uuid', self::REQUEST], [self::SESSION, 7]] as [$sessionId, $requestId]) {
            try {
                NpcRegistrationRequest::fromArray($npc, 1000, $sessionId, $requestId);
                $this->fail('The IDs ' . json_encode([$sessionId, $requestId]) . ' should have been refused.');
            } catch (InvalidArgumentException $exception) {
                $this->assertMatchesRegularExpression('/session_id|request_id/', $exception->getMessage());
            }
        }
    }

    /**
     * Valid input is trimmed and normalized, and empty optional fields count as not sent.
     */
    public function testNormalizesValidRequest(): void
    {
        $request = NpcRegistrationRequest::fromArray([
            'rid' => '0x1a694',
            'base_rid' => '000a2c8e',
            'plugin' => ' Skyrim.esm ',
            'name' => ' Lydia ',
            'race' => 'NordRace',
            'gender' => '',
            'class' => 'Housecarl',
        ], 1000, self::SESSION, self::REQUEST);

        $this->assertSame('0001A694', $request->rid->value);
        $this->assertSame('000A2C8E', $request->baseRid->value);
        $this->assertSame('Skyrim.esm', $request->plugin);
        $this->assertSame('Lydia', $request->name);
        $this->assertSame('NordRace', $request->race);
        $this->assertNull($request->gender);
        $this->assertSame('Housecarl', $request->actorClass);
        $this->assertNull($request->voiceId);
        $this->assertNull($request->voiceTypeRid);
    }

    /**
     * The voice name is trimmed and lowercased, and the voice type rid is normalized like other FormIDs.
     */
    public function testNormalizesVoice(): void
    {
        $request = NpcRegistrationRequest::fromArray([
            'rid' => '0001A694',
            'plugin' => 'Skyrim.esm',
            'name' => 'Lydia',
            'voice_id' => ' FemaleEvenToned ',
            'voice_type_rid' => '0x13ae6',
        ], 1000, self::SESSION, self::REQUEST);

        $this->assertSame('femaleeventoned', $request->voiceId);
        $this->assertSame('00013AE6', $request->voiceTypeRid->value);
    }

    /**
     * activation defaults to "auto" and accepts "manual".
     */
    public function testReadsActivation(): void
    {
        $npc = ['rid' => '0001A694', 'plugin' => 'Skyrim.esm', 'name' => 'Lydia'];

        $this->assertSame(NpcActivation::Auto, NpcRegistrationRequest::fromArray($npc, 1000, self::SESSION, self::REQUEST)->activation);
        $this->assertSame(NpcActivation::Auto, NpcRegistrationRequest::fromArray($npc + ['activation' => null], 1000, self::SESSION, self::REQUEST)->activation);
        $this->assertSame(NpcActivation::Auto, NpcRegistrationRequest::fromArray($npc + ['activation' => 'auto'], 1000, self::SESSION, self::REQUEST)->activation);
        $this->assertSame(NpcActivation::Manual, NpcRegistrationRequest::fromArray($npc + ['activation' => 'manual'], 1000, self::SESSION, self::REQUEST)->activation);
    }

    /**
     * is_vampire is optional and must be a boolean; null means the game did not say.
     */
    public function testReadsVampireFlag(): void
    {
        $npc = ['rid' => '0001A694', 'plugin' => 'Skyrim.esm', 'name' => 'Selveni'];

        $this->assertNull(NpcRegistrationRequest::fromArray($npc, 1000, self::SESSION, self::REQUEST)->vampire);
        $this->assertTrue(NpcRegistrationRequest::fromArray($npc + ['is_vampire' => true], 1000, self::SESSION, self::REQUEST)->vampire);
        $this->assertFalse(NpcRegistrationRequest::fromArray($npc + ['is_vampire' => false], 1000, self::SESSION, self::REQUEST)->vampire);
        $this->expectException(InvalidArgumentException::class);
        NpcRegistrationRequest::fromArray($npc + ['is_vampire' => 'yes'], 1000, self::SESSION, self::REQUEST);
    }

    /**
     * Only rid, plugin, and name are required.
     */
    public function testAcceptsMinimalRequest(): void
    {
        $request = NpcRegistrationRequest::fromArray(['rid' => '00000014', 'plugin' => 'Skyrim.esm', 'name' => 'Player'], 1000, self::SESSION, self::REQUEST);

        $this->assertNull($request->baseRid);
        $this->assertNull($request->race);
        $this->assertNull($request->actorClass);
    }

    /**
     * Malformed input is refused before anything is processed.
     */
    #[DataProvider('invalidRequests')]
    public function testRejectsInvalidRequests(mixed $npc): void
    {
        $this->expectException(InvalidArgumentException::class);

        NpcRegistrationRequest::fromArray($npc, 1000, self::SESSION, self::REQUEST);
    }

    /**
     * The request's gamets is required and must be a non-negative integer.
     */
    public function testRejectsMissingOrInvalidGamets(): void
    {
        $npc = ['rid' => '00000014', 'plugin' => 'Skyrim.esm', 'name' => 'Lydia'];
        foreach ([null, -1, '1000', 1.5] as $gamets) {
            try {
                NpcRegistrationRequest::fromArray($npc, $gamets, self::SESSION, self::REQUEST);
                $this->fail('gamets ' . var_export($gamets, true) . ' should have been refused.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /**
     * Lists refused "npc" objects.
     *
     * @return array<string, array{mixed}>
     */
    public static function invalidRequests(): array
    {
        $valid = ['rid' => '00000014', 'plugin' => 'Skyrim.esm', 'name' => 'Lydia'];

        return [
            'not an object' => ['Lydia'],
            'missing rid' => [array_diff_key($valid, ['rid' => true])],
            'invalid rid' => [['rid' => 'XYZ'] + $valid],
            'numeric rid' => [['rid' => 20] + $valid],
            'invalid base_rid' => [['base_rid' => '123456789'] + $valid],
            'missing plugin' => [array_diff_key($valid, ['plugin' => true])],
            'empty name' => [['name' => '  '] + $valid],
            'name not text' => [['name' => ['Lydia']] + $valid],
            'control character' => [['race' => "Nord\nRace"] + $valid],
            'overlong name' => [['name' => str_repeat('a', 256)] + $valid],
            'overlong class' => [['class' => str_repeat('a', 129)] + $valid],
            'overlong voice_id' => [['voice_id' => str_repeat('a', 129)] + $valid],
            'voice_id not text' => [['voice_id' => 7] + $valid],
            'invalid voice_type_rid' => [['voice_type_rid' => 'voice'] + $valid],
            'unknown activation' => [['activation' => 'always'] + $valid],
            'activation in capitals' => [['activation' => 'MANUAL'] + $valid],
            'empty activation' => [['activation' => ''] + $valid],
            'activation not text' => [['activation' => true] + $valid],
        ];
    }
}
