// Save timeline, playthrough ID and load session. See SaveState.h.

#include "features/saves/SaveState.h"
#include "features/books/PhysicalDiaries.h"
#include "features/quests/VanillaQuestDialogue.h"
#include "features/speech/SilentLineVoice.h"
#include "skyrim/GameTask.h"

#include "core/LoadEpoch.h"
#include "core/Log.h"
#include "core/Text.h"
#include "core/Uuid.h"
#include "features/bgl/BglDrive.h"
#include "features/bgl/BglMerchantRestock.h"
#include "features/bgl/BglRoster.h"
#include "features/context/VanillaDialogue.h"
#include "features/narrator/NarratorCheckpoint.h"
#include "features/orders/CompanionOrders.h"
#include "features/narrator/NarratorDialogue.h"
#include "features/npcs/NpcTravel.h"
#include "features/npcs/ObjectNpcs.h"
#include "features/quests/QuestMilestones.h"
#include "features/quests/QuestAssets.h"
#include "features/npcs/CharacterCreator.h"
#include "features/quests/QuestProgress.h"
#include "features/saves/RollbackPrompt.h"
#include "features/speech/VanillaVoiceMute.h"
#include "net/ApiClient.h"
#include "skyrim/Papyrus.h"
#include "skyrim/QuestJournal.h"

#include <array>
#include <cmath>
#include <limits>
#include <string_view>

namespace chim {
    namespace {
        // The SKSE save name carried by kSaveGame and kPreLoadGame: argLength bytes, cut at the first
        // NUL if one comes earlier. Empty when SKSE sent none.
        std::string saveFileName(const void* argData, std::uint32_t argLength) {
            if (!argData || argLength == 0) {
                return {};
            }
            std::string_view name(static_cast<const char*>(argData), argLength);
            if (const auto end = name.find('\0'); end != std::string_view::npos) {
                name = name.substr(0, end);
            }
            return std::string(name);
        }

        // The display name of where the player stands: the current location ("Whiterun"), else the
        // cell's name (named interiors), else the worldspace's. Empty when none has a name.
        std::string locationName(RE::PlayerCharacter& argPlayer) {
            if (const auto* location = argPlayer.GetCurrentLocation()) {
                if (auto name = Text::from(location->GetName()); !name.empty()) {
                    return name;
                }
            }
            if (const auto* cell = argPlayer.GetParentCell()) {
                if (auto name = Text::from(cell->GetName()); !name.empty()) {
                    return name;
                }
            }
            if (const auto* worldspace = argPlayer.GetWorldspace()) {
                return Text::from(worldspace->GetName());
            }
            return {};
        }
    }

    bool SaveState::install() {
        // SKSE calls these on the main thread: onSave while writing a save, onRevert before a load
        // or a new game, and onLoad for each record of the loaded save's co-save.
        auto* serialization = SKSE::GetSerializationInterface();
        if (!serialization) {
            spdlog::error("save_state_disabled reason=no_serialization_interface");
            return false;
        }
        serialization->SetUniqueID(COSAVE_ID);
        serialization->SetSaveCallback(onSave);
        serialization->SetLoadCallback(onLoad);
        serialization->SetRevertCallback(onRevert);
        NarratorCheckpoint::enableSerialization();
        QuestProgress::enableSerialization();
        return true;
    }

    void SaveState::setReadyHandler(std::function<void()> argHandler) {
        // Set once at start-up, before any game loads.
        readyHandler = std::move(argHandler);
    }

    void SaveState::invalidate(const char* argReason) {
        // Order matters: ready ends and the session is cleared before the epoch moves, and the epoch
        // moves before queued requests are withdrawn, so the API worker can never send old work under
        // the new epoch and no reader pairs the new epoch with the old session. The last epoch is never
        // played: it still withdraws the old game's work, then latches, so the counter never wraps.
        NarratorCheckpoint::invalidate();
        QuestProgress::invalidate();
        LoadEpoch::readyEpoch = 0;
        {
            std::lock_guard lock(LoadEpoch::sessionMutex);
            LoadEpoch::readySession = {};
        }
        if (epochUnused || epochExhausted) {
            return;
        }
        const auto next = LoadEpoch::latest.load() + 1;
        LoadEpoch::latest = next;
        epochUnused = true;
        if (next == TERMINAL_EPOCH) {
            epochExhausted = true;
            spdlog::critical("save_state_epoch_exhausted epoch={}", next);
        }
        ApiClient::get().withdrawStale();
        if (endingHandler) {
            endingHandler();
        }
        spdlog::info("load_epoch_started epoch={} reason={}", next, argReason);
    }

