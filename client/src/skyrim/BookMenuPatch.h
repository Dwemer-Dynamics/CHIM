// A native patch that can replace the text of a book before its menu opens. The engine opens the book
// menu from exactly three places (a book read in the world, and the two item menus), and all three call
// BookMenu::OpenBookMenu with the text, the item's extra data and the book. On SkyrimSE 1.6.1170.0 only,
// and only after the bytes around every call are checked, those calls go through a thunk that asks a
// handler for another text and then calls the original. Any other runtime or byte mismatch leaves the
// game unpatched.

#pragma once

#include <optional>
#include <string>

namespace chim {
    // Installs and owns the three book menu call patches.
    class BookMenuPatch {
    public:
        // Returns the book markup to show instead of the book's own text, or nothing to leave it. Called
        // for every book the engine opens, on the thread that opens it, before the menu exists.
        // argExtraList and argReference may be null.
        using TextHandler = std::optional<std::string> (*)(RE::TESObjectBOOK& argBook, const RE::ExtraDataList* argExtraList,
            RE::TESObjectREFR* argReference);

        // Plugin load only, after CodePatch::allocateTrampoline(). Patches all three calls or none, and
        // returns true only when all are in place.
        static bool install(TextHandler argHandler);
    };
}
