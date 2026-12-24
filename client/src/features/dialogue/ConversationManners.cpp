// ConversationManners implementation. See ConversationManners.h.

#include "features/connection/ServerHandshake.h"
#include "features/dialogue/ConversationManners.h"

#include "core/Config.h"
#include "skyrim/VrWrist.h"
#include "core/LoadEpoch.h"
#include "features/dialogue/DialogueRequests.h"
#include "features/dialogue/PlayerAttention.h"
#include "features/dialogue/PushToTalk.h"
#include "features/narrator/NarratorDialogue.h"
#include "features/speech/SpeakerManager.h"
#include "features/speech/VanillaVoiceMute.h"
#include "skyrim/ActorApproach.h"
#include "skyrim/GameTask.h"
#include "skyrim/Papyrus.h"

#include <spdlog/spdlog.h>

#include <algorithm>
#include <utility>

namespace chim {
    void ConversationManners::onPlayerUpdate(RE::PlayerCharacter& argPlayer) {
        // 1. A new load only records the current state. 2. Entering combat cancels once. 3. The next
        //    entry counts only after combat has stayed over for COMBAT_REARM.
        const auto ready = LoadEpoch::ready();
        const bool fighting = argPlayer.IsInCombat();
        if (ready != epoch) {
            epoch = ready;
            inCombat = fighting;
            calmSince.reset();
            addressed = 0;
            // The load forgot every approach slot; the old game's NPC is not touched.
            held = 0;
            heldToken.clear();
            return;
        }
        if (!ready) {
            return;
        }
        checkHold();
        if (!fighting) {
            const auto now = std::chrono::steady_clock::now();
            if (inCombat && !calmSince) {
                calmSince = now;
            } else if (inCombat && now - *calmSince >= COMBAT_REARM) {
                inCombat = false;
            }
            return;
        }
        calmSince.reset();
        if (inCombat) {
            return;
        }
        inCombat = true;
        releaseHold("combat");
        if (!ServerHandshake::get().conversations().combat) {
            return;
        }
        spdlog::info("dialogue_stopped_for_combat");
        DialogueRequests::cancelRepliesForCombat();
        DialogueRequests::dropHeldEventComments("combat_started");
        NarratorDialogue::dropPendingAutomatic("combat_started");
    }

    void ConversationManners::giveAttention(RE::Actor& argListener, const std::string& argChainId) {
        // The vanilla voice goes first, which also cuts a vanilla line already running.
        const auto listenerId = argListener.GetFormID();
        if (addressed != listenerId) {
            releaseAttention("new_listener");
        }
        addressed = listenerId;
        addressedChain = argChainId;
        lastAddressed = listenerId;
        VanillaVoiceMute::hold(&argListener, REPLY_WAIT_SECONDS);
        // Every sent line covers open mic and a listener the crosshair changed to after the chat opened.
        chatWaiting = false;
        holdListener(&argListener, "line_sent");
        if (held == listenerId) {
            heldUntil = Clock::now() + std::chrono::duration_cast<Clock::duration>(std::chrono::duration<float>(REPLY_WAIT_SECONDS));
        }
    }

    void ConversationManners::releaseAttention(const char* argReason) {
        // Without a hold left, a reply line has taken over (or the wait ran out) and its own cleanup
        // gives the voice back. An NPC still speaking an earlier line is also left to that cleanup.
        VrWrist::cancel();
        const auto listenerId = addressed;
        addressed = 0;
        if (listenerId == 0 || !VanillaVoiceMute::endHold(listenerId) || SpeakerManager::isSpeaking(listenerId)) {
            return;
        }
        VanillaVoiceMute::unmute(listenerId);
        spdlog::debug("conversation_attention_released actor={:08X} reason={}", listenerId, argReason);
    }

    void ConversationManners::onRequestRefused(const std::string& argChainId) {
        const auto* tasks = SKSE::GetTaskInterface();
        if (!tasks) {
            // The reply wait still ends the attention on its own.
            spdlog::warn("conversation_attention_release_skipped reason=no_task_interface");
            return;
        }
        GameTask::add(tasks, [argChainId]() {
            if (addressedChain == argChainId) {
                releaseAttention("request_refused");
                releaseHold("request_refused");
            }
        });
    }