    void SaveState::setEndingHandler(std::function<void()> argHandler) {
        // Installed once with the other game-event handlers, before a save can load.
        endingHandler = std::move(argHandler);
    }

    void SaveState::noteSaveFile(const void* argData, std::uint32_t argLength) {
        // kSaveGame comes right before the co-save callback of the same save.
        pendingSaveFile = saveFileName(argData, argLength);
    }

    void SaveState::noteLoadFile(const void* argData, std::uint32_t argLength) {
        // kPreLoadGame comes before onRevert and onLoad; onRevert leaves this name alone.
        loadingSaveFile = saveFileName(argData, argLength);
    }

    void SaveState::onNewGame() {
        // The server notices a new playthrough at its first save or load; a save/created right away
        // is the earliest point the game allows.
        invalidate("new_game");
        NarratorCheckpoint::reset();
        QuestProgress::reset();
        currentPlaythroughId = Uuid::random();
        spdlog::info("playthrough_created playthrough_id={}", currentPlaythroughId);
        activate(true, currentGamets());
    }

    void SaveState::onGameLoaded() {
        // onLoad already ran for this save. Without a stored ID the save predates this feature, so
        // it starts a playthrough; its gamets is then unknown and the current time is sent. The ID
        // comes from the save file name, so loading the same such save again, even after the game
        // restarts, keeps one playthrough instead of making a new one each time. Without a file name
        // there is nothing to match, and a random UUID is made.
        if (currentPlaythroughId.empty()) {
            if (loadingSaveFile.empty()) {
                currentPlaythroughId = Uuid::random();
            } else {
                currentPlaythroughId = Uuid::fromName("chim-save:" + loadingSaveFile);
            }
            spdlog::info("playthrough_from_save playthrough_id={} reason=save_without_state save_file=\"{}\"", currentPlaythroughId,
                Text::limit(loadingSaveFile, SAVE_FILE_BYTES));
        }
        activate(false, loadedGamets >= 0 ? loadedGamets : currentGamets());
    }

    void SaveState::activate(bool argNewGame, std::int64_t argGamets) {
        // 1. An epoch carries one session only: an epoch already used gets a new one first, so its
        //    work and results can never be taken for the new session's.
        // 2. save/created or save/loaded is queued before anything of the new session, and ApiClient
        //    sends in order, so the server switches its timeline before the manifest and npc.add.
        // 3. The session is stored, then ready is published, then the ready handler runs. Nothing
        //    waits for the server's answer; a failed save message is only logged.
        if (!epochUnused) {
            invalidate("reactivate");
        }
        if (epochExhausted) {
            spdlog::critical("save_state_session_refused reason=epoch_exhausted");
            return;
        }
        epochUnused = false;
        const auto epoch = LoadEpoch::current();
        const auto sessionId = Uuid::random();
        QuestProgress::bind({epoch, sessionId, currentPlaythroughId});
        // Before save/loaded is queued, so its answer always finds this session: quest milestones forget
        // the old game and read their watch once the server answers it.
        QuestMilestones::get().onLoadStarted({epoch, sessionId, currentPlaythroughId});
        // A new game has no player object: the character is only named, and its race chosen, in
        // character creation, so the first save after that carries them. No save exists yet, so the
        // server is told not to record a save point.
        if (argNewGame) {
            post(CREATED_PATH, "save.created", argGamets, sessionId, epoch, nlohmann::json::object(), true);
        } else {
            post(LOADED_PATH, "save.loaded", argGamets, sessionId, epoch, readPlayer(loadingSaveFile));
        }
        {
            std::lock_guard lock(LoadEpoch::sessionMutex);
            LoadEpoch::readySession = {epoch, sessionId, currentPlaythroughId};
        }
        LoadEpoch::readyEpoch = epoch;
        spdlog::info("load_session_started epoch={} session_id={} playthrough_id={} gamets={}", epoch, sessionId, currentPlaythroughId, argGamets);
        NarratorCheckpoint::bind({epoch, sessionId, currentPlaythroughId});
        // A load forgets the old game's vanilla quest runs and links, and reads the server's switches
        // again, after save/loaded.
        VanillaQuestDialogue::get().onLoadStarted();
        SilentLineVoice::get().onLoadStarted();
        VanillaQuestDialogue::get().refreshSettings("load");
        if (readyHandler) {
            readyHandler();
        }
        // Skyrim can still hold the previous game's counters during new-game setup.
        // Capture a new playthrough on its first save instead.
        if (!argNewGame) {
            Papyrus::captureSkyrimStats();
        }
    }

