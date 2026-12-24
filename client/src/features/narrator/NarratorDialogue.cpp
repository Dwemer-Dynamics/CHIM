// Private narrator turns, plus the web-authored checkpoint sync that runs when a load connects.
// See NarratorDialogue.h. Turns freeze their entry when they begin; engine reads happen only on the game
// thread, and network or audio callbacks use plain witnesses.
#include "features/dialogue/CombatBark.h"
#include "skyrim/GameTask.h"
#include "features/dialogue/DialogueRequests.h"
#include "features/dialogue/DialogueResults.h"
#include "features/narrator/NarratorDialogue.h"
#include "features/narrator/NarratorActions.h"
#include "features/narrator/NarratorTriggerEligibility.h"

#include "audio/WavData.h"
#include "core/Text.h"
#include "features/context/ContextEvents.h"
#include "features/trading/ConfirmedTrading.h"
#include "features/trading/RoomRental.h"
#include "features/orders/MakeFollower.h"
#include "features/trading/HireCarriage.h"
#include "skyrim/ActorCondition.h"
#include "skyrim/WorldObservation.h"
#include "features/speech/SpeakerManager.h"
#include "ui/ChatView.h"
#include "net/ApiClient.h"
#include "core/Config.h"
#include "features/dialogue/ConversationRegistry.h"
#include "core/Uuid.h"
#include "features/connection/ServerHandshake.h"
#include "skyrim/GameEvents.h"

#include <Windows.h>
#include <wincrypt.h>

#include <algorithm>
#include <array>
#include <cctype>
#include <deque>
#include <map>
#include <mutex>
#include <random>
#include <thread>
#include <utility>

namespace chim {
    namespace {
        using Operation = NarratorCheckpoint::Operation;
        using Manifest = NarratorCheckpoint::Manifest;
        using Addressee = NarratorDialogue::Addressee;
        using Json = nlohmann::json;

        constexpr auto PATH = "/api/v1/narrator/checkpoint";
        constexpr auto MESSAGE_PATH = "/api/v1/messages/";
        constexpr std::size_t MAX_AUDIO = 4 * 1024 * 1024;
        // An automatic reply waits at most this long from enqueue for its result, so a lost notice frees the lane.
        constexpr auto AUTOMATIC_RESULT_WAIT = std::chrono::seconds(60);
        // A typed, spoken or commentary reply waits longer, but never forever: past this the lane is freed.
        constexpr auto MANUAL_RESULT_WAIT = std::chrono::seconds(120);
        // Shown instead of a model or voice failure when a refused request needs a capability this server lacks.
        constexpr auto UPDATE_SERVER_TEXT = "Update the CHIM server to use this narrator feature.";
        // The reason codes a generate skip may carry; any other is logged as unknown.
        constexpr std::array<std::string_view, 6> SKIP_REASONS{"bored_miss", "combat_bark", "busy", "cooldown", "disabled", "gate_unavailable"};
        std::atomic<std::uint64_t> targetEpoch{0};
        // The book reading request ops and the reading states a reply reports.
        constexpr auto BOOK_START = "start";
        constexpr auto BOOK_NEXT = "next";
        constexpr auto BOOK_RESUME = "resume";
        // Not a reading op: one private summary of the book, sent as the request's top-level book_summary.
        constexpr auto BOOK_SUMMARY = "summary";
        // Not a book at all: the private account of one finished Smart Wait, whose skip request_id is the item's rid
        // and also the operation_id, sent as the request's top-level smart_wait. It rides the armed item slot so it
        // starts, like a summary, only once every menu has closed.
        constexpr auto SMART_WAIT = "smart_wait";
        // The definition switch that gives the plain chat key in the book menu to the selected narrator. It is
        // never filled with a default: absent reads as false and stays absent, as the server keeps it.
        constexpr auto BOOKS_ONLY_NARRATOR = "books_only_narrator";
        // The ordinary-narrator switch for reading every other narrator's history. It is never filled with a
        // default: absent reads as off and stays absent. The server keeps it in narrator_history_access, and
        // historyAccessOf merges each boolean into that entry's settings under this key.
        constexpr auto READ_ALL_HISTORY = "read_all_history";
        // The optional prompt texts of an ordinary narrator, with the server's byte limits. The server sends them apart
        // from the settings, in a manifest's narrator_context, and manifestOf merges them into their entries' settings.
        // None is ever filled with a default: an absent text stays
        // absent and an empty one stays empty, as the server keeps them.
        constexpr std::array<std::pair<const char*, std::size_t>, 7> CONTEXT_TEXTS{{{"prompt_head", 2000}, {"goals", 1000},
            {"oghma_knowledge_tags", 500}, {"welcome_prompt", 600}, {"random_prompt", 600}, {"bored_prompt", 600},
            {"quest_comment_prompt", 600}}};
        constexpr auto BOOK_READING = "reading";
        constexpr auto BOOK_WAITING = "waiting";
        constexpr auto BOOK_FINISHED = "finished";

        // One book item asked of the server: the captured book's rid and start, next, resume or summary.
        struct BookStep {
            std::string rid;
            std::string op;
        };

        // The NPC reservation a quest comment holds beside its narrator claim. The request's answer and the
        // narrator's notice share it, so the reservation is released once and both read the same outcome.
        struct QuestRelease {
            LoadSession session;
            std::string chain;
            std::once_flag once;
            bool released = false;
        };

        struct PendingReply {
            Operation operation;
            std::string id;
            std::uint64_t admission;
            Addressee addressee;
            bool fetching = false;
            // Automatic welcome: its failures and skips are logged only, never shown as a narrator status.
            bool welcome = false;
            // AUTOMATIC_RESULT_WAIT for automatic and book work, MANUAL_RESULT_WAIT for a manual reply.
            std::optional<std::chrono::steady_clock::time_point> resultDeadline;
            // Set only for a book item; a continuation ("next") is logged only, like a welcome.
            std::optional<BookStep> book;
            // "random", "bored" or "quest" for an automatic trigger line, else empty; logged only, like a welcome.
            // Only random and bored lines keep a TriggerReceipt.
            std::string trigger;
            // For a trigger line, the manualWork count its decision saw; any manual work since retires it.
            std::uint64_t manualSeen = 0;
            // Plugin turn only: hears the server's status and skip reason.
            std::function<void(int, const std::string&)> answer;
            // Set only for a quest comment that reserved NPCs; its narrator reply may play only once released.
            std::shared_ptr<QuestRelease> questRelease;
            bool joining = false;
            // Private invitation only. Never register a narrator in a nearby NPC cast.
            std::string conversationId;
        };

        // What became of the newest random or bored line, by its reply id. Callbacks only record it here; the
        // game thread reads it to settle the trigger it allowed. Guarded by pendingMutex.
        struct TriggerReceipt {
            std::string id;
            bool playing = false;
            std::optional<bool> delivered;
            // The server answered the generate with a skip; a skipped bored line offers its moment to an NPC.
            bool skipped = false;
        };

        // One armed book item. The witness is the operation that froze the request, or the reply whose applied
        // child asked for the next item; the narrator, definition, book and admission are frozen with it.
        struct ArmedBook {
            Operation witness;
            std::string narratorId;
            std::string definitionId;
            BookStep step;
            std::uint64_t admission;
            std::chrono::steady_clock::time_point deadline;
        };

        // One welcome armed by the load's own restore. The restore operation witnesses that no other narrator
        // work began since, and the narrator and definition are the restored selection, frozen before waiting.
        struct ArmedWelcome {
            Operation restore;
            std::string narratorId;
            std::string definitionId;
            std::chrono::steady_clock::time_point deadline;
        };

        std::mutex pendingMutex;
        std::optional<PendingReply> pending;
        // Guarded by pendingMutex. A load or cancel can withdraw the one manual profile request.
        struct ProfileRequest {
            Operation operation;
            std::string id;
            std::stop_source stop;
        };
        std::optional<ProfileRequest> profileRequest;
        // A fetched reply, from the moment it is handed to the speaker until its
        // playback ends: the pending reply is already discarded then, so a change of place finds the line here.
        // Guarded by pendingMutex.
        struct PresentingLine {
            LoadSession session;
            std::uint64_t generation = 0;
            std::string id;
        };
        std::optional<PresentingLine> presenting;
        std::optional<TriggerReceipt> triggerReceipt;
        // The newest random line tryRandom took, by its load and turn, and what became of it; the paused rechat
        // reads it from any thread through randomSettlement. Guarded by pendingMutex.
        struct RandomRecord {
            LoadSession session;
            std::uint64_t sequence = 0;
            NarratorDialogue::RandomSettlement state = NarratorDialogue::RandomSettlement::Pending;
        };
        std::optional<RandomRecord> randomRecord;
        // Counts manual narrator work and cancels from any thread; the game thread compares it to retire an
        // allowed trigger line, so manual work always wins.
        std::atomic<std::uint64_t> manualWork{0};

        // False once manual narrator work or a cancel followed the decision of argReply's trigger line.
        bool triggerCurrent(const PendingReply& argReply) {
            return argReply.trigger.empty() || manualWork.load() == argReply.manualSeen;
        }
        std::uint64_t statusEpoch = 0;
        std::uint64_t statusTake = 0;
        std::string statusText;
        // Game thread only: the load and place (an interior cell, or an exterior's worldspace) of the last player
        // cell event, so a change of place can cancel a pending private reply.
        std::uint64_t placeEpoch = 0;
        RE::FormID currentPlace = 0;
        // Guarded by pendingMutex. The addressed narrator's id, and targetChorus (the whole chorus is addressed), count
        // only while targetEpoch names the same load.
        std::string targetObjectId;
        bool targetChorus = false;
        // A leaf lock: nothing else is called while it is held. welcomeArmed lets the player update skip it.
        std::mutex welcomeMutex;
        std::optional<ArmedWelcome> armedWelcome;
        std::atomic_bool welcomeArmed{false};
        // A leaf lock like welcomeMutex. One slot: a newer request or continuation replaces the older one.
        std::mutex bookMutex;
        std::optional<ArmedBook> armedBook;
        std::atomic_bool bookArmed{false};

        std::string field(const Json& argBody, const std::string& argField) {
            if (argBody.is_object()) {
                const auto value = argBody.find(argField);
                if (value != argBody.end() && value->is_string()) {
                    return value->get<std::string>();
                }
            }
            return {};
        }

        // Each response must echo the frozen identifiers; never use whichever load is current later.
        bool matches(const Json& argBody, const Operation& argOperation, std::string_view argId) {
            return argBody.is_object() && argBody.contains("parent") && argBody.contains("operation_id") &&
                   (argOperation.parent.empty() ? argBody["parent"].is_null() : field(argBody, "parent") == argOperation.parent) &&
                   (argId.empty() ? argBody["operation_id"].is_null() : field(argBody, "operation_id") == argId) &&
                   field(argBody, "session_id") == argOperation.session.sessionId &&
                   field(argBody, "playthrough_id") == argOperation.session.playthroughId &&
                   NarratorCheckpoint::current(argOperation);
        }

        // Only capture notices carry a take ID. Other narrator statuses belong to their operation.
        void setStatus(const Operation& argOperation, std::string_view argText, std::uint64_t argTake = 0) {
            std::lock_guard lock(pendingMutex);
            if (NarratorCheckpoint::current(argOperation)) {
                statusEpoch = argOperation.session.localEpoch;
                statusTake = argTake;
                statusText = argText;
            }
        }

        // The display name of one entry; empty when the entry or its name is missing.
        std::string entryName(const Json& argNarrators, const std::string& argId) {
            const auto entry = argNarrators.find(argId);
            if (entry == argNarrators.end() || !entry->is_object()) {
                return {};
            }
            const auto settings = entry->find("settings");
            return settings == entry->end() ? std::string() : field(*settings, "name");
        }

        // A prompt text is a string of at most argLimit bytes without a NUL byte; an empty one is valid.
        bool isContextText(const Json& argValue, std::size_t argLimit) {
            return argValue.is_string() && argValue.get_ref<const std::string&>().size() <= argLimit &&
                   argValue.get_ref<const std::string&>().find('\0') == std::string::npos;
        }

        // Keep generated text out of every editable definition, including when a save is restored.
        bool readDynamicProfile(const Json& argBody, Manifest& argManifest) {
            const auto profile = argBody.find("dynamic_profile");
            if (profile == argBody.end()) {
                return true;
            }
            if (!profile->is_object() || argManifest.narratorId.empty()) {
                return false;
            }
            for (const auto& [key, value] : profile->items()) {
                if ((key != "goals" && key != "personality" && key != "style") ||
                    !isContextText(value, key == "goals" ? 1000 : 4000)) {
                    return false;
                }
            }
            argManifest.dynamicProfile = *profile;
            return true;
        }

        // The byte limit of one prompt text key, or nothing when argKey is not one.
        std::optional<std::size_t> contextLimit(std::string_view argKey) {
            const auto found = std::find_if(CONTEXT_TEXTS.begin(), CONTEXT_TEXTS.end(), [argKey](const auto& argText) {
                return argKey == argText.first;
            });
            return found == CONTEXT_TEXTS.end() ? std::nullopt : std::optional<std::size_t>(found->second);
        }

        // The read-history pair on a manifest. nullopt refuses the manifest. false is an older server that sent
        // neither field, so nothing is merged. true means read_all_history_supported was exactly true and each
        // sidecar boolean was merged into that ordinary entry's settings as read_all_history. An empty sidecar
        // is valid. A flag that is not exactly true, a sidecar that is not an object, an unknown
        // entry, a non-boolean, settings that are not an object, or a key those settings already hold refuses it.
        std::optional<bool> historyAccessOf(Json& argNarrators, const Json& argBody) {
            const auto supported = argBody.find("read_all_history_supported");
            const auto access = argBody.find("narrator_history_access");
            const bool hasSupported = supported != argBody.end() && !supported->is_null();
            const bool hasAccess = access != argBody.end() && !access->is_null();
            if (!hasSupported && !hasAccess) {
                return false;
            }
            if (!hasSupported || !supported->is_boolean() || !supported->get<bool>() || !hasAccess || !access->is_object()) {
                return std::nullopt;
            }
            for (const auto& [id, value] : access->items()) {
                const auto entry = argNarrators.find(id);
                if (entry == argNarrators.end() || !entry->is_object() || !value.is_boolean()) {
                    return std::nullopt;
                }
                const auto settings = entry->find("settings");
                if (settings == entry->end() || !settings->is_object() || settings->contains(READ_ALL_HISTORY)) {
                    return std::nullopt;
                }
                (*settings)[READ_ALL_HISTORY] = value;
            }
            return true;
        }

        // A reported reading is exactly {"rid","status"}: the rid as BookReads sends it, 8 uppercase hexadecimal
        // digits, and one of the three reading states.
        bool isBookState(const Json& argBook) {
            const auto rid = field(argBook, "rid");
            const auto status = field(argBook, "status");
            return argBook.is_object() && argBook.size() == 2 && rid.size() == 8 &&
                   std::all_of(rid.begin(), rid.end(), [](char argCharacter) {
                       return (argCharacter >= '0' && argCharacter <= '9') || (argCharacter >= 'A' && argCharacter <= 'F');
                   }) &&
                   (status == BOOK_READING || status == BOOK_WAITING || status == BOOK_FINISHED);
        }

        // The selection may be null. Every entry and the optional history of one addressed entry (a narrator other
        // than the selected one) are bounded and checked before anything is kept. An optional
        // book names the reading at this token; a malformed one refuses the whole manifest. So does a malformed
        // optional narrator_context, whose prompt texts are merged into their ordinary entries' settings, and a
        // malformed read-history pair, whose booleans are merged the same way.
        std::optional<Manifest> manifestOf(const Json& argBody) {
            if (!argBody.is_object()) {
                return std::nullopt;
            }
            const auto token = field(argBody, "token");
            const auto selected = argBody.find("selected");
            const auto narrators = argBody.find("narrators");
            const auto history = argBody.find("history");
            if (!Uuid::isValid(token) || selected == argBody.end() || (!selected->is_null() && !selected->is_string()) ||
                narrators == argBody.end() || !narrators->is_object() || narrators->size() > 32 ||
                history == argBody.end() || !history->is_array() || history->size() > 32) {
                return std::nullopt;
            }
            for (const auto& [id, entry] : narrators->items()) {
                const auto name = entryName(*narrators, id);
                if (!Uuid::isValid(id) || !Uuid::isValid(field(entry, "definition_id")) || name.empty() || name.size() > 120) {
                    return std::nullopt;
                }
            }
            // Each context names an ordinary entry of this manifest and holds only known prompt texts within their
            // limits, never one the entry's settings already have. A server that predates them sends none.
            Json merged = *narrators;
            const auto context = argBody.find("narrator_context");
            const bool promptTexts = context != argBody.end() && !context->is_null();
            if (promptTexts) {
                if (!context->is_object()) {
                    return std::nullopt;
                }
                for (const auto& [id, texts] : context->items()) {
                    const auto entry = merged.find(id);
                    if (entry == merged.end() || !texts.is_object()) {
                        return std::nullopt;
                    }
                    auto& settings = (*entry)["settings"];
                    for (const auto& [key, value] : texts.items()) {
                        const auto limit = contextLimit(key);
                        if (!limit || !isContextText(value, *limit) || settings.contains(key)) {
                            return std::nullopt;
                        }
                        settings[key] = value;
                    }
                }
            }
            // has_value is the refusal: a stored false is an older server and is kept, not a failed merge.
            const auto readAllHistory = historyAccessOf(merged, argBody);
            if (!readAllHistory.has_value()) {
                return std::nullopt;
            }
            Manifest manifest{token, {}, {}, {}, std::move(merged), *history, {}, Json::array()};
            manifest.promptTexts = promptTexts;
            manifest.readAllHistory = *readAllHistory;
            if (selected->is_string()) {
                manifest.narratorId = selected->get<std::string>();
                const auto entry = narrators->find(manifest.narratorId);
                if (entry == narrators->end()) {
                    return std::nullopt;
                }
                manifest.definitionId = field(*entry, "definition_id");
                manifest.name = entryName(*narrators, manifest.narratorId);
            }
            if (!readDynamicProfile(argBody, manifest)) {
                return std::nullopt;
            }
            const auto addressed = argBody.find("addressed_id");
            if (addressed != argBody.end()) {
                const auto addressedHistory = argBody.find("addressed_history");
                const auto entry = addressed->is_string() ? narrators->find(addressed->get<std::string>()) : narrators->end();
                if (entry == narrators->end() || addressed->get<std::string>() == manifest.narratorId ||
                    addressedHistory == argBody.end() || !addressedHistory->is_array() || addressedHistory->size() > 32) {
                    return std::nullopt;
                }
                manifest.addressedId = addressed->get<std::string>();
                manifest.addressedHistory = *addressedHistory;
            }
            const auto book = argBody.find("book");
            if (book != argBody.end() && !book->is_null()) {
                if (!isBookState(*book)) {
                    return std::nullopt;
                }
                manifest.book = *book;
            }
            // Only ordinary entries of this manifest can be in the chorus; anything else is left out.
            const auto chorus = argBody.find("chorus");
            if (chorus != argBody.end() && chorus->is_array() && chorus->size() <= 33) {
                for (const auto& member : *chorus) {
                    const auto entry = member.is_string() ? narrators->find(member.get<std::string>()) : narrators->end();
                    if (entry != narrators->end() && entry->is_object()) {
                        manifest.chorus.push_back(member.get<std::string>());
                    }
                }
            }
            const auto chorusHistory = argBody.find("chorus_history");
            if (chorusHistory != argBody.end() && chorusHistory->is_array() && chorusHistory->size() <= 64) {
                manifest.chorusHistory = *chorusHistory;
            }
            return manifest;
        }

