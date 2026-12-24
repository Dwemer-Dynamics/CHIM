// Watch list, filter, batching, snapshot difference and progress bodies. See QuestMilestoneWatch.h.

#include "features/quests/QuestMilestoneWatch.h"

#include <algorithm>
#include <cctype>
#include <charconv>
#include <format>
#include <iterator>
#include <string_view>
#include <utility>

namespace chim {
    namespace {
        // Text of a JSON string field, or empty; never throws.
        std::string text(const nlohmann::json& argObject, const char* argKey) {
            if (!argObject.is_object()) {
                return {};
            }
            const auto field = argObject.find(argKey);
            return field != argObject.end() && field->is_string() ? field->get<std::string>() : std::string();
        }

        // A list field that is an array, or null when it is missing; empty optional when it is anything else.
        std::optional<nlohmann::json> list(const nlohmann::json& argObject, const char* argKey) {
            const auto field = argObject.find(argKey);
            if (field == argObject.end() || field->is_null()) {
                return nlohmann::json::array();
            }
            if (!field->is_array()) {
                return std::nullopt;
            }
            return *field;
        }

        // A stage number the game can hold, or nothing.
        std::optional<std::uint16_t> stageOf(const nlohmann::json& argValue) {
            if (!argValue.is_number_integer()) {
                return std::nullopt;
            }
            const auto value = argValue.get<std::int64_t>();
            if (value < 0 || value > 65535) {
                return std::nullopt;
            }
            return static_cast<std::uint16_t>(value);
        }

        // The JSON of a form, with its editor ID when one is given.
        nlohmann::json formJson(const QuestMilestoneWatch::FormKey& argForm, const std::string* argEditorId = nullptr) {
            nlohmann::json form = {{"plugin", argForm.plugin}, {"form_id", argForm.formId()}};
            if (argEditorId) {
                form["editor_id"] = *argEditorId;
            }
            return form;
        }

        // Bytes of a body as ApiClient writes it: compact, with text that is not UTF-8 replaced.
        std::size_t dumpedSize(const nlohmann::json& argValue) {
            return argValue.dump(-1, ' ', false, nlohmann::json::error_handler_t::replace).size();
        }

        // The common fields of a progress body.
        nlohmann::json headerJson(const char* argType, const QuestMilestoneWatch::Header& argHeader) {
            return {{"type", argType}, {"version", 1}, {"playthrough_id", argHeader.playthroughId}, {"session_id", argHeader.sessionId},
                {"gamets", argHeader.gamets}, {"gametm", argHeader.gametm}, {"watch_version", argHeader.watchVersion}};
        }
    }

    std::string QuestMilestoneWatch::FormKey::key() const {
        // Skyrim matches plugin names without regard to case, so the key does too.
        std::string lowered = plugin;
        std::ranges::transform(lowered, lowered.begin(), [](unsigned char argChar) { return static_cast<char>(std::tolower(argChar)); });
        return lowered + ":" + formId();
    }

    std::string QuestMilestoneWatch::FormKey::formId() const {
        // The same spelling VanillaQuestDialogue sends: six upper-case hex digits.
        return std::format("{:06X}", localId);
    }

    std::string QuestMilestoneWatch::Item::key() const {
        // A stage is one milestone per quest and stage number, a death one per actor base.
        if (kind == Kind::ActorDeath) {
            return "a:" + form.key();
        }
        if (kind == Kind::HoldOwner) {
            return std::format("h:{}:{}", form.key(), stage);
        }
        // A hold's Jarl is one milestone per Jarl (or none).
        if (kind == Kind::HoldJarl) {
            return std::format("j:{}:{}", form.key(), jarl ? jarl->key() : std::string("none"));
        }
        // A house is owned once; a bounty is one milestone per hold and amount.
        if (kind == Kind::HouseOwned) {
            return "o:" + form.key();
        }
        if (kind == Kind::HoldBounty) {
            return std::format("b:{}:{}", form.key(), bounty);
        }
        return std::format("q:{}:{}", form.key(), stage);
    }

    std::string QuestMilestoneWatch::ownerName(std::uint16_t argOwner) {
        // The server's names for the game's two CWOwner values.
        if (argOwner == HOLD_IMPERIAL) {
            return "imperial";
        }
        if (argOwner == HOLD_SONS) {
            return "sons";
        }
        return {};
    }

    std::uint16_t QuestMilestoneWatch::ownerOf(const std::string& argName) {
        // The reverse of ownerName; any other text is no side.
        if (argName == "imperial") {
            return HOLD_IMPERIAL;
        }
        if (argName == "sons") {
            return HOLD_SONS;
        }
        return 0;
    }

    std::optional<QuestMilestoneWatch::FormKey> QuestMilestoneWatch::parseForm(const nlohmann::json& argForm) {
        // A plugin file name and a local FormID of 1 to 6 hex digits, not 0.
        const auto plugin = text(argForm, "plugin");
        const auto formId = text(argForm, "form_id");
        if (plugin.empty() || plugin.size() > 255 || formId.empty() || formId.size() > 6) {
            return std::nullopt;
        }
        std::uint32_t localId = 0;
        const auto    result = std::from_chars(formId.data(), formId.data() + formId.size(), localId, 16);
        if (result.ec != std::errc() || result.ptr != formId.data() + formId.size() || localId == 0) {
            return std::nullopt;
        }
        return FormKey{plugin, localId};
    }

