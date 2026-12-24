// One order slot: the companion order records of one NPC's order and the only code that changes
// them. CompanionOrders keeps one OrderQuest per slot, so several NPCs can hold orders at once; each
// slot has its own quest, mode global and packages and never reads or writes another slot's. It
// fills and clears the quest's two aliases, sets the order mode global and creates and deletes the Wait marker and the
// ground seat. Alias 1 holds the Wait marker, the furniture a Sit order uses, the ground seat
// CHIM placed when no furniture could be used, the bed a Go To Sleep order binds, the anchor used by
// the no-local-bed sleep fallback, or the actor a targeted follow is tracking. The first slot's records come from exactly one
// set: CHIM_CompanionOrders.esp while that earlier plugin is loaded (saves made with it keep
// working), otherwise the first slot of CHIM.esp; the other slots exist only in CHIM.esp. A set built before the Sit package existed still
// serves Follow and Wait. A set without the follow-actor package still serves those orders and Sit.
// Sleep packages stay out until their published local FormIDs and template specs qualify; Follow, Wait
// and Sit do not depend on them. Every method except qualify() and disableMode() runs on the canonical
// player update, from CompanionOrders. Nothing here touches another quest, alias, package, faction
// or an actor's base record, or the record set that was not selected. It keeps a ledger of what it
// wrote in the current world, and clears or deletes only that.

#pragma once

#include <array>
#include <cstddef>
#include <cstdint>

namespace chim {
    // Owns CHIM_OrderQuest and its two aliases: "OrderedActor" (alias 0) and "WaitPoint" (alias 1, the
    // order's point: a Wait marker or a seat).
    class OrderQuest {
    public:
        // One complete set of order records: the plugin that holds them and their local FormIDs. The
        // Sit package came after the first four, and the follow-actor package came after Background
        // Life, so a plugin built before either one simply lacks that record. None of the earlier IDs move.
        struct RecordSet {
            const char* pluginName;
            RE::FormID modeId;
            RE::FormID followId;
            RE::FormID waitId;
            RE::FormID questId;
            RE::FormID sitId;
            // 0 when the set has no follow-actor package. CHIM.esp puts these after 0x86A.
            RE::FormID followActorId;
            // Local FormIDs of the optional exact-bed and nearby sleep packages. Legacy uses zero.
            RE::FormID sleepExactId = 0;
            RE::FormID sleepFallbackId = 0;
        };

        // The earlier separate plugin. Used whenever it is loaded, so existing saves keep their records.
        // 0x805 is the follow-actor package; an older copy of this plugin stops at 0x804.
        static constexpr RecordSet LEGACY_RECORDS{"CHIM_CompanionOrders.esp", 0x800, 0x801, 0x802, 0x803, 0x804, 0x805};

        // How many NPCs may hold an order at once: the order slots of CHIM.esp.
        static constexpr std::size_t SLOTS = 20;

        // How many NPCs one collective order may name. The server bounds its group orders to the same number.
        static constexpr std::size_t GROUP_LIMIT = 5;

