// The plain-data half of quest milestone reporting: the server's watch list (GET /api/v1/quests/watch),
// the filter and per-load dedupe the TESQuestStageEvent sink runs through, the live batch timing, the
// load snapshot difference and the POST /api/v1/quests/progress bodies. It also holds the watched Civil War
// holds: which side holds each one is compared with what the server knows, and a change is reported once. Each listed
// hold's sitting Jarl and the player's bounty there are compared the same way, and a watched house the player came to
// own is reported once. It holds no game pointers and
// takes no lock, so it can be checked outside the game; QuestMilestones owns the one instance, guards
// it with its mutex and does every game read.

#pragma once

#include <nlohmann/json.hpp>

#include <cstddef>
#include <cstdint>
#include <deque>
#include <functional>
#include <optional>
#include <span>
#include <string>
#include <unordered_map>
#include <unordered_set>
#include <vector>

namespace chim {
    class QuestMilestoneWatch {
    public:
        // The server's limits for one POST: live batches, snapshot items and body bytes.
        static constexpr std::size_t LIVE_BATCH_ITEMS = 16;
        static constexpr std::size_t SNAPSHOT_ITEMS = 512;
        static constexpr std::size_t MAX_BODY_BYTES = 64 * 1024;
        // A watch larger than this is refused: the snapshot checks every watched stage and actor on the
        // game thread, so the list must stay bounded (the server sends about 170 stages). Actors are one
        // GetDeadCount each; the server watches the death of every NPC with an Oghma article (about 1,300
        // in the base game) only when the watch request offers this limit as actor_limit.
        static constexpr std::size_t MAX_WATCHED_STAGES = 512;
        static constexpr std::size_t MAX_WATCHED_ACTORS = 4096;
        // Civil War holds (nine in Skyrim) and the quests whose stages make the game check them again.
        static constexpr std::size_t MAX_WATCHED_HOLDS = 64;
        static constexpr std::size_t MAX_HOLD_PROBES = 16;
        // A hold's side as the game's CWOwner keyword data holds it, and as the milestone's stage carries it.
        static constexpr std::uint16_t HOLD_IMPERIAL = 1;
        static constexpr std::uint16_t HOLD_SONS = 2;
        // Placed actors that can be one hold's Jarl (vanilla has two or three).
        static constexpr std::size_t MAX_JARL_CANDIDATES = 8;
        // Player houses a rule names (vanilla has eleven, Hearthfire included) and holds whose bounty is watched.
        static constexpr std::size_t MAX_WATCHED_HOUSES = 64;
        static constexpr std::int64_t MAX_BOUNTY = 2147483647;
        static constexpr std::size_t MAX_KNOWN = 4096;
        static constexpr std::size_t MAX_ALIASES = 16;
        static constexpr std::size_t MAX_NAME_BYTES = 128;
        // Live items waiting for their batch; more are dropped and the next load's snapshot repairs them.
        static constexpr std::size_t MAX_QUEUED_ITEMS = 256;

        // A form as the server names it: the plugin that first defines it and its local FormID.
        struct FormKey {
            std::string   plugin;
            std::uint32_t localId = 0;

            // Lower-case plugin and six hex digits, so two spellings of one plugin compare equal.
            std::string key() const;
            // The local FormID as the server writes it: six upper-case hex digits.
            std::string formId() const;
        };

        struct WatchedQuest {
            FormKey                  form;
            std::string              editorId;
            std::vector<std::uint16_t> stages;
            std::vector<std::string> aliases;
        };

        struct KnownStage {
            FormKey       quest;
            std::uint16_t stage = 0;
        };

        // A watched hold location: the side holding it when the war began and the sides a rule names.
        struct WatchedHold {
            FormKey                    form;
            std::string                editorId;
            std::uint16_t              initial = 0;
            std::vector<std::uint16_t> owners;
        };

        // A side the server already holds a record of for a hold.
        struct KnownHold {
            FormKey       hold;
            std::uint16_t owner = 0;
        };

        // The side a watched hold is held by now, as read from the game; 0 when the war has not set it.
        struct HoldReading {
            std::size_t   index = 0;
            std::uint16_t owner = 0;
        };

        // A hold whose sitting Jarl the game reports: the placed actors that can be its Jarl, in the server's order.
        struct WatchedJarlHold {
            FormKey              hold;
            std::string          editorId;
            std::vector<FormKey> candidates;
        };