    std::optional<QuestMilestoneWatch::Watch> QuestMilestoneWatch::parseWatch(const nlohmann::json& argBody) {
        // Every field is checked by type before it is read. One malformed entry refuses the whole watch
        // rather than reporting against half of it; the client then keeps an empty watch.
        if (!argBody.is_object()) {
            return std::nullopt;
        }
        Watch      watch;
        const auto enabled = argBody.find("enabled");
        watch.version = text(argBody, "version");
        if (watch.version.empty() || watch.version.size() > 64 || enabled == argBody.end() || !enabled->is_boolean()) {
            return std::nullopt;
        }
        watch.enabled = enabled->get<bool>();
        if (!watch.enabled) {
            return watch;
        }
        const auto quests = list(argBody, "quests");
        const auto actors = list(argBody, "actors");
        const auto knownField = argBody.find("known");
        const auto known = knownField != argBody.end() && knownField->is_object() ? *knownField : nlohmann::json::object();
        const auto knownStages = list(known, "quest_stages");
        const auto knownDeaths = list(known, "actor_deaths");
        const auto holds = list(argBody, "holds");
        const auto holdProbes = list(argBody, "hold_probes");
        const auto knownHolds = list(known, "hold_owners");
        if (!quests || !actors || !knownStages || !knownDeaths || !holds || !holdProbes || !knownHolds ||
            (knownField != argBody.end() && !knownField->is_null() && !knownField->is_object())) {
            return std::nullopt;
        }
        if (holds->size() > MAX_WATCHED_HOLDS || holdProbes->size() > MAX_HOLD_PROBES || knownHolds->size() > MAX_KNOWN) {
            return std::nullopt;
        }
        for (const auto& entry : *holds) {
            auto       form = parseForm(entry);
            const auto owners = entry.is_object() ? list(entry, "owners") : std::nullopt;
            WatchedHold hold{form ? std::move(*form) : FormKey{}, text(entry, "editor_id"), ownerOf(text(entry, "initial")), {}};
            if (!form || !owners || owners->size() > 2 || hold.editorId.empty() || hold.initial == 0) {
                return std::nullopt;
            }
            for (const auto& owner : *owners) {
                const auto side = owner.is_string() ? ownerOf(owner.get<std::string>()) : std::uint16_t{0};
                if (side == 0) {
                    return std::nullopt;
                }
                hold.owners.push_back(side);
            }
            watch.holds.push_back(std::move(hold));
        }
        for (const auto& entry : *holdProbes) {
            auto form = parseForm(entry);
            if (!form) {
                return std::nullopt;
            }
            watch.holdProbes.push_back(std::move(*form));
        }
        for (const auto& entry : *knownHolds) {
            auto       form = parseForm(entry);
            const auto side = ownerOf(text(entry, "owner"));
            if (!form || side == 0) {
                return std::nullopt;
            }
            watch.knownHolds.push_back({std::move(*form), side});
        }
        if (!parseWorld(argBody, known, watch) || !parsePlayer(argBody, known, watch)) {
            return std::nullopt;
        }
        std::size_t stageCount = 0;
        for (const auto& entry : *quests) {
            auto       form = parseForm(entry);
            const auto stages = entry.is_object() ? list(entry, "stages") : std::nullopt;
            const auto aliases = entry.is_object() ? list(entry, "aliases") : std::nullopt;
            if (!form || !stages || !aliases || aliases->size() > MAX_ALIASES) {
                return std::nullopt;
            }
            WatchedQuest quest{std::move(*form), text(entry, "editor_id"), {}, {}};
            for (const auto& stage : *stages) {
                const auto value = stageOf(stage);
                if (!value) {
                    return std::nullopt;
                }
                quest.stages.push_back(*value);
            }
            for (const auto& alias : *aliases) {
                if (!alias.is_string() || alias.get<std::string>().empty() || alias.get<std::string>().size() > MAX_NAME_BYTES) {
                    return std::nullopt;
                }
                quest.aliases.push_back(alias.get<std::string>());
            }
            stageCount += quest.stages.size();
            if (quest.editorId.empty() || stageCount > MAX_WATCHED_STAGES) {
                return std::nullopt;
            }
            watch.quests.push_back(std::move(quest));
        }
        if (actors->size() > MAX_WATCHED_ACTORS || knownStages->size() + knownDeaths->size() > MAX_KNOWN) {
            return std::nullopt;
        }
        for (const auto& entry : *actors) {
            auto form = parseForm(entry);
            if (!form) {
                return std::nullopt;
            }
            watch.actors.push_back(std::move(*form));
        }
        for (const auto& entry : *knownStages) {
            auto       form = parseForm(entry);
            const auto stage = entry.is_object() && entry.contains("stage") ? stageOf(entry["stage"]) : std::nullopt;
            if (!form || !stage) {
                return std::nullopt;
            }
            watch.knownStages.push_back({std::move(*form), *stage});
        }
        for (const auto& entry : *knownDeaths) {
            auto form = parseForm(entry);
            if (!form) {
                return std::nullopt;
            }
            watch.knownDeaths.push_back(std::move(*form));
        }
        return watch;
    }

