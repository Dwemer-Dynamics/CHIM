#pragma once

#include <string_view>
#include <string>

namespace chim {
    // Shared controller display and opt-in gesture sampling. Only samples() runs outside the game thread.
    class VrWrist {
    public:
        static void samples(std::string_view argPcm);
        // Match late acknowledgements and playback to the current player turn on the game thread.
        static void queued(const std::string& argChain, RE::Actor& argActor);
        static void accepted(std::string_view argChain, RE::FormID argResponder);
        static void answered(std::string_view argChain, RE::Actor& argActor);
        static void cancel(std::string_view argChain = {});
        static void poll();
        static void hide();
    };
}
