// Builds the loose-item part of an observation for an already qualified dialogue turn.
#pragma once

#include "features/rpc/RpcDispatcher.h"

namespace chim {
    class NearbyItemRpc {
    public:
        // The caller holds the original actor handle and checks the turn again before sending.
        static RpcOutcome capture(RE::Actor* listener, RE::FormID expectedRef, RE::FormID expectedCell);
    };
}