    bool QuestMilestoneWatch::parseWorld(const nlohmann::json& argBody, const nlohmann::json& argKnown, Watch& argWatch) {
        // jarls and known.hold_jarls are optional (an older server sends none); when present every entry is checked,
        // and one bad entry refuses the whole watch.
        const auto knownJarls = list(argKnown, "hold_jarls");
        const auto jarls = argBody.find("jarls");
        if (!knownJarls || knownJarls->size() > MAX_KNOWN) {
            return false;
        }
        if (jarls == argBody.end() || jarls->is_null()) {
            return true;
        }
        const auto holds = jarls->is_object() ? list(*jarls, "holds") : std::nullopt;
        auto       faction = jarls->is_object() && jarls->contains("faction") ? parseForm((*jarls)["faction"]) : std::nullopt;
        if (!holds || !faction || holds->size() > MAX_WATCHED_HOLDS) {
            return false;
        }
        argWatch.jarlFaction = std::move(*faction);
        for (const auto& entry : *holds) {
            auto       form = parseForm(entry);
            const auto candidates = entry.is_object() ? list(entry, "candidates") : std::nullopt;
            WatchedJarlHold hold{form ? std::move(*form) : FormKey{}, text(entry, "editor_id"), {}};
            if (!form || !candidates || candidates->empty() || candidates->size() > MAX_JARL_CANDIDATES || hold.editorId.empty()) {
                return false;
            }
            for (const auto& candidate : *candidates) {
                auto key = parseForm(candidate);
                if (!key) {
                    return false;
                }
                hold.candidates.push_back(std::move(*key));
            }
            argWatch.jarlHolds.push_back(std::move(hold));
        }
        for (const auto& entry : *knownJarls) {
            auto       form = parseForm(entry);
            const auto jarl = entry.is_object() ? entry.find("jarl") : entry.end();
            if (!form || jarl == entry.end()) {
                return false;
            }
            std::optional<FormKey> sitting;
            if (!jarl->is_null()) {
                sitting = parseForm(*jarl);
                if (!sitting) {
                    return false;
                }
            }
            argWatch.knownJarls.push_back({std::move(*form), std::move(sitting)});
        }
        return true;
    }

    bool QuestMilestoneWatch::parsePlayer(const nlohmann::json& argBody, const nlohmann::json& argKnown, Watch& argWatch) {
        // All four fields are optional (an older server sends none); one bad entry refuses the whole watch.
        const auto houses = list(argBody, "houses");
        const auto bounties = list(argBody, "bounties");
        const auto knownHouses = list(argKnown, "houses_owned");
        const auto knownBounties = list(argKnown, "hold_bounties");
        if (!houses || !bounties || !knownHouses || !knownBounties || houses->size() > MAX_WATCHED_HOUSES || bounties->size() > MAX_WATCHED_HOLDS
            || knownHouses->size() > MAX_KNOWN || knownBounties->size() > MAX_KNOWN) {
            return false;
        }
        for (const auto& entry : *houses) {
            auto form = parseForm(entry);
            WatchedHouse house{form ? std::move(*form) : FormKey{}, text(entry, "editor_id")};
            if (!form || house.editorId.empty()) {
                return false;
            }
            argWatch.houses.push_back(std::move(house));
        }
        for (const auto& entry : *bounties) {
            auto hold = parseForm(entry);
            auto faction = entry.is_object() && entry.contains("faction") ? parseForm(entry["faction"]) : std::nullopt;
            WatchedBounty watched{hold ? std::move(*hold) : FormKey{}, text(entry, "editor_id"), faction ? std::move(*faction) : FormKey{}};
            if (!hold || !faction || watched.editorId.empty()) {
                return false;
            }
            argWatch.bounties.push_back(std::move(watched));
        }
        for (const auto& entry : *knownHouses) {
            auto form = parseForm(entry);
            if (!form) {
                return false;
            }
            argWatch.knownHouses.push_back(std::move(*form));
        }
        for (const auto& entry : *knownBounties) {
            auto       form = parseForm(entry);
            const auto value = entry.is_object() ? entry.find("bounty") : entry.end();
            if (!form || value == entry.end() || !value->is_number_integer() || value->get<std::int64_t>() < 0 || value->get<std::int64_t>() > MAX_BOUNTY) {
                return false;
            }
            argWatch.knownBounties.push_back({std::move(*form), value->get<std::int64_t>()});
        }
        return true;
    }

