// Quest milestone reporting: watch reads, the live queue, the load snapshot and the progress answers.
// See QuestMilestones.h; the plain data rules live in QuestMilestoneWatch.

#include "features/quests/QuestMilestones.h"
#include "skyrim/PluginForms.h"

#include "core/Config.h"
#include "core/Log.h"
#include "core/Text.h"
#include "features/context/ContextEvents.h"
#include "features/saves/SaveState.h"
#include "skyrim/GameTask.h"
#include "skyrim/QuestDialogue.h"
#include "skyrim/QuestJournal.h"

#include <array>
#include <chrono>
#include <format>
#include <iterator>
#include <thread>
#include <unordered_map>
#include <unordered_set>

namespace chim {
    namespace {
        using FormKey = QuestMilestoneWatch::FormKey;

        // How long a live item waits for others, and how long a 503 waits before its one retry.
        constexpr auto LIVE_DELAY = std::chrono::seconds(2);
        constexpr auto RETRY_DELAY = std::chrono::seconds(5);
        // How long after a hold probe stage the holds are read: the war's scripts set the new owner in
        // the stage fragment, which runs after the stage event, and the treaty sets several in a row.
        constexpr auto HOLD_CHECK_DELAY = std::chrono::seconds(10);
        // The keyword whose data on a hold location is its owner (CWScript: 1 Imperials, 2 Sons).
        constexpr auto CW_OWNER_KEYWORD = "CWOwner";
        // The game's own faction of the player, always Skyrim.esm 000DB1; the purchase scripts make it a house's owner.
        constexpr RE::FormID PLAYER_FACTION_ID = 0x00000DB1;
        // Bound on the player's quest log walk; a long playthrough holds a few thousand entries.
        constexpr std::size_t MAX_LOG_NODES = 16384;
        // Live items kept for their one resend after watch_stale.
        constexpr std::size_t MAX_STALE_ITEMS = 64;

        // A form as the server names it, built the way VanillaQuestDialogue builds it: the plugin that
        // first defines the record and its local FormID (light plugins included). Created forms have none.
        std::optional<FormKey> formKeyOf(const RE::TESForm* argForm) {
            const auto* file = argForm ? argForm->GetFile(0) : nullptr;
            if (!file || argForm->IsDynamicForm()) {
                return std::nullopt;
            }
            return FormKey{std::string(file->GetFilename()), argForm->GetLocalFormID()};
        }

        // Asks the game's own condition function about argSubject (the player when null), as a quest condition
        // would, so no engine structure has to be read directly.
        bool conditionHolds(RE::FUNCTION_DATA::FunctionID argFunction, void* argFirst, void* argSecond, RE::CONDITION_ITEM_DATA::OpCode argOp,
            float argValue, RE::TESObjectREFR* argSubject = nullptr) {
            RE::TESObjectREFR* player = argSubject;
            if (!player) {
                player = RE::PlayerCharacter::GetSingleton();
            }
            if (!player) {
                return false;
            }
            RE::TESConditionItem item;
            item.data.functionData.function = argFunction;
            item.data.functionData.params[0] = argFirst;
            item.data.functionData.params[1] = argSecond;
            item.data.flags.opCode = argOp;
            item.data.comparisonValue.f = argValue;
            item.data.object = RE::CONDITIONITEMOBJECT::kSelf;
            RE::ConditionCheckParams params(player, player);
            return item.IsTrue(params);
        }

        // GetStageDone: true for a stage that ran, also in a completed or stopped quest.
        bool stageDone(RE::TESQuest* argQuest, std::uint16_t argStage) {
            return conditionHolds(RE::FUNCTION_DATA::FunctionID::kGetStageDone, argQuest, reinterpret_cast<void*>(static_cast<std::uintptr_t>(argStage)),
                RE::CONDITION_ITEM_DATA::OpCode::kEqualTo, 1.0f);
        }

        // GetDeadCount: the game's own count of dead actors of this base, kept for unloaded actors too.
        bool actorDead(RE::TESNPC* argBase) {
            return conditionHolds(RE::FUNCTION_DATA::FunctionID::kGetDeadCount, argBase, nullptr, RE::CONDITION_ITEM_DATA::OpCode::kGreaterThan, 0.0f);
        }

        // GetKeywordDataForLocation: the side argKeyword's data gives argLocation, 1 or 2, else 0 (the war
        // has not set it, or a value no side has).
        std::uint16_t holdOwner(RE::BGSLocation* argLocation, RE::BGSKeyword* argKeyword) {
            for (const auto side : {QuestMilestoneWatch::HOLD_IMPERIAL, QuestMilestoneWatch::HOLD_SONS}) {
                if (conditionHolds(RE::FUNCTION_DATA::FunctionID::kGetKeywordDataForLocation, argLocation, argKeyword,
                        RE::CONDITION_ITEM_DATA::OpCode::kEqualTo, static_cast<float>(side))) {
                    return side;
                }
            }
            return 0;
        }

