// The stock carriage markers named by CarriageSystemScript on quest DialogueCarriageSystem
// (Skyrim.esm 00017F01), and the separate Hire Ferry arrivals. One carriage call reads the one
// property that matches an exact English destination name and returns the placed reference it
// points at now, plus that marker's worldspace and position. GraniteHill and Heljarchen are on
// the same script and are not part of the carriage set. Ferry docks are named properties on
// FerrySystemScript, Dawnguard.esm local quest 00016848. Icewater Jetty is Dawnguard location
// 00012409 and resolves only when its live map marker is that file's 00008E41. Giant's Tooth is
// optional and resolves only when cckrtsse001_altar.esl quest local 00000A7B binds MyMapMarker
// to that file's 00000E7C. Lookups use the owning file name, never a load-order prefix. These
// readers change nothing and do not travel. Call them on the game thread.

#pragma once

#include <cstdint>
#include <optional>
#include <string_view>
#include <utility>
#include <vector>

namespace chim {
    // Reads one live carriage or ferry destination. It keeps no state of its own.
    class CarriageDestinations {
    public:
        // The reference the carriage property or agreed ferry marker resolved to, and where that
        // marker is now. Position and worldspace come from this reference, so a later arrival check
        // does not trust coordinates supplied from outside the game. For a map marker, position is the
        // linked reference fast travel lands on.
        struct Destination {
            RE::ObjectRefHandle marker;
            RE::FormID markerId = 0;
            RE::FormID worldspaceId = 0;
            RE::NiPoint3 position{};
        };

        // Game thread. argName is the English destination, such as "Whiterun" or "Shor's Stone".
        // The script property is that same name with spaces and apostrophes removed. Nothing when the
        // name is not in the stock set, or the property is missing, disabled, deleted, unplaced, or
        // has no exterior worldspace and finite position.
        static std::optional<Destination> resolve(std::string_view argName);

        // Game thread. Snapshots the destinations the live carriage quest can resolve now.
        static std::vector<std::pair<std::string_view, Destination>> available();

        // Game thread. The stock quest has no active driver or waiting carriage trip.
        static bool idle();

        // Game thread. argName is an exact donor ferry name: "Windhelm", "Dawnstar", "Solitude",
        // "Icewater Jetty", "Castle Volkihar", or "Giant's Tooth". The first three and Castle
        // Volkihar read FerrySystemScript. Icewater Jetty reads the Dawnguard location marker.
        // Giant's Tooth reads the Creation Club ferry script. Nothing when the name is not in that
        // set, the owning file or binding is missing, or the reference cannot be used for travel.
        // The three exact Dawnguard dock map markers may be disabled, as in the stock quest.
        static std::optional<Destination> resolveFerry(std::string_view argName);

        // Game thread. Snapshots the ferry destinations that resolve now, in donor order. A missing
        // Creation Club file omits Giant's Tooth only. Icewater Jetty does not require the Dawnguard
        // quest script.
        static std::vector<std::pair<std::string_view, Destination>> availableFerry();

        // Game thread. True only when FerrySystemScript.currentDriver on the Dawnguard ferry quest
        // is clear. Stock Travel() assigns that actor before the player sits and before FastTravel.
        // ClearWaitingState() clears it after SkipToDestinationSimple, or when the seated path finds
        // the driver dead. Combat and encumbrance returns leave the driver assigned, so the wait
        // stays busy. The script only travels to Windhelm, Solitude, Dawnstar, and Castle Volkihar.
        // An observed Bittercup travel topic or stage also suppresses ferry departure for a bounded
        // window in the same save. This guard is separate from arrival proof.
        static bool ferryIdle();

        // Observes a stock ferry topic or quest stage during the current save.
        static void noteStockFerryActivity(RE::FormID argFormId, std::optional<std::uint16_t> argStage = std::nullopt);
    };
}