    nlohmann::json QuestMilestoneWatch::itemJson(const Item& argItem, bool argRemove) {
        // A remove names the milestone only; an add also carries the journal entry and alias fills.
        if (argItem.kind == Kind::ActorDeath) {
            return {{"kind", "actor_death"}, {"actor", formJson(argItem.form)}};
        }
        if (argItem.kind == Kind::HouseOwned) {
            return {{"kind", "house_owned"}, {"house", formJson(argItem.form, &argItem.editorId)}};
        }
        if (argItem.kind == Kind::HoldBounty) {
            return {{"kind", "hold_bounty"}, {"hold", formJson(argItem.form, &argItem.editorId)}, {"bounty", argItem.bounty}};
        }
        if (argItem.kind == Kind::HoldJarl) {
            return {{"kind", "hold_jarl"}, {"hold", formJson(argItem.form, &argItem.editorId)},
                {"jarl", argItem.jarl ? formJson(*argItem.jarl) : nlohmann::json(nullptr)}};
        }
        if (argItem.kind == Kind::HoldOwner) {
            return {{"kind", "hold_owner"}, {"hold", formJson(argItem.form, &argItem.editorId)}, {"owner", ownerName(argItem.stage)}};
        }
        nlohmann::json item = {{"kind", "quest_stage"}, {"quest", formJson(argItem.form, &argItem.editorId)}, {"stage", argItem.stage}};
        if (argRemove) {
            return item;
        }
        item["log_entry"] = argItem.logEntry ? nlohmann::json(*argItem.logEntry) : nlohmann::json(nullptr);
        auto aliases = nlohmann::json::object();
        for (const auto& fill : argItem.aliases) {
            auto form = formJson(fill.form);
            form["name"] = fill.name;
            aliases[fill.alias] = std::move(form);
        }
        item["aliases"] = std::move(aliases);
        return item;
    }

    nlohmann::json QuestMilestoneWatch::liveBody(const Header& argHeader, const std::vector<Item>& argAdd) {
        // A live body never carries a remove list; the caller passes at most LIVE_BATCH_ITEMS items.
        auto body = headerJson("live", argHeader);
        auto add = nlohmann::json::array();
        for (const auto& item : argAdd) {
            add.push_back(itemJson(item, false));
        }
        body["add"] = std::move(add);
        return body;
    }

    std::vector<nlohmann::json> QuestMilestoneWatch::snapshotBodies(const Header& argHeader, const std::vector<Item>& argAdd, const std::vector<Item>& argRemove) {
        // Items are packed in order, adds first. A body is closed before it would pass the item or byte
        // limit; every closed body still holds at least one item, so nothing empty is sent.
        std::vector<nlohmann::json> bodies;
        const auto                  empty = [&argHeader]() {
            auto body = headerJson("snapshot", argHeader);
            body["add"] = nlohmann::json::array();
            body["remove"] = nlohmann::json::array();
            return body;
        };
        const auto  baseBytes = dumpedSize(empty());
        auto        current = empty();
        std::size_t items = 0;
        std::size_t bytes = baseBytes;
        const auto  place = [&](const Item& argItem, bool argRemove) {
            auto       json = itemJson(argItem, argRemove);
            const auto size = dumpedSize(json) + 1;
            if (items > 0 && (items >= SNAPSHOT_ITEMS || bytes + size > MAX_BODY_BYTES)) {
                bodies.push_back(std::move(current));
                current = empty();
                items = 0;
                bytes = baseBytes;
            }
            current[argRemove ? "remove" : "add"].push_back(std::move(json));
            ++items;
            bytes += size;
        };
        for (const auto& item : argAdd) {
            place(item, false);
        }
        for (const auto& item : argRemove) {
            place(item, true);
        }
        if (items > 0) {
            bodies.push_back(std::move(current));
        }
        return bodies;
    }

    QuestMilestoneWatch::Reply QuestMilestoneWatch::classify(int argStatus, const nlohmann::json& argBody) {
        // Only the answers the server defines change what happens; any other is logged and dropped.
        const auto error = text(argBody, "error");
        if (argStatus == 200) {
            return Reply::Accepted;
        }
        if (argStatus == 409 && (error == "inactive_playthrough" || error == "inactive_session")) {
            return Reply::Drop;
        }
        if (argStatus == 409 && error == "watch_stale") {
            return Reply::RereadAndResend;
        }
        if (argStatus == 503) {
            return Reply::RetryLater;
        }
        return Reply::Failed;
    }

    std::uint64_t QuestMilestoneWatch::stageKey(std::uint32_t argQuestId, std::uint16_t argStage) {
        // FormIDs are 32 bits and stages 16, so the pair fits without overlap.
        return (static_cast<std::uint64_t>(argQuestId) << 16) | argStage;
    }

