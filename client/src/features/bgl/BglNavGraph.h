// The navmesh graph of the player's load order, for real Background Life travel times. The server finds walking
// routes on it (POST /api/v1/bgl/nav-graph, then BglRoutes), so the hours an NPC's trip takes follow the roads and
// passes instead of a straight line over the mountains.
//
// Everything is read from the plugin files on a worker thread (NavmeshLinks), not from the game: its navigation map is
// still empty at kDataLoaded. Nodes are the navmeshes of the navigation map (NAVI) merged across the load order: each
// one's approximate centre and the worldspace or interior cell it is in. Edges are the navigation map's own links, the
// edge links of every navmesh record (NAVM), and doors: a navmesh with a door is joined to the navmesh of the door it
// leads to (REFR XTEL). The result is cached in the SKSE log folder, keyed by the load order and each plugin's size and
// time, so a later start with the same plugins skips the reading.
//
// Once a compatible server is connected the graph's signature is checked, and the graph uploaded when the server does
// not have it. Any failure leaves the server without a graph for this load order, and travel keeps the straight
// distance. Design notes: docs/design/bgl-nav-graph.md.
#pragma once

#include <condition_variable>
#include <cstddef>
#include <cstdint>
#include <filesystem>
#include <mutex>
#include <optional>
#include <stop_token>
#include <string>
#include <thread>
#include <unordered_map>
#include <vector>

namespace chim {
    // Single shared service. start() runs on the game thread; onServerReady() from any thread; everything else on the
    // service's own worker thread.
    class BglNavGraph {
    public:
        static constexpr auto UPLOAD_PATH = "/api/v1/bgl/nav-graph";
        // The navmesh cache, in the SKSE log folder.
        static constexpr auto CACHE_FILE = "chim_navmesh_links.bin";
        // 1 held only the NAVM edge links; 2 holds the whole navmesh list.
        static constexpr std::uint32_t CACHE_VERSION = 2;
        // Largest graph sent: the server refuses more (BglRoutes::MAX_NODES, MAX_EDGES, MAX_FRAMES).
        static constexpr std::size_t MAX_NODES = 100000;
        static constexpr std::size_t MAX_EDGES = 400000;
        static constexpr std::size_t MAX_FRAMES = 20000;
        // Tamriel in Skyrim.esm, whose largest connected part is logged.
        static constexpr std::uint32_t TAMRIEL = 0x0000003C;

        // Returns the shared service.
        static BglNavGraph& get();

        // Game thread, kDataLoaded: lists the load order and starts the worker, which reads the navmeshes from the
        // plugin files or the cache and builds the graph. A second call does nothing.
        void start();

        // Any thread: a compatible server answered the handshake. The worker checks the graph's signature with it, and
        // uploads the graph when the server does not have it, once the graph is built.
        void onServerReady();

        // One node of the graph, as the plugin files give it.
        struct Navmesh {
            std::uint32_t              id = 0;
            // The worldspace outdoors, the cell indoors.
            std::uint32_t              frame = 0;
            bool                       interior = false;
            float                      x = 0.0f;
            float                      y = 0.0f;
            float                      z = 0.0f;
            // Navmeshes the navigation map and its NAVM record link it to, and those its doors lead to.
            std::vector<std::uint32_t> links;
        };

        // The graph's nodes and how many links its doors gave, as read or cached.
        struct Navmeshes {
            std::vector<Navmesh> list;
            std::size_t          doorLinks = 0;
        };

    private:
        BglNavGraph() = default;

        struct Input {
            std::vector<std::string>                   pluginNames;
            std::vector<std::filesystem::path>         pluginPaths;
            // Loaded plugins by lower-case name: base and mask of their runtime FormIDs.
            std::unordered_map<std::string, std::pair<std::uint32_t, std::uint32_t>> slots;
            std::optional<std::filesystem::path>       cacheFile;
        };

        // The worker: builds the graph, then uploads it each time a server becomes ready.
        void run(std::stop_token argStop, Input argInput);

        // Returns the navmeshes of the load order with all their links from the cache, or reads them from the plugin
        // files and saves the cache; empty on failure.
        std::optional<Navmeshes> navmeshes(const Input& argInput, std::stop_token argStop);

        // Builds the upload body and its signature from the navmeshes and their links; false when the graph is empty or
        // past the server's limits.
        bool build(const Input& argInput, const Navmeshes& argNavmeshes);

        // Checks the signature with the server and uploads the graph when it is missing; true when the server has it.
        bool upload(std::stop_token argStop);

        std::mutex                  mutex;
        std::condition_variable_any wake;
        bool                        started = false;
        // Raised by each onServerReady(); the worker uploads once for each new value.
        std::uint64_t               serverReady = 0;
        std::jthread                worker;

        // Worker thread only.
        std::string signature;
        std::string body;
    };
}