        // The Jarl the server already holds for a hold; empty when none sits.
        struct KnownJarl {
            FormKey                hold;
            std::optional<FormKey> jarl;
        };

        // The candidates of one watched Jarl hold as loaded references (0 where not loaded), for the faction reads;
        // index is the hold's position in the watch.
        struct JarlProbe {
            std::size_t                index = 0;
            std::vector<std::uint32_t> candidates;
        };

        // The Jarl read for a watched hold: the sitting candidate's position, or none when no candidate sits.
        struct JarlReading {
            std::size_t                index = 0;
            std::optional<std::size_t> candidate;
        };

        // A house a rule names: its interior cell and editor ID.
        struct WatchedHouse {
            FormKey     cell;
            std::string editorId;
        };

        // A hold whose bounty is watched: the hold location and the crime faction that holds the player's bounty there.
        struct WatchedBounty {
            FormKey     hold;
            std::string editorId;
            FormKey     faction;
        };

        // The bounty the server already holds for a hold.
        struct KnownBounty {
            FormKey       hold;
            std::int64_t  bounty = 0;
        };

        // The bounty read for a watched bounty hold, by its position in the watch.
        struct BountyReading {
            std::size_t  index = 0;
            std::int64_t bounty = 0;
        };

        // One checked 200 answer of the watch read.
        struct Watch {
            std::string               version;
            bool                      enabled = false;
            std::vector<WatchedQuest> quests;
            std::vector<FormKey>      actors;
            std::vector<KnownStage>   knownStages;
            std::vector<FormKey>      knownDeaths;
            std::vector<WatchedHold>  holds;
            std::vector<FormKey>      holdProbes;
            std::vector<KnownHold>    knownHolds;
            // The faction a sitting Jarl is in, the holds whose Jarl is watched, and the server's newest Jarl of each.
            std::optional<FormKey>       jarlFaction;
            std::vector<WatchedJarlHold> jarlHolds;
            std::vector<KnownJarl>       knownJarls;
            // Watched houses and the ones the server already holds as owned; bounty holds and their newest bounty.
            std::vector<WatchedHouse>    houses;
            std::vector<FormKey>         knownHouses;
            std::vector<WatchedBounty>   bounties;
            std::vector<KnownBounty>     knownBounties;
        };

        // A reference or location an alias held, with the name the player sees.
        struct AliasFill {
            std::string alias;
            FormKey     form;
            std::string name;
        };

        enum class Kind { QuestStage, ActorDeath, HoldOwner, HoldJarl, HouseOwned, HoldBounty };

        // One reported milestone. runtimeId is the loaded quest, actor base or hold location, for the game
        // reads made just before sending; logEntry and fills are those reads. A hold's stage is its side. A
        // Jarl item names its hold and the sitting Jarl (none when empty); a house item its cell; a bounty item its hold
        // and the bounty.
        struct Item {
            Kind                     kind = Kind::QuestStage;
            FormKey                  form;
            std::string              editorId;
            std::uint16_t            stage = 0;
            std::uint32_t            runtimeId = 0;
            std::vector<std::string> aliasNames;
            std::optional<int>       logEntry;
            std::vector<AliasFill>   aliases;
            std::optional<FormKey>   jarl;
            std::int64_t             bounty = 0;

            // Identity of the milestone, for the known and sent sets.
            std::string key() const;
        };

        // The fields every progress body shares.
        struct Header {
            std::string  playthroughId;
            std::string  sessionId;
            std::string  watchVersion;
            std::int64_t gamets = 0;
            std::int64_t gametm = 0;
        };

        // What to do with a live item just queued; Dropped when the queue was full.
        enum class Flush { Wait, StartTimer, Now, Dropped };

        // A live batch taken from the queue; rearm says the remaining items need a new timer.
        struct Batch {
            std::vector<Item> items;
            bool              rearm = false;
        };

        // A snapshot difference against the known set.
        struct Diff {
            std::vector<Item> add;
            std::vector<Item> remove;
        };

        // What a progress answer asks the client to do.
        enum class Reply { Accepted, Drop, RereadAndResend, RetryLater, Failed };

        // What a watched form must be in the game.
        enum class FormKind { Quest, Actor, Location, Faction, Reference, Cell };

        // The loaded form behind a watched key, or 0 when its plugin is not loaded or the form is of
        // the wrong type. The game side may also correct the key's plugin spelling and the quest's
        // editor ID to the loaded record's.
        using Resolver = std::function<std::uint32_t(FormKey& argForm, std::string* argEditorId, FormKind argKind)>;

