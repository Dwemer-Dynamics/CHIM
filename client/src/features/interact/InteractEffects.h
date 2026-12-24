// Native restore for one Interact step. Runs on the game thread and reads the resolved actor before and after.
// The sequencer decides whether a step may run. This file does not post, and it does not call Papyrus.

#pragma once

#include "features/interact/InteractRun.h"

namespace chim {
    // One restore of health, stamina or magicka on the actor handle the run captured.
    class InteractEffects {
    public:
        // Captured for one step. actor is resolved only inside restore, on the game thread.
        struct Request {
            RE::ActorHandle actor;
            RE::FormID formId = 0;
            InteractRun::Step step;
        };

        struct Result {
            InteractRun::Outcome outcome = InteractRun::Outcome::Unknown;
            const char* reason = InteractRun::REASON_UNWITNESSED;
            std::optional<InteractRun::Witness> observed;
        };

        // Game thread. Empty when argActor is a living non-player actor in reach and its health can be
        // read as a literal value. Otherwise a short reason the run must not start.
        static const char* rejection(RE::Actor* argActor);

        // Game thread. Restores argRequest at most once when its handle resolves to that exact nonzero form.
        // A non-finite amount is not applied. The reading is the literal actor value, added through ModActorValue (damage modifier), then read again.
        static Result restore(const Request& argRequest);
    };
}