        // The entry a turn addresses in a manifest: the selected narrator when argEntry is empty or names it,
        // or another narrator talked to without selecting it.
        std::optional<Addressee> addresseeOf(const Manifest& argManifest, const std::string& argEntry) {
            if (argEntry.empty() || argEntry == argManifest.narratorId) {
                if (argManifest.narratorId.empty()) {
                    return std::nullopt;
                }
                return Addressee{argManifest.narratorId, argManifest.definitionId};
            }
            const auto entry = argManifest.narrators.find(argEntry);
            if (entry == argManifest.narrators.end() || !entry->is_object()) {
                return std::nullopt;
            }
            return Addressee{argEntry, field(*entry, "definition_id"), true};
        }

        // A child still speaks with the frozen entry and definition, and the selection did not move.
        bool speaksAs(const Manifest& argChild, const Manifest& argApplied, const Addressee& argAddressee) {
            // A chorus line speaks with the member the route named, which may be the selected narrator.
            if (argAddressee.group) {
                const auto entry = argChild.narrators.find(argAddressee.narratorId);
                return entry != argChild.narrators.end() && entry->is_object() &&
                       field(*entry, "definition_id") == argAddressee.definitionId && argChild.narratorId == argApplied.narratorId;
            }
            const auto speaker = addresseeOf(argChild, argAddressee.addressed ? argAddressee.narratorId : std::string());
            return speaker && speaker->narratorId == argAddressee.narratorId && speaker->definitionId == argAddressee.definitionId &&
                   speaker->addressed == argAddressee.addressed &&
                   argChild.narratorId == argApplied.narratorId;
        }

        // A refusal before any operation exists, kept for the next chat opening of the same load.
        void noteStatus(const LoadSession& argSession, std::string_view argText) {
            std::lock_guard lock(pendingMutex);
            if (LoadEpoch::matches(argSession)) {
                statusEpoch = argSession.localEpoch;
                statusTake = 0;
                statusText = argText;
            }
        }

        Json request(const Operation& argOperation, const char* argAction, const std::string& argId = {}) {
            Json body{{"action", argAction}, {"playthrough_id", argOperation.session.playthroughId},
                {"session_id", argOperation.session.sessionId}, {"parent", argOperation.parent.empty() ? Json(nullptr) : Json(argOperation.parent)}};
            if (!argId.empty()) {
                body["operation_id"] = argId;
            }
            return body;
        }

        // An automatic reply past its result deadline is no longer pending and must not start playback.
        bool resultExpired(const PendingReply& argReply) {
            return argReply.resultDeadline && std::chrono::steady_clock::now() >= *argReply.resultDeadline;
        }

        void discardReply(const Operation& argOperation, const std::string& argId) {
            std::lock_guard lock(pendingMutex);
            if (pending && pending->id == argId && pending->operation.session == argOperation.session) {
                pending.reset();
            }
        }

        // The configured name of the entry argReply speaks as, or "The narrator" when it cannot be read.
        std::string speakerName(const PendingReply& argReply) {
            const auto name = argReply.operation.applied ? entryName(argReply.operation.applied->narrators, argReply.addressee.narratorId)
                                                         : std::string();
            return name.empty() ? std::string("The narrator") : name;
        }

        // Best-effort and fire-and-forget: asks the server to drop the generate argId of argSession, only while the
        // connection offers narrator_cancel. The body has exactly the four keys of the contract; the answer
        // {"cancelled": bool} is logged and never acted on. Tied to the old load, so a newer load withdraws it.
        void sendCancel(const LoadSession& argSession, const std::string& argId, const char* argReason) {
            if (!Uuid::isValid(argId) || !ServerHandshake::get().narratorCancel()) {
                return;
            }
            Json body{{"action", "cancel"}, {"playthrough_id", argSession.playthroughId}, {"session_id", argSession.sessionId},
                {"operation_id", argId}};
            const std::string reason(argReason);
            const auto queued = ApiClient::get().post(PATH, std::move(body), [reason](const ApiResponse& argResponse) {
                bool cancelled = false;
                if (argResponse.body.is_object()) {
                    const auto value = argResponse.body.find("cancelled");
                    cancelled = value != argResponse.body.end() && value->is_boolean() && value->get<bool>();
                }
                spdlog::info("narrator_cancel_answered reason={} status={} cancelled={}", reason, argResponse.status, cancelled);
            }, argSession.localEpoch);
            spdlog::info("narrator_cancel_sent reason={} queued={}", argReason, queued);
        }

        // A dropped reply of a quest comment rides the dialogue request, never a narrator generate, so it has
        // its own withdrawal; every other dropped reply asks the server to cancel its generate.
        void cancelDropped(const std::optional<PendingReply>& argDropped, const char* argReason) {
            if (argDropped && argDropped->trigger != "quest") {
                sendCancel(argDropped->operation.session, argDropped->id, argReason);
            }
        }

        // After a new turn of argSession began: the pending reply it superseded is no longer current, so it is
        // dropped and its generate cancelled. A quest comment's claim keeps its own lifecycle.
        void supersedePending(const LoadSession& argSession, const char* argReason) {
            std::optional<PendingReply> dropped;
            {
                std::lock_guard lock(pendingMutex);
                if (pending && pending->operation.session == argSession && pending->trigger != "quest" &&
                    !NarratorCheckpoint::current(pending->operation)) {
                    dropped = std::move(pending);
                    pending.reset();
                }
            }
            cancelDropped(dropped, argReason);
        }

        // True for a reply the player did not ask for: a welcome, or a random, bored or quest line.
        bool automaticLine(const PendingReply& argReply) {
            return argReply.welcome || !argReply.trigger.empty();
        }

        // Any thread: true while argReply still holds the single pending slot.
        bool stillPending(const PendingReply& argReply) {
            std::lock_guard lock(pendingMutex);
            return pending && pending->id == argReply.id && pending->operation.session == argReply.operation.session;
        }

        // Any thread, never under pendingMutex: true when argReply holds no NPC reservation, or when its exact
        // reservation was released while still current and before any NPC was chosen. The first caller releases
        // it; every later caller reads that same answer. False is final: the narrator reply must not play.
        bool questReleased(const PendingReply& argReply) {
            if (!argReply.questRelease) {
                return true;
            }
            auto& gate = *argReply.questRelease;
            std::call_once(gate.once, [&gate]() { gate.released = DialogueRequests::releaseQuestComment(gate.session, gate.chain); });
            return gate.released;
        }

        // A manual reply's failure is shown to the player. A welcome was not asked for, so its failure or the
        // server's skip (disabled, cooldown) is logged by reason code only. A book item is always logged; only
        // the player's own start or resume is also shown, never a continuation.
        void replyStatus(const PendingReply& argReply, std::string_view argText, const char* argReason) {
            if (!argReply.trigger.empty()) {
                spdlog::info("narrator_trigger_skipped kind={} reason={}", argReply.trigger, argReason);
                return;
            }
            if (argReply.welcome) {
                spdlog::info("narrator_welcome_skipped reason={}", argReason);
                return;
            }
            if (argReply.book) {
                spdlog::info("narrator_book_skipped op={} reason={}", argReply.book->op, argReason);
                if (argReply.book->op == BOOK_NEXT) {
                    return;
                }
            }
            setStatus(argReply.operation, argText);
        }

        // Any thread: frees a pending reply whose result deadline passed, so a lost notice never keeps the lane
        // busy. The open operation, the server cancel and the player's status follow in a game task, never under
        // a caller's lock. A quest comment's claim is left to its own expiry.
        void reapExpired() {
            std::optional<PendingReply> expired;
            {
                std::lock_guard lock(pendingMutex);
                // A reply being fetched is left to present(), which owns its expiry.
                if (pending && pending->trigger != "quest" && !pending->fetching && resultExpired(*pending)) {
                    expired = std::move(pending);
                    pending.reset();
                }
            }
            const auto* tasks = expired ? SKSE::GetTaskInterface() : nullptr;
            if (!tasks) {
                return;
            }
            GameTask::add(tasks, [reply = std::move(*expired)]() {
                NarratorCheckpoint::finish(reply.operation);
                sendCancel(reply.operation.session, reply.id, "deadline");
                replyStatus(reply, speakerName(reply) + " did not answer in time.", "result_expired");
            });
        }

        // The reason code of a generate skip, or "unknown" for one the contract does not name.
        std::string skipReason(const Json& argBody) {
            const auto reason = field(argBody, "reason");
            return std::find(SKIP_REASONS.begin(), SKIP_REASONS.end(), reason) != SKIP_REASONS.end() ? reason : std::string("unknown");
        }

        // API worker: the server skipped argReply's generate (HTTP 200 {"status":"skipped"}). markSkipped, called
        // before the lane is freed, records a bored line's skip so the game thread offers its idle moment to an NPC,
        // as a miss of the plugin's own roll does. noteSkipped then reports it: automatic work is quiet, and a
        // manual request is told, since the player asked.
        void markSkipped(const PendingReply& argReply) {
            if (argReply.trigger != "bored") {
                return;
            }
            std::lock_guard lock(pendingMutex);
            if (triggerReceipt && triggerReceipt->id == argReply.id) {
                triggerReceipt->delivered = false;
                triggerReceipt->skipped = true;
            }
        }

        void noteSkipped(const PendingReply& argReply, const std::string& argReason) {
            if (argReply.welcome) {
                spdlog::info("narrator_welcome_skipped reason={} source=server", argReason);
                return;
            }
            replyStatus(argReply, speakerName(argReply) + " has nothing to say right now.", argReason.c_str());
        }

        // The text for a manual or book generate the server refused with argStatus. A 400 for a feature whose
        // capability (narrator_books, or smart_wait for a wait's account) this connection does not report is blamed
        // on an outdated server; the capability never stops the request. Triggers are refused quietly instead.
        std::string refusalText(const PendingReply& argReply, int argStatus) {
            if (argStatus == 400 && argReply.addressee.group && !ServerHandshake::get().narratorGroup()) {
                return UPDATE_SERVER_TEXT;
            }
            if (argStatus == 400 && argReply.book) {
                const bool smartWait = argReply.book->op == SMART_WAIT;
                const bool supported = smartWait ? ServerHandshake::get().smartWaitGeneration().has_value() : ServerHandshake::get().narratorBooks();
                if (!supported) {
                    return UPDATE_SERVER_TEXT;
                }
            }
            return "The narrator model or voice is unavailable.";
        }

        // Fills the single book slot, replacing an older request or continuation. A late call for an older
        // load, or for an older checkpoint generation of the same load, never replaces a newer item, such as
        // a press that began after the continuation's turn. Only the frozen witnesses are compared, so the
        // checkpoint lock is never taken under bookMutex.
        void armBook(ArmedBook argItem) {
            const auto op = argItem.step.op;
            bool stale = false;
            {
                std::lock_guard lock(bookMutex);
                if (armedBook) {
                    const auto& armed = armedBook->witness;
                    const auto& incoming = argItem.witness;
                    stale = armed.session.localEpoch > incoming.session.localEpoch ||
                            (armed.session.localEpoch == incoming.session.localEpoch && armed.generation > incoming.generation);
                }
                if (!stale) {
                    armedBook = std::move(argItem);
                    bookArmed = true;
                }
            }
            if (stale) {
                spdlog::info("narrator_book_skipped op={} reason=newer_armed", op);
                return;
            }
            spdlog::info("narrator_book_armed op={}", op);
        }

        // API worker or speaker: a book item finished and its child is applied. A reading that is still
        // reading the same book arms the next item under the same admission, with the applied child as the
        // witness, so anything that begins in between refuses it. A waiting or finished reading stops here.
        void continueBook(const PendingReply& argReply, const Manifest& argChild) {
            const auto status = field(argChild.book, "status");
            if (field(argChild.book, "rid") != argReply.book->rid) {
                spdlog::info("narrator_book_stopped reason=other_book");
                return;
            }
            if (status != BOOK_READING) {
                spdlog::info("narrator_book_stopped reason={}", status);
                return;
            }
            Operation witness{argReply.operation.session, argReply.operation.generation, argChild.token, nullptr};
            armBook(ArmedBook{std::move(witness), argReply.addressee.narratorId, argReply.addressee.definitionId,
                BookStep{argReply.book->rid, BOOK_NEXT}, argReply.admission, std::chrono::steady_clock::now() + NarratorDialogue::BOOK_WINDOW});
        }

        // Records the end of a random or bored line's playback for the game thread; argDelivered is true only
        // when the output completed and its child was applied.
        void noteTriggerEnded(const PendingReply& argReply, bool argDelivered) {
            if (argReply.trigger.empty()) {
                return;
            }
            std::lock_guard lock(pendingMutex);
            if (triggerReceipt && triggerReceipt->id == argReply.id) {
                triggerReceipt->delivered = argDelivered;
            }
        }

        std::shared_ptr<const WavData> parseAudio(const Json& argBody) {
            const auto audio = field(argBody, "audio");
            if (audio.empty() || audio.size() > ((MAX_AUDIO + 2) / 3) * 4) {
                return {};
            }
            DWORD size = 0;
            if (!CryptStringToBinaryA(audio.data(), static_cast<DWORD>(audio.size()), CRYPT_STRING_BASE64 | CRYPT_STRING_STRICT,
                    nullptr, &size, nullptr, nullptr) || size == 0 || size > MAX_AUDIO) {
                return {};
            }
            std::string bytes(size, '\0');
            if (!CryptStringToBinaryA(audio.data(), static_cast<DWORD>(audio.size()), CRYPT_STRING_BASE64 | CRYPT_STRING_STRICT,
                    reinterpret_cast<BYTE*>(bytes.data()), &size, nullptr, nullptr)) {
                return {};
            }
            bytes.resize(size);
            std::string error;
            const auto wav = WavData::parse(std::move(bytes), error);
            return wav && wav->durationSeconds() <= 30.0 ? wav : nullptr;
        }

        // Drops the presenting marker only while it is still argId's, so a newer line keeps its own.
        void forgetPresenting(const std::string& argId) {
            std::lock_guard lock(pendingMutex);
            if (presenting && presenting->id == argId) {
                presenting.reset();
            }
        }

        // A guest never takes over the selected narrator or changes either definition; in a chorus chain the
        // selected narrator may itself be the guest.
        bool guestMatches(const Manifest& child, const Manifest& parent, const Addressee& guest) {
            const auto entry = child.narrators.find(guest.narratorId);
            return child.narratorId == parent.narratorId && child.definitionId == parent.definitionId &&
                   (guest.group || guest.narratorId != child.narratorId) && entry != child.narrators.end() &&
                   field(*entry, "definition_id") == guest.definitionId;
        }

        void continueConversation(const PendingReply& reply, const Manifest& child, const std::string& guestId, const std::string& invitation);