    bool SaveState::isTimelineReady() {
        // The published epoch; only SaveState writes it.
        return LoadEpoch::ready() != 0;
    }

    const std::string& SaveState::playthroughId() {
        // Plain read; only the main thread writes and reads it.
        return currentPlaythroughId;
    }

    std::int64_t SaveState::currentGamets() {
        // GameDaysPassed is a float of days; rounding gives a stable integer for the same moment.
        const auto* calendar = RE::Calendar::GetSingleton();
        if (!calendar) {
            return 0;
        }
        return std::llround(static_cast<double>(calendar->GetCurrentGameTime()) * GAMETS_PER_DAY);
    }

    std::optional<std::int64_t> SaveState::exactGamets() {
        // GetCurrentGameTime answers 1 day when GameDaysPassed is missing, so the global itself is
        // checked. A usable day count is then converted by currentGamets(), which stays the save clock.
        const auto* calendar = RE::Calendar::GetSingleton();
        if (!calendar || !calendar->gameDaysPassed) {
            return std::nullopt;
        }
        const auto days = static_cast<double>(calendar->gameDaysPassed->value);
        if (!std::isfinite(days) || days < 0.0 || days * GAMETS_PER_DAY >= static_cast<double>(std::numeric_limits<std::int64_t>::max())) {
            return std::nullopt;
        }
        return currentGamets();
    }

    nlohmann::json SaveState::readPlayer(const std::string& argSaveFile) {
        // Runs from kPostLoadGame (the loaded save's player data is in place) and from the co-save
        // save callback, both on the game thread. Only plain UTF-8 text is sent; anything else, an
        // empty value or a level outside 1-1000 leaves its key out. Nothing is cached.
        auto player = nlohmann::json::object();
        const auto addText = [&player](const char* argKey, std::string argText, std::size_t argLimit) {
            argText = Text::limit(std::move(argText), argLimit);
            if (QuestJournal::isPlainText(argText, argLimit)) {
                player[argKey] = std::move(argText);
            }
        };
        if (auto* character = RE::PlayerCharacter::GetSingleton()) {
            addText("name", Text::from(character->GetDisplayFullName()), PLAYER_NAME_BYTES);
            const auto* race = character->GetRace();
            if (race) {
                addText("race", Text::from(race->GetName()), PLAYER_RACE_BYTES);
            }
            // The player's voice type: the race's default for the player's sex, as the game picks for an NPC without
            // its own. The Player record's own voice type is not used: Skyrim.esm sets it to MaleEvenToned whatever the
            // race and sex. When the race, the sex or its default voice cannot be read, DEFAULT_PLAYER_VOICE_TYPE is
            // sent. Lowercase editor ID; the server uses it as the player's voice while Voice ID is blank.
            std::string voiceName;
            const auto* base = character->GetActorBase();
            const auto  sex = base ? base->GetSex() : RE::SEX::kNone;
            if (race && (sex == RE::SEX::kMale || sex == RE::SEX::kFemale)) {
                if (const auto* voice = race->defaultVoiceTypes[sex]) {
                    voiceName = Text::from(voice->GetFormEditorID());
                    std::transform(voiceName.begin(), voiceName.end(), voiceName.begin(), [](unsigned char argChar) { return static_cast<char>(std::tolower(argChar)); });
                }
            }
            if (!QuestJournal::isPlainText(voiceName, PLAYER_VOICE_TYPE_BYTES) || voiceName.empty()) {
                spdlog::info("player_voice_type_fallback race={} sex={} voice_type={}", race != nullptr, static_cast<std::uint32_t>(sex), DEFAULT_PLAYER_VOICE_TYPE);
                voiceName = DEFAULT_PLAYER_VOICE_TYPE;
            }
            addText("voice_type", std::move(voiceName), PLAYER_VOICE_TYPE_BYTES);
            if (const auto level = character->GetLevel(); level >= 1 && level <= PLAYER_LEVEL_MAX) {
                player["level"] = level;
            }
            addText("location", locationName(*character), PLAYER_LOCATION_BYTES);
        }
        addText("save_file", argSaveFile, SAVE_FILE_BYTES);
        return player;
    }