        // GetInFaction on the actor, the test vanilla quests use to find a hold's sitting Jarl.
        bool inFaction(RE::Actor* argActor, RE::TESFaction* argFaction) {
            return conditionHolds(RE::FUNCTION_DATA::FunctionID::kGetInFaction, argFaction, nullptr, RE::CONDITION_ITEM_DATA::OpCode::kEqualTo, 1.0f,
                argActor);
        }

        // One hash key per quest and stage.
        std::uint64_t logKey(RE::FormID argQuestId, std::uint16_t argStage) {
            return (static_cast<std::uint64_t>(argQuestId) << 16) | argStage;
        }

        using LogIndex = std::unordered_map<std::uint64_t, std::vector<const RE::TESQuestStageItem*>>;

        // Game thread: the journal entries with text that the player's quest log holds for argQuests,
        // by quest and stage, in one bounded walk. The log keeps every entry the game wrote for this
        // playthrough, with the entry's index within its stage and its conditions. The multi-runtime
        // CommonLibSSE-NG build does not name the player's runtime members, so the list is read at its
        // place on 1.6.1170 only: directly before the objective array QuestJournal reads at 0x588, as in
        // CommonLibSSE-NG's single-runtime layout (questLog 0x570, objectives 0x580 before 1.6.629's +8).
        // Any other runtime gets no index and every log_entry is null. The offset has not been checked in
        // game, so the read only happens with [QuestMilestones] ReadJournalEntry=1; otherwise the memory is
        // never touched.
        LogIndex indexQuestLog(const std::unordered_set<RE::FormID>& argQuests) {
            constexpr std::ptrdiff_t QUEST_LOG_OFFSET = 0x578;
            LogIndex                 index;
            auto*                    player = RE::PlayerCharacter::GetSingleton();
            if (!Config::get().questMilestones.readJournalEntry || !player || argQuests.empty() || !QuestJournal::supported()) {
                return index;
            }
            auto&       questLog = REL::RelocateMember<RE::BSSimpleList<RE::TESQuestStageItem*>>(player, QUEST_LOG_OFFSET);
            std::size_t walked = 0;
            for (const auto* entry : questLog) {
                if (++walked > MAX_LOG_NODES) {
                    spdlog::warn("quest_milestone_log_walk_cut nodes={}", MAX_LOG_NODES);
                    break;
                }
                if (!entry || !entry->owner || !entry->owningStage || !entry->hasLogEntry || entry->index < 0 ||
                    !argQuests.contains(entry->owner->GetFormID())) {
                    continue;
                }
                index[logKey(entry->owner->GetFormID(), entry->owningStage->data.index)].push_back(entry);
            }
            return index;
        }

        // Game thread: the lowest index among argQuest's stage entries with text whose conditions pass
        // now, or nothing when none does. Entries without text never count.
        std::optional<int> logEntryOf(const LogIndex& argIndex, RE::TESQuest* argQuest, std::uint16_t argStage) {
            const auto found = argIndex.find(logKey(argQuest->GetFormID(), argStage));
            if (found == argIndex.end()) {
                return std::nullopt;
            }
            std::optional<int> best;
            auto*              player = RE::PlayerCharacter::GetSingleton();
            for (const auto* entry : found->second) {
                const int index = entry->index;
                if ((!best || index < *best) && QuestDialogue::evaluate(entry->objConditions, player, argQuest)) {
                    best = index;
                }
            }
            return best;
        }

        // Game thread: the fills of the requested aliases. A reference alias gives its reference's base
        // form and display name. An empty alias, or a location alias (whose fill this CommonLibSSE-NG
        // does not expose), is left out.
        std::vector<QuestMilestoneWatch::AliasFill> aliasFills(RE::TESQuest* argQuest, const std::vector<std::string>& argNames) {
            std::vector<QuestMilestoneWatch::AliasFill> fills;
            for (const auto& name : argNames) {
                for (auto* alias : argQuest->aliases) {
                    if (!alias || _stricmp(alias->aliasName.c_str(), name.c_str()) != 0) {
                        continue;
                    }
                    if (alias->GetVMTypeID() != RE::BGSRefAlias::VMTYPEID) {
                        spdlog::debug("quest_milestone_alias_skipped quest={} alias={} reason=not_reference", argQuest->GetFormEditorID(), name);
                        break;
                    }
                    auto*      target = static_cast<RE::BGSRefAlias*>(alias)->GetReference();
                    const auto key = target ? formKeyOf(target->GetBaseObject()) : std::nullopt;
                    if (key) {
                        fills.push_back({name, *key, Text::limit(Text::from(target->GetDisplayFullName()), QuestMilestoneWatch::MAX_NAME_BYTES)});
                    }
                    break;
                }
            }
            return fills;
        }

