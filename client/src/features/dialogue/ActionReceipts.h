// Opt-in outcome reports for a two-step dialogue.action the server marked with action_receipt: 1.
// One POST /api/v1/dialogue/action-receipt names that message and says what the game observed.
// A load or a dropped server link invalidates reports that have not been sent; they are not sent later.
// See docs/design/dialogue-actions.md.

#pragma once

#include "core/LoadEpoch.h"

#include <nlohmann/json.hpp>

#include <atomic>
#include <cstdint>
#include <functional>
#include <optional>
#include <string>

namespace chim {
    // The fields the server asked to hear back, copied when the action message was accepted.
    struct ActionReceipt {
        std::int64_t messageId = 0;
        std::string originRequestId;
        std::string chainId;
        LoadSession session;
        std::string ownerRid;
        // 0 for a narrator action, which has no NPC; its report sends character_id null.
        std::int64_t characterId = 0;
        std::string action;
        // invalidate() value when this report was created. A later load or disconnect does not match.
        std::uint64_t dropGeneration = 0;
        bool directReply = false;
        // Only a validated group order can offer a voice after the game applies it.
        std::function<void()> onGroupApplied;
    };

    // Posts action receipts and drops the ones a load or disconnect overtook. No queue of its own:
    // each report is one ApiClient post, or it is dropped.
    class ActionReceipts {
    public:
        // dialogue.request flag. The server's mark on one action message is action_receipt, integer 1.
        static constexpr auto CAPABILITY = "action_receipts";
        static constexpr auto PATH = "/api/v1/dialogue/action-receipt";
        // result.kind of a narrator.action and the owner it names: the player, who receives the effect.
        static constexpr auto NARRATOR_KIND = "narrator_action";
        static constexpr auto PLAYER_RID = "00000014";

        enum class Outcome : std::uint8_t { APPLIED, REFUSED, CANCELLED, EXPIRED, FAILED, UNKNOWN };

        static ActionReceipts& get();

        // True only when the action payload's own action_receipt is the integer 1.
        static bool requested(const nlohmann::json& argPayload);

        // A report for that message, or nothing when the flag is absent or a required field is unusable.
        // An unusable field is logged and not replaced with a guess.
        static std::optional<ActionReceipt> prepare(std::int64_t argMessageId, const nlohmann::json& argPayload, const LoadSession& argSession);

        // Any thread: raises the generation so reports created before this are not posted.
        void invalidate();

        // Any thread: posts one outcome when the report is still current. A stale report is logged and not sent.
        // argReason is a short code; an unknown code is left off the body. Nothing is posted twice and nothing is retried.
        // argOnRecorded, when set, runs on the game thread only after a 2xx body whose status is "recorded"
        // and whose follow_up is the integer 1. Any other answer, including an older server that omits the
        // field, does not call it. The call is scheduled once. A load that wins before that task runs skips it.
        // argFields, when an object, adds only the known-spell selection keys. Other actions leave it empty.
        void report(const ActionReceipt& argReceipt, Outcome argOutcome, const char* argReason,
            std::function<void()> argOnRecorded = {}, const nlohmann::json& argFields = nlohmann::json::object());

        // Any thread: true when argReceipt was created for the drop generation that is still current.
        bool current(const ActionReceipt& argReceipt) const;

        // Any thread: logs a local drop and does not post. Used when a load or disconnect already ended the action.
        void discard(const ActionReceipt& argReceipt);

    private:
        ActionReceipts() = default;

        std::atomic<std::uint64_t> dropGeneration{1};
    };
}