        // The order slots built into CHIM.esp, next to its MCM quest (0x800) and voice type (0x801):
        // the first at 0x802, each further one five IDs later, in the same record order. The follow-actor
        // package of each slot is 0x86B onwards, after the Background Life block, so 0x802 to 0x86A stay.
        // Slots 6 to 20 follow the character presets, eight IDs each from 0xB80.
        static constexpr std::array<RecordSet, SLOTS> CONSOLIDATED_SLOTS{{
            {"CHIM.esp", 0x802, 0x803, 0x804, 0x805, 0x806, 0x86B, 0x870, 0x871},
            {"CHIM.esp", 0x807, 0x808, 0x809, 0x80A, 0x80B, 0x86C, 0x872, 0x873},
            {"CHIM.esp", 0x80C, 0x80D, 0x80E, 0x80F, 0x810, 0x86D, 0x874, 0x875},
            {"CHIM.esp", 0x811, 0x812, 0x813, 0x814, 0x815, 0x86E, 0x876, 0x877},
            {"CHIM.esp", 0x816, 0x817, 0x818, 0x819, 0x81A, 0x86F, 0x878, 0x879},
            {"CHIM.esp", 0xB80, 0xB81, 0xB82, 0xB83, 0xB84, 0xB85, 0xB86, 0xB87},
            {"CHIM.esp", 0xB88, 0xB89, 0xB8A, 0xB8B, 0xB8C, 0xB8D, 0xB8E, 0xB8F},
            {"CHIM.esp", 0xB90, 0xB91, 0xB92, 0xB93, 0xB94, 0xB95, 0xB96, 0xB97},
            {"CHIM.esp", 0xB98, 0xB99, 0xB9A, 0xB9B, 0xB9C, 0xB9D, 0xB9E, 0xB9F},
            {"CHIM.esp", 0xBA0, 0xBA1, 0xBA2, 0xBA3, 0xBA4, 0xBA5, 0xBA6, 0xBA7},
            {"CHIM.esp", 0xBA8, 0xBA9, 0xBAA, 0xBAB, 0xBAC, 0xBAD, 0xBAE, 0xBAF},
            {"CHIM.esp", 0xBB0, 0xBB1, 0xBB2, 0xBB3, 0xBB4, 0xBB5, 0xBB6, 0xBB7},
            {"CHIM.esp", 0xBB8, 0xBB9, 0xBBA, 0xBBB, 0xBBC, 0xBBD, 0xBBE, 0xBBF},
            {"CHIM.esp", 0xBC0, 0xBC1, 0xBC2, 0xBC3, 0xBC4, 0xBC5, 0xBC6, 0xBC7},
            {"CHIM.esp", 0xBC8, 0xBC9, 0xBCA, 0xBCB, 0xBCC, 0xBCD, 0xBCE, 0xBCF},
            {"CHIM.esp", 0xBD0, 0xBD1, 0xBD2, 0xBD3, 0xBD4, 0xBD5, 0xBD6, 0xBD7},
            {"CHIM.esp", 0xBD8, 0xBD9, 0xBDA, 0xBDB, 0xBDC, 0xBDD, 0xBDE, 0xBDF},
            {"CHIM.esp", 0xBE0, 0xBE1, 0xBE2, 0xBE3, 0xBE4, 0xBE5, 0xBE6, 0xBE7},
            {"CHIM.esp", 0xBE8, 0xBE9, 0xBEA, 0xBEB, 0xBEC, 0xBED, 0xBEE, 0xBEF},
            {"CHIM.esp", 0xBF0, 0xBF1, 0xBF2, 0xBF3, 0xBF4, 0xBF5, 0xBF6, 0xBF7},
        }};

        // The record set of slot argIndex (0 for the first): the legacy plugin's for the first slot while
        // argLegacy, CHIM.esp's otherwise.
        static const RecordSet& slotRecords(std::size_t argIndex, bool argLegacy) {
            return argIndex == 0 && argLegacy ? LEGACY_RECORDS : CONSOLIDATED_SLOTS[argIndex];
        }

        // The value of CHIM_OrderMode, which selects the alias package that may run.
        // FOLLOW_ACTOR follows the actor in alias 1. FOLLOW still follows the player.
        // SLEEP binds alias 1 to one bed. SLEEP_FALLBACK is the no-local-bed package and is not a Wait.
        enum class Mode : std::uint8_t { NONE = 0, FOLLOW = 1, WAIT = 2, SIT = 3, FOLLOW_ACTOR = 4, SLEEP = 5, SLEEP_FALLBACK = 6 };

        // How fast this slot's own follow packages move the actor (set_pace). DEFAULT is the package as generated,
        // with no preferred speed. Only this slot's Follow and Follow Actor packages change: each slot has its own
        // copies, so no other NPC's order and no shared or vanilla package is touched. Aliases are never changed.
        enum class Pace : std::uint8_t { DEFAULT = 0, WALK = 1, JOG = 2, RUN = 3 };