        void present(const PendingReply& argReply, const ApiResponse& argResponse) {
            const auto& operation = argReply.operation;
            if (!ChatView::narratorAdmissionCurrent(argReply.admission)) {
                return;
            }
            // An automatic reply dropped while it was being fetched is not spoken.
            if (automaticLine(argReply) && !stillPending(argReply)) {
                return;
            }
            if (argResponse.status != 200 || !matches(argResponse.body, operation, argReply.id)) {
                replyStatus(argReply, "The narrator reply is no longer available.", "reply_unavailable");
                NarratorCheckpoint::finish(operation);
                return;
            }
            auto child = manifestOf(argResponse.body);
            const auto text = field(argResponse.body, "reply");
            // The server names the entry that spoke. It must be the frozen addressee, never the current selection, or
            // after speaker_choice another ordinary member of the applied chorus on its unchanged definition.
            const auto speaker = field(argResponse.body, "narrator_id");
            const auto chosenMember = [&]() {
                const auto& applied = *operation.applied;
                if (!child || !argReply.addressee.chosen || std::find(applied.chorus.begin(), applied.chorus.end(), speaker) == applied.chorus.end()) {
                    return false;
                }
                const auto before = applied.narrators.find(speaker);
                const auto after = std::as_const(child->narrators).find(speaker);
                return before != applied.narrators.end() && after != child->narrators.cend() && after->is_object() &&
                       field(*after, "definition_id") == field(*before, "definition_id");
            };
            if (!child || child->token == operation.parent || (speaker != argReply.addressee.narratorId && !chosenMember()) ||
                !(argReply.joining ? guestMatches(*child, *operation.applied, argReply.addressee) :
                    speaksAs(*child, *operation.applied, argReply.addressee)) || text.empty() || text.size() > 1024) {
                NarratorCheckpoint::finish(operation);
                return;
            }
            // A reading item's reply must report the reading of the same book; the child carries that state. A
            // summary reports no reading, so its child must keep the parent's reading exactly where it was. An
            // ordinary reply omits book while the server keeps its reading state, so an applied parent with no
            // book only means the reading is unknown here: the child's book, already validated by manifestOf,
            // then stands. A known parent book must still match exactly.
            // A Smart Wait reply is an ordinary narrator line: it carries no reading, like any other reply.
            if (argReply.book && argReply.book->op != SMART_WAIT) {
                const auto& parentBook = operation.applied->book;
                const bool mismatch = argReply.book->op == BOOK_SUMMARY
                                          ? !parentBook.is_null() && child->book != parentBook
                                          : child->book.is_null() || field(child->book, "rid") != argReply.book->rid;
                if (mismatch) {
                    replyStatus(argReply, "The narrator reply is no longer available.", "book_mismatch");
                    NarratorCheckpoint::finish(operation);
                    return;
                }
            }
            const auto wav = parseAudio(argResponse.body);
            if (!NarratorCheckpoint::current(operation) || !triggerCurrent(argReply)) {
                NarratorCheckpoint::finish(operation);
                return;
            }
            if (resultExpired(argReply)) {
                replyStatus(argReply, "The narrator reply is no longer available.", "result_expired");
                NarratorCheckpoint::finish(operation);
                return;
            }
            SpeechLine line;
            line.text = text;
            line.utteranceId = argReply.id;
            line.originEpoch = operation.session.localEpoch;
            line.microphoneEpoch = SpeakerManager::get().microphoneEpoch();
            if (argReply.addressee.chosen) {
                spdlog::info("narrator_automatic_speaker speaker={}", speaker == argReply.addressee.narratorId ? "lead" : "chorus");
            }
            line.narrator = NarratorPresentation{entryName(child->narrators, speaker), wav, argReply.admission,
                [reply = argReply]() {
                    return NarratorCheckpoint::current(reply.operation) && triggerCurrent(reply) &&
                           ChatView::narratorAdmissionCurrent(reply.admission);
                }};
            // Only complete output applies the child; only an applied reading child may arm the next item, and a
            // summary never does.
            // A trigger line that manual work overtook is never applied, so the manual turn keeps its parent.
            line.onEnded = [reply = argReply, child = std::move(*child), guestId = field(argResponse.body, "guest_id"),
                                invitation = field(argResponse.body, "guest_operation")](SpeechOutcome argOutcome) {
                forgetPresenting(reply.id);
                if (!triggerCurrent(reply)) {
                    noteTriggerEnded(reply, false);
                    NarratorCheckpoint::finish(reply.operation);
                } else if (argOutcome == SpeechOutcome::OUTPUT_COMPLETED || argOutcome == SpeechOutcome::TEXT_COMPLETED) {
                    const bool applied = ChatView::withNarratorAdmission(reply.admission, false, [&]() {
                        return NarratorCheckpoint::apply(reply.operation, child);
                    });
                    if (!applied) {
                        NarratorCheckpoint::finish(reply.operation);
                    }
                    // A typed narrator action of this reply may be asked only once the reply was heard and applied.
                    if (applied) {
                        NarratorActions::get().noteReplyPlayed(reply.id);
                    } else {
                        NarratorActions::get().noteReplyDropped(reply.id);
                    }
                    if (applied && reply.book && reply.book->op != BOOK_SUMMARY && reply.book->op != SMART_WAIT) {
                        continueBook(reply, child);
                    }
                    noteTriggerEnded(reply, applied);
                    if (applied && !guestId.empty() && !reply.book && !reply.welcome && reply.trigger.empty() &&
                        !reply.addressee.addressed) {
                        continueConversation(reply, child, guestId, invitation);
                    }
                } else {
                    noteTriggerEnded(reply, false);
                    NarratorCheckpoint::finish(reply.operation);
                    NarratorActions::get().noteReplyDropped(reply.id);
                    replyStatus(reply, "The narrator reply could not be played.", "playback");
                }
            };
            if (argReply.trigger != "quest") {
                std::lock_guard lock(pendingMutex);
                presenting = PresentingLine{operation.session, operation.generation, argReply.id};
            }
            if (!SpeakerManager::get().say(std::move(line))) {
                forgetPresenting(argReply.id);
                NarratorCheckpoint::finish(argReply.operation);
                replyStatus(argReply, "The narrator reply could not be queued for playback.", "playback_queue");
            } else if (!argReply.trigger.empty()) {
                std::lock_guard lock(pendingMutex);
                if (triggerReceipt && triggerReceipt->id == argReply.id) {
                    triggerReceipt->playing = true;
                }
            }
        }

        // Capture only plain location values, and only when the caller is on the engine thread.
        Json currentScene() {
            if (!ActorCondition::onMainThread()) {
                return nullptr;
            }
            const auto* player = RE::PlayerCharacter::GetSingleton();
            if (!player) {
                return nullptr;
            }
            const auto snapshot = WorldObservation::read(player->GetCurrentLocation(), player->GetParentCell());
            auto scene = ContextEvents::locationJson(snapshot);
            scene.erase("location_rid");
            scene.erase("cell_rid");
            for (const auto* key : {"name", "hold"}) {
                if (scene.contains(key)) {
                    scene[key] = Text::limit(scene[key].get<std::string>(), 256);
                }
            }
            return scene.empty() ? Json(nullptr) : std::move(scene);
        }

        // Requests the reply of the turn's frozen addressee; a narrator talked to without being selected sends
        // "addressed": true and never invites guests. A non-null
        // argTrigger marks automatic work, such as {"kind":"welcome","occurrence_id":<session>}, which the
        // server may skip; the reply then follows the same private path as any other. A book item sends
        // {"book":{"rid","op"}}, or a summary {"book_summary":{"rid"}}, alone: never with a scene, commentary,
        // trigger, addressed narrator or the other of the two. A random or
        // bored trigger's occurrence_id is also its operation_id, and it claims the lane only while no other
        // reply is pending and no manual work followed argManualSeen, the manualWork count its decision saw.
        bool generate(NarratorDialogue::Turn argTurn, Json argScene, bool argCommentary = false, bool argVoice = false, Json argTrigger = nullptr,
            std::optional<BookStep> argBook = std::nullopt, std::uint64_t argManualSeen = 0, std::function<void(int, const std::string&)> argAnswer = {}, std::string argInvitation = {},
            std::string argPrivateConversation = {}) {
            const auto& operation = argTurn.checkpoint;
            const auto admission = argTurn.admission;
            if (!operation.applied || !NarratorCheckpoint::current(operation) || !ChatView::narratorAdmissionCurrent(admission)) {
                return false;
            }
            const bool addressed = argTurn.addressee.addressed;
            if (argBook && (!argScene.is_null() || argCommentary || argVoice || !argTrigger.is_null() || addressed)) {
                return false;
            }
            if (addressed && (!argTrigger.is_null() || !argInvitation.empty())) {
                return false;
            }
            // A chorus line only answers the player, and only once the route has named its member.
            const bool group = argTurn.addressee.group;
            if (group && (argTurn.addressee.narratorId.empty() || argBook || !argTrigger.is_null() || argCommentary)) {
                return false;
            }
            const auto kind = field(argTrigger, "kind");
            const bool welcome = kind == "welcome";
            // A plugin turn is automatic like random and bored, but its occurrence is the turn, not the operation.
            const bool plugin = kind == "plugin";
            const bool automatic = kind == "random" || kind == "bored" || plugin;
            if (!argTrigger.is_null() && ((!welcome && !automatic) || (automatic && !Uuid::isValid(field(argTrigger, "occurrence_id"))))) {
                return false;
            }
            // A Smart Wait's operation is the wait itself, so the server tells of one wait at most once.
            const bool smartWait = argBook && argBook->op == SMART_WAIT;
            if (smartWait && !Uuid::isValid(argBook->rid)) {
                return false;
            }
            const bool joining = !argInvitation.empty();
            // A welcome, random or bored line or a book item of the selected narrator may be made by another chorus
            // member the server's decision model picks; only a server reporting narrator_automatic_speaker is asked.
            const bool chosen = !joining && !addressed && !group && !argCommentary &&
                                argTurn.addressee.narratorId == operation.applied->narratorId &&
                                (welcome || kind == "random" || kind == "bored" || (argBook && !smartWait)) &&
                                ServerHandshake::get().narratorAutomaticSpeaker();
            const auto id = joining ? argInvitation : automatic && !plugin ? field(argTrigger, "occurrence_id") : (smartWait ? argBook->rid : Uuid::random());
            auto body = request(operation, "generate", id);
            body["narrator_id"] = argTurn.addressee.narratorId;
            if (joining) {
                body["join_conversation"] = true;
            } else if (!argBook && argTrigger.is_null() && !addressed
                && ConversationRegistry::enabled()) {
                argPrivateConversation = Uuid::random();
            }
            if (!argPrivateConversation.empty()) {
                body["conversation_id"] = argPrivateConversation;
                body["generations"] = static_cast<int>(ServerHandshake::get().conversations().generations);
            }
            if (addressed) {
                body["addressed"] = true;
            }
            // A guest of a chorus chain is admitted by its invitation instead.
            if (group && !joining) {
                body["group"] = true;
            }
            if (argCommentary) {
                body["commentary"] = true;
            }
            if (!argScene.is_null()) {
                body["scene"] = std::move(argScene);
            }
            if (!argTrigger.is_null()) {
                body["trigger"] = std::move(argTrigger);
            }
            if (chosen) {
                body["speaker_choice"] = true;
            }
            if (smartWait) {
                body["smart_wait"] = {{"request_id", argBook->rid}};
            } else if (argBook && argBook->op == BOOK_SUMMARY) {
                body["book_summary"] = {{"rid", argBook->rid}};
            } else if (argBook) {
                body["book"] = {{"rid", argBook->rid}, {"op", argBook->op}};
            }
            // Only the selected narrator's own reply to the player's line may carry typed narrator actions.
            if (!joining && argTrigger.is_null() && !argBook && !argCommentary && !addressed &&
                (!group || argTurn.addressee.narratorId == operation.applied->narratorId)) {
                if (auto offered = NarratorActions::get().offer(operation.session, id); offered.is_array()) {
                    body[NarratorActions::CAPABILITY] = std::move(offered);
                }
            }
            PendingReply reply{operation, id, admission, argTurn.addressee, false, welcome};
            reply.addressee.chosen = chosen;
            // Every reply has a deadline, so a lost notice or reply never keeps the lane busy.
            if (welcome || automatic || argBook) {
                reply.resultDeadline = std::chrono::steady_clock::now() + AUTOMATIC_RESULT_WAIT;
            } else {
                reply.resultDeadline = std::chrono::steady_clock::now() + MANUAL_RESULT_WAIT;
            }
            reply.joining = joining;
            reply.conversationId = std::move(argPrivateConversation);
            reply.book = std::move(argBook);
            if (automatic) {
                reply.trigger = kind;
                reply.manualSeen = argManualSeen;
            }
            reply.answer = std::move(argAnswer);
            {
                std::lock_guard lock(pendingMutex);
                if (!NarratorCheckpoint::current(operation) || !triggerCurrent(reply) ||
                    (automatic && pending && NarratorCheckpoint::current(pending->operation) && !resultExpired(*pending))) {
                    return false;
                }
                pending = reply;
                if (automatic && !plugin) {
                    triggerReceipt = TriggerReceipt{id};
                }
            }
            const auto post = [&]() {
                if (argVoice && (!NarratorDialogue::isTarget(operation.session) || !NarratorCheckpoint::current(operation))) {
                    return false;
                }
                if (!triggerCurrent(reply)) {
                    return false;
                }
                return ApiClient::get().post(PATH, std::move(body), [reply](const ApiResponse& argResponse) {
                    if (reply.answer) {
                        const bool skip = argResponse.status == 200 && field(argResponse.body, "status") == "skipped";
                        reply.answer(argResponse.status, skip ? skipReason(argResponse.body) : std::string());
                    }
                    if (argResponse.status != 202) {
                        // A skip answer is honoured whatever the capabilities say. The receipt is marked skipped
                        // before the lane is freed, so the game thread never settles the line without it.
                        const bool skipped = argResponse.status == 200 && field(argResponse.body, "status") == "skipped";
                        if (skipped) {
                            markSkipped(reply);
                        }
                        discardReply(reply.operation, reply.id);
                        NarratorCheckpoint::finish(reply.operation);
                        if (skipped) {
                            noteSkipped(reply, skipReason(argResponse.body));
                            return;
                        }
                        // A welcome or trigger the server declines (disabled, cooldown or any refusal) is a quiet skip.
                        if (!reply.trigger.empty()) {
                            // Triggers never show a status; an outdated server is only named in the log.
                            const bool outdated = argResponse.status == 400 && !ServerHandshake::get().narratorTriggers();
                            spdlog::info("narrator_trigger_skipped kind={} reason={} status={}", reply.trigger, outdated ? "server_outdated" : "server",
                                argResponse.status);
                        } else if (reply.welcome) {
                            spdlog::info("narrator_welcome_skipped reason=server status={}", argResponse.status);
                        } else {
                            replyStatus(reply, refusalText(reply, argResponse.status), "server");
                        }
                    }
                }, operation.session.localEpoch);
            };
            const auto queued = argVoice ? ChatView::withNarratorAdmission(admission, true, post) : post();
            if (!queued) {
                discardReply(operation, id);
                NarratorCheckpoint::finish(operation);
            }
            return queued;
        }

        // Claim only the exact just-heard child. New input, a load or cancellation invalidates this witness.
        void continueConversation(const PendingReply& reply, const Manifest& child, const std::string& guestId, const std::string& invitation) {
            // Only a chorus chain may invite the selected narrator back as a guest.
            if (!Uuid::isValid(guestId) || !Uuid::isValid(invitation) || (!reply.addressee.group && guestId == child.narratorId) ||
                !ChatView::narratorAdmissionCurrent(reply.admission)) {
                return;
            }
            const auto entry = child.narrators.find(guestId);
            if (entry == child.narrators.end()) {
                return;
            }
            const auto definition = field(*entry, "definition_id");
            const Operation witness{reply.operation.session, reply.operation.generation, child.token, nullptr};
            const auto operation = NarratorCheckpoint::beginIfIdle(witness, child.narratorId, child.definitionId);
            if (operation && !generate(NarratorDialogue::Turn{*operation, reply.admission, Addressee{guestId, definition, false, reply.addressee.group}},
                    nullptr, false, false, nullptr, std::nullopt, 0, {}, invitation, reply.conversationId)) {
                NarratorCheckpoint::finish(*operation);
            }
        }

        // Sends one exclusive mutation that has already begun and applies its child. argApply, when set,
        // replaces NarratorCheckpoint::apply so a caller can check the child and apply it under its own lock;
        // argDone hears once, on the API worker, whether it was applied. When this returns false nothing was
        // sent and argDone is never called.
        bool postMutation(const Operation& argOperation, const char* argAction, std::string argNarrator, Json argSettings,
            std::function<bool(const Operation&, Manifest)> argApply = {}, std::function<void(bool)> argDone = {}) {
            setStatus(argOperation, {});
            SpeakerManager::get().stopObsoleteNarrator();
            if (!argOperation.parent.empty() && !argOperation.applied) {
                NarratorCheckpoint::abandon(argOperation);
                return false;
            }
            const auto id = Uuid::random();
            auto body = request(argOperation, argAction, id);
            body["narrator_id"] = std::move(argNarrator);
            if (!argSettings.is_null()) {
                body["settings"] = std::move(argSettings);
            }
            // An edit holding any prompt text is blamed on an outdated server when refused by one lacking narrator_prompt_texts.
            bool promptTexts = false;
            if (body.contains("settings") && body["settings"].is_object()) {
                for (const auto& text : CONTEXT_TEXTS) {
                    promptTexts = promptTexts || body["settings"].contains(text.first);
                }
            }
            const auto queued = ApiClient::get().post(PATH, std::move(body),
                [operation = argOperation, id, apply = std::move(argApply), done = std::move(argDone), promptTexts](const ApiResponse& argResponse) {
                    bool applied = false;
                    if (argResponse.status == 200 && matches(argResponse.body, operation, id)) {
                        if (auto child = manifestOf(argResponse.body)) {
                            applied = apply ? apply(operation, std::move(*child)) : NarratorCheckpoint::apply(operation, std::move(*child));
                            // Only an applied edit, selection or retirement can change the author seen by the diary.
                            if (applied && argResponse.body.value("confirm_diary", Json()) == true) {
                                Json confirmation{{"action", "confirm_diary"}, {"playthrough_id", operation.session.playthroughId},
                                    {"session_id", operation.session.sessionId}, {"operation_id", id}};
                                if (!ApiClient::get().post(PATH, std::move(confirmation), [](const ApiResponse& response) {
                                        if (response.status != 200) {
                                            spdlog::warn("narrator_diary_confirmation_failed status={}", response.status);
                                        }
                                    }, operation.session.localEpoch)) {
                                    spdlog::warn("narrator_diary_confirmation_not_queued");
                                }
                            }
                        }
                    }
                    if (!applied && argResponse.status == 400 && promptTexts && !ServerHandshake::get().narratorPromptTexts()) {
                        setStatus(operation, UPDATE_SERVER_TEXT);
                        NarratorCheckpoint::abandon(operation);
                    } else if (!applied) {
                        setStatus(operation, "The narrator change could not be saved.");
                        NarratorCheckpoint::abandon(operation);
                    }
                    if (done) {
                        done(applied);
                    }
                }, argOperation.session.localEpoch);
            if (!queued) {
                NarratorCheckpoint::abandon(argOperation);
            }
            return queued;
        }

        bool mutate(const LoadSession& argSession, const char* argAction, std::string argNarrator, std::string_view argExpectedParent, Json argSettings = {},
            std::function<void(bool)> argDone = {}) {
            // The chat editor's path: any entry, created when it is new, under the current parent.
            if (!Uuid::isValid(argNarrator)) {
                return false;
            }
            const auto operation = NarratorCheckpoint::begin(argSession, true, argExpectedParent);
            if (!operation) {
                return false;
            }
            return postMutation(*operation, argAction, std::move(argNarrator), std::move(argSettings), {}, std::move(argDone));
        }

