// Soulgaze handoff from CHIM Chat. See SoulgazeHandoff.h. The PrismaUI SDK header needs <Windows.h> with the
// Unicode API, so it is only included here.

#include "features/vision/SoulgazeHandoff.h"

#include "features/dialogue/DialogueRequests.h"
#include "features/dialogue/PushToTalk.h"
#include "features/vision/Soulgaze.h"
#include "ui/BackgroundLifeView.h"
#include "ui/BrowserView.h"
#include "ui/ChatView.h"
#include "ui/ConfigManagerView.h"
#include "ui/ConfirmationView.h"
#include "ui/DiariesView.h"
#include "ui/PluginsView.h"
#include "ui/InteractView.h"
#include "ui/MasterMenuView.h"
#include "ui/UiHost.h"
#include "ui/UtilitiesView.h"
#include "ui/ViewSupport.h"

#ifndef UNICODE
#define UNICODE
#endif
#include <Windows.h>

#include "ui/PrismaUI_API.h"

#include <memory>
#include <system_error>
#include <thread>

namespace chim {
    namespace {
        // True while another CHIM window is open, focused or not: the windows Soulgaze stays out of.
        bool isOtherWindowOpen() {
            return ChatView::isVisible() || UtilitiesView::isVisible() || MasterMenuView::isVisible() || DiariesView::isVisible() || PluginsView::isVisible() ||
                BackgroundLifeView::isVisible() || BrowserView::isVisible() || ConfirmationView::isVisible() || InteractView::isVisible() ||
                ConfigManagerView::isVisible();
        }

        // True when argCurrent, the NPC who would answer now, is the very actor pinned in argPinned:
        // the same game, the same form and the same live actor, so a reused form is not taken for it.
        bool isSameListener(const DialogueTarget& argPinned, const DialogueTarget& argCurrent) {
            const auto pinned = argPinned.listenerHandle.get();
            return pinned && argCurrent.session == argPinned.session && argCurrent.listenerId == argPinned.listenerId &&
                RE::TESForm::LookupByID<RE::Actor>(argCurrent.listenerId) == pinned.get();
        }
    }

    void SoulgazeHandoff::start(const LoadSession& argSession, const DialogueTarget* argListener, std::uint64_t argChatOpening,
        std::uint64_t argChatPage, std::optional<ManualCapture::Subject> argCapture) {
        // A new ticket ends any handoff still waiting, so only the newest press can start a capture. What
        // the checks compare with is copied, so they own it after the caller has forgotten it.
        const auto current = ticket.fetch_add(1) + 1;
        if (!UiHost::request()) {
            spdlog::warn("chat_handoff_failed to=soulgaze reason=prisma_missing");
            RE::SendHUDMessage::ShowHUDMessage("CHIM: Soulgaze is unavailable here.", nullptr, false);
            return;
        }
        capture = argCapture;
        const auto origin = argSession;
        const auto listener = argListener ? std::optional<DialogueTarget>(*argListener) : std::nullopt;
        // A short wait off the game thread asks the game thread to look again; it touches no game object
        // and ends as soon as the handoff was started, refused or replaced. The check queued last runs
        // after the deadline and reports that the game did not come back in time. clearSince lives only as
        // long as these checks do; the game thread alone reads it.
        const auto deadline = std::chrono::steady_clock::now() + SETTLE_TIMEOUT;
        const auto clearSince = std::make_shared<std::optional<std::chrono::steady_clock::time_point>>();
        try {
            std::thread([current, origin, listener, argChatOpening, argChatPage, deadline, clearSince]() {
                while (ticket.load() == current) {
                    std::this_thread::sleep_for(SETTLE_INTERVAL);
                    ViewSupport::onGameThread([current, origin, listener, argChatOpening, argChatPage, deadline, clearSince]() {
                        settle(current, origin, listener ? &*listener : nullptr, argChatOpening, argChatPage, deadline, *clearSince);
                    });
                    if (std::chrono::steady_clock::now() >= deadline) {
                        break;
                    }
                }
            }).detach();
        } catch (const std::system_error&) {
            ticket.fetch_add(1);
            spdlog::warn("chat_handoff_failed reason=thread_start");
            RE::SendHUDMessage::ShowHUDMessage("CHIM: Soulgaze is unavailable here.", nullptr, false);
        }
    }

