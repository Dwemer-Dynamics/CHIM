// The chat's Perform mode: the player types what a song is about, the chat closes, and the server's bard pipeline
// writes the verse and records the song (POST music/perform "start", answered 202). The song arrives later in a
// "player_song" message, and the player's character plays it as a bard song: the player's voice and lyric
// subtitles, with no animation. Once it has played to the end, the game names the NPCs nearby ("performed"), and the server gives them
// the title and lyrics so they remember it. A load drops it, and an interrupted song is not remembered.

#pragma once

#include "core/LoadEpoch.h"

#include <nlohmann/json.hpp>

#include <cstddef>
#include <string>

namespace chim {
    class PlayerSong {
    public:
        static constexpr auto PATH = "/api/v1/music/perform";
        static constexpr auto MESSAGE_TYPE = "player_song";
        // The longest topic, in UTF-8 bytes, as the chat page and the server accept it.
        static constexpr std::size_t MAX_TOPIC_BYTES = 300;

        // Game thread. Why Perform cannot be offered right now, or "" when it can.
        static std::string problem();

        // Game thread. Asks the server to compose a song about argTopic for argSession. Returns false, sending nothing,
        // when the topic or the game state is refused; argProblem then says why.
        static bool begin(const LoadSession& argSession, const std::string& argTopic, std::string& argProblem);

        // Any thread. A queued message was announced; only this load's pending "player_song" message is read.
        static void onMessageAvailable(const nlohmann::json& argFrame);
    };
}