    void ConversationManners::holdListener(RE::Actor* argListener, const char* argReason) {
        // 1. Only a standing, loaded NPC that is free to stop is held. 2. The NPC already held only waits
        //    longer. 3. A new NPC takes the shared approach slot (an action walking it keeps the slot),
        //    the old one walks again, and Papyrus stops the new one facing the player.
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (!argListener || !player || argListener->IsPlayerRef() || !argListener->Is3DLoaded() || argListener->IsDead() ||
            argListener->IsInCombat() || argListener->IsOnMount() || argListener->GetCurrentScene() ||
            argListener->AsActorState()->GetSitSleepState() != RE::SIT_SLEEP_STATE::kNormal) {
            return;
        }
        const auto listenerId = argListener->GetFormID();
        const auto waitUntil = Clock::now() + LISTEN_WAIT;
        if (held == listenerId) {
            heldUntil = std::max(heldUntil, waitUntil);
            return;
        }
        const auto session = LoadEpoch::sessionOf(LoadEpoch::ready());
        if (!session) {
            return;
        }
        releaseHold("new_listener");
        auto token = "converse-" + std::to_string(++nextHoldToken);
        const auto granted = ActorApproach::grant(ActorApproach::Request{token, ActorApproach::Purpose::Converse, *session, token,
            listenerId, player->GetFormID(), argListener->GetHandle().native_handle(), player->GetHandle().native_handle()});
        if (granted == ActorApproach::Grant::Rejected) {
            return;
        }
        if (!Papyrus::holdForConversation(argListener, player, token)) {
            ActorApproach::releaseOrDrop(token);
            return;
        }
        held = listenerId;
        heldToken = std::move(token);
        heldUntil = waitUntil;
        nextHoldCheck = Clock::now() + HOLD_CHECK;
        PlayerAttention::playerLineBegan(listenerId, 0);
        spdlog::debug("conversation_hold_begin actor={:08X} reason={}", listenerId, argReason);
    }

    void ConversationManners::holdForChat(RE::Actor* argListener) {
        // Only a hold that is in place now waits on the chat; a refused NPC leaves nothing to release.
        holdListener(argListener, "chat_opened");
        chatWaiting = argListener && held == argListener->GetFormID();
    }

    void ConversationManners::onChatClosed() {
        // An order, a menu or Escape closed the chat without a line: the NPC goes back to what it was doing.
        if (!chatWaiting) {
            return;
        }
        chatWaiting = false;
        if (!SpeakerManager::get().hasLineFor(held)) {
            releaseHold("chat_closed");
        }
    }

    void ConversationManners::releaseHoldOn(RE::FormID argActor, const char* argReason) {
        if (argActor != 0 && held == argActor) {
            releaseHold(argReason);
        }
    }

    void ConversationManners::endConversationWith(RE::FormID argActor) {
        if (argActor == 0) {
            return;
        }
        if (addressed == argActor) {
            releaseAttention("end_conversation");
        }
        if (held == argActor) {
            releaseHold("end_conversation");
        }
    }

    void ConversationManners::releaseHold(const char* argReason) {
        // Only an offset this hold still owns is cleared; one an action took over is left to that action.
        const auto listenerId = held;
        if (listenerId == 0) {
            return;
        }
        held = 0;
        chatWaiting = false;
        const auto token = std::exchange(heldToken, std::string{});
        if (const auto release = ActorApproach::releaseOrDrop(token)) {
            auto* actor = RE::TESForm::LookupByID<RE::Actor>(listenerId);
            if (actor) {
                Papyrus::releaseOwnedApproach(actor, *release);
            }
        }
        spdlog::debug("conversation_hold_released actor={:08X} reason={}", listenerId, argReason);
    }

    void ConversationManners::checkHold() {
        // 1. A lost NPC, or one the player walked away from, is let go at once. 2. A held push-to-talk key keeps the listen wait open. 3. While
        //    the NPC speaks or has a line queued, the hold lasts until the head turn would be released.
        if (held == 0) {
            return;
        }
        const auto now = Clock::now();
        if (now < nextHoldCheck) {
            return;
        }
        nextHoldCheck = now + HOLD_CHECK;
        auto* actor = RE::TESForm::LookupByID<RE::Actor>(held);
        if (!actor || !actor->Is3DLoaded() || actor->IsDead() || actor->IsInCombat() || !ActorApproach::owns(actor, heldToken)) {
            releaseHold("listener_lost");
            return;
        }
        const auto gap = ActorApproach::distance(actor, RE::PlayerCharacter::GetSingleton());
        if (gap < 0.0f || gap > WALK_AWAY_DISTANCE) {
            releaseHold("player_left");
            return;
        }
        if (PushToTalk::get().recordingHeld()) {
            heldUntil = std::max(heldUntil, now + LISTEN_WAIT);
            return;
        }
        if (SpeakerManager::get().hasLineFor(held)) {
            const auto after = std::chrono::duration<float>(Config::get().audio.headTrackingReleaseSeconds);
            heldUntil = now + std::chrono::duration_cast<Clock::duration>(after);
            return;
        }
        if (now >= heldUntil) {
            releaseHold("reply_done");
        }
    }
}
