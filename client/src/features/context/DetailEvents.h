// Small gameplay events: the little things the player (and, for some objects, a nearby NPC) does, reported as
// player.action and npc.action context events. Using levers, pull chains, puzzle pillars, claw door keyholes, shrines,
// standing stones and buttons; discovered places, learned spells, diseases, trapped souls, crafted, harvested and
// consumed items, locks opened with a key, persuasion, intimidation and bribes, jail, skill milestones, and the
// player or a tracked NPC starting or stopping to use furniture (sent by ActionEvents, switched here).
//
// The server's context.detail_events.* settings switch them on and off, all at once or one by one, and set the skill
// milestone step and two repeat windows. The game reads them once per load from GET /api/v1/context/detail-events;
// until an answer comes, and with an old server that has no such route, every event is on with the default numbers.

#pragma once

#include "core/LoadEpoch.h"

#include <nlohmann/json.hpp>

#include <array>
#include <chrono>
#include <cstdint>
#include <optional>
#include <string>
#include <string_view>
#include <utility>
#include <vector>

namespace chim {
    // Turns small gameplay events into actions through ActionEvents. Every method runs on the game's main thread.
    class DetailEvents {
    public:
        // One switch each; the server's DetailEventPolicy::EVENTS has the same keys.
        enum class Event : std::uint8_t {
            PULL_LEVER, ROTATE_PILLAR, USE_CLAW_DOOR, PRAY_SHRINE, STANDING_STONE, PRESS_BUTTON, UNLOCK_WITH_KEY,
            LOCATION_DISCOVERED, SPELL_LEARNED, DISEASE_CONTRACTED, SOUL_TRAPPED, CRAFT_ITEMS, SKILL_INCREASE,
            CONSUME_ITEM, HARVEST, SPEECH, JAIL, FURNITURE, COUNT
        };
        static constexpr std::size_t EVENT_COUNT = static_cast<std::size_t>(Event::COUNT);
        static constexpr std::array<std::string_view, EVENT_COUNT> EVENT_KEYS = {"pull_lever", "rotate_pillar", "use_claw_door",
            "pray_shrine", "standing_stone", "press_button", "unlock_with_key", "location_discovered", "spell_learned",
            "disease_contracted", "soul_trapped", "craft_items", "skill_increase", "consume_item", "harvest", "speech", "jail", "furniture"};

        // The settings as the game applies them. The defaults are the server's.
        struct Policy {
            bool                             enabled = true;
            std::array<bool, EVENT_COUNT>    events = filledEvents();
            int                              skillStep = 5;
            std::chrono::seconds             consumeRepeat{30};
            std::chrono::seconds             harvestRepeat{30};

            // Every event on.
            static constexpr std::array<bool, EVENT_COUNT> filledEvents() {
                std::array<bool, EVENT_COUNT> all{};
                all.fill(true);
                return all;
            }
        };

        // Fixed repeat windows: a pillar turns once per press and its turn takes about a second; activating a lever or
        // a button again while it moves is one use; a blessing lasts long after it is taken.
        static constexpr auto PILLAR_REPEAT = std::chrono::seconds(1);
        static constexpr auto ACTIVATOR_REPEAT = std::chrono::seconds(3);
        static constexpr auto BLESSING_REPEAT = std::chrono::seconds(30);
        // Most distinct items one crafting session lists, and the farthest a lock opened with a key may be.
        static constexpr std::size_t MAX_CRAFTED_NAMES = 8;
        static constexpr float       KEY_UNLOCK_REACH = 600.0f;

        // Game thread, once per session from ActionEvents::onLoadReady: the policy goes back to its defaults, the
        // spell list of the loaded save is remembered without reporting it, and one GET of the policy is queued.
        static void onLoadReady(const LoadSession& argSession);

        // argActivator activated argActivated. Returns true when argActivated is one of the activators reported here
        // (a lever, pull chain, puzzle pillar, claw door keyhole, shrine, standing stone or button), sent or not, so
        // no other activation check runs.
        static bool onActivate(RE::TESObjectREFR* argActivator, RE::TESObjectREFR* argActivated);

        // The player started (argEntered) or stopped using the furniture argFurnitureName. Items crafted there are
        // sent together as one craft_items action when the player leaves it.
        static void onPlayerFurniture(bool argEntered, const std::string& argFurnitureName);

        // The game's tracked statistic argStat went up. "Persuasions", "Intimidations" and "Bribes" name the NPC the
        // player talks to; "Times Jailed" and "Jail Escapes" are sent as jailed and jail_escape. Others are ignored.
        static void onTrackedStat(std::string_view argStat);

        // The player discovered the map marker named argPlace.
        static void onLocationDiscovered(const std::string& argPlace);

        // The player's spell list may have changed (SpellsLearned, or a magic effect applied to the player). Spells
        // and powers new since the last look are sent as spell_learned, new diseases as disease_contracted. Abilities
        // are left out: standing stones, races and quests add them all the time.
        static void onPlayerSpellsChanged();

        // The player trapped the soul of argVictim in a soul gem.
        static void onSoulTrapped(RE::Actor* argVictim);

        // The player made argItem at a forge, workbench, alchemy lab, enchanter or cooking pot.
        static void onItemCrafted(RE::TESForm* argItem);

        // argObject's lock changed. A lock the player opens with a key they carry is sent as unlock_with_key; picked
        // locks are reported by ActionEvents from the Locks Picked statistic instead.
        static void onLockChanged(RE::TESObjectREFR* argObject);

        // The player's argSkill went up. Only levels that are a multiple of the policy's skill step are sent.
        static void onSkillIncreased(RE::ActorValue argSkill);

        // The player equipped the base argItemId. Eating food, drinking a potion or coating a weapon in poison is
        // sent as consume_item; the same item within the policy's consume window counts once.
        static void onPlayerEquipped(RE::FormID argItemId);

        // The player picked argProduce from a plant, a mushroom or a hive; the same produce within the policy's
        // harvest window counts once.
        static void onHarvested(RE::TESBoundObject* argProduce);

        // True when the policy of the session being played lets argEvent be sent.
        static bool allows(Event argEvent);

    private:
        // The policy of the session being played, or the defaults while this load's answer has not come.
        static const Policy& currentPolicy();

        // The policy in a GET answer, or nothing when argResponse is not a 200 {"type":"context.detail_events"}
        // object with a boolean enabled, an events object and the three numbers in their ranges. A missing or
        // non-boolean event switch stays on. Plain JSON only, so any thread may call it.
        static std::optional<Policy> parsePolicy(int argStatus, const nlohmann::json& argBody);

        // Sends the items made at the station the player is leaving as one craft_items action, then forgets them.
        static void flushCrafted();

        // Where the policy is read.
        static constexpr const char* POLICY_PATH = "/api/v1/context/detail-events";

        // The session the policy was asked for and the policy it answered (defaults until then). Only the game
        // thread uses them; an answer of another session never changes them.
        static inline LoadSession policySession;
        static inline Policy      policy;

        // The player's spell list as last read, sorted, and the load it was read in. Only the game thread uses them.
        static inline std::vector<RE::FormID> knownSpells;
        static inline std::uint64_t           knownSpellsEpoch = 0;

        // The crafting station the player is at, and what was made there in this load, by name with a count.
        // Only the game thread uses them.
        static inline std::string                              craftStation;
        static inline std::vector<std::pair<std::string, int>> craftedItems;
        static inline std::uint64_t                            craftedEpoch = 0;
    };
}
