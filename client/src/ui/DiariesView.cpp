// Native Diaries lifecycle and server reads. HTTP callbacks retain their original load, opening and
// request, so a response cannot populate another save, a later read or a reopened page.
#include "ui/DiariesView.h"
#include "audio/AudioManager.h"
#include "core/Config.h"
#include "core/Text.h"
#include "net/ApiClient.h"
#include "ui/BrowserView.h"
#include "features/vision/AutoPortraits.h"
#include "ui/MasterMenuView.h"
#include "ui/ViewSupport.h"
#ifndef UNICODE
#define UNICODE
#endif
#include <Windows.h>
#include "ui/PrismaUI_API.h"
#include <nlohmann/json.hpp>
#include <algorithm>
#include <array>
#include <condition_variable>
#include <functional>
#include <limits>
#include <mutex>
#include <stop_token>
#include <thread>
#include <string_view>
#include <utility>

namespace chim {
    namespace {
        // One worker for the process, with room for only the most recent selection.
        struct DiaryPlayer {
            std::mutex mutex;
            std::condition_variable wake;
            std::stop_source cancel;
            std::function<void()> pending;
            std::thread worker;

            // The game thread never waits for synthesis or for an audio buffer to finish.
            void run() {
                for (;;) {
                    std::unique_lock lock(mutex);
                    wake.wait(lock, [this]() { return static_cast<bool>(pending); });
                    auto job = std::exchange(pending, {});
                    lock.unlock();
                    job();
                }
            }
        };

        // Keep the worker alive through process exit to avoid joining during library unload.
        DiaryPlayer& diaryPlayer() {
            static auto* player = new DiaryPlayer();
            return *player;
        }

        constexpr auto READ_PATH = "/api/v1/context/diaries";
        // The kinds of entry the server writes; another value is refused as malformed.
        constexpr std::array<std::string_view, 4> PROVENANCES{"requested", "after_wait", "after_sleep", "background_life"};

        // Keep the SDK type out of the public header.
        PRISMA_UI_API::IVPrismaUI1* api(void* argPrisma) {
            return static_cast<PRISMA_UI_API::IVPrismaUI1*>(argPrisma);
        }

        // A whole number in argItem[argKey] between argMin and argMax, or false.
        bool readNumber(const nlohmann::json& argItem, const char* argKey, std::int64_t argMin, std::int64_t argMax, std::int64_t& argOut) {
            const auto found = argItem.find(argKey);
            if (found == argItem.end() || !found->is_number_integer()) {
                return false;
            }
            argOut = found->get<std::int64_t>();
            return argOut >= argMin && argOut <= argMax;
        }

        // A string in argItem[argKey], or false.
        bool readText(const nlohmann::json& argItem, const char* argKey, std::string& argOut) {
            const auto found = argItem.find(argKey);
            if (found == argItem.end() || !found->is_string()) {
                return false;
            }
            argOut = found->get<std::string>();
            return true;
        }
    }

    void DiariesView::init() {
        // No commands are registered when Prisma is unavailable.
        prisma = UiHost::request();
        if (!prisma) {
            return;
        }
        view = api(prisma)->CreateView("CHIM/diaries.html", [](PrismaView argView) {
            UiHost::scalePage(argView);
            const auto next = latestGeneration.fetch_add(1) + 1;
            UiHost::postFromPageCallback([next]() { onDomReady(next); });
        });
        if (!view || !api(prisma)->IsValid(view)) {
            view = 0;
            return;
        }
        api(prisma)->Hide(view);
        UiHost::onFocusLost(view, []() { close(); });
        api(prisma)->RegisterJSListener(view, "chimDiariesCommand", [](const char* argJson) {
            const auto page = latestGeneration.load();
            const auto epoch = LoadEpoch::ready();
            auto json = Text::from(argJson);
            if (json.size() <= MAX_COMMAND_LENGTH) {
                UiHost::postFromPageCallback([json = std::move(json), page, epoch]() { onCommand(json, page, epoch); });
            }
        });
        spdlog::info("diaries_view_created path=CHIM/diaries.html");
    }

    void DiariesView::onDomReady(std::uint64_t argGeneration) {
        // A newer DOM closes the old opening and requires its own page version answer.
        if (argGeneration <= generation || argGeneration != latestGeneration.load()) {
            return;
        }
        close();
        generation = argGeneration;
        compatible = false;
        const auto check = "String(window.chimDiariesVersion) + '/" + std::to_string(generation) + "'";
        api(prisma)->Invoke(view, check.c_str(), [](const char* argResult) {
            UiHost::postFromPageCallback([result = Text::from(argResult)]() {
                const auto expected = std::string(PAGE_VERSION) + "/" + std::to_string(generation);
                if (generation == latestGeneration.load() && (result == expected || result == "\"" + expected + "\"")) {
                    compatible = true;
                }
            });
        });
    }

