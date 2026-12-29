// Private helpers shared by the chooser, its offer list and its command handlers.

#pragma once

#include <cstddef>
#include <string>
#include <string_view>

namespace PRISMA_UI_API {
    class IVPrismaUI1;
}

namespace chim::interactViewDetail {
    // Recover the host interface for focus checks and page calls.
    PRISMA_UI_API::IVPrismaUI1* api(void* argPrisma);

    // Apply the same page constraints when building offers and handling a choice.
    bool isToken(std::string_view argText);
    std::string pageText(std::string_view argText, std::size_t argLimit);

    // Check the player's reach both at opening and immediately before starting an action.
    bool withinPlayerReach(RE::TESObjectREFR& argTarget);
}
