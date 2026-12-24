<?php

/**
 * Tests SilentLineVoice without a database or TTS provider: line cleaning, the plan, the background
 * preparation, the lookup and the cancel, with fake speaker, voice and synthesis closures.
 */
declare(strict_types=1);

namespace Chim\Tests\CharacterManager;

use Chim\Drivers\Tts\Storage\AudioCache;
use Chim\Managers\CharacterManager\SilentLineVoice;
use PHPUnit\Framework\TestCase;

final class SilentLineVoiceTest extends TestCase
{
    private const SESSION = '33333333-3333-4333-8333-333333333333';
    private const CHAIN = '44444444-4444-4444-8444-444444444444';
    private const OTHER_CHAIN = '55555555-5555-4555-8555-555555555555';
    private const NPC = '0001A2B3';
    private const ON = ['enabled' => true];

    private string $root;
    private AudioCache $audio;
    /** @var list<array{string, int, array<string, mixed>}> */
    private array $synthesized = [];

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/silent-voice-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/audio', 0775, true);
        $this->audio = new AudioCache($this->root . '/audio');
    }

    protected function tearDown(): void
    {
        foreach ([$this->root . '/index', $this->root . '/audio'] as $directory) {
            foreach (glob($directory . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($directory);
        }
        @rmdir($this->root);
    }

    /**
     * Bracketed notes at either end are not spoken; a line without letters says nothing.
     */
    public function testCleanLine(): void
    {
        self::assertSame('Come closer, friend.', SilentLineVoice::cleanLine("(whispers)  Come closer,\n friend. [smiles]"));
        self::assertSame('', SilentLineVoice::cleanLine('...'));
        self::assertSame('', SilentLineVoice::cleanLine("\xff\xfe"));
    }

    /**
     * Off, empty, the player, an unknown NPC and an NPC without a voice are skipped with their reasons.
     */
    public function testPlanSkipsWithReasons(): void
    {
        $voice = $this->voice();
        self::assertSame('disabled', $voice->plan(['enabled' => false], [['speaker_rid' => self::NPC, 'text' => 'Hello.']])['items'][0]['reason']);
        $plan = $voice->plan(self::ON, [
            ['speaker_rid' => self::NPC, 'text' => '...'],
            ['speaker_rid' => '00000014', 'text' => 'Hello.'],
            ['speaker_rid' => '00BADBAD', 'text' => 'Hello.'],
            ['speaker_rid' => '00000099', 'text' => 'Hello.'],
        ]);
        self::assertSame(['empty', 'not_an_npc', 'unknown_speaker', 'voice_unavailable'], array_column($plan['items'], 'reason'));
        self::assertSame([], $plan['queue']);
    }

    /**
     * Queued lines are made once each, in the NPC's voice, and are then ready to every later lookup.
     */
    public function testPrepareMakesQueuedLinesOnce(): void
    {
        $voice = $this->voice();
        $lines = [['speaker_rid' => self::NPC, 'text' => 'Follow me.'], ['speaker_rid' => self::NPC, 'text' => 'Follow me.'], ['speaker_rid' => self::NPC, 'text' => 'Quickly now.']];
        $plan = $voice->plan(self::ON, $lines);
        self::assertSame(['queued', 'queued', 'queued'], array_column($plan['items'], 'state'));
        self::assertCount(2, $plan['queue']);

        self::assertSame(SilentLineVoice::ADMIT_START, $voice->admit(self::SESSION, self::CHAIN, $plan['queue']));
        self::assertSame('queued', $voice->lookup(self::ON, self::SESSION, self::NPC, 'Follow me.')['state']);
        $voice->prepare(self::SESSION, self::CHAIN);

        self::assertCount(2, $this->synthesized);
        self::assertSame([self::NPC, 7], array_slice($this->synthesized[0], 0, 2));
        self::assertSame('voice-7', $this->synthesized[0][2]['voice_id']);
        $ready = $voice->lookup(self::ON, self::SESSION, self::NPC, '(sighs) Follow me.');
        self::assertSame('ready', $ready['state']);
        self::assertSame('Follow me.', $ready['text']);
        self::assertSame(500, $ready['duration_ms']);
        self::assertSame(['ready', 'ready', 'ready'], array_column($voice->plan(self::ON, $lines)['items'], 'state'));
    }

    /**
     * A cancel or a newer chain stops the older chain's work before its next line.
     */
    public function testCancelAndNewChainStopPreparation(): void
    {
        $voice = $this->voice();
        $queue = $voice->plan(self::ON, [['speaker_rid' => self::NPC, 'text' => 'One.']])['queue'];
        $voice->admit(self::SESSION, self::CHAIN, $queue);
        self::assertTrue($voice->cancel(self::SESSION, self::CHAIN));
        self::assertFalse($voice->cancel(self::SESSION, self::OTHER_CHAIN));
        $voice->prepare(self::SESSION, self::CHAIN);
        self::assertSame([], $this->synthesized);

        $voice->admit(self::SESSION, self::CHAIN, $queue);
        $voice->admit(self::SESSION, self::OTHER_CHAIN, $voice->plan(self::ON, [['speaker_rid' => self::NPC, 'text' => 'Two.']])['queue']);
        $voice->prepare(self::SESSION, self::CHAIN);
        self::assertSame([], $this->synthesized);
        $voice->prepare(self::SESSION, self::OTHER_CHAIN);
        self::assertSame(['Two.'], array_map(static fn (array $call): string => $call[2]['text'], $this->synthesized));
    }

    /**
     * A failed synthesis is logged, the line stays missing and the worker goes on with the next one.
     */
    public function testFailedLineStaysMissing(): void
    {
        $voice = $this->voice(fail: 'Bad.');
        $queue = $voice->plan(self::ON, [['speaker_rid' => self::NPC, 'text' => 'Bad.'], ['speaker_rid' => self::NPC, 'text' => 'Good.']])['queue'];
        $voice->admit(self::SESSION, self::CHAIN, $queue);
        $voice->prepare(self::SESSION, self::CHAIN);
        self::assertSame('missing', $voice->lookup(self::ON, self::SESSION, self::NPC, 'Bad.')['state']);
        self::assertSame('ready', $voice->lookup(self::ON, self::SESSION, self::NPC, 'Good.')['state']);
    }

    /**
     * A SilentLineVoice on temporary folders: NPC 0001A2B3 is character 7 with a voice, 00000099 is character 9 without one.
     */
    private function voice(?string $fail = null): SilentLineVoice
    {
        return new SilentLineVoice(
            $this->root . '/index',
            $this->audio,
            static fn (string $rid): ?int => match ($rid) {
                self::NPC => 7,
                '00000099' => 9,
                default => null,
            },
            static fn (int $characterId): ?array => $characterId === 7 ? ['connector_id' => 3, 'voice_id' => 'voice-7', 'filter_id' => 'none'] : null,
            function (string $rid, int $characterId, array $line) use ($fail): string {
                if ($line['text'] === $fail) {
                    throw new \RuntimeException('provider down');
                }
                $this->synthesized[] = [$rid, $characterId, $line];
                $file = hash('sha256', $line['text']) . '.wav';
                file_put_contents($this->audio->getPath($file), self::wav(500));

                return $file;
            },
        );
    }

    /**
     * A silent 16-bit mono 16 kHz WAV of the given length.
     */
    private static function wav(int $milliseconds): string
    {
        $data = str_repeat("\0", intdiv(32000 * $milliseconds, 1000));

        return 'RIFF' . pack('V', 36 + strlen($data)) . 'WAVEfmt ' . pack('VvvVVvv', 16, 1, 1, 16000, 32000, 2, 16) . 'data' . pack('V', strlen($data)) . $data;
    }
}