    void QuestMilestoneWatch::install(Watch argWatch, const Resolver& argResolve) {
        // 1. Each watched form is looked up once here, so the event filter is a single hash lookup.
        // 2. The known set is replaced by the server's; what was marked known locally is now in it or
        //    was refused there, so the server's list wins.
        // 3. The sent set and the queue belong to the load, not to the watch, and stay.
        watch = std::move(argWatch);
        questRuntimeIds.assign(watch.quests.size(), 0);
        actorRuntimeIds.assign(watch.actors.size(), 0);
        stagesByRuntime.clear();
        actorsByRuntime.clear();
        holdRuntimeIds.assign(watch.holds.size(), 0);
        probeRuntimeIds.clear();
        watchedKeys.clear();
        knownItems.clear();
        known.clear();
        knownHoldOwners.clear();
        knownJarls.clear();
        jarlFactionRuntimeId = watch.jarlFaction && argResolve ? argResolve(*watch.jarlFaction, nullptr, FormKind::Faction) : 0;
        jarlRuntimeIds.assign(watch.jarlHolds.size(), {});
        for (std::size_t index = 0; index < watch.jarlHolds.size(); ++index) {
            for (auto& candidate : watch.jarlHolds[index].candidates) {
                jarlRuntimeIds[index].push_back(argResolve ? argResolve(candidate, nullptr, FormKind::Reference) : 0);
            }
        }
        for (const auto& jarl : watch.knownJarls) {
            knownJarls[jarl.hold.key()] = jarl.jarl ? jarl.jarl->key() : std::string("none");
        }
        knownHouses.clear();
        knownBounties.clear();
        houseRuntimeIds.clear();
        bountyRuntimeIds.clear();
        for (auto& house : watch.houses) {
            houseRuntimeIds.push_back(argResolve ? argResolve(house.cell, nullptr, FormKind::Cell) : 0);
        }
        for (auto& bounty : watch.bounties) {
            bountyRuntimeIds.push_back(argResolve ? argResolve(bounty.faction, nullptr, FormKind::Faction) : 0);
        }
        for (const auto& house : watch.knownHouses) {
            knownHouses.insert(house.key());
        }
        for (const auto& bounty : watch.knownBounties) {
            knownBounties[bounty.hold.key()] = bounty.bounty;
        }
        for (std::size_t index = 0; index < watch.quests.size(); ++index) {
            auto&      quest = watch.quests[index];
            const auto runtimeId = argResolve ? argResolve(quest.form, &quest.editorId, FormKind::Quest) : 0;
            questRuntimeIds[index] = runtimeId;
            for (const auto stage : quest.stages) {
                watchedKeys.insert(stageItem(index, stage).key());
                if (runtimeId != 0) {
                    stagesByRuntime.emplace(stageKey(runtimeId, stage), index);
                }
            }
        }
        for (std::size_t index = 0; index < watch.actors.size(); ++index) {
            const auto runtimeId = argResolve ? argResolve(watch.actors[index], nullptr, FormKind::Actor) : 0;
            actorRuntimeIds[index] = runtimeId;
            watchedKeys.insert(Item{Kind::ActorDeath, watch.actors[index]}.key());
            if (runtimeId != 0) {
                actorsByRuntime.emplace(runtimeId, index);
            }
        }
        for (std::size_t index = 0; index < watch.holds.size(); ++index) {
            holdRuntimeIds[index] = argResolve ? argResolve(watch.holds[index].form, nullptr, FormKind::Location) : 0;
            for (const auto owner : watch.holds[index].owners) {
                watchedKeys.insert(holdItem(index, owner).key());
            }
        }
        for (auto& probe : watch.holdProbes) {
            const auto runtimeId = argResolve ? argResolve(probe, nullptr, FormKind::Quest) : 0;
            if (runtimeId != 0) {
                probeRuntimeIds.insert(runtimeId);
            }
        }
        std::unordered_map<std::string, std::string> editorIds;
        for (const auto& quest : watch.quests) {
            editorIds.emplace(quest.form.key(), quest.editorId);
        }
        for (const auto& stage : watch.knownStages) {
            const auto editorId = editorIds.find(stage.quest.key());
            Item       item{Kind::QuestStage, stage.quest, editorId != editorIds.end() ? editorId->second : std::string(), stage.stage};
            if (known.insert(item.key()).second) {
                knownItems.push_back(std::move(item));
            }
        }
        for (const auto& actor : watch.knownDeaths) {
            Item item{Kind::ActorDeath, actor};
            if (known.insert(item.key()).second) {
                knownItems.push_back(std::move(item));
            }
        }
        // The server lists each hold once, with the side of its newest change. It is the hold's current
        // owner, kept out of knownItems, so it never becomes a remove.
        for (const auto& hold : watch.knownHolds) {
            knownHoldOwners[hold.hold.key()] = hold.owner;
        }
    }

    void QuestMilestoneWatch::clear() {
        // A load starts from nothing; the next watch read fills it again.
        watch = {};
        questRuntimeIds.clear();
        actorRuntimeIds.clear();
        stagesByRuntime.clear();
        actorsByRuntime.clear();
        holdRuntimeIds.clear();
        probeRuntimeIds.clear();
        watchedKeys.clear();
        knownItems.clear();
        known.clear();
        knownHoldOwners.clear();
        sent.clear();
        sentHoldOwners.clear();
        jarlFactionRuntimeId = 0;
        jarlRuntimeIds.clear();
        knownJarls.clear();
        sentJarls.clear();
        houseRuntimeIds.clear();
        bountyRuntimeIds.clear();
        knownHouses.clear();
        knownBounties.clear();
        sentBounties.clear();
        queue.clear();
        timerArmed = false;
    }

