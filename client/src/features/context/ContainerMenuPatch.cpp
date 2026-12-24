// ContainerMenu patches for item exchanges. See ContainerMenuPatch.h.

#include "features/context/ContainerMenuPatch.h"

#include "core/LoadEpoch.h"
#include "skyrim/CodePatch.h"

#include <array>
#include <atomic>
#include <cstring>
#include <iterator>
#include <mutex>

#include <Windows.h>

namespace chim {
    namespace {
        // The only runtime whose bytes were checked: SkyrimSE.exe 1.6.1170.0.
        const REL::Version PATCH_RUNTIME{1, 6, 1170, 0};
        // ContainerMenu OpenMenu (address library 51140) and the handle creator it calls (19846).
        constexpr std::uint64_t OPEN_MENU_ID = 51140;
        constexpr std::uint64_t CREATE_HANDLE_ID = 19846;
        // Offset of the 5-byte "call 19846" inside OpenMenu.
        constexpr std::size_t OPEN_MENU_CALL_OFFSET = 0x8F;
        // OpenMenu from its first byte through the mode store at +0x9C, as decoded from the 1.6.1170.0
        // executable: ebp holds the requested mode at the call, which is at +0x8F, and the engine stores
        // the handle and ebp as the menu's target and mode right after it.
        constexpr std::uint8_t OPEN_MENU_BYTES[] = {
            0x40, 0x56, 0x57, 0x41, 0x56, 0x48, 0x83, 0xEC, 0x30, 0x48, 0xC7, 0x44, 0x24, 0x20, 0xFE, 0xFF,
            0xFF, 0xFF, 0x48, 0x89, 0x5C, 0x24, 0x50, 0x48, 0x89, 0x6C, 0x24, 0x58, 0x8B, 0xEA, 0x48, 0x8B,
            0xF9, 0x48, 0x8B, 0x0D, 0xE8, 0xA9, 0x7F, 0x01, 0xE8, 0x43, 0x79, 0x6A, 0x00, 0x84, 0xC0, 0x0F,
            0x85, 0xCB, 0x00, 0x00, 0x00, 0x48, 0x8B, 0x15, 0x2C, 0xC9, 0x7F, 0x01, 0x48, 0x81, 0xC2, 0x30,
            0x01, 0x00, 0x00, 0x41, 0xBE, 0x01, 0x00, 0x00, 0x00, 0x45, 0x8B, 0xC6, 0x48, 0x8B, 0x0D, 0x0D,
            0xC9, 0x7F, 0x01, 0xE8, 0x08, 0xC3, 0x6A, 0x00, 0x84, 0xC0, 0x0F, 0x85, 0xA0, 0x00, 0x00, 0x00,
            0x8B, 0x0D, 0x22, 0x48, 0xCF, 0x02, 0x65, 0x48, 0x8B, 0x04, 0x25, 0x58, 0x00, 0x00, 0x00, 0xBA,
            0x68, 0x07, 0x00, 0x00, 0x48, 0x8B, 0x34, 0xC8, 0x48, 0x03, 0xF2, 0x8B, 0x1E, 0x89, 0x5C, 0x24,
            0x60, 0xC7, 0x06, 0x46, 0x00, 0x00, 0x00, 0x48, 0x8D, 0x54, 0x24, 0x68, 0x48, 0x8B, 0xCF, 0xE8,
            0x3C, 0x3A, 0x9F, 0xFF, 0x8B, 0x08, 0x89, 0x0D, 0xF4, 0x0D, 0x8B, 0x02, 0x89, 0x2D, 0x26, 0x0D,
            0x8B, 0x02};
        // The whole of 19846: (refr, RefHandle* out) writes the invalid handle or a new handle to *out
        // and returns out. It takes two arguments, so r8 is free to carry the mode to the thunk.
        constexpr std::uint8_t CREATE_HANDLE_BYTES[] = {
            0x40, 0x53, 0x48, 0x83, 0xEC, 0x20, 0x48, 0x8B, 0xDA, 0x48, 0x85, 0xC9, 0x74, 0x1A, 0xF7, 0x41,
            0x28, 0xFF, 0x03, 0x00, 0x00, 0x75, 0x11, 0x8B, 0x05, 0xBF, 0x6E, 0xE0, 0x01, 0x89, 0x02, 0x48,
            0x8B, 0xC2, 0x48, 0x83, 0xC4, 0x20, 0x5B, 0xC3, 0x48, 0x8B, 0xD1, 0x48, 0x8B, 0xCB, 0xE8, 0x5D,
            0x95, 0xE8, 0xFF, 0x48, 0x8B, 0xC3, 0x48, 0x83, 0xC4, 0x20, 0x5B, 0xC3};
        // The stub the patched call reaches: "mov r8d, ebp", then "jmp [rip+0]" and the thunk address.
        // It leaves the stack untouched, so the thunk returns straight into OpenMenu.
        constexpr std::uint8_t STUB_PREFIX[] = {0x44, 0x8B, 0xC5, 0xFF, 0x25, 0x00, 0x00, 0x00, 0x00};
        constexpr std::size_t  STUB_SIZE = sizeof(STUB_PREFIX) + sizeof(std::uint64_t);
        // ContainerMenu TransferItem (51141): (menu, entry, count, take-from-partner flag), returning a
        // byte its callers test. Its first bytes, as decoded from 1.6.1170.0.
        constexpr std::uint64_t TRANSFER_ITEM_ID = 51141;
        constexpr std::uint8_t  TRANSFER_ITEM_BYTES[] = {
            0x48, 0x8B, 0xC4, 0x44, 0x88, 0x48, 0x20, 0x44, 0x89, 0x40, 0x18, 0x55, 0x56, 0x57, 0x41, 0x54, 0x41, 0x55, 0x41, 0x56,
            0x41, 0x57, 0x48, 0x81, 0xEC, 0xB0, 0x00, 0x00, 0x00, 0x48, 0xC7, 0x40, 0xA8, 0xFE, 0xFF, 0xFF, 0xFF, 0x48, 0x89, 0x58,
            0x08, 0x0F, 0x29, 0x70, 0xB8, 0x45, 0x0F, 0xB6, 0xF1, 0x41, 0x8B, 0xF0, 0x4C, 0x8B, 0xE2, 0x4C, 0x8B, 0xF9};
        // Each caller's bytes from its argument setup through the result test after the call.
        constexpr std::uint8_t ITEM_TRANSFER_SITE_BYTES[] = {
            0x44, 0x0F, 0xB6, 0xCD, 0x44, 0x8B, 0xC0, 0x48, 0x8B, 0xD3, 0x48, 0x8B, 0xCF, 0xE8, 0x47, 0x09, 0x00, 0x00, 0x0F,
            0x28, 0x7C, 0x24, 0x40, 0x0F, 0x28, 0x74, 0x24, 0x50, 0x48, 0x8B, 0x6C, 0x24, 0x70, 0x84, 0xC0, 0x74, 0x22};
        constexpr std::uint8_t EQUIP_ITEM_SITE_BYTES[] = {
            0xF2, 0x4C, 0x0F, 0x2C, 0x41, 0x28, 0x41, 0xB1, 0x01, 0x48, 0x8B, 0xD6, 0x48, 0x8B, 0xCB, 0xE8, 0xEE, 0x07, 0x00, 0x00, 0x84, 0xC0, 0x75, 0x3F};
        constexpr std::uint8_t TAKE_ALL_SITE_BYTES[] = {
            0x48, 0x8B, 0xCF, 0xE8, 0x6D, 0x57, 0x92, 0xFF, 0x44, 0x8B, 0xC0, 0x41, 0xB1, 0x01, 0x48, 0x8B, 0xD7, 0x49, 0x8B, 0xCD, 0xE8, 0xDC, 0xE2, 0xFF,
            0xFF, 0x84, 0xC0, 0x74, 0x09};
        // One transfer call site: the caller's address library ID, where its checked bytes start, where
        // the 5-byte call lies inside them, and the bytes.
        struct TransferSite {
            const char*         name;
            std::uint64_t       callerId;
            std::size_t         bytesOffset;
            std::size_t         callOffset;
            const std::uint8_t* bytes;
            std::size_t         size;
        };
        constexpr TransferSite TRANSFER_SITES[] = {
            {"item_transfer", 51132, 0xC7, 0x0D, ITEM_TRANSFER_SITE_BYTES, sizeof(ITEM_TRANSFER_SITE_BYTES)},
            {"equip_item", 51133, 0xBE, 0x0F, EQUIP_ITEM_SITE_BYTES, sizeof(EQUIP_ITEM_SITE_BYTES)},
            {"take_all", 51153, 0xBB, 0x14, TAKE_ALL_SITE_BYTES, sizeof(TAKE_ALL_SITE_BYTES)},
        };
        constexpr std::size_t TRANSFER_SITE_COUNT = std::size(TRANSFER_SITES);

