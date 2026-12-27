// Observes one player encounter and owns the single automatic NPC comment: a follower's remark after a fight,
// one nearby NPC's line for an idle moment the narrator handed over, the quest comment of an NPC the server chose,
// or the greeting of an NPC the player comes back to.
#include "features/dialogue/DialogueRequests.h"
#include "features/dialogue/BardPerformance.h"

#include "core/AgentRegistry.h"
#include "core/Config.h"
#include "features/dialogue/ConversationRegistry.h"
#include "core/Text.h"
#include "core/Uuid.h"
#include "features/connection/ServerHandshake.h"
#include "features/context/ContextEvents.h"
#include "features/dialogue/CombatBark.h"
#include "features/dialogue/DialogueResults.h"
#include "features/dialogue/DirectorSceneRequest.h"
#include "features/plugins/PluginTurns.h"
#include "features/dialogue/PushToTalk.h"
#include "features/dialogue/SceneObservation.h"
#include "features/narrator/NarratorDialogue.h"
#include "features/references/ReferenceResolver.h"
#include "features/saves/SaveState.h"
#include "features/speech/SpeakerManager.h"
#include "features/vision/NpcPerception.h"
#include "net/ApiClient.h"
#include "net/ServerSocket.h"
#include "skyrim/ActorCondition.h"
#include <algorithm>
#include "skyrim/GameTask.h"
#include "skyrim/SpeakerEligibility.h"
#include "skyrim/PlayerFollowers.h"
#include <cmath>
#include <map>
#include <mutex>
#include <regex>
#include <thread>

namespace chim {
    namespace {
        using Clock = std::chrono::steady_clock;
        constexpr auto SAMPLE_INTERVAL = std::chrono::milliseconds(100);
        constexpr auto QUIET_TIME = std::chrono::seconds(3);
        constexpr auto START_TIMEOUT = std::chrono::seconds(15);
        // The server drops a quest reply it could not write within 30 seconds; the rest covers delivery and fetch.
        constexpr auto QUEST_START_TIMEOUT = std::chrono::seconds(45);
        constexpr int QUEST_UNSELECTED = -1;
        constexpr int QUEST_RELEASED = -2;
        constexpr std::size_t MAX_COMPANIONS = 16;
        constexpr std::size_t MAX_ACTORS_SCANNED = 128;
        constexpr auto REQUEST_PATH = "/api/v1/dialogue/request";
        // How long a game event waits for a quiet moment before it is dropped without a comment.
        constexpr auto EVENT_HOLD = std::chrono::seconds(90);
        // A notable kill waits longer, as the fight it happened in may go on for a while.
        constexpr auto MIGHTY_HOLD = std::chrono::seconds(300);
        constexpr std::string_view MIGHTY_KILL = "mighty_kill";
        // Most game events held at once, and most NPCs offered to a server that picks the speaker.
        constexpr std::size_t MAX_HELD_EVENTS = 3;
        constexpr std::size_t MAX_EVENT_CANDIDATES = 8;
        // Two ambient lines this close in time, by two NPCs this close together, can be one conversation.
        constexpr auto OVERHEARD_WINDOW = std::chrono::seconds(20);
        constexpr float OVERHEARD_PAIR_DISTANCE = 600.0f;
        // The same pair or scene gets at most one overheard_conversation in this time.
        constexpr auto OVERHEARD_REPEAT = std::chrono::seconds(120);
        constexpr std::size_t MAX_AMBIENT_LINES = 16;
        constexpr auto CANCEL_PATH = "/api/v1/dialogue/cancel";
        // NPC greetings: how long an activated NPC waits to come within hearing and in sight of the player, the
        // delay and number of attempts after a busy answer, and the most NPCs waiting at once.
        constexpr auto GREETING_WAIT = std::chrono::seconds(60);
        constexpr auto GREETING_RETRY_DELAY = std::chrono::seconds(10);
        constexpr int GREETING_MAX_ATTEMPTS = 4;
        constexpr std::size_t MAX_QUEUED_GREETINGS = 16;

        // Only the guarded game-thread update reads and writes these encounter fields.
        struct Encounter {
            std::uint64_t epoch = 0;
            RE::TESObjectCELL* cell = nullptr;
            // The worldspace of an outdoor cell, null indoors.
            const RE::TESWorldSpace* world = nullptr;
            std::vector<RE::ActorHandle> companions;
            std::optional<Clock::time_point> quietSince;
            Clock::time_point nextSample{};
            bool tracking = false;
            bool suppressed = false;
        };
        Encounter encounter;

        // One reserved quest NPC, read on the game thread when the reservation was made.
        // A roster member: one NPC a quest or game event comment offered to the server, which picks the speaker.
        struct QuestSpeaker {
            RE::ActorHandle handle;
            std::string rid;
            std::int64_t character = 0;
            std::string registration;
            // Event comment only: sent with the candidate so the server can rank it.
            float distance = 0.0f;
            bool follower = false;
        };

        // Immutable identity travels to the API and speaker threads. They only read atomics
        // and never resolve handles; the game thread rechecks native state. An idle comment has no
        // encounter companions and its speaker need not be a follower.
        struct Comment {
            bool idle = false;
            // NPC greeting only: an idle comment sent as dialogue.npc_greeting, with its own cancel flag.
            bool greeting = false;
            // Quest only: speaker, rid, character and registration stay empty. The roster never changes after the
            // reservation; selected becomes one roster index once, or QUEST_RELEASED, so every thread reads one answer.
            bool quest = false;
            std::vector<QuestSpeaker> roster;
            std::atomic_int selected{QUEST_UNSELECTED};
            // Quest only: the request owner's test for a narrator reply other than its own; set once at reservation.
            bool (*narratorPending)(const std::string& argChain) = nullptr;
            LoadSession session;
            RE::ActorHandle speaker;
            std::vector<RE::ActorHandle> companions;
            std::string rid;
            std::string chain;
            std::string conversation;
            std::int64_t character = 0;
            // Idle only: the server registration the speaker was chosen under.
            std::string registration;
            // Event comment only: the game event the line is about, sent as event, and its details.
            std::string event;
            nlohmann::json details;
            // Plugin turn only: its turn id, sent as turn_id (a requested turn's is also its chain), and who hears the
            // server's answer to a short turn the server pushed.
            std::string turn;
            std::function<void(const ApiResponse&)> answer;
            // Requested turn only (CHIM_API.RequestTurn): its options. For every plugin turn: the speaker's form, whether
            // the server answered 202, the outcome of its bound line (a SpeechOutcome, or -1) and whether its one result
            // was reported.
            bool requested = false;
            PluginTurnOptions options;
            RE::FormID speakerId = 0;
            std::atomic_bool accepted{false};
            std::atomic_int lineOutcome{-1};
            std::atomic_bool reported{false};
            std::int64_t gamets = 0;
            std::int64_t gametm = 0;
            std::uint64_t input = 0;
            std::uint64_t connection = 0;
            Clock::time_point expires;
            std::atomic_bool claimed{false};
            std::atomic_bool started{false};
            std::atomic_bool settled{false};
            // Set before the slot is left when the line ended spoken or with its audio or text completed.
            std::atomic_bool delivered{false};
            std::atomic_uint64_t validationRequested{0};
            std::atomic_uint64_t validationPassed{0};
        };
        std::atomic<std::shared_ptr<Comment>> pending;
        // The newest quest reservation, kept after it leaves the slot so a late server choice can still be confirmed.
        std::atomic<std::shared_ptr<Comment>> lastQuest;
        std::atomic_uint64_t inputGeneration{0};

        // The game events still waiting for a comment, in the load they happened in; game thread only.
        struct HeldEvent {
            std::string event;
            nlohmann::json details;
            std::uint64_t epoch = 0;
            Clock::time_point noted{};
            Clock::time_point until{};
            // location_entered only: the player's location change it belongs to.
            std::uint64_t location = 0;
            // Set once the event was logged as waiting for an NPC who can comment on it.
            bool waiting = false;
        };
        std::vector<HeldEvent> heldEvents;
        std::uint64_t locationGeneration = 0;

        // Recent ambient lines for overheard conversations, newest last; game thread only.
        struct AmbientLine {
            RE::ActorHandle speaker;
            RE::FormID formId = 0;
            std::uint16_t subtype = 0;
            RE::FormID scene = 0;
            std::uint64_t epoch = 0;
            std::uint64_t input = 0;
            Clock::time_point at{};
        };
        std::vector<AmbientLine> ambientLines;
        // When each speaker pair ("low|high") or scene ("s|id") last got an overheard_conversation.
        std::map<std::string, Clock::time_point> overheardUsed;

        // Lower is more important; the order the server's catalog uses.
        int eventRank(std::string_view argEvent) {
            static constexpr std::pair<std::string_view, int> RANKS[] = {{MIGHTY_KILL, 1}, {"shout_learned", 2}, {"dragon_soul", 3},
                {"level_up", 4}, {"bleedout", 5}, {"woke_up", 7}, {"fast_travel_arrival", 8},
                {"location_entered", 9}, {"lockpick", 10}, {"grab_item", 11}, {"overheard_conversation", 12}};
            for (const auto& [event, rank] : RANKS) {
                if (event == argEvent) {
                    return rank;
                }
            }
            return 100;
        }
        // The events the server lets any nearby NPC comment on; every other one is for followers only.
        bool followersOnly(std::string_view argEvent) {
            return argEvent != "shout_learned" && argEvent != "dragon_soul" && argEvent != "level_up";
        }

        // The newest idle occurrence handed to requestNpcBored; game thread only. One occurrence is used once.
        std::string lastIdleOccurrence;

