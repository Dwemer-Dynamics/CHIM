// What the player and nearby NPCs do, reported to the server as npc.action and player.action
// context events: weapons, shouts, deaths, combat, bleedout, level-ups, learned shouts and Words of Power, going to sleep, spells, reanimations, returns from the dead, furniture,
// mounting and dismounting, fast travel, transformations, world pickups by the player or followers (book reads are sent by features/books/BookReads)
// and what the GRIP mod reports: the player grabbing, touching, leading or pinning an NPC, and that NPC's mood. The server stores the payload as is, so each
// action carries a plain-words description next to its identifier. The game time the player skips
// by waiting or sleeping is reported as a time.skip event, which every NPC's context may hold.
// A wait or sleep that runs to its end may also carry diary_nearby when the connected server
// advertises time_skip_nearby. That list is who was nearby at the end. It is not the party.

#pragma once

#include "core/LoadEpoch.h"

#include <nlohmann/json.hpp>

#include <chrono>
#include <cstdint>
#include <optional>
#include <string>
#include <unordered_map>

namespace chim {
    // Turns game events into actions. Game thread only, except for claimPickup.
    class ActionEvents {
    public:
        // Repeats of the same action by the same actor within these windows are dropped.
        static constexpr auto COMBAT_REPEAT = std::chrono::seconds(10);
        static constexpr auto SPELL_REPEAT = std::chrono::seconds(10);
        static constexpr auto FURNITURE_REPEAT = std::chrono::seconds(30);
        static constexpr auto PICK_UP_REPEAT = std::chrono::seconds(2);
        static constexpr auto GRIP_TOUCH_REPEAT = std::chrono::seconds(10);

        // argActor finished drawing (argDrawn) or sheathing argWeapon.
        static void onWeapon(RE::Actor* argActor, RE::TESForm* argWeapon, bool argDrawn);

        // argActor released a shout (argShout may be the shout or its spell).
        static void onShout(RE::Actor* argActor, RE::TESForm* argShout);

        // argVictim is dying, killed by argKiller (may be null). A kill is reported one game task later, with the
        // weapon or spell, a follower's blow credited to the player, a kill move and a dragon or far stronger foe. One
        // the party brought down also asks for a follower's remark.
        static void onDeath(RE::Actor* argVictim, RE::Actor* argKiller);

        // argActor entered (argStarted) or left combat; argTarget is its opponent when known.
        static void onCombat(RE::Actor* argActor, RE::Actor* argTarget, bool argStarted);

        // argActor fell to the ground, nearly unconscious. The player's bleedout may also get a nearby NPC's comment.
        static void onBleedout(RE::Actor* argActor);

        // The game's tracked statistic argStat went up (TESTrackedStatsEvent). "Level Increases", "Shouts Learned" and
        // "Words of Power Learned" are sent as the player's level_up (with the new level), shout_learned and word_learned
        // actions and may get a nearby NPC's comment; every other statistic is ignored.
        static void onTrackedStat(const RE::BSFixedString& argStat);

        // Shortest skip worth reporting, in game hours: a wait closed before any time passed is none.
        static constexpr double MIN_SKIP_HOURS = 1.0 / 60.0;
        // Most {"rid"} objects a finished time.skip may put in diary_nearby.
        static constexpr std::size_t DIARY_NEARBY_LIMIT = 24;

        // The player went to sleep (argStarted) or woke up; argInterrupted when woken early. Going to
        // sleep is a player.action; waking up sends the hours slept as a time.skip.
        static void onSleep(bool argStarted, bool argInterrupted);

        // The player started (argStarted) or stopped waiting; argInterrupted when stopped early. The
        // start only marks the game time; the stop sends the hours waited as a time.skip.
        static void onWait(bool argStarted, bool argInterrupted);

        // argCaster cast the spell argSpellId; the actor it is aimed at is named when there is one.
        static void onSpellCast(RE::Actor* argCaster, RE::FormID argSpellId);