    void SoulgazeHandoff::settle(std::uint64_t argTicket, const LoadSession& argSession, const DialogueTarget* argListener,
        std::uint64_t argChatOpening, std::uint64_t argChatPage, std::chrono::steady_clock::time_point argDeadline,
        std::optional<std::chrono::steady_clock::time_point>& argClearSince) {
        // Every way out below except waiting changes the ticket, so the checks still queued do nothing.
        if (ticket.load() != argTicket) {
            return;
        }
        constexpr auto unavailable = "CHIM: Soulgaze is unavailable here.";
        // The clock decides first, so a check that waited in the queue never acts late.
        const auto now = std::chrono::steady_clock::now();
        if (now >= argDeadline) {
            ticket.fetch_add(1);
            spdlog::warn("chat_handoff_dropped to=soulgaze reason=release_not_settled");
            RE::SendHUDMessage::ShowHUDMessage(unavailable, nullptr, false);
            return;
        }
        // The game the chat was opened in must still be played; after a load nothing is said.
        if (!LoadEpoch::matches(argSession)) {
            ticket.fetch_add(1);
            spdlog::info("chat_handoff_dropped to=soulgaze reason=game_changed");
            return;
        }
        // The handoff belongs to the chat opening that pressed Soulgaze: a later opening, even one closed
        // again since, or a new page load ends it.
        if (!ChatView::isClosedSince(argChatOpening, argChatPage)) {
            ticket.fetch_add(1);
            spdlog::info("chat_handoff_dropped to=soulgaze reason=chat_reopened");
            return;
        }
        // A game menu or another CHIM window that opened meanwhile keeps the keyboard and the screen.
        if (ViewSupport::isGameMenuBlocking() || isOtherWindowOpen()) {
            ticket.fetch_add(1);
            spdlog::info("chat_handoff_dropped to=soulgaze reason=menu_or_window_open");
            RE::SendHUDMessage::ShowHUDMessage(unavailable, nullptr, false);
            return;
        }
        // Still paused or focused, or the game window is in the background: the next check looks again. A
        // focus of any PrismaUI view counts, so nothing starts under a window of another plugin either.
        auto* ui = RE::UI::GetSingleton();
        auto* prisma = static_cast<PRISMA_UI_API::IVPrismaUI1*>(UiHost::request());
        if ((ui && ui->GameIsPaused()) || (prisma && prisma->HasAnyActiveFocus()) || !PushToTalk::gameInForeground()) {
            argClearSince.reset();
            return;
        }
        // A capture must not start on the first check that finds the game running: the chat may still be
        // on the screen. It waits for a second such check a set time later on the clock.
        if (!argClearSince) {
            argClearSince = now;
            return;
        }
        if (now - *argClearSince < SETTLE_SEPARATION) {
            return;
        }
        // The game runs again. Soulgaze needs the very actor the chat opened on; Capture Visual Description
        // is of the place, so it needs no NPC and nobody is compared.
        const bool isPlace = capture == ManualCapture::Subject::Place;
        std::string problem;
        const auto current = DialogueRequests::prepareTarget(problem);
        const bool isSame = argListener && current && isSameListener(*argListener, *current);
        ticket.fetch_add(1);
        if (!isSame && !isPlace) {
            spdlog::info("chat_handoff_dropped to=soulgaze reason=target_changed listener={:08X}", argListener ? argListener->listenerId : 0);
            RE::SendHUDMessage::ShowHUDMessage("CHIM: the Soulgaze target changed; nothing was captured.", nullptr, false);
            return;
        }
        PushToTalk::get().cancel("soulgaze");
        if (capture) {
            // The chat's capture actions store a look; ManualCapture checks the pinned actor again itself.
            ManualCapture::get().start(*capture, isPlace ? nullptr : argListener);
            return;
        }
        // Started as the Soulgaze key does, with the pinned listener as the one who must still answer.
        // Soulgaze says so itself when it is busy or blocked, and the pinned actor is checked once more
        // before the scene is sent.
        Soulgaze::get().onKeyDown(DialogueRequests::sendScene, argListener);
    }
}
