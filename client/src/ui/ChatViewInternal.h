// Private declarations shared by ChatView's implementation files. ChatView.cpp owns the storage.

#pragma once

#include "features/narrator/NarratorObject.h"

#include <nlohmann/json_fwd.hpp>
#include <atomic>
#include <cstdint>
#include <optional>

namespace PRISMA_UI_API {
    class IVPrismaUI1;
}

namespace chim::chatViewDetail {
    // The game thread owns the mode list and the object handed to the menu for this opening.
    extern nlohmann::json modelModes;
    extern std::optional<NarratorObjectSelection> menuObject;
    extern std::uint64_t objectEpoch;

    // The API worker also reads this generation to discard obsolete previews.
    extern std::atomic<std::uint64_t> suggestionGeneration;

    // Recover the host interface for page calls and command focus checks.
    PRISMA_UI_API::IVPrismaUI1* api(void* argPrisma);
}