        using CreateHandleFunc = std::uint32_t* (*)(RE::TESObjectREFR*, std::uint32_t*);
        using TransferItemFunc = std::uint8_t (*)(void*, void*, std::int32_t, std::uint8_t);

        // Written once at plugin load, before any game thread runs game code, then only read.
        CreateHandleFunc                       originalCreateHandle = nullptr;
        TransferItemFunc                       originalTransferItem = nullptr;
        ContainerMenuPatch::TransferCallHandler transferHandler = nullptr;
        std::atomic<bool>                      installed{false};

        // Orders receipts and transfer call starts against each other.
        std::atomic<std::uint64_t> sequence{0};
        std::atomic<std::uint64_t> lastCallSeq{0};
        std::atomic<std::uint64_t> recordedTotal{0};
        std::atomic<std::uint32_t> recordFailures{0};

        // The receipt list. receiptMutex is a leaf lock: nothing else is locked or logged under it.
        std::mutex                                                  receiptMutex;
        std::array<OpenMenuReceipt, ContainerMenuPatch::MAX_OPEN_RECEIPTS> receipts{};
        std::size_t                                                 receiptHead = 0;
        std::size_t                                                 receiptCount = 0;
        std::uint32_t                                               receiptsOverwritten = 0;

        // Stores one receipt; a full list overwrites its oldest and counts it, so the next claim fails
        // instead of choosing among receipts it can no longer see. It runs inside the engine's menu-open
        // call, so it never logs, calls the engine or throws.
        void recordReceipt(const OpenMenuReceipt& argReceipt) noexcept {
            try {
                std::lock_guard lock(receiptMutex);
                if (receiptCount == ContainerMenuPatch::MAX_OPEN_RECEIPTS) {
                    receipts[receiptHead] = argReceipt;
                    receiptHead = (receiptHead + 1) % ContainerMenuPatch::MAX_OPEN_RECEIPTS;
                    ++receiptsOverwritten;
                } else {
                    receipts[(receiptHead + receiptCount) % ContainerMenuPatch::MAX_OPEN_RECEIPTS] = argReceipt;
                    ++receiptCount;
                }
                ++recordedTotal;
            } catch (...) {
                ++recordFailures;
            }
        }

