// Player Interact chooser for the PrismaUI page Data/PrismaUI/views/CHIM/interact.html.
// The page only shows what this view sends and echoes one choice. This view captures the target (the
// crosshair reference, else scenery the camera looks at within interact.max_range, else the player),
// asks InteractActions which actions fit, adds the server's Interact compositions when the target is a
// living actor in reach, and starts only an action from that list. When the server offers interact_plan
// and interact.freetext, a "Describe what you do" box sends a free-text plan with an optional Item and
// Magic choice; the server plans it, the run executes natively and the server narrates the result.
// The Master Menu, the Interact power and [Interact] Key open it. GameEvents handles load, menu and
// completion notifications.

#pragma once

#include "features/interact/InteractCompositions.h"
#include "features/interact/InteractSnapshot.h"
#include "features/interact/InteractActions.h"

#include <nlohmann/json.hpp>

#include <atomic>
#include <cstdint>
#include <optional>
#include <string>
#include <string_view>
#include <vector>

namespace chim {
    // One chooser. Public methods other than notifyCompletion(), notifyCompositionSettled() and onGameMenuChanged() run on the
    // game thread. PrismaUI callbacks and a completion recorded off the game thread are moved there
    // before they change the view.
    class InteractView {
    public:
        static constexpr auto VIEW_PATH = "CHIM/interact.html";
        // The page calls this listener. Native code calls window.chimInteract.setModel.
        static constexpr auto COMMAND_FUNCTION = "chimInteractCommand";
        // interact.js sets window.chimInteractVersion. Only a page with this version is opened.
        static constexpr auto PAGE_VERSION = "4";
        // Longest command accepted from the page, and longest model sent to it, in bytes. A describe command
        // carries up to 1000 bytes of text, escaped; a picker model carries up to 300 rows.
        static constexpr std::size_t MAX_COMMAND_BYTES = 4096;
        static constexpr std::size_t MAX_MODEL_BYTES = 65536;
        // This slice has no value picker and no selected inventory item. Every started action uses
        // this value and a null item, and only an offered action whose bounds contain it is listed.
        static constexpr float FIXED_VALUE = 0.0f;

        // Creates the hidden view. Called once at kDataLoaded.
        static void init();

        // Game thread, because the player asked. Captures the current crosshair reference and opens
        // the chooser for it. Returns false, showing nothing, when the view cannot own that target.
        // argQuietWhenBusy: a key press while another screen or text box has input stays silent instead of a notice.
        static bool openFromCurrentCrosshair(bool argQuietWhenBusy = false);

        // Closes the chooser. An action already started is left with the registry.
        static void close();

        // A load or new game closes the chooser and drops its correlation. The old attempt is not started again.
        static void onGameEnding();

        // Any thread, from the menu listener. A game menu that takes the screen closes the chooser.
        // PrismaUI's own focus menu does not. An action already started is left with the registry.
        static void onGameMenuChanged(std::string_view argMenuName, bool argOpening);

        // The one completion for the attempt this chooser started. The registry calls this when it
        // records that completion; this view does not poll. A matching call updates the page once.
        // A call for another attempt, another load, or a chooser that has moved on does nothing.
        static void notifyCompletion(const InteractActions::Completion& argCompletion);

        // Any thread, including while InteractCompositions holds its own lock: the work is always queued
        // to the game thread. InteractCompositions calls this when the run argRequestId settles or is
        // dropped; this view does not poll. The queued task reads the observation once, and only the
        // composition this chooser started, still awaiting, gets its one result.
        static void notifyCompositionSettled(std::string argRequestId);

        // True while the chooser is shown and owns the keyboard.
        static bool isVisible() { return isOpen; }

        // Game thread. The player changed cell: a free-text run started from this view is cancelled.
        static void onPlayerCellChanged();

    private:
        // One row the page was allowed to offer. The id is what a later choice must echo. A composition
        // row also keeps the server id and revision listed at open; the page never sends either.
        struct Offer {
            std::string id;
            std::string label;
            std::string description;
            std::string compositionId;
            std::uint64_t compositionRevision = 0;
        };

        enum class Phase : std::uint8_t { Closed, Choosing, Awaiting, Result };
        // Which service owns the attempt this opening started.
        enum class AttemptKind : std::uint8_t { None, PluginAction, Composition, Plan };

        // The page was loaded or reloaded: closes an open chooser and checks the new page's version.
        static void onDomReady(std::uint64_t argGeneration);

