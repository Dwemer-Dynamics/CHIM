// Drink animation. See DrinkAnimation.h. The idle FormIDs are Skyrim.esm records read from the
// game data: IdleDrinkPotion, ChairDrinkingStart and IdleStop_Loose. PlayIdle's answer is a request
// that the engine accepted, never proof that the animation played or finished.

#include "skyrim/DrinkAnimation.h"

#include "skyrim/ActorCondition.h"

#include <spdlog/spdlog.h>

#include <algorithm>
#include <cctype>
#include <string_view>

namespace chim {
    namespace {
        // True when argText contains argWord, ignoring ASCII case.
        bool containsWord(std::string_view argText, std::string_view argWord) {
            const auto found = std::search(argText.begin(), argText.end(), argWord.begin(), argWord.end(), [](char argLeft, char argRight) {
                return std::tolower(static_cast<unsigned char>(argLeft)) == std::tolower(static_cast<unsigned char>(argRight));
            });
            return found != argText.end();
        }

        // True when argActor is sitting in a seat. Moving into or out of one is not sitting yet.
        bool sitting(const RE::Actor& argActor) {
            const auto* state = argActor.AsActorState();
            return state && state->GetSitSleepState() == RE::SIT_SLEEP_STATE::kIsSitting;
        }

        // Skyrim.esm SitCrossLeggedMarker, the ground seat the Sit order places when no seat is free (OrderQuest).
        constexpr RE::FormID GROUND_SEAT_ID = 0xC4EFD;

        // True when argActor sits on that ground seat, or on another furniture with its name ("Sit Down", as camping
        // mods copy it): the chair drink loop has no pose there.
        bool onGround(RE::Actor& argActor) {
            const auto furniture = argActor.GetOccupiedFurniture().get();
            const auto* base = furniture ? furniture->GetBaseObject() : nullptr;
            if (!base) {
                return false;
            }
            if (base->GetFormID() == GROUND_SEAT_ID) {
                return true;
            }
            const auto* ground = RE::TESForm::LookupByID<RE::TESFurniture>(GROUND_SEAT_ID);
            const std::string_view groundName = ground && ground->GetName() ? ground->GetName() : "";
            const std::string_view name = base->GetName() ? base->GetName() : "";
            return !groundName.empty() && name == groundName;
        }

        // Game thread. Asks the engine to play argIdleId on argActor with no target.
        bool playIdle(RE::Actor& argActor, RE::FormID argIdleId) {
            auto* idle = RE::TESForm::LookupByID<RE::TESIdleForm>(argIdleId);
            auto* process = argActor.GetActorRuntimeData().currentProcess;
            return idle && process && process->middleHigh && process->high && process->PlayIdle(&argActor, idle, nullptr);
        }
    }

    DrinkAnimation& DrinkAnimation::get() {
        // One instance for the process. Nothing here is saved.
        static DrinkAnimation instance;
        return instance;
    }

    bool DrinkAnimation::isDrink(const RE::AlchemyItem& argItem) {
        // A drink is food. The consumption sound marks every vanilla and DLC drink; a keyword covers mods.
        if (!argItem.IsFood() || argItem.IsPoison()) {
            return false;
        }
        if (argItem.data.consumptionSound && argItem.data.consumptionSound->GetFormID() == DRINK_SOUND) {
            return true;
        }
        for (std::uint32_t index = 0; index < argItem.numKeywords; ++index) {
            const auto* keyword = argItem.keywords ? argItem.keywords[index] : nullptr;
            const char* editorId = keyword ? keyword->GetFormEditorID() : nullptr;
            if (editorId && (containsWord(editorId, "drink") || containsWord(editorId, "alcohol"))) {
                return true;
            }
        }
        return false;
    }

    RE::ExtraDataList* DrinkAnimation::pickStack(const RE::InventoryEntryData& argEntry, std::int32_t argCount) {
        // Items with extra data (ownership, a custom name) are counted per list; the rest are plain.
        // Any of them is the same drink, so the plain ones go first and the first list after that.
        if (!argEntry.extraLists) {
            return nullptr;
        }
        std::int32_t decorated = 0;
        RE::ExtraDataList* first = nullptr;
        for (auto* extra : *argEntry.extraLists) {
            if (!extra) {
                continue;
            }
            decorated += extra->GetCount();
            if (!first) {
                first = extra;
            }
        }
        return decorated < argCount ? nullptr : first;
    }