        // The OpenMenu thunk: the original runs first and its result is returned unchanged, so the
        // engine stores exactly what it would have. Only the target's FormID and form type are read;
        // the engine reads the same reference right after.
        std::uint32_t* openMenuCreateHandle(RE::TESObjectREFR* argTarget, std::uint32_t* argHandleOut, std::uint32_t argMode) {
            auto*           result = originalCreateHandle(argTarget, argHandleOut);
            OpenMenuReceipt receipt;
            receipt.sequence = ++sequence;
            receipt.epoch = LoadEpoch::current();
            receipt.mode = argMode;
            receipt.handle = result ? *result : 0;
            receipt.hasTarget = argTarget != nullptr;
            receipt.formId = argTarget ? argTarget->GetFormID() : 0;
            receipt.formType = argTarget ? static_cast<std::uint8_t>(argTarget->GetFormType()) : 0;
            recordReceipt(receipt);
            return result;
        }

        // The transfer thunk shared by all three sites: tells the handler before and after, and calls
        // the original exactly once with the engine's own arguments. The handler is never called with
        // the lock of anything held here, because the engine sends its item events inside the call.
        std::uint8_t transferItemCall(void* argMenu, void* argEntry, std::int32_t argCount, std::uint8_t argFromContainer) {
            lastCallSeq = ++sequence;
            transferHandler(true);
            const auto result = originalTransferItem(argMenu, argEntry, argCount, argFromContainer);
            transferHandler(false);
            return result;
        }