    void DiariesView::openFromMenu() {
        // A failed handoff stays closed; it never restores the parent or steals another owner's focus.
        if (!MasterMenuView::releaseFocus()) {
            return;
        }
        UiHost::openWhenReady(view, []() { return compatible && generation == latestGeneration.load(); },
            openReady);
    }

    void DiariesView::openReady() {
        // Recheck the opening conditions after the document has loaded.
        auto* ui = RE::UI::GetSingleton();
        if (!prisma || !view || !compatible || generation != latestGeneration.load() ||
            ViewSupport::isGameMenuBlocking() || (ui && ui->GameIsPaused()) || api(prisma)->HasAnyActiveFocus()) {
            RE::SendHUDMessage::ShowHUDMessage("Diaries are unavailable.", nullptr, false);
            return;
        }
        const auto current = LoadEpoch::sessionOf(LoadEpoch::ready());
        if (!current) {
            RE::SendHUDMessage::ShowHUDMessage("Load a game before opening Diaries.", nullptr, false);
            return;
        }
        session = *current;
        ++opening;
        isOpen = true;
        diarists.clear();
        sendState("loading");
        api(prisma)->Show(view);
        if (!api(prisma)->Focus(view, true, false)) {
            close();
            return;
        }
        readDiarists(++request);
    }

    void DiariesView::readDiarists(std::uint64_t argRequest) {
        stopEntry();
        bookEntries.clear();
        request = argRequest;
        const auto origin = session;
        const auto originOpening = opening;
        const auto originPage = generation;
        const auto body = nlohmann::json{{"type", "diary.diarists"}, {"playthrough_id", origin.playthroughId}, {"session_id", origin.sessionId}};
        const bool queued = ApiClient::get().post(READ_PATH, body,
            [origin, originOpening, argRequest, originPage](const ApiResponse& argResponse) {
                // No page calls or engine reads occur on the HTTP worker.
                const auto response = argResponse;
                ViewSupport::onGameThread([response, origin, originOpening, argRequest, originPage]() {
                    if (!isOpen || opening != originOpening || request != argRequest || generation != originPage ||
                        latestGeneration.load() != originPage || !LoadEpoch::matches(origin)) {
                        return;
                    }
                    const auto& data = response.body;
                    if (response.status != 200 || !data.is_object() || data.value("type", nlohmann::json()) != "diary.diarists" ||
                        data.value("playthrough_id", nlohmann::json()) != origin.playthroughId || !data.contains("diarists") ||
                        !data["diarists"].is_array() || data["diarists"].size() > MAX_DIARISTS) {
                        sendState("error");
                        return;
                    }
                    diarists.clear();
                    auto list = nlohmann::json::array();
                    for (const auto& item : data["diarists"]) {
                        std::int64_t id = 0, entries = 0;
                        std::string  name, latest;
                        if (!item.is_object() || !readNumber(item, "character_id", 1, 2147483647, id) ||
                            !readNumber(item, "entries", 0, 2147483647, entries) || !readText(item, "name", name) ||
                            !readText(item, "latest_date", latest)) {
                            sendState("error");
                            return;
                        }
                        diarists.insert(id);
                        list.push_back({{"id", id}, {"name", Text::limit(name, 128)}, {"livePortrait", BrowserView::livePortrait(item)},
                            {"portrait", BrowserView::portraitUrl(item)},
                            {"entries", entries}, {"latest", Text::limit(latest, 80)}});
                    }
                    sendState("ready", "diarists", list.dump(-1, ' ', false, nlohmann::json::error_handler_t::replace));
                });
            }, origin.localEpoch);
        if (!queued) {
            sendState("error");
        }
    }

