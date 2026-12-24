// The one builder of scene_observation, which goes with every request that asks an NPC to speak: a typed or spoken
// line, an observation turn, a Rechat follow-up, and a companion, bored or event comment.
//
// Everything is read at the moment of the request, on the game thread; nothing is polled or kept. A line that already
// carries its location, actors, condition and inventory adds only the speaker's state and the player's look. A line
// without a player utterance also adds the location, the actors around, and each possible speaker's equipped items
// and condition. Counts are bounded, and no skill, spell or full inventory is read for those lines.

#pragma once

#include <nlohmann/json.hpp>

#include <cstddef>
#include <vector>

namespace chim {
    // Builds scene_observation and the state marks on actor rows, only for a server that advertises them.
    class SceneObservation {
    public:
        static constexpr auto FIELD = "scene_observation";
        // Most speakers one request may offer, as many as an event comment's candidates.
        static constexpr std::size_t MAX_SPEAKERS = 8;
        static constexpr std::size_t MAX_PRESENT = 16;
        static constexpr std::size_t MAX_COMPANIONS = 8;
        // Most factions one speaker row lists.
        static constexpr std::size_t MAX_FACTIONS = 32;

        // For a line that already carries the scene: the speaker's state and the player's look. Null when the server
        // does not read the field, off the game thread, or when nothing was read.
        static nlohmann::json forLine(RE::Actor* argSpeaker);

        // For a line without a player utterance: location, actors, the player's look, and each speaker's state,
        // equipped items and condition. argSpeakers holds the one speaker, or every candidate the server picks from.
        // Null when the server does not read the field or off the game thread.
        static nlohmann::json forUnpromptedLine(const std::vector<RE::Actor*>& argSpeakers);

        // Adds busy, restrained, unconscious, sleeping and hostile (to the player) to one actor row, each only when
        // true, and only for a server that reads them.
        static void markActor(nlohmann::json& argRow, RE::Actor* argActor, RE::Actor* argPlayer);

    private:
        // True when this request may carry the observation: the server reads it and this is the game thread.
        static bool wanted();

        // {rid, state, factions}, with argWithBody also equipped and condition; null when argActor cannot be read.
        static nlohmann::json speaker(RE::Actor* argActor, bool argWithBody);

        // The player's race, sex, visible gear, weapon drawn, sneaking and in combat; null without a player.
        static nlohmann::json player();

        // The visible gear of argActor as [{name, slot}].
        static nlohmann::json equipped(RE::Actor* argActor);

        // The loaded actors around the player, nearest first within the limits above.
        static nlohmann::json actors();
    };
}