        // The search bit distinguishes active pursuit from a truly quiet encounter on 1.6.1170.
        bool fighting(const RE::Actor& actor) {
            return !actor.IsDead() && (actor.IsInCombat() ||
                actor.GetActorRuntimeData().boolBits.all(RE::Actor::BOOL_BITS::kSearchingInCombat));
        }

        // Ends comment's plugin turn once, from whichever thread ends it first: argResult 1 spoken, 0 skipped or -1 failed.
        // argReport sends what the game decided to POST plugins/turn-result; a requested turn's caller always hears it.
        void finishPluginTurn(Comment& comment, int argResult, std::string argReason, PluginTurns::Report argReport) {
            if (comment.turn.empty() || comment.reported.exchange(true)) {
                return;
            }
            PluginTurns::Requested requested;
            requested.event = comment.event;
            requested.characterId = comment.character;
            requested.speakerId = comment.speakerId;
            requested.options = comment.options;
            PluginTurns::finish(comment.session, comment.turn, comment.requested ? &requested : nullptr, argResult, std::move(argReason), argReport);
        }

        // Outdoors a cell border is only a line on the map, so two actors side by side may stand in different cells.
        bool sharesSpace(const RE::Actor& argFirst, const RE::Actor& argSecond) {
            const auto* first = argFirst.GetParentCell();
            const auto* second = argSecond.GetParentCell();
            return first && second && (first == second || (first->IsExteriorCell() && second->IsExteriorCell() &&
                argFirst.GetWorldspace() == argSecond.GetWorldspace()));
        }

        // Companions that leave the player or cannot be resolved are never eligible to speak.
        bool nearbyCompanion(const RE::PlayerCharacter& player, RE::Actor& actor) {
            const float distance = Config::get().listenDistance;
            return !actor.IsPlayerRef() && !actor.IsDead() && actor.Is3DLoaded() && PlayerFollowers::isFollower(actor) &&
                sharesSpace(actor, player) &&
                actor.GetPosition().GetSquaredDistance(player.GetPosition()) <= distance * distance;
        }

        // The roster NPC the server chose (quest or event comment), or null before then or after a release. Any thread.
        const QuestSpeaker* questSpeaker(const Comment& comment) {
            const auto index = comment.selected.load();
            return !comment.roster.empty() && index >= 0 ? &comment.roster[static_cast<std::size_t>(index)] : nullptr;
        }

        // Accepts argRid with argCharacter as the quest speaker when it is an offered pair and no other pair or release
        // came first. The same pair again is accepted; a different one never replaces it. Safe on any thread.
        const QuestSpeaker* selectQuestSpeaker(Comment& comment, const std::string& argRid, std::int64_t argCharacter) {
            for (std::size_t index = 0; index < comment.roster.size(); ++index) {
                const auto& member = comment.roster[index];
                if (member.rid != argRid || member.character != argCharacter) {
                    continue;
                }
                auto expected = QUEST_UNSELECTED;
                const auto wanted = static_cast<int>(index);
                return comment.selected.compare_exchange_strong(expected, wanted) || expected == wanted ? &member : nullptr;
            }
            return nullptr;
        }

        // A quest comment asks its request owner, which exempts only that request's own narrator reply, both before
        // and after its line is bound; every other comment yields to any pending narrator reply.
        bool narratorBlocks(const Comment& comment) {
            return comment.quest ? comment.narratorPending(comment.chain) : NarratorDialogue::hasPendingReply();
        }

        // Safe on the API and audio threads; a new turn, load or connection retires the exact owner.
        bool current(const std::shared_ptr<Comment>& comment) {
            return pending.load() == comment && inputGeneration.load() == comment->input &&
                LoadEpoch::matches(comment->session) && ServerSocket::get().connectionEpoch() == comment->connection &&
                (comment->started.load() || Clock::now() < comment->expires);
        }

        // Recheck the exact native speaker and every encounter participant at playback boundaries.
        // A rostered comment (quest, or event with candidates) has no speaker until the server chooses one; until then
        // only the fights are checked.
        bool actorsCurrent(const Comment& comment, RE::PlayerCharacter& player) {
            // A comment asked with in_combat plays through the fight; only its speaker's own rules still hold.
            if (!comment.options.inCombat && fighting(player)) {
                return false;
            }
            const auto chosen = questSpeaker(comment);
            if (chosen || (comment.idle && comment.roster.empty())) {
                // The idle or quest speaker must still pass the rules it was chosen by, as the same character.
                const auto& rid = chosen ? chosen->rid : comment.rid;
                const auto actor = (chosen ? chosen->handle : comment.speaker).get();
                const auto speaker = actor && ReferenceResolver::toRid(actor->GetFormID()) == rid ?
                    DialogueRequests::idleSpeaker(actor.get(), comment.session) : std::nullopt;
                if (!speaker || (!comment.options.inCombat && fighting(*actor)) || speaker->characterId != (chosen ? chosen->character : comment.character) ||
                    speaker->registration != (chosen ? chosen->registration : comment.registration)) {
                    return false;
                }
                if (comment.options.inCombat) {
                    return true;
                }
            } else if (comment.roster.empty()) {
                const auto actor = comment.speaker.get();
                if (!actor || ReferenceResolver::toRid(actor->GetFormID()) != comment.rid || !nearbyCompanion(player, *actor) ||
                    !SpeakerEligibility::mayVolunteer(*actor)) {
                    return false;
                }
                const auto registered = AgentRegistry::get().find(comment.rid);
                if (!registered || !registered->active || registered->state != Agent::State::MANAGED ||
                    registered->characterId != comment.character || registered->sessionId != comment.session.sessionId) {
                    return false;
                }
            }
            for (const auto& handle : comment.companions) {
                const auto participant = handle.get();
                if (!participant || fighting(*participant)) {
                    return false;
                }
            }
            // A different teammate can resume fighting before the player's own flag updates.
            auto* process = RE::ProcessLists::GetSingleton();
            if (!process || process->highActorHandles.size() > MAX_ACTORS_SCANNED) {
                return false;
            }
            return std::none_of(process->highActorHandles.begin(), process->highActorHandles.end(), [&](const auto& handle) {
                const auto companion = handle.get();
                return companion && nearbyCompanion(player, *companion) && fighting(*companion);
            });
        }

        // Only the owner can retire this chain or stop its audio, even if a late callback follows a new encounter.
        // True only when this call removed comment from the slot.
        bool retire(const std::shared_ptr<Comment>& comment, bool notifyServer) {
            auto expected = comment;
            if (!pending.compare_exchange_strong(expected, nullptr)) {
                return false;
            }
            // A plugin turn the server accepted ends here: spoken when its line was delivered, else failed, which the server
            // hears too.
            if (!comment->turn.empty() && comment->accepted.load()) {
                if (comment->delivered.load()) {
                    finishPluginTurn(*comment, 1, {}, PluginTurns::Report::NONE);
                } else {
                    const auto outcome = comment->lineOutcome.load();
                    const char* reason = "retired";
                    if (outcome == static_cast<int>(SpeechOutcome::INTERRUPTED)) {
                        reason = "interrupted";
                    } else if (outcome == static_cast<int>(SpeechOutcome::SKIPPED)) {
                        reason = "not_played";
                    }
                    finishPluginTurn(*comment, -1, reason, PluginTurns::Report::SERVER);
                }
            }
            SpeakerManager::get().stopObsoleteCompanionComment();
            // The quest request's sender owns its server cancel; the companion-only cancel targets another scope.
            // A greeting is cancelled with its own flag, which the server refuses next to companion_comment_only.
            if (notifyServer && !comment->quest && LoadEpoch::matches(comment->session)) {
                ApiClient::get().post(CANCEL_PATH, {{"type", "dialogue.cancel"},
                    {comment->greeting ? "npc_greeting_only" : "companion_comment_only", true},
                    {"playthrough_id", comment->session.playthroughId}, {"session_id", comment->session.sessionId},
                    {"chain_id", comment->chain}, {"gamets", comment->gamets}, {"gametm", comment->gametm}},
                    nullptr, comment->session.localEpoch);
            }
            return true;
        }