        // The wire name of a hold side ("imperial", "sons"), or empty for any other value.
        static std::string ownerName(std::uint16_t argOwner);

        // The side a wire name stands for, or 0.
        static std::uint16_t ownerOf(const std::string& argName);

        // Reads a 200 watch body. Empty when anything is malformed or over the limits. A disabled
        // watch keeps its version but holds no lists.
        static std::optional<Watch> parseWatch(const nlohmann::json& argBody);

        // Reads a {"plugin","form_id"} object; empty when either field is unusable.
        static std::optional<FormKey> parseForm(const nlohmann::json& argForm);

        // The JSON of one add or remove item. Remove items carry only the milestone's identity.
        static nlohmann::json itemJson(const Item& argItem, bool argRemove);

        // The body of one live POST: 1 to LIVE_BATCH_ITEMS adds and no remove list.
        static nlohmann::json liveBody(const Header& argHeader, const std::vector<Item>& argAdd);

        // The snapshot bodies for argAdd and argRemove, packed in order so no body holds more than
        // SNAPSHOT_ITEMS items or MAX_BODY_BYTES bytes. No body at all when both are empty.
        static std::vector<nlohmann::json> snapshotBodies(const Header& argHeader, const std::vector<Item>& argAdd, const std::vector<Item>& argRemove);

        // Reads a progress answer: 200 accepted, 409 inactive_* dropped, 409 watch_stale re-read,
        // 503 retried later; anything else failed and dropped.
        static Reply classify(int argStatus, const nlohmann::json& argBody);

        // Replaces the watch and its known set; this load's sent set and queue stay. Forms argResolve
        // cannot find are left out of the lookups, since they cannot be reported in this game.
        void install(Watch argWatch, const Resolver& argResolve);

        // A new load: no watch, nothing known or sent, nothing queued, no timer.
        void clear();

        // True after a read of an enabled watch.
        bool enabled() const;

        // The installed watch version, empty before the first read.
        const std::string& version() const;

        // The O(1) filter of the stage event sink: an item when the stage is watched, not known and not
        // yet sent in this load, which then counts as sent.
        std::optional<Item> acceptStage(std::uint32_t argQuestId, std::uint16_t argStage);

        // The same for a death: argBaseIds are the dead actor's base forms; the first watched one counts.
        std::optional<Item> acceptDeath(std::span<const std::uint32_t> argBaseIds);

        // True when a stage of this loaded quest should make the game check the watched holds again.
        bool isHoldProbe(std::uint32_t argQuestId) const;

        // One item per watched hold in watch order, with its location's runtime ID in Item::runtimeId (0 when
        // not loaded), for the owner reads; HoldReading::index is the position in this list.
        std::vector<Item> watchedHolds() const;

        // The hold changes among argReadings: a side a rule names that differs from the hold's current
        // owner (this load's last report, else the server's newest change), and is not the starting side
        // of a hold no change was ever recorded for. Each becomes the hold's current owner, so a hold that
        // changes hands again is reported again. Holds another side took come before ones taken back.
        // argSnapshot compares with the server's owner only (a snapshot recomputed after watch_stale sends
        // this load's changes again).
        std::vector<Item> acceptHolds(const std::vector<HoldReading>& argReadings, bool argSnapshot);

        // The loaded faction a sitting Jarl is in, or 0 when none is watched or it is not loaded.
        std::uint32_t jarlFactionId() const;

        // One probe per watched Jarl hold, in watch order, with its candidates' loaded references.
        std::vector<JarlProbe> jarlProbes() const;

        // The Jarl changes among argReadings: a sitting Jarl (or none) that differs from the hold's current one (this
        // load's last report, else the server's newest). A hold the server has no Jarl for yet is always reported, so
        // the first load fills every hold. argSnapshot compares with the server's Jarl only, as in acceptHolds.
        std::vector<Item> acceptJarls(const std::vector<JarlReading>& argReadings, bool argSnapshot);

        // The loaded interior cell of each watched house, in watch order (0 where not loaded).
        std::vector<std::uint32_t> houseCells() const;

        // The house items for the watched houses at argOwned (positions in houseCells()) the server does not hold as
        // owned and this load has not reported.
        std::vector<Item> acceptHouses(const std::vector<std::size_t>& argOwned);

        // The loaded crime faction of each watched bounty hold, in watch order (0 where not loaded).
        std::vector<std::uint32_t> bountyFactions() const;

