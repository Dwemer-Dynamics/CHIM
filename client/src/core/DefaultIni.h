// The documented default chim.ini, built into chim.dll from Data/SKSE/Plugins/chim.ini. The installer
// does not ship chim.ini, so a reinstall in a mod manager never replaces the player's settings. CHIM
// writes the file on the first start instead, and adds the settings of later versions to it.

#pragma once

#include <filesystem>
#include <string>
#include <string_view>
#include <vector>

namespace chim {
    // Creates chim.ini when it is missing and adds missing settings to an existing one.
    class DefaultIni {
    public:
        // The repository's chim.ini, with LF line ends.
        static std::string_view text();

        // Writes the default file at argPath when nothing is there. For an existing file, adds every
        // setting of the default file it lacks, with its comment, at the end of its section; values the
        // player set are never changed. Nothing is written when the file exists but cannot be read.
        static void ensure(const std::filesystem::path& argPath);

        // argText with each key of argDefaults that it lacks added, with the comment lines above that
        // key, at the end of the key's section (a whole missing section goes at the end). Names
        // compare without case. Every added "Section.Key" is appended to argAdded. Existing lines are
        // kept byte for byte; added lines use argText's line ends (CRLF for an empty text).
        static std::string addMissingKeys(std::string_view argText, std::string_view argDefaults, std::vector<std::string>& argAdded);
    };
}
