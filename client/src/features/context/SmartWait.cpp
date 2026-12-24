// The chat's Smart Wait scene, kept for the next wait, and the opening of the game's Wait menu. See SmartWait.h.

#include "features/context/SmartWait.h"

#include "features/connection/ServerHandshake.h"
#include "features/narrator/NarratorDialogue.h"
#include "skyrim/GameEvents.h"
#include "ui/ViewSupport.h"

#include <spdlog/spdlog.h>

#include <system_error>
#include <thread>

namespace chim {
    namespace {
        // The game's own Wait menu, as the Wait key opens it (argSleeping false: waiting, not a bed). The address IDs
        // (SE 51618, AE 52490; VR through SE 51618, bit-identical in the VR Address Library) and signature are mainline: powerof3/CommonLibSSE RE::SleepWaitMenu::ToggleOpenMenu, which
        // powerof3's Papyrus Extender calls; this repository's CommonLib copy does not have it yet.
        void toggleSleepWaitMenu(bool argSleeping) {
            using Toggle = void(bool);
            static REL::Relocation<Toggle*> toggle{RELOCATION_ID(51618, 52490)};
            toggle(argSleeping);
        }

        // The game's own check before waiting. On a refusal it shows the matching vanilla message itself
        // (enemies nearby, in the air, trespassing...). IDs SE 39371, AE 40443 and the (actor, furniture) -> bool
        // signature are CommonLibSSE-NG's RE::Actor::CanSleepWait, also used by powerof3's po3 Tweaks (Sit To Wait).
        bool canSleepWait(RE::Actor* argActor) {
            using Check = bool(const RE::Actor*, RE::TESObjectREFR*);
            static REL::Relocation<Check*> check{RELOCATION_ID(39371, 40443)};
            return check(argActor, nullptr);
        }
    }

    std::string SmartWait::problem() {
        // The server first: without its capability the scene could never be sent. Then what would stop a wait.
        if (!ServerHandshake::get().smartWaitGeneration()) {
            return "This CHIM server does not offer Smart Wait. Update the server to use it.";
        }
        // The narrator's account of the wait starts from the player update, so without that hook it would never be told.
        if (!GameEvents::playerUpdateHooked()) {
            return "Smart Wait needs Skyrim 1.6.1170 or Skyrim VR 1.4.15: the private narrator could not tell of the wait on this game version.";
        }
        auto* player = RE::PlayerCharacter::GetSingleton();
        const auto session = LoadEpoch::sessionOf(LoadEpoch::ready());
        if (!player || !session) {
            return "Load a game before using Smart Wait.";
        }
        // The private narrator tells of the wait, so one must be chosen first.
        if (!NarratorDialogue::hasSelectedNarrator(*session)) {
            return "Smart Wait is told by your private narrator. Choose one under Private narrator first.";
        }
        if (player->IsInCombat()) {
            return "You cannot wait during combat.";
        }
        if (player->IsOnMount()) {
            return "Dismount before using Smart Wait.";
        }
        return {};
    }

    std::optional<std::string> SmartWait::normalized(const std::string& argText) {
        // The server's own rule: one line, white space runs as one space, no control characters, at most
        // MAX_TEXT_BYTES. Multi-byte UTF-8 passes through untouched.
        // The C1 controls U+0080 to U+009F (UTF-8 C2 80 to C2 9F) are refused too, as the server's \p{Cc} does.
        std::string   line;
        bool          space = false;
        unsigned char previous = 0;
        for (const unsigned char c : argText) {
            if (c == ' ' || c == '\t' || c == '\r' || c == '\n') {
                space = !line.empty();
                previous = c;
                continue;
            }
            if (c < 0x20 || c == 0x7F || (previous == 0xC2 && c >= 0x80 && c <= 0x9F)) {
                return std::nullopt;
            }
            previous = c;
            if (space) {
                line.push_back(' ');
                space = false;
            }
            line.push_back(static_cast<char>(c));
        }
        if (line.empty() || line.size() > MAX_TEXT_BYTES) {
            return std::nullopt;
        }
        return line;
    }

