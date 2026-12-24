// SpeakerEligibility implementation. See SpeakerEligibility.h.

#include "skyrim/SpeakerEligibility.h"
#include "core/Config.h"

namespace chim {
    bool SpeakerEligibility::conscious(RE::Actor& argActor) {
        // An actor whose state cannot be read is not trusted to speak.
        const auto* state = argActor.AsActorState();
        return state && !argActor.IsDead() && !state->IsUnconscious();
    }

    bool SpeakerEligibility::awake(RE::Actor& argActor) {
        // Going to bed and waking up count as asleep: the NPC is not ready to talk in either.
        if (!conscious(argActor)) {
            return false;
        }
        using SitSleep = RE::SIT_SLEEP_STATE;
        const auto sleep = argActor.AsActorState()->GetSitSleepState();
        return sleep != SitSleep::kWantToSleep && sleep != SitSleep::kWaitingForSleepAnim && sleep != SitSleep::kIsSleeping &&
            sleep != SitSleep::kWantToWake;
    }

    bool SpeakerEligibility::mayVolunteer(RE::Actor& argActor) {
        // A scene is the game's own scripted conversation or performance; an automatic line would cut into it.
        return awake(argActor) && !argActor.GetCurrentScene();
    }

    bool SpeakerEligibility::busyInGame(RE::Actor& argActor) {
        return busyReason(argActor) != nullptr;
    }

    const char* SpeakerEligibility::busyReason(RE::Actor& argActor) {
        if (!Config::get().sceneSafety) {
            return nullptr;
        }
        if (argActor.GetCurrentScene()) {
            return "scene";
        }
        const auto* topics = RE::MenuTopicManager::GetSingleton();
        const auto  speaker = topics && topics->menuOpen ? topics->speaker.get() : nullptr;
        return speaker && speaker.get() == &argActor ? "dialogue_menu" : nullptr;
    }
}