        // Game thread: reads the journal entry and alias fills of every quest item of argItems.
        void fillDetails(std::vector<QuestMilestoneWatch::Item>& argItems) {
            std::unordered_set<RE::FormID> quests;
            for (const auto& item : argItems) {
                if (item.kind == QuestMilestoneWatch::Kind::QuestStage && item.runtimeId != 0) {
                    quests.insert(item.runtimeId);
                }
            }
            const auto index = indexQuestLog(quests);
            for (auto& item : argItems) {
                auto* quest = item.kind == QuestMilestoneWatch::Kind::QuestStage ? RE::TESForm::LookupByID<RE::TESQuest>(item.runtimeId) : nullptr;
                if (!quest) {
                    continue;
                }
                item.logEntry = logEntryOf(index, quest, item.stage);
                item.aliases = aliasFills(quest, item.aliasNames);
            }
        }

        // Game thread: the loaded quest, actor base or location behind a watched key, with the loaded
        // record's own plugin spelling and editor ID; 0 when it is not loaded or is another kind of form.
        std::uint32_t resolve(FormKey& argForm, std::string* argEditorId, QuestMilestoneWatch::FormKind argKind) {
            auto* data = RE::TESDataHandler::GetSingleton();
            auto* form = data ? PluginForms::lookup(*data, argForm.localId, argForm.plugin) : nullptr;
            if (!form) {
                return 0;
            }
            if (argKind == QuestMilestoneWatch::FormKind::Actor && !form->Is(RE::FormType::NPC)) {
                return 0;
            }
            if (argKind == QuestMilestoneWatch::FormKind::Location && !form->Is(RE::FormType::Location)) {
                return 0;
            }
            if (argKind == QuestMilestoneWatch::FormKind::Faction && !form->Is(RE::FormType::Faction)) {
                return 0;
            }
            if (argKind == QuestMilestoneWatch::FormKind::Reference && !form->Is(RE::FormType::ActorCharacter)) {
                return 0;
            }
            if (argKind == QuestMilestoneWatch::FormKind::Cell && !form->Is(RE::FormType::Cell)) {
                return 0;
            }
            if (argKind == QuestMilestoneWatch::FormKind::Quest) {
                const auto* quest = form->As<RE::TESQuest>();
                if (!quest) {
                    return 0;
                }
                const char* editorId = quest->GetFormEditorID();
                if (argEditorId && editorId && *editorId) {
                    *argEditorId = editorId;
                }
            }
            if (auto key = formKeyOf(form)) {
                argForm = std::move(*key);
            }
            return form->GetFormID();
        }
    }

    QuestMilestones& QuestMilestones::get() {
        // One instance for the process.
        static QuestMilestones instance;
        return instance;
    }

    void QuestMilestones::onLoadStarted(const LoadSession& argSession) {
        // The old game's watch, known and sent sets and queue go; the post-load read brings the new ones.
        std::lock_guard lock(mutex);
        state.clear();
        session = argSession;
        snapshotPending = true;
        snapshotMayReread = true;
        staleLive.clear();
    }

    void QuestMilestones::onSaveServerReady(const LoadSession& argSession, std::int64_t argGamets) {
        // Only the save message of the session being played starts its read.
        {
            std::lock_guard lock(mutex);
            if (!session || *session != argSession) {
                return;
            }
        }
        readWatch(argSession, argGamets, "load");
    }

    void QuestMilestones::onHandshake() {
        // The playthrough and game time are read on the game thread; at the main menu nothing is read.
        GameTask::add(SKSE::GetTaskInterface(), []() {
            const auto current = LoadEpoch::sessionOf(LoadEpoch::ready());
            auto&      self = get();
            {
                std::lock_guard lock(self.mutex);
                if (!current || !self.session || *self.session != *current) {
                    return;
                }
            }
            self.readWatch(*current, SaveState::currentGamets(), "connect");
        });
    }

    void QuestMilestones::onQuestStage(RE::FormID argQuestId, std::uint16_t argStage) {
        // Under the lock this is one hash lookup for an unwatched stage; nothing else is read.
        QuestMilestoneWatch::Flush flush = QuestMilestoneWatch::Flush::Wait;
        LoadSession                current;
        {
            std::lock_guard lock(mutex);
            if (!session || !LoadEpoch::isReady(session->localEpoch)) {
                return;
            }
            const bool probe = state.isHoldProbe(argQuestId);
            if (probe) {
                scheduleHoldCheck(*session);
            }
            auto item = state.acceptStage(argQuestId, argStage);
            if (!item) {
                return;
            }
            spdlog::info("quest_milestone_stage quest={} stage={}", item->editorId, argStage);
            flush = state.enqueue(std::move(*item));
            current = *session;
        }
        afterQueue(current, flush);
    }

