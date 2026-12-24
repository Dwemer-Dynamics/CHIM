// Asks the player what to do with an archived save rollback. When a load (or a late save) rewinds at
// least timeline.rollback_prompt_days in-game days, the server's save answer carries a `rollback`
// object: the discarded events and memories were already moved into a timeline branch and the live
// data is already rewound. Nothing waits for this prompt. Once the game world is clear the player is
// asked Keep, Delete or Later (ConfirmationView, else the game's message box), and only Keep or
// confirmed Delete is posted to /api/v1/save/rollback-decision. A closed, ignored or withdrawn prompt sends
// nothing: the branch then stays pending, which the server treats as kept, and the Control Panel's
// Playthrough Management > Other timelines can still answer it. See docs/design/prisma-overlays.md.

#pragma once

#include "core/LoadEpoch.h"
#include "ui/ConfirmationView.h"

#include <nlohmann/json.hpp>

#include <chrono>
#include <cstdint>
#include <optional>
#include <string>

namespace chim {
    class RollbackPrompt {
    public:
        static constexpr auto DECISION_PATH = "/api/v1/save/rollback-decision";
        // The clear world must last this long before the question appears, so it never lands on the
        // first frames after a load screen.
        static constexpr auto SETTLE_TIME = std::chrono::seconds(3);
        // An unanswered question is dropped after this long; the archive then stays pending.
        static constexpr auto GIVE_UP_AFTER = std::chrono::minutes(30);
        // A question interrupted by a game menu is asked again once the world is clear, at most this
        // many times in all.
        static constexpr int MAX_OPENINGS = 3;

        // One archived rollback of the session it was reported in.
        struct Offer {
            LoadSession  session;
            std::string  branchId;
            double       days = 0.0;
            std::int64_t events = 0;
            std::int64_t memories = 0;
        };

        // Any thread. The `rollback` object of a save/loaded or save/created answer, or nothing when
        // the answer has none, it is malformed, or it is no longer pending.
        static std::optional<Offer> parse(const nlohmann::json& argBody, const LoadSession& argSession);

        // Any thread. Moves argOffer to the game thread and keeps it while its session is the one
        // played. A newer offer replaces an older one.
        static void offer(Offer argOffer);

        // Game thread, after each player update: shows the question once the world is clear, and
        // withdraws it when its session ended or it waited too long. Returns at once when none waits.
        static void poll();

        // Game thread. The text shown to the player.
        static std::string message(const Offer& argOffer);

    private:
        enum class Stage { WAITING, IN_VIEW, IN_BOX };

        // True while the player fights, is dead or bleeds out; an open question is withdrawn then.
        static bool playerBusy();

        // True when the player can be asked now: loaded, alive and not bleeding out, out of combat,
        // with movement and activation enabled, unpaused, in the foreground, and with no game menu
        // (the whole ConfirmationView::INTERRUPTING_MENUS list), chat or other CHIM dialog on screen.
        static bool worldClear();

        // Wait for uninterrupted play before showing either post-load dialog.
        static bool worldSettled(bool argImmediate);

        // Shows the question in ConfirmationView, else in the game's message box.
        static void ask();

        // Answers from ConfirmationView and from the message box (button index), on the game thread.
        static void onViewAnswer(std::uint64_t argToken, std::uint64_t argEpoch, ConfirmationView::RollbackAnswer argAnswer);
        static void onBoxAnswer(std::uint64_t argToken, std::uint64_t argEpoch, std::int32_t argButton);

        // Only a second, separately opened question may send a delete decision.
        static void finish(std::uint64_t argToken, std::uint64_t argEpoch, const char* argDecision);

        // Posts the decision, tied to the offer's epoch so a newer load withdraws it.
        static void send(const Offer& argOffer, const char* argDecision);

        // Game thread only.
        static inline std::optional<Offer>                    pending;
        static inline Stage                                   stage = Stage::WAITING;
        static inline ConfirmationView::Kind                 question = ConfirmationView::Kind::ROLLBACK;
        // RollbackPrompt numbers its own openings. The numbers may equal another caller's tokens:
        // ConfirmationView also compares the question kind, and the message box answers only here.
        static inline std::uint64_t                           token = 0;
        static inline std::uint64_t                           nextToken = 0;
        static inline int                                     openings = 0;
        static inline std::chrono::steady_clock::time_point   offeredAt{};
        static inline std::optional<std::chrono::steady_clock::time_point> clearSince;
    };
}