    bool QuestMilestoneWatch::enabled() const {
        // Before the first read the watch is empty and off.
        return watch.enabled;
    }

    const std::string& QuestMilestoneWatch::version() const {
        // Echoed as watch_version in every POST.
        return watch.version;
    }

    QuestMilestoneWatch::Item QuestMilestoneWatch::stageItem(std::size_t argQuestIndex, std::uint16_t argStage) const {
        // The quest's form, editor ID and requested alias names travel with the item.
        const auto& quest = watch.quests[argQuestIndex];
        Item        item{Kind::QuestStage, quest.form, quest.editorId, argStage};
        item.runtimeId = questRuntimeIds.empty() ? 0 : questRuntimeIds[argQuestIndex];
        item.aliasNames = quest.aliases;
        return item;
    }

    std::optional<QuestMilestoneWatch::Item> QuestMilestoneWatch::acceptStage(std::uint32_t argQuestId, std::uint16_t argStage) {
        // Every unwatched stage, radiant and background quests included, ends at the first lookup.
        if (!watch.enabled) {
            return std::nullopt;
        }
        const auto found = stagesByRuntime.find(stageKey(argQuestId, argStage));
        if (found == stagesByRuntime.end()) {
            return std::nullopt;
        }
        auto item = stageItem(found->second, argStage);
        const auto key = item.key();
        if (known.contains(key) || !sent.insert(key).second) {
            return std::nullopt;
        }
        return item;
    }

    std::optional<QuestMilestoneWatch::Item> QuestMilestoneWatch::acceptDeath(std::span<const std::uint32_t> argBaseIds) {
        // The same filter for a death, by the dead actor's base forms.
        if (!watch.enabled) {
            return std::nullopt;
        }
        for (const auto baseId : argBaseIds) {
            const auto found = baseId != 0 ? actorsByRuntime.find(baseId) : actorsByRuntime.end();
            if (found == actorsByRuntime.end()) {
                continue;
            }
            Item item{Kind::ActorDeath, watch.actors[found->second]};
            item.runtimeId = baseId;
            const auto key = item.key();
            if (known.contains(key) || !sent.insert(key).second) {
                return std::nullopt;
            }
            return item;
        }
        return std::nullopt;
    }

    QuestMilestoneWatch::Item QuestMilestoneWatch::holdItem(std::size_t argHoldIndex, std::uint16_t argOwner) const {
        // The hold location, its editor ID and the side, which travels as the stage.
        const auto& hold = watch.holds[argHoldIndex];
        Item        item{Kind::HoldOwner, hold.form, hold.editorId, argOwner};
        item.runtimeId = holdRuntimeIds.empty() ? 0 : holdRuntimeIds[argHoldIndex];
        return item;
    }

    bool QuestMilestoneWatch::isHoldProbe(std::uint32_t argQuestId) const {
        // One hash lookup; empty when no hold is watched.
        return watch.enabled && probeRuntimeIds.contains(argQuestId);
    }

    std::vector<QuestMilestoneWatch::Item> QuestMilestoneWatch::watchedHolds() const {
        // One item per watched hold, in watch order, so a reading's index is its position here. An
        // unloaded location has runtimeId 0 and is not read.
        std::vector<Item> items;
        if (!watch.enabled) {
            return items;
        }
        for (std::size_t index = 0; index < watch.holds.size(); ++index) {
            items.push_back(holdItem(index, 0));
        }
        return items;
    }

    std::vector<QuestMilestoneWatch::Item> QuestMilestoneWatch::acceptHolds(const std::vector<HoldReading>& argReadings, bool argSnapshot) {
        // 1. A side no rule names, or the side the hold already has, is skipped. The current side is this
        //    load's last report (live checks), else the server's newest recorded change.
        // 2. With no change recorded, the starting side is the map as the war began and sends nothing.
        // 3. An accepted side becomes this load's report for the hold, so the same side is not sent twice
        //    in a row, but a hold that changes hands again is reported again.
        std::vector<Item> taken;
        std::vector<Item> retaken;
        if (!watch.enabled) {
            return taken;
        }
        for (const auto& reading : argReadings) {
            if (reading.index >= watch.holds.size() || reading.owner == 0) {
                continue;
            }
            const auto& hold = watch.holds[reading.index];
            if (std::ranges::find(hold.owners, reading.owner) == hold.owners.end()) {
                continue;
            }
            const auto    holdKey = hold.form.key();
            std::uint16_t current = 0;
            const auto    sentOwner = sentHoldOwners.find(holdKey);
            const auto    knownOwner = knownHoldOwners.find(holdKey);
            if (!argSnapshot && sentOwner != sentHoldOwners.end()) {
                current = sentOwner->second;
            } else if (knownOwner != knownHoldOwners.end()) {
                current = knownOwner->second;
            }
            if (reading.owner == current || (current == 0 && reading.owner == hold.initial)) {
                continue;
            }
            sentHoldOwners[holdKey] = reading.owner;
            auto item = holdItem(reading.index, reading.owner);
            sent.insert(item.key());
            (reading.owner == hold.initial ? retaken : taken).push_back(std::move(item));
        }
        taken.insert(taken.end(), std::make_move_iterator(retaken.begin()), std::make_move_iterator(retaken.end()));
        return taken;
    }

