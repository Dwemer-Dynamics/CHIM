// Direct typed and spoken known-spell cast. The captured actor and target handles, the spell form
// and the one-shot token are checked on the game thread before CHIM_Helpers.CastOwnedSpell runs.
// That helper calls beginCastSpell and, only when it returns true, Spell.Cast on the typed spell.
// Applied is posted only from the exact caster and spell. An actor target also needs that spell's
// effect to be absent in a qualified reading before Spell.Cast and present afterward. A pre-existing
// effect, an ambiguous reading, a location cast and a cast that was only dispatched stay unknown
// with dispatch_confirmed. No coordinates are passed.
//
// DialogueActions calls onAction for a direct cast_known_spell. The captured owner, target, load
// and cast_spell connection are checked again before Spell.Cast. The server accepts cancelled with
// superseded and expired with lifetime. This cast does not send those outcomes. A later line does
// not clear a claim already taken. The witness window is local; when it ends after dispatch, the
// receipt is unknown with dispatch_confirmed. Rechat, Director, concentration, constant-effect and
// the donor's other cast modes are later work. Nothing is saved.

#pragma once

#include "core/LoadEpoch.h"
#include "features/actions/CastSpellCapture.h"
#include "features/dialogue/ActionReceipts.h"

#include <nlohmann/json.hpp>

#include <atomic>
#include <chrono>
#include <cstdint>
#include <mutex>
#include <optional>
#include <string>

namespace chim {
    // One direct-line cast for the offer CastSpellCapture stored. It does not offer a new line.
    class CastSpellExecute {
    public:
        // How long a cast event or a target effect may still belong to the token. A later cast of the
        // same spell is not reported as this request once the window has closed.
        static constexpr auto OBSERVATION_WINDOW = std::chrono::seconds(4);

        // The one executor of the plugin.
        static CastSpellExecute& get();

        // API worker. Accepts one direct-line dialogue.action whose result is cast_known_spell.
        // Refuses a rechat parent and does not accept a Director scene. argReceipt is required; without
        // it nothing is cast. The captured owner, target, load and connection are claimed once.
        void onAction(std::int64_t argMessageId, const LoadSession& argSession, const nlohmann::json& argPayload,
            std::optional<ActionReceipt> argReceipt);

        // Any thread. Last check for this one-shot token. True only when Spell.Cast may be the next call.
        // Off the game thread only the state checks and the FormIDs are compared; the request task read the caster,
        // spell, target and effect baseline on the game thread just before it queued the helper.
        bool begin(RE::Actor* argCaster, RE::SpellItem* argSpell, RE::Actor* argTarget, const std::string& argToken);

        // Qualified thread. Spell.Cast has returned for this token. A cast event from before this return can
        // count only when it matched this token's caster and spell and the window is still open.
        // An unqualified call does not read the cast. A window that has already ended stays unknown with dispatch_confirmed.
        // Papyrus queues one proof hop. The helper return is not a witnessed cast.
        void note(RE::Actor* argCaster, RE::SpellItem* argSpell, RE::Actor* argTarget, const std::string& argToken);

        // Game thread, from the spell-cast event. Ignored until begin has accepted the token.
        // Only this caster handle and this spell form can prove the cast.
        void onSpellCast(RE::Actor* argCaster, RE::FormID argSpellId);

        // Game thread, from the existing player update. Expires a watch whose window has ended.
        // Returns at once when no cast is waiting.
        void onPlayerUpdate();

        // Game thread. The caster or the captured target died or entered bleedout. This cast is not applied.
        void onActorLost(RE::FormID argActorId);

        // Any thread. A load, a new game or a disconnect drops a cast still waiting to be witnessed.
        void clear();

    private:
        using Clock = std::chrono::steady_clock;

        // What the target's effect list showed before Spell.Cast. Only Absent may become effect_witnessed.
        enum class EffectBaseline : std::uint8_t { Unread, Absent, Present, Ambiguous };

        // One CastOwnedSpell already queued, waiting for the token, the cast, or the window.
        struct Watch {
            std::int64_t messageId = 0;
            LoadSession session;
            std::string chainId;
            std::string ownerRid;
            RE::FormID actorId = 0;
            std::uint32_t nativeHandle = 0;
            std::int64_t characterId = 0;
            std::uint64_t connection = 0;
            std::string spellRid;
            std::string delivery;
            RE::FormID spellFormId = 0;
            RE::FormID targetFormId = 0;
            std::uint32_t targetHandle = 0;
            bool location = false;
            bool actorTarget = false;
            std::string token;
            bool issued = false;
            bool returned = false;
            bool castSeen = false;
            bool effectSeen = false;
            EffectBaseline effectBaseline = EffectBaseline::Unread;
            std::optional<ActionReceipt> receipt;
            nlohmann::json selection;
            Clock::time_point until{};
        };

        // A watch that has left the executor and still needs its receipt posted, outside the lock.
        struct Ended {
            bool taken = false;
            bool releaseClaim = false;
            std::int64_t messageId = 0;
            ActionReceipts::Outcome outcome = ActionReceipts::Outcome::UNKNOWN;
            const char* reason = nullptr;
            std::optional<ActionReceipt> receipt;
            nlohmann::json selection;
        };

        CastSpellExecute() = default;

        // Game thread. Reads the captured target for this spell when the cast was already seen.
        void consider(std::int64_t argMessageId);

        // Game thread. Absent when a complete reading omits this spell, or the active-effect list is empty.
        // Present means this spell is already active. A player, a missing list, or an incomplete list
        // that does not show the spell is ambiguous and is not credited.
        static EffectBaseline readEffectBaseline(RE::Actor* argTarget, RE::FormID argFormId, std::uint32_t argHandle, RE::FormID argSpellId);

        // Posts or drops the receipt. Applied is only the outcome decide() returns for exact evidence.
        void finish(Ended argEnded);

        std::mutex mutex;
        std::optional<Watch> watch;
        std::atomic_bool observing{false};
    };
}
