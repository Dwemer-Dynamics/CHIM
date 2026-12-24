// Combat barks are rechecked on the game thread before sending and throughout playback.
// Multichat can pair two distinct fighters per cadence. Each owns its chain, handle,
// validation tickets, expiry, receipt and cancellation. Other speech still takes priority.
//
// A server without a dialogue.combat_bark route would handle the request as ordinary dialogue, so nothing
// is chosen or sent unless the current connection's health answer carries server.capabilities.combat_bark
// as exactly JSON true (ServerHandshake::combatBarkGeneration). The generation of that answer is captured
// when a speaker is chosen and must still be the same at the recheck, on the API worker right before
// the request is written, and through playback; otherwise the bark is dropped. A server may advertise
// combat_bark only once it binds a bark result to its live speaker at playback and can cancel a bark on
// its own (dialogue.cancel with combat_bark_only).

#pragma once

#include "core/LoadEpoch.h"

#include <nlohmann/json_fwd.hpp>

#include <array>
#include <atomic>
#include <chrono>
#include <cstddef>
#include <cstdint>
#include <memory>
#include <vector>
#include <random>
#include <string>

namespace chim {
    struct SpeechLine;

    // Picks and sends one or two combat barks per cadence, from the qualified player update only, and
    // owns the playback binding and cancellation of each bark.
    class CombatBark {
    public:
        static constexpr auto REQUEST_TYPE = "dialogue.combat_bark";
        static constexpr auto RESULT_KIND = "combat_bark";
        static constexpr auto CANCEL_PATH = "/api/v1/dialogue/cancel";
        // Time between two looks for a fighting NPC, as GlobalCombatBarksPeriod in the original plugin.
        static constexpr auto CADENCE = std::chrono::seconds(30);
        // Age limit of one request until its line starts, counted from send(). Past it the API worker
        // drops the request unsent, the speaker refuses a late result, and the player update retires it.
        // A started line holds the slot until it ends.
        static constexpr auto REQUEST_LIFETIME = std::chrono::seconds(15);
        // Time between two checks of the speaker while a bark is outstanding. A check the speech worker
        // asks for right before playback is answered on the next update regardless.
        static constexpr auto RECHECK_INTERVAL = std::chrono::milliseconds(100);
        // Longest wait of the speech worker for that game-thread check, as for companion comments.
        static constexpr auto VALIDATION_TIMEOUT = std::chrono::milliseconds(350);
        // Most high-process actors read in one look, and most fighting NPCs kept to pick from.
        static constexpr std::size_t MAX_ACTORS_SCANNED = 128;
        static constexpr std::size_t MAX_CANDIDATES = 16;

        // The one CombatBark of the plugin.
        static CombatBark& get();

        // Game thread, from the qualified player update. Most calls only compare a clock; the actor list
        // is read once per CADENCE while the server accepts combat barks, a chosen NPC is checked once
        // more on the next call before sending, and an outstanding bark's speaker is rechecked.
        void onPlayerUpdate(RE::PlayerCharacter& argPlayer);

        // API worker: ties a combat_bark result to its outstanding request and hands it the playback
        // witness. False, leaving argLine untouched, when the result is not this request's own line or
        // the request is no longer current; the caller then reports the line skipped.
        bool bind(SpeechLine& argLine, const nlohmann::json& argResult, const std::string& argConversation);

        // Any thread: retires the outstanding bark, stops its own line and cancels it on the server.
        // Meant for player input and lifecycle edges; a choice waiting for its recheck is dropped too.
        void invalidate(const char* argReason);

        // Any thread, read-only: true only while any outstanding bark is still current(), whether its
        // request is pending or its line is playing. The idle poll stays quiet while it is true.
        bool ownsOutput() const;

    private:
        // The NPC chosen by one look, bound to its live actor, the player's cell, the load it was seen in,
        // the input generation and the server answer that accepted combat barks.
        struct Selection {
            RE::ActorHandle handle;
            RE::FormID formId = 0;
            RE::TESObjectCELL* cell = nullptr;
            std::string rid;
            std::int64_t characterId = 0;
            LoadSession session;
            std::uint64_t capability = 0;
            std::uint64_t input = 0;
        };

        // One request in flight. Only the game thread updates nextRecheck and resolves the
        // actor handle. Other workers read immutable request data and the shared atomics.
        struct Request {
            Selection selection;
            std::size_t slot = 0;
            std::string conversation;
            std::chrono::steady_clock::time_point nextRecheck{}; // Game thread only.
            std::string chainId;
            std::int64_t gamets = 0;
            std::int64_t gametm = 0;
            std::uint64_t connection = 0;
            std::chrono::steady_clock::time_point expires;
            std::atomic_bool claimed{false};
            std::atomic_bool started{false};
            std::atomic_bool settled{false};
            std::atomic_uint64_t validationRequested{0};
            std::atomic_uint64_t validationPassed{0};
        };

        CombatBark() = default;

        // Reads up to MAX_ACTORS_SCANNED high-process actors and picks distinct managed NPCs fighting in the
        // player's cell at random. Nothing when none qualifies.
        std::vector<Selection> chooseSpeakers(RE::PlayerCharacter& argPlayer, const LoadSession& argSession);

        // True while the chosen actor is still the same live, managed NPC, fighting in the cell it was
        // chosen in, the player is still in that cell in the same load, no input came since the choice,
        // and the server answer that accepted combat barks is still the current one.
        bool stillEligible(const Selection& argSelection, RE::PlayerCharacter& argPlayer) const;

        // True while input is not blocked and no speech, push-to-talk take, companion comment, narrator reply
        // or earlier bark is in progress. Only reads the other features' state.
        bool idle() const;

        // Game thread: rechecks the outstanding bark every RECHECK_INTERVAL, or at once when the speech
        // worker asked, and retires it with a server cancel when it no longer qualifies.
        void watch(const std::shared_ptr<Request>& argRequest, RE::PlayerCharacter& argPlayer, std::chrono::steady_clock::time_point argNow);

        // Queues dialogue.combat_bark for argSelection; each fighter owns a separate slot.
        void send(const Selection& argSelection, std::size_t argSlot, const std::string& argChain, const std::string& argPartner,
        const std::string& argConversation);

        // Any thread: true while argRequest still owns the slot, in the same load, input generation,
        // server connection and combat bark capability generation, and its line has started or it is
        // younger than REQUEST_LIFETIME.
        bool current(const std::shared_ptr<Request>& argRequest) const;

        // Any thread: frees the slot only when argRequest still holds it, then stops its line if that line
        // is playing and, with argNotifyServer in the same load, posts the bark-only cancel.
        void retire(const std::shared_ptr<Request>& argRequest, bool argNotifyServer);

        // Game-thread state: the last LoadEpoch::ready() value seen (0 while no load is ready), the next
        // look, the next recheck of an outstanding bark and a choice waiting for its recheck.
        std::uint64_t epoch = 0;
        std::chrono::steady_clock::time_point nextLook{};
        std::vector<Selection> selections;
        std::mt19937 random{std::random_device{}()};

        std::array<std::atomic<std::shared_ptr<Request>>, 2> pending{};
        // Raised by invalidate(); a choice or request of an older generation is no longer current.
        std::atomic_uint64_t inputGeneration{0};
    };
}