        // argRaised rose as a reanimated corpse, raised by argCaster with the spell argSpell when those are known.
        // argHoursLeft is the game time the magic still lasts, nothing when it has no end worth telling.
        static void onReanimated(RE::Actor* argRaised, RE::Actor* argCaster, const std::string& argSpell, std::optional<double> argHoursLeft);

        // The magic left argRaised, or it fell again.
        static void onReanimationEnded(RE::Actor* argRaised);

        // argActor, a tracked NPC that was dead, is alive again without reanimation magic (a script, a mod or the
        // console revived it). Who did it is not known, so the NPC is the only character named.
        static void onResurrected(RE::Actor* argActor);

        // argActor started (argEntered) or stopped using argFurniture (chair, bed, workbench...).
        static void onFurniture(RE::Actor* argActor, RE::TESObjectREFR* argFurniture, bool argEntered);

        // The player fast-travelled for argHours of game time.
        static void onFastTravel(float argHours);

        // argActor changed race (werewolf, vampire lord and back).
        static void onRaceSwitched(RE::Actor* argActor);

        // A confirmed transfer still ends the physical hold, without a second spoken reaction.
        static void pollGrabs(RE::FormID argTransferred = 0);

        // The GRIP mod sent argEvent (such as GRIP_Grab or GRIP_Mood) about argNpc, with its text and number
        // arguments. The player's grabs, releases, touches, brushes, leading and pins become player.action with
        // argNpc as target; mood changes, unpinning and what a fed-up NPC does become argNpc's npc.action. A touch
        // or brush of the same body area within GRIP_TOUCH_REPEAT, and the end of a touch, are not sent.
        static void onGrip(RE::Actor* argNpc, const std::string& argEvent, const std::string& argText, float argNumber);

        // The player picked up argCount of the item argItemId from the world. A positive
        // argMinimumStackValue skips priced stacks whose total gold value is below it; zero checks no price.
        static void onItemPickedUp(RE::FormID argItemId, std::int32_t argCount, std::int64_t argMinimumStackValue = 0);

        // Any thread. Return true for the first receipt. Dialogue actions claim the move before calling the engine.
        static bool claimPickup(RE::FormID argReceiver, RE::FormID argItemId, std::uint32_t argReference, std::uint64_t argOriginEpoch);

        // A world reference moved into a follower's inventory outside the dialogue actions.
        static void onWorldPickup(RE::FormID argReceiver, RE::FormID argItemId, std::int32_t argCount, std::uint64_t argOriginEpoch);

        // Record a confirmed gain for the acquiring follower alone.
        static void recordFollowerPickup(RE::Actor* argActor, RE::TESBoundObject* argItem, std::int32_t argCount, std::uint64_t argOriginEpoch);

        // Game thread. The NPC argActor drank or ate argItem through CHIM (the consume action, or an item the player
        // handed over). Sent as its consume_item with the item's base and plugin, so the server can tell alcohol
        // apart and know when the NPC is drunk. Unlike the player's consume_item it is not a small gameplay event.
        static void onNpcConsumed(RE::Actor* argActor, RE::AlchemyItem* argItem);

        // Game thread, once per session from SaveState's ready handler: the minimum stack value goes
        // back to zero for argSession and one GET of the pickup policy is queued for it.
        static void onLoadReady(const LoadSession& argSession);

        // Game thread: the minimum stack value the server set for the session being played, or zero
        // when it set none, has not answered yet, or the game has moved on since it answered.
        static std::int64_t pickupMinimum();

        // argActivator activated argActivated (TESActivateEvent). Levers, puzzle pillars, shrines and the other
        // activators of DetailEvents go there; the player activating a mount is reported here, as in the old
        // plugin (mounting when not on a mount yet, dismounting otherwise).
        static void onActivate(RE::TESObjectREFR* argActivator, RE::TESObjectREFR* argActivated);

        // argFeeder, a vampire NPC, fed on argVictim (null when it is no longer loaded; argVictimName names it then).
        // Sent as the feeder's vampire_feed npc.action with the victim as target, so nearby NPCs have it in context.
        static void onVampireFeed(RE::Actor* argFeeder, RE::Actor* argVictim, const std::string& argVictimName);