        // The welcome a restored manifest allows, frozen from that exact manifest: its selected ordinary
        // narrator must have welcome_enabled exactly true, so a disabled or legacy definition sends nothing.
        // The server still decides opt-in and cooldown.
        std::optional<ArmedWelcome> welcomeOf(const Operation& argRestore, const Manifest& argSaved) {
            if (argSaved.narratorId.empty() || !Uuid::isValid(argRestore.session.sessionId)) {
                return std::nullopt;
            }
            // manifestOf already checked that the selection is an ordinary entry with object settings.
            const auto& settings = argSaved.narrators.at(argSaved.narratorId).at("settings");
            const auto enabled = settings.find("welcome_enabled");
            if (enabled == settings.end() || !enabled->is_boolean() || !enabled->get<bool>()) {
                spdlog::info("narrator_welcome_skipped reason=disabled");
                return std::nullopt;
            }
            return ArmedWelcome{argRestore, argSaved.narratorId, argSaved.definitionId,
                std::chrono::steady_clock::now() + NarratorDialogue::WELCOME_WINDOW};
        }

        // Removes the armed welcome only while it is still the one argRestore armed; true when it was.
        bool retireWelcome(const Operation& argRestore, const char* argReason) {
            {
                std::lock_guard lock(welcomeMutex);
                if (!armedWelcome || armedWelcome->restore.session != argRestore.session ||
                    armedWelcome->restore.generation != argRestore.generation || armedWelcome->restore.parent != argRestore.parent) {
                    return false;
                }
                armedWelcome.reset();
                welcomeArmed = false;
            }
            if (argReason) {
                spdlog::info("narrator_welcome_retired reason={}", argReason);
            }
            return true;
        }

        // One sync_authored request frozen against the load, parent and checkpoint generation that sent it.
        struct AuthoredFlight {
            std::uint64_t attempt = 0;
            LoadSession session;
            std::uint64_t generation = 0;
            std::string parent;
            std::string operationId;
            std::uint64_t handshakeGeneration = 0;
            std::shared_ptr<const Manifest> applied;
        };

        enum class AuthoredOutcome { Settled, Retry, Again };

        constexpr auto AUTHORED_RETRY_LIMIT = 4;
        constexpr auto AUTHORED_APPLY_LIMIT = 8;
        constexpr auto AUTHORED_RETRY_BASE = std::chrono::seconds(2);
        constexpr auto AUTHORED_HEALTH_PATH = "/api/v1/health";

        std::mutex authoredMutex;
        std::optional<LoadSession> saveReadySession;
        std::optional<LoadSession> eligibleSession;
        std::optional<AuthoredFlight> authoredFlight;
        std::uint64_t authoredAttempt = 0;
        std::uint64_t authoredSeenGeneration = 0;
        std::uint64_t authoredRefusedGeneration = 0;
        std::uint64_t authoredSettledGeneration = 0;
        std::optional<LoadSession> authoredSettledSession;
        int authoredFailures = 0;
        int authoredAppliedCount = 0;
        bool authoredHealthWait = false;
        std::chrono::steady_clock::time_point authoredNotBefore{};
        // Set while a child is applied and an armed welcome is retargeted, so the welcome is not retired in between.
        std::atomic_bool authoredApplyHold{false};

        void tryAuthoredSync(bool argFromHealthFollow = false);

        // True when two manifests are the same checkpoint, selection, definitions, history and reading.
        bool sameManifestIdentity(const Manifest& argBase, const Manifest& argChild) {
            return argBase.token == argChild.token && argBase.narratorId == argChild.narratorId &&
                   argBase.definitionId == argChild.definitionId && argBase.name == argChild.name &&
                   argBase.narrators == argChild.narrators && argBase.history == argChild.history &&
                   argBase.addressedId == argChild.addressedId && argBase.addressedHistory == argChild.addressedHistory &&
                   argBase.book == argChild.book;
        }

        // Only an explicit web selection may change the displayed transcript.
        // An omitted addressed history or book is copied from the base so the applied child does not drop them.
        // Returns a reason code when the child must be rejected, or null when it may be applied.
        const char* authoredChildPreserved(const Manifest& argBase, Manifest& argChild, std::string_view argSelection = {}) {
            const bool switched = argChild.narratorId != argBase.narratorId;
            if (switched && (argSelection.empty() || argSelection != argChild.narratorId)) {
                return "selection";
            }
            if (!switched && argChild.history != argBase.history) {
                return "history";
            }
            if (argChild.addressedId.empty()) {
                argChild.addressedId = argBase.addressedId;
                argChild.addressedHistory = argBase.addressedHistory;
            } else if (argChild.addressedId != argBase.addressedId || argChild.addressedHistory != argBase.addressedHistory) {
                return "addressed";
            }
            if (argChild.book.is_null()) {
                argChild.book = argBase.book;
            } else if (argChild.book != argBase.book) {
                return "book";
            }
            return nullptr;
        }

        // The echoed envelope must name this flight. A later flight or load never accepts it.
        bool authoredEnvelope(const Json& argBody, const AuthoredFlight& argFlight) {
            return argBody.is_object() && argBody.contains("parent") && argBody.contains("operation_id") &&
                   (argFlight.parent.empty() ? argBody["parent"].is_null() : field(argBody, "parent") == argFlight.parent) &&
                   field(argBody, "operation_id") == argFlight.operationId &&
                   field(argBody, "session_id") == argFlight.session.sessionId &&
                   field(argBody, "playthrough_id") == argFlight.session.playthroughId &&
                   LoadEpoch::matches(argFlight.session);
        }

        // Caller does not hold authoredMutex. Closes this flight and either settles it, waits to retry, or
        // asks once more after a child was applied. A superseded attempt does nothing.
        void completeAuthored(std::uint64_t argAttempt, AuthoredOutcome argOutcome, const char* argReason) {
            bool follow = false;
            {
                std::lock_guard lock(authoredMutex);
                if (!authoredFlight || authoredFlight->attempt != argAttempt) {
                    return;
                }
                const auto session = authoredFlight->session;
                const auto generation = authoredFlight->handshakeGeneration;
                authoredFlight.reset();
                if (argOutcome == AuthoredOutcome::Retry) {
                    authoredFailures = (std::min)(authoredFailures + 1, AUTHORED_RETRY_LIMIT);
                    const auto shift = (std::min)(authoredFailures - 1, 4);
                    authoredNotBefore = std::chrono::steady_clock::now() + AUTHORED_RETRY_BASE * (1 << shift);
                    spdlog::info("narrator_authored_sync_retry reason={}", argReason);
                    return;
                }
                if (argOutcome == AuthoredOutcome::Again) {
                    authoredAppliedCount += 1;
                    if (authoredAppliedCount < AUTHORED_APPLY_LIMIT) {
                        follow = true;
                    } else {
                        authoredSettledSession = session;
                        authoredSettledGeneration = generation;
                        spdlog::info("narrator_authored_sync_settled reason=limit");
                    }
                } else {
                    authoredFailures = 0;
                    authoredAppliedCount = 0;
                    authoredSettledSession = session;
                    authoredSettledGeneration = generation;
                    spdlog::info("narrator_authored_sync_settled reason={}", argReason);
                }
            }
            if (follow) {
                tryAuthoredSync();
            }
        }

        // Points an armed welcome at the newly applied narrator, preserving the original deadline.
        void retargetWelcome(const AuthoredFlight& argFlight, const Manifest& argChild) {
            std::lock_guard lock(welcomeMutex);
            if (!armedWelcome || armedWelcome->restore.session != argFlight.session ||
                armedWelcome->restore.generation != argFlight.generation || armedWelcome->restore.parent != argFlight.parent ||
                argChild.narratorId.empty()) {
                return;
            }
            armedWelcome->narratorId = argChild.narratorId;
            armedWelcome->definitionId = argChild.definitionId;
            armedWelcome->restore.parent = argChild.token;
            armedWelcome->restore.applied = std::make_shared<const Manifest>(argChild);
        }

        // API worker. The answer acts only for the flight that sent it.
        void handleAuthoredResponse(std::uint64_t argAttempt, const ApiResponse& argResponse) {
            AuthoredFlight flight;
            {
                std::lock_guard lock(authoredMutex);
                if (!authoredFlight || authoredFlight->attempt != argAttempt) {
                    return;
                }
                flight = *authoredFlight;
            }
            if (argResponse.withdrawn || !LoadEpoch::matches(flight.session)) {
                std::lock_guard lock(authoredMutex);
                if (authoredFlight && authoredFlight->attempt == argAttempt) {
                    authoredFlight.reset();
                }
                return;
            }
            if (argResponse.status == 400 || argResponse.status == 404) {
                {
                    std::lock_guard lock(authoredMutex);
                    if (!authoredFlight || authoredFlight->attempt != argAttempt) {
                        return;
                    }
                    authoredRefusedGeneration = flight.handshakeGeneration;
                }
                spdlog::info("narrator_authored_sync_unsupported status={}", argResponse.status);
                completeAuthored(argAttempt, AuthoredOutcome::Settled, "unsupported");
                return;
            }
            if (argResponse.status == 0 || argResponse.status == 408 || argResponse.status == 429 || argResponse.status >= 500) {
                completeAuthored(argAttempt, AuthoredOutcome::Retry, "transport");
                return;
            }
            if (argResponse.status != 200 || !authoredEnvelope(argResponse.body, flight)) {
                completeAuthored(argAttempt, AuthoredOutcome::Settled, "rejected");
                return;
            }
            const bool tokenAbsent = !argResponse.body.contains("token") || argResponse.body["token"].is_null() ||
                                     field(argResponse.body, "token").empty();
            if (flight.parent.empty() && tokenAbsent) {
                completeAuthored(argAttempt, AuthoredOutcome::Settled, "unchanged");
                return;
            }
            auto manifest = manifestOf(argResponse.body);
            if (!manifest || !Uuid::isValid(manifest->token)) {
                completeAuthored(argAttempt, AuthoredOutcome::Settled, "rejected");
                return;
            }
            if (manifest->token == flight.parent) {
                const bool unchanged = flight.applied && flight.applied->token == flight.parent &&
                                       !authoredChildPreserved(*flight.applied, *manifest) &&
                                       sameManifestIdentity(*flight.applied, *manifest);
                completeAuthored(argAttempt, AuthoredOutcome::Settled, unchanged ? "unchanged" : "identity");
                return;
            }
            if (flight.applied) {
                if (const char* reason = authoredChildPreserved(*flight.applied, *manifest, field(argResponse.body, "authored_selection"))) {
                    completeAuthored(argAttempt, AuthoredOutcome::Settled, reason);
                    return;
                }
            }
            // Holds the welcome poll across apply and retarget, including when apply throws.
            struct ApplyHold {
                // The welcome poll sees the hold and leaves an armed welcome in place.
                ApplyHold() { authoredApplyHold.store(true); }
                // Clears the hold on every exit so a later welcome poll can run.
                ~ApplyHold() { authoredApplyHold.store(false); }
            } hold;
            const bool applied = NarratorCheckpoint::applyIdleChild(flight.session, flight.generation, flight.parent, *manifest);
            if (applied) {
                retargetWelcome(flight, *manifest);
            }
            if (!applied) {
                completeAuthored(argAttempt, AuthoredOutcome::Retry, "stale");
                return;
            }
            spdlog::info("narrator_authored_sync_applied");
            completeAuthored(argAttempt, AuthoredOutcome::Again, "applied");
        }

        // Any thread. Queues at most one sync_authored when this load is server-ready, its parent was
        // restored or it had no checkpoint, and this connection has not already settled the question.
        void tryAuthoredSync(bool argFromHealthFollow) {
            LoadSession session;
            bool waitForHealth = false;
            {
                std::lock_guard lock(authoredMutex);
                const auto now = std::chrono::steady_clock::now();
                if (authoredFlight || now < authoredNotBefore || !saveReadySession || !eligibleSession ||
                    *saveReadySession != *eligibleSession || !LoadEpoch::matches(*eligibleSession)) {
                    return;
                }
                const auto capability = ServerHandshake::get().narratorAuthoredSync();
                const auto handshakeGeneration = ServerHandshake::get().connectionGeneration();
                if (handshakeGeneration != authoredSeenGeneration) {
                    authoredSeenGeneration = handshakeGeneration;
                    authoredFailures = 0;
                    authoredAppliedCount = 0;
                    authoredNotBefore = {};
                }
                if (authoredSettledSession && *authoredSettledSession == *eligibleSession &&
                    authoredSettledGeneration == handshakeGeneration) {
                    return;
                }
                if (authoredFailures >= AUTHORED_RETRY_LIMIT || handshakeGeneration == authoredRefusedGeneration ||
                    capability == ServerHandshake::NarratorAuthoredSync::Offline ||
                    capability == ServerHandshake::NarratorAuthoredSync::Disabled) {
                    return;
                }
                if (capability == ServerHandshake::NarratorAuthoredSync::Pending) {
                    // The follow-up itself found health still pending, so it waits instead of queuing another.
                    if (argFromHealthFollow || authoredHealthWait) {
                        if (argFromHealthFollow) {
                            authoredNotBefore = std::chrono::steady_clock::now() + AUTHORED_RETRY_BASE;
                        }
                        return;
                    }
                    authoredHealthWait = true;
                    waitForHealth = true;
                } else if (capability != ServerHandshake::NarratorAuthoredSync::Enabled) {
                    return;
                }
                session = *eligibleSession;
            }
            if (waitForHealth) {
                // Queued behind the handshake's own health request, so its callback sees that answer.
                // It does not stay on the worker: the callback only decides whether to post the sync.
                const bool queued = ApiClient::get().get(AUTHORED_HEALTH_PATH, [](const ApiResponse&) {
                    {
                        std::lock_guard lock(authoredMutex);
                        authoredHealthWait = false;
                    }
                    tryAuthoredSync(true);
                });
                if (!queued) {
                    std::lock_guard lock(authoredMutex);
                    authoredHealthWait = false;
                    authoredNotBefore = std::chrono::steady_clock::now() + AUTHORED_RETRY_BASE;
                }
                return;
            }
            const auto witnessed = NarratorCheckpoint::idle(session);
            if (!witnessed || witnessed->session != session) {
                return;
            }
            AuthoredFlight flight;
            {
                std::lock_guard lock(authoredMutex);
                if (authoredFlight || !saveReadySession || !eligibleSession || *saveReadySession != session ||
                    *eligibleSession != session || !LoadEpoch::matches(session)) {
                    return;
                }
                const auto handshakeGeneration = ServerHandshake::get().connectionGeneration();
                if (authoredSettledSession && *authoredSettledSession == session && authoredSettledGeneration == handshakeGeneration) {
                    return;
                }
                if (handshakeGeneration == authoredRefusedGeneration) {
                    return;
                }
                flight.attempt = ++authoredAttempt;
                flight.session = session;
                flight.generation = witnessed->generation;
                flight.parent = witnessed->parent;
                flight.operationId = Uuid::random();
                flight.handshakeGeneration = handshakeGeneration;
                flight.applied = witnessed->applied;
                authoredFlight = flight;
            }
            Operation operation{flight.session, flight.generation, flight.parent, flight.applied};
            const auto queued = ApiClient::get().post(PATH, request(operation, "sync_authored", flight.operationId),
                [attempt = flight.attempt](const ApiResponse& argResponse) { handleAuthoredResponse(attempt, argResponse); },
                flight.session.localEpoch);
            if (!queued) {
                completeAuthored(flight.attempt, AuthoredOutcome::Retry, "not_queued");
                return;
            }
            spdlog::info("narrator_authored_sync_requested parent_present={}", !flight.parent.empty());
        }

        // The load may sync once it has no saved checkpoint, or its saved parent has been restored.
        void noteNarratorEligible(const LoadSession& argSession) {
            if (!LoadEpoch::matches(argSession)) {
                return;
            }
            {
                std::lock_guard lock(authoredMutex);
                eligibleSession = argSession;
            }
            tryAuthoredSync();
        }

        // True while an authored child is being applied. The welcome poll waits instead of retiring.
        bool authoredApplyHeld() {
            return authoredApplyHold.load();
        }
    }

    void NarratorDialogue::onLoad(const LoadSession& argSession, LoadOrigin argOrigin) {
        {
            std::lock_guard lock(pendingMutex);
            if (profileRequest && profileRequest->operation.session != argSession) {
                profileRequest->stop.request_stop();
                profileRequest.reset();
            }
        }
        if (NarratorCheckpoint::view(argSession)) {
            return;
        }
        const auto operation = NarratorCheckpoint::begin(argSession, true);
        if (!operation) {
            return;
        }
        // No saved checkpoint (a new game, or a save made without narrators): nothing to restore or welcome.
        if (operation->parent.empty()) {
            NarratorCheckpoint::abandon(*operation);
            noteNarratorEligible(operation->session);
            return;
        }
        const bool ready = argOrigin == LoadOrigin::LoadReady;
        const auto queued = ApiClient::get().post(PATH, request(*operation, "resolve"), [operation = *operation, ready](const ApiResponse& argResponse) {
            if (argResponse.status == 200 && matches(argResponse.body, operation, {})) {
                if (auto saved = manifestOf(argResponse.body)) {
                    setStatus(operation, {});
                    // Frozen before the restore: a later chat retry restores without ever arming a welcome.
                    auto welcome = ready ? welcomeOf(operation, *saved) : std::nullopt;
                    if (NarratorCheckpoint::restore(operation, std::move(*saved))) {
                        // A late callback of an older load never replaces a newer load's welcome.
                        bool armed = false;
                        if (welcome) {
                            std::lock_guard lock(welcomeMutex);
                            if (!armedWelcome || armedWelcome->restore.session.localEpoch < welcome->restore.session.localEpoch) {
                                armedWelcome = std::move(welcome);
                                welcomeArmed = armed = true;
                            }
                        }
                        if (armed) {
                            spdlog::info("narrator_welcome_armed");
                        }
                        noteNarratorEligible(operation.session);
                        return;
                    }
                }
            }
            spdlog::warn("saved_narrator_unavailable");
            NarratorCheckpoint::abandon(operation);
        }, argSession.localEpoch);
        if (!queued) {
            NarratorCheckpoint::abandon(*operation);
        }
    }

    // Waits, frame by frame, for the closed game world: loading done, no menu, chat closed, game in the
    // foreground, nothing speaking or recording and no narrator reply pending. Then the welcome is consumed
    // and begins only if the restore is still the newest narrator work, so a manual turn always wins.
    void NarratorDialogue::onSaveServerReady(const LoadSession& argSession) {
        // The save answer is what makes this load server-ready. A late answer for an older load is ignored.
        if (!LoadEpoch::matches(argSession)) {
            return;
        }
        {
            std::lock_guard lock(authoredMutex);
            saveReadySession = argSession;
        }
        tryAuthoredSync();
    }

