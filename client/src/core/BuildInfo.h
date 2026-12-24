// When and from which commit chim.dll was built. The values are written by cmake/BuildInfo.cmake
// into a generated source on every build, so the plugin log can tell which build is running.

#pragma once

namespace chim {
    // Build information of the running chim.dll; plain constants, safe from any thread.
    class BuildInfo {
    public:
        // Local time of the build, "YYYY-MM-DD HH:MM:SS".
        static const char* const BUILD_TIME;
        // git describe --always --dirty of the source tree, or "unknown" without git.
        static const char* const BUILD_COMMIT;
    };
}