    void QuestMilestones::onActorDeath(RE::Actor* argVictim) {
        // The actor's base and the record it was placed from are both tried, so a unique NPC matches
        // whether or not the game gave it a generated base.
        if (!argVictim) {
            return;
        }
        const auto*                    base = argVictim->GetActorBase();
        const auto*                    placed = argVictim->GetBaseObject();
        const std::array<std::uint32_t, 2> baseIds{base ? base->GetFormID() : 0, placed ? placed->GetFormID() : 0};
        QuestMilestoneWatch::Flush     flush = QuestMilestoneWatch::Flush::Wait;
        LoadSession                    current;
        {
            std::lock_guard lock(mutex);
            if (!session || !LoadEpoch::isReady(session->localEpoch)) {
                return;
            }
            auto item = state.acceptDeath(baseIds);
            if (!item) {
                return;
            }
            spdlog::info("quest_milestone_death actor={}:{}", item->form.plugin, item->form.formId());
            flush = state.enqueue(std::move(*item));
            current = *session;
        }
        afterQueue(current, flush);
    }

    void QuestMilestones::afterQueue(const LoadSession& argSession, QuestMilestoneWatch::Flush argFlush) {
        // A full batch is taken at once; the first item starts the one 2 s timer.
        switch (argFlush) {
            case QuestMilestoneWatch::Flush::Now:
                flush(argSession, false);
                break;
            case QuestMilestoneWatch::Flush::StartTimer:
                std::thread([argSession]() {
                    std::this_thread::sleep_for(LIVE_DELAY);
                    get().flush(argSession, true);
                }).detach();
                break;
            case QuestMilestoneWatch::Flush::Dropped:
                spdlog::warn("quest_milestone_dropped reason=queue_full limit={}", QuestMilestoneWatch::MAX_QUEUED_ITEMS);
                break;
            default:
                break;
        }
    }

    void QuestMilestones::flush(const LoadSession& argSession, bool argFromTimer) {
        // A timer of an earlier load finds another session and takes nothing.
        QuestMilestoneWatch::Batch batch;
        {
            std::lock_guard lock(mutex);
            if (!session || *session != argSession) {
                return;
            }
            batch = state.takeBatch(argFromTimer);
        }
        if (batch.rearm) {
            afterQueue(argSession, QuestMilestoneWatch::Flush::StartTimer);
        }
        if (batch.items.empty()) {
            return;
        }
        GameTask::add(SKSE::GetTaskInterface(), [argSession, items = std::move(batch.items)]() mutable {
            get().sendLive(argSession, std::move(items), true);
        });
    }

    QuestMilestoneWatch::Header QuestMilestones::header(const LoadSession& argSession) {
        // gamets and gametm as the context events send them.
        QuestMilestoneWatch::Header result{argSession.playthroughId, argSession.sessionId, {}, SaveState::currentGamets(), ContextEvents::currentGametm()};
        std::lock_guard             lock(mutex);
        result.watchVersion = state.version();
        return result;
    }

    void QuestMilestones::sendLive(const LoadSession& argSession, std::vector<Item> argItems, bool argMayReread) {
        // The journal entry is read here, a frame or more after the stage was set, so the game has
        // written it to the quest log by then.
        if (!LoadEpoch::matches(argSession)) {
            return;
        }
        fillDetails(argItems);
        const auto fields = header(argSession);
        for (std::size_t first = 0; first < argItems.size(); first += QuestMilestoneWatch::LIVE_BATCH_ITEMS) {
            const auto        last = std::min(argItems.size(), first + QuestMilestoneWatch::LIVE_BATCH_ITEMS);
            std::vector<Item> batch(argItems.begin() + static_cast<std::ptrdiff_t>(first), argItems.begin() + static_cast<std::ptrdiff_t>(last));
            auto              body = QuestMilestoneWatch::liveBody(fields, batch);
            post({argSession, true, std::move(body), std::move(batch), argMayReread, true});
        }
    }

    void QuestMilestones::readWatch(const LoadSession& argSession, std::int64_t argGamets, const char* argReason) {
        // The ETag of the playthrough's last 200 is offered, so an unchanged watch costs a 304.
        ApiClient::Headers headers;
        {
            std::lock_guard lock(mutex);
            if (cached.watch && cached.playthroughId == argSession.playthroughId && !cached.etag.empty()) {
                headers.emplace_back("If-None-Match", cached.etag);
            }
        }
        // actor_limit tells the server how many watched actors this plugin accepts; without it the server keeps to
        // the older limit of 512 and leaves out the deaths of NPCs with an Oghma article.
        const auto path = std::format("{}?playthrough_id={}&gamets={}&actor_limit={}", WATCH_PATH, argSession.playthroughId, argGamets,
            QuestMilestoneWatch::MAX_WATCHED_ACTORS);
        const bool queued = ApiClient::get().get(path, [argSession, argReason](const ApiResponse& argResponse) {
            get().onWatchAnswer(argSession, argResponse, argReason);
        }, argSession.localEpoch, {}, std::move(headers));
        if (!queued) {
            spdlog::warn("quest_watch_not_read reason={} cause=not_queued", argReason);
        }
    }

