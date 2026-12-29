// Private declarations for the CHIM menu and its page commands.

#pragma once

#include "features/narrator/NarratorObject.h"

#include <chrono>
#include <optional>
#include <string>
#include <thread>
#include <vector>

namespace PRISMA_UI_API {
    class IVPrismaUI1;
}

namespace chim::masterMenuViewDetail {
    // Opening and dispatch use the same title-screen guard and host interface.
    bool atTitleScreen();
    PRISMA_UI_API::IVPrismaUI1* api(void* argPrisma);

    // MasterMenuViewCommands.cpp defines the selections and workers together to preserve destruction order.
    // Only the game thread changes the list or transfers a selection from chat.
    extern std::vector<NarratorObjectSelection> objectNpcChoices;
    extern std::optional<NarratorObjectSelection> handedObject;
    extern std::chrono::steady_clock::time_point handedAt;

    // The menu cancels a draft on close and a diary on game end, and retires stale approvals.
    extern std::jthread diaryWorker;
    extern std::jthread draftWorker;
    extern std::string creatorTicket;
}