    QuestMilestoneWatch::Item QuestMilestoneWatch::jarlItem(std::size_t argHoldIndex, std::optional<std::size_t> argCandidate) const {
        // The hold location and its editor ID, with the sitting candidate's placed reference, or none.
        const auto& hold = watch.jarlHolds[argHoldIndex];
        Item        item{Kind::HoldJarl, hold.hold, hold.editorId};
        if (argCandidate && *argCandidate < hold.candidates.size()) {
            item.jarl = hold.candidates[*argCandidate];
        }
        return item;
    }

    std::uint32_t QuestMilestoneWatch::jarlFactionId() const {
        // 0 before a watch that lists Jarls, or when the faction's plugin is not loaded.
        return watch.enabled ? jarlFactionRuntimeId : 0;
    }

    std::vector<QuestMilestoneWatch::JarlProbe> QuestMilestoneWatch::jarlProbes() const {
        // One probe per watched Jarl hold, so a reading's index is its position here.
        std::vector<JarlProbe> probes;
        if (!watch.enabled) {
            return probes;
        }
        for (std::size_t index = 0; index < watch.jarlHolds.size(); ++index) {
            probes.push_back({index, index < jarlRuntimeIds.size() ? jarlRuntimeIds[index] : std::vector<std::uint32_t>{}});
        }
        return probes;
    }

    std::vector<QuestMilestoneWatch::Item> QuestMilestoneWatch::acceptJarls(const std::vector<JarlReading>& argReadings, bool argSnapshot) {
        // 1. The current Jarl is this load's last report (live checks), else the server's newest record.
        // 2. A reading equal to the current Jarl is not news; a hold with no record at all is always reported.
        // 3. An accepted Jarl becomes this load's report for the hold, so a later swap is reported again.
        std::vector<Item> items;
        if (!watch.enabled) {
            return items;
        }
        for (const auto& reading : argReadings) {
            if (reading.index >= watch.jarlHolds.size()) {
                continue;
            }
            auto       item = jarlItem(reading.index, reading.candidate);
            const auto holdKey = item.form.key();
            const auto jarlKey = item.jarl ? item.jarl->key() : std::string("none");
            const auto sentJarl = sentJarls.find(holdKey);
            const auto knownJarl = knownJarls.find(holdKey);
            std::optional<std::string> current;
            if (!argSnapshot && sentJarl != sentJarls.end()) {
                current = sentJarl->second;
            } else if (knownJarl != knownJarls.end()) {
                current = knownJarl->second;
            }
            if (current && *current == jarlKey) {
                continue;
            }
            sentJarls[holdKey] = jarlKey;
            sent.insert(item.key());
            items.push_back(std::move(item));
        }
        return items;
    }

    std::vector<std::uint32_t> QuestMilestoneWatch::houseCells() const {
        // Empty before a watch that lists houses.
        return watch.enabled ? houseRuntimeIds : std::vector<std::uint32_t>{};
    }

    std::vector<QuestMilestoneWatch::Item> QuestMilestoneWatch::acceptHouses(const std::vector<std::size_t>& argOwned) {
        // A house is owned for good, so one the server holds or this load sent is never sent again.
        std::vector<Item> items;
        if (!watch.enabled) {
            return items;
        }
        for (const auto index : argOwned) {
            if (index >= watch.houses.size()) {
                continue;
            }
            const auto& house = watch.houses[index];
            Item        item{Kind::HouseOwned, house.cell, house.editorId};
            if (knownHouses.contains(house.cell.key()) || !sent.insert(item.key()).second) {
                continue;
            }
            items.push_back(std::move(item));
        }
        return items;
    }

    std::vector<std::uint32_t> QuestMilestoneWatch::bountyFactions() const {
        // Empty before a watch that lists bounty holds.
        return watch.enabled ? bountyRuntimeIds : std::vector<std::uint32_t>{};
    }

    std::vector<QuestMilestoneWatch::Item> QuestMilestoneWatch::acceptBounties(const std::vector<BountyReading>& argReadings, bool argSnapshot) {
        // The current bounty is this load's last report (live checks), else the server's newest, else 0, so a clean
        // record is never sent and a bounty paid off (back to 0) is.
        std::vector<Item> items;
        if (!watch.enabled) {
            return items;
        }
        for (const auto& reading : argReadings) {
            if (reading.index >= watch.bounties.size() || reading.bounty < 0 || reading.bounty > MAX_BOUNTY) {
                continue;
            }
            const auto&  hold = watch.bounties[reading.index];
            const auto   holdKey = hold.hold.key();
            std::int64_t current = 0;
            const auto   sentBounty = sentBounties.find(holdKey);
            const auto   knownBounty = knownBounties.find(holdKey);
            if (!argSnapshot && sentBounty != sentBounties.end()) {
                current = sentBounty->second;
            } else if (knownBounty != knownBounties.end()) {
                current = knownBounty->second;
            }
            if (reading.bounty == current) {
                continue;
            }
            sentBounties[holdKey] = reading.bounty;
            Item item{Kind::HoldBounty, hold.hold, hold.editorId};
            item.bounty = reading.bounty;
            sent.insert(item.key());
            items.push_back(std::move(item));
        }
        return items;
    }