    void NarratorDialogue::onServerConnected() {
        // A new link may serve a server that now has authored edits. Drop the backoff and ask again.
        {
            std::lock_guard lock(authoredMutex);
            authoredNotBefore = {};
            authoredFailures = 0;
        }
        tryAuthoredSync();
    }

    void NarratorDialogue::pollAuthoredSync() {
        // The player update is the clock for a retry. Nothing is sent until the backoff has elapsed.
        tryAuthoredSync();
    }

    void NarratorDialogue::pollWelcome() {
        if (authoredApplyHeld() || !welcomeArmed.load()) {
            return;
        }
        std::optional<ArmedWelcome> welcome;
        {
            std::lock_guard lock(welcomeMutex);
            welcome = armedWelcome;
        }
        if (!welcome) {
            return;
        }
        if (std::chrono::steady_clock::now() >= welcome->deadline) {
            retireWelcome(welcome->restore, "expired");
            return;
        }
        if (!NarratorCheckpoint::current(welcome->restore)) {
            retireWelcome(welcome->restore, "superseded");
            return;
        }
        const auto admission = ChatView::narratorVoiceAdmission();
        if (admission == 0 || SpeakerManager::get().busyForCompanionComment() || hasPendingReply()) {
            return;
        }
        // Consumed from here: whatever follows, this load never tries another welcome.
        if (!retireWelcome(welcome->restore, nullptr)) {
            return;
        }
        std::optional<Operation> operation;
        ChatView::withNarratorAdmission(admission, true, [&]() {
            operation = NarratorCheckpoint::beginIfIdle(welcome->restore, welcome->narratorId, welcome->definitionId);
            return operation.has_value();
        });
        const auto addressee = operation && operation->applied ? addresseeOf(*operation->applied, {}) : std::nullopt;
        if (!addressee) {
            if (operation) {
                NarratorCheckpoint::abandon(*operation);
            }
            spdlog::info("narrator_welcome_skipped reason=not_idle");
            return;
        }
        Json trigger{{"kind", "welcome"}, {"occurrence_id", operation->session.sessionId}};
        if (!generate(Turn{*operation, admission, *addressee}, nullptr, false, false, std::move(trigger))) {
            NarratorCheckpoint::abandon(*operation);
            spdlog::info("narrator_welcome_skipped reason=not_queued");
            return;
        }
        spdlog::info("narrator_welcome_requested");
    }

    // The press happens with the book menu open, so no admission is current yet: the raw admission is frozen
    // instead, and any menu that opens, focus loss or load after the press changes it. Beginning here retires
    // older narrator work and its playback, as any player turn does; an armed welcome becomes stale too.
    bool NarratorDialogue::requestBook(const LoadSession& argSession, const std::string& argRid) {
        // The press happens in the book menu, where the chat cannot show a status, so each refusal is a short notice.
        const auto refuse = [](const char* argReason, const std::string& argText) {
            spdlog::info("narrator_book_refused reason={}", argReason);
            RE::SendHUDMessage::ShowHUDMessage(("CHIM: " + argText).c_str(), nullptr, false);
            return false;
        };
        const auto admission = ChatView::narratorAdmissionWitness();
        const auto view = NarratorCheckpoint::view(argSession);
        if (!view || view->narratorId.empty() || argRid.empty()) {
            return refuse("no_narrator", "Select a private narrator first to have this book read.");
        }
        // The reading starts from the player update; without that hook it would never begin.
        if (!GameEvents::playerUpdateHooked()) {
            return refuse("no_player_update", "Narrator book readings need Skyrim 1.6.1170 or Skyrim VR 1.4.15.");
        }
        if (admission == 0) {
            return refuse("no_admission", view->name + " cannot read right now.");
        }
        ++manualWork;
        const auto operation = NarratorCheckpoint::begin(argSession, false, {}, view->narratorId + "/" + view->definitionId);
        if (!operation || !operation->applied) {
            return refuse("not_ready", view->name + " is busy. Try again in a moment.");
        }
        supersedePending(argSession, "new_turn");
        SpeakerManager::get().stopObsoleteNarrator();
        // Only the applied checkpoint says the reading of this book waits for the player; anything else starts,
        // and the server continues a valid reading of the same book from its confirmed progress.
        const auto& applied = *operation->applied;
        const bool waiting = field(applied.book, "rid") == argRid && field(applied.book, "status") == BOOK_WAITING;
        armBook(ArmedBook{*operation, applied.narratorId, applied.definitionId, BookStep{argRid, waiting ? BOOK_RESUME : BOOK_START}, admission,
            std::chrono::steady_clock::now() + BOOK_WINDOW});
        return true;
    }

    std::optional<NarratorDialogue::BookSummaryClaim> NarratorDialogue::claimBookSummary(const LoadSession& argSession) {
        // Only the approved definition the applied checkpoint holds decides; manifestOf already made sure a
        // selection is an ordinary entry. Anything but a JSON true leaves the press with the NPC summary.
        const auto view = NarratorCheckpoint::view(argSession);
        if (!view || view->narratorId.empty() || !Uuid::isValid(view->definitionId)) {
            return std::nullopt;
        }
        const auto entry = view->narrators.find(view->narratorId);
        if (entry == view->narrators.end() || !entry->is_object()) {
            return std::nullopt;
        }
        const auto settings = entry->find("settings");
        if (settings == entry->end() || !settings->is_object()) {
            return std::nullopt;
        }
        const auto enabled = settings->find(BOOKS_ONLY_NARRATOR);
        if (enabled == settings->end() || !enabled->is_boolean() || !enabled->get<bool>()) {
            return std::nullopt;
        }
        // The summary starts from the player update. Without that hook it never would, so the press keeps the NPC summary.
        if (!GameEvents::playerUpdateHooked()) {
            spdlog::info("narrator_book_summary_unclaimed reason=no_player_update");
            return std::nullopt;
        }
        return BookSummaryClaim{argSession, view->narratorId, view->definitionId, view->token};
    }

    // The press happens with the book menu open, so, as for a reading, the raw admission is frozen and any
    // menu, focus loss or load after the press retires the summary. Other narrator work already waiting is
    // never superseded: the press is refused instead, and is never handed to an NPC either.
    bool NarratorDialogue::requestBookSummary(const BookSummaryClaim& argClaim, const std::string& argRid, bool argRecorded) {
        const auto refuse = [&argClaim](const char* argReason, std::string_view argText) {
            spdlog::info("narrator_book_summary_refused reason={}", argReason);
            noteStatus(argClaim.session, argText);
            return false;
        };
        if (!argRecorded || argRid.empty()) {
            return refuse("not_recorded", "The narrator can summarize this book once it has been recorded. Reopen the book and try again.");
        }
        const auto admission = ChatView::narratorAdmissionWitness();
        if (admission == 0) {
            return refuse("no_admission", "The narrator cannot summarize this book right now.");
        }
        if (hasPendingReply() || bookArmed.load()) {
            return refuse("busy", "The narrator is still busy. Try again once it has finished.");
        }
        ++manualWork;
        // The frozen parent and definition must still be the applied ones, so an edit, selection or restore
        // since the claim refuses the press rather than speaking with another definition.
        const auto operation = NarratorCheckpoint::begin(argClaim.session, false, argClaim.parent, argClaim.narratorId + "/" + argClaim.definitionId);
        if (!operation || !operation->applied) {
            return refuse("not_ready", "The narrator cannot summarize this book right now.");
        }
        supersedePending(argClaim.session, "new_turn");
        SpeakerManager::get().stopObsoleteNarrator();
        armBook(ArmedBook{*operation, argClaim.narratorId, argClaim.definitionId, BookStep{argRid, BOOK_SUMMARY}, admission,
            std::chrono::steady_clock::now() + BOOK_WINDOW});
        return true;
    }

    bool NarratorDialogue::hasSelectedNarrator(const LoadSession& argSession) {
        // Only the selected narrator of the applied checkpoint tells of a wait.
        const auto view = NarratorCheckpoint::view(argSession);
        if (!view || view->narratorId.empty() || !Uuid::isValid(view->definitionId)) {
            return false;
        }
        const auto entry = view->narrators.find(view->narratorId);
        return entry != view->narrators.end() && entry->is_object();
    }

    // The wait's time.skip is queued first on the same request queue, so the server has stored it before this
    // generate arrives. The item freezes the selected narrator and checkpoint now and starts once the Wait menu and
    // every other menu have closed; other narrator work already waiting keeps its place and the scene is dropped.
    bool NarratorDialogue::requestSmartWait(const LoadSession& argSession, const std::string& argWaitRequestId) {
        const auto refuse = [&argSession](const char* argReason) {
            spdlog::info("narrator_smart_wait_refused reason={}", argReason);
            const auto shown = NarratorCheckpoint::view(argSession);
            const auto name = shown && !shown->name.empty() ? shown->name : std::string("The narrator");
            const auto text = name + " could not tell of your Smart Wait.";
            noteStatus(argSession, text);
            RE::SendHUDMessage::ShowHUDMessage(("CHIM: " + text).c_str(), nullptr, false);
            return false;
        };
        if (!Uuid::isValid(argWaitRequestId)) {
            return refuse("no_wait_id");
        }
        if (!GameEvents::playerUpdateHooked()) {
            return refuse("no_player_update");
        }
        const auto view = NarratorCheckpoint::view(argSession);
        if (!hasSelectedNarrator(argSession) || !view) {
            return refuse("no_narrator");
        }
        if (hasPendingReply() || bookArmed.load()) {
            return refuse("busy");
        }
        ++manualWork;
        const auto operation = NarratorCheckpoint::begin(argSession, false, view->token, view->narratorId + "/" + view->definitionId);
        if (!operation || !operation->applied) {
            return refuse("not_ready");
        }
        supersedePending(argSession, "new_turn");
        SpeakerManager::get().stopObsoleteNarrator();
        armBook(ArmedBook{*operation, view->narratorId, view->definitionId, BookStep{argWaitRequestId, SMART_WAIT}, 0,
            std::chrono::steady_clock::now() + BOOK_WINDOW});
        return true;
    }

    void NarratorDialogue::retireBook(const char* argReason) {
        // Unconditional: the player asked for something else, so no armed item may start afterwards.
        {
            std::lock_guard lock(bookMutex);
            if (!armedBook) {
                return;
            }
            armedBook.reset();
            bookArmed = false;
        }
        spdlog::info("narrator_book_retired reason={}", argReason);
    }

    // Waits, frame by frame, for the closed game world under the exact admission frozen with the item: a
    // menu, focus loss or load since then retires it rather than waiting for a newer admission. Then the
    // item is consumed and begins only if its witness is still the newest narrator work.
    void NarratorDialogue::pollBook() {
        if (!bookArmed.load()) {
            return;
        }
        std::optional<ArmedBook> item;
        {
            std::lock_guard lock(bookMutex);
            item = armedBook;
        }
        if (!item) {
            return;
        }
        // Removes the slot only while it still holds this item, so a newer request is never dropped.
        const auto take = [&item](const char* argReason) {
            {
                std::lock_guard lock(bookMutex);
                if (!armedBook || armedBook->witness.session != item->witness.session || armedBook->witness.generation != item->witness.generation ||
                    armedBook->witness.parent != item->witness.parent || armedBook->step.op != item->step.op) {
                    return false;
                }
                armedBook.reset();
                bookArmed = false;
            }
            if (argReason) {
                spdlog::info("narrator_book_retired op={} reason={}", item->step.op, argReason);
            }
            return true;
        };
        if (std::chrono::steady_clock::now() >= item->deadline) {
            take("expired");
            return;
        }
        if (!NarratorCheckpoint::current(item->witness)) {
            take("superseded");
            return;
        }
        // A Smart Wait is armed while the Wait menu may still be closing, so it freezes no admission (0): it takes the
        // first closed-world admission instead. Every other item keeps the exact admission frozen with it.
        const bool frozen = item->step.op != SMART_WAIT;
        if (frozen && ChatView::narratorAdmissionWitness() != item->admission) {
            take("blocking_transition");
            return;
        }
        // Zero while any menu is still open, the chat is focused or a voice take runs.
        const auto admission = ChatView::narratorVoiceAdmission();
        if (admission == 0 || SpeakerManager::get().busyForCompanionComment() || hasPendingReply()) {
            return;
        }
        if (frozen && admission != item->admission) {
            take("blocking_transition");
            return;
        }
        // Consumed from here: a refused item is never retried.
        if (!take(nullptr)) {
            return;
        }
        std::optional<Operation> operation;
        ChatView::withNarratorAdmission(admission, true, [&]() {
            operation = NarratorCheckpoint::beginIfIdle(item->witness, item->narratorId, item->definitionId);
            return operation.has_value();
        });
        const auto addressee = operation && operation->applied ? addresseeOf(*operation->applied, {}) : std::nullopt;
        if (!addressee) {
            if (operation) {
                NarratorCheckpoint::abandon(*operation);
            }
            spdlog::info("narrator_book_skipped op={} reason=not_idle", item->step.op);
            return;
        }
        const auto op = item->step.op;
        if (!generate(Turn{*operation, admission, *addressee}, nullptr, false, false, nullptr, std::move(item->step))) {
            NarratorCheckpoint::abandon(*operation);
            spdlog::info("narrator_book_skipped op={} reason=not_queued", op);
            return;
        }
        spdlog::info("narrator_book_requested op={}", op);
    }

    // Uses the existing pending reply; no new narrator state.
    bool NarratorDialogue::hasPendingReply() {
        reapExpired();
        std::lock_guard lock(pendingMutex);
        return pending && NarratorCheckpoint::current(pending->operation) && !resultExpired(*pending);
    }

    bool NarratorDialogue::hasPendingReplyOtherThan(const std::string& argChain) {
        // The same test as hasPendingReply under the same lock; only the quest occurrence's own claim is exempt.
        std::lock_guard lock(pendingMutex);
        return pending && NarratorCheckpoint::current(pending->operation) && !resultExpired(*pending) &&
               !(pending->trigger == "quest" && pending->id == argChain);
    }

    std::uint64_t NarratorDialogue::manualWorkCount() {
        // The same count that retires a random or bored line, so quest work yields to the player in the same way.
        return manualWork.load();
    }

    void NarratorDialogue::onMessageAvailable(const Json& argFrame) {
        if (field(argFrame, "message_type") != "narrator" || !argFrame.contains("message_id") ||
            !argFrame["message_id"].is_number_integer()) {
            return;
        }
        const auto epoch = LoadEpoch::ready();
        if (epoch == 0) {
            return;
        }
        const auto id = argFrame["message_id"].get<std::int64_t>();
        if (id < 1) {
            return;
        }
        ApiClient::get().get(MESSAGE_PATH + std::to_string(id), [epoch](const ApiResponse& argResponse) {
            if (argResponse.status != 200 || !argResponse.body.is_object() || !argResponse.body.contains("payload")) {
                return;
            }
            const auto& notice = argResponse.body["payload"];
            std::optional<PendingReply> reply;
            {
                std::lock_guard lock(pendingMutex);
                if (!pending || pending->fetching || resultExpired(*pending) || pending->operation.session.localEpoch != epoch ||
                    field(notice, "session_id") != pending->operation.session.sessionId ||
                    field(notice, "playthrough_id") != pending->operation.session.playthroughId ||
                    field(notice, "operation_id") != pending->id || !NarratorCheckpoint::current(pending->operation)) {
                    return;
                }
                pending->fetching = true;
                reply = *pending;
            }
            // A quest comment's narrator reply follows only the release of its own NPC reservation; a reservation
            // already chosen, retired or expired ends the reply here, whichever came first, the notice or the answer.
            if (!questReleased(*reply)) {
                discardReply(reply->operation, reply->id);
                spdlog::info("quest_comment_retired chain_id={} reason=reservation_lost", reply->id);
                return;
            }
            if (field(notice, "outcome") != "ready") {
                discardReply(reply->operation, reply->id);
                replyStatus(*reply, "The narrator could not prepare a reply.", "not_prepared");
                return;
            }
            const auto body = request(reply->operation, "reply", reply->id);
            if (!ApiClient::get().post(PATH, body, [reply = *reply](const ApiResponse& argResult) {
                    present(reply, argResult);
                    discardReply(reply.operation, reply.id);
                }, epoch)) {
                discardReply(reply->operation, reply->id);
            }
        }, epoch);
    }

    void NarratorDialogue::dropPendingAutomatic(const char* argReason) {
        // Only lines nobody asked for. One already handed to the speaker is the speaker's to finish or drop.
        std::optional<PendingReply> dropped;
        {
            std::lock_guard lock(pendingMutex);
            if (!pending || !automaticLine(*pending)) {
                return;
            }
            dropped = std::move(pending);
            pending.reset();
        }
        noteTriggerEnded(*dropped, false);
        NarratorCheckpoint::finish(dropped->operation);
        cancelDropped(dropped, argReason);
        spdlog::info("narrator_automatic_dropped reason={}", argReason);
    }

    void NarratorDialogue::cancel(const LoadSession& argSession, const char* argReason) {
        ++manualWork;
        std::optional<PendingReply> dropped;
        {
            std::lock_guard lock(pendingMutex);
            NarratorCheckpoint::cancel(argSession);
            if (profileRequest && profileRequest->operation.session == argSession) {
                profileRequest->stop.request_stop();
                profileRequest.reset();
                statusText.clear();
            }
            if (pending && pending->operation.session == argSession) {
                dropped = std::move(pending);
                pending.reset();
            }
        }
        cancelDropped(dropped, argReason);
        // A typed narrator action of a cancelled or replaced turn never runs.
        NarratorActions::get().noteNarratorCancel("reply_cancelled");
        // The cancel already makes an armed reading stale; retiring it here frees the slot at once.
        retireBook("cancel");
        SpeakerManager::get().stopObsoleteNarrator();
    }

