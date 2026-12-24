// DLL side of the server ReferenceResolver: tells the server which plugins are loaded and at which
// index, and formats runtime FormIDs as the "rid" text the server turns into stable IDs.

#pragma once

#include <nlohmann/json.hpp>

#include <functional>
#include <optional>
#include <string>
#include <string_view>

namespace chim {
    // Sends the load order and formats runtime references.
    class ReferenceResolver {
    public:
        static constexpr auto LOAD_ORDER_PATH = "/api/v1/load-order";

        // Reads the loaded plugins and queues POST /api/v1/load-order. Call on the game's main
        // thread. ApiClient sends requests in order, so the load order reaches the server before any
        // request containing a rid that is queued after this call. argOnAccepted, when set, runs on the
        // ApiClient worker once the server answered 200, and never otherwise.
        static void sendLoadOrder(std::function<void()> argOnAccepted = {});

        // Same as sendLoadOrder(), but only after the game data has loaded; before that the
        // plugin list is incomplete and kDataLoaded sends it anyway. Call on the game's main thread.
        static void sendLoadOrderIfDataLoaded();

        // Returns argFormId as the rid the server expects: 8 uppercase hexadecimal digits, always
        // sent as a JSON string, never as a number.
        static std::string toRid(RE::FormID argFormId);

        // Returns the file name of the plugin that owns argFormId, decoded from its load order prefix
        // exactly as the server decodes a rid (FE xxx for light plugins). Empty for FF run-time forms
        // or an unknown prefix. Call on the game's main thread.
        static std::string owningPlugin(RE::FormID argFormId);

        // Returns argFormId with its load order digits zeroed, as the server stores a placed reference
        // of a plugin: the low 12 bits for a light plugin (FE prefix), the low 24 bits otherwise.
        static RE::FormID localFormId(RE::FormID argFormId);

        // True for forms created while the game runs (FF prefix), which no plugin owns. The server
        // identifies such an actor by its rid alone.
        static bool isRuntimeForm(RE::FormID argFormId);

        // Reads a rid or refid text: 1 to 8 hexadecimal digits, as toRid writes them. Returns nothing
        // when the text is malformed.
        static std::optional<RE::FormID> parseRid(std::string_view argText);

        // Finds an actor by the plugin file name and the FormID local to it (its load order digits
        // zeroed), as the server stores actors, so the server never needs the load order. Returns
        // nullptr when the plugin is not loaded or the form is missing or not an actor. Call on the
        // game's main thread.
        static RE::Actor* findActor(std::string_view argPlugin, RE::FormID argLocalFormId);

        // Finds an actor by its runtime FormID, for FF references that no plugin owns. Returns nullptr
        // when the form is missing or not an actor. Call on the game's main thread.
        static RE::Actor* findActor(RE::FormID argFormId);

    private:
        // Builds the load order from TESDataHandler: normal plugins with compile_index and light
        // plugins with is_light and small_file_compile_index. Only loaded plugins are listed.
        static nlohmann::json buildLoadOrder();

        // Set by the first sendLoadOrder(), which runs on kDataLoaded. Read and written only on
        // the game's main thread, so it needs no lock.
        static inline bool dataLoaded = false;
    };
}
