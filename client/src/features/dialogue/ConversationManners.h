// How NPCs behave around a conversation: the NPC the player has just spoken to drops its vanilla chatter
// while the reply is on its way, and talk gives way when the player enters combat. The NPC the player
// starts talking to (a push-to-talk press, open mic speech, opening the chat or a sent line) also stops
// walking and faces the player until its reply has ended. Turning its head is PlayerAttention's work,
// and who may speak at all is SpeakerEligibility's test.

#pragma once

#include <chrono>
#include <cstdint>
#include <optional>
#include <string>

namespace chim {
    class ConversationManners {
    public:
        // Longest an addressed NPC waits for a reply before it gets its vanilla voice back.
        static constexpr float REPLY_WAIT_SECONDS = 45.0f;
        // Combat must stay over this long before entering it again counts as a new fight, so a combat
        // state that flickers does not cancel what was said in between.
        static constexpr auto COMBAT_REARM = std::chrono::seconds(5);
        // Longest a held listener stands waiting for the player's line once the player started talking
        // to it, while no push-to-talk key is held and no line has been sent.
        static constexpr auto LISTEN_WAIT = std::chrono::seconds(20);
        // How often the hold checks whether its NPC still speaks or has a line queued.
        static constexpr auto HOLD_CHECK = std::chrono::milliseconds(250);
        // About 15 m. A held listener walks again once the player is this far away.
        static constexpr float WALK_AWAY_DISTANCE = 1024.0f;

        // Game thread, from the qualified player update. With [Dialogue] CancelOnPlayerCombat, the moment
        // the player enters combat ends the talk under way. A load that starts in combat cancels nothing.
        static void onPlayerUpdate(RE::PlayerCharacter& argPlayer);

        // Game thread. The player's words for the request chain argChainId were just queued for argListener:
        // it stops vanilla talk. A reply line takes over from there.
        // An NPC addressed earlier and still waiting is released.
        static void giveAttention(RE::Actor& argListener, const std::string& argChainId);

        // Game thread. Lets the waiting NPC go: no reply is coming. Does nothing once its reply has begun.
        static void releaseAttention(const char* argReason);

        // Any thread. The server refused the request argChainId: releases its NPC, unless a newer line has
        // taken the attention since.
        static void onRequestRefused(const std::string& argChainId);

        // Game thread. The NPC the player's words went to last, kept after its reply; 0 before the first
        // line. [Npcs] EditKey edits it when the crosshair is on nobody.
        static RE::FormID lastListener() { return lastAddressed; }

        // Game thread. The player started talking to argListener: it stops walking and turns to the player,
        // and stays until its reply has ended, LISTEN_WAIT passes without a line, or the player walks
        // WALK_AWAY_DISTANCE away. Only one NPC is held; a new listener releases the old one. A seated,
        // mounted, fighting, unloaded or in-scene NPC, or one an action is already moving, is left alone.
        static void holdListener(RE::Actor* argListener, const char* argReason);

        // Game thread. The chat opened with argListener as the NPC a typed line would go to: it is held like
        // holdListener, and let go again if the chat closes before a line is sent.
        static void holdForChat(RE::Actor* argListener);

        // Game thread. An action is about to make argActor fight (attack or brawl): a hold on it ends now, so its
        // offset does not keep it standing where combat needs it to move. Any other held NPC is left alone.
        static void releaseHoldOn(RE::FormID argActor, const char* argReason);

        // Game thread. The chat closed. A hold it started with no line sent since ends, unless the NPC is
        // still answering an earlier line, which checkHold then sees through.
        static void onChatClosed();

        // Game thread. argActor ended the conversation (end_conversation): its reply wait and its listener hold
        // end now, so it gets its vanilla voice back and walks again. Another NPC's attention or hold is kept.
        static void endConversationWith(RE::FormID argActor);

    private:
        using Clock = std::chrono::steady_clock;

        // Game thread. Lets the held listener walk again.
        static void releaseHold(const char* argReason);

        // Game thread, from onPlayerUpdate. Keeps the hold while the player talks or the NPC answers, and
        // releases it [Audio] HeadTrackingReleaseSeconds after the reply, together with the head turn.
        static void checkHold();

        // Game thread only.
        static inline std::uint64_t epoch = 0;
        static inline bool inCombat = false;
        static inline std::optional<std::chrono::steady_clock::time_point> calmSince;
        static inline RE::FormID addressed = 0;
        static inline std::string addressedChain;
        static inline RE::FormID lastAddressed = 0;
        // The held listener, 0 when none, the ActorApproach token of its offset, and when it walks again.
        static inline RE::FormID held = 0;
        static inline std::string heldToken;
        static inline Clock::time_point heldUntil{};
        static inline Clock::time_point nextHoldCheck{};
        static inline std::uint64_t nextHoldToken = 0;
        // True from holdForChat until a line is sent or the hold ends.
        static inline bool chatWaiting = false;
    };
}