        // A command from the page. argOriginEpoch is the ready load when PrismaUI delivered it, and
        // argGeneration is the newest page load then.
        static void onCommand(const std::string& argJson, std::uint64_t argOriginEpoch, std::uint64_t argGeneration);

        // Applies one queued completion on the game thread.
        static void deliverCompletion(const InteractActions::Completion& argCompletion);

        // Game thread. Shows the finished composition argRequestId once, from the service's observation.
        static void deliverComposition(const std::string& argRequestId);

        // Game thread. Adds up to the page's remaining rows from the server's composition list, when the
        // target is a living actor the composition service would accept now.
        static void addCompositionOffers(RE::TESObjectREFR& argReference, std::vector<Offer>& argOffers);

        // Game thread. Starts the chosen composition on the captured actor and shows the waiting line or
        // the refusal.
        static void beginComposition(const Offer& argOffer, RE::TESObjectREFR& argReference);

        // Game thread. Checks one describe command and starts the free-text plan on the captured target.
        static void beginPlan(const nlohmann::json& argCommand);

        // Game thread. Sends the Item or Magic picker rows for this opening.
        static void sendPicker(const std::string& argPicker);

        // Game thread. Shows a finished or refused free-text run once.
        static void deliverPlan(const InteractCompositions::Observation& argObservation);

        // Gives the keyboard back, hides the view and forgets this opening. argReason is the log word.
        // argTellPage sends state "closed" when the page did not already hide itself.
        static void retire(const char* argReason, bool argTellPage = true);

        // Sends one model to the current page. False when the page cannot take it.
        static bool pushModel(const nlohmann::json& argModel);

        // Shows the offered actions and the Describe box for the opening already stored. argMessage, when set,
        // replaces the status line, such as a refusal that keeps the draft.
        static bool showChoosing(bool argFilteredEverything, const char* argMessage = nullptr);

        // Shows the waiting line for the action the player chose.
        static void showAwaiting();

        // Pauses the game while the player chooses, and lets it run once an attempt has started, so its handler
        // and the registry's wall-clock wait can run. The view keeps the keyboard either way.
        static void setPaused(bool argPaused);

        // Shows one finished outcome and remembers that this opening has its one result.
        static void showOutcome(const char* argStatus, const std::string& argMessage);

        // The captured reference, only while the handle still names the same form.
        static RE::TESObjectREFR* capturedTarget();

        static inline void*         prisma = nullptr;
        static inline std::uint64_t view = 0;
        // Newest page load PrismaUI reported, counted on PrismaUI's thread.
        static inline std::atomic<std::uint64_t> latestDomGeneration = 0;
        // Openings of interrupting game menus, counted on the menu listener's thread.
        static inline std::atomic<std::uint64_t> menuInterruptions = 0;
        // Page state, game thread only.
        static inline bool          pageCompatible = false;
        static inline std::uint64_t domGeneration = 0;
        static inline std::atomic<bool> isOpen = false;
        static inline Phase         phase = Phase::Closed;
        // The id the page echoes. It is not the registry attempt id.
        static inline std::string   viewRequestId;
        // The attempt started from this opening, once beginPlayerAction or InteractCompositions::begin
        // has returned one. attemptKind says which of the two owns it.
        static inline std::string   attemptId;
        static inline AttemptKind   attemptKind = AttemptKind::None;
        static inline std::string   selectedActionId;
        static inline std::string   targetLabel;
        static inline RE::ObjectRefHandle targetHandle;
        static inline RE::FormID    targetFormId = 0;
        static inline std::vector<Offer> offers;
        // The captured target's kind bit and whether the Describe box was offered for this opening.
        static inline std::uint8_t  targetBit = 0;
        static inline bool          describeOffered = false;
        // Execution reach the plan uses, from interact.config at open.
        static inline int           planRange = 0;
        // Picker rows sent to the page. A describe command may name only these keys.
        static inline std::vector<InteractSnapshot::ItemRow> itemRows;
        static inline std::vector<InteractSnapshot::MagicRow> magicRows;
        // A free-text run whose view was closed before it settled. Its result is a notification only.
        static inline std::string   backgroundPlanId;
        static inline std::uint64_t openEpoch = 0;
        static inline std::uint64_t openInterruptions = 0;
        // True after this opening has shown its one outcome, so a second completion does not replace it.
        static inline bool          completionDelivered = false;
    };
}