    QuestMilestoneWatch::Flush QuestMilestoneWatch::enqueue(Item argItem) {
        // A full batch goes at once; the first item of an empty queue starts the one timer.
        if (queue.size() >= MAX_QUEUED_ITEMS) {
            return Flush::Dropped;
        }
        queue.push_back(std::move(argItem));
        if (queue.size() >= LIVE_BATCH_ITEMS) {
            return Flush::Now;
        }
        if (!timerArmed) {
            timerArmed = true;
            return Flush::StartTimer;
        }
        return Flush::Wait;
    }

    QuestMilestoneWatch::Batch QuestMilestoneWatch::takeBatch(bool argFromTimer) {
        // Oldest items first. Items left behind by a full batch wait for a timer of their own.
        Batch batch;
        if (argFromTimer) {
            timerArmed = false;
        }
        while (!queue.empty() && batch.items.size() < LIVE_BATCH_ITEMS) {
            batch.items.push_back(std::move(queue.front()));
            queue.pop_front();
        }
        if (!queue.empty() && !timerArmed) {
            timerArmed = true;
            batch.rearm = true;
        }
        return batch;
    }

    std::vector<QuestMilestoneWatch::Item> QuestMilestoneWatch::watchedItems() const {
        // Only loaded forms: a quest or actor of a plugin that is not loaded cannot be done in this game.
        std::vector<Item> items;
        if (!watch.enabled) {
            return items;
        }
        for (std::size_t index = 0; index < watch.quests.size(); ++index) {
            if (questRuntimeIds[index] == 0) {
                continue;
            }
            for (const auto stage : watch.quests[index].stages) {
                items.push_back(stageItem(index, stage));
            }
        }
        for (std::size_t index = 0; index < watch.actors.size(); ++index) {
            if (actorRuntimeIds[index] != 0) {
                Item item{Kind::ActorDeath, watch.actors[index]};
                item.runtimeId = actorRuntimeIds[index];
                items.push_back(std::move(item));
            }
        }
        return items;
    }

    QuestMilestoneWatch::Diff QuestMilestoneWatch::diff(const std::vector<Item>& argDone) const {
        // Set difference both ways, keeping the order of argDone and of the known list.
        Diff                            result;
        std::unordered_set<std::string> doneKeys;
        for (const auto& item : argDone) {
            const auto key = item.key();
            if (doneKeys.insert(key).second && !known.contains(key)) {
                result.add.push_back(item);
            }
        }
        for (const auto& item : knownItems) {
            if (item.kind != Kind::HoldOwner && !doneKeys.contains(item.key())) {
                result.remove.push_back(item);
            }
        }
        return result;
    }

    void QuestMilestoneWatch::markKnown(const std::vector<Item>& argItems) {
        // Marked as sent too, so a stage event that arrives late for the same milestone is skipped.
        for (const auto& item : argItems) {
            const auto key = item.key();
            sent.insert(key);
            // A hold side and a Jarl are history and never a remove, so they are only remembered as known.
            if (known.insert(key).second && (item.kind == Kind::QuestStage || item.kind == Kind::ActorDeath)) {
                knownItems.push_back(item);
            }
        }
    }

    std::vector<QuestMilestoneWatch::Item> QuestMilestoneWatch::stillWanted(const std::vector<Item>& argItems) const {
        // After a re-read only what the new watch still asks for and does not already hold is resent.
        std::vector<Item> items;
        if (!watch.enabled) {
            return items;
        }
        for (const auto& item : argItems) {
            const auto key = item.key();
            // A Jarl is wanted while its hold is still listed.
            const bool listedJarl = item.kind == Kind::HoldJarl && std::ranges::any_of(watch.jarlHolds, [&item](const WatchedJarlHold& argHold) {
                return argHold.hold.key() == item.form.key();
            });
            const bool listedHouse = item.kind == Kind::HouseOwned && std::ranges::any_of(watch.houses, [&item](const WatchedHouse& argHouse) {
                return argHouse.cell.key() == item.form.key();
            });
            const bool listedBounty = item.kind == Kind::HoldBounty && std::ranges::any_of(watch.bounties, [&item](const WatchedBounty& argBounty) {
                return argBounty.hold.key() == item.form.key();
            });
            const bool wanted = listedJarl || listedHouse || listedBounty || watchedKeys.contains(key);
            if (wanted && !known.contains(key)) {
                items.push_back(item);
            }
        }
        return items;
    }
}