        // Game thread: makes comment the owned comment and queues it as type. Nothing is sent when input or
        // the connection changed since the speaker was chosen. A refused or unsent request retires the comment and
        // is never resent or given to another speaker. True when the request was queued.
        bool dispatch(const std::shared_ptr<Comment>& comment, const char* type) {
            if (inputGeneration.load() != comment->input || ServerSocket::get().connectionEpoch() != comment->connection) {
                return false;
            }
            // A greeting's result carries no conversation, so it never joins one.
            if (ConversationRegistry::enabled() && !comment->greeting) {
                comment->conversation = Uuid::random();
            }
            pending.store(comment);
            nlohmann::json body = {{"type", type}, {"chain_id", comment->chain},
                {"playthrough_id", comment->session.playthroughId}, {"session_id", comment->session.sessionId},
                {"gamets", comment->gamets}, {"gametm", comment->gametm}};
            // The server caps a greeting body at 2,048 bytes and reads only these fields and the speaker.
            const bool extras = !comment->greeting;
            if (!comment->conversation.empty()) {
                body["multichat"] = true;
                body["conversation_id"] = comment->conversation;
                body["generations"] = static_cast<int>(ServerHandshake::get().conversations().generations);
            }
            if (comment->roster.empty()) {
                body["speaker_rid"] = comment->rid;
                body["speaker_character_id"] = comment->character;
                // Only the normal idle slot in an inn can offer a reprise. Quest and plugin comments stay speech.
                if (std::string_view(type) == "dialogue.npc_bored" && ActorCondition::onMainThread()) {
                    constexpr RE::FormID LOC_TYPE_INN = 0x1CB87;
                    auto actor = comment->speaker.get();
                    auto* location = actor ? actor->GetCurrentLocation() : nullptr;
                    auto* inn = RE::TESForm::LookupByID<RE::BGSKeyword>(LOC_TYPE_INN);
                    if (location && inn && location->HasKeyword(inn)) {
                        offerBardPerformance(body, *actor);
                    }
                }
            } else {
                // The server picks one of these; the reply is bound only to an offered rid and character.
                auto candidates = nlohmann::json::array();
                for (const auto& member : comment->roster) {
                    candidates.push_back({{"rid", member.rid}, {"character_id", member.character},
                        {"distance", std::round(member.distance)}, {"follower", member.follower}});
                }
                body["candidates"] = std::move(candidates);
            }
            if (!comment->event.empty()) {
                body["event"] = comment->event;
            }
            if (!comment->turn.empty()) {
                body["turn_id"] = comment->turn;
            }
            // Sent only when the game let the line through while somebody fights.
            if (comment->options.inCombat) {
                const auto speaker = comment->speaker.get();
                auto* player = RE::PlayerCharacter::GetSingleton();
                if ((player && fighting(*player)) || (speaker && fighting(*speaker))) {
                    body["in_combat"] = true;
                }
            }
            // What the speaker can see from its own eyes, for the comment it is about to make.
            if (const auto speaker = extras ? comment->speaker.get() : RE::NiPointer<RE::Actor>()) {
                if (auto perception = NpcPerception::get().forReply(speaker.get()); perception && (*perception)["owner_rid"] == comment->rid) {
                    body["npc_perception"] = std::move(*perception);
                }
            }
            // The scene the comment is made in. A rostered comment has no speaker yet, so every candidate is described
            // and the server uses the one it picks.
            std::vector<RE::NiPointer<RE::Actor>> held;
            if (comment->roster.empty()) {
                held.push_back(comment->speaker.get());
            }
            for (const auto& member : comment->roster) {
                held.push_back(member.handle.get());
            }
            std::vector<RE::Actor*> speakers;
            for (const auto& actor : held) {
                if (actor) {
                    speakers.push_back(actor.get());
                }
            }
            if (auto scene = extras ? SceneObservation::forUnpromptedLine(speakers) : nlohmann::json(); !scene.is_null()) {
                body[SceneObservation::FIELD] = std::move(scene);
            }
            if (comment->details.is_object() && !comment->details.empty()) {
                body["details"] = comment->details;
            }
            if (!ApiClient::get().post(REQUEST_PATH, std::move(body), [comment](const ApiResponse& response) {
                    if (response.status == 202 && !comment->turn.empty()) {
                        // Retired before the answer came: no line of it will be bound.
                        comment->accepted.store(true);
                        if (pending.load() != comment) {
                            finishPluginTurn(*comment, -1, "retired", PluginTurns::Report::SERVER);
                        }
                    } else if (comment->requested) {
                        const auto status = response.status == 200 && response.body.is_object() ? response.body.value("status", std::string()) : std::string();
                        if (status == "started") {
                            // The owner made it a full turn: plugin.turn follows under the same turn id, and its result
                            // comes when that turn ends.
                            if (!comment->reported.exchange(true)) {
                                PluginTurns::Requested requested;
                                requested.event = comment->event;
                                requested.characterId = comment->character;
                                requested.speakerId = comment->speakerId;
                                requested.options = comment->options;
                                PluginTurns::get().awaitFull(comment->session, comment->turn, std::move(requested));
                            }
                        } else if (status == "skipped") {
                            // The server already ended it.
                            finishPluginTurn(*comment, 0, response.body.value("reason", std::string("server_skipped")), PluginTurns::Report::NONE);
                        } else {
                            const char* reason = response.withdrawn ? "withdrawn" : (response.status == 0 ? "no_answer" : "refused");
                            finishPluginTurn(*comment, -1, reason, response.withdrawn ? PluginTurns::Report::NONE : PluginTurns::Report::SERVER);
                        }
                    }
                    if (response.status != 202) {
                        retire(comment, !response.withdrawn && response.status == 0);
                    }
                    if (comment->answer) {
                        comment->answer(response);
                    }
                }, comment->session.localEpoch, [comment]() { return current(comment); })) {
                retire(comment, false);
                return false;
            }
            return true;
        }

        // Game thread, on a sampled player update: asks for the most important held event's comment once nothing has
        // priority. Events keep waiting while the player fights, speaks or another comment owns the place. One that
        // expired, crossed a load, belongs to a location the player already left or that the server does not comment
        // on is dropped. When one is asked for (or nobody qualifies), every held event is dropped.
        // argCaptureBusy is the caller's push-to-talk test, which only DialogueRequests may read.
        void pollEventComment(RE::PlayerCharacter& argPlayer, std::uint64_t argEpoch, Clock::time_point argNow, bool argCaptureBusy) {
            if (heldEvents.empty()) {
                return;
            }
            const auto& handshake = ServerHandshake::get();
            std::erase_if(heldEvents, [&](const HeldEvent& held) {
                const char* reason = nullptr;
                if (held.epoch != argEpoch) {
                    reason = "session_changed";
                } else if (argNow >= held.until) {
                    reason = "expired";
                } else if (held.location != 0 && held.location != locationGeneration) {
                    reason = "moved_on";
                } else if (!handshake.eventComments() || !handshake.eventCommentType(held.event)) {
                    reason = "not_supported";
                }
                if (reason) {
                    spdlog::info("event_comment_skipped event={} reason={}", held.event, reason);
                }
                return reason != nullptr;
            });
            if (heldEvents.empty()) {
                return;
            }
            // Same priority rules as a companion comment; a fight still being settled waits for its own comment.
            if (fighting(argPlayer) || pending.load() || encounter.tracking) {
                return;
            }
            if (argCaptureBusy || SpeakerManager::get().busyForCompanionComment() || NarratorDialogue::hasPendingReply() ||
                ServerSocket::get().clientId().empty()) {
                return;
            }
            const auto dropAll = [](const char* argReason) {
                for (const auto& held : heldEvents) {
                    spdlog::info("event_comment_skipped event={} reason={}", held.event, argReason);
                }
                heldEvents.clear();
            };
            const auto session = LoadEpoch::sessionOf(argEpoch);
            auto* process = RE::ProcessLists::GetSingleton();
            if (!session) {
                return dropAll("session_changed");
            }
            if (!process || process->highActorHandles.size() > MAX_ACTORS_SCANNED) {
                return dropAll("actor_census");
            }

            // The most important event; between equals, the newest.
            const auto best = std::min_element(heldEvents.begin(), heldEvents.end(), [](const HeldEvent& a, const HeldEvent& b) {
                const auto rankA = eventRank(a.event), rankB = eventRank(b.event);
                return rankA != rankB ? rankA < rankB : a.noted > b.noted;
            });
            const HeldEvent held = *best;
            // The remark on a notable kill waits for the followers' fight to end too, or it would be cut off at once.
            if (held.event == MIGHTY_KILL && std::any_of(process->highActorHandles.begin(), process->highActorHandles.end(),
                    [&argPlayer](const auto& handle) {
                        const auto companion = handle.get();
                        return companion && nearbyCompanion(argPlayer, *companion) && fighting(*companion);
                    })) {
                return;
            }
            const auto bestIndex = static_cast<std::size_t>(best - heldEvents.begin());
            const bool overheard = held.event == "overheard_conversation";
            const bool offer = handshake.eventCommentCandidates();
            // An overheard conversation that cannot be offered drops alone; the events it outranked wait for the next poll.
            const auto dropOverheard = [&](const char* argReason) {
                spdlog::info("event_comment_skipped event={} reason={}", held.event, argReason);
                heldEvents.erase(heldEvents.begin() + static_cast<std::ptrdiff_t>(bestIndex));
            };
            if (overheard && !offer) {
                return dropOverheard("not_supported");
            }

            // An overheard conversation is offered only to followers who can hear both of its speakers.
            std::vector<RE::NiPointer<RE::Actor>> speakers;
            if (overheard) {
                const auto rids = held.details.find("speaker_rids");
                for (const auto& rid : rids != held.details.end() && rids->is_array() ? *rids : nlohmann::json::array()) {
                    const auto formId = rid.is_string() ? ReferenceResolver::parseRid(rid.get<std::string>()) : std::nullopt;
                    auto* actor = formId ? ReferenceResolver::findActor(*formId) : nullptr;
                    if (actor && actor->Is3DLoaded() && !actor->IsDead()) {
                        speakers.emplace_back(actor);
                    }
                }
                if (speakers.size() != 2) {
                    return dropOverheard("speakers_gone");
                }
            }
            const float hearing = Config::get().listenDistance;
            // Followers first, then the nearest idle speaker; equal distances go to the lower form ID.
            std::vector<std::pair<DialogueRequests::SpeechCandidate, bool>> found;
            for (const auto& handle : process->highActorHandles) {
                const auto actor = handle.get();
                if (!actor || fighting(*actor)) {
                    continue;
                }
                const bool follower = PlayerFollowers::isFollower(*actor);
                if (overheard && (!follower || std::any_of(speakers.begin(), speakers.end(), [&](const auto& speaker) {
                        return speaker.get() == actor.get() ||
                            speaker->GetPosition().GetSquaredDistance(actor->GetPosition()) > hearing * hearing;
                    }))) {
                    continue;
                }
                // A late arrival cannot have seen the grab, even if now standing beside the player.
                if (const auto seen = held.details.find("witnesses"); seen != held.details.end() &&
                    std::find(seen->begin(), seen->end(), ReferenceResolver::toRid(actor->GetFormID())) == seen->end()) {
                    continue;
                }
                if (auto candidate = DialogueRequests::idleSpeaker(actor.get(), *session)) {
                    found.emplace_back(std::move(*candidate), follower);
                }
            }
            std::sort(found.begin(), found.end(), [](const auto& a, const auto& b) {
                if (a.second != b.second) {
                    return a.second;
                }
                return a.first.distance != b.first.distance ? a.first.distance < b.first.distance : a.first.formId < b.first.formId;
            });
            // Followers sort first, so the first one tells whether any was found.
            if (found.empty() || (followersOnly(held.event) && !found.front().second)) {
                if (overheard) {
                    return dropOverheard("no_speaker");
                }
                // A follower often arrives a little after the player, or was told to wait during the fight: the event is
                // held until one is near, it expires or the player moves on.
                if (!heldEvents[bestIndex].waiting) {
                    heldEvents[bestIndex].waiting = true;
                    spdlog::info("event_comment_waiting event={} reason=no_speaker", held.event);
                }
                return;
            }
            for (std::size_t index = 0; index < heldEvents.size(); ++index) {
                if (index != bestIndex) {
                    spdlog::info("event_comment_skipped event={} reason=outranked", heldEvents[index].event);
                }
            }
            heldEvents.clear();

            const auto comment = std::make_shared<Comment>();
            comment->idle = true;
            comment->event = held.event;
            comment->details = held.details;
            comment->details.erase("witnesses");
            // The arrival names the place the player stands in now; during the fast travel event it may still be loading.
            if (held.event == "fast_travel_arrival") {
                const auto* location = argPlayer.GetCurrentLocation();
                if (const auto name = location ? Text::from(location->GetFullName()) : std::string(); !name.empty()) {
                    comment->details["location"] = Text::limit(name, 80);
                }
            }
            comment->session = *session;
            if (offer) {
                // The server picks the speaker from these; each stays pinned by the idle speaker rules it was found by.
                for (std::size_t index = 0; index < found.size() && index < MAX_EVENT_CANDIDATES; ++index) {
                    const auto& [candidate, follower] = found[index];
                    comment->roster.push_back({candidate.handle, ReferenceResolver::toRid(candidate.formId), candidate.characterId,
                        candidate.registration, candidate.distance, follower});
                }
            } else {
                // An older server takes one speaker, pinned by the idle speaker rules it was chosen under.
                const auto& selected = found.front().first;
                comment->speaker = selected.handle;
                comment->rid = ReferenceResolver::toRid(selected.formId);
                comment->character = selected.characterId;
                comment->registration = selected.registration;
            }
            comment->chain = Uuid::random();
            comment->gamets = SaveState::currentGamets();
            comment->gametm = ContextEvents::currentGametm();
            comment->input = inputGeneration.load();
            comment->connection = ServerSocket::get().connectionEpoch();
            comment->expires = argNow + START_TIMEOUT;
            if (dispatch(comment, "dialogue.event_comment")) {
                spdlog::info("event_comment_selected event={} chain_id={} candidates={} rid={}", held.event, comment->chain,
                    comment->roster.empty() ? 1 : comment->roster.size(), comment->roster.empty() ? comment->rid : std::string("server"));
            } else {
                spdlog::info("event_comment_skipped event={} reason=not_queued", held.event);
            }
        }