    void QuestMilestones::rereadWatch(const LoadSession& argSession, const char* argReason) {
        // The current game time is read on the game thread.
        GameTask::add(SKSE::GetTaskInterface(), [argSession, argReason]() {
            if (LoadEpoch::matches(argSession)) {
                get().readWatch(argSession, SaveState::currentGamets(), argReason);
            }
        });
    }

    void QuestMilestones::onWatchAnswer(const LoadSession& argSession, const ApiResponse& argResponse, const char* argReason) {
        // 200 is parsed and cached, 304 uses the cached copy, inactive_playthrough installs an empty
        // watch so nothing is sent. Anything else leaves the watch as it was and is only logged.
        if (argResponse.withdrawn) {
            return;
        }
        std::optional<QuestMilestoneWatch::Watch> watch;
        if (argResponse.status == 200) {
            watch = QuestMilestoneWatch::parseWatch(argResponse.body);
            if (!watch) {
                spdlog::warn("quest_watch_invalid reason={} {}", argReason, Log::answer(argResponse.body));
                return;
            }
            std::lock_guard lock(mutex);
            cached = {argSession.playthroughId, argResponse.etag, argResponse.etag.empty() ? std::nullopt : watch};
        } else if (argResponse.status == 304) {
            std::lock_guard lock(mutex);
            if (cached.watch && cached.playthroughId == argSession.playthroughId) {
                watch = cached.watch;
            }
        } else if (argResponse.status == 409 && argResponse.body.is_object() && argResponse.body.contains("error") &&
                   argResponse.body["error"] == "inactive_playthrough") {
            watch = QuestMilestoneWatch::Watch{};
        }
        if (!watch) {
            spdlog::warn("quest_watch_not_read reason={} http_status={} error={} {}", argReason, argResponse.status, Log::shown(argResponse.error),
                Log::answer(argResponse.body));
            return;
        }
        spdlog::info("quest_watch_read reason={} http_status={} version={} enabled={}", argReason, argResponse.status, watch->version, watch->enabled);
        GameTask::add(SKSE::GetTaskInterface(), [argSession, watch = std::move(*watch)]() mutable {
            get().applyWatch(argSession, std::move(watch));
        });
    }

    void QuestMilestones::applyWatch(const LoadSession& argSession, QuestMilestoneWatch::Watch argWatch) {
        // 1. The watched forms are looked up once, here on the game thread.
        // 2. The first read after a load runs the snapshot, even when an earlier read of it failed.
        // 3. Live items answered watch_stale go out once more if the new watch still wants them.
        if (!LoadEpoch::matches(argSession)) {
            return;
        }
        std::size_t unresolved = 0;
        const auto  resolver = [&unresolved](FormKey& argForm, std::string* argEditorId, QuestMilestoneWatch::FormKind argKind) {
            const auto runtimeId = resolve(argForm, argEditorId, argKind);
            unresolved += runtimeId == 0 ? 1 : 0;
            return runtimeId;
        };
        const auto        quests = argWatch.quests.size();
        const auto        actors = argWatch.actors.size();
        const auto        holds = argWatch.holds.size();
        const auto        known = argWatch.knownStages.size() + argWatch.knownDeaths.size() + argWatch.knownHolds.size();
        bool              snapshot = false;
        std::vector<Item> resend;
        {
            std::lock_guard lock(mutex);
            if (!session || *session != argSession) {
                return;
            }
            state.install(std::move(argWatch), resolver);
            snapshot = snapshotPending && state.enabled();
            snapshotPending = false;
            resend = state.stillWanted(staleLive);
            staleLive.clear();
        }
        spdlog::info("quest_watch_installed quests={} actors={} holds={} known={} unresolved={} snapshot={} resend={}", quests, actors, holds, known,
            unresolved, snapshot, resend.size());
        if (snapshot) {
            sendSnapshot(argSession);
        }
        if (!resend.empty()) {
            sendLive(argSession, std::move(resend), false);
        }
    }