    void SaveState::onSave(SKSE::SerializationInterface* argInterface) {
        const auto narrator = NarratorCheckpoint::snapshot();
        const auto quests = QuestProgress::snapshot();
        // The gamets written here is the exact value sent with save/created, because save/loaded
        // must send it back unchanged when this save is loaded. The save exists on disk whatever load
        // comes next, so its save/created is never withdrawn; it carries the session it was made in.
        // After the last epoch the co-save is still written, but the server is no longer told.
        if (currentPlaythroughId.empty()) {
            currentPlaythroughId = Uuid::random();
            spdlog::info("playthrough_created playthrough_id={} reason=first_save", currentPlaythroughId);
        }
        const auto gamets = currentGamets();
        std::array<char, 36> id{};
        currentPlaythroughId.copy(id.data(), id.size());
        if (!argInterface->OpenRecord(RECORD_TYPE, RECORD_VERSION) || !argInterface->WriteRecordData(id.data(), static_cast<std::uint32_t>(id.size())) ||
            !argInterface->WriteRecordData(&gamets, sizeof(gamets))) {
            spdlog::error("save_state_write_failed playthrough_id={}", currentPlaythroughId);
        }
        NarratorCheckpoint::write(*argInterface, narrator);
        QuestProgress::write(*argInterface, quests);
        QuestAssets::write(*argInterface);
        CharacterCreator::write(*argInterface);
        VanillaVoiceMute::write(*argInterface);
        BglRoster::write(*argInterface);
        BglMerchantRestock::write(*argInterface);
        PhysicalDiaries::write(*argInterface);
        // Slots have fixed numbers across loads. Old saves only have manually driven slots.
        const auto automatic = BglDrive::get().automaticSlots;
        if (automatic && (!argInterface->OpenRecord(BglDrive::AUTO_RECORD, 1) ||
            !argInterface->WriteRecordData(&automatic, sizeof(automatic)))) {
            spdlog::error("bgl_auto_slots_write_failed");
        }
        NpcTravel::write(*argInterface);
        ObjectNpcs::write(*argInterface);
        VanillaDialogue::write(*argInterface);
        CompanionOrders::get().write(*argInterface);
        if (epochExhausted) {
            spdlog::warn("save_state_save_unsynchronized gamets={} reason=epoch_exhausted", gamets);
            return;
        }
        // The save name was noted by kSaveGame just before this callback; it belongs to this save only.
        auto player = readPlayer(pendingSaveFile);
        pendingSaveFile.clear();
        const auto session = LoadEpoch::sessionOf(LoadEpoch::ready());
        post(CREATED_PATH, "save.created", gamets, session ? session->sessionId : std::string(), 0, std::move(player));
        if (auto* tasks = SKSE::GetTaskInterface(); session && tasks) {
            GameTask::add(tasks, [epoch = session->localEpoch]() {
                if (LoadEpoch::isReady(epoch)) {
                    Papyrus::captureSkyrimStats();
                }
            });
        }
    }