        // One NPC the server just activated, waiting to be asked for its greeting. The game does not look for NPCs:
        // only the NPCs NpcRegistration reports are queued, and only those are checked until they are asked or expire.
        // The server decides whether the NPC greets (its setting and two game days since the last direct exchange).
        struct QueuedGreeting {
            std::string rid;
            std::uint64_t epoch = 0;
            Clock::time_point notBefore{};
            Clock::time_point until{};
            int attempts = 0;
            // The last reason the NPC was not asked yet, logged when it expires; a string literal.
            const char* held = "not_checked";
        };

        // Filled from the socket thread and the API thread, emptied on the game thread; both hold the mutex.
        std::mutex greetingMutex;
        std::vector<QueuedGreeting> queuedGreetings;

        // Puts argRid back in the queue after a busy or lost answer, at most GREETING_MAX_ATTEMPTS times in all.
        void requeueGreeting(QueuedGreeting argGreeting) {
            if (argGreeting.attempts >= GREETING_MAX_ATTEMPTS) {
                spdlog::info("npc_greeting_skipped rid={} reason=retries_spent", argGreeting.rid);
                return;
            }
            const auto now = Clock::now();
            argGreeting.notBefore = now + GREETING_RETRY_DELAY;
            argGreeting.until = std::max(argGreeting.until, argGreeting.notBefore + GREETING_WAIT);
            std::lock_guard lock(greetingMutex);
            if (queuedGreetings.size() < MAX_QUEUED_GREETINGS && std::none_of(queuedGreetings.begin(), queuedGreetings.end(),
                    [&](const QueuedGreeting& queued) { return queued.rid == argGreeting.rid; })) {
                queuedGreetings.push_back(std::move(argGreeting));
            }
        }

        // API thread: logs the server's answer to a greeting. Only busy, or an answer that never came, is asked again.
        void noteGreetingAnswer(const QueuedGreeting& argGreeting, const ApiResponse& argResponse) {
            const auto reason = argResponse.status == 200 && argResponse.body.is_object() ?
                argResponse.body.value("reason", std::string("unknown")) : std::string();
            if (argResponse.status == 202) {
                spdlog::info("npc_greeting_accepted rid={}", argGreeting.rid);
                return;
            }
            if (argResponse.status == 200) {
                spdlog::info("npc_greeting_skipped rid={} reason={}", argGreeting.rid, reason);
            } else {
                spdlog::warn("npc_greeting_failed rid={} status={} withdrawn={}", argGreeting.rid, argResponse.status, argResponse.withdrawn);
            }
            if (reason == "busy" || (argResponse.status == 0 && !argResponse.withdrawn)) {
                requeueGreeting(argGreeting);
            }
        }

        // Game thread, on a sampled player update: asks the first queued NPC that can greet now. An NPC must be one the
        // server manages in this load, pass the idle speaker rules, be within hearing and see the player; until then it
        // waits in the queue, at most GREETING_WAIT. Nothing is asked while anything else has priority.
        // argCaptureBusy is the caller's push-to-talk test.
        void pollNpcGreeting(RE::PlayerCharacter& argPlayer, std::uint64_t argEpoch, Clock::time_point argNow, bool argCaptureBusy) {
            std::unique_lock lock(greetingMutex);
            std::erase_if(queuedGreetings, [&](const QueuedGreeting& queued) {
                const char* reason = queued.epoch != argEpoch ? "session_changed" : (argNow >= queued.until ? "expired" : nullptr);
                if (reason) {
                    spdlog::info("npc_greeting_skipped rid={} reason={} held={}", queued.rid, reason, queued.held);
                }
                return reason != nullptr;
            });
            if (queuedGreetings.empty()) {
                return;
            }
            // An NPC near the player while the dialogue menu is open is already being talked to: no greeting follows.
            auto* ui = RE::UI::GetSingleton();
            if (ui && ui->IsMenuOpen(RE::DialogueMenu::MENU_NAME)) {
                for (const auto& queued : queuedGreetings) {
                    spdlog::info("npc_greeting_skipped rid={} reason=in_dialogue", queued.rid);
                }
                queuedGreetings.clear();
                return;
            }
            // Same priority rules as any automatic comment: the queue waits until nothing else is going on.
            const auto session = LoadEpoch::sessionOf(argEpoch);
            if (!session || fighting(argPlayer) || pending.load() || encounter.tracking || argCaptureBusy ||
                SpeakerManager::get().busyForCompanionComment() || NarratorDialogue::hasPendingReply() ||
                ServerSocket::get().clientId().empty() || !ServerHandshake::get().npcAutoGreeting()) {
                for (auto& queued : queuedGreetings) {
                    queued.held = "game_busy";
                }
                return;
            }

            const float hearing = Config::get().listenDistance;
            std::optional<DialogueRequests::SpeechCandidate> selected;
            auto chosen = queuedGreetings.end();
            for (auto queued = queuedGreetings.begin(); queued != queuedGreetings.end(); ++queued) {
                if (argNow < queued->notBefore) {
                    continue;
                }
                const auto formId = ReferenceResolver::parseRid(queued->rid);
                auto* actor = formId ? ReferenceResolver::findActor(*formId) : nullptr;
                // Either one seeing the other is enough: an NPC turned away still notices the player walking up.
                bool unused = false;
                if (!actor) {
                    queued->held = "not_loaded";
                } else if (fighting(*actor)) {
                    queued->held = "fighting";
                } else if (!sharesSpace(*actor, argPlayer) ||
                    actor->GetPosition().GetSquaredDistance(argPlayer.GetPosition()) > hearing * hearing) {
                    queued->held = "too_far";
                } else if (!actor->HasLineOfSight(&argPlayer, unused) && !argPlayer.HasLineOfSight(actor, unused)) {
                    queued->held = "out_of_sight";
                } else if (auto candidate = DialogueRequests::idleSpeaker(actor, *session)) {
                    selected = std::move(candidate);
                    chosen = queued;
                    break;
                } else {
                    queued->held = "not_idle_speaker";
                }
            }
            if (!selected) {
                return;
            }
            auto greeting = std::move(*chosen);
            queuedGreetings.erase(chosen);
            lock.unlock();

            ++greeting.attempts;
            const auto comment = std::make_shared<Comment>();
            comment->idle = true;
            comment->greeting = true;
            comment->session = *session;
            comment->speaker = selected->handle;
            comment->rid = ReferenceResolver::toRid(selected->formId);
            comment->character = selected->characterId;
            comment->registration = selected->registration;
            comment->chain = Uuid::random();
            comment->gamets = SaveState::currentGamets();
            comment->gametm = ContextEvents::currentGametm();
            comment->input = inputGeneration.load();
            comment->connection = ServerSocket::get().connectionEpoch();
            comment->expires = argNow + START_TIMEOUT;
            comment->answer = [greeting](const ApiResponse& argResponse) { noteGreetingAnswer(greeting, argResponse); };
            if (dispatch(comment, "dialogue.npc_greeting")) {
                spdlog::info("npc_greeting_requested chain_id={} rid={} character_id={} attempt={}", comment->chain, comment->rid,
                    comment->character, greeting.attempts);
            } else {
                // Nothing was sent, so the NPC may be asked again a little later.
                spdlog::info("npc_greeting_skipped rid={} reason=not_queued", comment->rid);
                requeueGreeting(std::move(greeting));
            }
        }
    }