    void QuestMilestones::sendSnapshot(const LoadSession& argSession) {
        // Bounded by the watch limits: one GetStageDone per watched stage and one GetDeadCount per
        // watched actor, plus one quest log walk for the journal entries of what is new.
        const auto        started = std::chrono::steady_clock::now();
        std::vector<Item> candidates;
        {
            std::lock_guard lock(mutex);
            candidates = state.watchedItems();
        }
        std::vector<Item> done;
        for (const auto& item : candidates) {
            if (item.kind == QuestMilestoneWatch::Kind::QuestStage) {
                auto* quest = RE::TESForm::LookupByID<RE::TESQuest>(item.runtimeId);
                if (quest && stageDone(quest, item.stage)) {
                    done.push_back(item);
                }
            } else {
                auto* base = RE::TESForm::LookupByID<RE::TESNPC>(item.runtimeId);
                if (base && actorDead(base)) {
                    done.push_back(item);
                }
            }
        }
        QuestMilestoneWatch::Diff diff;
        {
            std::lock_guard lock(mutex);
            if (!session || *session != argSession) {
                return;
            }
            diff = state.diff(done);
        }
        fillDetails(diff.add);
        // Hold sides have no done check and are never removed: only the changes the game now shows are added.
        auto       holdChanges = readHoldChanges(argSession, true);
        const auto holdAdds = holdChanges.size();
        diff.add.insert(diff.add.end(), std::make_move_iterator(holdChanges.begin()), std::make_move_iterator(holdChanges.end()));
        // Each listed hold's sitting Jarl, the same way: only a Jarl that differs from the server's newest is added.
        auto       jarlChanges = readJarlChanges(argSession, true);
        const auto jarlAdds = jarlChanges.size();
        diff.add.insert(diff.add.end(), std::make_move_iterator(jarlChanges.begin()), std::make_move_iterator(jarlChanges.end()));
        // Houses owned and bounties, the same way.
        auto       playerChanges = readPlayerChanges(argSession, true);
        const auto playerAdds = playerChanges.size();
        diff.add.insert(diff.add.end(), std::make_move_iterator(playerChanges.begin()), std::make_move_iterator(playerChanges.end()));
        // A known stage of a quest the watch no longer lists has no editor ID yet; the loaded quest
        // gives it. One that is not loaded either cannot be named and is left out.
        std::size_t unnamed = 0;
        std::erase_if(diff.remove, [&unnamed](Item& argItem) {
            if (argItem.kind != QuestMilestoneWatch::Kind::QuestStage || !argItem.editorId.empty()) {
                return false;
            }
            resolve(argItem.form, &argItem.editorId, QuestMilestoneWatch::FormKind::Quest);
            unnamed += argItem.editorId.empty() ? 1 : 0;
            return argItem.editorId.empty();
        });
        bool mayReread = true;
        {
            std::lock_guard lock(mutex);
            state.markKnown(diff.add);
            mayReread = snapshotMayReread;
        }
        const auto elapsedUs = std::chrono::duration_cast<std::chrono::microseconds>(std::chrono::steady_clock::now() - started).count();
        spdlog::info("quest_milestone_snapshot checked={} done={} add={} holds={} jarls={} player={} remove={} unnamed={} us={}", candidates.size(),
            done.size(), diff.add.size(), holdAdds, jarlAdds, playerAdds, diff.remove.size(), unnamed, elapsedUs);
        if (diff.add.empty() && diff.remove.empty()) {
            return;
        }
        for (auto& body : QuestMilestoneWatch::snapshotBodies(header(argSession), diff.add, diff.remove)) {
            post({argSession, false, std::move(body), {}, mayReread, true});
        }
    }

    std::vector<QuestMilestones::Item> QuestMilestones::readHoldChanges(const LoadSession& argSession, bool argSnapshot) {
        // At most MAX_WATCHED_HOLDS locations, two condition checks each. Without the war keyword (a game
        // without the Civil War) nothing is read or reported.
        std::vector<Item> holds;
        {
            std::lock_guard lock(mutex);
            if (!session || *session != argSession) {
                return {};
            }
            holds = state.watchedHolds();
        }
        if (holds.empty()) {
            return {};
        }
        auto* keyword = RE::TESForm::LookupByEditorID<RE::BGSKeyword>(CW_OWNER_KEYWORD);
        if (!keyword) {
            spdlog::warn("quest_milestone_holds_skipped reason=no_cwowner_keyword");
            return {};
        }
        std::vector<QuestMilestoneWatch::HoldReading> readings;
        for (std::size_t index = 0; index < holds.size(); ++index) {
            auto* location = holds[index].runtimeId != 0 ? RE::TESForm::LookupByID<RE::BGSLocation>(holds[index].runtimeId) : nullptr;
            if (location) {
                readings.push_back({index, holdOwner(location, keyword)});
            }
        }
        std::lock_guard lock(mutex);
        if (!session || *session != argSession) {
            return {};
        }
        return state.acceptHolds(readings, argSnapshot);
    }