    void SaveState::onLoad(SKSE::SerializationInterface* argInterface) {
        // Reads the legacy save and feature checkpoint records. Other types or versions are skipped, so a newer
        // record version never crashes an older plugin.
        std::uint32_t type = 0;
        std::uint32_t version = 0;
        std::uint32_t length = 0;
        while (argInterface->GetNextRecordInfo(type, version, length)) {
            if (type == NarratorCheckpoint::RECORD_TYPE) {
                NarratorCheckpoint::read(*argInterface, version, length);
                continue;
            }
            if (type == QuestProgress::RECORD_TYPE) {
                QuestProgress::read(*argInterface, version, length);
                continue;
            }
            if (type == CharacterCreator::RECORD_TYPE) {
                CharacterCreator::read(*argInterface, version, length);
                continue;
            }
            if (type == QuestAssets::RECORD_TYPE) {
                QuestAssets::read(*argInterface, version, length);
                continue;
            }
            if (type == VanillaVoiceMute::RECORD_TYPE) {
                VanillaVoiceMute::read(*argInterface, version, length);
                continue;
            }
            if (type == BglDrive::AUTO_RECORD) {
                std::uint32_t automatic = 0;
                if (version == 1 && length == sizeof(automatic) &&
                    argInterface->ReadRecordData(&automatic, sizeof(automatic)) == sizeof(automatic)) {
                    BglDrive::get().automaticSlots = automatic;
                } else {
                    spdlog::warn("bgl_auto_slots_record_invalid");
                }
                continue;
            }
            if (type == PhysicalDiaries::RECORD_TYPE) {
                PhysicalDiaries::read(*argInterface, version, length);
                continue;
            }
            if (type == BglRoster::RECORD_TYPE) {
                BglRoster::read(*argInterface, version, length);
                continue;
            }
            if (type == BglMerchantRestock::RECORD_TYPE) {
                BglMerchantRestock::read(*argInterface, version, length);
                continue;
            }
            if (type == NpcTravel::RECORD_TYPE) {
                NpcTravel::read(*argInterface, version, length);
                continue;
            }
            if (type == ObjectNpcs::RECORD_TYPE) {
                ObjectNpcs::read(*argInterface, version, length);
                continue;
            }
            if (type == VanillaDialogue::RECORD_TYPE) {
                VanillaDialogue::read(*argInterface, version, length);
                continue;
            }
            if (type == CompanionOrders::RECORD_TYPE) {
                CompanionOrders::get().read(*argInterface, version, length);
                continue;
            }
            if (type != RECORD_TYPE || version != RECORD_VERSION) {
                spdlog::warn("save_state_record_skipped type={:08X} version={}", type, version);
                continue;
            }
            std::array<char, 36> id{};
            std::int64_t         gamets = -1;
            if (argInterface->ReadRecordData(id.data(), static_cast<std::uint32_t>(id.size())) != id.size() ||
                argInterface->ReadRecordData(&gamets, sizeof(gamets)) != sizeof(gamets)) {
                spdlog::error("save_state_read_failed");
                continue;
            }
            currentPlaythroughId.assign(id.data(), id.size());
            loadedGamets = gamets;
            spdlog::info("save_state_loaded playthrough_id={} gamets={}", currentPlaythroughId, loadedGamets);
        }
    }

    void SaveState::onRevert(SKSE::SerializationInterface*) {
        // The previous game is gone. kPreLoadGame or kNewGame normally started the epoch already, in
        // which case this keeps it.
        invalidate("revert");
        NarratorCheckpoint::reset();
        QuestProgress::reset();
        QuestAssets::reset();
        CharacterCreator::reset();
        BglRoster::reset();
        BglMerchantRestock::reset();
        PhysicalDiaries::reset();
        BglDrive::get().automaticSlots = 0;
        NpcTravel::reset();
        ObjectNpcs::reset();
        VanillaDialogue::reset();
        CompanionOrders::get().resetSaved();
        currentPlaythroughId.clear();
        loadedGamets = -1;
    }

    void SaveState::resendFailedActivation() {
        std::optional<FailedActivation> failed;
        {
            std::lock_guard lock(failedActivationMutex);
            failed.swap(failedActivation);
        }
        if (!failed) {
            return;
        }
        // Only the game that is still being played: a newer load or new game already sent its own.
        const auto ready = LoadEpoch::sessionOf(LoadEpoch::ready());
        if (!ready || ready->localEpoch != failed->originEpoch || ready->sessionId != failed->sessionId ||
            ready->playthroughId != currentPlaythroughId) {
            spdlog::info("save_state_resend_skipped path={} session_id={} reason=session_ended", failed->path, Log::shown(failed->sessionId));
            return;
        }
        spdlog::info("save_state_resend path={} session_id={}", failed->path, Log::shown(failed->sessionId));
        post(failed->path, failed->type, failed->gamets, failed->sessionId, failed->originEpoch, std::move(failed->player), failed->newGame);
    }