        // The outcome of one cleanup step: everything owned is gone, it must wait for the actor or
        // marker to be loaded, or the owned state is no longer what CHIM wrote and is left alone.
        enum class Release : std::uint8_t { DONE, PENDING, FAILED };

        // kDataLoaded, once per slot: argRecords is the slot's record set (see slotRecords()), argSlot its
        // number for the log (1 for the first). Checks the exact shape of the slot's records, the runtime version and the
        // bytes of the two native alias helpers. The slot stays unavailable when any check fails; a
        // first slot that fails is never replaced by the other set. An extra slot whose records are
        // missing (a CHIM.esp built before the slots existed) is only logged. A set with no record at the Sit
        // ID qualifies for Follow and Wait only; any other record there fails the whole set. The
        // quest's priority is read, never changed: below 100 the set still qualifies, but without
        // the player teammate exception, and every player teammate is refused (see admitsTeammate()).
        bool qualify(const RecordSet& argRecords, std::uint32_t argSlot);

        // True once qualify() passed.
        bool isQualified() const { return fill != nullptr; }

        // True when argActor is a player teammate and the selected quest's priority is at least 100,
        // so CHIM's alias packages are evaluated before the follower quests'. Only then may a
        // teammate's other quest aliases be taken as its follower framework's. A set generated
        // before the priority change (priority 10) refuses every player teammate, with or without
        // another quest's alias.
        bool admitsTeammate(RE::Actor& argActor) const { return teammatePriority && argActor.IsPlayerTeammate(); }

        // True when the selected quest's priority is at least 100, so another quest's aliases on an
        // actor are allowed: CHIM's entry is put first in the actor's alias list on every package
        // change (QuestAliasHelpers::putFirst), which is the order the engine reads. A home mod's
        // alias (My Home Is Your Home) then no longer refuses an order. Below 100 they always refuse.
        bool admitsForeign() const { return teammatePriority; }

        // True once qualify() passed with the Sit package, so sit() and sitOnGround() can work. Set
        // once at kDataLoaded and only read afterwards.
        bool hasSit() const { return isQualified() && sitPackage != nullptr; }

        // True once qualify() passed with the follow-actor package. An older plugin leaves this false
        // and Follow, Wait, Sit and Release keep working.
        bool hasFollowActor() const { return isQualified() && followActorPackage != nullptr; }

        // True once qualify() passed with the exact-bed sleep package. Follow, Wait and Sit stay available
        // when this is false. Set once at kDataLoaded and only read afterwards.
        bool hasExactSleep() const { return isQualified() && sleepPackage != nullptr; }

        // True when the exact-bed package and the no-local-bed fallback package both qualified.
        bool hasSleepFallback() const { return hasExactSleep() && sleepFallbackPackage != nullptr; }

        // The qualified exact-bed package, or nullptr. CompanionOrders compares the actor's current package to it.
        const RE::TESPackage* exactSleepPackage() const { return sleepPackage; }

        // The qualified no-local-bed package, or nullptr. A plain Wait package is never returned here.
        const RE::TESPackage* fallbackSleepPackage() const { return sleepFallbackPackage; }

        // The pace this slot's follow packages use now.
        Pace pace() const { return currentPace; }

        // Game thread: sets the preferred speed of this slot's own Follow and Follow Actor packages, then asks
        // argActor's AI to choose its package again. False when the slot is not qualified.
        bool setPace(RE::Actor& argActor, Pace argPace);

        // Game thread: puts this slot's follow packages back to the generated speed. Every release, a new order and
        // a world change call it, so a pace never outlives the order it was set for.
        void resetPace();

        // Game thread: turns the order mode off, so neither owned package can run. Writes only CHIM's
        // own global and works without qualification, which a saved order on another runtime needs.
        void disableMode();

        // Starts the quest once per world; true while it runs and its aliases can be used.
        bool ensureRunning();

