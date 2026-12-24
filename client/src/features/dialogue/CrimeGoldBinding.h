// Shared checks for a guard crime-gold offer. The helpers read the live guard and player and do not
// change crime gold, pay a fine, or arrest anyone. Forgive Crime still requires a positive total
// before it calls capture(); a known zero remains a valid captured total for Add Bounty.

#pragma once

#include "core/LoadEpoch.h"

#include <nlohmann/json.hpp>

#include <cstdint>
#include <optional>
#include <string>
#include <string_view>

namespace chim {
    // The guard, player and crime faction a direct line just observed.
    struct CapturedJurisdiction {
        std::string ownerRid;
        RE::FormID actorId = 0;
        std::uint32_t nativeHandle = 0;
        std::int64_t characterId = 0;
        RE::FormID playerFormId = 0;
        std::uint32_t playerHandle = 0;
        RE::FormID factionId = 0;
        std::string factionPlugin;
        std::int32_t total = 0;
    };

    // JSON and jurisdiction checks shared by the crime-gold actions.
    class CrimeGoldBinding {
    public:
        // The text at argObject[argKey], or empty when it is missing or not a string.
        static std::string text(const nlohmann::json& argObject, const char* argKey);

        // The integer at argObject[argKey], or nothing when it is missing or not a JSON integer.
        static std::optional<std::int64_t> integer(const nlohmann::json& argObject, const char* argKey);

        // True when the two owning-plugin names are the same file, ignoring ASCII case.
        static bool samePlugin(std::string_view argLeft, std::string_view argRight);

        // The managed character for this load, or nothing when the actor is not that agent.
        static std::optional<std::int64_t> managedCharacter(const RE::Actor& argActor, const LoadSession& argSession, std::uint32_t argHandle);

        // Game thread: the listener is still the managed guard, the player handle is the captured
        // player, and the live crime faction still has this known total. Zero is known. A negative
        // total, an unknown total, or a different faction returns nothing and changes nothing.
        static std::optional<CapturedJurisdiction> capture(RE::Actor& argActor, const LoadSession& argSession, const std::string& argChainId,
            std::uint64_t argConnection, RE::FormID argFactionId, const std::string& argFactionPlugin, std::int32_t argTotal,
            std::uint32_t argPlayerHandle);
    };
}
