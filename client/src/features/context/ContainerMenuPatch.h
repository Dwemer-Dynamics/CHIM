// Two narrow native patches that let ItemEvents follow a follower exchange exactly. The menu events
// alone are not enough: ContainerMenu opens on a UI thread, where neither the container mode nor the
// partner can be read safely, and nothing tells when the engine is about to move the first item.
// On SkyrimSE 1.6.1170.0 only, and only after the exact bytes of every patched function and call
// site are checked, the engine's own calls are routed through thunks that call the original
// unchanged and return its result:
// - the handle call inside ContainerMenu's OpenMenu copies the requested mode and the target's
//   FormID, form type and handle into a small receipt list before the menu is shown;
// - the three calls of ContainerMenu's item transfer (single item, equip from the menu, take all)
//   tell ItemEvents when a transfer starts and ends, on the thread that runs it.
// Any other runtime or byte mismatch leaves the game unpatched, and ItemEvents then records nothing.

#pragma once

#include <cstddef>
#include <cstdint>
#include <optional>

namespace chim {
    // The primitive values one ContainerMenu open request carried. Nothing in it points at the engine.
    struct OpenMenuReceipt {
        // Patch sequence number when it was recorded, comparable with lastCallSequence().
        std::uint64_t sequence = 0;
        // LoadEpoch::current() when it was recorded.
        std::uint64_t epoch = 0;
        std::uint32_t mode = 0;
        // The handle value the engine stores for the menu's target; resolved only on the game thread.
        std::uint32_t handle = 0;
        RE::FormID    formId = 0;
        std::uint8_t  formType = 0;
        bool          hasTarget = false;
    };

    // Installs and owns the ContainerMenu patches and their receipt list. Every method may be called
    // from any thread; the receipt list has its own leaf lock.
    class ContainerMenuPatch {
    public:
        // Called before (argStarting true) and after (false) every patched item transfer call, on the
        // thread that runs it. It must not throw; nothing of the engine call is passed to it.
        using TransferCallHandler = void (*)(bool argStarting);

        // Receipts waiting for a ContainerMenu open; a further one overwrites the oldest, and the
        // next claim then fails.
        static constexpr std::size_t MAX_OPEN_RECEIPTS = 8;

        // Plugin load only, after CodePatch::allocateTrampoline() and before game threads run game code. Checks the runtime and every byte, then
        // patches the OpenMenu call and, only when that succeeded, all three transfer calls or none.
        // Returns true only when every patch is in place.
        static bool install(TransferCallHandler argHandler);

        // True when install() put every patch in place.
        static bool isInstalled();

        // Takes every waiting receipt and returns the receipt only when it was the single one, nothing
        // was overwritten or lost since the last claim and it has a target. argReason names the first
        // failed check otherwise (static text). argRecordedTotal is receiptsRecorded() read under the
        // same lock, so a receipt recorded after the claim always changes it.
        static std::optional<OpenMenuReceipt> claimReceipt(const char*& argReason, std::uint64_t& argRecordedTotal);

        // Receipts recorded since the plugin loaded; a change while a window is open means the engine
        // opened another container menu meanwhile.
        static std::uint64_t receiptsRecorded();

        // Sequence number of the latest transfer call start, 0 before the first.
        static std::uint64_t lastCallSequence();

        // Drops waiting receipts, so one of an earlier game is never claimed.
        static void discardReceipts();
    };
}
