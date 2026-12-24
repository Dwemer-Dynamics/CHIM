// Reads the game's follower system and resumes an already recruited NPC's own follow package.
// The exact recruitment checks verify the winning DialogueFollower quest and its stock alias.
// Frameworks and quest companions can still provide their own movement through standingOf.

#pragma once

#include <cstdint>

namespace chim {
    // Reads and drives the vanilla follower system. Game thread only.
    class PlayerFollowers {
    public:
        // Where an NPC stands with the follower system.
        enum class Standing : std::uint8_t {
            // Neither an active companion nor listed in the potential follower faction.
            NONE,
            // In PotentialFollowerFaction, but not following the player now.
            POTENTIAL,
            // Follows the player now, as isFollower() decides.
            ACTIVE,
        };

        // CHIM's one definition of a follower: a player teammate (the flag vanilla, quest companions
        // such as Serana and follower frameworks set) or in CurrentFollowerFaction with a rank of 0 or
        // more. Summoned creatures, reanimated thralls and other commanded actors carry the teammate
        // flag too and are never followers, nor is the player. Readable while argActor is unloaded.
        static bool isFollower(RE::Actor& argActor);

        // Where argActor stands with the follower system now: ACTIVE exactly when isFollower().
        static Standing standingOf(RE::Actor& argActor);

        // Clears WaitingForPlayer on an active follower told to wait by its follower system, so its
        // own follow package runs again (what DialogueFollowerScript.FollowerFollow() does). Returns
        // true when the value was set and changed.
        static bool resumeFollowing(RE::Actor& argActor);

        // The exact stock Follower alias holds this teammate, the faction is active, and the count is one.
        static bool isExactStockMember(RE::Actor& argActor);

        // The stock quest is running, its binding is available, and its count and alias handle are empty.
        // An unresolved nonempty handle is still occupied. The Papyrus caller already holds the script binding.
        static bool exactStockSlotVacant(bool argCheckScript = true);

    private:
        // Skyrim.esm records of the vanilla follower system. Lookup returns the winning override
        // (Update.esm still uses quest 000750BA, alias 0 named Follower, and this global).
        static constexpr RE::FormID DIALOGUE_FOLLOWER_QUEST = 0x000750BA;
        // GLOB PlayerFollowerCount. 000BCCAE is the perk ShieldWall and is not this global.
        static constexpr RE::FormID PLAYER_FOLLOWER_COUNT = 0x000BCC98;
        static constexpr RE::FormID POTENTIAL_FOLLOWER_FACTION = 0x0005C84D;
        static constexpr RE::FormID CURRENT_FOLLOWER_FACTION = 0x0005C84E;
        // Alias id bound by DialogueFollowerScript.pFollowerAlias. Alias 1 is Animal.
        static constexpr std::uint32_t STOCK_FOLLOWER_ALIAS = 0;
        // The script DialogueFollower carries, also when a follower framework replaces it.
        static constexpr auto FOLLOWER_SCRIPT = "DialogueFollowerScript";

        // The stock Follower ref alias, or nullptr when the quest or alias is not that record.
        // Does not create a reference or change the quest.
        static RE::BGSRefAlias* stockFollowerAlias();
    };
}
