// Phantasm pictures for Create Character: worn-armour stills for the outfit cards and one full-body picture of a
// placed character. The outfit card shows its main piece (the body armour, else the piece with the most slots) as
// worn by a man or a woman on CHIM's star field, rendered one at a time because the game refuses to save while an item
// still draws (about half a second each). Finished stills stay in memory for the life of the process, keyed by the
// armour and the wearer's sex. The full-body picture shows only an actor the creator placed in this save, drawn on its
// own (a Cutout) and blended onto the star field; it is taken again on every request, so it shows the current look.
// Without Phantasm the page keeps its static pictures and shows no full-body picture.

#pragma once

#include <nlohmann/json.hpp>

#include <cstdint>
#include <deque>
#include <functional>
#include <string>
#include <unordered_map>
#include <vector>

namespace PHANTASM_API {
    struct Still;
}

namespace chim {
    // One creator page at a time; everything runs on the game thread.
    class CreatorPreviews {
    public:
        // Calls a function of the creator page with one JSON argument, while that page is still the one that asked.
        using PageSink = std::function<void(const char* argFunction, const nlohmann::json& argData)>;

        // Stills waiting for their turn; an older request is dropped when a newer one arrives past this.
        static constexpr std::size_t MAX_WAITING = 24;
        // Finished stills kept in memory, oldest forgotten first.
        static constexpr std::size_t MAX_STILLS = 192;
        // Size of an outfit still in pixels, the 5:8 shape of the outfit cards.
        static constexpr unsigned STILL_WIDTH = 240;
        static constexpr unsigned STILL_HEIGHT = 384;
        // Size of the full-body picture in pixels, twice the 300 x 440 frame it is shown in.
        static constexpr unsigned FIGURE_WIDTH = 600;
        static constexpr unsigned FIGURE_HEIGHT = 880;

        // The one instance, created on first use.
        static CreatorPreviews& get();

        // What the page may ask for here: worn-armour stills, and full-body pictures of a placed character.
        static bool stillsAvailable();
        static bool figuresAvailable();

        // One page command, {"op": "still" | "figure", ...}; malformed ones are ignored. Answers reach the page
        // through argSink as chimCreatorStill and chimCreatorFigure.
        void handle(const nlohmann::json& argCommand, PageSink argSink);

        // The page went away, the menu closed or the game is ending: drops waiting and running pictures.
        void reset();

    private:
        CreatorPreviews() = default;

        // One armour still to render, and the outfit cards waiting for it.
        struct StillJob {
            RE::FormID armor = 0;
            bool female = false;
            std::vector<std::string> outfits;
        };

        // Queues the worn still of the main piece of argPieces for the card argOutfit, or answers from memory.
        void requestStill(const std::string& argOutfit, const std::vector<std::string>& argPieces, bool argFemale);
        // Starts the next waiting still when none is drawing.
        void startNext();
        // A still ended: remembers it (argUrl is empty for no picture) and tells the waiting cards.
        void finishStill(std::uint32_t argRequest, std::string argUrl, bool argRemember);
        // Asks for the full-body picture of the placed character argRid; a newer request replaces one still running.
        void requestFigure(const std::string& argRid);
        // A full-body picture ended: tells the page its URL, or why there is none.
        void finishFigure(std::uint32_t argRequest, std::string argUrl, const std::string& argReason);

        static void onStill(const PHANTASM_API::Still* argStill, void* argUser);
        static void onFigure(const PHANTASM_API::Still* argStill, void* argUser);

        PageSink sink;
        std::deque<StillJob> waiting;
        StillJob drawing;
        std::uint32_t drawingRequest = 0;
        std::unordered_map<std::uint64_t, std::string> stills;
        std::deque<std::uint64_t> stillOrder;
        // The full-body picture being taken, and the rid it is for.
        std::uint32_t figureRequest = 0;
        std::string figureRid;
    };
}