    void DiariesView::readBook(std::uint64_t argRequest, std::int64_t argCharacter, std::int64_t argOffset) {
        stopEntry();
        bookEntries.clear();
        request = argRequest;
        const auto origin = session;
        const auto originOpening = opening;
        const auto originPage = generation;
        const auto body = nlohmann::json{{"type", "diary.book"}, {"playthrough_id", origin.playthroughId}, {"session_id", origin.sessionId},
            {"character_id", argCharacter}, {"offset", argOffset}};
        const bool queued = ApiClient::get().post(READ_PATH, body,
            [origin, originOpening, argRequest, originPage, argCharacter, argOffset](const ApiResponse& argResponse) {
                const auto response = argResponse;
                ViewSupport::onGameThread([response, origin, originOpening, argRequest, originPage, argCharacter, argOffset]() {
                    if (!isOpen || opening != originOpening || request != argRequest || generation != originPage ||
                        latestGeneration.load() != originPage || !LoadEpoch::matches(origin)) {
                        return;
                    }
                    const auto& data = response.body;
                    if (response.status != 200 || !data.is_object() || data.value("type", nlohmann::json()) != "diary.book" ||
                        data.value("playthrough_id", nlohmann::json()) != origin.playthroughId ||
                        data.value("character_id", nlohmann::json()) != argCharacter || !data.contains("entries") ||
                        !data["entries"].is_array() || data["entries"].size() > MAX_BOOK_ENTRIES || !data.contains("more") ||
                        !data["more"].is_boolean()) {
                        sendState("error", "book");
                        return;
                    }
                    auto entries = nlohmann::json::array();
                    for (const auto& item : data["entries"]) {
                        std::int64_t id = 0;
                        std::string  text, provenance, date, time;
                        if (!item.is_object() || !readNumber(item, "id", 1, (std::numeric_limits<std::int64_t>::max)(), id) || !readText(item, "text", text) ||
                            !readText(item, "provenance", provenance) || !readText(item, "game_date", date) || !readText(item, "game_time", time) ||
                            std::find(PROVENANCES.begin(), PROVENANCES.end(), provenance) == PROVENANCES.end()) {
                            sendState("error", "book");
                            return;
                        }
                        entries.push_back({{"id", std::to_string(id)}, {"text", Text::limit(text, MAX_ENTRY_LENGTH)}, {"provenance", provenance},
                            {"date", Text::limit(date, 80)}, {"time", Text::limit(time, 40)}});
                    }
                    bookAuthor = argCharacter;
                    for (const auto& entry : entries) {
                        bookEntries.insert(entry.at("id").get<std::string>());
                    }
                    const auto book = nlohmann::json{{"character", argCharacter}, {"offset", argOffset}, {"entries", std::move(entries)},
                        {"more", data["more"].get<bool>()}};
                    sendState("ready", "book", book.dump(-1, ' ', false, nlohmann::json::error_handler_t::replace));
                });
            }, origin.localEpoch);
        if (!queued) {
            sendState("error", "book");
        }
    }

    void DiariesView::stopEntry() {
        // Serialize cancellation with the worker's last check before submitting sound.
        auto& player = diaryPlayer();
        std::lock_guard lock(player.mutex);
        player.pending = {};
        if (player.cancel.request_stop() && player.worker.joinable()) {
            const auto id = AudioManager::get(AudioManager::DIARY).stop();
            spdlog::info("diary_audio_stop request={} mixer={}", request, id);
        }
    }

    void DiariesView::playEntry(const std::string& argEntry) {
        // Bind the job to this selection and load, including UI receipts on the return trip.
        stopEntry();
        auto& player = diaryPlayer();
        std::lock_guard lock(player.mutex);
        if (!player.worker.joinable()) {
            try {
                player.worker = std::thread(&DiaryPlayer::run, &player);
            } catch (const std::system_error& error) {
                spdlog::warn("diary_audio_worker_failed code={}", error.code().value());
                sendState("error", "audio");
                return;
            }
        }
        player.cancel = std::stop_source();
        player.pending = [origin = session, page = generation, serial = request, author = bookAuthor, entry = argEntry,
                          stop = player.cancel.get_token(), volume = Config::get().audio.volume / 100.0f]() {
            const auto current = [&]() { return !stop.stop_requested() && LoadEpoch::matches(origin) && latestGeneration.load() == page; };
            const auto report = [=](const char* status) {
                ViewSupport::onGameThread([=]() {
                    if (!stop.stop_requested() && isOpen && request == serial && generation == page && LoadEpoch::matches(origin)) {
                        sendState(status, "audio");
                    }
                });
            };
            auto& mixer = AudioManager::get(AudioManager::DIARY);
            auto& owner = diaryPlayer();
            // Fetch the next section only after the previous buffer has finished under positive gain.
            for (int part = 0; current() && part < 32; ++part) {
                if (!mixer.outputReady() || volume <= 0) {
                    break;
                }
                const auto body = nlohmann::json{{"author_kind", "npc"}, {"character_id", author}, {"entry_id", entry},
                    {"playthrough_id", origin.playthroughId}, {"session_id", origin.sessionId}, {"part", part}};
                std::string bytes, error;
                bool more = false;
                const auto response = ApiClient::get().postDiaryAudio(body.dump(), stop, bytes, more);
                if (!current()) {
                    return;
                }
                auto wav = response.status == 200 ? WavData::parse(std::move(bytes), error) : nullptr;
                if (!wav) {
                    spdlog::warn("diary_audio_read_failed author={} entry={} part={} status={} error={}", author, entry, part, response.status, error);
                    report(response.status == 429 ? "busy" : "error");
                    return;
                }
                const auto deadline = std::chrono::steady_clock::now() + std::chrono::duration<double>(wav->durationSeconds() + 3);
                std::uint64_t line;
                {
                    std::lock_guard guard(owner.mutex);
                    if (!current()) {
                        return;
                    }
                    line = mixer.play(std::move(wav), volume, true);
                }
                bool started = false;
                while (current() && std::chrono::steady_clock::now() < deadline) {
                    if (!started && mixer.outputStartedId() == line) {
                        started = true;
                        spdlog::info("diary_audio_started author={} entry={} part={} mixer={}", author, entry, part, line);
                        report("playing");
                    }
                    if (mixer.appliedId() >= line && mixer.playingId() != line) {
                        break;
                    }
                    std::this_thread::sleep_for(AudioManager::AUDIO_TICK);
                }
                if (!current() || mixer.outputCompletedId() != line) {
                    break;
                }
                spdlog::info("diary_audio_finished author={} entry={} part={} mixer={}", author, entry, part, line);
                if (!more) {
                    // Drop the retained samples without stopping a newer selection.
                    std::lock_guard guard(owner.mutex);
                    if (!stop.stop_requested()) {
                        mixer.stop();
                        report("ready");
                    }
                    return;
                }
                report("loading");
            }
            std::lock_guard guard(owner.mutex);
            if (!stop.stop_requested()) {
                mixer.stop();
                spdlog::warn("diary_audio_output_failed author={} entry={}", author, entry);
                report("error");
            }
        };
        player.wake.notify_one();
    }