    bool SmartWait::begin(const LoadSession& argSession, const std::string& argText, std::string& argProblem) {
        // Everything is checked before anything is kept, so a refusal leaves no scene behind.
        const auto text = normalized(argText);
        if (!text) {
            argProblem = "Describe the wait in one short line.";
            return false;
        }
        argProblem = problem();
        const auto generation = ServerHandshake::get().smartWaitGeneration();
        if (!argProblem.empty() || !generation) {
            if (argProblem.empty()) {
                argProblem = "This CHIM server does not offer Smart Wait.";
            }
            return false;
        }
        if (!LoadEpoch::matches(argSession)) {
            argProblem = "The game changed. Open the chat again to use Smart Wait.";
            return false;
        }
        if (pending.active) {
            spdlog::info("smart_wait_replaced");
        }
        pending = {true, false, false, argSession, *text, *generation, std::chrono::steady_clock::now()};
        const auto mine = ++ticket;
        const auto deadline = std::chrono::steady_clock::now() + SETTLE_TIMEOUT;
        // The chat's release of the keyboard and of the pause takes effect on a later frame, so the menu is opened
        // from a check the game thread repeats until the game runs again. The wait touches no game object.
        try {
            std::thread([mine, deadline]() {
                while (ticket.load() == mine) {
                    std::this_thread::sleep_for(SETTLE_INTERVAL);
                    ViewSupport::onGameThread([mine, deadline]() { settle(mine, deadline); });
                    if (std::chrono::steady_clock::now() >= deadline + SETTLE_INTERVAL) {
                        break;
                    }
                }
            }).detach();
        } catch (const std::system_error&) {
            pending = {};
            ++ticket;
            argProblem = "Smart Wait could not open the Wait menu.";
            spdlog::warn("smart_wait_refused reason=thread_start");
            return false;
        }
        spdlog::info("smart_wait_armed bytes={}", text->size());
        return true;
    }

    void SmartWait::settle(std::uint64_t argTicket, std::chrono::steady_clock::time_point argDeadline) {
        // A check of an earlier scene, or one queued after this scene was opened, taken or dropped, does nothing.
        if (ticket.load() != argTicket || !pending.active) {
            return;
        }
        if (!LoadEpoch::matches(pending.session)) {
            cancel("game_changed", false);
            return;
        }
        auto* ui = RE::UI::GetSingleton();
        const bool blocked = !ui || ui->GameIsPaused() || ViewSupport::isGameMenuBlocking();
        if (blocked) {
            if (std::chrono::steady_clock::now() >= argDeadline) {
                cancel("menu_not_opened", true);
            }
            return;
        }
        // From here this scene's checks are over, whatever happens.
        ++ticket;
        if (ui->IsMenuOpen(RE::SleepWaitMenu::MENU_NAME)) {
            pending.menuSeen = true;
            spdlog::info("smart_wait_menu_already_open");
            return;
        }
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (!player || !canSleepWait(player)) {
            // The game said why on screen.
            cancel("wait_refused", false);
            return;
        }
        toggleSleepWaitMenu(false);
        pending.armedAt = std::chrono::steady_clock::now();
        spdlog::info("smart_wait_menu_requested");
    }

    void SmartWait::onSleepWaitMenu(bool argOpening) {
        // The scene belongs to the Wait menu it opened. Once that menu is up the player may take as long as they like
        // to choose the hours; closing it without waiting drops the scene, so a later wait never takes it.
        if (!pending.active) {
            return;
        }
        if (argOpening) {
            pending.menuSeen = true;
        } else if (!pending.waiting) {
            cancel("menu_closed", true);
        }
    }

    void SmartWait::onWaitStarted() {
        // The scene goes with the wait of its load that begins from its menu; ARM_TIMEOUT only bounds the time until
        // the menu has opened, so a long choice of hours keeps it.
        if (!pending.active) {
            return;
        }
        if (!LoadEpoch::matches(pending.session)) {
            cancel("game_changed", false);
            return;
        }
        if (!pending.menuSeen && std::chrono::steady_clock::now() - pending.armedAt > ARM_TIMEOUT) {
            cancel("expired", true);
            return;
        }
        pending.waiting = true;
    }

    std::optional<SmartWait::Taken> SmartWait::takeForWait(std::uint64_t argEpoch) {
        // Only a scene bound to a wait of this load, under the same server connection, is handed over.
        if (!pending.active || !pending.waiting) {
            return std::nullopt;
        }
        const auto current = ServerHandshake::get().smartWaitGeneration();
        if (pending.session.localEpoch != argEpoch || !LoadEpoch::matches(pending.session) || current != pending.generation) {
            cancel(current == pending.generation ? "game_changed" : "capability_changed", true);
            return std::nullopt;
        }
        Taken taken{std::move(pending.text), pending.generation};
        pending = {};
        ++ticket;
        spdlog::info("smart_wait_taken bytes={}", taken.text.size());
        return taken;
    }

    void SmartWait::cancel(const char* argReason, bool argNotify) {
        // Nothing is said when no scene was waiting, so ordinary waits and sleeps stay silent.
        if (!pending.active) {
            return;
        }
        pending = {};
        ++ticket;
        spdlog::info("smart_wait_dropped reason={}", argReason);
        if (argNotify) {
            RE::SendHUDMessage::ShowHUDMessage("CHIM: The Smart Wait scene was not sent.", nullptr, false);
        }
    }
}
