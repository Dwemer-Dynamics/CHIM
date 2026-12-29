// Checks whether something loaded inside the game process blocks its network calls. Some programs
// (game boosters, per-game VPN routing, overlays, Steam emulators) hook Winsock so that connect()
// reports success while nothing leaves the process; every request then fails with the transport's
// "Failed to write connection" after the write timeout, and the server never sees a connection.

#pragma once

#include <string>
#include <string_view>

namespace chim {
    class NetworkSelfTest {
    public:
        // Outcome of the connection test against a listener inside this process.
        enum class Loopback {
            PASSED,
            FAILED,
            // The listener could not be opened, so the test says nothing either way.
            SKIPPED
        };

        struct Result {
            Loopback    loopback = Loopback::SKIPPED;
            // "function:module.dll" for the first Winsock function that jumps into another module;
            // empty when none does.
            std::string hook;

            // True when the evidence shows a block inside the game process.
            bool blocked() const { return loopback == Loopback::FAILED || !hook.empty(); }
        };

        // Runs both checks and logs the outcome. Blocks for up to about three seconds, so it must
        // run on a worker thread, never the game thread.
        static Result run();

        // True when argError is the transport's text for "connected, but the request could not be
        // written": the failure a faked connect() produces.
        static bool isSilentWriteFailure(std::string_view argError);
    };
}
