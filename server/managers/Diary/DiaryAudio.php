<?php

/** Reads one section of a saved diary in the author's voice on explicit request. */
declare(strict_types=1);

namespace Chim\Managers\Diary;

use Chim\Core\Entities\System\RequestedDiary;
use Chim\Managers\CharacterManager\VoicePreview;
use DomainException;
use InvalidArgumentException;

final class DiaryAudio {
    /** Return WAV bytes and whether the reader can request another section. */
    public static function read(array $input): array {
        $character = $input['character_id'] ?? null;
        $entry = $input['entry_id'] ?? null;
        $part = $input['part'] ?? null;
        if (count($input) !== 6 || ($input['author_kind'] ?? null) !== 'npc'
            || !is_int($character) || $character < 1 || $character > 2147483647
            || !is_string($entry) || (string) (int) $entry !== $entry || (int) $entry < 1
            || !is_int($part) || $part < 0 || $part >= 32) {
            throw new InvalidArgumentException();
        }
        $playthrough = RequestedDiary::checkUuid($input['playthrough_id'] ?? null);
        $session = RequestedDiary::checkUuid($input['session_id'] ?? null);
        $text = RequestedDiary::audioText($playthrough, $session, $character, (int) $entry);
        [$section, $more] = self::section($text, $part);
        $wav = (new VoicePreview())->synthesize($character, $section, privateText: true);
        // A save may have been loaded or the entry removed while the voice service was working.
        if (RequestedDiary::audioText($playthrough, $session, $character, (int) $entry) !== $text) {
            throw new DomainException('entry_unavailable');
        }

        return [$wav, $more];
    }

    /** Fit each call within the preview limit, breaking long words only when necessary. */
    public static function section(string $text, int $part): array {
        $remaining = trim((string) preg_replace('/\s+/u', ' ', $text));
        for ($index = 0; $remaining !== ''; ++$index) {
            $length = VoicePreview::MAX_TEXT_CHARACTERS;
            if (mb_strlen($remaining) > $length) {
                $space = mb_strrpos(mb_substr($remaining, 0, $length + 1), ' ');
                if ($space !== false && $space >= $length / 2) {
                    $length = $space;
                }
            }
            $section = mb_substr($remaining, 0, $length);
            $remaining = ltrim(mb_substr($remaining, $length));
            if ($index === $part) {
                return [$section, $remaining !== ''];
            }
        }

        throw new DomainException('entry_unavailable');
    }
}