        // A load or new game replaced the world: the ledger named objects of the old world and is
        // dropped. The next release() instead scrubs the saved fill of the actor alias, and only
        // clears (never deletes) a saved Wait marker, whose creation CHIM cannot prove.
        void onWorldReplaced();

        // True when no owned state is left: both aliases empty, nothing in the ledger.
        bool isClean() const;

        // Right after onWorldReplaced(), for an order the loaded save's co-save says this slot held: when
        // the saved aliases still hold exactly that order (argActor in alias 0 with CHIM's exact entry,
        // and alias 1 holding argPointId, or nothing for Follow), takes them into the ledger as if this
        // world had written them, ends the scrub and sets argMode, so the NPC keeps doing what it did when
        // the game was saved. argCreatedPoint: CHIM placed that point (Wait marker, ground seat, sleep
        // anchor) and deletes it on release. False, with nothing changed, otherwise; the scrub then
        // cleans the slot up as usual.
        bool adopt(RE::Actor& argActor, Mode argMode, RE::FormID argPointId, bool argCreatedPoint);

        // The FormID of the point CHIM placed for the current order (Wait marker, ground seat, sleep
        // anchor), or 0 when alias 1 holds nothing CHIM created.
        RE::FormID createdPointId() const { return createdMarker ? createdMarker.formId : 0; }

        // True when argActor may take a new order now: loaded, enabled, alive, in no combat or scene,
        // not commanded, with an AI process, in no other quest's alias (unless admitsForeign(): under a
        // priority-100 quest CHIM's entry is put first, so a follower framework's or a home mod's alias is allowed) and
        // running no CHIM package. Under a lower-priority quest no player teammate is eligible.
        // With argOwned, the actor must instead be the ledger's actor holding exactly CHIM's alias,
        // and the same teammate and other-alias refusals apply.
        bool isEligible(RE::Actor& argActor, bool argOwned) const;

        // Why isEligible() refuses argActor, as a short log word, or nullptr when it is eligible.
        const char* ineligibility(RE::Actor& argActor, bool argOwned) const;

        // True while argActor is the ledger's actor and still holds CHIM's exact alias entry, other
        // quests' entries allowed.
        bool holdsOrder(RE::Actor& argActor) const;

        // True when argActor is in this slot's actor alias or runs one of this slot's packages, so
        // another slot must not take it.
        bool touches(RE::Actor& argActor) const { return isQualified() && (entries(argActor).own || runsOwnPackage(argActor)); }

        // The slot's number for the log (1 for the first), set by qualify().
        std::uint32_t slot() const { return slotNumber; }

        // True when argActor is also in an alias of another quest. With admitsForeign() (a
        // priority-100 quest) other quests' aliases do not count, since CHIM's entry is put first;
        // under a lower-priority quest they always count.
        bool isShared(RE::Actor& argActor) const { return isQualified() && !admitsForeign() && entries(argActor).foreign > 0; }

        // Game thread, during an order: puts CHIM's entry first again in argActor's alias list when a
        // load or another mod put it behind, and then re-evaluates the package. True when it moved.
        bool keepFirst(RE::Actor& argActor);

        // Fills alias 0 with argActor, checks the result and records it in the ledger. Needs a clean
        // quest and the mode off.
        bool bind(RE::Actor& argActor);

        // Sets the mode to follow. argActor was just bound.
        bool follow(RE::Actor& argActor);

        // Creates the Wait marker where argActor stands, records it, fills alias 1 and sets the mode to
        // wait. argActor was just bound.
        bool wait(RE::Actor& argActor);

        // Creates a marker BESIDE_DISTANCE from argObject on argActor's side (at argObject when argActor is nearer), fills
        // alias 1 with it and sets the exact Sleep mode, whose package starts with Travel to alias 1 and so walks argActor
        // there; the Wait package's HoldPosition never moves it (seen on the rig). Used by an NPC script's walk to an
        // object, whose target can stand where nobody can (a spit over a fire); the walk ends the order on arrival, before
        // the package's Sleep procedure. argActor was just bound. False without hasExactSleep().
        bool walkBeside(RE::Actor& argActor, RE::TESObjectREFR& argObject);