    void NarratorDialogue::setTarget(const LoadSession& argSession, bool argNarrator, std::string argObject, bool argGroup) {
        if (!LoadEpoch::matches(argSession)) {
            return;
        }
        bool changed;
        {
            std::lock_guard lock(pendingMutex);
            const bool sameLoad = targetEpoch.load() == argSession.localEpoch;
            const auto previous = sameLoad ? targetObjectId : std::string();
            const bool previousGroup = sameLoad && targetChorus;
            if (!argNarrator) {
                argObject.clear();
            }
            argGroup = argNarrator && argGroup && argObject.empty();
            changed = previous != argObject || previousGroup != argGroup;
            targetObjectId = std::move(argObject);
            targetChorus = argGroup;
            targetEpoch = argNarrator ? argSession.localEpoch : 0;
        }
        // Entering, leaving or switching a target retires the previous turn, its queued reply and playback.
        if (changed) {
            cancel(argSession, "target_switch");
        }
    }

    bool NarratorDialogue::isTarget(const LoadSession& argSession) {
        return targetEpoch.load() == argSession.localEpoch && LoadEpoch::matches(argSession);
    }

    bool NarratorDialogue::targetGroup(const LoadSession& argSession) {
        {
            std::lock_guard lock(pendingMutex);
            if (!isTarget(argSession) || !targetChorus) {
                return false;
            }
        }
        return ServerHandshake::get().narratorGroup();
    }

    std::string NarratorDialogue::targetObject(const LoadSession& argSession) {
        std::string target;
        {
            std::lock_guard lock(pendingMutex);
            target = isTarget(argSession) ? targetObjectId : std::string();
        }
        // A narrator talked to and made the selected one since (Make active) is the plain narrator target again.
        if (!target.empty()) {
            const auto view = NarratorCheckpoint::view(argSession);
            if (view && view->narratorId == target) {
                target.clear();
            }
        }
        return target;
    }

    // A same-token resolve fills only this entry's view; a later turn, target or load discards the answer.
    bool NarratorDialogue::refreshObjectHistory(const LoadSession& argSession, const std::string& argObject,
        std::string_view argExpectedParent) {
        const auto view = NarratorCheckpoint::view(argSession);
        const auto addressee = view ? addresseeOf(*view, argObject) : std::nullopt;
        if (argObject.empty() || !addressee || targetObject(argSession) != argObject) {
            return false;
        }
        const auto operation = NarratorCheckpoint::begin(argSession, false, argExpectedParent,
            argObject + "/" + addressee->definitionId, true);
        if (!operation) {
            return false;
        }
        auto body = request(*operation, "resolve");
        body["addressed_id"] = argObject;
        const auto queued = ApiClient::get().post(PATH, std::move(body),
            [operation = *operation, object = argObject, addressee = *addressee](const ApiResponse& argResponse) {
                if (argResponse.status == 200 && matches(argResponse.body, operation, {}) &&
                    targetObject(operation.session) == object) {
                    auto refreshed = manifestOf(argResponse.body);
                    // The same token keeps the reading state it was applied with; a refresh only adds history.
                    if (refreshed) {
                        refreshed->book = operation.applied->book;
                    }
                    if (refreshed && refreshed->addressedId == object &&
                        speaksAs(*refreshed, *operation.applied, addressee) &&
                        NarratorCheckpoint::refresh(operation, std::move(*refreshed))) {
                        setStatus(operation, {});
                        ChatView::refreshObjectHistory(operation.session.localEpoch, operation.parent, object);
                        return;
                    }
                }
                setStatus(operation, "The saved private history is unavailable. Reopen chat to retry.");
                NarratorCheckpoint::abandon(operation);
            }, argSession.localEpoch);
        if (!queued) {
            setStatus(*operation, "The saved private history could not be queued. Reopen chat to retry.");
            NarratorCheckpoint::abandon(*operation);
        }
        return queued;
    }

    std::string NarratorDialogue::status(const LoadSession& argSession) {
        reapExpired();
        std::lock_guard lock(pendingMutex);
        return statusEpoch == argSession.localEpoch ? std::string(statusText) : std::string();
    }

    std::optional<NarratorDialogue::Turn> NarratorDialogue::begin(const LoadSession& argSession, std::string_view argExpectedTarget) {
        return beginTurn(argSession, argExpectedTarget, ChatView::narratorAdmission(), false);
    }

    // Freeze the press's admission without substituting a newer foreground or load.
    std::optional<NarratorDialogue::Turn> NarratorDialogue::beginVoice(const LoadSession& argSession, std::uint64_t argAdmission) {
        return beginTurn(argSession, {}, argAdmission, true);
    }

    // The turn freezes the entry and definition from the applied manifest, also for a narrator talked to without
    // being selected.
    std::optional<NarratorDialogue::Turn> NarratorDialogue::beginTurn(const LoadSession& argSession, std::string_view argExpectedTarget,
        std::uint64_t argAdmission, bool argVoice) {
        ++manualWork;
        noteStatus(argSession, {});
        // A voice take follows the target. A typed line or commentary names its entry, and goes to the addressed
        // narrator only when it names that entry; any other name must be the selected narrator.
        // A line to the whole chorus names no entry yet; sendInput asks the server which member it is for.
        const bool group = targetGroup(argSession) && (argExpectedTarget.empty() || argExpectedTarget == GROUP_TARGET);
        const auto targeted = group ? std::string() : targetObject(argSession);
        const bool namesObject = argExpectedTarget.substr(0, argExpectedTarget.find('/')) == targeted;
        const auto object = argExpectedTarget.empty() || namesObject ? targeted : std::string();
        std::string expected(group ? std::string_view() : argExpectedTarget);
        if (!object.empty()) {
            const auto view = NarratorCheckpoint::view(argSession);
            const auto addressee = view ? addresseeOf(*view, object) : std::nullopt;
            if (!addressee || (!expected.empty() && expected != object + "/" + addressee->definitionId)) {
                return std::nullopt;
            }
            expected = object + "/" + addressee->definitionId;
        }
        std::optional<Operation> operation;
        ChatView::withNarratorAdmission(argAdmission, argVoice, [&]() {
            if (!LoadEpoch::matches(argSession) || (argVoice && !isTarget(argSession))) {
                return false;
            }
            operation = NarratorCheckpoint::begin(argSession, false, {}, expected, !object.empty());
            return operation.has_value();
        });
        if (operation) {
            setStatus(*operation, {});
            supersedePending(argSession, "new_turn");
            SpeakerManager::get().stopObsoleteNarrator();
        }
        auto addressee = operation && operation->applied ? addresseeOf(*operation->applied, object) : std::nullopt;
        if (addressee && group) {
            addressee = Addressee{{}, {}, false, true};
        }
        if (!addressee) {
            if (operation) {
                NarratorCheckpoint::abandon(*operation);
            }
            return std::nullopt;
        }
        return Turn{std::move(*operation), argAdmission, std::move(*addressee)};
    }

    // An owned-state check for capture and transcription, with no engine scene or actor lookup.
    bool NarratorDialogue::voiceCurrent(const Turn& argTurn) {
        return isTarget(argTurn.checkpoint.session) && NarratorCheckpoint::current(argTurn.checkpoint) &&
            ChatView::narratorVoiceAdmissionCurrent(argTurn.admission);
    }

    // Keep the capture notice attached to the take that produced it.
    void NarratorDialogue::voiceStatus(const Turn& argTurn, std::uint64_t argTake, std::string_view argText) {
        if (voiceCurrent(argTurn)) {
            setStatus(argTurn.checkpoint, argText, argTake);
        }
    }

    // Retirement cannot clear a newer take's notice or an unrelated operation's status.
    void NarratorDialogue::retireVoiceStatus(std::uint64_t argTake) {
        std::lock_guard lock(pendingMutex);
        if (argTake != 0 && statusTake == argTake) {
            statusTake = 0;
            statusText.clear();
        }
    }

    bool NarratorDialogue::sendLine(Turn argTurn, std::string argText) {
        return sendInput(std::move(argTurn), std::move(argText), {});
    }

    bool NarratorDialogue::sendVoice(Turn argTurn, std::string argText, VoiceCommit argCommit) {
        return argCommit && sendInput(std::move(argTurn), std::move(argText), std::move(argCommit));
    }

    // Voice deliberately omits scene. Input applies under the original admission before generating.
    bool NarratorDialogue::sendInput(Turn argTurn, std::string argText, VoiceCommit argCommit) {
        DialogueRequests::invalidateCompanionComment();
        CombatBark::get().invalidate("narrator_line");
        ConfirmedTrading::get().cancelPending("narrator_line");
        RoomRental::get().cancelPending("narrator_line");
        HireCarriage::get().cancel("new_line");
        MakeFollower::get().cancel("new_line");
        const bool voice = static_cast<bool>(argCommit);
        auto& operation = argTurn.checkpoint;
        if (!operation.applied || argText.empty() || !NarratorCheckpoint::current(operation) ||
            !ChatView::narratorAdmissionCurrent(argTurn.admission)) {
            NarratorCheckpoint::finish(operation);
            return false;
        }
        // A line to the whole chorus first asks the server's route which member it is for (read-only, nothing claimed),
        // then is sent again on the game thread as that member's line. A newer turn, load or cancel makes it stale.
        if (argTurn.addressee.group && argTurn.addressee.narratorId.empty()) {
            auto route = request(operation, "route");
            route["text"] = argText;
            const auto epoch = operation.session.localEpoch;
            const bool queued = ApiClient::get().post(PATH, std::move(route),
                [turn = argTurn, text = argText, commit = argCommit](const ApiResponse& argResponse) mutable {
                    const auto& routed = turn.checkpoint;
                    const auto member = field(argResponse.body, "narrator_id");
                    const auto entry = routed.applied->narrators.find(member);
                    auto* tasks = SKSE::GetTaskInterface();
                    if (argResponse.status != 200 || !matches(argResponse.body, routed, {}) || entry == routed.applied->narrators.end() ||
                        !entry->is_object() || !tasks) {
                        setStatus(routed, argResponse.status == 400 && !ServerHandshake::get().narratorGroup() ? UPDATE_SERVER_TEXT
                                                                                                              : "The narrator input could not be saved.");
                        NarratorCheckpoint::finish(routed);
                        return;
                    }
                    spdlog::info("narrator_chorus_routed via={}", field(argResponse.body, "via"));
                    turn.addressee.narratorId = member;
                    turn.addressee.definitionId = field(*entry, "definition_id");
                    GameTask::add(tasks, [turn = std::move(turn), text = std::move(text), commit = std::move(commit)]() mutable {
                        sendInput(std::move(turn), std::move(text), std::move(commit));
                    });
                }, epoch);
            if (!queued) {
                NarratorCheckpoint::finish(operation);
            }
            return queued;
        }
        const auto id = Uuid::random();
        auto body = request(operation, "input", id);
        body["narrator_id"] = argTurn.addressee.narratorId;
        if (argTurn.addressee.group) {
            body["group"] = true;
        }
        if (argTurn.addressee.addressed) {
            body["addressed"] = true;
        }
        body["text"] = std::move(argText);
        const auto epoch = operation.session.localEpoch;
        auto scene = voice ? Json(nullptr) : currentScene();
        const auto admission = argTurn.admission;
        const auto post = [&]() {
            if (voice && (!isTarget(operation.session) || !NarratorCheckpoint::current(operation))) {
                return false;
            }
            return ApiClient::get().post(PATH, std::move(body),
                [operation = std::move(operation), id, admission, addressee = std::move(argTurn.addressee), scene = std::move(scene),
                    commit = std::move(argCommit)](const ApiResponse& argResponse) mutable {
                    if (argResponse.status != 200 || !matches(argResponse.body, operation, id)) {
                        setStatus(operation, "The narrator input could not be saved.");
                        NarratorCheckpoint::finish(operation);
                        return;
                    }
                    auto child = manifestOf(argResponse.body);
                    if (!child || !speaksAs(*child, *operation.applied, addressee)) {
                        NarratorCheckpoint::finish(operation);
                        return;
                    }
                    const auto apply = [&]() {
                        // Keep the operation open across generate so an authored sync cannot take its parent.
                        const bool applied = commit ? ChatView::withNarratorAdmission(admission, true, [&]() {
                            return isTarget(operation.session) && NarratorCheckpoint::apply(operation, *child, false);
                        }) : NarratorCheckpoint::apply(operation, *child, false);
                        if (applied) {
                            operation.parent = child->token;
                            setStatus(operation, {});
                            if (!generate(Turn{operation, admission, addressee}, std::move(scene), false, static_cast<bool>(commit))) {
                                NarratorCheckpoint::finish(operation);
                                setStatus(operation, "The narrator reply could not be queued.");
                            }
                        } else {
                            NarratorCheckpoint::finish(operation);
                        }
                        return applied;
                    };
                    if (commit) {
                        commit(apply);
                    } else {
                        apply();
                    }
                }, epoch);
        };
        const bool queued = voice ? ChatView::withNarratorAdmission(admission, true, post) : post();
        if (!queued) {
            NarratorCheckpoint::finish(operation);
        }
        return queued;
    }

    // Scene commentary belongs to the selected narrator, or to a narrator talked to without being selected.
    bool NarratorDialogue::requestCommentary(Turn argTurn) {
        DialogueRequests::invalidateCompanionComment();
        ConfirmedTrading::get().cancelPending("narrator_line");
        RoomRental::get().cancelPending("narrator_line");
        HireCarriage::get().cancel("new_line");
        MakeFollower::get().cancel("new_line");
        const auto checkpoint = argTurn.checkpoint;
        auto scene = currentScene();
        if (scene.is_null() || !generate(std::move(argTurn), std::move(scene), true)) {
            NarratorCheckpoint::finish(checkpoint);
            return false;
        }
        return true;
    }

    // Freeze the applied selection before the model call. Never keep the ordered game queue waiting for it.
    bool NarratorDialogue::updateProfile(const LoadSession& argSession, std::string_view argParent, std::string_view argTarget) {
        if (argParent.empty() || argTarget.empty() || !LoadEpoch::matches(argSession) || hasPendingReply()) {
            return false;
        }
        const auto operation = NarratorCheckpoint::begin(argSession, true, argParent, argTarget);
        if (!operation) {
            return false;
        }
        ProfileRequest job{*operation, Uuid::random(), {}};
        {
            std::lock_guard lock(pendingMutex);
            if (!NarratorCheckpoint::current(*operation)) {
                return false;
            }
            profileRequest = job;
        }
        auto body = request(*operation, "update_profile", job.id);
        body["narrator_id"] = operation->applied->narratorId;
        setStatus(*operation, "Updating narrator profile...");
        std::thread([job, bytes = body.dump()]() {
            ApiResponse response;
            try {
                response = ApiClient::get().postNarratorProfile(bytes, job.stop.get_token());
            } catch (const std::exception&) {
                spdlog::warn("narrator_profile_failed reason=transport");
            }
            if (job.stop.stop_requested()) {
                sendCancel(job.operation.session, job.id, "profile_cancelled");
                return;
            }
            const bool queued = GameTask::add(SKSE::GetTaskInterface(), [job, response = std::move(response)]() {
                const auto& origin = job.operation;
                {
                    std::lock_guard lock(pendingMutex);
                    if (!profileRequest || profileRequest->id != job.id) {
                        return;
                    }
                    profileRequest.reset();
                }
                if (!LoadEpoch::matches(origin.session) || !NarratorCheckpoint::current(origin)) {
                    return;
                }
                // This child changes only server-side profile text. Keep the same roster, history and authored fields.
                const auto& answer = response.body;
                const auto reason = field(answer, "reason");
                auto child = *origin.applied;
                child.token = field(answer, "token");
                const bool applied = response.status == 200 && matches(answer, origin, job.id) &&
                    field(answer, "narrator_id") == child.narratorId && answer.contains("dynamic_profile") &&
                    readDynamicProfile(answer, child) && !child.dynamicProfile.empty() && NarratorCheckpoint::apply(origin, std::move(child));
                std::string message = "Narrator profile update failed. The previous profile is unchanged.";
                if (applied) {
                    message = origin.applied->name + " updated their dynamic profile.";
                    setStatus(Operation{origin.session, origin.generation, field(answer, "token"), NarratorCheckpoint::view(origin.session)}, message);
                } else {
                    if (reason == "disabled") {
                        message = "Enable Dynamic profile and choose fields on the server's Narrators page.";
                    } else if (reason == "no_events") {
                        message = "No recent adventure events for this profile yet.";
                    } else if (reason == "no_connector") {
                        message = "Choose a background or character model for dynamic profiles.";
                    } else if (response.status == 400) {
                        message = UPDATE_SERVER_TEXT;
                    }
                    setStatus(origin, message);
                    NarratorCheckpoint::abandon(origin);
                }
                spdlog::info("narrator_profile_finished status={} applied={}", response.status, applied);
                RE::SendHUDMessage::ShowHUDMessage(message.c_str(), nullptr, false);
            });
            if (!queued) {
                setStatus(job.operation, "The narrator profile could not be applied.");
                NarratorCheckpoint::abandon(job.operation);
                std::lock_guard lock(pendingMutex);
                if (profileRequest && profileRequest->id == job.id) {
                    profileRequest.reset();
                }
                spdlog::warn("narrator_profile_failed reason=game_task");
            }
        }).detach();
        return true;
    }

    bool NarratorDialogue::edit(const LoadSession& argSession, std::string argNarrator, Json argSettings, std::string_view argExpectedParent) {
        return mutate(argSession, "edit", std::move(argNarrator), argExpectedParent, std::move(argSettings));
    }

    bool NarratorDialogue::select(const LoadSession& argSession, std::string argNarrator, std::string_view argExpectedParent,
        std::function<void(bool)> argDone) {
        return mutate(argSession, "select", std::move(argNarrator), argExpectedParent, {}, std::move(argDone));
    }

    // The same exclusive mutation as select and edit, sent only to a server that reports narrator_retire. The
    // child manifest leaves the entry out; a target that named it is dropped once that child is applied.
    bool NarratorDialogue::retire(const LoadSession& argSession, std::string argNarrator, std::string_view argExpectedParent) {
        if (argNarrator == DEFAULT_NARRATOR_ID || !Uuid::isValid(argNarrator) || !ServerHandshake::get().narratorRetire()) {
            return false;
        }
        const auto view = NarratorCheckpoint::view(argSession);
        if (!view || !view->narrators.contains(argNarrator)) {
            return false;
        }
        const auto operation = NarratorCheckpoint::begin(argSession, true, argExpectedParent);
        if (!operation) {
            return false;
        }
        supersedePending(argSession, "new_turn");
        return postMutation(*operation, "retire", std::move(argNarrator), nullptr, {}, [argSession](bool argApplied) {
            const auto* tasks = argApplied ? SKSE::GetTaskInterface() : nullptr;
            if (tasks) {
                GameTask::add(tasks, [argSession]() { dropMissingTarget(argSession); });
            }
        });
    }

