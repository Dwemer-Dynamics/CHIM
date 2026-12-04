#pragma once

#include <RE/Skyrim.h>
#include <SKSE/SKSE.h>

#include <cstddef>

// Returns the reference the player is currently holding with the activate key, or null.
//
// The pinned CommonLibSSE-NG PlayerCharacter::GetGrabbedRef() predates the Skyrim 1.7.99 layout, where
// PlayerCharacter grew by 8 bytes ahead of grabbedObject. There it reads the grab spring count instead, and
// because it resolves the handle through a mutable reference, the engine also clears that count. The held
// object then freezes in mid-air. Resolve a copy of the handle so polling can never modify the player.
inline RE::NiPointer<RE::TESObjectREFR> GetPlayerGrabbedRef()
{
    auto* player = RE::PlayerCharacter::GetSingleton();
    if (!player) {
        return {};
    }

    if (REL::Module::IsVR()) {
        return player->GetGrabbedRef();
    }

    const auto version = REL::Module::get().version();
    std::ptrdiff_t offset = 0x8C8;
    if (version >= SKSE::RUNTIME_SSE_1_7_99) {
        offset = 0x8D8;
    } else if (version >= SKSE::RUNTIME_SSE_1_6_629) {
        offset = 0x8D0;
    }

    const RE::ObjectRefHandle handle = REL::RelocateMember<RE::ObjectRefHandle>(player, offset);
    return handle.get();
}
