<?php

/**
 * Resolves the loaded save's selected narrator voice for one inline narration part.
 *
 * The checkpoint is the narrator manifest the game already committed for this playthrough.
 * Only the selected narrator that is not bound to an object is used, and only its stored
 * voice and profile. Nothing is generated, and the narrator's private history is not read.
 * A missing selection, profile, voice or connector means the direction is shown as text.
 */
declare(strict_types=1);

namespace Chim\Managers\ListenerManager;

use Chim\Core\Entities\System\NarratorBranches;
use Chim\Core\Entities\System\Profile;
use Chim\Managers\CharacterManager\NpcVoice;
use Chim\Managers\MessageHandler\Message\MessageRequest;
use Throwable;

final class InlineNarrationAudio
{
    /**
     * Returns the selected narrator's voice and profile, or null when this manifest cannot speak a direction.
     *
     * @param callable(string, string): ?array $definition Looks up one stored definition. It must not read history.
     * @return array{profile_id: int|null, voice: string}|null
     */
    public static function selection(array $manifest, callable $definition): ?array
    {
        $selected = $manifest['selected'] ?? null;
        $entries = $manifest['narrators'] ?? null;
        if (!is_string($selected) || $selected === '' || !is_array($entries) || !isset($entries[$selected]) || !is_array($entries[$selected])) {
            return null;
        }
        $entry = $entries[$selected];
        if (!is_string($entry['definition'] ?? null) || $entry['definition'] === '') {
            return null;
        }
        $settings = $definition($selected, $entry['definition']);
        if (!is_array($settings)) {
            return null;
        }
        $voice = $settings['voice'] ?? null;
        $profileId = $settings['profile_id'] ?? null;
        if (!is_string($voice) || strlen($voice) > 256
            || ($profileId !== null && (!is_int($profileId) || $profileId < 1))) {
            return null;
        }

        return ['profile_id' => $profileId, 'voice' => trim($voice)];
    }

    /**
     * Returns the connector and voice for this playthrough's checkpoint, or null when narration stays text.
     *
     * @return array{connector_id: int, voice_id: string}|null
     */
    public static function route(string $playthroughId, mixed $checkpoint): ?array
    {
        if (!is_string($checkpoint) || preg_match(MessageRequest::REQUEST_ID_PATTERN, $checkpoint) !== 1) {
            return null;
        }
        try {
            $branches = NarratorBranches::open($playthroughId);
            $manifest = $branches->manifest($checkpoint);
            if (!is_array($manifest)) {
                return null;
            }
            $selected = self::selection($manifest, static fn (string $narrator, string $definition): ?array => $branches->definition($narrator, $definition));
            if ($selected === null || ($selected['profile_id'] !== null && Profile::findById($selected['profile_id']) === null)) {
                return null;
            }
            $connectorId = NpcVoice::forProfile($selected['profile_id'])['connector_id'];
            if (!is_int($connectorId)) {
                return null;
            }

            return ['connector_id' => $connectorId, 'voice_id' => $selected['voice']];
        } catch (Throwable $exception) {
            \Chim\Lib\SoftFailure::log('InlineNarrationAudio', 'Choosing the narration voice', $exception);
            return null;
        }
    }
}
