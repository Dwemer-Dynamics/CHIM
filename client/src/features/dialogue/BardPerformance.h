#pragma once

#include <RE/Skyrim.h>
#include <nlohmann/json.hpp>

namespace chim {
    // Game thread only. Distinguish an eligible non-bard (server override) from an unsafe actor.
    inline void offerBardPerformance(nlohmann::json& argBody, RE::Actor& argActor) {
        auto* player = RE::PlayerCharacter::GetSingleton();
        auto* state = argActor.AsActorState();
        if (!player || player == &argActor || !player->GetParentCell() || player->GetParentCell() != argActor.GetParentCell() ||
            !argActor.Is3DLoaded() || argActor.IsDead() || argActor.IsInCombat() || player->IsInCombat() || !state ||
            state->GetSitSleepState() != RE::SIT_SLEEP_STATE::kNormal || state->IsWeaponDrawn()) {
            return;
        }
        constexpr RE::FormID BARD_SINGER = 0xCF8F9;
        constexpr RE::FormID JOB_BARD = 0x53514;
        constexpr RE::FormID BARD_CLASS = 0x1325D;
        constexpr RE::FormID INSTRUMENTAL_ONLY = 0xF6F87;
        const auto member = [&argActor](RE::FormID argId) {
            auto* faction = RE::TESForm::LookupByID<RE::TESFaction>(argId);
            return faction && argActor.IsInFaction(faction);
        };
        if (member(INSTRUMENTAL_ONLY)) {
            return;
        }
        const auto* base = argActor.GetActorBase();
        const bool bard = member(BARD_SINGER) || member(JOB_BARD) ||
            (base && base->npcClass && base->npcClass->GetFormID() == BARD_CLASS);
        argBody["bard_performer"] = bard ? "bard" : "other";
    }
}
