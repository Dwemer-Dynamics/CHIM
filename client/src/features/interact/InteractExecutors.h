// Native executors for the steps of one free-text Interact plan. Each runs on the game thread, at most once,
// against the reference the run captured, and returns the outcome with the evidence the receipt carries.
// The sequencer in InteractCompositions decides whether a step may run; this file never retries a step,
// never substitutes another reference, and does not post. Papyrus is used only where the engine path needs
// it (CHIM_Interact.psc: alarm, combat, impulses, lock creation, destruction, scale and reference transfer).
// See docs/design/plugin-actions.md, "Free-text plans".

#pragma once

#include "features/interact/InteractRun.h"

#include <chrono>
#include <cstdint>
#include <optional>
#include <string>
#include <utility>
#include <vector>

namespace chim {
    // What the opening captured besides the target. Resolved again on the game thread before every use.
    struct InteractPlanContext {
        // One stack of the player's inventory: its base form, the fingerprint of its extra data (empty for the
        // plain stack) and the amount the player chose.
        struct Item {
            RE::FormID base = 0;
            std::string fingerprint;
            int count = 0;
        };
        // One known spell, power, shout rank or inventory scroll.
        struct Magic {
            RE::FormID spell = 0;
            RE::FormID shout = 0;
            int rank = 0;
            std::string kind;
        };
        std::optional<Item> item;
        std::optional<Magic> magic;
        // The target's dispellable spells in snapshot order. A dispel step's value indexes this list.
        std::vector<RE::FormID> dispellable;
        // Equipped base forms the snapshot listed: hand 0 or 1, or armor slot 30 to 61.
        std::vector<std::pair<int, RE::FormID>> equipment;
        // Execution reach in game units. Zero means the activate reach.
        int maxRange = 0;
    };

    // The executors and the Papyrus natives they use.
    class InteractExecutors {
    public:
        static constexpr auto SCRIPT_NAME = "CHIM_Interact";

        // One planned step against the captured target.
        struct Request {
            RE::ObjectRefHandle target;
            RE::FormID formId = 0;
            std::uint8_t targetBit = 0;
            InteractRun::Step step;
            const InteractPlanContext* context = nullptr;
            // requestId:index. Papyrus helpers ask IsCurrent with it before they act.
            std::string token;
        };

        struct Result {
            InteractRun::Outcome outcome = InteractRun::Outcome::Unknown;
            const char* reason = InteractRun::REASON_UNWITNESSED;
            std::optional<InteractRun::Witness> observed;
            // The step changed a living non-player actor in a hostile way. The run raises the alarm once.
            bool hostile = false;
            // A plugin action step only: plugin_reported or native.
            const char* source = nullptr;
        };

        // Readings taken before an effect whose result shows up a moment later. finish() compares against them.
        struct Pending {
            int kind = 0;
            double before = 0.0;
            double before2 = 0.0;
            bool flag = false;
            RE::NiPoint3 position{};
            RE::NiPoint3 direction{};
            RE::FormID form = 0;
            std::vector<std::uintptr_t> prior;
            std::vector<std::string> fields;
            std::vector<double> values;
            bool hostile = false;
        };

        // Either a finished result, or a pending reading to take after wait.
        struct Started {
            std::optional<Result> done;
            Pending pending;
            std::chrono::milliseconds wait{0};
        };

        // Binds the CHIM_Interact natives. Called once from Papyrus::registerFunctions when the VM exists.
        static void bind(RE::BSScript::IVirtualMachine* argVm);

        // The CHIM.esp records a timed family needs, checked once against their expected layout.
        // Nothing when the records are missing or differ; that family is then left out of effects_supported.
        static RE::SpellItem* familySpell(int argFamily);

        // The CHIM.esp Interact power, or nothing when the record is missing or differs.
        static RE::SpellItem* powerSpell();

        // effects_supported for the plan request: every executor row whose records this load has, at version 1.
        static nlohmann::json supportedEffects();

        // Game thread. Runs argRequest once. A refused or failed step never changed the world.
        static Started start(const Request& argRequest);

        // Game thread. Takes the delayed reading for a pending step. Never applies the effect again.
        static Result finish(const Request& argRequest, const Pending& argPending);

        // Game thread. Queues Skyrim's assault alarm on argVictim through Papyrus. argToken names the run.
        static bool raiseAlarm(RE::Actor* argVictim, const std::string& argToken);

        // Game thread. The reference argTarget resolves to now, only when it is still the captured form.
        // The player is returned for a self target.
        static RE::TESObjectREFR* resolve(const RE::ObjectRefHandle& argTarget, RE::FormID argFormId, std::uint8_t argTargetBit);

        // The activate reach, or argMaxRange when it is positive.
        static float reach(int argMaxRange);

        // A stack fingerprint: a short hash of the base and the extra data that makes the stack distinct.
        static std::string fingerprint(RE::TESBoundObject* argObject, RE::ExtraDataList* argExtra);

    private:
        // CHIM_Interact.IsCurrent(token): true while argToken names the step in flight, or the open run for an alarm.
        static bool isCurrent(RE::StaticFunctionTag*, std::string argToken);

        // CHIM_Interact.Report(token, before, after): a Papyrus reading kept for finish().
        static void report(RE::StaticFunctionTag*, std::string argToken, float argBefore, float argAfter);
    };
}
