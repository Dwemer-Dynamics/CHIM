// Reads the navmesh graph of the load order from the plugin files, for the Background Life navmesh graph (BglNavGraph):
// the navigation map (NAVI records, one NVMI entry per navmesh), the edge links of every navmesh (NAVM records, NVNM
// subrecord) and where each load door leads (REFR records, XTEL subrecord). The game builds its navigation map only
// when it first needs it, so the map is empty at data load, and it keeps a navmesh's own links only while its cell is
// loaded; without the NAVM links the land splits into thousands of islands. The files are read by skqe
// (github.com/cecell/skyrim-query-engine, GPL-3.0), linked into chim.dll; nothing here parses plugin bytes. No game
// code: every input is plain data the game thread collected.
//
// The same reader also gives the editor IDs of factions and locations (FACT and LCTN records, EDID subrecord) for
// PluginEditorIds: the game drops editor IDs at load unless a mod such as po3 Tweaks keeps them.
#pragma once

#include <cstddef>
#include <cstdint>
#include <filesystem>
#include <stop_token>
#include <string>
#include <unordered_map>
#include <vector>

namespace chim {
    // Stateless reader. read() blocks for seconds; call it on a worker thread only.
    class NavmeshLinks {
    public:
        // Where one plugin's records land in the running game: FormID = base | (local FormID & mask).
        struct LoadSlot {
            std::uint32_t base = 0;
            std::uint32_t mask = 0;
        };

        // One plugin of the load order, in load order.
        struct Plugin {
            // The file name as the game lists it, such as Skyrim.esm.
            std::string           name;
            std::filesystem::path path;
        };

        // One navmesh of the navigation map, as its winning NVMI entry gives it. FormIDs are runtime FormIDs.
        struct NavmeshInfo {
            // The worldspace outdoors, the cell indoors.
            std::uint32_t              frame = 0;
            bool                       interior = false;
            float                      x = 0.0f;
            float                      y = 0.0f;
            float                      z = 0.0f;
            // Navmeshes the navigation map links it to.
            std::vector<std::uint32_t> links;
            // Door references on the navmesh.
            std::vector<std::uint32_t> doors;
        };

        struct Result {
            // Every navmesh of the navigation map.
            std::unordered_map<std::uint32_t, NavmeshInfo> navigation;
            // Each navmesh's runtime FormID and the runtime FormIDs of the navmeshes its winning NAVM record links to.
            std::unordered_map<std::uint32_t, std::vector<std::uint32_t>> links;
            // Each load door reference and the door reference it leads to.
            std::unordered_map<std::uint32_t, std::uint32_t> teleports;
            std::size_t pluginsRead = 0;
            std::size_t navmeshRecords = 0;
            // Plugins that could not be opened and records that could not be decoded; they add nothing.
            std::size_t pluginsFailed = 0;
            std::size_t recordsFailed = 0;
            // Set when the reading was stopped; the result is then incomplete and must not be used.
            bool        stopped = false;
        };

        // Reads the NAVI, NAVM and REFR records of the plugins in load order. A later plugin's NVMI entry, NAVM record
        // or door reference replaces an earlier one; a deleted NAVM record removes the navmesh's links and a deleted or
        // changed door reference without XTEL its destination. argSlots holds each loaded plugin by lower-case name;
        // anything in or linking to a plugin that is not loaded is dropped.
        static Result read(const std::vector<Plugin>& argPlugins, const std::unordered_map<std::string, LoadSlot>& argSlots, std::stop_token argStop);

        // The editor IDs of the factions and locations of the load order, by runtime FormID.
        struct EditorIds {
            std::unordered_map<std::uint32_t, std::string> factions;
            std::unordered_map<std::uint32_t, std::string> locations;
            std::size_t pluginsRead = 0;
            // Plugins that could not be opened and records that could not be read; they add nothing.
            std::size_t pluginsFailed = 0;
            std::size_t recordsFailed = 0;
            // Set when the reading was stopped; the result is then incomplete and must not be used.
            bool        stopped = false;
        };

        // Longest editor ID kept; a longer one is left out, as the server refuses it.
        static constexpr std::size_t MAX_EDITOR_ID_BYTES = 255;

        // Reads the EDID of every FACT and LCTN record of the plugins in load order; the last copy of a record wins,
        // a deleted record removes it, and a copy without an editor ID keeps the earlier one. Editor IDs are plain
        // bytes, never localized. Blocks for seconds; worker thread only.
        static EditorIds readEditorIds(const std::vector<Plugin>& argPlugins, const std::unordered_map<std::string, LoadSlot>& argSlots,
            std::stop_token argStop);

        // A plugin name in lower case, as argSlots is keyed.
        static std::string lowerName(std::string_view argName);
    };
}