        // Fills alias 1 with argTarget, an actor CHIM did not create, and sets the mode to follow that
        // actor. argActor was just bound. The target is never disabled or deleted. False without
        // hasFollowActor(), or when the target is the player or argActor.
        bool followActor(RE::Actor& argActor, RE::Actor& argTarget);

        // Fills alias 1 with argSeat, furniture CHIM did not create, and sets the mode to sit. argActor
        // was just bound, or its earlier point was cleared with clearPoint(). False without hasSit().
        bool sit(RE::Actor& argActor, RE::TESObjectREFR& argSeat);

        // Places a ground seat (the stock cross-legged sit marker) where argActor stands, records it,
        // fills alias 1 and sets the mode to sit. Used when no furniture can be reached. False without
        // hasSit().
        bool sitOnGround(RE::Actor& argActor);

        // True when the Sit package and the stock ground seat were found, so sitOnGround() can work.
        bool hasGroundSeat() const { return hasSit() && groundSeatBase != nullptr; }

        // Fills alias 1 with argBed, furniture CHIM did not create, and sets the mode to exact sleep.
        // argActor was just bound. The bed is never disabled or deleted. False without hasExactSleep().
        bool sleepOnBed(RE::Actor& argActor, RE::TESObjectREFR& argBed);

        // Places an anchor where argActor stands, fills alias 1 with it and sets the no-local-bed mode.
        // This is not a Wait order. False without hasSleepFallback().
        bool sleepAtPlace(RE::Actor& argActor);

        // The reference alias 1 holds now: the Wait marker, the seat, or nothing.
        RE::ObjectRefHandle point() const { return binding(MARKER_ALIAS); }
        bool hasMode(Mode argMode) const { return mode && mode->value == static_cast<float>(argMode); }

        // Turns the mode off and empties alias 1, deleting the point only when CHIM created it. Alias 0
        // keeps the actor, so another point can follow (a new seat, the Wait fallback, or Follow again).
        Release clearPoint();

        // One step towards no owned state: mode off; alias 0 cleared only while it holds the ledger's
        // actor (or, in a scrub, an actor with CHIM's exact entry, or the Follow and Wait entry a save
        // made before the Sit package may hold); a loaded actor's three package slots free of CHIM
        // packages; alias 1 cleared; the recorded marker disabled and deleted. An actor or a point in an
        // unloaded cell does not hold the slot, as in BglDrive::clear().
        Release release();

        // Why the last release() answered PENDING or FAILED, as a short log word; empty after DONE.
        const char* releaseHold() const { return hold; }

        // The actor alias 0 or the ledger still names, or 0.
        RE::FormID heldActorId() const;

    private:
        using Fill = void (*)(RE::TESQuest*, std::uint32_t, RE::TESObjectREFR*);
        static constexpr std::uint32_t MARKER_ALIAS = 1;
        using Clear = void (*)(RE::TESQuest*, RE::BGSBaseAlias*);

        // A reference CHIM wrote in this world: its handle and the FormID it had then.
        struct Owned {
            RE::ObjectRefHandle handle;
            RE::FormID formId = 0;

            // True while the entry is recorded.
            explicit operator bool() const { return static_cast<bool>(handle); }
        };

        // What one actor's alias list holds: CHIM's entry and others. ownExact: CHIM's entry carries
        // exactly the selected set's packages (Follow, Wait, Sit and follow-actor when the set has them,
        // plus each qualified sleep package). ownEarlier: a shorter list a save may still hold, including
        // the list from before a sleep package was added. A set with no qualified sleep package keeps the
        // same exact and earlier lists as before sleep existed.
        struct AliasEntries {
            bool own = false;
            bool ownExact = false;
            bool ownEarlier = false;
            std::size_t foreign = 0;
        };

