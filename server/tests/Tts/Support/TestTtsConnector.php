<?php

/**
 * Builds TTS connector entities in memory for tests, without the database.
 */
declare(strict_types=1);

namespace Chim\Tests\Tts\Support;

use Chim\Core\Entities\System\TtsConnector;

final class TestTtsConnector extends TtsConnector
{
    /**
     * Creates a connector from column values, starting from a working local audio.cpp setup.
     *
     * @param array<string, mixed> $values Property names and values that replace the defaults.
     */
    public function __construct(array $values = [])
    {
        $defaults = [
            'id' => 4,
            'driver' => 'pockettts',
            'label' => 'audio.cpp',
            'url' => 'http://127.0.0.1:8086',
            'apiBadgeId' => null,
            'voiceField' => 'voiceid',
            'metadata' => ['language' => 'en'],
        ];

        foreach (array_replace($defaults, $values) as $property => $value) {
            $this->{$property} = $value;
        }
    }
}
