<?php

/**
 * Names the HerikaServer TTS Studio providers and the operations their APIs actually support.
 *
 * PocketTTS has two protocols. audio.cpp speaks a local sample by reference and
 * has no upload or delete. The older API uses the same speaker routes as XTTS.
 * Cloud providers keep a voice-id cache; unsync forgets that cache, and delete
 * removes a clone only when this server created it.
 */
declare(strict_types=1);

namespace Chim\Managers\TtsStudio;

final class StudioCatalog
{
    public const TEST_TEXT = 'CHIM has been described as the secret syllable of royalty, and can be considered a form of Apotheosis';

    public const MAX_SPEAKERS = 500;

    public const MAX_LIBRARIES = 32;

    public const MAX_MESSAGE = 300;

    /**
     * @var array<string, array{driver: string, label: string, family: string}>
     */
    public const PROVIDERS = [
        'pockettts' => ['driver' => 'pockettts', 'label' => 'PocketTTS', 'family' => 'local'],
        'chatterbox' => ['driver' => 'chatterbox', 'label' => 'Chatterbox', 'family' => 'local'],
        'xtts' => ['driver' => 'xtts-fastapi', 'label' => 'XTTS', 'family' => 'local'],
        'higgs' => ['driver' => 'higgs', 'label' => 'Higgs TTS 3', 'family' => 'local'],
        'omnivoice' => ['driver' => 'omnivoice', 'label' => 'OmniVoice', 'family' => 'local'],
        'cartesia' => ['driver' => 'cartesia', 'label' => 'Cartesia', 'family' => 'cloud'],
        'inworld' => ['driver' => 'inworld', 'label' => 'Inworld', 'family' => 'cloud'],
    ];

    /**
     * @return list<array<string, mixed>>
     */
    public static function inventory(): array
    {
        $rows = [];
        foreach (self::PROVIDERS as $id => $provider) {
            $rows[] = [
                'id' => $id,
                'driver' => $provider['driver'],
                'label' => $provider['label'],
                'family' => $provider['family'],
                'batch' => 'single',
                'operations' => self::operations($id),
            ];
        }

        return $rows;
    }

    public static function idForDriver(string $driver): ?string
    {
        $driver = strtolower(trim($driver));
        foreach (self::PROVIDERS as $id => $provider) {
            if ($provider['driver'] === $driver) {
                return $id;
            }
        }

        return null;
    }

    /**
     * Returns the operations a provider supports in each protocol it has.
     *
     * sync and resync of a local provider are both POST /upload_sample with
     * force=true. There is no separate resync route. unsync exists only for
     * the cloud voice-id cache. clear_cache forgets that cache and does not
     * delete remote voices or local samples.
     *
     * @return array<string, array<string, bool>>
     */
    public static function operations(string $provider): array
    {
        $local = [
            'list_speakers' => true,
            'sync' => true,
            'resync' => true,
            'unsync' => false,
            'delete' => true,
            'clear_cache' => false,
            'libraries' => false,
            'test' => true,
        ];

        return match ($provider) {
            'higgs' => ['audio_cpp' => array_replace($local, ['sync' => false, 'resync' => false, 'delete' => false])],
            'xtts', 'chatterbox' => ['standard' => $local],
            'pockettts' => [
                'standard' => $local,
                'audio_cpp' => [
                    'list_speakers' => true,
                    'sync' => false,
                    'resync' => false,
                    'unsync' => false,
                    'delete' => false,
                    'clear_cache' => false,
                    'libraries' => false,
                    'test' => true,
                ],
            ],
            'omnivoice' => [
                'standard' => [
                    'list_speakers' => true,
                    'sync' => true,
                    'resync' => true,
                    'unsync' => false,
                    'delete' => true,
                    'clear_cache' => false,
                    'libraries' => true,
                    'test' => true,
                ],
            ],
            'cartesia', 'inworld' => [
                'account' => [
                    'list_speakers' => true,
                    'sync' => true,
                    'resync' => true,
                    'unsync' => true,
                    'delete' => true,
                    'clear_cache' => true,
                    'libraries' => false,
                    'test' => true,
                ],
            ],
            default => [],
        };
    }

    public static function supports(string $provider, string $mode, string $operation): bool
    {
        $modes = self::operations($provider);

        return (bool) ($modes[$mode][$operation] ?? false);
    }
}
