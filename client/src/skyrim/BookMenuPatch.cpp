// Book menu text patch. See BookMenuPatch.h.

#include "skyrim/BookMenuPatch.h"

#include "skyrim/CodePatch.h"

#include <array>
#include <exception>
#include <iterator>

#include <Windows.h>

namespace chim {
    namespace {
        // The only runtime whose bytes were checked: SkyrimSE.exe 1.6.1170.0.
        const REL::Version PATCH_RUNTIME{1, 6, 1170, 0};
        // BookMenu::OpenBookMenu and its first bytes.
        constexpr std::uint64_t OPEN_BOOK_MENU_ID = 51053;
        constexpr std::uint8_t  OPEN_BOOK_MENU_BYTES[] = {
            0x40, 0x53, 0x56, 0x57, 0x41, 0x56, 0x41, 0x57, 0x48, 0x83, 0xEC, 0x30, 0x48, 0xC7, 0x44, 0x24, 0x20, 0xFE, 0xFF, 0xFF,
            0xFF, 0x49, 0x8B, 0xF1, 0x49, 0x8B, 0xF8, 0x48, 0x8B, 0xDA};
        // Each caller's bytes from its last argument setup up to the 5-byte call: r9 the book, r8 the
        // reference (zero from a menu), rdx the extra data and rcx the text.
        constexpr std::uint8_t WORLD_SITE_BYTES[] = {0x4C, 0x8B, 0xCF, 0x4C, 0x8B, 0xC3, 0x48, 0x8D, 0x4C, 0x24, 0x58};
        constexpr std::uint8_t FIRST_MENU_SITE_BYTES[] = {0x4D, 0x8B, 0xCD, 0x45, 0x33, 0xC0, 0x49, 0x8B, 0xD4, 0x48, 0x8D, 0x4C, 0x24, 0x58};
        constexpr std::uint8_t SECOND_MENU_SITE_BYTES[] = {0x4C, 0x8B, 0xCD, 0x45, 0x33, 0xC0, 0x49, 0x8B, 0xD6, 0x48, 0x8D, 0x4C, 0x24, 0x50};
        // One call site: the caller's address library ID, the call's offset in it, and the bytes right before it.
        struct CallSite {
            const char*         name;
            std::uint64_t       callerId;
            std::size_t         callOffset;
            const std::uint8_t* bytes;
            std::size_t         size;
        };
        constexpr CallSite CALL_SITES[] = {
            {"world", 17840, 0x186, WORLD_SITE_BYTES, sizeof(WORLD_SITE_BYTES)},
            {"menu_51149", 51149, 0x137, FIRST_MENU_SITE_BYTES, sizeof(FIRST_MENU_SITE_BYTES)},
            {"menu_51870", 51870, 0x158, SECOND_MENU_SITE_BYTES, sizeof(SECOND_MENU_SITE_BYTES)},
        };
        constexpr std::size_t CALL_SITE_COUNT = std::size(CALL_SITES);

        using OpenBookMenuFunc = void (*)(const RE::BSString&, const RE::ExtraDataList*, RE::TESObjectREFR*, RE::TESObjectBOOK*,
            const RE::NiPoint3&, const RE::NiMatrix3&, float, bool);

        // Written once at plugin load, before any game thread runs game code, then only read.
        OpenBookMenuFunc           originalOpenBookMenu = nullptr;
        BookMenuPatch::TextHandler textHandler = nullptr;

        // The thunk of all three calls: the original runs exactly once, with the handler's text when it
        // gave one. The engine copies the text into its own buffer, so the replacement only has to outlive
        // the call. Nothing may be thrown into the engine: a failed handler shows the book's own text.
        void openBookMenuCall(const RE::BSString& argText, const RE::ExtraDataList* argExtraList, RE::TESObjectREFR* argReference,
            RE::TESObjectBOOK* argBook, const RE::NiPoint3& argPosition, const RE::NiMatrix3& argRotation, float argScale, bool argDefaultPosition) {
            std::optional<std::string> text;
            try {
                if (argBook) {
                    text = textHandler(*argBook, argExtraList, argReference);
                }
            } catch (const std::exception& exception) {
                text.reset();
                spdlog::error("book_menu_text_failed error={}", exception.what());
            }
            if (!text) {
                originalOpenBookMenu(argText, argExtraList, argReference, argBook, argPosition, argRotation, argScale, argDefaultPosition);
                return;
            }
            const RE::BSString replacement(text->c_str());
            originalOpenBookMenu(replacement, argExtraList, argReference, argBook, argPosition, argRotation, argScale, argDefaultPosition);
        }
    }

    bool BookMenuPatch::install(TextHandler argHandler) {
        // Every check runs before anything is written: the runtime, the function's own bytes, and for each
        // call the bytes before it and its decoded target, since a wrong ID can resolve to a neighbour.
        if (!argHandler || originalOpenBookMenu) {
            return originalOpenBookMenu != nullptr;
        }
        const auto version = REL::Module::get().version();
        if (version != PATCH_RUNTIME) {
            spdlog::warn("book_menu_patch_skipped reason=runtime_version runtime={} supported={}", version.string("."), PATCH_RUNTIME.string("."));
            return false;
        }
        const auto openBookMenu = REL::ID(OPEN_BOOK_MENU_ID).address();
        if (!CodePatch::codeMatches(openBookMenu, OPEN_BOOK_MENU_BYTES, sizeof(OPEN_BOOK_MENU_BYTES))) {
            spdlog::warn("book_menu_patch_skipped reason=open_book_menu_bytes_differ");
            return false;
        }
        std::array<std::uintptr_t, CALL_SITE_COUNT> calls{};
        for (std::size_t index = 0; index < CALL_SITE_COUNT; ++index) {
            const auto& site = CALL_SITES[index];
            calls[index] = REL::ID(site.callerId).address() + site.callOffset;
            if (!CodePatch::codeMatches(calls[index] - site.size, site.bytes, site.size) || !CodePatch::callsTarget(calls[index], openBookMenu)) {
                spdlog::warn("book_menu_patch_skipped reason=call_site_differs site={}", site.name);
                return false;
            }
        }
        auto& trampoline = SKSE::GetTrampoline();
        if (trampoline.free_size() < CALL_SITE_COUNT * 14) {
            spdlog::warn("book_menu_patch_skipped reason=trampoline_space free={}", trampoline.free_size());
            return false;
        }

        textHandler = argHandler;
        originalOpenBookMenu = reinterpret_cast<OpenBookMenuFunc>(openBookMenu);
        for (const auto call : calls) {
            trampoline.write_call<5>(call, reinterpret_cast<std::uintptr_t>(&openBookMenuCall));
            ::FlushInstructionCache(::GetCurrentProcess(), reinterpret_cast<const void*>(call), 5);
        }
        spdlog::info("book_menu_patch_installed runtime={}", version.string("."));
        return true;
    }
}