    void DialogueRequests::noteNpcActivated(const std::string& argRid, std::uint64_t argEpoch) {
        // Any thread. A server without greetings, or a full queue, asks nobody. The same NPC is queued once.
        if (argRid.empty() || argEpoch == 0 || !ServerHandshake::get().npcAutoGreeting()) {
            return;
        }
        const auto now = Clock::now();
        std::lock_guard lock(greetingMutex);
        if (std::any_of(queuedGreetings.begin(), queuedGreetings.end(), [&](const QueuedGreeting& queued) { return queued.rid == argRid; })) {
            return;
        }
        if (queuedGreetings.size() >= MAX_QUEUED_GREETINGS) {
            spdlog::info("npc_greeting_skipped rid={} reason=queue_full", argRid);
            return;
        }
        queuedGreetings.push_back({argRid, argEpoch, now, now + GREETING_WAIT, 0});
    }

    void DialogueRequests::noteGrabChange(const std::string& argRid, const std::string& argName, bool argGrabbed) {
        // A release still updates context and cancels an unspoken reaction for this exact reference.
        if (!argGrabbed) {
            const auto stale = [&](const auto& entry) {
                return entry.event == "grab_item" && entry.details.value("reference_rid", "") == argRid;
            };
            std::erase_if(heldEvents, stale);
            if (const auto comment = pending.load(); comment && stale(*comment) && !comment->started.load()) {
                retire(comment, true);
            }
            return;
        }
        if (!ServerHandshake::get().eventCommentType("grab_item")) {
            return;
        }
        // Capture sight now; the existing comment selector checks proximity and availability again later.
        auto* player = RE::PlayerCharacter::GetSingleton();
        auto seen = nlohmann::json::array();
        for (const auto& rid : ContextEvents::witnesses()) {
            const auto id = ReferenceResolver::parseRid(rid);
            auto* actor = id ? ReferenceResolver::findActor(*id) : nullptr;
            bool unused = false;
            if (actor && actor->Is3DLoaded() && !actor->IsDead() && actor->HasLineOfSight(player, unused)) {
                seen.push_back(rid);
            }
        }
        if (!seen.empty()) {
            noteEventComment("grab_item", {{"item", argName}, {"reference_rid", argRid}, {"witnesses", std::move(seen)}});
        }
    }

    void DialogueRequests::noteEventComment(const char* argEvent, nlohmann::json argDetails) {
        const auto epoch = LoadEpoch::ready();
        if (!argEvent || !epoch || !ActorCondition::onMainThread()) {
            return;
        }
        const std::string event = argEvent;
        const auto now = Clock::now();
        // A physical gesture is only interesting for a few seconds, even if the player is still busy.
        const auto lifetime = event == "grab_item" ? std::chrono::seconds(5) :
            (event == MIGHTY_KILL ? MIGHTY_HOLD : EVENT_HOLD);
        // The same event again replaces the one held, so a word wall's shout and word statistics give one comment.
        std::erase_if(heldEvents, [&event](const HeldEvent& held) { return held.event == event; });
        heldEvents.push_back({event, argDetails.is_object() ? std::move(argDetails) : nlohmann::json::object(), epoch, now,
            now + lifetime, event == "location_entered" ? locationGeneration : 0});
        if (heldEvents.size() > MAX_HELD_EVENTS) {
            // The least important goes first; between equals, the oldest.
            const auto worst = std::max_element(heldEvents.begin(), heldEvents.end(), [](const HeldEvent& a, const HeldEvent& b) {
                const auto rankA = eventRank(a.event), rankB = eventRank(b.event);
                return rankA != rankB ? rankA < rankB : a.noted > b.noted;
            });
            spdlog::info("event_comment_skipped event={} reason=outranked", worst->event);
            heldEvents.erase(worst);
        }
    }

    void DialogueRequests::dropHeldEventComments(const char* argReason) {
        // Comments already asked for are retired by the encounter poll; these have not been sent yet.
        if (!ActorCondition::onMainThread()) {
            return;
        }
        for (const auto& held : heldEvents) {
            spdlog::info("event_comment_skipped event={} reason={}", held.event, argReason);
        }
        heldEvents.clear();
    }

    void DialogueRequests::noteLocationChange() {
        if (!ActorCondition::onMainThread()) {
            return;
        }
        ++locationGeneration;
        // An unplayed comment about the place just left is retired; other comments keep their own checks.
        if (const auto comment = pending.load(); comment && comment->event == "location_entered" && !comment->started.load()) {
            retire(comment, true);
        }
    }

    std::optional<RE::FormID> DialogueRequests::noteAmbientLine(RE::Actor* argSpeaker, std::uint16_t argSubtype, RE::FormID argScene) {
        using Subtype = RE::DIALOGUE_DATA::Subtype;
        const auto epoch = LoadEpoch::ready();
        if (!argSpeaker || !epoch || !ActorCondition::onMainThread() || argSpeaker->IsPlayerRef() || argSpeaker->IsPlayerTeammate()) {
            return std::nullopt;
        }
        const auto now = Clock::now();
        const auto input = inputGeneration.load();
        // While the player talks through the dialogue menu nothing pairs, and the lines before it no longer count.
        if (auto* ui = RE::UI::GetSingleton(); ui && ui->IsMenuOpen(RE::DialogueMenu::MENU_NAME)) {
            ambientLines.clear();
            return std::nullopt;
        }
        // A scene the player takes part in (a briefing) is spoken to the player, not overheard.
        auto* player = RE::PlayerCharacter::GetSingleton();
        const auto* playerScene = player ? player->GetCurrentScene() : nullptr;
        if (argScene != 0 && playerScene && playerScene->GetFormID() == argScene) {
            return std::nullopt;
        }
        std::erase_if(ambientLines, [&](const AmbientLine& line) {
            return line.epoch != epoch || line.input != input || now - line.at > OVERHEARD_WINDOW;
        });
        std::erase_if(overheardUsed, [&](const auto& used) { return now - used.second > OVERHEARD_REPEAT; });
        // Only scene lines and custom topics (dialogue packages between NPCs) can be a conversation the player overhears;
        // greetings, combat, detection and idle mutters are not.
        const auto subtype = static_cast<Subtype>(argSubtype);
        const bool talk = subtype == Subtype::kScene || subtype == Subtype::kCustom;
        std::optional<RE::FormID> partner;
        if (talk) {
            for (auto line = ambientLines.rbegin(); line != ambientLines.rend(); ++line) {
                const auto other = line->speaker.get();
                if (line->formId == argSpeaker->GetFormID() || !other || other->IsDead()) {
                    continue;
                }
                const bool sameScene = argScene != 0 && line->scene == argScene;
                const bool closeCustom = argScene == 0 && line->scene == 0 && subtype == Subtype::kCustom &&
                    static_cast<Subtype>(line->subtype) == Subtype::kCustom &&
                    other->GetPosition().GetSquaredDistance(argSpeaker->GetPosition()) <= OVERHEARD_PAIR_DISTANCE * OVERHEARD_PAIR_DISTANCE;
                if (sameScene || closeCustom) {
                    partner = line->formId;
                    break;
                }
            }
        }
        if (talk) {
            ambientLines.push_back({RE::ActorHandle(argSpeaker), argSpeaker->GetFormID(), argSubtype, argScene, epoch, input, now});
            if (ambientLines.size() > MAX_AMBIENT_LINES) {
                ambientLines.erase(ambientLines.begin());
            }
        }
        if (!partner) {
            return std::nullopt;
        }
        // One overheard_conversation per scene, or per pair without one, in OVERHEARD_REPEAT.
        const auto low = std::min(*partner, argSpeaker->GetFormID()), high = std::max(*partner, argSpeaker->GetFormID());
        const auto key = argScene ? "s|" + std::to_string(argScene) : std::to_string(low) + "|" + std::to_string(high);
        if (!overheardUsed.contains(key)) {
            overheardUsed[key] = now;
            nlohmann::json details = {{"speaker_rids", {ReferenceResolver::toRid(*partner), ReferenceResolver::toRid(argSpeaker->GetFormID())}}};
            if (argScene) {
                details["scene_rid"] = ReferenceResolver::toRid(argScene);
            }
            noteEventComment("overheard_conversation", std::move(details));
        }
        return partner;
    }

    // Called from input and lifecycle edges before ordinary dialogue or capture can begin.
    void DialogueRequests::invalidateCompanionComment() {
        ++inputGeneration;
        if (const auto comment = pending.load()) {
            retire(comment, true);
        }
    }