    void DiariesView::onCommand(std::string argJson, std::uint64_t argGeneration, std::uint64_t argEpoch) {
        // Close and Stop remain available during a load. New work needs the exact ready session.
        const auto command = nlohmann::json::parse(argJson, nullptr, false);
        if (!isOpen || argGeneration != generation || argGeneration != latestGeneration.load() || !command.is_object() ||
            command.value("opening", nlohmann::json()) != std::to_string(opening)) {
            return;
        }
        const auto action = command.value("action", nlohmann::json());
        if (action == "close") {
            close();
            return;
        }
        const auto serial = command.value("request", nlohmann::json());
        const auto next = serial.is_string() ? LoadEpoch::parseToken(serial.get<std::string>()) : 0;
        if (next <= request) {
            return;
        }
        if (action == "stop") {
            stopEntry();
            request = next;
            return;
        }
        if (argEpoch != session.localEpoch || !LoadEpoch::matches(session) || !api(prisma)->HasFocus(view) || ViewSupport::isGameMenuBlocking()) {
            return;
        }
        if (action == "play") {
            request = next;
            std::string entry;
            if (readText(command, "entry", entry) && bookEntries.contains(entry)) {
                playEntry(entry);
            } else {
                stopEntry();
                sendState("error", "audio");
            }
            return;
        }
        if (action == "narratorDiary") {
            close();
            BrowserView::openAfterHandoff(BrowserView::Page::NARRATOR_DIARY);
            return;
        }
        if (action == "playerDiary") {
            close();
            BrowserView::openAfterHandoff(BrowserView::Page::PLAYER_DIARY);
            return;
        }
        if (action == "refresh") {
            readDiarists(next);
            return;
        }
        std::int64_t character = 0, offset = 0;
        if (action == "book" && readNumber(command, "character", 1, 2147483647, character) && readNumber(command, "offset", 0, MAX_OFFSET, offset) &&
            diarists.contains(character)) {
            readBook(next, character, offset);
        }
    }

    void DiariesView::sendState(const std::string& argStatus, const char* argKind, const std::string& argData) {
        // The receipts and constructed public values are the only things sent to Prisma.
        if (prisma && view && compatible && generation == latestGeneration.load()) {
            const auto image = AutoPortraits::get().playerImage();
            const auto state = nlohmann::json{{"playerPortrait", image.empty() ? "" : BrowserView::portraitUrl({{"portrait_image_id", image}}, {}, true)},
                {"opening", std::to_string(opening)}, {"request", std::to_string(request)}, {"status", argStatus},
                {"kind", argKind}, {"data", nlohmann::json::parse(argData, nullptr, false)}}
                                   .dump(-1, ' ', false, nlohmann::json::error_handler_t::replace);
            api(prisma)->InteropCall(view, "chimDiariesSetState", state.c_str());
        }
    }

    void DiariesView::close() {
        // Retire the page receipt before hiding so delayed ready states cannot repopulate its rows.
        stopEntry();
        bookEntries.clear();
        sendState("closed");
        ++opening;
        ++request;
        if (prisma && view) {
            api(prisma)->Unfocus(view);
            api(prisma)->Hide(view);
        }
        isOpen = false;
        session = {};
        diarists.clear();
    }

    void DiariesView::onGameEnding() {
        // Called through the existing save invalidation callback on the game thread.
        close();
    }
}