        // Checks the transfer function and all three call sites, then patches all three or none.
        bool installTransferCalls(SKSE::Trampoline& argTrampoline) {
            const auto transferItem = REL::ID(TRANSFER_ITEM_ID).address();
            if (!CodePatch::codeMatches(transferItem, TRANSFER_ITEM_BYTES, sizeof(TRANSFER_ITEM_BYTES))) {
                spdlog::warn("item_events_patch_skipped reason=transfer_item_bytes_differ");
                return false;
            }
            std::array<std::uintptr_t, TRANSFER_SITE_COUNT> callSites{};
            for (std::size_t index = 0; index < TRANSFER_SITE_COUNT; ++index) {
                const auto& site = TRANSFER_SITES[index];
                const auto  start = REL::ID(site.callerId).address() + site.bytesOffset;
                if (!CodePatch::codeMatches(start, site.bytes, site.size) || !CodePatch::callsTarget(start + site.callOffset, transferItem)) {
                    spdlog::warn("item_events_patch_skipped reason=transfer_site_differs site={}", site.name);
                    return false;
                }
                callSites[index] = start + site.callOffset;
            }
            if (argTrampoline.free_size() < TRANSFER_SITE_COUNT * 14) {
                spdlog::warn("item_events_patch_skipped reason=trampoline_space free={}", argTrampoline.free_size());
                return false;
            }
            originalTransferItem = reinterpret_cast<TransferItemFunc>(transferItem);
            bool allReplaced = true;
            for (const auto callSite : callSites) {
                const auto replaced = argTrampoline.write_call<5>(callSite, reinterpret_cast<std::uintptr_t>(&transferItemCall));
                ::FlushInstructionCache(::GetCurrentProcess(), reinterpret_cast<const void*>(callSite), 5);
                allReplaced = allReplaced && replaced == transferItem;
            }
            return allReplaced;
        }
    }