    // Only reads the slot; a stale owner is still retired by its own checks, not here.
    bool DialogueRequests::companionCommentPending() {
        return pending.load() != nullptr;
    }

    // Samples only during the verified player update. Settling an encounter consumes it even
    // when no eligible follower remains or other work has priority.
    void DialogueRequests::pollCompanionComment(RE::PlayerCharacter& player, bool argTrackPostCombat) {
        const auto epoch = LoadEpoch::ready();
        const auto now = Clock::now();
        const auto input = inputGeneration.load();
        const auto connection = ServerSocket::get().connectionEpoch();
        const auto cell = player.GetParentCell();
        const auto* world = cell && cell->IsExteriorCell() ? player.GetWorldspace() : nullptr;
        if (encounter.epoch != epoch) {
            encounter = {};
            encounter.epoch = epoch;
            encounter.cell = cell;
            encounter.world = world;
            invalidateCompanionComment();
            return;
        }
        if (encounter.cell != cell) {
            // Keep earlier participants across adjacent cells, but retire a line pinned to the old scene. Walking on in
            // the same worldspace crosses a cell border every few seconds and is no change of scene.
            const bool walkedOn = world && world == encounter.world;
            encounter.cell = cell;
            encounter.world = world;
            if (walkedOn) {
                return;
            }
            encounter.quietSince.reset();
            invalidateCompanionComment();
            return;
        }

        const bool playerBusy = fighting(player);
        // With [Dialogue] CancelOnPlayerCombat, a comment already being heard is finished, not cut off.
        const auto finishing = [playerBusy](const Comment& argComment) {
            return playerBusy && argComment.started.load() && ServerHandshake::get().conversations().combat;
        };
        if (const auto comment = pending.load()) {
            const auto request = comment->validationRequested.load();
            if ((playerBusy && !comment->options.inCombat && !finishing(*comment)) || !current(comment)) {
                retire(comment, true);
            } else if (request != comment->validationPassed.load()) {
                // The speech worker asks this qualified update, not a generic SKSE task, to read live actors.
                if (PushToTalk::inputBlocked() || !actorsCurrent(*comment, player) ||
                    SpeakerManager::get().busyForCompanionComment() || narratorBlocks(*comment)) {
                    retire(comment, true);
                } else {
                    comment->validationPassed.store(request);
                }
            }
        }
        if (!argTrackPostCombat) {
            // Drop any half-observed encounter so it cannot hold the slot or settle later; the owned comment stays.
            encounter.tracking = false;
            encounter.companions.clear();
            encounter.quietSince.reset();
        }
        if (!epoch || !cell || now < encounter.nextSample) {
            return;
        }
        encounter.nextSample = now + SAMPLE_INTERVAL;
        if (const auto comment = pending.load(); comment && ((!finishing(*comment) && !actorsCurrent(*comment, player)) ||
            SpeakerManager::get().busyForCompanionComment() || narratorBlocks(*comment))) {
            retire(comment, true);
        }
        // Game event comments are serviced without push-to-talk, like idle lines; capture still has priority.
        bool captureBusy = PushToTalk::inputBlocked();
        if (!captureBusy) {
            auto& ptt = PushToTalk::get();
            std::lock_guard lock(ptt.mutex);
            captureBusy = ptt.queuedPress || ptt.pending || ptt.transcript || ptt.heldTake || ptt.activeTake;
        }
        pollEventComment(player, epoch, now, captureBusy);
        pollNpcGreeting(player, epoch, now, captureBusy);
        if (!argTrackPostCombat) {
            return;
        }
        if (encounter.suppressed) {
            if (!playerBusy) {
                encounter.suppressed = false;
            }
            return;
        }
        if (playerBusy && !encounter.tracking) {
            encounter.tracking = true;
            encounter.companions.clear();
        }
        if (!encounter.tracking) {
            return;
        }
        auto* process = RE::ProcessLists::GetSingleton();
        if (!process || process->highActorHandles.size() > MAX_ACTORS_SCANNED) {
            // An incomplete census cannot prove that everyone stopped fighting.
            encounter.suppressed = true;
            encounter.tracking = false;
            encounter.quietSince.reset();
            return;
        }
        bool busy = playerBusy;
        const auto playerTarget = player.GetActorRuntimeData().currentCombatTarget;
        const RE::ActorHandle playerHandle(&player);
        for (const auto& handle : process->highActorHandles) {
            const auto actor = handle.get();
            if (!actor || !nearbyCompanion(player, *actor) || !fighting(*actor)) {
                continue;
            }
            if (std::find(encounter.companions.begin(), encounter.companions.end(), handle) == encounter.companions.end()) {
                // Start from the player's enemy. Other enemies must be targeting the player or
                // one of the teammates already known to be fighting in this encounter.
                const auto targetHandle = actor->GetActorRuntimeData().currentCombatTarget;
                const auto target = targetHandle.get();
                const auto enemyTarget = target ? target->GetActorRuntimeData().currentCombatTarget : RE::ActorHandle{};
                if (!target || (targetHandle != playerTarget && enemyTarget != playerHandle &&
                    std::find(encounter.companions.begin(), encounter.companions.end(), enemyTarget) == encounter.companions.end())) {
                    continue;
                }
                if (encounter.companions.size() == MAX_COMPANIONS) {
                    encounter.suppressed = true;
                    encounter.tracking = false;
                    encounter.quietSince.reset();
                    return;
                }
                encounter.companions.push_back(handle);
            }
        }
        for (const auto& handle : encounter.companions) {
            const auto actor = handle.get();
            if (!actor) {
                encounter.suppressed = true;
                encounter.tracking = false;
                encounter.quietSince.reset();
                return;
            }
            if (fighting(*actor)) {
                busy = true;
            }
        }
        if (busy) {
            encounter.quietSince.reset();
            return;
        }
        if (!encounter.quietSince) {
            encounter.quietSince = now;
            return;
        }
        if (now - *encounter.quietSince < QUIET_TIME) {
            return;
        }

        encounter.tracking = false;
        encounter.quietSince.reset();
        auto companions = std::move(encounter.companions);
        // A notable kill in this fight gets its own remark in place of the ordinary one, which would otherwise take the
        // single automatic line just before it.
        const auto& handshake = ServerHandshake::get();
        if (handshake.eventComments() && handshake.eventCommentType(MIGHTY_KILL) &&
            std::any_of(heldEvents.begin(), heldEvents.end(),
                [epoch](const HeldEvent& held) { return held.epoch == epoch && held.event == MIGHTY_KILL; })) {
            spdlog::info("companion_comment_skipped reason=mighty_kill");
            return;
        }
        const auto session = LoadEpoch::sessionOf(epoch);
        auto& ptt = PushToTalk::get();
        {
            std::lock_guard lock(ptt.mutex);
            if (ptt.queuedPress || ptt.pending || ptt.transcript || ptt.heldTake || ptt.activeTake) {
                spdlog::info("companion_comment_skipped reason=push_to_talk");
                return;
            }
        }
        if (!session || pending.load() || PushToTalk::inputBlocked() || SpeakerManager::get().busyForCompanionComment() ||
            NarratorDialogue::hasPendingReply() || ServerSocket::get().clientId().empty()) {
            spdlog::info("companion_comment_skipped reason=busy");
            return;
        }

        RE::ActorHandle selected;
        RE::FormID selectedId = 0;
        std::optional<Agent> selectedAgent;
        float nearest = std::numeric_limits<float>::max();
        for (const auto& handle : companions) {
            const auto actor = handle.get();
            if (!actor || !nearbyCompanion(player, *actor) || !SpeakerEligibility::mayVolunteer(*actor)) {
                continue;
            }
            const auto id = actor->GetFormID();
            auto agent = AgentRegistry::get().find(ReferenceResolver::toRid(id));
            if (!agent || !agent->active || agent->state != Agent::State::MANAGED ||
                agent->characterId <= 0 || agent->sessionId != session->sessionId) {
                continue;
            }
            const auto distance = actor->GetPosition().GetSquaredDistance(player.GetPosition());
            if (distance < nearest || (distance == nearest && id < selectedId)) {
                nearest = distance;
                selected = handle;
                selectedId = id;
                selectedAgent = std::move(agent);
            }
        }
        if (!selectedAgent) {
            spdlog::info("companion_comment_skipped reason=no_speaker fought={}", companions.size());
            return;
        }

        const auto comment = std::make_shared<Comment>();
        comment->session = *session;
        comment->speaker = selected;
        comment->companions = std::move(companions);
        comment->rid = selectedAgent->rid;
        comment->character = selectedAgent->characterId;
        comment->chain = Uuid::random();
        comment->gamets = SaveState::currentGamets();
        comment->gametm = ContextEvents::currentGametm();
        comment->input = input;
        comment->connection = connection;
        comment->expires = now + START_TIMEOUT;
        if (dispatch(comment, "dialogue.companion_comment")) {
            spdlog::info("companion_comment_selected chain_id={} rid={} character_id={}", comment->chain, comment->rid, comment->character);
        }
    }