    void SaveState::post(const char* argPath, const char* argType, std::int64_t argGamets, const std::string& argSessionId, std::uint64_t argOriginEpoch,
        nlohmann::json argPlayer, bool argNewGame) {
        // A plain message: the server answers once its data matches the save, but nothing here waits
        // for or retries that answer. ApiClient sends in order, so requests queued after this one reach
        // the server after it.
        nlohmann::json body = {{"type", argType}, {"playthrough_id", currentPlaythroughId}, {"gamets", argGamets}};
        if (!argSessionId.empty()) {
            body["session_id"] = argSessionId;
        }
        if (argNewGame) {
            body["new_game"] = true;
        }
        // An activating request keeps what it needs to be sent again if the server cannot be reached.
        std::optional<FailedActivation> retry;
        if (argOriginEpoch != 0) {
            retry = FailedActivation{argPath, argType, argGamets, argSessionId, argOriginEpoch, argPlayer, argNewGame};
        }
        const auto playerKeys = argPlayer.size();
        if (!argPlayer.empty()) {
            body["player"] = std::move(argPlayer);
        }
        const std::string path = argPath;
        const LoadSession postedSession{argOriginEpoch, argSessionId, currentPlaythroughId};
        const auto sessionId = argSessionId;
        // A later save/created is never withdrawn (epoch 0), but a rollback question it brings back is
        // only asked in the game it was made in.
        const LoadSession promptSession{argOriginEpoch != 0 ? argOriginEpoch : LoadEpoch::ready(), argSessionId, currentPlaythroughId};
        const bool queued = ApiClient::get().post(path, std::move(body), [path, sessionId, postedSession, promptSession, argGamets, retry](const ApiResponse& argResponse) {
            if (argResponse.withdrawn) {
                spdlog::info("save_state_withdrawn path={} session_id={}", path, Log::shown(sessionId));
            } else if (argResponse.status == 200) {
                // An archived rollback: the live data is already rewound; the player only decides
                // later whether the archive is kept. Absent on most answers.
                if (auto rollback = RollbackPrompt::parse(argResponse.body, promptSession)) {
                    RollbackPrompt::offer(std::move(*rollback));
                }
                // The activating save/created or save/loaded is the one narrator sync waits on. A later
                // save/created uses epoch 0 and does not open another sync.
                if (postedSession.localEpoch != 0) {
                    NarratorDialogue::onSaveServerReady(postedSession);
                    // The server now plays this save, so its quest watch can be read at the save's time.
                    QuestMilestones::get().onSaveServerReady(postedSession, argGamets);
                    if (path == LOADED_PATH && LoadEpoch::matches(postedSession)) {
                        spdlog::info("save_state_continuing_notice session_id={}", Log::shown(postedSession.sessionId));
                    }
                }
                spdlog::info("save_state_synchronized path={} session_id={} {}", path, Log::shown(sessionId), Log::answer(argResponse.body));
            } else {
                spdlog::error("save_state_failed path={} session_id={} status={} error_code={} {}", path, Log::shown(sessionId), argResponse.status,
                    Log::shown(argResponse.error), Log::answer(argResponse.body));
                // The server was down, so it never applied this: the next reconnect sends it again. An
                // answer the server did give (an error status) is not repeated.
                if (retry && !argResponse.connected) {
                    std::lock_guard lock(failedActivationMutex);
                    failedActivation = retry;
                }
            }
        }, argOriginEpoch);
        if (queued) {
            spdlog::info("save_state_queued path={} playthrough_id={} gamets={} session_id={} player_keys={}", path, currentPlaythroughId, argGamets,
                Log::shown(sessionId), playerKeys);
        } else {
            spdlog::error("save_state_not_queued path={} playthrough_id={} gamets={} session_id={}", path, currentPlaythroughId, argGamets,
                Log::shown(sessionId));
        }
    }
}