    bool DrinkAnimation::play(RE::Actor& argActor) {
        // A scene or a fight owns the actor, so no drink idle is requested then.
        if (!ActorCondition::onMainThread() || argActor.IsPlayerRef() || !argActor.Is3DLoaded() || argActor.IsInCombat() || argActor.GetCurrentScene() ||
            !argActor.GetActorRuntimeData().currentProcess) {
            return false;
        }
        const bool seated = sitting(argActor);
        // ChairDrinkingStart is a chair pose: on the ground the engine accepts it and shows nothing, so none is asked.
        if (seated && onGround(argActor)) {
            spdlog::info("drink_idle_skipped npc={:08X} reason=ground_seat", argActor.GetFormID());
            return false;
        }
        const auto idle = seated ? SEATED_IDLE : STANDING_IDLE;
        const bool accepted = playIdle(argActor, idle);
        spdlog::info("drink_idle_requested npc={:08X} idle={:08X} seated={} accepted={} completion=false", argActor.GetFormID(), idle, seated, accepted);
        if (accepted) {
            endLater(argActor, {idle}, seated ? SEATED_HOLD : STANDING_HOLD);
        }
        return accepted;
    }

    void DrinkAnimation::endLater(RE::Actor& argActor, std::initializer_list<RE::FormID> argIdles, std::chrono::steady_clock::duration argHold) {
        // A newer ending for the same actor replaces the older one. The list stays bounded.
        Ending ending;
        ending.actorId = argActor.GetFormID();
        ending.nativeHandle = argActor.GetHandle().native_handle();
        ending.seated = sitting(argActor);
        ending.idles.assign(argIdles.begin(), argIdles.end());
        ending.due = std::chrono::steady_clock::now() + argHold;
        std::lock_guard lock(mutex);
        std::erase_if(endings, [&](const Ending& argOld) { return argOld.actorId == ending.actorId; });
        if (endings.size() >= ENDING_LIMIT) {
            endings.erase(endings.begin());
        }
        endings.push_back(std::move(ending));
    }

    void DrinkAnimation::onPlayerUpdate() {
        // The due endings are taken under the mutex and finished outside it, because finish calls the engine.
        std::vector<Ending> due;
        {
            std::lock_guard lock(mutex);
            if (endings.empty()) {
                return;
            }
            const auto now = std::chrono::steady_clock::now();
            for (auto entry = endings.begin(); entry != endings.end();) {
                if (now >= entry->due) {
                    due.push_back(std::move(*entry));
                    entry = endings.erase(entry);
                    continue;
                }
                ++entry;
            }
        }
        for (const auto& ending : due) {
            finish(ending);
        }
    }

    void DrinkAnimation::clear() {
        // The actors of the old game are not touched after a load.
        std::lock_guard lock(mutex);
        endings.clear();
    }

    void DrinkAnimation::finish(const Ending& argEnding) {
        // IdleStop is requested only while the pose is still one of ours: the current idle, or the last
        // played idle when the current slot is empty. A seat change, a scene or another idle wins.
        if (!ActorCondition::onMainThread()) {
            return;
        }
        auto* actor = RE::TESForm::LookupByID<RE::Actor>(argEnding.actorId);
        if (!actor || actor->GetHandle().native_handle() != argEnding.nativeHandle || !actor->Is3DLoaded() || actor->IsDead() ||
            actor->GetCurrentScene() || sitting(*actor) != argEnding.seated) {
            spdlog::info("drink_idle_end_skipped npc={:08X} reason=actor_changed", argEnding.actorId);
            return;
        }
        auto* process = actor->GetActorRuntimeData().currentProcess;
        if (!process || !process->high || !process->middleHigh) {
            spdlog::info("drink_idle_end_skipped npc={:08X} reason=no_process", argEnding.actorId);
            return;
        }
        const auto ours = [&](const RE::TESIdleForm* argIdle) {
            return argIdle && std::ranges::find(argEnding.idles, argIdle->GetFormID()) != argEnding.idles.end();
        };
        const auto* current = process->high->currentProcessIdle;
        const bool currentOurs = ours(current);
        if (!currentOurs && (current || !ours(process->middleHigh->lastIdlePlayed))) {
            spdlog::info("drink_idle_end_skipped npc={:08X} reason=idle_replaced", argEnding.actorId);
            return;
        }
        const bool accepted = playIdle(*actor, STOP_IDLE);
        if (!accepted && currentOurs) {
            process->StopCurrentIdle(actor, false);
        }
        spdlog::info("drink_idle_end_requested npc={:08X} idle={:08X} accepted={} completion=false", argEnding.actorId, STOP_IDLE, accepted);
    }
}
