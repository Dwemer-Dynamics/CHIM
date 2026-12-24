<?php

/** Local operator preview. No game turn, scene or character history is created. */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Managers\Bard\BardSong;
use Chim\Managers\Bard\MusicProvider;
use Chim\Managers\CharacterManager\NpcDialogueModel;
use Chim\Managers\ConfigManager\ConfigManager;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}
$clone = $argc === 4 && $argv[1] === '--clone-authorised-wav';
if (!$clone && ($argc !== 3 || $argv[1] !== '--generate' || trim($argv[2]) === '')) {
    fwrite(STDERR, "Usage: php bin/bard-preview.php --clone-authorised-wav 'voice name' /path/to/sample.wav (uploads to ElevenLabs and creates an account voice)\n");
    fwrite(STDERR, "Usage: php bin/bard-preview.php --generate 'public song topic' (may use credits)\n");
    exit(2);
}

require __DIR__ . '/../vendor/autoload.php';

try {
    Database::boot();
    if ($clone) {
        $provider = new MusicProvider('eleven', '', static fn (): bool => false);
        $voice = $provider->cloneAuthorisedWav($argv[2], $argv[3]);
        echo 'ElevenLabs voice ID: ' . $voice['voice_id'] . PHP_EOL;
        if ($voice['requires_verification'] ?? true) {
            echo 'Complete verification in ElevenLabs before assigning this voice.' . PHP_EOL;
        }
        exit(0);
    }
    $provider = (new ConfigManager())->get(ConfigManager::MUSIC_CONNECTOR_ID);
    if ($provider === 0) {
        throw new RuntimeException();
    }
    $song = BardSong::prepare($provider, trim($argv[2]), 'admin-preview', 0, 'Bard',
        NpcDialogueModel::connectorFor(null)['connector_id'], 'bard-' . bin2hex(random_bytes(12)), static fn (): bool => false);
    echo $song['audio']['audio_path'] . PHP_EOL;
} catch (Throwable) {
    if ($clone) {
        fwrite(STDERR, "Could not confirm voice creation. Check ElevenLabs before retrying, then check the global key and WAV file.\n");
        exit(1);
    }
    fwrite(STDERR, "Preview unavailable. Check the music provider, global key, dialogue model, limits and ffmpeg.\n");
    exit(1);
}