    void NarratorDialogue::dropMissingTarget(const LoadSession& argSession) {
        if (!isTarget(argSession)) {
            return;
        }
        const auto view = NarratorCheckpoint::view(argSession);
        if (!view) {
            return;
        }
        const auto object = targetObject(argSession);
        bool missing = view->narratorId.empty();
        if (!object.empty()) {
            missing = !addresseeOf(*view, object).has_value();
        }
        if (missing) {
            spdlog::info("narrator_target_cleared reason=entry_missing object={}", !object.empty());
            setTarget(argSession, false);
        }
    }

    std::string NarratorDialogue::automaticProblem() {
        if (GameEvents::playerUpdateHooked()) {
            return {};
        }
        return "Automatic narrator features (welcome, books, random/bored, quest comments, Smart Wait) need Skyrim 1.6.1170 or Skyrim VR 1.4.15.";
    }

    std::string NarratorDialogue::targetName(const LoadSession& argSession) {
        const auto view = NarratorCheckpoint::view(argSession);
        if (!view || !isTarget(argSession)) {
            return {};
        }
        if (targetGroup(argSession)) {
            return "the chorus";
        }
        const auto object = targetObject(argSession);
        return object.empty() ? view->name : entryName(view->narrators, object);
    }

    // Game thread, after each player cell event. An interior is its own place, while every exterior cell of one
    // worldspace counts as one place, so walking across a cell border in the wild never cuts a reply; going
    // through a door or changing worldspace does. A pending reply is cancelled here with its generate, as NPC
    // replies end with the conversation of that place. The first event of a load only records the place.
    void NarratorDialogue::onPlayerCellChanged() {
        if (!ActorCondition::onMainThread()) {
            return;
        }
        auto* player = RE::PlayerCharacter::GetSingleton();
        const auto* cell = player ? player->GetParentCell() : nullptr;
        const auto epoch = LoadEpoch::ready();
        if (!cell || epoch == 0) {
            return;
        }
        const auto* world = cell->IsInteriorCell() ? nullptr : player->GetWorldspace();
        const RE::FormID place = world ? world->GetFormID() : cell->GetFormID();
        const bool moved = placeEpoch == epoch && currentPlace != 0 && currentPlace != place;
        placeEpoch = epoch;
        currentPlace = place;
        if (!moved) {
            return;
        }
        std::optional<PendingReply> dropped;
        bool stopped = false;
        {
            std::lock_guard lock(pendingMutex);
            if (pending && pending->trigger != "quest" &&
                NarratorCheckpoint::cancelGeneration(pending->operation.session, pending->operation.generation)) {
                dropped = std::move(pending);
                pending.reset();
            }
            // A line already fetched and queued or playing is stopped too, while its turn is still the newest; the
            // server already published it, so there is nothing to cancel there.
            if (!dropped && presenting) {
                stopped = NarratorCheckpoint::cancelGeneration(presenting->session, presenting->generation);
                presenting.reset();
            }
        }
        if (!dropped && !stopped) {
            return;
        }
        SpeakerManager::get().stopObsoleteNarrator();
        cancelDropped(dropped, "cell_change");
        spdlog::info("narrator_reply_cancelled reason=cell_change presenting={}", stopped);
    }

    namespace {
        // Optional automatic narration triggers. A definition saved before they existed holds none, and reads
        // as random off at 15% with a 2 round cooldown and bored off at 25%.
        constexpr auto RANDOM_ENABLED = "random_enabled";
        constexpr auto RANDOM_CHANCE = "random_chance";
        constexpr auto RANDOM_COOLDOWN = "random_cooldown";
        constexpr auto BORED_ENABLED = "bored_enabled";
        constexpr auto BORED_CHANCE = "bored_chance";
        constexpr std::int64_t TRIGGER_CHANCE_MIN = 1;
        constexpr std::int64_t TRIGGER_CHANCE_MAX = 100;
        constexpr std::int64_t RANDOM_COOLDOWN_MIN = 0;
        constexpr std::int64_t RANDOM_COOLDOWN_MAX = 10;

        // Strict checks: a switch is a JSON boolean, a chance is a whole percent from 1 to 100 and a cooldown
        // is a whole number of conversation rounds from 0 to 10. A number written as 15.0 or "15" is refused;
        // an unsigned value too large for a signed number reads as negative and is refused too.
        bool isTriggerEnabled(const Json& argValue) {
            return argValue.is_boolean();
        }

        bool isTriggerChance(const Json& argValue) {
            return argValue.is_number_integer() && argValue.get<std::int64_t>() >= TRIGGER_CHANCE_MIN &&
                   argValue.get<std::int64_t>() <= TRIGGER_CHANCE_MAX;
        }

        bool isRandomCooldown(const Json& argValue) {
            return argValue.is_number_integer() && argValue.get<std::int64_t>() >= RANDOM_COOLDOWN_MIN &&
                   argValue.get<std::int64_t>() <= RANDOM_COOLDOWN_MAX;
        }

        // The quest comment switch of an ordinary narrator. The server reads an absent one as off and keeps it absent.
        constexpr auto QUEST_COMMENT_ENABLED = "quest_comment_enabled";
    }

    namespace {
        using TriggerEligibility = NarratorTriggerEligibility;

        // The random or bored line the eligibility allowed and its reply id, while it is outstanding.
        struct TriggerLine {
            TriggerEligibility::Occurrence occurrence;
            std::string id;
        };

        // Records how the random line of argOccurrence settled, once, and asks the rechat poll on the game
        // thread to read it; a bored line or an already settled record changes nothing. Never called while
        // any rechat lock is held: the poll runs later as its own task.
        void settleRandom(const TriggerEligibility::Occurrence& argOccurrence, NarratorDialogue::RandomSettlement argState) {
            if (argOccurrence.kind != TriggerEligibility::Kind::Random) {
                return;
            }
            {
                std::lock_guard lock(pendingMutex);
                if (!randomRecord || randomRecord->sequence != argOccurrence.sequence ||
                    randomRecord->session.localEpoch != argOccurrence.epoch ||
                    randomRecord->state != NarratorDialogue::RandomSettlement::Pending) {
                    return;
                }
                randomRecord->state = argState;
            }
            spdlog::info("narrator_random_settled sequence={} resume={}", argOccurrence.sequence,
                argState == NarratorDialogue::RandomSettlement::Resume);
            if (const auto* tasks = SKSE::GetTaskInterface()) {
                GameTask::add(tasks, []() { DialogueResults::pollRechat(); });
            }
        }

        // Game thread only: the eligibility, the load it is bound to and the line it allowed. No callback
        // touches these; callbacks record only into triggerReceipt and manualWork, which the game thread reads.
        TriggerEligibility triggerEligibility;
        std::optional<LoadSession> triggerSession;
        std::optional<TriggerLine> triggerLine;
        std::uint64_t triggerManualSeen = 0;
        // A bored line the server skipped: its load, so the next idle poll offers the moment to an NPC.
        std::optional<LoadSession> boredFallback;

        // The five trigger settings of the selected ordinary narrator in argManifest. A setting the definition
        // lacks reads as its default; one present but malformed reads as out of range, so the eligibility
        // refuses that trigger rather than guessing. No selected narrator leaves both triggers off.
        TriggerEligibility::Settings triggerSettingsOf(const Manifest& argManifest) {
            TriggerEligibility::Settings settings;
            if (argManifest.narratorId.empty()) {
                return settings;
            }
            // manifestOf already checked that the selection is an ordinary entry with object settings.
            const auto& stored = argManifest.narrators.at(argManifest.narratorId).at("settings");
            const auto read = [&stored](const char* argKey, bool (*argValid)(const Json&)) -> std::optional<Json> {
                const auto value = stored.find(argKey);
                if (value == stored.end()) {
                    return std::nullopt;
                }
                return argValid(*value) ? *value : Json(nullptr);
            };
            const auto flag = [&read](const char* argKey, bool& argOut, bool& argValid) {
                if (const auto value = read(argKey, isTriggerEnabled)) {
                    argValid = argValid && value->is_boolean();
                    argOut = value->is_boolean() && value->get<bool>();
                }
            };
            const auto number = [&read](const char* argKey, bool (*argCheck)(const Json&), std::int32_t& argOut) {
                if (const auto value = read(argKey, argCheck)) {
                    argOut = value->is_number_integer() ? static_cast<std::int32_t>(value->get<std::int64_t>()) : -1;
                }
            };
            bool boredValid = true;
            bool randomValid = true;
            flag(BORED_ENABLED, settings.boredEnabled, boredValid);
            flag(RANDOM_ENABLED, settings.randomEnabled, randomValid);
            number(BORED_CHANCE, isTriggerChance, settings.boredChance);
            number(RANDOM_CHANCE, isTriggerChance, settings.randomChance);
            number(RANDOM_COOLDOWN, isRandomCooldown, settings.randomCooldown);
            // A malformed switch cannot be read as on or off: the trigger is refused as invalid.
            if (!boredValid) {
                settings.boredEnabled = true;
                settings.boredChance = -1;
            }
            if (!randomValid) {
                settings.randomEnabled = true;
                settings.randomChance = -1;
            }
            return settings;
        }

        // Game thread: a whole-number roll from 1 to 100.
        std::int32_t triggerRoll() {
            static std::mt19937 generator{std::random_device{}()};
            return std::uniform_int_distribution<std::int32_t>(TriggerEligibility::CHANCE_MIN, TriggerEligibility::CHANCE_MAX)(generator);
        }

        // Drops the receipt only while it is still argId's, so settling an older line never clears a newer one.
        void forgetReceipt(const std::string& argId) {
            std::lock_guard lock(pendingMutex);
            if (triggerReceipt && triggerReceipt->id == argId) {
                triggerReceipt.reset();
            }
        }

        // Game thread: binds the eligibility to the ready load, retires the allowed line after manual work or a
        // cancel, and settles it from its receipt. Returns the ready session, or empty when none is ready.
        std::optional<LoadSession> syncTriggers(std::chrono::steady_clock::time_point argNow) {
            const auto session = LoadEpoch::sessionOf(LoadEpoch::ready());
            const auto dropLine = [] {
                boredFallback.reset();
                if (triggerLine) {
                    settleRandom(triggerLine->occurrence, NarratorDialogue::RandomSettlement::Drop);
                    triggerLine.reset();
                }
            };
            if (!session) {
                if (triggerSession) {
                    triggerEligibility.unbind();
                    triggerSession.reset();
                    dropLine();
                }
                return std::nullopt;
            }
            if (!triggerSession || *triggerSession != *session) {
                // A newer load forgets everything from the older one; an older or repeated epoch binds nothing.
                if (triggerEligibility.bind(session->localEpoch, argNow)) {
                    triggerSession = session;
                    dropLine();
                    triggerManualSeen = manualWork.load();
                } else {
                    triggerEligibility.unbind();
                    triggerSession.reset();
                    dropLine();
                    return std::nullopt;
                }
            }
            const auto manual = manualWork.load();
            if (manual != triggerManualSeen) {
                triggerManualSeen = manual;
                triggerEligibility.invalidate(session->localEpoch, argNow);
                if (triggerLine) {
                    spdlog::info("narrator_trigger_retired reason=manual");
                    forgetReceipt(triggerLine->id);
                    dropLine();
                }
            }
            if (triggerLine) {
                std::optional<bool> delivered;
                bool live = false;
                bool skipped = false;
                {
                    std::lock_guard lock(pendingMutex);
                    if (triggerReceipt && triggerReceipt->id == triggerLine->id) {
                        delivered = triggerReceipt->delivered;
                        live = triggerReceipt->playing;
                        skipped = triggerReceipt->skipped;
                    }
                    live = live || (pending && pending->id == triggerLine->id && NarratorCheckpoint::current(pending->operation) &&
                                       !resultExpired(*pending));
                }
                if (delivered && *delivered && triggerEligibility.confirmDelivery(triggerLine->occurrence) == TriggerEligibility::Delivery::Delivered) {
                    spdlog::info("narrator_trigger_delivered");
                    forgetReceipt(triggerLine->id);
                    settleRandom(triggerLine->occurrence, NarratorDialogue::RandomSettlement::Resume);
                    triggerLine.reset();
                } else if (delivered || !live) {
                    triggerEligibility.release(triggerLine->occurrence);
                    if (skipped && triggerLine->occurrence.kind == TriggerEligibility::Kind::Idle) {
                        boredFallback = session;
                    }
                    forgetReceipt(triggerLine->id);
                    settleRandom(triggerLine->occurrence, NarratorDialogue::RandomSettlement::Resume);
                    triggerLine.reset();
                }
            }
            return session;
        }

        // Game thread: the narrator's own part of a quiet moment. No menu, chat focus or voice take, nothing
        // speaking, no reply pending and no welcome, book item or trigger line waiting, so a trigger never
        // interrupts manual speech, a welcome or a book reading.
        bool narratorQuiet() {
            return ChatView::narratorVoiceAdmission() != 0 && !SpeakerManager::get().busyForCompanionComment() &&
                   !NarratorDialogue::hasPendingReply() && !welcomeArmed.load() && !bookArmed.load() && !triggerLine;
        }

        // Game thread: the first check of the world (argWorld, from the caller) or of narratorQuiet that keeps the
        // idle interval from running, or empty while both are quiet. Read only for the idle_wait log.
        std::string idleBlocker(std::string_view argWorld) {
            if (!argWorld.empty()) {
                return "world_" + std::string(argWorld);
            }
            if (auto admission = ChatView::narratorVoiceBlocker(); !admission.empty()) {
                return admission;
            }
            if (SpeakerManager::get().busyForCompanionComment()) {
                return "speech_busy";
            }
            if (NarratorDialogue::hasPendingReply()) {
                return "narrator_reply";
            }
            if (welcomeArmed.load()) {
                return "welcome_armed";
            }
            if (bookArmed.load()) {
                return "book_armed";
            }
            return triggerLine ? "trigger_line" : "";
        }

        // How long without an idle moment before idle_wait reports what held the quiet interval back.
        constexpr auto IDLE_WAIT_WINDOW = std::chrono::minutes(5);
        // A longer gap between two polls is a pause (menu, load) and is not counted to any check.
        constexpr auto IDLE_WAIT_MAX_STEP = std::chrono::seconds(1);

        // Game thread only. The time each blocker held the idle interval in the current window, and whether an
        // idle moment came in it; "quiet" is time with nothing blocking.
        struct IdleWait {
            std::chrono::steady_clock::time_point windowStart;
            std::chrono::steady_clock::time_point lastPoll;
            std::string lastBlocker;
            std::map<std::string, std::chrono::milliseconds> held;
            bool moment = false;
        };
        IdleWait idleWait;

        // Game thread: adds the time since the last poll to the blocker seen then. After IDLE_WAIT_WINDOW with no
        // idle moment, logs the blockers by the seconds they held, longest first, and starts a new window.
        void watchIdle(std::chrono::steady_clock::time_point argNow, std::string argBlocker, bool argMoment) {
            using namespace std::chrono;
            if (idleWait.lastPoll != steady_clock::time_point{}) {
                const auto step = argNow - idleWait.lastPoll;
                if (step <= IDLE_WAIT_MAX_STEP) {
                    idleWait.held[idleWait.lastBlocker.empty() ? "quiet" : idleWait.lastBlocker] += duration_cast<milliseconds>(step);
                }
            } else {
                idleWait.windowStart = argNow;
            }
            idleWait.lastPoll = argNow;
            idleWait.lastBlocker = std::move(argBlocker);
            idleWait.moment = idleWait.moment || argMoment;
            if (argNow - idleWait.windowStart < IDLE_WAIT_WINDOW) {
                return;
            }
            if (!idleWait.moment) {
                std::vector<std::pair<std::string, milliseconds>> held(idleWait.held.begin(), idleWait.held.end());
                std::sort(held.begin(), held.end(), [](const auto& argA, const auto& argB) { return argA.second > argB.second; });
                std::string summary;
                for (std::size_t i = 0; i < held.size() && i < 6; ++i) {
                    summary += fmt::format(" {}={}s", held[i].first, held[i].second.count() / 1000);
                }
                spdlog::info("idle_wait window_s={}{}", duration_cast<seconds>(IDLE_WAIT_WINDOW).count(), summary);
            }
            idleWait.windowStart = argNow;
            idleWait.held.clear();
            idleWait.moment = false;
        }

        // Game thread, after a hit: begins the selected narrator's trigger line with argKind and a new
        // occurrence UUID through the shared pending lane, only while argWitness is still the newest turn and
        // no manual work followed argManualSeen. The hit is spent whatever happens; a line that cannot be
        // posted is released and nothing else is tried for that occurrence. True when it was posted.
        bool startTrigger(const Operation& argWitness, std::uint64_t argManualSeen, const TriggerEligibility::Occurrence& argOccurrence,
            const char* argKind, std::string argOccurrenceId) {
            const auto skip = [&](const char* argReason) {
                triggerEligibility.release(argOccurrence);
                spdlog::info("narrator_trigger_skipped kind={} reason={}", argKind, argReason);
                return false;
            };
            // Without a scene there is nothing to remark on: end quietly before any checkpoint or API work.
            auto scene = currentScene();
            if (scene.is_null()) {
                return skip("no_scene");
            }
            const auto admission = ChatView::narratorVoiceAdmission();
            if (admission == 0 || manualWork.load() != argManualSeen || !argWitness.applied) {
                return skip("not_idle");
            }
            std::optional<Operation> operation;
            ChatView::withNarratorAdmission(admission, true, [&]() {
                operation = NarratorCheckpoint::beginIfIdle(argWitness, argWitness.applied->narratorId, argWitness.applied->definitionId);
                return operation.has_value();
            });
            const auto addressee = operation && operation->applied ? addresseeOf(*operation->applied, {}) : std::nullopt;
            if (!addressee) {
                if (operation) {
                    NarratorCheckpoint::abandon(*operation);
                }
                return skip("not_idle");
            }
            Json trigger{{"kind", argKind}, {"occurrence_id", argOccurrenceId}};
            if (!generate(NarratorDialogue::Turn{*operation, admission, *addressee}, std::move(scene), false, false, std::move(trigger), std::nullopt,
                    argManualSeen)) {
                NarratorCheckpoint::abandon(*operation);
                return skip("not_queued");
            }
            triggerLine = TriggerLine{argOccurrence, std::move(argOccurrenceId)};
            if (argOccurrence.kind == TriggerEligibility::Kind::Random) {
                std::lock_guard lock(pendingMutex);
                randomRecord = RandomRecord{argWitness.session, argOccurrence.sequence};
            }
            spdlog::info("narrator_trigger_requested kind={}", argKind);
            return true;
        }
    }

