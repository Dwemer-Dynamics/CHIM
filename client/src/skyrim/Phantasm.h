// Shared access to Phantasm, the optional actor and item renderer another mod supplies. It finds the renderer's
// interface table and registers CHIM's one client ("chim") for its stills. Without Phantasm.dll, or with one too old,
// every call reports that nothing is available, and each feature keeps its own fallback.

#pragma once

#include <Phantasm_API.h>

#include <cstdint>
#include <string>

namespace chim {
    // One process-wide registration; any thread may call these.
    class Phantasm {
    public:
        // The renderer's interface table, or null when Phantasm is absent, serves another interface or reports no
        // version. A caller checks the version and the table size of each later function before using it.
        static const PHANTASM_API::Interface1* api();

        // CHIM's client, registered on first use; 0 when Phantasm is absent or refused the registration.
        static PHANTASM_API::ClientId client();

        // The interface table when it can draw item stills (RequestItemStill and CancelStill, added after the first
        // table), else null. Version checks for newer hints, such as worn, stay with the caller.
        static const PHANTASM_API::Interface1* itemStills();

        // Game thread, inside a still's callback, whose pixels live only for that call: copies argStill into the
        // middle of a transparent argWidth x argHeight picture (RGBA), so a background blended in later fills it all.
        // The still must fit; Phantasm scales stills to fit the size they were asked for.
        static std::string centred(const PHANTASM_API::Still& argStill, unsigned argWidth, unsigned argHeight);
    };
}