    std::vector<QuestMilestones::Item> QuestMilestones::readJarlChanges(const LoadSession& argSession, bool argSnapshot) {
        // At most MAX_WATCHED_HOLDS x MAX_JARL_CANDIDATES actor checks. A hold none of whose candidates is loaded is
        // not read (a mod removed them), so it is never reported as having no Jarl.
        std::vector<QuestMilestoneWatch::JarlProbe> probes;
        std::uint32_t                               factionId = 0;
        {
            std::lock_guard lock(mutex);
            if (!session || *session != argSession) {
                return {};
            }
            probes = state.jarlProbes();
            factionId = state.jarlFactionId();
        }
        auto* faction = factionId != 0 ? RE::TESForm::LookupByID<RE::TESFaction>(factionId) : nullptr;
        if (probes.empty() || !faction) {
            return {};
        }
        std::vector<QuestMilestoneWatch::JarlReading> readings;
        for (const auto& probe : probes) {
            bool                       loaded = false;
            std::optional<std::size_t> sitting;
            for (std::size_t index = 0; index < probe.candidates.size() && !sitting; ++index) {
                auto* actor = probe.candidates[index] != 0 ? RE::TESForm::LookupByID<RE::Actor>(probe.candidates[index]) : nullptr;
                loaded = loaded || actor != nullptr;
                if (actor && !actor->IsDead() && inFaction(actor, faction)) {
                    sitting = index;
                }
            }
            if (loaded) {
                readings.push_back({probe.index, sitting});
            }
        }
        std::lock_guard lock(mutex);
        if (!session || *session != argSession) {
            return {};
        }
        return state.acceptJarls(readings, argSnapshot);
    }

    std::vector<QuestMilestones::Item> QuestMilestones::readPlayerChanges(const LoadSession& argSession, bool argSnapshot) {
        // At most MAX_WATCHED_HOUSES cell owner reads and MAX_WATCHED_HOLDS crime gold reads. A house counts as owned
        // when its cell's owner is PlayerFaction (the city houses) or the player (Severin Manor).
        std::vector<std::uint32_t> cells;
        std::vector<std::uint32_t> factions;
        {
            std::lock_guard lock(mutex);
            if (!session || *session != argSession) {
                return {};
            }
            cells = state.houseCells();
            factions = state.bountyFactions();
        }
        auto*       player = RE::PlayerCharacter::GetSingleton();
        const auto* playerBase = player ? player->GetActorBase() : nullptr;
        std::vector<std::size_t> owned;
        for (std::size_t index = 0; index < cells.size(); ++index) {
            auto*       cell = cells[index] != 0 ? RE::TESForm::LookupByID<RE::TESObjectCELL>(cells[index]) : nullptr;
            const auto* owner = cell ? cell->GetOwner() : nullptr;
            if (owner && (owner->GetFormID() == PLAYER_FACTION_ID || owner == playerBase)) {
                owned.push_back(index);
            }
        }
        std::vector<QuestMilestoneWatch::BountyReading> bounties;
        for (std::size_t index = 0; index < factions.size(); ++index) {
            auto* faction = factions[index] != 0 ? RE::TESForm::LookupByID<RE::TESFaction>(factions[index]) : nullptr;
            if (faction) {
                bounties.push_back({index, std::max<std::int64_t>(0, faction->GetCrimeGold())});
            }
        }
        std::lock_guard lock(mutex);
        if (!session || *session != argSession) {
            return {};
        }
        auto items = state.acceptHouses(owned);
        auto changed = state.acceptBounties(bounties, argSnapshot);
        items.insert(items.end(), std::make_move_iterator(changed.begin()), std::make_move_iterator(changed.end()));
        return items;
    }

    void QuestMilestones::onPlayerLocationSettled() {
        // A house is bought and a bounty earned or paid while the player is somewhere; the next settled location
        // after it reads them. Nothing is read before the load's watch is installed.
        LoadSession current;
        {
            std::lock_guard lock(mutex);
            if (!session || !LoadEpoch::isReady(session->localEpoch) || !state.enabled()) {
                return;
            }
            current = *session;
        }
        auto changes = readPlayerChanges(current, false);
        if (changes.empty()) {
            return;
        }
        for (const auto& item : changes) {
            spdlog::info("quest_milestone_player kind={} subject={} bounty={}", item.kind == QuestMilestoneWatch::Kind::HouseOwned ? "house" : "bounty",
                item.editorId, item.bounty);
        }
        sendLive(current, std::move(changes), true);
    }

    void QuestMilestones::scheduleHoldCheck(const LoadSession& argSession) {
        // Called under the mutex. One waiting check covers every probe stage of its load set before it runs.
        if (holdCheckPending && *holdCheckPending == argSession) {
            return;
        }
        holdCheckPending = argSession;
        std::thread([argSession]() {
            std::this_thread::sleep_for(HOLD_CHECK_DELAY);
            GameTask::add(SKSE::GetTaskInterface(), [argSession]() {
                get().checkHolds(argSession);
            });
        }).detach();
    }