        // The bounty changes among argReadings: a bounty that differs from the hold's current one (this load's last
        // report, else the server's newest; 0 when neither). argSnapshot compares with the server's only.
        std::vector<Item> acceptBounties(const std::vector<BountyReading>& argReadings, bool argSnapshot);

        // Queues a live item and says whether to wait, start the 2 s timer or send a full batch now.
        Flush enqueue(Item argItem);

        // Takes up to LIVE_BATCH_ITEMS queued items. argFromTimer says the timer ended.
        Batch takeBatch(bool argFromTimer);

        // Every loaded watched stage and actor, for the snapshot's done checks.
        std::vector<Item> watchedItems() const;

        // done − known as add, known − done as remove. Remove items use the watch's editor IDs where
        // the quest is watched; others are left for the game side to fill.
        Diff diff(const std::vector<Item>& argDone) const;

        // Adds argItems to the known set, so the live filter skips them.
        void markKnown(const std::vector<Item>& argItems);

        // The items of argItems that are still watched and not known, after a re-read.
        std::vector<Item> stillWanted(const std::vector<Item>& argItems) const;

    private:
        // Reads the optional jarls and known.hold_jarls fields into argWatch; false when any is malformed.
        static bool parseWorld(const nlohmann::json& argBody, const nlohmann::json& argKnown, Watch& argWatch);

        // Reads the optional houses, bounties, known.houses_owned and known.hold_bounties fields; false when malformed.
        static bool parsePlayer(const nlohmann::json& argBody, const nlohmann::json& argKnown, Watch& argWatch);

        // Packs a loaded quest ID and a stage into one hash key.
        static std::uint64_t stageKey(std::uint32_t argQuestId, std::uint16_t argStage);

        // The item of a watched quest's stage, with the alias names that watch entry asks for.
        Item stageItem(std::size_t argQuestIndex, std::uint16_t argStage) const;

        // The item of a watched hold held by argOwner.
        Item holdItem(std::size_t argHoldIndex, std::uint16_t argOwner) const;

        // The item of a watched Jarl hold with argCandidate sitting, or none.
        Item jarlItem(std::size_t argHoldIndex, std::optional<std::size_t> argCandidate) const;

        Watch watch;
        // The loaded form of each watched quest and actor, by list index; 0 when not loaded.
        std::vector<std::uint32_t> questRuntimeIds;
        std::vector<std::uint32_t> actorRuntimeIds;
        // Loaded quest and stage → index of the watched quest; loaded actor base → index of the actor.
        std::unordered_map<std::uint64_t, std::size_t> stagesByRuntime;
        std::unordered_map<std::uint32_t, std::size_t> actorsByRuntime;
        // The loaded form of each watched hold, and the loaded hold probe quests.
        std::vector<std::uint32_t>      holdRuntimeIds;
        std::unordered_set<std::uint32_t> probeRuntimeIds;
        // Item::key() of every watched milestone, loaded or not, for stillWanted.
        std::unordered_set<std::string> watchedKeys;
        // The known milestones in the server's order, then the ones marked here, and their keys.
        std::vector<Item>               knownItems;
        std::unordered_set<std::string> known;
        std::unordered_set<std::string> sent;
        // Each watched hold's side by FormKey::key(): after the server's newest recorded change, and after
        // this load's last report. A side the hold already has is not news.
        std::unordered_map<std::string, std::uint16_t> knownHoldOwners;
        std::unordered_map<std::string, std::uint16_t> sentHoldOwners;
        // The loaded Jarl faction, each Jarl hold's loaded candidates by watch position, and each hold's Jarl by
        // FormKey::key() ("none" when none sits) after the server's newest record and after this load's last report.
        std::uint32_t                                jarlFactionRuntimeId = 0;
        std::vector<std::vector<std::uint32_t>>      jarlRuntimeIds;
        std::unordered_map<std::string, std::string> knownJarls;
        std::unordered_map<std::string, std::string> sentJarls;
        // Each watched house's and bounty faction's loaded form by watch position; owned house cells by key; each bounty
        // hold's bounty by key after the server's newest record and after this load's last report.
        std::vector<std::uint32_t>                    houseRuntimeIds;
        std::vector<std::uint32_t>                    bountyRuntimeIds;
        std::unordered_set<std::string>               knownHouses;
        std::unordered_map<std::string, std::int64_t> knownBounties;
        std::unordered_map<std::string, std::int64_t> sentBounties;
        std::deque<Item>                queue;
        bool                            timerArmed = false;
    };
}