    // Chooses one speaker for the occurrence the narrator handed over and queues its single request. Every
    // refusal is logged and ends the occurrence; the companion comment keeps the slot while it holds it.
    bool DialogueRequests::requestNpcBored(const LoadSession& argSession, const std::string& argOccurrenceId) {
        const auto skip = [&argOccurrenceId](const char* reason) {
            spdlog::info("npc_bored_skipped chain_id={} reason={}", argOccurrenceId, reason);
            return false;
        };
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (!ActorCondition::onMainThread() || !player) {
            return skip("not_game_thread");
        }
        // The occurrence UUID is the chain on the wire; Uuid::random() writes 36 characters.
        if (argOccurrenceId.empty() || argOccurrenceId.size() > 64) {
            return skip("bad_occurrence");
        }
        if (argOccurrenceId == lastIdleOccurrence) {
            return skip("duplicate");
        }
        lastIdleOccurrence = argOccurrenceId;
        const auto epoch = LoadEpoch::ready();
        if (!epoch || argSession.localEpoch != epoch || !LoadEpoch::matches(argSession)) {
            return skip("session_changed");
        }

        // Same priority rules as a companion comment: any speech, capture, narrator reply or owned comment wins.
        auto& ptt = PushToTalk::get();
        {
            std::lock_guard lock(ptt.mutex);
            if (ptt.queuedPress || ptt.pending || ptt.transcript || ptt.heldTake || ptt.activeTake) {
                return skip("push_to_talk");
            }
        }
        if (pending.load() || encounter.tracking) {
            return skip("comment_owned");
        }
        if (fighting(*player) || PushToTalk::inputBlocked() || SpeakerManager::get().busyForCompanionComment() ||
            NarratorDialogue::hasPendingReply() || ServerSocket::get().clientId().empty()) {
            return skip("busy");
        }

        // The nearest eligible NPC that is not fighting; equal distances go to the lower form ID.
        auto* process = RE::ProcessLists::GetSingleton();
        if (!process || process->highActorHandles.size() > MAX_ACTORS_SCANNED) {
            return skip("actor_census");
        }
        std::optional<SpeechCandidate> selected;
        for (const auto& handle : process->highActorHandles) {
            const auto actor = handle.get();
            auto candidate = actor && !fighting(*actor) ? idleSpeaker(actor.get(), argSession) : std::nullopt;
            if (candidate && (!selected || candidate->distance < selected->distance ||
                (candidate->distance == selected->distance && candidate->formId < selected->formId))) {
                selected = std::move(candidate);
            }
        }
        if (!selected) {
            return skip("no_speaker");
        }

        const auto comment = std::make_shared<Comment>();
        comment->idle = true;
        comment->session = argSession;
        comment->speaker = selected->handle;
        comment->rid = ReferenceResolver::toRid(selected->formId);
        comment->character = selected->characterId;
        comment->registration = selected->registration;
        comment->chain = argOccurrenceId;
        comment->gamets = SaveState::currentGamets();
        comment->gametm = ContextEvents::currentGametm();
        comment->input = inputGeneration.load();
        comment->connection = ServerSocket::get().connectionEpoch();
        comment->expires = Clock::now() + START_TIMEOUT;
        if (!dispatch(comment, "dialogue.npc_bored")) {
            return skip("not_queued");
        }
        spdlog::info("npc_bored_selected chain_id={} rid={} character_id={}", comment->chain, comment->rid, comment->character);
        return true;
    }

    bool DialogueRequests::requestPluginTurn(const LoadSession& argSession, RE::Actor* argSpeaker, const std::string& argEvent,
        nlohmann::json argDetails, PluginTurnOptions argOptions) {
        return requestPluginLine(argSession, argSpeaker, argEvent, std::move(argDetails), {}, 0, {}, std::move(argOptions));
    }

    void DialogueRequests::skipPluginTurn(const LoadSession& argSession, RE::FormID argSpeakerId, const std::string& argEvent,
        const PluginTurnOptions& argOptions, const char* argReason) {
        // The character is the registered one, when the speaker has any; without it the server cannot be told.
        spdlog::info("plugin_turn_skipped event={} reason={}", argEvent, argReason);
        const auto agent = argSpeakerId ? AgentRegistry::get().find(ReferenceResolver::toRid(argSpeakerId)) : std::nullopt;
        PluginTurns::Requested requested;
        requested.event = argEvent;
        requested.characterId = agent ? agent->characterId : 0;
        requested.speakerId = argSpeakerId;
        requested.options = argOptions;
        PluginTurns::finish(argSession, Uuid::random(), &requested, 0, argReason, PluginTurns::Report::BEFORE_ASKING);
    }

    bool DialogueRequests::requestShortPluginTurn(const LoadSession& argSession, RE::Actor* argSpeaker, std::int64_t argCharacterId,
        const std::string& argTurnId, std::function<void(const ApiResponse&)> argAnswer) {
        return requestPluginLine(argSession, argSpeaker, {}, nlohmann::json::object(), argTurnId, argCharacterId, std::move(argAnswer), {});
    }

    const char* DialogueRequests::unpromptedFloorBusy(const LoadSession& argSession, bool argInCombat) {
        // A full plugin turn resets dialogue, including during gaps between scene lines.
        if (DirectorSceneRequest::hasConcurrentScene()) {
            return "director_scene";
        }
        // Same priority rules as a bored line: any speech, capture, narrator reply or owned comment wins.
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (!ActorCondition::onMainThread() || !player) {
            return "not_game_thread";
        }
        const auto epoch = LoadEpoch::ready();
        if (!epoch || argSession.localEpoch != epoch || !LoadEpoch::matches(argSession)) {
            return "session_changed";
        }
        auto& ptt = PushToTalk::get();
        {
            std::lock_guard lock(ptt.mutex);
            if (ptt.queuedPress || ptt.pending || ptt.transcript || ptt.heldTake || ptt.activeTake) {
                return "push_to_talk";
            }
        }
        // A fight's own post-combat comment is still being observed; a line asked with in_combat does not wait for it.
        if (pending.load() || (!argInCombat && encounter.tracking)) {
            return "comment_owned";
        }
        if ((!argInCombat && fighting(*player)) || PushToTalk::inputBlocked() || SpeakerManager::get().busyForCompanionComment() ||
            NarratorDialogue::hasPendingReply() || ServerSocket::get().clientId().empty()) {
            return "busy";
        }
        return nullptr;
    }

    bool DialogueRequests::requestFullPluginTurn(const LoadSession& argSession, RE::Actor* argSpeaker, PluginTurnLine argTurn) {
        // Same floor and speaker rules as a short turn; the request itself is the typed line's (sendTo).
        const auto skip = [&argTurn](const char* argReason) {
            spdlog::info("plugin_turn_waiting turn_id={} reason={}", argTurn.turnId, argReason);
            return false;
        };
        if (const auto* busy = unpromptedFloorBusy(argSession)) {
            // The turn is a typed line to this NPC (below), so the player's Rechat ends now, as a typed line ends it,
            // and the turn waits only for the line already playing. Before, a follow-up turn after an action waited
            // through every Rechat line of the same exchange and expired (server log 16625).
            if (std::string_view(busy) == "busy" && DialogueResults::hasPlayerRechat()) {
                DialogueResults::resetRechat(true, true);
                spdlog::info("plugin_turn_rechat_ended turn_id={}", argTurn.turnId);
            }
            return skip(busy);
        }
        const auto speaker = argSpeaker && !fighting(*argSpeaker) ? idleSpeaker(argSpeaker, argSession) : std::nullopt;
        if (!speaker) {
            return skip("no_speaker");
        }
        if (speaker->characterId != argTurn.characterId) {
            return skip("character_mismatch");
        }
        // The turn is a typed line to this NPC, so earlier automatic lines, barks and Rechat give way to it as to one.
        CombatBark::get().invalidate("plugin_turn");
        DialogueResults::resetRechat(true);
        if (!sendTo(argSpeaker, "plugin", argTurn.line, "standard", argSession, 0, std::nullopt, false, 0, {}, true,
                std::nullopt, std::nullopt, false, false, &argTurn)) {
            return skip("not_queued");
        }
        spdlog::info("plugin_turn_requested turn_id={} rid={} character_id={} length=full shown={} rechat={}", argTurn.turnId,
            ReferenceResolver::toRid(speaker->formId), speaker->characterId, argTurn.showLine, argTurn.rechat);
        return true;
    }

    bool DialogueRequests::requestPluginLine(const LoadSession& argSession, RE::Actor* argSpeaker, const std::string& argEvent,
        nlohmann::json argDetails, const std::string& argTurnId, std::int64_t argCharacterId, std::function<void(const ApiResponse&)> argAnswer,
        PluginTurnOptions argOptions) {
        // A turn the server pushed already has its id; a requested turn gets one here.
        const bool pushed = !argTurnId.empty();
        const bool inCombat = !pushed && argOptions.inCombat;
        const auto skip = [&](const char* reason) {
            if (pushed) {
                spdlog::info("plugin_turn_waiting turn_id={} reason={}", argTurnId, reason);
            } else {
                skipPluginTurn(argSession, argSpeaker ? argSpeaker->GetFormID() : 0, argEvent, argOptions, reason);
            }
            return false;
        };
        if (const auto* busy = unpromptedFloorBusy(argSession, inCombat)) {
            return skip(busy);
        }
        if (!pushed && !ServerHandshake::get().pluginTurnRequests()) {
            return skip("not_supported");
        }
        auto speaker = argSpeaker && (inCombat || !fighting(*argSpeaker)) ? idleSpeaker(argSpeaker, argSession) : std::nullopt;
        if (!speaker) {
            return skip("no_speaker");
        }
        if (argCharacterId != 0 && speaker->characterId != argCharacterId) {
            return skip("character_mismatch");
        }

        const auto comment = std::make_shared<Comment>();
        // An idle comment: the speaker must still pass the idle speaker rules, as the same character, when it plays.
        comment->idle = true;
        comment->session = argSession;
        comment->speaker = speaker->handle;
        comment->rid = ReferenceResolver::toRid(speaker->formId);
        comment->character = speaker->characterId;
        comment->registration = speaker->registration;
        comment->chain = Uuid::random();
        comment->event = argEvent;
        comment->details = std::move(argDetails);
        // A requested turn's id is its chain too, as the server answers its line under chain_id = turn_id.
        comment->turn = pushed ? argTurnId : comment->chain;
        comment->answer = std::move(argAnswer);
        comment->requested = !pushed;
        comment->speakerId = speaker->formId;
        if (!pushed) {
            comment->options = argOptions;
        }
        comment->gamets = SaveState::currentGamets();
        comment->gametm = ContextEvents::currentGametm();
        comment->input = inputGeneration.load();
        comment->connection = ServerSocket::get().connectionEpoch();
        comment->expires = Clock::now() + START_TIMEOUT;
        if (!dispatch(comment, pushed ? "dialogue.plugin_turn" : "dialogue.plugin_turn_request")) {
            return skip("not_queued");
        }
        spdlog::info("plugin_line_requested event={} turn_id={} chain_id={} rid={} character_id={} in_combat={}", argEvent, comment->turn,
            comment->chain, comment->rid, comment->character, inCombat);
        return true;
    }