    void QuestMilestones::checkHolds(const LoadSession& argSession) {
        // The wait is cleared first, so a probe stage during the read schedules the next check. A check of
        // an earlier load reads nothing and leaves a later load's wait alone.
        {
            std::lock_guard lock(mutex);
            if (holdCheckPending && *holdCheckPending == argSession) {
                holdCheckPending.reset();
            }
        }
        if (!LoadEpoch::matches(argSession)) {
            return;
        }
        // The war's scripts swap a hold's Jarl in the same stages that change its side, so both are read here.
        auto changes = readHoldChanges(argSession, false);
        auto jarls = readJarlChanges(argSession, false);
        changes.insert(changes.end(), std::make_move_iterator(jarls.begin()), std::make_move_iterator(jarls.end()));
        auto player = readPlayerChanges(argSession, false);
        changes.insert(changes.end(), std::make_move_iterator(player.begin()), std::make_move_iterator(player.end()));
        if (changes.empty()) {
            spdlog::debug("quest_milestone_hold_check changes=0");
            return;
        }
        for (const auto& item : changes) {
            if (item.kind == QuestMilestoneWatch::Kind::HoldJarl) {
                spdlog::info("quest_milestone_jarl hold={} jarl={}", item.editorId, item.jarl ? item.jarl->formId() : std::string("none"));
            } else if (item.kind != QuestMilestoneWatch::Kind::HoldOwner) {
                spdlog::info("quest_milestone_player subject={} bounty={}", item.editorId, item.bounty);
            } else {
                spdlog::info("quest_milestone_hold hold={} owner={}", item.editorId, QuestMilestoneWatch::ownerName(item.stage));
            }
        }
        sendLive(argSession, std::move(changes), true);
    }

    void QuestMilestones::post(Sent argSent) {
        // Queued with the load's epoch, so a load before it is sent withdraws it.
        const auto epoch = argSent.session.localEpoch;
        auto       body = argSent.body;
        const auto kind = argSent.live ? "live" : "snapshot";
        const bool queued = ApiClient::get().post(PROGRESS_PATH, std::move(body), [sent = std::move(argSent)](const ApiResponse& argResponse) {
            get().onProgressAnswer(sent, argResponse);
        }, epoch);
        if (!queued) {
            spdlog::warn("quest_milestone_not_sent type={} reason=not_queued", kind);
        }
    }

    void QuestMilestones::onProgressAnswer(const Sent& argSent, const ApiResponse& argResponse) {
        // Every answer is logged once. watch_stale re-reads the watch and resends once; 503 waits 5 s
        // and retries once; everything else ends here, and the next load's snapshot repairs a loss.
        if (argResponse.withdrawn) {
            return;
        }
        const auto  kind = argSent.live ? "live" : "snapshot";
        const auto  reply = QuestMilestoneWatch::classify(argResponse.status, argResponse.body);
        const auto  body = argResponse.body.is_object() ? argResponse.body : nlohmann::json::object();
        const auto  count = [&body](const char* argKey) {
            const auto field = body.find(argKey);
            return field != body.end() && field->is_number_integer() ? field->get<std::int64_t>() : std::int64_t{0};
        };
        switch (reply) {
            case QuestMilestoneWatch::Reply::Accepted:
                spdlog::info("quest_milestone_sent type={} items={} inserted={} appended={} removed={} dropped={}", kind, argSent.items.size(),
                    count("inserted"), count("appended"), count("removed"), count("dropped"));
                return;
            case QuestMilestoneWatch::Reply::Drop:
                spdlog::info("quest_milestone_dropped type={} {}", kind, Log::answer(body));
                return;
            case QuestMilestoneWatch::Reply::RereadAndResend: {
                if (!argSent.mayReread) {
                    spdlog::warn("quest_milestone_dropped type={} reason=watch_stale_again", kind);
                    return;
                }
                {
                    std::lock_guard lock(mutex);
                    if (!session || *session != argSent.session) {
                        return;
                    }
                    if (argSent.live) {
                        for (const auto& item : argSent.items) {
                            if (staleLive.size() < MAX_STALE_ITEMS) {
                                staleLive.push_back(item);
                            }
                        }
                    } else {
                        snapshotPending = true;
                        snapshotMayReread = false;
                    }
                }
                spdlog::info("quest_milestone_watch_stale type={} items={}", kind, argSent.items.size());
                rereadWatch(argSent.session, "watch_stale");
                return;
            }
            case QuestMilestoneWatch::Reply::RetryLater: {
                if (!argSent.mayRetry) {
                    spdlog::warn("quest_milestone_dropped type={} reason=unavailable_again", kind);
                    return;
                }
                spdlog::info("quest_milestone_retry type={} delay_s=5", kind);
                std::thread([sent = argSent]() mutable {
                    std::this_thread::sleep_for(RETRY_DELAY);
                    if (!LoadEpoch::matches(sent.session)) {
                        return;
                    }
                    sent.mayRetry = false;
                    get().post(std::move(sent));
                }).detach();
                return;
            }
            default:
                spdlog::warn("quest_milestone_failed type={} http_status={} error={} {}", kind, argResponse.status, Log::shown(argResponse.error),
                    Log::answer(body));
                return;
        }
    }
}