        // Game thread. The loaded living allowed actors within ListenDistance, nearest first, as a
        // diary_nearby (or Perform mode) array of {"rid"} only. Nothing when the actor list cannot be read. An empty
        // array means the street was read and nobody qualified. argSleep also keeps an active follower
        // who is not explicitly excluded. Reads only: nobody is registered or granted.
        static std::optional<nlohmann::json> scanDiaryNearby(bool argSleep);

    private:
        // Small gameplay events are sent through the same tracking, repeat and send helpers.
        friend class DetailEvents;

        // Sends the killed action of a death read from the recent hits. argAmbient and argFinisher are what the
        // death event itself showed.
        static void reportKill(RE::Actor& argVictim, RE::Actor& argKiller, bool argAmbient, bool argFinisher);

        // The actor argSpell is aimed at as argCaster releases it, or null when it has none.
        static RE::Actor* spellTarget(RE::Actor& argCaster, const RE::SpellItem& argSpell);

        // Sends mount or dismount when the player (argActivator) activated a mount (argActivated).
        static void onMountActivated(RE::TESObjectREFR* argActivator, RE::TESObjectREFR* argActivated);

        // Game time and load when a wait or a sleep began, so its end can tell how long it lasted.
        struct SkipStart {
            bool          active = false;
            double        gameDays = 0.0;
            std::uint64_t epoch = 0;
        };

        // Marks argStart with the current game time and load.
        static void beginSkip(SkipStart& argStart);

        // Sends a time.skip for argCause ("wait" or "sleep") from argStart to now and clears argStart.
        // Nothing is sent when the start was not seen in this load, or when almost no time passed. A wait
        // or a sleep that was not interrupted also carries a new request_id and its load's session_id at
        // the root. diary_nearby is added only when that identity is actually written and time_skip_nearby
        // is current. The worker drops the list if that generation or session is stale before the send.
        static void endSkip(SkipStart& argStart, const char* argCause, bool argInterrupted);

        // True for the player and for NPCs the plugin manages within [Context] ListenDistance of the
        // player: actions of NPCs the player cannot see are not worth the server's context.
        static bool isTracked(RE::Actor* argActor);

        // True when argActor did argAction less than argWindow ago; otherwise records it now.
        static bool isRepeat(RE::Actor* argActor, const std::string& argAction, std::chrono::seconds argWindow);

        // "The player" for the player, the display name for anyone else.
        static std::string nameOf(RE::TESObjectREFR* argReference);

        // Sends player.action when argActor is the player and npc.action otherwise, with argActor as
        // actor and argTarget (optional) as target. argDetails gets the action and description added.
        static void sendAction(RE::Actor* argActor, const std::string& argAction, const std::string& argDescription,
            nlohmann::json argDetails = nlohmann::json::object(), RE::Actor* argTarget = nullptr);

        // The wait and the sleep in progress. Only the game thread uses them.
        static inline SkipStart waitStart;
        static inline SkipStart sleepStart;

        // Last time each actor + action was sent, for isRepeat. Only the game thread uses it.
        static inline std::unordered_map<std::string, std::chrono::steady_clock::time_point> lastSent;

        // Where the server's pickup policy is read, and the largest minimum it may set.
        static constexpr const char*  PICKUP_POLICY_PATH = "/api/v1/context/pickup-policy";
        static constexpr std::int64_t MAX_PICKUP_MINIMUM = 2147483647;

        // The minimum stack value in a pickup policy answer, or nothing when argResponse is not a 200
        // {"type":"context.pickup_policy"} object with an integer minimum_stack_value of 0 to
        // MAX_PICKUP_MINIMUM. Plain JSON only, so any thread may call it.
        static std::optional<std::int64_t> parsePickupPolicy(int argStatus, const nlohmann::json& argBody);

        // The session the pickup policy was asked for and the minimum it answered (zero until then).
        // Only the game thread uses them; an answer of another session never changes them.
        static inline LoadSession  pickupPolicySession;
        static inline std::int64_t pickupMinimumValue = 0;
    };
}