    std::optional<NarratorDialogue::IdleCandidate> NarratorDialogue::pollIdle(bool argQuiet, std::string_view argWorldBlocker) {
        if (!ActorCondition::onMainThread()) {
            return std::nullopt;
        }
        const auto now = std::chrono::steady_clock::now();
        const auto session = syncTriggers(now);
        if (!session) {
            watchIdle(now, "no_session", false);
            return std::nullopt;
        }
        // The same checks as argQuiet && narratorQuiet(), named, so idle_wait can say which one held the interval.
        const auto blocker = idleBlocker(argQuiet ? std::string_view{} : (argWorldBlocker.empty() ? "busy" : argWorldBlocker));
        const bool quiet = blocker.empty();
        watchIdle(now, blocker, false);
        // A bored line the server skipped hands its moment to an NPC, as a miss of the plugin's own roll does,
        // while the world is still quiet; otherwise the moment has passed.
        if (const auto fallback = std::exchange(boredFallback, std::nullopt)) {
            if (*fallback == *session && argQuiet) {
                spdlog::info("narrator_bored_offered_to_npc reason=server_skip");
                return IdleCandidate{*session, Uuid::random()};
            }
        }
        const auto occurrence = triggerEligibility.takeIdle(session->localEpoch, now, quiet);
        if (!occurrence) {
            return std::nullopt;
        }
        watchIdle(now, blocker, true);
        // The settings and the line come from one witness of the newest turn, read after the manual count.
        const auto manualSeen = triggerManualSeen;
        const auto witness = NarratorCheckpoint::witness(*session);
        const auto settings = witness && witness->applied ? triggerSettingsOf(*witness->applied) : TriggerEligibility::Settings{};
        const auto decision = triggerEligibility.decideIdle(*occurrence, settings, triggerRoll);
        using Outcome = TriggerEligibility::Outcome;
        if (decision.outcome == Outcome::Hit) {
            // The narrator won this occurrence: a later refusal or failure ends it, with no NPC fallback.
            if (witness && decision.occurrence) {
                startTrigger(*witness, manualSeen, *decision.occurrence, "bored", Uuid::random());
            } else if (decision.occurrence) {
                triggerEligibility.release(*decision.occurrence);
            }
            return std::nullopt;
        }
        // Only a narrator that is off, ineligible or missed hands the moment to an NPC; a busy, stale or
        // faulty decision ends it.
        if (decision.outcome != Outcome::Disabled && decision.outcome != Outcome::InvalidSettings && decision.outcome != Outcome::Miss) {
            return std::nullopt;
        }
        return IdleCandidate{*session, Uuid::random()};
    }

    bool NarratorDialogue::tryRandom(const LoadSession& argSession, std::uint64_t argSequence, bool argRechat) {
        if (!ActorCondition::onMainThread()) {
            return false;
        }
        const auto session = syncTriggers(std::chrono::steady_clock::now());
        if (!session || *session != argSession) {
            return false;
        }
        const auto manualSeen = triggerManualSeen;
        const auto witness = NarratorCheckpoint::witness(*session);
        const bool selected = witness && witness->applied;
        // A busy lane or world still counts the turn towards the cooldown, but checks no chance.
        const bool open = argRechat && selected && narratorQuiet();
        const auto settings = selected ? triggerSettingsOf(*witness->applied) : TriggerEligibility::Settings{};
        const auto decision = triggerEligibility.decideRandom(session->localEpoch, TriggerEligibility::Boundary{argSequence, open}, settings,
            triggerRoll);
        if (decision.outcome != TriggerEligibility::Outcome::Hit || !decision.occurrence) {
            return false;
        }
        return startTrigger(*witness, manualSeen, *decision.occurrence, "random", Uuid::random());
    }

    bool NarratorDialogue::requestPluginTurn(const LoadSession& argSession, const std::string& argTurnId,
        std::function<void(int, const std::string&)> argAnswer) {
        // The same quiet narrator and checkpoint steps as a trigger line, without a trigger decision or receipt.
        const auto waiting = [&argTurnId](const char* argReason) {
            spdlog::info("plugin_turn_waiting turn_id={} speaker=narrator reason={}", argTurnId, argReason);
            return false;
        };
        if (!ActorCondition::onMainThread() || !LoadEpoch::matches(argSession) || !Uuid::isValid(argTurnId)) {
            return waiting("session_changed");
        }
        if (!narratorQuiet()) {
            return waiting("busy");
        }
        auto scene = currentScene();
        if (scene.is_null()) {
            return waiting("no_scene");
        }
        const auto manualSeen = manualWork.load();
        const auto witness = NarratorCheckpoint::witness(argSession);
        const auto admission = ChatView::narratorVoiceAdmission();
        if (!witness || !witness->applied || admission == 0) {
            return waiting("no_narrator");
        }
        std::optional<Operation> operation;
        ChatView::withNarratorAdmission(admission, true, [&]() {
            operation = NarratorCheckpoint::beginIfIdle(*witness, witness->applied->narratorId, witness->applied->definitionId);
            return operation.has_value();
        });
        const auto addressee = operation && operation->applied ? addresseeOf(*operation->applied, {}) : std::nullopt;
        if (!addressee) {
            if (operation) {
                NarratorCheckpoint::abandon(*operation);
            }
            return waiting("not_idle");
        }
        Json trigger{{"kind", "plugin"}, {"occurrence_id", argTurnId}};
        if (!generate(NarratorDialogue::Turn{*operation, admission, *addressee}, std::move(scene), false, false, std::move(trigger), std::nullopt,
                manualSeen, std::move(argAnswer))) {
            NarratorCheckpoint::abandon(*operation);
            return waiting("not_queued");
        }
        spdlog::info("plugin_turn_requested turn_id={} speaker=narrator", argTurnId);
        return true;
    }

    bool NarratorDialogue::randomArmed(const LoadSession& argSession) {
        if (!LoadEpoch::matches(argSession)) {
            return false;
        }
        const auto manifest = NarratorCheckpoint::view(argSession);
        if (!manifest) {
            return false;
        }
        const auto settings = triggerSettingsOf(*manifest);
        return settings.randomEnabled && settings.randomChance > 0;
    }

    NarratorDialogue::RandomSettlement NarratorDialogue::randomSettlement(const LoadSession& argSession, std::uint64_t argSequence) {
        std::lock_guard lock(pendingMutex);
        if (!randomRecord || randomRecord->session != argSession || randomRecord->sequence != argSequence) {
            return RandomSettlement::Drop;
        }
        return randomRecord->state;
    }

    namespace {
        // What the single answer to one quest comment request needs: its load, occurrence and cancel, whether
        // NPCs were reserved, the narrator claim when the selected narrator takes part, and the turn and manual
        // count the request was decided on.
        struct QuestPost {
            LoadSession session;
            std::string occurrence;
            bool reserved = false;
            std::optional<PendingReply> reply;
            Json cancel;
            Operation fence;
            std::uint64_t manualSeen = 0;
        };

        // API worker: settles one quest comment request with its single answer. Nothing is retried.
        // 1. The claimed narrator's acceptance of this occurrence releases the NPC reservation at once. The
        //    narrator's notice reads the same release, so a lost reservation ends the narrator reply either way.
        // 2. An NPC acceptance must name a reserved pair while the request's turn and manual count still hold. Its
        //    first exact pair is confirmed, even when the queued line already bound it, and only this occurrence's
        //    narrator claim is dropped. Any other NPC acceptance drops the claim, releases the reservation and asks
        //    the server to cancel the chain.
        // 3. Every other answer, a withdrawal included, drops the claim and releases the reservation.
        void settleQuest(const QuestPost& argPost, const ApiResponse& argResponse) {
            const auto& body = argResponse.body;
            const auto status = field(body, "status");
            const auto speaker = field(body, "speaker");
            const bool accepted = argResponse.status == 202 && field(body, "type") == "dialogue.quest_comment" && status == "accepted";
            const auto dropClaim = [&argPost]() {
                if (argPost.reply) {
                    discardReply(argPost.reply->operation, argPost.occurrence);
                    NarratorCheckpoint::finish(argPost.reply->operation);
                }
            };
            const auto unreserve = [&argPost]() {
                if (argPost.reserved) {
                    DialogueRequests::releaseQuestComment(argPost.session, argPost.occurrence);
                }
            };
            if (accepted && speaker == "narrator" && argPost.reply && field(body, "narrator_id") == argPost.reply->addressee.narratorId &&
                field(body, "operation_id") == argPost.occurrence) {
                if (!questReleased(*argPost.reply)) {
                    dropClaim();
                    spdlog::info("quest_comment_retired chain_id={} reason=reservation_lost", argPost.occurrence);
                    return;
                }
                spdlog::info("quest_comment_accepted chain_id={} speaker=narrator", argPost.occurrence);
                return;
            }
            if (accepted && speaker == "npc") {
                const auto rid = field(body, "speaker_rid");
                const auto character = body.find("speaker_character_id");
                const bool chosen = argPost.reserved && character != body.end() && character->is_number_integer() &&
                                    NarratorCheckpoint::current(argPost.fence) && manualWork.load() == argPost.manualSeen &&
                                    DialogueRequests::selectQuestComment(argPost.session, argPost.occurrence, rid, character->get<std::int64_t>());
                dropClaim();
                if (chosen) {
                    spdlog::info("quest_comment_accepted chain_id={} speaker=npc rid={}", argPost.occurrence, rid);
                    return;
                }
                // Stale or invalid: the line, if it ever arrives, finds no reservation and is never played.
                unreserve();
                spdlog::info("quest_comment_retired chain_id={} reason=npc_refused", argPost.occurrence);
                if (LoadEpoch::matches(argPost.session)) {
                    ApiClient::get().post(DialogueRequests::CANCEL_PATH, argPost.cancel, nullptr, argPost.session.localEpoch);
                }
                return;
            }
            dropClaim();
            unreserve();
            // Only the server's own skip codes are logged; anything else is a refusal.
            constexpr std::array<std::string_view, 6> known{"stale_session", "duplicate", "busy", "cooldown", "not_selected", "unavailable"};
            const auto reason = field(body, "reason");
            const bool skipped = argResponse.status == 200 && status == "skipped" && std::find(known.begin(), known.end(), reason) != known.end();
            spdlog::info("quest_comment_skipped chain_id={} reason={} status={}", argPost.occurrence, skipped ? reason : std::string("server"),
                argResponse.status);
        }
    }

    NarratorDialogue::QuestSend NarratorDialogue::sendQuest(const LoadSession& argSession, std::uint64_t argManualSeen, bool argQuiet,
        const std::vector<QuestCommentCandidate>& argCandidates, Json argBody) {
        // 1. An occurrence of another load or one manual work followed is over; otherwise wait for a quiet world.
        // 2. Read the newest turn as the witness. The selected narrator takes part only with its quest comment
        //    switch on; with no such narrator and no NPC to offer, nothing could speak and nothing is sent.
        // 3. Reserve the exact offered NPCs first, then, for an enabled narrator, freeze it and claim the pending
        //    reply under the occurrence, so a cancel, manual turn or load discards a late notice as for a generate.
        // 4. Post once with that same set; settleQuest handles the answer.
        if (ConversationRegistry::enabled()) {
            argBody["multichat"] = true;
            argBody["conversation_id"] = Uuid::random();
            argBody["generations"] = static_cast<int>(ServerHandshake::get().conversations().generations);
        }
        const auto occurrence = field(argBody, "chain_id");
        const auto skip = [&occurrence](const char* argReason) {
            spdlog::info("quest_comment_skipped chain_id={} reason={}", occurrence, argReason);
            return QuestSend::Skipped;
        };
        if (!ActorCondition::onMainThread()) {
            return skip("not_game_thread");
        }
        const auto gamets = argBody.find("gamets");
        const auto gametm = argBody.find("gametm");
        if (!Uuid::isValid(occurrence) || argBody.contains("narrator") || argBody.contains("candidates") || gamets == argBody.end() ||
            !gamets->is_number_integer() || gametm == argBody.end() || !gametm->is_number_integer() ||
            argCandidates.size() > DialogueRequests::MAX_QUEST_COMMENT_CANDIDATES) {
            return skip("bad_request");
        }
        if (LoadEpoch::ready() != argSession.localEpoch || !LoadEpoch::matches(argSession)) {
            return skip("session_changed");
        }
        if (manualWork.load() != argManualSeen) {
            return skip("manual");
        }
        if (!argQuiet || !narratorQuiet()) {
            return QuestSend::Wait;
        }
        // The switch is read from the same witness that freezes the narrator, so both name one definition.
        // No witness (an edit or the load's restore still running) waits for the window. A witness with no
        // applied checkpoint, as for an idle line, has no narrator and lets only NPCs speak, still fenced on it.
        const auto witness = NarratorCheckpoint::witness(argSession);
        if (!witness) {
            return QuestSend::Wait;
        }
        // manifestOf already checked that the selection is an ordinary entry; a legacy or disabled one only lets NPCs speak.
        const auto* applied = witness->applied.get();
        const bool selected = applied && !applied->narratorId.empty();
        bool narratorEnabled = false;
        if (selected) {
            const auto& settings = applied->narrators.at(applied->narratorId).at("settings");
            const auto enabled = settings.find(QUEST_COMMENT_ENABLED);
            narratorEnabled = enabled != settings.end() && enabled->is_boolean() && enabled->get<bool>();
        }
        if (!narratorEnabled && argCandidates.empty()) {
            return skip(selected ? "disabled" : "no_narrator");
        }
        const auto admission = ChatView::narratorVoiceAdmission();
        if (admission == 0) {
            return QuestSend::Wait;
        }

        // The reservation refuses while any other narrator reply is pending and holds nothing when it refuses.
        const bool reserved = !argCandidates.empty();
        if (reserved && !DialogueRequests::reserveQuestComment(argSession, occurrence, gamets->get<std::int64_t>(), gametm->get<std::int64_t>(),
                            argCandidates, &NarratorDialogue::hasPendingReplyOtherThan, field(argBody, "conversation_id"))) {
            return skip("reservation_refused");
        }
        // Gives the reservation back when nothing is posted after all.
        const auto unreserve = [&]() {
            if (reserved) {
                DialogueRequests::releaseQuestComment(argSession, occurrence);
            }
        };
        std::optional<Operation> operation;
        std::optional<PendingReply> reply;
        if (narratorEnabled) {
            ChatView::withNarratorAdmission(admission, true, [&]() {
                operation = NarratorCheckpoint::beginIfIdle(*witness, applied->narratorId, applied->definitionId);
                return operation.has_value();
            });
            const auto addressee = operation && operation->applied ? addresseeOf(*operation->applied, {}) : std::nullopt;
            if (!addressee || operation->parent.empty()) {
                if (operation) {
                    NarratorCheckpoint::abandon(*operation);
                }
                unreserve();
                return skip("not_idle");
            }
            reply = PendingReply{*operation, occurrence, admission, *addressee};
            // As for a welcome: another chorus member may make the comment once the lead voice's roll admitted it.
            reply->addressee.chosen = ServerHandshake::get().narratorAutomaticSpeaker();
            reply->resultDeadline = std::chrono::steady_clock::now() + AUTOMATIC_RESULT_WAIT;
            reply->trigger = "quest";
            reply->manualSeen = argManualSeen;
            if (reserved) {
                reply->questRelease = std::make_shared<QuestRelease>();
                reply->questRelease->session = argSession;
                reply->questRelease->chain = occurrence;
            }
            bool claimed = false;
            {
                std::lock_guard lock(pendingMutex);
                if (NarratorCheckpoint::current(*operation) && triggerCurrent(*reply) &&
                    !(pending && NarratorCheckpoint::current(pending->operation) && !resultExpired(*pending))) {
                    pending = reply;
                    claimed = true;
                }
            }
            if (!claimed) {
                NarratorCheckpoint::abandon(*operation);
                unreserve();
                return skip("not_idle");
            }
        }

        // The request is withdrawn unsent once any narrator turn, edit or cancel follows the turn it was decided
        // on, or manual work follows; with a narrator claim that turn is the claim's own operation.
        QuestPost post{argSession, occurrence, reserved, reply,
            {{"type", "dialogue.cancel"}, {"companion_comment_only", true}, {"playthrough_id", argSession.playthroughId},
                {"session_id", argSession.sessionId}, {"chain_id", occurrence}, {"gamets", *gamets}, {"gametm", *gametm}},
            operation ? *operation : *witness, argManualSeen};
        auto candidates = Json::array();
        for (const auto& candidate : argCandidates) {
            candidates.push_back({{"rid", candidate.rid}, {"character_id", candidate.characterId}});
        }
        argBody["candidates"] = std::move(candidates);
        argBody["narrator"] = reply ? Json{{"parent", operation->parent}, {"narrator_id", reply->addressee.narratorId}} : Json(nullptr);
        if (reply && reply->addressee.chosen) {
            argBody["narrator"]["speaker_choice"] = true;
        }
        const auto fence = post.fence;
        const auto queued = ApiClient::get().post(DialogueRequests::REQUEST_PATH, std::move(argBody),
            [post = std::move(post)](const ApiResponse& argResponse) { settleQuest(post, argResponse); }, argSession.localEpoch,
            [fence, argManualSeen]() { return NarratorCheckpoint::current(fence) && manualWork.load() == argManualSeen; });
        if (!queued) {
            if (operation) {
                discardReply(*operation, occurrence);
                NarratorCheckpoint::abandon(*operation);
            }
            unreserve();
            return skip("not_queued");
        }
        spdlog::info("quest_comment_requested chain_id={} candidates={} narrator={}", occurrence, argCandidates.size(), reply.has_value());
        return QuestSend::Sent;
    }
}