    bool ContainerMenuPatch::install(TransferCallHandler argHandler) {
        // Every check runs before anything is written. The address library is not trusted alone: a
        // missing ID can resolve to a neighbour silently, so the exact bytes and decoded call targets
        // must match as well. The transfer calls are patched only when the OpenMenu patch is in place,
        // because a transfer means nothing without the receipt that names its partner.
        if (!argHandler || installed.load()) {
            return installed.load();
        }
        const auto version = REL::Module::get().version();
        if (version != PATCH_RUNTIME) {
            spdlog::warn("item_events_patch_skipped reason=runtime_version runtime={} supported={}", version.string("."), PATCH_RUNTIME.string("."));
            return false;
        }
        const auto openMenu = REL::ID(OPEN_MENU_ID).address();
        const auto createHandle = REL::ID(CREATE_HANDLE_ID).address();
        if (!CodePatch::codeMatches(openMenu, OPEN_MENU_BYTES, sizeof(OPEN_MENU_BYTES)) || !CodePatch::codeMatches(createHandle, CREATE_HANDLE_BYTES, sizeof(CREATE_HANDLE_BYTES)) ||
            !CodePatch::callsTarget(openMenu + OPEN_MENU_CALL_OFFSET, createHandle)) {
            spdlog::warn("item_events_patch_skipped reason=open_menu_bytes_differ");
            return false;
        }

        // The stub lives in trampoline memory near the executable, so the 5-byte call can reach it.
        auto& trampoline = SKSE::GetTrampoline();
        if (trampoline.free_size() < STUB_SIZE + 14) {
            spdlog::warn("item_events_patch_skipped reason=trampoline_space free={}", trampoline.free_size());
            return false;
        }
        transferHandler = argHandler;
        auto*      stub = static_cast<std::uint8_t*>(trampoline.allocate(STUB_SIZE));
        const auto thunk = reinterpret_cast<std::uint64_t>(&openMenuCreateHandle);
        std::memcpy(stub, STUB_PREFIX, sizeof(STUB_PREFIX));
        std::memcpy(stub + sizeof(STUB_PREFIX), &thunk, sizeof(thunk));
        ::FlushInstructionCache(::GetCurrentProcess(), stub, STUB_SIZE);
        originalCreateHandle = reinterpret_cast<CreateHandleFunc>(createHandle);
        const auto callSite = openMenu + OPEN_MENU_CALL_OFFSET;
        const auto replaced = trampoline.write_call<5>(callSite, reinterpret_cast<std::uintptr_t>(stub));
        ::FlushInstructionCache(::GetCurrentProcess(), reinterpret_cast<const void*>(callSite), 5);
        if (replaced != createHandle) {
            spdlog::error("item_events_patch_failed reason=open_menu_call_replaced_unexpected");
            return false;
        }
        if (!installTransferCalls(trampoline)) {
            // Receipts alone are harmless: without the transfer calls no window is ever bound.
            return false;
        }
        installed = true;
        spdlog::info("item_events_patch_installed runtime={}", version.string("."));
        return true;
    }

    bool ContainerMenuPatch::isInstalled() {
        // Set once at plugin load.
        return installed.load();
    }

    std::optional<OpenMenuReceipt> ContainerMenuPatch::claimReceipt(const char*& argReason, std::uint64_t& argRecordedTotal) {
        // Every waiting receipt is taken, so none can be claimed by a later open. A claim never picks
        // the newest of several: anything other than exactly one clean receipt fails closed.
        std::size_t     count = 0;
        std::uint32_t   overwritten = 0;
        OpenMenuReceipt first;
        {
            std::lock_guard lock(receiptMutex);
            argRecordedTotal = recordedTotal.load();
            count = receiptCount;
            first = receipts[receiptHead];
            overwritten = receiptsOverwritten;
            receiptHead = 0;
            receiptCount = 0;
            receiptsOverwritten = 0;
        }
        const auto failures = recordFailures.exchange(0);
        if (!installed.load()) {
            argReason = "patch_not_installed";
        } else if (failures || overwritten) {
            argReason = "receipts_lost";
        } else if (count == 0) {
            argReason = "no_receipt";
        } else if (count > 1) {
            argReason = "ambiguous_receipts";
        } else if (!first.hasTarget || first.handle == 0) {
            argReason = "no_target";
        } else {
            argReason = "claimed";
            return first;
        }
        return std::nullopt;
    }

    std::uint64_t ContainerMenuPatch::receiptsRecorded() {
        // Only ever grows.
        return recordedTotal.load();
    }

    std::uint64_t ContainerMenuPatch::lastCallSequence() {
        // Written by the transfer thunk before it calls the handler.
        return lastCallSeq.load();
    }

    void ContainerMenuPatch::discardReceipts() {
        // A receipt of the old game can never be claimed by a window of the new one.
        std::lock_guard lock(receiptMutex);
        receiptHead = 0;
        receiptCount = 0;
        receiptsOverwritten = 0;
    }
}