    // Game thread: the quest comment takes the shared slot like any automatic comment, with the speaker left to the
    // server. The candidates are checked and fixed here, so a reply can only ever name one of them.
    bool DialogueRequests::reserveQuestComment(const LoadSession& argSession, const std::string& argChain, std::int64_t argGamets,
        std::int64_t argGametm, const std::vector<QuestCommentCandidate>& argCandidates,
        bool (*argNarratorBlocks)(const std::string& argChain), const std::string& argConversation) {
        const auto skip = [&argChain](const char* reason) {
            spdlog::info("quest_comment_reserve_skipped chain_id={} reason={}", argChain, reason);
            return false;
        };
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (!ActorCondition::onMainThread() || !player) {
            return skip("not_game_thread");
        }
        if (!argNarratorBlocks) {
            return skip("no_narrator_predicate");
        }
        if (argChain.empty() || argChain.size() > 64) {
            return skip("bad_chain");
        }
        if (argCandidates.empty() || argCandidates.size() > MAX_QUEST_COMMENT_CANDIDATES) {
            return skip("bad_candidates");
        }
        const auto epoch = LoadEpoch::ready();
        if (!epoch || argSession.localEpoch != epoch || !LoadEpoch::matches(argSession)) {
            return skip("session_changed");
        }

        // Same priority rules as an idle comment, except the quest request's own narrator reply, which is still to come.
        auto& ptt = PushToTalk::get();
        {
            std::lock_guard lock(ptt.mutex);
            if (ptt.queuedPress || ptt.pending || ptt.transcript || ptt.heldTake || ptt.activeTake) {
                return skip("push_to_talk");
            }
        }
        if (pending.load() || encounter.tracking) {
            return skip("comment_owned");
        }
        if (fighting(*player) || PushToTalk::inputBlocked() || SpeakerManager::get().busyForCompanionComment() ||
            ServerSocket::get().clientId().empty() || argNarratorBlocks(argChain)) {
            return skip("busy");
        }

        // Every offered NPC must be a distinct idle speaker with the offered character now, or nothing is reserved.
        std::vector<QuestSpeaker> roster;
        roster.reserve(argCandidates.size());
        for (const auto& candidate : argCandidates) {
            const auto formId = ReferenceResolver::parseRid(candidate.rid);
            auto* actor = formId ? ReferenceResolver::findActor(*formId) : nullptr;
            const auto speaker = actor && ReferenceResolver::toRid(actor->GetFormID()) == candidate.rid ?
                idleSpeaker(actor, argSession) : std::nullopt;
            if (!speaker || fighting(*actor) || candidate.characterId <= 0 || speaker->characterId != candidate.characterId) {
                return skip("candidate_not_eligible");
            }
            if (std::any_of(roster.begin(), roster.end(), [&candidate](const QuestSpeaker& member) {
                    return member.rid == candidate.rid || member.character == candidate.characterId;
                })) {
                return skip("duplicate_candidate");
            }
            roster.push_back({speaker->handle, candidate.rid, candidate.characterId, speaker->registration});
        }

        const auto comment = std::make_shared<Comment>();
        comment->quest = true;
        comment->session = argSession;
        comment->roster = std::move(roster);
        comment->narratorPending = argNarratorBlocks;
        comment->chain = argChain;
        comment->conversation = argConversation;
        comment->gamets = argGamets;
        comment->gametm = argGametm;
        comment->input = inputGeneration.load();
        comment->connection = ServerSocket::get().connectionEpoch();
        comment->expires = Clock::now() + QUEST_START_TIMEOUT;
        std::shared_ptr<Comment> empty;
        if (!pending.compare_exchange_strong(empty, comment)) {
            return skip("comment_owned");
        }
        lastQuest.store(comment);
        spdlog::info("quest_comment_reserved chain_id={} candidates={}", comment->chain, comment->roster.size());
        return true;
    }

    // The server's choice from the request's answer. A queue result may have bound the same pair first; that is
    // confirmed while its line is current or after it was delivered, never after it was retired, skipped or
    // interrupted. Any other pair, a release or a newer turn, load or connection refuses.
    bool DialogueRequests::selectQuestComment(const LoadSession& argSession, const std::string& argChain, const std::string& argRid,
        std::int64_t argCharacterId) {
        const auto comment = lastQuest.load();
        if (!comment || comment->chain != argChain || comment->session.sessionId != argSession.sessionId ||
            comment->session.localEpoch != argSession.localEpoch || !LoadEpoch::matches(comment->session) ||
            inputGeneration.load() != comment->input || ServerSocket::get().connectionEpoch() != comment->connection) {
            return false;
        }
        if (comment->claimed.load()) {
            const auto chosen = questSpeaker(*comment);
            return chosen && chosen->rid == argRid && chosen->character == argCharacterId &&
                (current(comment) || comment->delivered.load());
        }
        if (!current(comment) || !selectQuestSpeaker(*comment, argRid, argCharacterId)) {
            spdlog::info("quest_comment_select_refused chain_id={} rid={} character_id={}", argChain, argRid, argCharacterId);
            return false;
        }
        spdlog::info("quest_comment_selected chain_id={} rid={} character_id={}", argChain, argRid, argCharacterId);
        return true;
    }

    // Releasing marks the reservation first, so a result binding at the same moment either chose its NPC before
    // (nothing is released) or finds the reservation gone. A stale exact owner is cleared but reports false, as does
    // a removal that lost the slot or saw the input, load or connection change.
    bool DialogueRequests::releaseQuestComment(const LoadSession& argSession, const std::string& argChain) {
        const auto comment = pending.load();
        if (!comment || !comment->quest || comment->chain != argChain || comment->session.sessionId != argSession.sessionId ||
            comment->session.localEpoch != argSession.localEpoch) {
            return false;
        }
        const bool live = current(comment);
        auto expected = QUEST_UNSELECTED;
        if (!comment->selected.compare_exchange_strong(expected, QUEST_RELEASED)) {
            return false;
        }
        const bool removed = retire(comment, false);
        const bool released = live && removed && inputGeneration.load() == comment->input &&
            LoadEpoch::matches(comment->session) && ServerSocket::get().connectionEpoch() == comment->connection;
        spdlog::info("quest_comment_released chain_id={} current={}", argChain, released);
        return released;
    }

    // Matches one result against the pinned encounter before ordinary dialogue can see it. A quest result may name
    // any reserved NPC; the first exact pair from the request's answer or this result becomes the only speaker.
    bool DialogueRequests::bindCompanionComment(SpeechLine& line, const nlohmann::json& result, const std::string& argConversation) {
        const auto comment = pending.load();
        const auto character = result.find("speaker_character_id");
        if (!comment || !current(comment) || line.chainId != comment->chain || comment->conversation != argConversation ||
            character == result.end() ||
            !character->is_number_integer()) {
            return false;
        }
        const auto rid = ReferenceResolver::toRid(line.speakerId);
        const bool rostered = !comment->roster.empty();
        const auto chosen = rostered ? selectQuestSpeaker(*comment, rid, character->get<std::int64_t>()) : nullptr;
        if ((rostered ? !chosen : rid != comment->rid || *character != comment->character) ||
            comment->claimed.exchange(true)) {
            return false;
        }
        // Comments use their encounter witness rather than a book-reading chain.
        line.readingPassage = false;
        line.hideSubtitle = !argConversation.empty() && line.listenerId != SpeechLine::PLAYER_ID;
        line.commentSpeaker = chosen ? chosen->handle : comment->speaker;
        line.commentCurrent = [comment]() { return current(comment); };
        line.commentActorsCurrent = [comment]() {
            // Only the existing speech worker waits; the player update never blocks for speech.
            const auto ticket = ++comment->validationRequested;
            const auto deadline = Clock::now() + std::chrono::milliseconds(350);
            while (current(comment) && Clock::now() < deadline) {
                if (comment->validationPassed.load() == ticket) {
                    return true;
                }
                std::this_thread::sleep_for(std::chrono::milliseconds(5));
            }
            return false;
        };
        line.commentStarted = [comment]() { comment->started = true; };
        const auto report = std::move(line.onEnded);
        line.onEnded = [comment, report](SpeechOutcome outcome) {
            if (comment->settled.exchange(true)) {
                return;
            }
            if (outcome == SpeechOutcome::SPOKEN || outcome == SpeechOutcome::OUTPUT_COMPLETED ||
                outcome == SpeechOutcome::TEXT_COMPLETED) {
                comment->delivered.store(true);
            }
            comment->lineOutcome.store(static_cast<int>(outcome));
            retire(comment, false);
            if (report) {
                report(outcome);
            }
        };
        return true;
    }
}