        // The reference alias argId holds, or an empty handle.
        RE::ObjectRefHandle binding(std::uint32_t argId) const;

        // CHIM's entry and the number of other quests' entries in argActor's alias list.
        AliasEntries entries(RE::Actor& argActor) const;

        // Logs argActor's alias entries and their packages, and the packages CHIM expects.
        void logEntries(RE::Actor& argActor) const;

        // True when argMarker holds alias 1 with no package, and no other alias.
        bool holdsMarkerAlias(RE::TESObjectREFR& argMarker) const;

        // True when alias 1 on argTarget has no package. Other quests' aliases on that actor may stay.
        bool holdsTargetAlias(RE::TESObjectREFR& argTarget) const;

        // Creates a reference of argBase at argAnchor in argNear's cell, facing as argNear faces, and records it as
        // CHIM's own point, so release() deletes it even when a later check fails. nullptr when it was not created as asked.
        RE::TESObjectREFR* placePoint(RE::TESObjectREFR& argNear, const RE::NiPoint3& argAnchor, RE::TESBoundObject* argBase, const char* argWhat);

        // Fills alias 1 with argPoint, checks the fill and turns argMode on for argActor.
        bool fillPoint(RE::Actor& argActor, RE::TESObjectREFR& argPoint, Mode argMode, const char* argWhat);

        // True when the selected, current or run-once package of argActor is one of CHIM's.
        bool runsOwnPackage(RE::Actor& argActor) const;

        // CHIM's actor alias (0) and marker alias (1) as the quest holds them now, or nullptr. They are read
        // each time instead of kept from qualify(): starting a quest that was stopped rebuilds its alias
        // objects, and a kept pointer then no longer matches the entry a fill makes.
        RE::BGSRefAlias* actorAlias() const;
        RE::BGSRefAlias* markerAlias() const;

        Fill fill = nullptr;
        Clear clear = nullptr;
        RE::TESQuest* quest = nullptr;
        // The pace set_pace last applied to this slot's follow packages.
        Pace currentPace = Pace::DEFAULT;
        // The preferred speeds qualify() read from the generated follow packages, restored by resetPace().
        RE::PACKAGE_DATA::PreferredSpeed followGeneratedSpeed = RE::PACKAGE_DATA::PreferredSpeed::kWalk;
        RE::PACKAGE_DATA::PreferredSpeed followActorGeneratedSpeed = RE::PACKAGE_DATA::PreferredSpeed::kWalk;
        RE::TESPackage* followPackage = nullptr;
        RE::TESPackage* waitPackage = nullptr;
        // nullptr when the selected set has no Sit package; Sit is then never offered or carried out.
        RE::TESPackage* sitPackage = nullptr;
        // nullptr when the selected set has no follow-actor package. Targeted follow of another actor
        // is then refused; Player following and waiting remain available.
        RE::TESPackage* followActorPackage = nullptr;
        // nullptr until the exact-bed sleep package is published and qualifies. Sleep is then not offered.
        RE::TESPackage* sleepPackage = nullptr;
        // nullptr when the set has no qualified no-local-bed package. Exact sleep can still be offered.
        RE::TESPackage* sleepFallbackPackage = nullptr;
        // Found by qualify() before the other checks, so disableMode() works on an unqualified runtime.
        RE::TESGlobal* mode = nullptr;
        RE::TESBoundObject* markerBase = nullptr;
        RE::TESBoundObject* groundSeatBase = nullptr;
        // Set once by qualify() from the selected quest's priority (at least 100), only read afterwards.
        bool teammatePriority = false;
        bool startRequested = false;
        std::uint32_t slotNumber = 0;

        // The ledger of the current world. Each entry stays until its removal was confirmed.
        Owned boundActor;
        Owned releasedActor;
        Owned createdMarker;
        RE::ObjectRefHandle followTarget;
        // Set by onWorldReplaced() until the saved aliases are empty.
        bool scrub = false;
        // See releaseHold(); always a string literal.
        const char* hold = "";
    };
}
