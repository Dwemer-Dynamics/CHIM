// Dialogue results. See DialogueResults.h. Field names follow CHIM's dialogue.result
// (api/v1/dialogue/request.php), as summarised in the project notes on the dialogue flow.

#include "features/dialogue/DialogueResults.h"
#include "features/dialogue/ConversationRegistry.h"
#include "features/dialogue/BardPerformance.h"
#include "skyrim/GameTask.h"
#include "features/dialogue/DirectorScenePlayback.h"
#include "features/dialogue/DirectorSceneRequest.h"
#include "features/speech/ResolvedGesture.h"
#include "features/vision/NpcPerception.h"

#include "core/AgentRegistry.h"
#include "core/Config.h"
#include "core/LoadEpoch.h"
#include "core/Log.h"
#include "core/Text.h"
#include "core/Uuid.h"
#include "features/connection/ServerHandshake.h"
#include "features/context/ContextEvents.h"
#include "features/context/DrunkActors.h"
#include "features/dialogue/CombatBark.h"
#include "features/dialogue/DialogueActions.h"
#include "features/dialogue/ConsumeItem.h"
#include "features/dialogue/EndConversation.h"
#include "features/dialogue/EquipGear.h"
#include "features/dialogue/GiveItemTo.h"
#include "features/dialogue/PickUpItem.h"
#include "features/dialogue/ArrestPlayer.h"
#include "features/dialogue/PayBounty.h"
#include "features/dialogue/DialogueRequests.h"
#include "features/dialogue/PlayerLineDelivery.h"
#include "features/dialogue/SceneObservation.h"
#include "features/interact/InteractCompositions.h"
#include "features/narrator/NarratorCheckpoint.h"
#include "features/narrator/NarratorDialogue.h"
#include "features/npcs/ObjectNpcs.h"
#include "features/dialogue/ActionReceipts.h"
#include "features/dialogue/Toast.h"
#include "features/orders/CompanionOrders.h"
#include "features/quests/VanillaQuestDialogue.h"
#include "features/references/ReferenceResolver.h"
#include "features/saves/SaveState.h"
#include "features/trading/ConfirmedTrading.h"
#include "features/trading/RoomRental.h"
#include "features/orders/MakeFollower.h"
#include "features/plugins/PluginTurns.h"
#include "features/trading/HireCarriage.h"
#include "skyrim/ActorCondition.h"
#include "skyrim/SpeakerEligibility.h"
#include "ui/ChatView.h"


#include <algorithm>
#include <array>
#include <atomic>
#include <cctype>
#include <chrono>
#include <cmath>
#include <condition_variable>
#include <cstdint>
#include <deque>
#include <format>
#include <limits>
#include <map>
#include <mutex>
#include <unordered_map>

namespace chim {
    namespace {
        // The longest item name an item_missing notice shows. The server sends at most this many bytes.
        constexpr std::size_t MAX_FEEDBACK_ITEM_BYTES = 40;

        // Actions anchored to a closing reply each ignore completions from other lines.
        void noteSharedReplyPlayback(std::int64_t argMessageId, const std::string& argRequestId, const std::string& argChainId,
            const std::string& argSessionId, std::uint64_t argOriginEpoch, RE::FormID argSpeakerId, bool argSpoken) {
            PayBounty::get().noteReplyPlayback(argMessageId, argRequestId, argChainId, argSessionId, argOriginEpoch, argSpeakerId, argSpoken);
            ArrestPlayer::get().noteReplyPlayback(argMessageId, argRequestId, argChainId, argSessionId, argOriginEpoch, argSpeakerId, argSpoken);
            HireCarriage::get().noteReplyPlayback(argMessageId, argRequestId, argChainId, argSessionId, argOriginEpoch, argSpeakerId, argSpoken);
            MakeFollower::get().noteReplyPlayback(argMessageId, argRequestId, argChainId, argSessionId, argOriginEpoch, argSpeakerId, argSpoken);
        }

        // Same binding for a reply accepted or refused before playback.
        void noteSharedReplyQueued(const std::string& argChainId, const std::string& argRequestId, const std::string& argSessionId,
            std::uint64_t argOriginEpoch, RE::FormID argSpeakerId, std::int64_t argMessageId, bool argAccepted) {
            PayBounty::get().noteReplyQueued(argChainId, argRequestId, argSessionId, argOriginEpoch, argSpeakerId, argMessageId, argAccepted);
            ArrestPlayer::get().noteReplyQueued(argChainId, argRequestId, argSessionId, argOriginEpoch, argSpeakerId, argMessageId, argAccepted);
            HireCarriage::get().noteReplyQueued(argChainId, argRequestId, argSessionId, argOriginEpoch, argSpeakerId, argMessageId, argAccepted);
            MakeFollower::get().noteReplyQueued(argChainId, argRequestId, argSessionId, argOriginEpoch, argSpeakerId, argMessageId, argAccepted);
            // An Ask-first action is asked only after this reply was accepted for playback, as a two-step sale is.
            DialogueActions::get().noteReplyQueued(argChainId, argRequestId, argSessionId, argAccepted);
        }

        // A string field, or an empty string when it is missing or not text.
        std::string text(const nlohmann::json& argObject, const char* argKey) {
            if (!argObject.is_object()) {
                return {};
            }
            const auto found = argObject.find(argKey);
            return found != argObject.end() && found->is_string() ? found->get<std::string>() : std::string();
        }

        // True for a short plain item name: letters, digits, spaces, apostrophes, hyphens and periods only.
        bool plainItemName(std::string_view argName) {
            if (argName.empty() || argName.size() > MAX_FEEDBACK_ITEM_BYTES || argName.front() == ' ' || argName.back() == ' ') {
                return false;
            }
            return std::ranges::all_of(argName, [](char argChar) {
                const auto byte = static_cast<unsigned char>(argChar);
                return byte >= 0x80 || std::isalnum(byte) || argChar == ' ' || argChar == '\'' || argChar == '-' || argChar == '.';
            });
        }

        // A delivered closing line can carry a fixed failure code. Never display model text here, except the
        // item_missing name, which the server and this check both limit to a short plain item name.
        void showActionFeedback(std::string_view argCode, std::string argItem, RE::FormID argSpeakerId, std::uint64_t argEpoch,
            const std::string& argSessionId) {
            const char* notice = nullptr;
            if (argCode == "unclear") {
                notice = "CHIM: Please be more specific about the action.";
            } else if (argCode == "unavailable") {
                notice = "CHIM: Could not process that action. Try again.";
            } else if (argCode != "item_missing" || !plainItemName(argItem)) {
                return;
            }
            if (const auto* tasks = SKSE::GetTaskInterface()) {
                GameTask::add(tasks, [argEpoch, argSessionId, notice, item = std::move(argItem), argSpeakerId]() {
                    if (!LoadEpoch::matches(argEpoch, argSessionId)) {
                        return;
                    }
                    if (notice) {
                        RE::SendHUDMessage::ShowHUDMessage(notice, nullptr, false);
                        return;
                    }
                    // The consume the reply named found no such item on the NPC: "[CHIM] Janich Brunten has no Wine."
                    auto* speaker = RE::TESForm::LookupByID<RE::Actor>(argSpeakerId);
                    const std::string speakerName = speaker ? Text::from(speaker->GetDisplayFullName()) : std::string();
                    if (speakerName.empty()) {
                        return;
                    }
                    const std::string missing = "[CHIM] " + speakerName + " has no " + item + ".";
                    RE::SendHUDMessage::ShowHUDMessage(missing.c_str(), nullptr, false);
                });
            }
        }

        // Ids already stored on the turn. Missing or unsafe text is a dash, never the raw field.
        std::string turnIds(std::string_view argRequestId, std::string_view argChainId, std::string_view argSessionId) {
            return std::format("request_id={} chain_id={} session_id={}", Log::shown(argRequestId), Log::shown(argChainId), Log::shown(argSessionId));
        }

        // A rid ("0001A694") as a FormID; 0 when it is missing or not hexadecimal.
        RE::FormID formId(const std::string& argRid) {
            try {
                return argRid.empty() ? 0 : static_cast<RE::FormID>(std::stoul(argRid, nullptr, 16));
            } catch (const std::exception&) {
                return 0;
            }
        }

        // True when argResult is a Rechat follow-up. Its own first segment is not the sale's reply.
        bool rechatFollowUp(const nlohmann::json& argResult) {
            const auto rechat = argResult.find("rechat");
            if (rechat == argResult.end() || !rechat->is_object()) {
                return false;
            }
            const auto ordinal = rechat->find("ordinal");
            return ordinal != rechat->end() && ordinal->is_number_integer() && ordinal->get<std::int64_t>() > 0;
        }

        // Allows only the opening segment. The server can leave the total unknown while streaming.
        bool firstGestureSegment(const nlohmann::json& argResult) {
            const auto segment = argResult.find("segment");
            if (segment == argResult.end()) {
                return true;
            }
            if (!segment->is_object()) {
                return false;
            }
            const auto index = segment->find("index");
            const auto count = segment->find("count");
            return index != segment->end() && count != segment->end() && index->is_number_integer() &&
                index->get<std::int64_t>() == 0 &&
                (count->is_null() || (count->is_number_integer() && count->get<std::int64_t>() > 0));
        }

        // Ordinary NPC speech only. Narration, the player, books, barks, comments, journals, multipart
        // replies, Rechat, grouped playback and a line that carries an action are left without a gesture.
        bool ordinaryNpcReply(const SpeechLine& argLine, const nlohmann::json& argResult) {
            if (text(argResult, "kind") != "npc_reply" || argLine.originEpoch == 0 || argLine.narrator) {
                return false;
            }
            if (argLine.speakerId == 0 || argLine.speakerId == SpeechLine::PLAYER_ID || argLine.speakerId == SpeechLine::NARRATOR_ID) {
                return false;
            }
            if (argLine.readingPassage || argLine.journalCurrent || argLine.journalActorsCurrent || argLine.onPresentation) {
                return false;
            }
            if (argLine.commentCurrent || argLine.commentActorsCurrent || argLine.commentStarted) {
                return false;
            }
            if (argLine.rechatChild || argLine.checkRechatOutput || argLine.rechatActorsCurrent || argLine.onRechatStarted ||
                argLine.rechatGrouped || argLine.rechatBetweenParts || argLine.groupTurnBound || argLine.groupActorId != 0) {
                return false;
            }
            if (argResult.contains("rechat") || argResult.contains("presentation_parts") || argResult.contains("companion_order") ||
                argResult.contains("trade_offer") || argResult.contains("action")) {
                return false;
            }
            const auto journal = argResult.find("journal_grounded");
            if (journal != argResult.end() && (!journal->is_boolean() || journal->get<bool>())) {
                return false;
            }
            return firstGestureSegment(argResult);
        }

        // Copies a valid gesture onto the line. A missing field changes nothing. A bad field is logged
        // and left off, and the line is still spoken.
        void attachResolvedGesture(SpeechLine& argLine, const nlohmann::json& argResult) {
            if (!ordinaryNpcReply(argLine, argResult)) {
                return;
            }
            const auto found = argResult.find("resolved_gesture");
            if (found == argResult.end()) {
                return;
            }
            const auto decision = ResolvedGesture::accept(*found);
            if (decision.state != ResolvedGesture::DecisionState::ACCEPTED) {
                spdlog::info("resolved_gesture_refused message_id={} reason={}", argLine.messageId, decision.reason ? decision.reason : "invalid");
                return;
            }
            argLine.gesture = decision.gesture;
            spdlog::info("resolved_gesture_accepted message_id={} cue={} variant={} plugin={} local_id={:08X}", argLine.messageId, argLine.gesture->cue,
                argLine.gesture->variant, argLine.gesture->plugin, argLine.gesture->localFormId);
        }

        // True for the NPC reply segment a direct sale is allowed to ride on.
        bool firstTradeSegment(const nlohmann::json& argResult) {
            if (text(argResult, "kind") != "npc_reply") {
                return false;
            }
            const auto segment = argResult.find("segment");
            if (segment == argResult.end() || !segment->is_object()) {
                return false;
            }
            const auto index = segment->find("index");
            return index != segment->end() && index->is_number_integer() && index->get<std::int64_t>() == 0;
        }

        // Remembers whether the sale's reply was accepted for playback. No speech line is built for this.
        void noteBoundSalePlayback(const nlohmann::json& argResult, const std::string& argChainId, const std::string& argRequestId,
            const std::string& argSessionId, RE::FormID argSpeakerId, bool argRechatChild, bool argAccepted) {
            if (argRechatChild || rechatFollowUp(argResult) || !firstTradeSegment(argResult)) {
                return;
            }
            const auto characterId = argResult.find("speaker_character_id");
            if (characterId == argResult.end() || !characterId->is_number_integer()) {
                return;
            }
            const auto speakerCharacterId = characterId->get<std::int64_t>();
            ConfirmedTrading::get().noteReplyPlayback(argChainId, argRequestId, argSessionId, argSpeakerId, speakerCharacterId, argAccepted);
            // The same first segment gates a room. A sale still uses only the call above.
            RoomRental::get().noteReplyPlayback(argChainId, argRequestId, argSessionId, argSpeakerId, speakerCharacterId, argAccepted);
        }

        // One part of result.presentation_parts. The wire shape of each part is exactly
        // {"index": n, "role": "narration"|"npc", "text": "...", "subtitle"?: "...", "audio_file"?: "..."}:
        // index counts from 0 in order, text is not empty, and subtitle and audio_file are optional strings.
        // Any other field is refused, so a part never names its own speaker, listener, action, chain,
        // session or microphone; those come from the reply itself.
        struct PresentationPart {
            bool        narration = false;
            std::string text;
            std::string subtitle;
            std::string audioFile;
        };

        // What result.presentation_parts held: nothing (ABSENT), a usable list (VALID), or a list that
        // must be refused as a whole (INVALID, with the reason logged and nothing spoken).
        struct PresentationParts {
            enum class State { ABSENT, VALID, INVALID };
            State                         state = State::ABSENT;
            std::vector<PresentationPart> parts;
            const char*                   reason = nullptr;
            bool                          hasNpc = false;
        };

        // Reads result.presentation_parts strictly. One bad part refuses the whole list, so a reply
        // is never spoken partly or with a field the plugin does not understand.
        PresentationParts parsePresentationParts(const nlohmann::json& argResult) {
            PresentationParts parsed;
            const auto found = argResult.is_object() ? argResult.find("presentation_parts") : argResult.end();
            if (!argResult.is_object() || found == argResult.end()) {
                return parsed;
            }
            parsed.state = PresentationParts::State::INVALID;
            if (!found->is_array()) {
                parsed.reason = "not_array";
                return parsed;
            }
            if (found->empty() || found->size() > SpeakerManager::MAX_GROUP_PARTS) {
                parsed.reason = "part_count";
                return parsed;
            }
            std::vector<PresentationPart> parts;
            std::size_t position = 0;
            for (const auto& entry : *found) {
                if (!entry.is_object()) {
                    parsed.reason = "part_not_object";
                    return parsed;
                }
                for (const auto& field : entry.items()) {
                    const auto& key = field.key();
                    if (key != "index" && key != "role" && key != "text" && key != "subtitle" && key != "audio_file") {
                        parsed.reason = "unknown_field";
                        return parsed;
                    }
                }
                const auto index = entry.find("index");
                if (index == entry.end() || !index->is_number_integer() || *index < 0 || index->get<std::uint64_t>() != position) {
                    parsed.reason = "index";
                    return parsed;
                }
                const auto role = entry.find("role");
                if (role == entry.end() || !role->is_string() || (*role != "narration" && *role != "npc")) {
                    parsed.reason = "role";
                    return parsed;
                }
                const auto words = entry.find("text");
                if (words == entry.end() || !words->is_string() || words->get_ref<const std::string&>().empty()) {
                    parsed.reason = "text";
                    return parsed;
                }
                const auto subtitle = entry.find("subtitle");
                const auto audio = entry.find("audio_file");
                if ((subtitle != entry.end() && !subtitle->is_string()) || (audio != entry.end() && !audio->is_string())) {
                    parsed.reason = "optional_field";
                    return parsed;
                }
                PresentationPart part;
                part.narration = *role == "narration";
                part.text = words->get<std::string>();
                part.subtitle = subtitle != entry.end() ? subtitle->get<std::string>() : std::string();
                part.audioFile = audio != entry.end() ? audio->get<std::string>() : std::string();
                parsed.hasNpc = parsed.hasNpc || !part.narration;
                parts.push_back(std::move(part));
                ++position;
            }
            parsed.state = PresentationParts::State::VALID;
            parsed.parts = std::move(parts);
            return parsed;
        }

        // Why a reply carrying presentation_parts keeps the single-line path, or nullptr when its parts
        // may be grouped. Book and player lines keep their own tracking. Rechat does too,
        // unless argAllowRechat says this exchange negotiated v2 and may play the parts as one segment.
        const char* presentationLegacyReason(const nlohmann::json& argPayload, const nlohmann::json& argResult, bool argAllowRechat) {
            if (argResult.contains("rechat") && !argAllowRechat) {
                return "rechat";
            }
            if (argResult.value("journal_grounded", nlohmann::json()) == true) {
                return "journal_grounded";
            }
            if (argResult.value("requires_audio", nlohmann::json(false)) == true) {
                return "reading_passage";
            }
            if (argResult.contains("player_presentation")) {
                return "player_presentation";
            }
            return nullptr;
        }

        // Turns valid parts into one SpeechGroup. Every part takes the reply's own identity from
        // argCanonical (request, chain, message, listener); a narration part is spoken by the centered
        // narrator voice (NARRATOR_ID, never the private narrator), an npc part by the reply's speaker.
        SpeechGroup buildPresentationGroup(const std::vector<PresentationPart>& argParts, const SpeechLine& argCanonical) {
            SpeechGroup group;
            group.parts.reserve(argParts.size());
            for (std::size_t index = 0; index < argParts.size(); ++index) {
                const auto& part = argParts[index];
                SpeechLine line;
                line.speakerId = part.narration ? SpeechLine::NARRATOR_ID : argCanonical.speakerId;
                line.listenerId = argCanonical.listenerId;
                line.text = part.text;
                line.subtitle = part.subtitle;
                line.audioPath = part.audioFile;
                line.expression = part.narration ? std::string() : argCanonical.expression;
                line.expressionStrength = argCanonical.expressionStrength;
                line.clearExpression = argCanonical.clearExpression;
                line.emotion = part.narration ? std::string() : argCanonical.emotion;
                line.emotionIntensity = argCanonical.emotionIntensity;
                line.requestId = argCanonical.requestId;
                line.chainId = argCanonical.chainId;
                line.messageId = argCanonical.messageId;
                line.utteranceId = "message-" + std::to_string(argCanonical.messageId) + "-part-" + std::to_string(index);
                line.groupActorId = argCanonical.speakerId;
                group.parts.push_back(std::move(line));
            }
            return group;
        }

        // The single receipt of a group: spoken only when every part proved its audio or text.
        // Anything less is skipped, never interrupted, because the server counts interrupted as heard.
        SpeechOutcome groupReceiptOutcome(SpeechGroupOutcome argOutcome) {
            return argOutcome == SpeechGroupOutcome::OUTPUT_COMPLETED || argOutcome == SpeechGroupOutcome::TEXT_COMPLETED
                ? SpeechOutcome::SPOKEN : SpeechOutcome::SKIPPED;
        }

        // One name per part proof, in order. Empty when the group reported no parts.
        nlohmann::json presentationPartNames(const std::vector<SpeechOutputProof>& argProofs) {
            auto names = nlohmann::json::array();
            for (const auto proof : argProofs) {
                const char* name = "none";
                if (proof == SpeechOutputProof::AUDIO_COMPLETED) {
                    name = "audio_completed";
                } else if (proof == SpeechOutputProof::SUBTITLE_COMPLETED) {
                    name = "subtitle_completed";
                }
                names.push_back(name);
            }
            return names;
        }

        // True only for the strict boolean the server echoes on a v2 multipart result.
        bool narrationReceiptEcho(const nlohmann::json& argResult) {
            const auto found = argResult.find("inline_narration_part_receipts");
            return found != argResult.end() && found->is_boolean() && found->get<bool>();
        }

        using RechatClock = std::chrono::steady_clock;
        constexpr auto RECHAT_WAIT = std::chrono::milliseconds(550);
        constexpr auto RECHAT_SAMPLE = std::chrono::milliseconds(150);
        constexpr auto RECHAT_PLAYBACK_FRESH = std::chrono::milliseconds(300);
        constexpr std::size_t MAX_RECHAT_AUDIENCE = 8;

        struct RechatActor {
            RE::FormID formId;
            RE::ActorHandle handle;
            std::int64_t characterId;
            std::string registration;
            // An object NPC (ObjectNpcs): handle stays empty, formId is its reference and base its base form, so an
            // unload, move or container change of it ends the exchange (DialogueResults::onObjectChanged).
            bool object = false;
            RE::FormID base = 0;
        };

        struct RechatQualifiedHearer {
            std::string rid;
            std::int64_t characterId = 0;
        };

        struct RechatLine {
            enum class Phase { Starting, Playing, Failed };
            LoadSession session;
            std::int64_t rootGamets = 0;
            std::int64_t rootGametm = 0;
            std::string chain;
            std::string request;
            std::string speaker;
            std::string priorSpeaker;
            unsigned ordinal = 0;
            Phase phase = Phase::Starting;
            const char* failure = "exchange_closed";
            RechatClock::time_point sampled{};
            std::vector<std::string> hearers;
            // Hearers who passed the latest sample, with the character ids captured then. The terminal
            // receipt uses this after the exchange is gone, until the same load is replaced.
            std::vector<RechatQualifiedHearer> qualifiedHearers;
            nlohmann::json receipt;
            // The result echoed inline_narration_part_receipts, so its terminal receipt carries the vector.
            // Qualified hearers are kept only for that echo group, not for a legacy single line.
            bool narrationReceipts = false;
            // One complete reply that is only narration. It can settle history and must not select a next speaker.
            bool directionOnlyReply = false;
            // Set while a later part of this segment is downloading. Nothing is playing, so a stale sample
            // does not expire the line. Cleared once the next part is about to play.
            bool betweenParts = false;
            // The next sample runs even when the previous one is still inside the 150 ms throttle.
            bool forceSample = false;
            // Set once the start receipt was sent to the server.
            bool reported = false;
            // Dynamic turns alone may hand off their last clip. Only the mixer clock decides how much is left.
            std::shared_ptr<std::atomic<int>> remainingMs;
            std::shared_ptr<std::atomic_bool> interrupted;
            bool handedOff = false;
            bool emergency = false;
            int earlyMs = 0;
            // Set once a grouped segment's actor check has admitted the line. Its one receipt is terminal.
            bool admitted = false;
            // True only for the known last line of a reply split into several; the exchange ends only after it.
            // A streamed reply's lines arrive before the count is known, so they start as not last.
            bool lastSegment = false;
            // The line's place in its reply, and the reply's line count once known (0 before).
            std::optional<std::uint64_t> segmentIndex;
            std::uint64_t segmentCount = 0;
            // Set when the server chooses the next speaker only after the whole reply was played (result.rechat.completion).
            // The speaker then records here how the line's output ended.
            bool completion = false;
            // Every tracked line carries it; only a completion line's attestation, or the narrator's proof of a
            // conventional turn (see noteTurnOutput), reads it.
            std::shared_ptr<std::atomic<SpeechOutputProof>> output;
        };

        // The pending follow-up while it is offered to, or parked for, a private random narrator line: the exact
        // parent line, its chosen responder and the narrator's turn number. While offering is set the narrator is
        // being asked outside rechatMutex and no other poll may take the follow-up; afterwards only that line's
        // settlement, or the deadline, releases it.
        struct NarratorHold {
            std::shared_ptr<RechatLine> parent;
            std::string responder;
            std::uint64_t sequence = 0;
            RechatClock::time_point deadline{};
            bool offering = true;
        };

    }

    struct ConversationRegistry::Exchange {
        LoadSession session;
        std::string chain;
        std::string conversationId;
        std::map<std::string, RechatActor> audience;
        std::optional<float> closeRange;
        std::string responder;
        std::string priorSpeaker;
        unsigned ordinal = 0;
        // A reply may borrow the spare voice. Its exchange keeps the same home channel throughout.
        std::size_t channel = 0;
        RechatClock::time_point expires = RechatClock::now() + std::chrono::seconds(90);
        std::size_t turnChannel = 0;
        bool menuPaused = false;
        std::shared_ptr<std::atomic_bool> active = std::make_shared<std::atomic_bool>(true);
        // Follow-ups allowed after the first reply; 0 means no limit.
        unsigned maxTurns = 2;
        std::int64_t gamets = 0;
        std::int64_t gametm = 0;
        // Where the root line was spoken: the interior cell, or the worldspace outside (see onPlayerCellChanged).
        RE::FormID place = 0;
        std::shared_ptr<RechatLine> line;
        std::shared_ptr<RechatLine> pendingParent;
        std::string pendingResponder;
        // The group members captured with the root line, by rid with the number of their joining (see
        // DialogueRequests::isGroupMember); empty outside a group conversation. Only they may answer, while
        // the audience above still says who can hear. One removed or dropped since never answers again.
        std::map<std::string, std::uint64_t> roster;
        // Set when no further turn may be asked for (the player sneaks); the playing line still finishes.
        bool stopped = false;
        // Lines of the current turn, from index 0 in order, whose output was proven (see attestRechatOutput),
        // the request they all belong to, and the hearers who heard every one of them (at most the audience).
        std::uint64_t provenSegments = 0;
        std::string turnRequest;
        std::vector<std::string> turnHearers;
        // The turn's proven last line and its message, waiting for pollRechat to check the whole reply on the
        // game thread and report it (see reportRechatCompletion).
        std::shared_ptr<RechatLine> completedLine;
        std::int64_t completedMessage = 0;
        // A conventional turn's output once every line of it ended (true only when each line, from index 0 to
        // the known last, was proven played in order; see noteTurnOutput). Reset with provenSegments.
        std::optional<bool> turnProof;
        // The ordinal already decided for a random narrator line, so a repeated poll or answer never rolls
        // again; since when no line of the turn played while its proof was awaited; since when an offer has
        // waited for a poll on the game thread; and the offered or parked follow-up.
        std::optional<unsigned> narratorOffered;
        std::optional<RechatClock::time_point> narratorSettleSince;
        std::optional<RechatClock::time_point> narratorWaitSince;
        std::optional<NarratorHold> narratorHold;
        // Shared generation of both narration capabilities on the root, empty unless they matched.
        // A follow-up sends both flags only while both still return this generation.
        std::optional<std::uint64_t> narrationV2Generation;

        // True for the follow-up after which no further turn is asked for.
        bool isLastTurn(unsigned argOrdinal) const {
            return stopped || (maxTurns != 0 && argOrdinal >= maxTurns);
        }

        // A settings change can reach the server before the next game refresh. Both playback paths
        // use the same admission limit, even if the first reply arrives in several parts.
        void readRootLimit(const nlohmann::json& argRechat) {
            const auto cap = argRechat.find("max_turns");
            if (cap != argRechat.end() && cap->is_number_integer() && *cap >= 0 && *cap <= 1000) {
                maxTurns = cap->get<unsigned>();
            }
        }
    };

    namespace {
        using RechatExchange = ConversationRegistry::Exchange;
        std::mutex rechatMutex;
        std::condition_variable rechatReady;
        using ExchangeSlot = std::shared_ptr<RechatExchange>;
        std::array<ExchangeSlot, AudioManager::EXTRA_VOICE> exchanges;

        // Look up receipts under rechatMutex by chain, never by the currently audible channel.
        ExchangeSlot findExchange(const std::string& argChain) {
            for (const auto& exchange : exchanges) {
                if (exchange && exchange->chain == argChain) {
                    return exchange;
                }
            }
            return {};
        }
        // True while the exchange holds an object NPC, so the frequent unload and container events skip rechatMutex
        // otherwise. Written under rechatMutex; read without it by onObjectChanged.
        std::atomic_bool rechatHasObject{false};
        std::atomic_bool rechatSamplePending{false};
        // An ended chain remains fenced so a late reply after a
        // reset is reported skipped instead of playing as an ordinary line. Guarded by rechatMutex.
        struct EndedRechatChain {
            std::string chain;
            std::string sessionId;
        };
        std::deque<EndedRechatChain> endedRechatChains;
        constexpr std::size_t LEGACY_ENDED_CHAINS = 16;
        constexpr std::size_t MULTICHAT_ENDED_CHAINS = 1024;

        // Called only while holding rechatMutex. True when a reset ended the exchange of argChain in argSessionId.
        bool rechatChainEnded(const std::string& argChain, const std::string& argSessionId) {
            return std::any_of(endedRechatChains.begin(), endedRechatChains.end(),
                [&](const EndedRechatChain& argEnded) { return argEnded.chain == argChain && argEnded.sessionId == argSessionId; });
        }

        // Called only while holding rechatMutex. A plugin may send the player's line to another present NPC (chim
        // withListener), so the root reply of the exchange comes from that NPC instead of the one addressed. When it
        // belongs to this exchange and the speaker hears it as the same character, the speaker becomes the responder,
        // and the reply is tracked like any root.
        void adoptRetargetedRoot(const nlohmann::json& argResult, const std::string& argSpeaker, unsigned argIndex, const std::string& argChain,
            const std::string& argSessionId, std::uint64_t argOriginEpoch) {
            const auto exchange = findExchange(argChain);
            if (!exchange || argIndex != 0 || exchange->ordinal != 0 || argSpeaker.empty() || exchange->responder == argSpeaker ||
                exchange->chain != argChain || exchange->session.sessionId != argSessionId || exchange->session.localEpoch != argOriginEpoch) {
                return;
            }
            const auto actor = exchange->audience.find(argSpeaker);
            const auto character = argResult.find("speaker_character_id");
            if (actor == exchange->audience.end() || character == argResult.end() || *character != actor->second.characterId) {
                return;
            }
            spdlog::info("rechat_root_retargeted from={} to={} chain_id={}", exchange->responder, argSpeaker, argChain);
            exchange->responder = argSpeaker;
        }
        // Set while a follow-up waits for, or is parked by, a random narrator line with no line playing, so the
        // player update polls it each game tick (see pollNarratorWait); cleared when the wait ends or the exchange does.
        std::atomic_bool rechatNarratorWaiting{false};
        // Numbers every proven turn offered to the narrator, from 1 and never reused, so the narrator counts
        // each once and refuses a replay. Guarded by rechatMutex.
        std::uint64_t narratorBoundaries = 0;
        // A parked follow-up whose narrator line never settles ends the exchange after this long.
        constexpr auto RECHAT_NARRATOR_HOLD = std::chrono::minutes(3);
        // A deferred conventional follow-up whose turn has no line playing and no settled proof for this long
        // continues as ordinary, without a narrator roll.
        constexpr auto RECHAT_NARRATOR_SETTLE = std::chrono::seconds(5);

        // Asks the game thread for one Rechat sample. Only active Rechat work asks, so nothing runs
        // per frame otherwise; at most one request is queued at a time.
        void requestRechatSample() {
            const auto* tasks = SKSE::GetTaskInterface();
            if (!tasks || rechatSamplePending.exchange(true)) {
                return;
            }
            GameTask::add(tasks, []() {
                rechatSamplePending = false;
                // SKSE tasks run on the game thread, though not always on the thread Main reports, so
                // the input poll's thread check is not repeated here.
                static bool logged = false;
                if (!logged) {
                    logged = true;
                    spdlog::info("rechat_sample_task main_thread={}", ActorCondition::onMainThread());
                }
                if (DialogueResults::rechatMode() != "off") {
                    DialogueResults::pollRechat();
                }
            });
        }

        // Game thread only. True for an NPC that is going to bed, asleep, waking up or unconscious:
        // it takes no part in Rechat.
        bool restingForRechat(RE::Actor* argActor) {
            return argActor && argActor->AsActorState() && !SpeakerEligibility::awake(*argActor);
        }

        // True while argRid is still the registration captured for argIdentity: the same active, managed character.
        bool rechatRegistrationCurrent(const RechatExchange& argExchange, const std::string& argRid, const RechatActor& argIdentity) {
            const auto agent = AgentRegistry::get().findRequest(argRid, argExchange.session.sessionId, argIdentity.registration);
            return agent && agent->active && agent->state == Agent::State::MANAGED && agent->characterId == argIdentity.characterId;
        }

        // Checks exact registration and engine reference on the input-poll thread only. An object NPC is never an actor.
        // An NPC that ended the conversation takes no turn while its hold lasts.
        RE::NiPointer<RE::Actor> currentRechatActor(const RechatExchange& argExchange, const std::string& argRid) {
            const auto found = argExchange.audience.find(argRid);
            if (found == argExchange.audience.end() || found->second.object) {
                return {};
            }
            const auto& identity = found->second;
            if (!rechatRegistrationCurrent(argExchange, argRid, identity)) {
                return {};
            }
            auto actor = identity.handle.get();
            if (!actor || actor->GetFormID() != identity.formId || actor->IsDeleted() || actor->IsDisabled() ||
                actor->IsDead() || !actor->Is3DLoaded() || !actor->GetParentCell() || !actor->GetActorRuntimeData().currentProcess ||
                restingForRechat(actor.get()) || SpeakerEligibility::busyInGame(*actor) || EndConversation::get().unavailable(actor.get())) {
                return {};
            }
            return actor;
        }

        // One member of the audience able to take part now: a present actor (actor set), or an object NPC, which has no
        // actor. formId is 0 when the member is absent; position is where it hears and speaks from.
        struct RechatVoice {
            RE::FormID               formId = 0;
            RE::NiPointer<RE::Actor> actor;
            RE::NiPoint3             position;

            explicit operator bool() const { return formId != 0; }
        };

        // Game thread. argRid of the audience as it can take part now. An actor must pass currentRechatActor. An object
        // NPC has no AI process, sleep or combat, so it only needs the same registration and to be present: loaded near
        // the player, or held, when it hears and speaks from the player.
        RechatVoice currentRechatVoice(const RechatExchange& argExchange, const std::string& argRid) {
            const auto found = argExchange.audience.find(argRid);
            if (found == argExchange.audience.end()) {
                return {};
            }
            if (!found->second.object) {
                auto actor = currentRechatActor(argExchange, argRid);
                if (!actor) {
                    return {};
                }
                const auto position = actor->GetPosition();
                return {actor->GetFormID(), std::move(actor), position};
            }
            if (!rechatRegistrationCurrent(argExchange, argRid, found->second)) {
                return {};
            }
            std::string name;
            auto* reference = ObjectNpcs::speaker(found->second.formId, name);
            if (!reference || !reference->Is3DLoaded() || !reference->GetParentCell()) {
                return {};
            }
            return {found->second.formId, {}, reference->GetPosition()};
        }

        // Keep the root's range through playback, completion and the next speaker check. As with ListenDistance,
        // no line-of-sight test.
        const char* hearingFailure(const RechatExchange& argExchange, const RechatVoice& argSpeaker, const RechatVoice& argHearer) {
            if (!argSpeaker || !argHearer) {
                return "unregistered";
            }
            if (argSpeaker.formId == argHearer.formId) {
                return "speaker";
            }
            // No same-cell test: it is not reliable "in the wild". In exterior worldspaces two actors
            // standing close together can be in adjacent cells, which cut Rechat lines mid-sentence.
            const float distance = argSpeaker.position.GetDistance(argHearer.position);
            if (argExchange.closeRange) {
                const auto* player = RE::PlayerCharacter::GetSingleton();
                const float range = *argExchange.closeRange;
                if (!player || !(distance <= range && player->GetPosition().GetDistance(argSpeaker.position) <= range &&
                        player->GetPosition().GetDistance(argHearer.position) <= range)) {
                    return "distance";
                }
            }
            return std::isfinite(distance) && distance <= Config::get().listenDistance ? nullptr : "distance";
        }

        bool canHear(const RechatExchange& argExchange, const RechatVoice& argSpeaker, const RechatVoice& argHearer) {
            return hearingFailure(argExchange, argSpeaker, argHearer) == nullptr;
        }

        // Game thread only. True when [Dialogue] RechatOffWhileSneaking holds Rechat back because the player sneaks.
        bool rechatHeldBySneaking(RE::PlayerCharacter* argPlayer) {
            return ServerHandshake::get().conversations().sneaking && argPlayer && argPlayer->IsSneaking();
        }

        // Called only while holding rechatMutex. Drops every stored Rechat sleep offer and every stored
        // Rechat toast offer on this chain. An empty toast parent also drops a toast that was scheduled
        // and has not started its helper. An unsafe break calls this while the exchange still names that
        // chain. Reset clears every stored offer instead, including after a normal end has already dropped
        // the exchange. A normal speech end does not call this: the sleep or toast action can still arrive.
        // A direct companion offer and a direct toast offer are left stored.
        void dropRechatActionOffers(const ExchangeSlot& exchange) {
            if (exchange && !exchange->chain.empty()) {
                CompanionOrders::get().withdrawRechatSleep(exchange->chain);
                Toast::get().withdrawRechat(exchange->chain);
            }
        }

        // Both ordinary and inline replies recheck the exact root on the game thread after queueing.
        std::function<bool()> playerTurnCheck(const std::string& argChain) {
            return [chain = argChain]() {
                return ConversationRegistry::currentPlayerTurn(chain);
            };
        }

        // A server response can still arrive after local cancellation or abandonment.
        void rememberEndedExchange(const ExchangeSlot& exchange) {
            if (exchange && !exchange->chain.empty()) {
                endedRechatChains.push_back({exchange->chain, exchange->session.sessionId});
                const auto limit = exchange->conversationId.empty() ? LEGACY_ENDED_CHAINS : MULTICHAT_ENDED_CHAINS;
                while (endedRechatChains.size() > limit) {
                    endedRechatChains.pop_front();
                }
            }
        }

        // Called only while holding rechatMutex. Ends the exchange and wakes waiters. It does not touch
        // engine objects or Rechat sleep offers. Callers that invalidate the chain drop those first.
        void clearRechat(const ExchangeSlot& exchange) {
            if (exchange && exchange->line) {
                exchange->line->phase = RechatLine::Phase::Failed;
            }
            if (exchange && exchanges[exchange->channel] == exchange) {
                exchange->active->store(false);
                rememberEndedExchange(exchange);
                if (exchange->channel == 0) {
                    rechatHasObject = false;
                    rechatNarratorWaiting = false;
                }
                exchanges[exchange->channel].reset();
            }
            rechatReady.notify_all();
        }

        // Returns the player's place: the interior cell, or the worldspace for any exterior cell; 0 when unknown.
        // The same rule as the narrator's (NarratorDialogue::onPlayerCellChanged). Game thread only.
        RE::FormID playerPlace() {
            auto*       player = RE::PlayerCharacter::GetSingleton();
            const auto* cell = player ? player->GetParentCell() : nullptr;
            if (!cell) {
                return 0;
            }
            const auto* world = cell->IsInteriorCell() ? nullptr : player->GetWorldspace();
            return world ? world->GetFormID() : cell->GetFormID();
        }

        // Best-effort closure of only this exchange, even when ordinary root speech is still queued.
        void closeServerRechat(const ExchangeSlot& exchange) {
            if (!exchange || !LoadEpoch::matches(exchange->session)) {
                return;
            }
            const auto& current = *exchange;
            nlohmann::json body = {{"type", "dialogue.cancel"}, {"playthrough_id", current.session.playthroughId},
                {"session_id", current.session.sessionId}, {"chain_id", current.chain}, {"gamets", current.gamets},
                {"gametm", current.gametm}, {"rechat_only", true}};
            if (!current.conversationId.empty()) {
                body["conversation_id"] = current.conversationId;
            }
            ApiClient::get().post(DialogueRequests::CANCEL_PATH, std::move(body), nullptr, current.session.localEpoch);
        }

        // Under rechatMutex, only the live final segment of the immediately preceding turn can yield.
        std::shared_ptr<RechatLine> handoffParent(const RechatLine& argLine) {
            const auto exchange = findExchange(argLine.chain);
            if (!exchange || exchange->chain != argLine.chain || exchange->ordinal != argLine.ordinal || !LoadEpoch::matches(exchange->session)) {
                return {};
            }
            const auto& parent = exchange->line;
            if (!parent || !parent->reported || !parent->lastSegment || !parent->remainingMs || parent->phase != RechatLine::Phase::Playing ||
                parent->ordinal + 1 != argLine.ordinal || parent->speaker != argLine.priorSpeaker || parent->speaker == argLine.speaker) {
                return {};
            }
            return parent;
        }

        // Leave other voices free while the parent plays. Only the speaker worker waits here.
        void waitForOverlap(RechatLine& argLine, int argMilliseconds) {
            std::unique_lock lock(rechatMutex);
            argLine.earlyMs = argMilliseconds;
            const auto deadline = RechatClock::now() + std::chrono::seconds(90);
            while (const auto parent = handoffParent(argLine)) {
                if (parent->remainingMs->load() <= argMilliseconds || RechatClock::now() >= deadline) {
                    break;
                }
                rechatReady.wait_for(lock, std::chrono::milliseconds(10));
            }
        }

        // Under rechatMutex. Shows "X interrupts Y" on screen when one member's reply cuts off another's line.
        void notifyInterruption(const RechatExchange& argExchange, const std::string& argSpeaker, const std::string& argInterrupted) {
            const auto speaker = argExchange.audience.find(argSpeaker);
            const auto interrupted = argExchange.audience.find(argInterrupted);
            if (speaker == argExchange.audience.end() || interrupted == argExchange.audience.end()) {
                return;
            }
            const auto* tasks = SKSE::GetTaskInterface();
            if (!tasks) {
                return;
            }
            GameTask::add(tasks, [session = argExchange.session, speakerId = speaker->second.formId,
                                     interruptedId = interrupted->second.formId]() {
                if (!LoadEpoch::matches(session)) {
                    return;
                }
                const auto name = [](RE::FormID argId) -> std::string {
                    auto* reference = RE::TESForm::LookupByID<RE::TESObjectREFR>(argId);
                    const char* shown = reference ? reference->GetDisplayFullName() : nullptr;
                    return shown && *shown ? shown : "Someone";
                };
                const auto notice = std::format("{} interrupts {}", name(speakerId), name(interruptedId));
                RE::SendHUDMessage::ShowHUDMessage(notice.c_str(), nullptr, false);
            });
        }

        // The speaker waits briefly for a real input-poll sample just before the line starts.
        // A grouped segment calls this again before each later part. That call only refreshes the
        // sample for the line already admitted; it does not send another start receipt.
        std::optional<bool> checkRechatOutput(const std::shared_ptr<RechatLine>& argLine) {
            std::unique_lock lock(rechatMutex);
            const auto exchange = findExchange(argLine->chain);
            if (exchange && exchange->line == argLine && exchange->chain == argLine->chain && exchange->ordinal == argLine->ordinal &&
                LoadEpoch::matches(exchange->session)) {
                if (argLine->phase != RechatLine::Phase::Playing) {
                    argLine->forceSample = false;
                    return false;
                }
                // One sample after a between-part download. The 150 ms throttle must not reuse the previous one.
                argLine->forceSample = true;
                const auto asked = RechatClock::now();
                requestRechatSample();
                if (!rechatReady.wait_for(lock, RECHAT_WAIT, [&]() {
                        return argLine->phase != RechatLine::Phase::Playing || argLine->sampled >= asked;
                    })) {
                    spdlog::info("rechat_line_untracked reason=no_poll ordinal={}", argLine->ordinal);
                    return false;
                }
                if (argLine->phase != RechatLine::Phase::Playing || RechatClock::now() - argLine->sampled >= RECHAT_WAIT) {
                    spdlog::info("rechat_line_untracked reason=actors_failed ordinal={} check={}", argLine->ordinal,
                        argLine->phase == RechatLine::Phase::Playing ? "sample_expired" : argLine->failure);
                    return false;
                }
                argLine->betweenParts = false;
                return true;
            }
            if (exchange && exchange->menuPaused) {
                if (RechatClock::now() >= exchange->expires) {
                    return false;
                }
                requestRechatSample();
                return std::nullopt;
            }
            // Never interrupt the parent before this reply has won the shared start slot.
            std::shared_ptr<RechatLine> previous;
            if (argLine->emergency || argLine->earlyMs) {
                const auto parent = handoffParent(*argLine);
                if (parent && (argLine->emergency || parent->remainingMs->load() <= argLine->earlyMs)) {
                    previous = std::move(exchange->line);
                    previous->handedOff = true;
                }
            }
            if (!exchange || exchange->chain != argLine->chain || exchange->ordinal != argLine->ordinal ||
                !LoadEpoch::matches(exchange->session) || exchange->line) {
                spdlog::info("rechat_line_untracked reason=no_exchange ordinal={}", argLine->ordinal);
                return false;
            }
            exchange->line = argLine;
            argLine->phase = RechatLine::Phase::Starting;
            requestRechatSample();
            if (!rechatReady.wait_for(lock, RECHAT_WAIT, [&]() {
                    return argLine->phase != RechatLine::Phase::Starting || exchange->menuPaused;
                })) {
                argLine->phase = RechatLine::Phase::Failed;
                spdlog::info("rechat_line_untracked reason=no_poll ordinal={}", argLine->ordinal);
                return false;
            }
            // Chat opened between winning the audio slot and getting a game-thread sample.
            if (exchange->menuPaused && argLine->phase == RechatLine::Phase::Starting && exchange->line == argLine) {
                if (previous) {
                    previous->handedOff = false;
                }
                exchange->line = std::move(previous);
                return std::nullopt;
            }
            if (argLine->phase != RechatLine::Phase::Playing) {
                spdlog::info("rechat_line_untracked reason=actors_failed ordinal={} check={}", argLine->ordinal, argLine->failure);
                return false;
            }
            if (previous) {
                if (argLine->emergency) {
                    previous->interrupted->store(true);
                    notifyInterruption(*exchange, argLine->speaker, previous->speaker);
                }
                spdlog::info("multichat_handoff chain={} ordinal={} interrupt={} remaining_ms={}", argLine->chain,
                    argLine->ordinal, argLine->emergency, previous->remainingMs->load());
            }
            argLine->admitted = true;
            return true;
        }

        // Only the exact joining that heard the previous reply can answer or start queued speech.
        bool stillJoined(const RechatExchange& argExchange, const std::string& argRid) {
            const auto member = argExchange.roster.find(argRid);
            if (member == argExchange.roster.end()) {
                return false;
            }
            if (!argExchange.channel) {
                return DialogueRequests::isGroupMember(argRid, member->second);
            }
            const auto& members = ConversationRegistry::members(argExchange.channel);
            return std::ranges::any_of(members, [&](const auto& current) {
                return current.rid == argRid && current.joined == member->second &&
                    current.registration == argExchange.audience.at(argRid).registration;
            });
        }

        // Called only while holding rechatMutex. Takes the server's next speaker for the turn after argParent, or
        // ends the exchange when it is not an NPC of the audience (or, in a group conversation, of the group).
        void takeRechatNext(const ExchangeSlot& exchange, const nlohmann::json& argNext, const std::shared_ptr<RechatLine>& argParent) {
            const auto rid = text(argNext, "rid");
            const auto actor = exchange->audience.find(rid);
            const auto id = argNext.find("character_id");
            if (actor == exchange->audience.end() || id == argNext.end() || *id != actor->second.characterId) {
                // No usable next speaker. Admitted sleep offers stay until taken or expiry.
                clearRechat(exchange);
                return;
            }
            // A group conversation lets only its captured members answer, whoever else heard.
            if (!exchange->roster.empty() && !exchange->roster.contains(rid)) {
                spdlog::info("rechat_next_refused reason=not_in_group rid={} ordinal={} {}", rid, argParent->ordinal + 1,
                    turnIds(argParent->request, argParent->chain, exchange->session.sessionId));
                // The named speaker is outside the group, so the chain has no next turn. Offers stay.
                closeServerRechat(exchange);
                clearRechat(exchange);
                return;
            }
            spdlog::info("rechat_next_received rid={} ordinal={} {}", rid, argParent->ordinal + 1,
                turnIds(argParent->request, argParent->chain, exchange->session.sessionId));
            exchange->pendingResponder = rid;
            exchange->pendingParent = argParent;
            requestRechatSample();
        }

        // Called only while holding rechatMutex, when a line of an exchange that waits for the server's choice ended as
        // played. The line counts only with proven output (its audio played to the end, or its subtitle shown in its
        // place), samples kept fresh to the end, the turn's request and the next index of the turn, so no line was
        // skipped, lost or cut. Its hearers narrow those of the turn. Once the known last line counts, pollRechat is
        // asked to check the whole reply on the game thread and report it. Anything else ends the exchange here.
        void attestRechatOutput(const ExchangeSlot& exchange, const std::shared_ptr<RechatLine>& argLine, std::int64_t argMessageId) {
            const auto proof = argLine->output ? argLine->output->load() : SpeechOutputProof::NONE;
            const bool fresh = argLine->phase == RechatLine::Phase::Playing && RechatClock::now() - argLine->sampled < RECHAT_WAIT;
            const bool sameTurn = exchange->provenSegments == 0 || argLine->request == exchange->turnRequest;
            if (proof == SpeechOutputProof::NONE || !fresh || !sameTurn || argLine->segmentIndex != exchange->provenSegments) {
                spdlog::info("rechat_ended reason=output_unproven ordinal={} proof={} fresh={} same_turn={} index={} expected={} {}", argLine->ordinal,
                    static_cast<int>(proof), fresh, sameTurn, argLine->segmentIndex ? static_cast<std::int64_t>(*argLine->segmentIndex) : -1,
                    exchange->provenSegments, turnIds(argLine->request, argLine->chain, argLine->session.sessionId));
                // Unproven output is an unsafe break. The chain's sleep offers are no longer valid.
                dropRechatActionOffers(exchange);
                closeServerRechat(exchange);
                clearRechat(exchange);
                return;
            }
            if (exchange->provenSegments == 0) {
                exchange->turnRequest = argLine->request;
                exchange->turnHearers = argLine->hearers;
            } else {
                std::erase_if(exchange->turnHearers, [&](const std::string& rid) {
                    return std::find(argLine->hearers.begin(), argLine->hearers.end(), rid) == argLine->hearers.end();
                });
            }
            ++exchange->provenSegments;
            if (!argLine->lastSegment || exchange->provenSegments != argLine->segmentCount) {
                return;
            }
            exchange->completedLine = argLine;
            exchange->completedMessage = argMessageId;
            requestRechatSample();
        }

        // Game thread only, called while holding rechatMutex once the turn's last line was proven. Checks the whole
        // reply again just before the server is asked who speaks next: still this exchange's turn and request, with
        // no line playing and no follow-up pending, the player not sneaking and the speaker present. Only hearers who
        // heard every line, are still group members and can hear the speaker now are sent. While the game is paused
        // the check waits for the next input poll without queueing a task of its own, since a task queued while paused can
        // run again on the same task drain; anything else ends the exchange. The request is withdrawn before transport
        // when newer input reset the turn while it was queued, and the answer is checked against the same turn.
        void reportRechatCompletion(const ExchangeSlot& exchange) {
            auto* ui = RE::UI::GetSingleton();
            if (ui && ui->GameIsPaused()) {
                return;
            }
            const auto line = std::move(exchange->completedLine);
            const auto messageId = exchange->completedMessage;
            exchange->completedMessage = 0;
            const auto speaker = currentRechatVoice(*exchange, line->speaker);
            auto* player = RE::PlayerCharacter::GetSingleton();
            const bool current = line->chain == exchange->chain && line->ordinal == exchange->ordinal && line->request == exchange->turnRequest &&
                !exchange->line && !exchange->pendingParent && !exchange->isLastTurn(line->ordinal);
            const char* failure = nullptr;
            if (!current) {
                failure = "turn_changed";
            } else if (!ui || !player || !speaker) {
                failure = "speaker_gone";
            } else if (rechatHeldBySneaking(player)) {
                failure = "player_sneaking";
            }
            std::vector<std::string> hearers;
            if (!failure) {
                for (const auto& rid : exchange->turnHearers) {
                    const auto member = exchange->roster.find(rid);
                    if (!exchange->roster.empty() &&
                        (member == exchange->roster.end() || !stillJoined(*exchange, member->first))) {
                        continue;
                    }
                    if (canHear(*exchange, speaker, currentRechatVoice(*exchange, rid)) && !DirectorSceneRequest::reservedForScene(rid)) {
                        hearers.push_back(rid);
                    }
                }
                if (hearers.empty()) {
                    failure = "no_hearers";
                }
            }
            if (failure) {
                spdlog::info("rechat_ended reason={} ordinal={} {}", failure, line->ordinal,
                    turnIds(line->request, line->chain, line->session.sessionId));
                // A changed turn, a missing speaker, no hearers, or sneaking breaks the live turn.
                dropRechatActionOffers(exchange);
                closeServerRechat(exchange);
                clearRechat(exchange);
                return;
            }
            const auto& session = exchange->session;
            auto sent = nlohmann::json::array();
            for (const auto& rid : hearers) {
                sent.push_back({{"rid", rid}, {"character_id", exchange->audience.at(rid).characterId}});
            }
            nlohmann::json body = {{"type", "dialogue.spoken"}, {"playthrough_id", session.playthroughId}, {"session_id", session.sessionId},
                {"chain_id", line->chain}, {"request_id", line->request}, {"message_id", messageId}, {"status", "spoken"},
                {"gamets", line->receipt["gamets"]}, {"gametm", line->receipt["gametm"]}, {"rechat_hearers", std::move(sent)},
                {"rechat_completion", {{"count", line->segmentCount}}}};
            spdlog::info("rechat_completion_sent message_id={} ordinal={} lines={} hearers={} {}", messageId, line->ordinal, line->segmentCount,
                hearers.size(), turnIds(line->request, line->chain, session.sessionId));
            const auto stillCurrent = [line, epoch = session.localEpoch, sessionId = session.sessionId]() {
                const auto current = findExchange(line->chain);
                return current && current->session.localEpoch == epoch && current->session.sessionId == sessionId &&
                    current->chain == line->chain && current->ordinal == line->ordinal && current->turnRequest == line->request &&
                    !current->line && !current->pendingParent;
            };
            const auto canSend = [stillCurrent]() {
                std::lock_guard guard(rechatMutex);
                return stillCurrent();
            };
            if (!ApiClient::get().post(DialogueResults::SPOKEN_PATH, std::move(body), [line, stillCurrent](const ApiResponse& response) {
                    std::lock_guard guard(rechatMutex);
                    if (!stillCurrent()) {
                        return;
                    }
                    const auto live = findExchange(line->chain);
                    const auto next = response.withdrawn || response.status != 200 ? response.body.end() : response.body.find("rechat_next");
                    if (next == response.body.end() || !next->is_object()) {
                        spdlog::info("rechat_ended reason=no_next_speaker status={} ordinal={} {}", response.status, line->ordinal,
                            turnIds(line->request, line->chain, line->session.sessionId));
                        // The server ended the chain. Admitted sleep offers stay until taken or expiry.
                        closeServerRechat(live);
                        clearRechat(live);
                        return;
                    }
                    takeRechatNext(live, *next, line);
                }, session.localEpoch, canSend)) {
                // The completion report never left, so the turn cannot be trusted to continue.
                dropRechatActionOffers(exchange);
                clearRechat(exchange);
            }
        }

        // Records hearers at the start of the line and keeps checking the actors while it plays.
        void sampleRechat(RechatExchange& argExchange, RechatClock::time_point argNow) {
            if (!argExchange.line) {
                return;
            }
            auto& line = *argExchange.line;
            const bool starting = line.phase == RechatLine::Phase::Starting;
            const bool forced = line.forceSample;
            if (!starting && !forced && (line.phase != RechatLine::Phase::Playing || argNow - line.sampled < RECHAT_SAMPLE)) {
                return;
            }
            if (forced) {
                line.forceSample = false;
            }
            const auto speaker = currentRechatVoice(argExchange, line.speaker);
            const auto prior = currentRechatVoice(argExchange, line.priorSpeaker);
            auto* player = RE::PlayerCharacter::GetSingleton();
            auto* ui = RE::UI::GetSingleton();
            // A line whose next speaker is chosen after it was played keeps its samples through a pause: nobody moves
            // while the game is paused, and the speaker holds the line's time until the menu closes.
            if (!starting && line.completion && ui && ui->GameIsPaused()) {
                line.sampled = argNow;
                rechatReady.notify_all();
                return;
            }
            // No player/speaker same-cell test: it is not reliable "in the wild" (adjacent exterior cells).
            // Between parts nothing is playing, so an old sample does not expire the line. Actors and hearers
            // are still checked. Once the part is playing again, a stale sample fails it as before.
            const bool sampleExpired = !starting && !line.betweenParts && argNow - line.sampled > RECHAT_WAIT;
            const char* sampleFailure = nullptr;
            if (!speaker) {
                sampleFailure = "speaker_missing";
            } else if (!player) {
                sampleFailure = "player_missing";
            } else if (argExchange.channel && !stillJoined(argExchange, line.speaker)) {
                sampleFailure = "group_member_left";
            } else if (!ui) {
                sampleFailure = "ui_missing";
            } else if (ui->GameIsPaused() && (argExchange.channel || !ChatView::holdsChatPause())) {
                sampleFailure = "game_paused";
            } else if (sampleExpired) {
                sampleFailure = "sample_expired";
            } else if (line.ordinal > 0) {
                sampleFailure = hearingFailure(argExchange, speaker, prior);
            }
            if (sampleFailure) {
                line.failure = sampleFailure;
                spdlog::info("rechat_sample result=failed check={} speaker={} prior={} ordinal={}", sampleFailure,
                    line.speaker, line.priorSpeaker, line.ordinal);
                line.phase = RechatLine::Phase::Failed;
                rechatReady.notify_all();
                return;
            }
            if (starting) {
                for (const auto& [rid, identity] : argExchange.audience) {
                    if (rid != line.speaker) {
                        line.hearers.push_back(rid);
                    }
                }
            }
            // A group follow-up starts only while its speaker is still the member captured with the chain: one
            // removed or dropped since, even if chosen again, or a group ended by a cell, load or connection
            // change, stops its queued line here, before anything plays or is reported as spoken.
            if (starting && (line.ordinal > 0 || argExchange.channel) && !argExchange.roster.empty()) {
                const auto member = argExchange.roster.find(line.speaker);
                if (member == argExchange.roster.end() || !stillJoined(argExchange, line.speaker)) {
                    line.failure = "group_member_left";
                    line.phase = RechatLine::Phase::Failed;
                    rechatReady.notify_all();
                    return;
                }
            }
            std::erase_if(line.hearers, [&](const std::string& rid) {
                if (argExchange.channel && !stillJoined(argExchange, rid)) {
                    return true;
                }
                const char* failure = hearingFailure(argExchange, speaker, currentRechatVoice(argExchange, rid));
                if (failure && starting) {
                    spdlog::info("rechat_hearer_dropped rid={} reason={}", rid, failure);
                }
                return failure != nullptr;
            });
            if (argExchange.channel && line.hearers.empty()) {
                line.failure = "no_hearers";
                line.phase = RechatLine::Phase::Failed;
                rechatReady.notify_all();
                return;
            }
            if (line.narrationReceipts) {
                line.qualifiedHearers.clear();
                line.qualifiedHearers.reserve(line.hearers.size());
                for (const auto& rid : line.hearers) {
                    const auto actor = argExchange.audience.find(rid);
                    if (actor != argExchange.audience.end()) {
                        line.qualifiedHearers.push_back(RechatQualifiedHearer{rid, actor->second.characterId});
                    }
                }
            }
            line.sampled = argNow;
            if (starting) {
                auto hearers = nlohmann::json::array();
                for (const auto& rid : line.hearers) {
                    hearers.push_back({{"rid", rid}, {"character_id", argExchange.audience.at(rid).characterId}});
                }
                spdlog::info("rechat_sample result=playing hearers={} ordinal={}", hearers.size(), line.ordinal);
                line.receipt = {{"rechat_hearers", std::move(hearers)}, {"gamets", SaveState::currentGamets()}, {"gametm", ContextEvents::currentGametm()}};
                line.phase = RechatLine::Phase::Playing;
                rechatReady.notify_all();
            } else {
                // A grouped segment waits on this refresh between parts. The predicate sees the new sample.
                rechatReady.notify_all();
            }
        }

        // Called only while holding rechatMutex, when a line of a conventional exchange (one whose next speaker the
        // server names at a line's start) ended as played. Settles the turn's proof for a random narrator line
        // only; it never ends the exchange. The turn counts as proven once every line, from index 0 to the known
        // last, ended in order with audio or subtitle output of the turn's request; any gap, unknown count or
        // missing output settles it unproven, so its follow-up continues as ordinary without a roll.
        void noteTurnOutput(const ExchangeSlot& exchange, const std::shared_ptr<RechatLine>& argLine) {
            if (argLine->ordinal != exchange->ordinal || exchange->turnProof) {
                return;
            }
            const auto proof = argLine->output ? argLine->output->load() : SpeechOutputProof::NONE;
            const bool sameTurn = exchange->provenSegments == 0 || argLine->request == exchange->turnRequest;
            if (proof == SpeechOutputProof::NONE || !sameTurn || argLine->segmentIndex != exchange->provenSegments || argLine->segmentCount == 0) {
                exchange->turnProof = false;
            } else {
                exchange->turnRequest = argLine->request;
                ++exchange->provenSegments;
                if (argLine->lastSegment && exchange->provenSegments == argLine->segmentCount) {
                    exchange->turnProof = true;
                }
            }
            if (exchange->turnProof) {
                requestRechatSample();
            }
        }

        // Called only while holding rechatMutex. True while argParent is still the exchange's pending turn of
        // argSession: the same root chain, request line, ordinal and speaker (one shared line), with the follow-up
        // argResponder chose for it, so an offered or parked turn continues only as it was frozen.
        bool narratorTurnCurrent(const LoadSession& argSession, const std::shared_ptr<RechatLine>& argParent, const std::string& argResponder) {
            const auto& exchange = exchanges.front();
            return exchange && exchange->session == argSession && LoadEpoch::matches(exchange->session) && exchange->chain == argParent->chain &&
                exchange->pendingParent == argParent && exchange->pendingResponder == argResponder && exchange->ordinal == argParent->ordinal;
        }

        // Called from pollRechat holding argLock on rechatMutex while a follow-up is parked for a narrator line. The
        // settlement is read with the lock released, then everything is checked again. A delivered, refused, failed
        // or timed-out line resumes the follow-up when its turn is still current and the game runs; manual narrator
        // work, a cancel, a new load, a changed turn or the deadline ends the exchange. Returns true only when the
        // follow-up may be sent now.
        bool settleNarratorHold(std::unique_lock<std::mutex>& argLock, RechatClock::time_point argNow) {
            const auto& exchange = exchanges.front();
            const auto hold = *exchange->narratorHold;
            const auto session = exchange->session;
            argLock.unlock();
            const auto settled = NarratorDialogue::randomSettlement(session, hold.sequence);
            argLock.lock();
            // Another poll settled it, or the exchange was replaced, meanwhile.
            if (!exchange || !exchange->narratorHold || exchange->narratorHold->sequence != hold.sequence || exchange->narratorHold->offering) {
                return false;
            }
            using Settlement = NarratorDialogue::RandomSettlement;
            // A settled line resumes only once the game runs again, as the follow-up refuses a paused game.
            auto* ui = RE::UI::GetSingleton();
            const bool waiting = settled == Settlement::Pending || (settled == Settlement::Resume && ui && ui->GameIsPaused());
            if (waiting && argNow < hold.deadline) {
                return false;
            }
            exchange->narratorHold.reset();
            if (settled != Settlement::Resume || !narratorTurnCurrent(session, hold.parent, hold.responder)) {
                const bool timeout = settled == Settlement::Pending;
                spdlog::info("rechat_ended reason={} ordinal={} sequence={} {}",
                    timeout ? "narrator_timeout" : settled == Settlement::Drop ? "narrator_invalidated" : "turn_changed",
                    hold.parent->ordinal, hold.sequence, turnIds(hold.parent->request, hold.parent->chain, hold.parent->session.sessionId));
                // A timeout never sent the follow-up, so admitted offers stay. Invalidation and a changed turn do not.
                if (!timeout) {
                    dropRechatActionOffers(exchange);
                }
                closeServerRechat(exchange);
                clearRechat(exchange);
                return false;
            }
            spdlog::info("rechat_resumed_after_narrator ordinal={} sequence={}", hold.parent->ordinal, hold.sequence);
            return true;
        }

        // Called from pollRechat holding argLock on rechatMutex, with a pending follow-up. Returns true when it may be
        // sent now. Without a random narrator armed for the exact ready session the answer is true at once, with no
        // wait on any thread. Otherwise the follow-up waits until its parent turn's output settles: a completion
        // report already proved it, and noteTurnOutput proves a conventional turn. An unproven turn, or one with no
        // line playing and no settled proof for RECHAT_NARRATOR_SETTLE, continues as ordinary without a roll. A
        // proven turn is offered once to tryRandom on the game thread, marked as offering under the lock first so no
        // other poll takes the follow-up while the lock is released. Off the game thread the offer waits for the next
        // input poll, at most RECHAT_WAIT, then is skipped. A taken line parks the follow-up (see settleNarratorHold);
        // a stale offer ends its exchange, while one whose exchange was replaced leaves the new exchange alone.
        bool gateNarratorTurn(std::unique_lock<std::mutex>& argLock, RechatClock::time_point argNow) {
            const auto& exchange = exchanges.front();
            if (exchange->narratorHold) {
                if (exchange->narratorHold->offering) {
                    return false;
                }
                const bool resumed = settleNarratorHold(argLock, argNow);
                if (exchange) {
                    rechatNarratorWaiting = exchange->narratorHold.has_value();
                }
                return resumed;
            }
            const auto parent = exchange->pendingParent;
            if (exchange->narratorOffered == parent->ordinal || parent->ordinal != exchange->ordinal || exchange->isLastTurn(parent->ordinal) ||
                !NarratorDialogue::randomArmed(exchange->session)) {
                return true;
            }
            const bool settled = parent->completion || exchange->turnProof.has_value();
            if (!settled) {
                if (exchange->line || !exchange->narratorSettleSince) {
                    exchange->narratorSettleSince = argNow;
                }
                if (argNow - *exchange->narratorSettleSince < RECHAT_NARRATOR_SETTLE) {
                    rechatNarratorWaiting = !exchange->line;
                    return false;
                }
            }
            if (!parent->completion && !exchange->turnProof.value_or(false)) {
                exchange->narratorOffered = parent->ordinal;
                spdlog::info("rechat_narrator_skipped reason=output_unproven ordinal={}", parent->ordinal);
                return true;
            }
            if (exchange->line) {
                return false;
            }
            if (!ActorCondition::onMainThread()) {
                if (!exchange->narratorWaitSince) {
                    exchange->narratorWaitSince = argNow;
                }
                if (argNow - *exchange->narratorWaitSince < RECHAT_WAIT) {
                    rechatNarratorWaiting = true;
                    return false;
                }
                exchange->narratorOffered = parent->ordinal;
                spdlog::info("rechat_narrator_skipped reason=no_game_thread ordinal={}", parent->ordinal);
                return true;
            }
            const auto session = exchange->session;
            const auto responder = exchange->pendingResponder;
            const auto sequence = ++narratorBoundaries;
            exchange->narratorOffered = parent->ordinal;
            exchange->narratorHold = NarratorHold{parent, responder, sequence, argNow + RECHAT_NARRATOR_HOLD};
            argLock.unlock();
            const bool taken = NarratorDialogue::tryRandom(session, sequence, true);
            argLock.lock();
            if (!exchange || !exchange->narratorHold || exchange->narratorHold->sequence != sequence) {
                spdlog::info("rechat_narrator_offer_stale reason=exchange_replaced ordinal={} sequence={} taken={}", parent->ordinal, sequence, taken);
                return false;
            }
            if (!narratorTurnCurrent(session, parent, responder)) {
                spdlog::info("rechat_ended reason=turn_changed ordinal={} sequence={} taken={} {}", parent->ordinal, sequence, taken,
                    turnIds(parent->request, parent->chain, parent->session.sessionId));
                dropRechatActionOffers(exchange);
                closeServerRechat(exchange);
                clearRechat(exchange);
                return false;
            }
            if (!taken) {
                exchange->narratorHold.reset();
                return true;
            }
            exchange->narratorHold->offering = false;
            rechatNarratorWaiting = true;
            spdlog::info("rechat_paused_for_narrator ordinal={} sequence={}", parent->ordinal, sequence);
            return false;
        }

        // How a Rechat result lines up with the live exchange. StaleChild is a follow-up that is not
        // this turn; it is refused and the current exchange is left alone.
        enum class RechatMatch { Absent, Matched, StaleChild, Malformed };

        struct RechatMatchResult {
            RechatMatch match = RechatMatch::Absent;
            std::shared_ptr<RechatLine> line;
        };

        // Reads result.rechat the same way a single line does, and builds the one segment record a
        // grouped reply will track. The line is not admitted until checkRechatOutput runs.
        RechatMatchResult matchRechatGroup(const nlohmann::json& argResult, const std::string& argChain, const std::string& argRequest,
            const std::string& argSessionId, std::uint64_t argOriginEpoch) {
            RechatMatchResult result;
            const auto rechat = argResult.find("rechat");
            if (rechat == argResult.end() || !rechat->is_object()) {
                result.match = RechatMatch::Malformed;
                return result;
            }
            const auto ordinal = rechat->find("ordinal");
            const auto speaker = text(argResult, "speaker_rid");
            const auto speakerCharacter = argResult.find("speaker_character_id");
            const auto answered = text(*rechat, "answers");
            const auto priorSpeaker = answered.empty() ? text(argResult.value("speech", nlohmann::json::object()), "listener_rid") : answered;
            if (ordinal == rechat->end() || !ordinal->is_number_integer() || *ordinal < 0) {
                result.match = RechatMatch::Malformed;
                return result;
            }
            // A value above unsigned max must be refused before get<unsigned>(), which would wrap it to 0.
            const auto ordinalTooWide = ordinal->is_number_unsigned()
                ? ordinal->get<std::uint64_t>() > std::numeric_limits<unsigned>::max()
                : *ordinal > static_cast<std::int64_t>(std::numeric_limits<unsigned>::max());
            if (ordinalTooWide) {
                result.match = RechatMatch::Malformed;
                return result;
            }
            const auto index = ordinal->get<unsigned>();
            std::lock_guard lock(rechatMutex);
            const auto exchange = findExchange(argChain);
            adoptRetargetedRoot(argResult, speaker, index, argChain, argSessionId, argOriginEpoch);
            bool matches = false;
            if (exchange && exchange->narrationV2Generation) {
                const auto actor = exchange->audience.find(speaker);
                matches = actor != exchange->audience.end() && exchange->chain == argChain && exchange->session.sessionId == argSessionId &&
                    exchange->session.localEpoch == argOriginEpoch && exchange->ordinal == index && exchange->responder == speaker &&
                    speakerCharacter != argResult.end() && *speakerCharacter == actor->second.characterId &&
                    (index == 0 || exchange->priorSpeaker == priorSpeaker);
            }
            if (!matches) {
                // A well-formed root that is no longer this exchange plays as an ordinary group, unless a reset
                // ended its chain. A follow-up that does not match, and any malformed rechat object, is refused instead.
                if (index > 0 || rechatChainEnded(argChain, argSessionId)) {
                    result.match = RechatMatch::StaleChild;
                }
                return result;
            }
            if (index == 0) {
                exchange->readRootLimit(*rechat);
            }
            auto playback = std::make_shared<RechatLine>();
            playback->session = exchange->session;
            playback->rootGamets = exchange->gamets;
            playback->rootGametm = exchange->gametm;
            playback->chain = argChain;
            playback->request = argRequest;
            playback->speaker = speaker;
            playback->priorSpeaker = priorSpeaker;
            playback->ordinal = index;
            playback->output = std::make_shared<std::atomic<SpeechOutputProof>>(SpeechOutputProof::NONE);
            const auto segment = argResult.value("segment", nlohmann::json::object());
            const auto position = segment.find("index");
            const auto count = segment.find("count");
            if (position != segment.end() && count != segment.end() && position->is_number_integer() && count->is_number_integer() &&
                *position >= 0 && *count > 0) {
                playback->lastSegment = position->get<std::uint64_t>() == count->get<std::uint64_t>() - 1;
                playback->segmentCount = count->get<std::uint64_t>();
            }
            if (position != segment.end() && position->is_number_integer() && *position >= 0) {
                playback->segmentIndex = position->get<std::uint64_t>();
            }
            if (rechat->value("completion", nlohmann::json()) == true) {
                playback->completion = true;
            }
            result.match = RechatMatch::Matched;
            result.line = std::move(playback);
            return result;
        }

        // Posts the one terminal receipt for a grouped segment. The hearers are the line's own snapshot,
        // so a reset exchange is not read and a newer exchange is not advanced. The receipt is queued
        // before a rechat-only cancel of this same line. Returns true once the receipt was sent or dropped.
        bool finishGroupedRechat(const std::shared_ptr<RechatLine>& argPlayback, std::int64_t argMessageId, const SpeechGroupResult& argResult) {
            // complete follows the group outcome, which is exactly the proof vector. A failed or untracked
            // line can still own the exchange, but only a qualified one may advance.
            const bool complete = argResult.outcome == SpeechGroupOutcome::OUTPUT_COMPLETED ||
                argResult.outcome == SpeechGroupOutcome::TEXT_COMPLETED;
            std::unique_lock lock(rechatMutex);
            const auto exchange = findExchange(argPlayback->chain);
            if (!LoadEpoch::matches(argPlayback->session)) {
                return true;
            }
            // owns is this exchange's line, even when the sample failed or never admitted it. qualified is
            // the only state that may advance. A different chain, ordinal, session or newer line is left alone.
            const bool sameTurn = exchange && exchange->chain == argPlayback->chain && exchange->ordinal == argPlayback->ordinal &&
                exchange->session.sessionId == argPlayback->session.sessionId &&
                exchange->session.localEpoch == argPlayback->session.localEpoch && LoadEpoch::matches(exchange->session);
            const bool owns = sameTurn && exchange->line == argPlayback;
            const bool idleTurn = sameTurn && !exchange->line;
            const bool qualified = argPlayback->admitted && argPlayback->phase == RechatLine::Phase::Playing;
            const bool canAdvance = owns && qualified && complete && !argPlayback->directionOnlyReply && !argPlayback->completion &&
                !exchange->isLastTurn(argPlayback->ordinal);
            const bool attachParts = argPlayback->narrationReceipts && !argResult.partProofs.empty();
            const auto& session = argPlayback->session;
            nlohmann::json body = {{"type", "dialogue.spoken"}, {"playthrough_id", session.playthroughId}, {"session_id", session.sessionId},
                {"chain_id", argPlayback->chain}, {"request_id", argPlayback->request}, {"message_id", argMessageId},
                {"status", complete ? "spoken" : "skipped"}, {"gamets", argPlayback->rootGamets}, {"gametm", argPlayback->rootGametm}};
            auto hearers = nlohmann::json::array();
            // A complete group whose sample is no longer qualified did not prove those hearers. A partial
            // receipt keeps the earlier snapshot, including after the exchange has been reset.
            if (!complete || qualified) {
                for (const auto& hearer : argPlayback->qualifiedHearers) {
                    hearers.push_back({{"rid", hearer.rid}, {"character_id", hearer.characterId}});
                }
            }
            body["rechat_hearers"] = std::move(hearers);
            if (argPlayback->receipt.is_object()) {
                const auto gamets = argPlayback->receipt.find("gamets");
                const auto gametm = argPlayback->receipt.find("gametm");
                if (gamets != argPlayback->receipt.end()) {
                    body["gamets"] = *gamets;
                }
                if (gametm != argPlayback->receipt.end()) {
                    body["gametm"] = *gametm;
                }
            }
            if (attachParts) {
                body["presentation_parts"] = presentationPartNames(argResult.partProofs);
            }
            const auto cancelThisLine = [&]() {
                if (!owns && !idleTurn) {
                    return;
                }
                // The group was not proven, so the chain's sleep offers are dropped with the exchange.
                dropRechatActionOffers(exchange);
                closeServerRechat(exchange);
                clearRechat(exchange);
            };
            const bool queued = ApiClient::get().post(DialogueResults::SPOKEN_PATH, std::move(body), [argPlayback, canAdvance](const ApiResponse& response) {
                std::lock_guard guard(rechatMutex);
                // A later segment of this same turn may already be the active line. The server admitted the
                // whole turn, so that alone is not a reason to drop the answer.
                const auto live = findExchange(argPlayback->chain);
                if (!live || live->chain != argPlayback->chain || live->ordinal != argPlayback->ordinal) {
                    return;
                }
                if (response.withdrawn || response.status != 200) {
                    if (!live->line || live->line == argPlayback) {
                        // A withdrawn or rejected spoken receipt breaks the turn. Admitted offers end with it.
                        closeServerRechat(live);
                        dropRechatActionOffers(live);
                        clearRechat(live);
                    }
                    return;
                }
                if (!canAdvance || live->isLastTurn(argPlayback->ordinal) || argPlayback->completion || argPlayback->directionOnlyReply) {
                    return;
                }
                const auto next = response.body.find("rechat_next");
                if (next == response.body.end() || !next->is_object()) {
                    return;
                }
                takeRechatNext(live, *next, argPlayback);
            }, session.localEpoch);
            if (!queued) {
                spdlog::info("rechat_group_receipt_skipped message_id={} reason=queue_full {}", argMessageId,
                    turnIds(argPlayback->request, argPlayback->chain, argPlayback->session.sessionId));
                cancelThisLine();
                return true;
            }
            spdlog::info("rechat_group_receipt_sent message_id={} ordinal={} status={} parts={} {}", argMessageId, argPlayback->ordinal,
                complete ? "spoken" : "skipped", attachParts ? argResult.partProofs.size() : 0,
                turnIds(argPlayback->request, argPlayback->chain, argPlayback->session.sessionId));
            if (!complete || !qualified) {
                cancelThisLine();
                return true;
            }
            if (!owns) {
                return true;
            }
            argPlayback->reported = true;
            if (argPlayback->output) {
                bool allAudio = !argResult.partProofs.empty();
                for (const auto proof : argResult.partProofs) {
                    if (proof != SpeechOutputProof::AUDIO_COMPLETED) {
                        allAudio = false;
                        break;
                    }
                }
                argPlayback->output->store(allAudio ? SpeechOutputProof::AUDIO_COMPLETED : SpeechOutputProof::SUBTITLE_COMPLETED);
            }
            exchange->line.reset();
            if (exchange->isLastTurn(argPlayback->ordinal)) {
                if (argPlayback->lastSegment) {
                    // The last turn finished. Its sleep action can still arrive, so the offers stay.
                    clearRechat(exchange);
                }
            } else if (argPlayback->completion && !argPlayback->directionOnlyReply) {
                attestRechatOutput(exchange, argPlayback, argMessageId);
            } else {
                noteTurnOutput(exchange, argPlayback);
            }
            return true;
        }

        // LLM moods to expression names. Unknown moods leave the face unchanged.
        const std::unordered_map<std::string, std::string> MOOD_EXPRESSIONS = {{"happy", "DialogueHappy"}, {"joy", "DialogueHappy"},
            {"amused", "DialogueHappy"}, {"sad", "DialogueSad"}, {"angry", "DialogueAnger"}, {"anger", "DialogueAnger"}, {"annoyed", "DialogueAnger"},
            {"fear", "DialogueFear"}, {"afraid", "DialogueFear"}, {"scared", "DialogueFear"}, {"surprise", "DialogueSurprise"},
            {"surprised", "DialogueSurprise"}, {"puzzled", "DialoguePuzzled"}, {"confused", "DialoguePuzzled"}, {"disgust", "DialogueDisgusted"},
            {"disgusted", "DialogueDisgusted"}, {"neutral", "MoodNeutral"}};
        // The longest emotion word passed on to DCMF; a longer one is not an emotion word and is dropped.
        constexpr std::size_t MAX_EMOTION_LENGTH = 32;
        // emotion_intensity words to the strength DCMF receives. Anything else counts as medium.
        constexpr float WEAK_EMOTION = 0.33f;
        constexpr float MEDIUM_EMOTION = 0.66f;
        constexpr float STRONG_EMOTION = 1.0f;
        // White space trimmed from the mood words.
        constexpr auto SPACES = " \t\r\n";
    }

    // Keep the current cast and any pending responder out of an automatic pair.
    bool DialogueResults::reservedForPlayer(const std::string& argRid) {
        std::lock_guard lock(rechatMutex);
        const auto& exchange = exchanges.front();
        return exchange && (exchange->responder == argRid || exchange->pendingResponder == argRid || exchange->roster.contains(argRid));
    }

    bool DialogueResults::hasPlayerRechat() {
        std::lock_guard lock(rechatMutex);
        return static_cast<bool>(exchanges.front());
    }

    void DialogueResults::resetRechat(bool argCloseServer, bool argPlayerOnly) {
        if (!argPlayerOnly || !DirectorSceneRequest::hasConcurrentScene()) {
            DirectorScenePlayback::get().invalidate(argCloseServer ? "disconnect" : "dialogue");
            DirectorSceneRequest::cancel();
        }
        // No live actor work is performed when the socket or a new input invalidates the exchange.
        {
            std::lock_guard lock(rechatMutex);
            for (const auto& exchange : exchanges) {
                if (!exchange || (argPlayerOnly && exchange->channel != 0)) {
                    continue;
                }
                if (argCloseServer) {
                    closeServerRechat(exchange);
                }
                dropRechatActionOffers(exchange);
                clearRechat(exchange);
            }
            // Offers can outlive normal speech. Only player exchanges can hold them.
            CompanionOrders::get().clearRechatSleepOffers();
            Toast::get().clearRechatOffers();
        }
        for (std::size_t channel = 0; channel < SpeakerManager::voiceSlots(); ++channel) {
            SpeakerManager::get(channel).dropEndedRechatLines();
        }
    }

    void DialogueResults::onPlayerCellChanged() {
        // The place is read on the game thread; the reset itself takes the Rechat lock, so it runs after this one.
        if (!ActorCondition::onMainThread()) {
            return;
        }
        const auto place = playerPlace();
        std::string chain;
        {
            std::lock_guard lock(rechatMutex);
            const auto& exchange = exchanges.front();
            if (!exchange || exchange->place == 0 || place == 0 || exchange->place == place) {
                return;
            }
            chain = exchange->chain;
        }
        // A follow-up asked for after this would come from NPCs the player left behind, so none is asked for.
        spdlog::info("rechat_ended reason=place_changed chain={}", chain);
        resetRechat(true);
    }

    void DialogueResults::endRechatChain(const std::string& argChain) {
        // The chain is read under the Rechat lock; the reset takes that lock itself, so it runs after this one.
        {
            std::lock_guard lock(rechatMutex);
            const auto& exchange = exchanges.front();
            if (argChain.empty() || !exchange || exchange->chain != argChain) {
                return;
            }
        }
        spdlog::info("rechat_ended reason=end_conversation chain={}", argChain);
        resetRechat(true, true);
    }

    void DialogueResults::onObjectChanged(RE::FormID argReference, RE::FormID argBase) {
        // Same rule as an object NPC's direct reply (ObjectNpcs::onObjectChanged): its exact reference leaving, or any
        // container change of its base. Matched by plain IDs; the reset runs on the game thread, for this exchange only.
        // A base match alone may be another copy (an NPC eating the same food), so it ends the exchange only when the
        // member itself is gone.
        if (!rechatHasObject.load()) {
            return;
        }
        RE::FormID  reference = 0;
        std::string memberRid;
        bool        exact = false;
        std::string chain;
        std::string sessionId;
        {
            std::lock_guard lock(rechatMutex);
            const auto& exchange = exchanges.front();
            if (!exchange) {
                return;
            }
            for (const auto& [rid, member] : exchange->audience) {
                if (member.object && ((argReference != 0 && argReference == member.formId) || (argBase != 0 && argBase == member.base))) {
                    reference = member.formId;
                    memberRid = rid;
                    exact = argReference != 0 && argReference == member.formId;
                    break;
                }
            }
            if (reference == 0) {
                return;
            }
            chain = exchange->chain;
            sessionId = exchange->session.sessionId;
        }
        if (exact) {
            SpeakerManager::get().stopSpeaker(reference);
        }
        if (const auto* tasks = SKSE::GetTaskInterface()) {
            GameTask::add(tasks, [reference, memberRid, exact, chain, sessionId]() {
                {
                    std::lock_guard lock(rechatMutex);
                    const auto& exchange = exchanges.front();
                    if (!exchange || exchange->chain != chain || exchange->session.sessionId != sessionId) {
                        return;
                    }
                    if (!exact && currentRechatVoice(*exchange, memberRid)) {
                        return;
                    }
                }
                if (!exact) {
                    SpeakerManager::get().stopSpeaker(reference);
                }
                spdlog::info("rechat_ended reason=object_changed reference={:08X} chain={}", reference, chain);
                resetRechat(true, true);
            });
        }
    }

    std::string_view DialogueResults::rechatMode() {
        // The new protocol lets the server choose the order and decline further turns.
        return ServerHandshake::get().conversations().enabled ? "random" : "off";
    }

    std::uint64_t DialogueResults::holdOlderReplies() {
        // An interruption closes the previous exchange before its cancellation is queued.
        resetRechat(false, true);
        return ++repliesHeld;
    }

    void DialogueResults::beginRechat(nlohmann::json& argRequest, const LoadSession& argSession, RE::Actor* argResponder,
        const std::map<std::string, std::uint64_t>& argGroup, std::optional<std::uint64_t> argNarrationV2Generation,
        const ObjectNpcPresence* argObjectResponder) {
        // Capture stable handles only on the main thread. Ordinary dialogue still proceeds on failure.
        resetRechat(false, argRequest.contains("multichat"));
        // Actor requests already consumed the one-line choice. Object requests bypass that step.
        const auto speech = argObjectResponder ? std::string(PlayerLineDelivery::speechMode()) :
            text(argRequest.at("dialogue"), PlayerLineDelivery::SPEECH_MODE_FIELD);
        if (argObjectResponder && (speech == "whisper" || speech == "close")) {
            PlayerLineDelivery::setSpeechMode("normal");
            ChatView::showLineDelivery();
        }
        const auto mode = rechatMode();
        if (mode == "off" || speech == "whisper") {
            return;
        }
        const auto chainId = text(argRequest, "chain_id");
        const auto sessionId = argSession.sessionId;
        const bool responderGiven = argResponder || argObjectResponder;
        if (!responderGiven || !ActorCondition::onMainThread() || !LoadEpoch::matches(argSession)) {
            spdlog::info("rechat_not_started reason={} {}", !responderGiven ? "no_responder" : !LoadEpoch::matches(argSession) ? "load" : "thread",
                turnIds({}, chainId, sessionId));
            return;
        }
        // The root request then carries no Rechat fields, so the server never asks for a follow-up.
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (rechatHeldBySneaking(player)) {
            spdlog::info("rechat_not_started reason=player_sneaking {}", turnIds({}, chainId, sessionId));
            return;
        }
        RechatExchange fresh;
        if (speech == "close") {
            // Match close targeting even when the player's settings allow Rechat while sneaking.
            fresh.closeRange = DialogueRequests::MAX_LISTENER_DISTANCE * (player && player->IsSneaking() ? 0.1f : 0.2f);
        }
        fresh.session = argSession;
        fresh.narrationV2Generation = argNarrationV2Generation;
        fresh.chain = text(argRequest, "chain_id");
        if (argRequest.contains("multichat")) {
            fresh.conversationId = text(argRequest, "conversation_id");
        }
        fresh.responder = argResponder ? ReferenceResolver::toRid(argResponder->GetFormID()) : argObjectResponder->rid;
        fresh.maxTurns = static_cast<unsigned>(ServerHandshake::get().conversations().maxTurns);
        fresh.gamets = argRequest.value("gamets", std::int64_t{0});
        fresh.gametm = argRequest.value("gametm", std::int64_t{0});
        fresh.place = playerPlace();
        // No same-cell test against the responder: it is not reliable "in the wild", where nearby
        // actors can be in adjacent exterior cells. Hearing distance is checked when lines play.
        const auto capture = [&](RE::Actor* actor) {
            if (!actor || actor->GetFormID() == SpeechLine::PLAYER_ID || actor->IsDead() || actor->IsDeleted() || actor->IsDisabled() ||
                !actor->Is3DLoaded() || !actor->GetParentCell() || restingForRechat(actor)) {
                return;
            }
            if (fresh.closeRange && (!player || !(player->GetPosition().GetDistance(actor->GetPosition()) <= *fresh.closeRange))) {
                return;
            }
            const auto id = actor->GetFormID();
            const auto rid = ReferenceResolver::toRid(id);
            const auto agent = AgentRegistry::get().find(rid);
            RE::ActorHandle handle(actor);
            if (handle && agent && agent->active && agent->state == Agent::State::MANAGED && agent->characterId > 0 &&
                agent->sessionId == argSession.sessionId && !agent->requestId.empty()) {
                fresh.audience.try_emplace(rid, RechatActor{id, handle, agent->characterId, agent->requestId});
            }
        };
        // An object NPC present now (ObjectNpcs) joins by the same registration rules, keyed by its reference.
        const auto captureObject = [&](const ObjectNpcPresence& argObject) {
            if (fresh.closeRange && !(argObject.distance <= *fresh.closeRange)) {
                return;
            }
            const auto agent = AgentRegistry::get().find(argObject.rid);
            if (agent && agent->active && agent->state == Agent::State::MANAGED && agent->characterId > 0 &&
                agent->sessionId == argSession.sessionId && !agent->requestId.empty()) {
                fresh.audience.try_emplace(argObject.rid, RechatActor{argObject.reference, {}, agent->characterId, agent->requestId, true, argObject.base});
            }
        };
        if (argResponder) {
            capture(argResponder);
        } else {
            captureObject(*argObjectResponder);
        }
        // Group members go in before the other present actors, so the audience limit never leaves one out.
        // Only the members present in actors.present are captured; the audience stays a truthful hearing list.
        for (const auto& row : argRequest["actors"]["present"]) {
            const auto rid = text(row, "rid");
            const auto id = formId(rid);
            if (id != 0 && argGroup.contains(rid)) {
                capture(RE::TESForm::LookupByID<RE::Actor>(id));
            }
        }
        // actors.present lists object NPCs within listening range too; one is captured only while it is still present.
        const auto objects = ObjectNpcs::around(Config::get().listenDistance);
        for (const auto& row : argRequest["actors"]["present"]) {
            if (fresh.audience.size() >= MAX_RECHAT_AUDIENCE) {
                break;
            }
            const auto rid = text(row, "rid");
            const auto id = formId(rid);
            if (id == 0) {
                continue;
            }
            if (auto* actor = RE::TESForm::LookupByID<RE::Actor>(id)) {
                capture(actor);
            } else if (const auto object = std::ranges::find(objects, rid, &ObjectNpcPresence::rid); object != objects.end()) {
                captureObject(*object);
            }
        }
        if (!fresh.audience.contains(fresh.responder) || fresh.audience.size() < 2) {
            spdlog::info("rechat_not_started reason={} audience={} {}", fresh.audience.contains(fresh.responder) ? "audience_too_small" : "responder_not_managed",
                fresh.audience.size(), turnIds({}, chainId, sessionId));
            return;
        }
        // Only an empty selection allows nearby hearers to follow up.
        auto roster = nlohmann::json::array();
        if (!argGroup.empty()) {
            for (const auto& [rid, joined] : argGroup) {
                if (fresh.audience.contains(rid)) {
                    fresh.roster.emplace(rid, joined);
                }
            }
            if (fresh.roster.size() < 2) {
                // The first reply still plays, but no other selected member can answer.
                return;
            } else if (!fresh.roster.contains(fresh.responder)) {
                spdlog::info("rechat_not_started reason=responder_not_in_group members={} {}", fresh.roster.size(), turnIds({}, chainId, sessionId));
                return;
            }
            for (const auto& [rid, joined] : fresh.roster) {
                roster.push_back({{"rid", rid}, {"character_id", fresh.audience.at(rid).characterId}});
            }
        }
        auto audience = nlohmann::json::array();
        for (const auto& [rid, identity] : fresh.audience) {
            audience.push_back({{"rid", rid}, {"character_id", identity.characterId}});
        }
        std::lock_guard lock(rechatMutex);
        if (LoadEpoch::matches(argSession)) {
            // An older server refuses Group and Random with 400; without chat_delivery_extras they go as Conversational.
            std::string sentMode(mode);
            if ((mode == "group" || mode == "random") && !ServerHandshake::get().chatDeliveryExtras()) {
                spdlog::info("rechat_mode_downgraded mode={} sent=conversational reason=server_capability", mode);
                sentMode = "conversational";
            }
            argRequest["rechat_mode"] = sentMode;
            argRequest["conversation_settings"] = true;
            argRequest["rechat_audience"] = std::move(audience);
            argRequest["rechat_max_turns"] = fresh.maxTurns;
            // This plugin accepts reply lines before their count is known. The server applies it to the
            // follow-ups too; an older server ignores it and still sends counted lines.
            argRequest["rechat_streaming"] = true;
            // This plugin can report when a whole reply was played, so the server may choose the next speaker only
            // then. The server answers on every reply line (result.rechat.completion); an older server ignores it.
            argRequest["rechat_completion"] = true;
            if (!roster.empty()) {
                argRequest["rechat_roster"] = std::move(roster);
            }
            // A chain that starts a new exchange is live again, so its replies are matched as usual.
            std::erase_if(endedRechatChains, [&](const EndedRechatChain& argEnded) {
                return argEnded.chain == fresh.chain && argEnded.sessionId == fresh.session.sessionId;
            });
            rechatHasObject = std::ranges::any_of(fresh.audience, [](const auto& argMember) { return argMember.second.object; });
            exchanges.front() = std::make_shared<RechatExchange>(std::move(fresh));
        }
    }

    void DialogueResults::onInputPoll() {
        // Existing input-poll callback, accepting an empty batch when delivered. No engine work off-main.
        if (!ActorCondition::onMainThread()) {
            return;
        }
        pollRechat();
    }

    void DialogueResults::pollNarratorWait() {
        // One atomic load per tick while no follow-up waits on the narrator.
        if (!rechatNarratorWaiting.load() || rechatMode() == "off" || !ActorCondition::onMainThread()) {
            return;
        }
        pollRechat();
    }

    // Close a stalled root without clearing unrelated scenes or a narrator's live checkpoint.
    bool ConversationRegistry::releaseIdleExchange(const std::string& argConversation) {
        std::lock_guard lock(rechatMutex);
        const auto& exchange = exchanges.front();
        if (!exchange || exchange->conversationId != argConversation) {
            return true;
        }
        if (exchange->line || exchange->completedLine || exchange->pendingParent || exchange->narratorHold) {
            return false;
        }
        dropRechatActionOffers(exchange);
        closeServerRechat(exchange);
        clearRechat(exchange);
        return true;
    }

    // Reserve the channel before transport. A refusal can release only the exact chain that asked.
    bool ConversationRegistry::startBackground(const LoadSession& argSession, const Conversation& argGroup, std::size_t argChannel) {
        const auto policy = ServerHandshake::get().conversations();
        if (!policy.enabled || !argChannel || argChannel >= exchanges.size() || argChannel >= SpeakerManager::queueCount() ||
            !LoadEpoch::matches(argSession) || argGroup.group.size() < 2) {
            return false;
        }
        auto exchange = std::make_shared<RechatExchange>();
        exchange->channel = argChannel;
        exchange->turnChannel = argChannel;
        exchange->session = argSession;
        exchange->chain = argGroup.rootChain;
        exchange->conversationId = argGroup.id;
        exchange->responder = argGroup.group.front().rid;
        exchange->maxTurns = static_cast<unsigned>(policy.maxTurns);
        exchange->gamets = SaveState::currentGamets();
        exchange->gametm = ContextEvents::currentGametm();
        exchange->place = playerPlace();
        auto members = nlohmann::json::array();
        for (const auto& member : argGroup.group) {
            exchange->audience.emplace(member.rid, RechatActor{member.formId, member.handle, member.characterId, member.registration});
            exchange->roster.emplace(member.rid, member.joined);
            members.push_back({{"rid", member.rid}, {"character_id", member.characterId}});
        }
        nlohmann::json body = {{"type", "dialogue.background"}, {"playthrough_id", argSession.playthroughId},
            {"session_id", argSession.sessionId}, {"chain_id", exchange->chain}, {"conversation_id", argGroup.id},
            {"gamets", exchange->gamets}, {"gametm", exchange->gametm}, {"members", std::move(members)}, {"opener", exchange->responder}};
        std::lock_guard lock(rechatMutex);
        if (exchanges[argChannel] || !LoadEpoch::matches(argSession)) {
            return false;
        }
        exchanges[argChannel] = exchange;
        const auto accepted = [chain = exchange->chain](const ApiResponse& argResponse) {
            if (argResponse.status != 202 || argResponse.withdrawn) {
                std::lock_guard guard(rechatMutex);
                const auto current = findExchange(chain);
                if (current) {
                    spdlog::info("background_refused chain={} status={}", chain, argResponse.status);
                    closeServerRechat(current);
                    clearRechat(current);
                }
            }
        };
        if (!ApiClient::get().post(DialogueRequests::REQUEST_PATH, std::move(body), accepted, argSession.localEpoch,
                [active = exchange->active]() { return active->load(); })) {
            clearRechat(exchange);
            return false;
        }
        spdlog::info("background_open channel={} chain={} conversation_id={}", argChannel, exchange->chain, argGroup.id);
        return true;
    }

    // The game thread owns the roster. A reply callback can already have ended this exchange.
    bool ConversationRegistry::maintainBackground(const Conversation& argGroup, std::size_t argChannel, bool argEligible) {
        std::lock_guard lock(rechatMutex);
        const auto& exchange = exchanges.at(argChannel);
        if (!exchange || exchange->chain != argGroup.rootChain) {
            return false;
        }
        if (!argEligible || !LoadEpoch::matches(exchange->session) || exchange->place != playerPlace() ||
            !stillJoined(*exchange, exchange->responder) ||
            (RechatClock::now() >= exchange->expires && !exchange->line)) {
            closeServerRechat(exchange);
            clearRechat(exchange);
            return false;
        }
        return true;
    }

    void DialogueResults::pollRechat() {
        for (std::size_t channel = 0; channel < exchanges.size(); ++channel) {
            pollExchange(channel);
        }
    }

    // The narrator gate may unlock while polling the player's exchange. Recheck each slot independently.
    void DialogueResults::pollExchange(std::size_t argChannel) {
        std::unique_lock lock(rechatMutex);
        const auto& exchange = exchanges[argChannel];
        const auto now = RechatClock::now();
        if (!exchange) {
            return;
        }
        if (!LoadEpoch::matches(exchange->session) || !ServerHandshake::get().conversations().enabled) {
            // The load changed under this exchange. Its sleep offers belong to the previous game.
            dropRechatActionOffers(exchange);
            closeServerRechat(exchange);
            clearRechat(exchange);
            return;
        }
        // Opening Chat pauses the game before a target is known. Keep unrelated voices and their
        // pending turns alive. Revalidate the cast after unpausing, before starting any new audio.
        if (argChannel) {
            auto* ui = RE::UI::GetSingleton();
            exchange->menuPaused = ui && ui->GameIsPaused();
            if (exchange->menuPaused) {
                if (exchange->line) {
                    exchange->line->sampled = now;
                    rechatReady.notify_all();
                }
                return;
            }
        }
        sampleRechat(*exchange, now);
        if (exchange->completedLine) {
            reportRechatCompletion(exchange);
            return;
        }
        if (!exchange->pendingParent) {
            return;
        }
        // With a random narrator armed, the follow-up first waits for its turn's output proof and is offered once to a
        // private narrator line, which may park it (see gateNarratorTurn); the lock may be released meanwhile.
        if (argChannel == 0) {
            if (!gateNarratorTurn(lock, now)) {
                return;
            }
            rechatNarratorWaiting = false;
        }
        const auto parent = std::move(exchange->pendingParent);
        const auto responder = currentRechatVoice(*exchange, exchange->pendingResponder);
        const auto speaker = currentRechatVoice(*exchange, parent->speaker);
        auto* ui = RE::UI::GetSingleton();
        auto* player = RE::PlayerCharacter::GetSingleton();
        // No player/speaker same-cell test: it is not reliable "in the wild" (adjacent exterior cells).
        // A pause or the last allowed turn ends further speech and leaves admitted offers stored.
        // A missing actor, a hearing failure, or a changed ordinal is an unsafe break.
        const bool paused = ui && ui->GameIsPaused() && (argChannel || !ChatView::holdsChatPause());
        const bool unsafeFollowUp = !ui || !player || !speaker || !canHear(*exchange, speaker, responder) || parent->ordinal != exchange->ordinal ||
            DirectorSceneRequest::reservedForScene(exchange->pendingResponder);
        if (paused || unsafeFollowUp || exchange->isLastTurn(parent->ordinal)) {
            if (unsafeFollowUp) {
                dropRechatActionOffers(exchange);
            }
            closeServerRechat(exchange);
            clearRechat(exchange);
            return;
        }
        // In a group conversation the responder must still be the member captured with the chain: one who
        // left or was removed was dropped from the group, and choosing it again starts a new joining that
        // counts from the next line only, so a departure narrows who may answer and the exchange ends here.
        const auto member = exchange->roster.find(exchange->pendingResponder);
        if (!exchange->roster.empty() &&
            (member == exchange->roster.end() || !stillJoined(*exchange, member->first))) {
            spdlog::info("rechat_ended reason=group_member_left rid={} ordinal={} {}", exchange->pendingResponder, parent->ordinal,
                turnIds(parent->request, parent->chain, parent->session.sessionId));
            // The responder left the captured group. The chain's sleep offers are dropped with it.
            dropRechatActionOffers(exchange);
            closeServerRechat(exchange);
            clearRechat(exchange);
            return;
        }
        // A player who starts sneaking mid-exchange ends it here: no further dialogue.rechat is sent.
        // The exchange is not cleared, so the line that is playing is not cut; its last segment closes it.
        if (rechatHeldBySneaking(player)) {
            spdlog::info("rechat_ended reason=player_sneaking ordinal={} {}", parent->ordinal,
                turnIds(parent->request, parent->chain, parent->session.sessionId));
            // Sneaking stops the exchange. Drop the offers now, including when a line is still playing.
            dropRechatActionOffers(exchange);
            closeServerRechat(exchange);
            exchange->stopped = true;
            if (!exchange->line) {
                clearRechat(exchange);
            }
            return;
        }
        const auto chain = exchange->chain;
        const auto epoch = exchange->session.localEpoch;
        exchange->responder = std::move(exchange->pendingResponder);
        exchange->priorSpeaker = parent->speaker;
        ++exchange->ordinal;
        exchange->expires = now + std::chrono::seconds(90);
        exchange->provenSegments = 0;
        exchange->turnProof.reset();
        exchange->narratorSettleSince.reset();
        exchange->narratorWaitSince.reset();
        exchange->turnRequest.clear();
        exchange->turnHearers.clear();
        // Freeze the next audience after validating the chosen responder against the previous one.
        // New joinings cannot answer until a receipt proves they heard this turn.
        auto members = nlohmann::json::array();
        if (!exchange->roster.empty()) {
            const auto& current = ConversationRegistry::members(argChannel);
            std::map<std::string, RechatActor> audience;
            exchange->roster.clear();
            for (const auto& member : current) {
                // A group refresh must not put distant members back into a close exchange.
                if (exchange->closeRange && !exchange->audience.contains(member.rid)) {
                    continue;
                }
                audience.emplace(member.rid, RechatActor{member.formId, member.handle, member.characterId, member.registration});
                exchange->roster.emplace(member.rid, member.joined);
                members.push_back({{"rid", member.rid}, {"character_id", member.characterId}});
            }
            if (audience.size() < 2) {
                closeServerRechat(exchange);
                clearRechat(exchange);
                return;
            }
            exchange->audience = std::move(audience);
        }
        const auto& actor = exchange->audience.at(exchange->responder);
        // Read once, so the responder's voice state carries exactly the request's game times.
        const auto gamets = SaveState::currentGamets();
        const auto gametm = ContextEvents::currentGametm();
        nlohmann::json body = {{"type", "dialogue.rechat"}, {"playthrough_id", exchange->session.playthroughId},
            {"session_id", exchange->session.sessionId}, {"chain_id", chain}, {"parent_request_id", parent->request},
            {"responder_rid", exchange->responder}, {"responder_character_id", actor.characterId},
            {"gamets", gamets}, {"gametm", gametm}};
        if (!members.empty()) {
            body["members"] = std::move(members);
        }
        // An object NPC responder has no actor: nothing below is read from one for it, and it is offered no action.
        auto* responderActor = responder.actor.get();
        // The responder was pinned above; its state is read only when this poll runs on the main thread
        // (an SKSE task may not), and older servers ignore the key.
        if (auto state = responderActor ? DialogueRequests::voiceState(responderActor, exchange->session, chain, gamets, gametm) : nlohmann::json();
            !state.is_null() && state["owner_rid"] == exchange->responder) {
            body["responder_voice_state"] = std::move(state);
        }
        // What the responder can see from its own eyes, for its reply (main thread only, like the voice state).
        if (auto perception = responderActor ? NpcPerception::get().forReply(responderActor) : std::nullopt;
            perception && (*perception)["owner_rid"] == exchange->responder) {
            body["npc_perception"] = std::move(*perception);
        }
        // The scene around the responder now: location, actors, the player's look, and the responder's state,
        // equipped items and condition.
        if (auto scene = responderActor ? SceneObservation::forUnpromptedLine({responderActor}) : nlohmann::json(); !scene.is_null()) {
            body[SceneObservation::FIELD] = std::move(scene);
        }
        // A follow-up carries both v2 flags only while both capabilities still return the root's
        // generation. A change removes both flags and the checkpoint together. The checkpoint is read now.
        ApiClient::PrepareBody prepareNarration;
        if (exchange->narrationV2Generation) {
            const auto expected = *exchange->narrationV2Generation;
            const auto partsNow = ServerHandshake::get().inlineNarrationPartsGeneration();
            const auto receiptsNow = ServerHandshake::get().inlineNarrationPartReceiptsGeneration();
            if (partsNow && receiptsNow && *partsNow == expected && *receiptsNow == expected) {
                body["inline_narration_parts"] = true;
                body["inline_narration_part_receipts"] = true;
                if (const auto checkpoint = DialogueResults::inlineNarrationCheckpoint(exchange->session)) {
                    body["inline_narration_checkpoint"] = *checkpoint;
                }
            }
            prepareNarration = [expected](nlohmann::json& argBody) {
                const auto parts = ServerHandshake::get().inlineNarrationPartsGeneration();
                const auto receipts = ServerHandshake::get().inlineNarrationPartReceiptsGeneration();
                if (parts && receipts && *parts == expected && *receipts == expected) {
                    return;
                }
                if (!argBody.contains("inline_narration_parts") && !argBody.contains("inline_narration_part_receipts") &&
                    !argBody.contains("inline_narration_checkpoint")) {
                    return;
                }
                argBody.erase("inline_narration_parts");
                argBody.erase("inline_narration_part_receipts");
                argBody.erase("inline_narration_checkpoint");
                spdlog::info("inline_narration_part_receipts_dropped reason=server_capability_changed");
            };
        }
        // Each action reserves a ticket for this exact responder and parent. Recheck both just
        // before sending. The receipt flag survives while either action still has a live ticket.
        const std::string parentRequest = parent->request;
        bool sleepOffered = false;
        bool toastOffered = false;
        bool endOffered = false;
        bool seatOffered = false;
        // Equip, remove, consume, give item and pick up item use the direct-line offers of their own classes, captured
        // for this responder on the same chain. The lists they freeze go on the body as on a direct line.
        bool equipOffered = false;
        bool removeOffered = false;
        bool consumeOffered = false;
        bool giveOffered = false;
        bool pickUpOffered = false;
        std::optional<std::uint64_t> actionGeneration;
        if (!argChannel && ActorCondition::onMainThread() && responderActor) {
            offerBardPerformance(body, *responderActor);
            actionGeneration = ServerHandshake::get().actionReceiptsGeneration();
            if (actionGeneration) {
                const auto sleepNow = ServerHandshake::get().sleepOrdersGeneration();
                const auto toastNow = ServerHandshake::get().toastGeneration();
                sleepOffered = sleepNow == actionGeneration &&
                    CompanionOrders::get().offerRechatSleep(*responderActor, exchange->session, chain, parentRequest, actor.characterId, *actionGeneration);
                toastOffered = toastNow == actionGeneration &&
                    Toast::get().offerRechat(*responderActor, exchange->session, chain, parentRequest, actor.characterId, *actionGeneration);
                // The responder may also end its own part of the conversation (a server without it drops the flag).
                endOffered = ServerHandshake::get().endConversationGeneration() == actionGeneration &&
                    EndConversation::get().offerRechat(*responderActor, exchange->session, chain, *actionGeneration);
                // Sit on a free seat nearby, through the same order slots as a direct Sit.
                seatOffered = CompanionOrders::get().offerRechatSeat(*responderActor, exchange->session, chain, parentRequest, actor.characterId,
                    *actionGeneration);
                const auto live = [&](std::optional<std::uint64_t> argNow) { return argNow && argNow == actionGeneration; };
                const auto& handshake = ServerHandshake::get();
                const bool inventoryActions = live(handshake.equipGearGeneration()) || live(handshake.removeGearGeneration()) ||
                    live(handshake.consumeGeneration()) || live(handshake.giveItemToGeneration());
                nlohmann::json inventory = inventoryActions ? DialogueRequests::listenerInventory(responderActor) : nlohmann::json();
                if (inventory.is_object()) {
                    equipOffered = live(handshake.equipGearGeneration()) &&
                        EquipGear::get().offer(*responderActor, exchange->session, chain, *actionGeneration, inventory);
                    removeOffered = live(handshake.removeGearGeneration()) &&
                        EquipGear::remover().offer(*responderActor, exchange->session, chain, *actionGeneration, inventory);
                    consumeOffered = live(handshake.consumeGeneration()) &&
                        ConsumeItem::get().offer(*responderActor, exchange->session, chain, *actionGeneration, inventory);
                    nlohmann::json recipients = nlohmann::json::array();
                    nlohmann::json stacks = nlohmann::json::array();
                    giveOffered = live(handshake.giveItemToGeneration()) &&
                        GiveItemTo::get().offer(*responderActor, exchange->session, chain, *actionGeneration, inventory, recipients, stacks);
                    if (giveOffered) {
                        body[GiveItemTo::RECIPIENTS] = std::move(recipients);
                        body[GiveItemTo::STACKS] = std::move(stacks);
                    }
                    if (equipOffered || removeOffered || consumeOffered) {
                        body["listener_inventory"] = std::move(inventory);
                    }
                }
                nlohmann::json targets;
                pickUpOffered = live(handshake.pickUpItemGeneration()) &&
                    PickUpItem::get().offer(*responderActor, exchange->session, chain, *actionGeneration, targets);
                if (pickUpOffered) {
                    body[PickUpItem::TARGETS] = std::move(targets);
                }
                // Each captured offer stays live for this chain while the continuation's flag is out, as noteDirectLine
                // does for a direct line. An offer not made here leaves the direct line's own capture alone.
                if (equipOffered) {
                    EquipGear::get().noteDirectLine(chain, actionGeneration);
                }
                if (removeOffered) {
                    EquipGear::remover().noteDirectLine(chain, actionGeneration);
                }
                if (consumeOffered) {
                    ConsumeItem::get().noteDirectLine(chain, actionGeneration);
                }
                if (giveOffered) {
                    GiveItemTo::get().noteDirectLine(chain, actionGeneration);
                }
                if (pickUpOffered) {
                    PickUpItem::get().noteDirectLine(chain, actionGeneration);
                }
            }
        }
        if (sleepOffered) {
            body[CompanionOrders::SLEEP_CAPABILITY] = 1;
        }
        if (toastOffered) {
            body[Toast::CAPABILITY] = 1;
        }
        if (endOffered) {
            body[EndConversation::CAPABILITY] = 1;
        }
        if (seatOffered) {
            body[CompanionOrders::SEAT_CAPABILITY] = 1;
        }
        if (equipOffered) {
            body[EquipGear::CAPABILITY] = 1;
        }
        if (removeOffered) {
            body[EquipGear::REMOVE] = 1;
        }
        if (consumeOffered) {
            body[ConsumeItem::CAPABILITY] = 1;
        }
        if (giveOffered) {
            body[GiveItemTo::CAPABILITY] = 1;
        }
        if (pickUpOffered) {
            body[PickUpItem::CAPABILITY] = 1;
        }
        const bool listedOffered = equipOffered || removeOffered || consumeOffered || giveOffered || pickUpOffered;
        if (sleepOffered || toastOffered || endOffered || seatOffered || listedOffered) {
            body[ActionReceipts::CAPABILITY] = 1;
            const auto generation = *actionGeneration;
            auto narration = std::move(prepareNarration);
            prepareNarration = [narration = std::move(narration), generation, chain, parentRequest, sleepOffered, toastOffered, endOffered,
                                   seatOffered, equipOffered, removeOffered, consumeOffered, giveOffered, pickUpOffered](
                                   nlohmann::json& argBody) {
                if (narration) {
                    narration(argBody);
                }
                const bool receiptsLive = ServerHandshake::get().actionReceiptsGeneration() == generation;
                const bool sleepLive = sleepOffered && receiptsLive && ServerHandshake::get().sleepOrdersGeneration() == generation &&
                    CompanionOrders::get().rechatSleepPending(chain, parentRequest, generation);
                const bool toastLive = toastOffered && receiptsLive && ServerHandshake::get().toastGeneration() == generation &&
                    Toast::get().rechatPending(chain, parentRequest, generation);
                if (sleepOffered && !sleepLive) {
                    argBody.erase(CompanionOrders::SLEEP_CAPABILITY);
                    CompanionOrders::get().withdrawRechatSleep(chain, parentRequest);
                }
                if (toastOffered && !toastLive) {
                    argBody.erase(Toast::CAPABILITY);
                    Toast::get().withdrawRechat(chain, parentRequest);
                }
                const bool endLive = endOffered && receiptsLive && ServerHandshake::get().endConversationGeneration() == generation &&
                    EndConversation::get().rechatLive(chain, generation);
                if (endOffered && !endLive) {
                    argBody.erase(EndConversation::CAPABILITY);
                }
                const bool seatLive = seatOffered && receiptsLive && CompanionOrders::get().rechatSleepPending(chain, parentRequest, generation, true);
                if (seatOffered && !seatLive) {
                    // The stale Sit offer ages out; withdrawing here would also drop a live Sleep offer of this parent.
                    argBody.erase(CompanionOrders::SEAT_CAPABILITY);
                }
                // A changed capability generation drops that action's flag and list, as on a direct line.
                const auto& handshake = ServerHandshake::get();
                const auto keep = [&](bool argOffered, std::optional<std::uint64_t> argNow, const char* argFlag) {
                    const bool kept = argOffered && receiptsLive && argNow == generation;
                    if (argOffered && !kept) {
                        argBody.erase(argFlag);
                        spdlog::info("rechat_{}_dropped reason=server_capability_changed", argFlag);
                    }
                    return kept;
                };
                const bool equipLive = keep(equipOffered, handshake.equipGearGeneration(), EquipGear::CAPABILITY);
                const bool removeLive = keep(removeOffered, handshake.removeGearGeneration(), EquipGear::REMOVE);
                const bool consumeLive = keep(consumeOffered, handshake.consumeGeneration(), ConsumeItem::CAPABILITY);
                const bool giveLive = keep(giveOffered, handshake.giveItemToGeneration(), GiveItemTo::CAPABILITY);
                const bool pickUpLive = keep(pickUpOffered, handshake.pickUpItemGeneration(), PickUpItem::CAPABILITY);
                if (!equipLive && !removeLive && !consumeLive) {
                    argBody.erase("listener_inventory");
                }
                if (!giveLive) {
                    argBody.erase(GiveItemTo::RECIPIENTS);
                    argBody.erase(GiveItemTo::STACKS);
                }
                if (!pickUpLive) {
                    argBody.erase(PickUpItem::TARGETS);
                }
                const bool listedLive = equipLive || removeLive || consumeLive || giveLive || pickUpLive;
                if (!sleepLive && !toastLive && !endLive && !seatLive && !listedLive) {
                    argBody.erase(ActionReceipts::CAPABILITY);
                }
            };
        }
        if (!ApiClient::get().post(DialogueRequests::REQUEST_PATH, std::move(body), [chain, parentRequest](const ApiResponse& response) {
                if (response.withdrawn || response.status != 202) {
                    std::lock_guard guard(rechatMutex);
                    // This continuation was not admitted. Earlier admitted parents on the chain stay.
                    CompanionOrders::get().withdrawRechatSleep(chain, parentRequest);
                    Toast::get().withdrawRechat(chain, parentRequest);
                    const auto live = findExchange(chain);
                    if (live && live->chain == chain) {
                        closeServerRechat(live);
                        clearRechat(live);
                    }
                }
            }, epoch, [active = exchange->active]() { return active->load(); }, std::move(prepareNarration))) {
            CompanionOrders::get().withdrawRechatSleep(chain, parentRequest);
            Toast::get().withdrawRechat(chain, parentRequest);
            closeServerRechat(exchange);
            clearRechat(exchange);
        }
    }

    void DialogueResults::onMessageAvailable(const nlohmann::json& argFrame) {
        // The message is fetched in order with the other API requests; the server delivers it once. A
        // two-step reply's resolved action is announced as its own type, dialogue.action.
        const auto messageType = text(argFrame, "message_type");
        if (messageType == DirectorSceneRequest::REQUEST_TYPE || messageType == DirectorSceneRequest::LINE_TYPE) {
            const auto sceneId = argFrame.find("message_id");
            if (sceneId == argFrame.end() || !sceneId->is_number_integer()) {
                spdlog::warn("director_scene_message_ignored reason=no_message_id");
                return;
            }
            const auto sceneMessageId = sceneId->get<std::int64_t>();
            const auto sceneEpoch = LoadEpoch::ready();
            if (sceneEpoch == 0) {
                spdlog::info("director_scene_dropped message_id={} reason=game_not_ready", sceneMessageId);
                return;
            }
            const auto sceneType = std::string(messageType);
            ApiClient::get().get(
                MESSAGES_PATH + std::to_string(sceneMessageId),
                [sceneMessageId, sceneEpoch, sceneType](const ApiResponse& argResponse) {
                    if (argResponse.withdrawn || !LoadEpoch::isReady(sceneEpoch) || argResponse.status != 200 || !argResponse.body.is_object()) {
                        spdlog::info("director_scene_dropped message_id={} reason=unavailable", sceneMessageId);
                        return;
                    }
                    const auto payload = argResponse.body.find("payload");
                    if (payload == argResponse.body.end() || !payload->is_object()) {
                        spdlog::info("director_scene_dropped message_id={} reason=payload", sceneMessageId);
                        return;
                    }
                    if (sceneType == DirectorSceneRequest::LINE_TYPE) {
                        DirectorSceneRequest::onLine(sceneMessageId, sceneEpoch, *payload);
                        return;
                    }
                    DirectorSceneRequest::onPlan(sceneMessageId, sceneEpoch, *payload);
                },
                sceneEpoch);
            return;
        }
        if (messageType != "dialogue" && messageType != DialogueActions::MESSAGE_TYPE) {
            return;
        }
        const auto id = argFrame.find("message_id");
        if (id == argFrame.end() || !id->is_number_integer()) {
            spdlog::warn("dialogue_message_ignored reason=no_message_id");
            return;
        }
        const auto messageId = id->get<std::int64_t>();
        // The frame itself carries no session: it is fetched for the game ready now, and dropped while
        // none is. The fetched payload's session_id then tells whether it belongs to that session.
        const auto originEpoch = LoadEpoch::ready();
        if (originEpoch == 0) {
            spdlog::info("dialogue_message_dropped message_id={} reason=game_not_ready", messageId);
            return;
        }
        const auto microphoneEpoch = SpeakerManager::get().microphoneEpoch();
        // The fetch waits its turn among the API requests. Stage durations are not recorded.
        ApiClient::get().get(
            MESSAGES_PATH + std::to_string(messageId),
            [messageId, microphoneEpoch, originEpoch](const ApiResponse& argResponse) {
                onMessageFetched(messageId, microphoneEpoch, originEpoch, argResponse);
            },
            originEpoch);
    }

    void DialogueResults::onMessageFetched(std::int64_t argMessageId, std::uint64_t argMicrophoneEpoch, std::uint64_t argOriginEpoch,
        const ApiResponse& argResponse) {
        // 409 means pending or already delivered and 404 cancelled; the line is then not spoken. A
        // reply of a game replaced since is dropped without a report.
        if (argResponse.withdrawn || !LoadEpoch::isReady(argOriginEpoch)) {
            spdlog::info("dialogue_message_dropped message_id={} reason=game_replaced", argMessageId);
            return;
        }
        if (argResponse.status != 200 || !argResponse.body.is_object()) {
            spdlog::warn("dialogue_message_unavailable message_id={} status={} {}", argMessageId, argResponse.status, Log::answer(argResponse.body));
            return;
        }
        const auto payload = argResponse.body.find("payload");
        // A two-step reply's resolved action arrives after its lines, as its own message.
        if (payload != argResponse.body.end() && text(*payload, "type") == DialogueActions::MESSAGE_TYPE) {
            DialogueActions::get().onMessage(argMessageId, argOriginEpoch, *payload);
            return;
        }
        if (payload == argResponse.body.end() || text(*payload, "type") != "dialogue.result") {
            spdlog::warn("dialogue_message_ignored message_id={} reason=not_a_dialogue_result", argMessageId);
            return;
        }
        // The server echoes the request's session_id on every result. A result of another session (an
        // earlier load, or a server too old to echo it) is dropped before anything is spoken, shown or
        // reported, since it was asked for by a game that is no longer played.
        const auto sessionId = text(*payload, "session_id");
        if (!LoadEpoch::matches(argOriginEpoch, sessionId)) {
            spdlog::info("dialogue_message_dropped message_id={} reason=other_session session_id={}", argMessageId, sessionId);
            return;
        }
        // A player reply can arrive after a place change. Barks and comments bind their own pending chain below.
        const auto content = payload->find("result");
        const auto owner = content != payload->end() && content->is_object() ? text(*content, "kind") : std::string{};
        if (const auto id = text(*payload, "conversation_id"); !id.empty() && ConversationRegistry::enabled() &&
            owner != "combat_bark" && owner != "companion_comment" && owner != "npc_greeting") {
            bool owned = ConversationRegistry::ownsConversation(sessionId, id);
            if (!owned && owner == "npc_reply" && content->contains("rechat")) {
                std::lock_guard lock(rechatMutex);
                const auto slot = findExchange(text(*payload, "chain_id"));
                owned = slot && slot->channel && slot->session.sessionId == sessionId && slot->conversationId == id;
            }
            if (!owned) {
                spdlog::info("dialogue_message_dropped message_id={} reason=retired_conversation", argMessageId);
                return;
            }
        }
        // An ordinary npc_reply with presentation_parts is spoken as one group with one receipt. A
        // malformed list is refused and reported skipped, never falling back to result.speech or its
        // action. Book and player replies ignore the parts. Rechat multipart is admitted
        // only when this result echoes inline_narration_part_receipts as true. Without that echo a
        // direct group still plays and its receipt stays the legacy one. The check reads result in
        // place, so a legacy reply without parts copies nothing here.
        if (const auto foundResult = payload->find("result"); foundResult != payload->end() && foundResult->is_object() &&
            foundResult->contains("presentation_parts") && text(*foundResult, "kind") == "npc_reply") {
            const auto& groupResult = *foundResult;
            const auto requestId = text(*payload, "origin_request_id");
            const auto chainId = text(*payload, "chain_id");
            const bool echoed = narrationReceiptEcho(groupResult);
            const bool rechatResult = groupResult.contains("rechat");
            if (const char* legacy = presentationLegacyReason(*payload, groupResult, echoed && rechatResult)) {
                spdlog::info("presentation_parts_ignored message_id={} reason={}", argMessageId, legacy);
            } else {
                // 1. Fix the reply's own identity: its NPC, listener, request, chain and message.
                // 2. Refuse a malformed list, a missing NPC, a stale or malformed Rechat child, or a reply
                //    held by an unconfirmed cancel. A matched Rechat refusal posts its skipped receipt
                //    before it cancels. A Rechat child that carries the echo is never played as an ordinary group.
                // 3. Take an order or sale only when a valid group includes the NPC's own words, then queue
                //    the group. A grouped Rechat segment reports once, when the group ends.
                auto rechat = echoed && rechatResult ? matchRechatGroup(groupResult, chainId, requestId, sessionId, argOriginEpoch) : RechatMatchResult{};
                if (echoed && rechatResult && (rechat.match == RechatMatch::StaleChild || rechat.match == RechatMatch::Malformed)) {
                    spdlog::info("presentation_parts_refused message_id={} reason={}", argMessageId,
                        rechat.match == RechatMatch::Malformed ? "malformed_rechat" : "stale_rechat");
                    EndConversation::get().noteClosingSpeech(argMessageId, requestId, chainId, sessionId, argOriginEpoch, 0, false);
                    noteSharedReplyPlayback(argMessageId, requestId, chainId, sessionId, argOriginEpoch, 0, false);
                    reportSpoken(argMessageId, requestId, chainId, SpeechOutcome::SKIPPED, argOriginEpoch, sessionId);
                    return;
                }
                const auto refuse = [&](const char* argReason) {
                    spdlog::info("presentation_parts_refused message_id={} reason={}", argMessageId, argReason);
                    if (rechat.match != RechatMatch::Matched || !rechat.line) {
                        reportSpoken(argMessageId, requestId, chainId, SpeechOutcome::SKIPPED, argOriginEpoch, sessionId);
                        return;
                    }
                    const auto playback = rechat.line;
                    const auto* tasks = SKSE::GetTaskInterface();
                    if (!tasks) {
                        std::lock_guard lock(rechatMutex);
                        const auto exchange = findExchange(chainId);
                        if (exchange && exchange->chain == chainId && exchange->ordinal == playback->ordinal && !exchange->line) {
                            // The refused result cannot be reported. The turn is unsafe, so its offers are dropped.
                            dropRechatActionOffers(exchange);
                            closeServerRechat(exchange);
                            clearRechat(exchange);
                        }
                        return;
                    }
                    GameTask::add(tasks, [playback, argMessageId, requestId, chainId, argOriginEpoch, sessionId]() {
                        if (!LoadEpoch::matches(argOriginEpoch, sessionId)) {
                            return;
                        }
                        nlohmann::json body = {{"type", "dialogue.spoken"}, {"playthrough_id", SaveState::playthroughId()},
                            {"session_id", sessionId}, {"message_id", argMessageId}, {"request_id", requestId}, {"chain_id", chainId},
                            {"status", "skipped"}, {"gamets", SaveState::currentGamets()}, {"gametm", ContextEvents::currentGametm()}};
                        ApiClient::get().post(SPOKEN_PATH, std::move(body), nullptr, argOriginEpoch);
                        std::lock_guard lock(rechatMutex);
                        const auto exchange = findExchange(chainId);
                        if (exchange && exchange->chain == chainId && exchange->ordinal == playback->ordinal &&
                            exchange->session.sessionId == sessionId && !exchange->line) {
                            dropRechatActionOffers(exchange);
                            closeServerRechat(exchange);
                            clearRechat(exchange);
                        }
                    });
                };
                auto speakerRid = text(groupResult, "speaker_rid");
                if (speakerRid.empty()) {
                    speakerRid = text(groupResult.value("speaker", nlohmann::json::object()), "rid");
                }
                const auto speech = groupResult.value("speech", nlohmann::json::object());
                auto listenerRid = text(speech, "listener_rid");
                if (listenerRid.empty()) {
                    listenerRid = text(groupResult.value("listener", nlohmann::json::object()), "rid");
                }
                SpeechLine canonical;
                canonical.speakerId = formId(speakerRid);
                canonical.listenerId = formId(listenerRid);
                setMood(canonical, speech);
                canonical.requestId = requestId;
                canonical.chainId = chainId;
                canonical.messageId = argMessageId;
                canonical.utteranceId = "message-" + std::to_string(argMessageId);
                const auto parsed = parsePresentationParts(groupResult);
                if (parsed.state != PresentationParts::State::VALID) {
                    EndConversation::get().noteClosingSpeech(argMessageId, requestId, chainId, sessionId, argOriginEpoch, canonical.speakerId, false);
                    noteSharedReplyPlayback(argMessageId, requestId, chainId, sessionId, argOriginEpoch, canonical.speakerId, false);
                    refuse(parsed.reason ? parsed.reason : "invalid");
                    return;
                }
                if (canonical.speakerId == 0 || canonical.speakerId == SpeechLine::PLAYER_ID) {
                    EndConversation::get().noteClosingSpeech(argMessageId, requestId, chainId, sessionId, argOriginEpoch, canonical.speakerId, false);
                    noteSharedReplyPlayback(argMessageId, requestId, chainId, sessionId, argOriginEpoch, canonical.speakerId, false);
                    refuse("speaker");
                    return;
                }
                if (repliesReleased.load() < repliesHeld.load()) {
                    EndConversation::get().noteClosingSpeech(argMessageId, requestId, chainId, sessionId, argOriginEpoch, canonical.speakerId, false);
                    noteSharedReplyPlayback(argMessageId, requestId, chainId, sessionId, argOriginEpoch, canonical.speakerId, false);
                    refuse("cancel_unconfirmed");
                    return;
                }
                auto group = buildPresentationGroup(parsed.parts, canonical);
                if (payload->value("check_player_turn", false)) {
                    for (auto& part : group.parts) {
                        part.beforePresentation = playerTurnCheck(chainId);
                    }
                }
                group.microphoneEpoch = argMicrophoneEpoch;
                group.originEpoch = argOriginEpoch;
                if (rechat.match == RechatMatch::Matched && rechat.line) {
                    const auto playback = rechat.line;
                    playback->narrationReceipts = true;
                    playback->directionOnlyReply = !parsed.hasNpc && playback->segmentIndex && *playback->segmentIndex == 0 &&
                        playback->segmentCount == 1;
                    group.rechatFollowUp = playback->ordinal > 0;
                    group.rechatCheck = [playback]() { return checkRechatOutput(playback).value_or(false); };
                    group.rechatBetweenParts = [playback]() {
                        std::lock_guard lock(rechatMutex);
                        const auto exchange = findExchange(playback->chain);
                        if (exchange && exchange->line == playback && playback->phase == RechatLine::Phase::Playing) {
                            playback->betweenParts = true;
                        }
                    };
                    group.rechatActors = [playback]() {
                        requestRechatSample();
                        std::lock_guard lock(rechatMutex);
                        const auto exchange = findExchange(playback->chain);
                        return exchange && exchange->line == playback && playback->phase == RechatLine::Phase::Playing &&
                            RechatClock::now() - playback->sampled < RECHAT_PLAYBACK_FRESH && LoadEpoch::matches(exchange->session);
                    };
                    group.onEnded = [playback, argMessageId](const SpeechGroupResult& argResult) {
                        finishGroupedRechat(playback, argMessageId, argResult);
                    };
                } else {
                    group.onEnded = [argMessageId, requestId, chainId, argOriginEpoch, sessionId, echoed,
                                        feedback = text(groupResult, "action_feedback"),
                                        feedbackItem = text(groupResult, "action_feedback_item"),
                                        speakerId = canonical.speakerId](const SpeechGroupResult& argResult) {
                        const bool spoken = argResult.outcome == SpeechGroupOutcome::OUTPUT_COMPLETED ||
                            argResult.outcome == SpeechGroupOutcome::TEXT_COMPLETED;
                        EndConversation::get().noteClosingSpeech(argMessageId, requestId, chainId, sessionId, argOriginEpoch, speakerId, spoken);
                        noteSharedReplyPlayback(argMessageId, requestId, chainId, sessionId, argOriginEpoch, speakerId, spoken);
                        if (spoken) {
                            showActionFeedback(feedback, feedbackItem, speakerId, argOriginEpoch, sessionId);
                        }
                        std::optional<std::vector<SpeechOutputProof>> proofs;
                        if (echoed) {
                            proofs = argResult.partProofs;
                        }
                        reportSpoken(argMessageId, requestId, chainId, groupReceiptOutcome(argResult.outcome), argOriginEpoch, sessionId, nullptr, false,
                            std::move(proofs));
                    };
                }
                spdlog::info("dialogue_result_received message_id={} speaker={:08X} parts={} npc={} rechat={} {}", argMessageId, canonical.speakerId,
                    parsed.parts.size(), parsed.hasNpc, rechat.match == RechatMatch::Matched, turnIds(requestId, chainId, sessionId));
                // A narration-only group never carries the NPC's action. A Rechat follow-up still may not trade.
                const bool rechatChild = rechat.match == RechatMatch::Matched && rechat.line && rechat.line->ordinal > 0;
                auto batch = parsed.hasNpc && !rechatChild ? CompanionOrders::get().takeGroup(groupResult, canonical, sessionId)
                    : std::vector<CompanionOrderCommand>{};
                auto order = parsed.hasNpc ? CompanionOrders::get().takeReplyOrder(groupResult, canonical, sessionId) : std::nullopt;
                auto trade = parsed.hasNpc && !rechatChild ? ConfirmedTrading::get().takeReplyOffer(groupResult, canonical, sessionId) : std::nullopt;
                if (const auto* tasks = SKSE::GetTaskInterface()) {
                    GameTask::add(tasks, [argOriginEpoch, sessionId]() {
                        if (LoadEpoch::matches(argOriginEpoch, sessionId)) {
                            ChatView::setStatus({});
                        }
                    });
                }
                // A narrated segment waits on the same worker as its parent, including after an early handoff.
                std::size_t groupChannel = 0;
                if (rechat.match == RechatMatch::Matched) {
                    std::lock_guard lock(rechatMutex);
                    const auto exchange = findExchange(chainId);
                    if (exchange && exchange->chain == chainId) {
                        groupChannel = exchange->turnChannel;
                    }
                }
                const bool accepted = SpeakerManager::get(groupChannel).sayGroup(std::move(group));
                CompanionOrders::get().queueGroup(std::move(batch), accepted);
                if (order && accepted) {
                    CompanionOrders::get().queue(std::move(*order));
                } else if (order) {
                    spdlog::info("companion_order_rejected reason=reply_not_played chain_id={}", order->chainId);
                }
                if (trade && accepted) {
                    ConfirmedTrading::get().queue(std::move(*trade));
                } else if (trade) {
                    spdlog::info("trade_offer_rejected reason=reply_not_played chain_id={}", trade->chainId);
                }
                // The NPC's own first segment, accepted or not. A two-step sale may already be waiting on it,
                // and a narration-only group is not that segment.
                if (parsed.hasNpc) {
                    noteBoundSalePlayback(groupResult, chainId, requestId, sessionId, canonical.speakerId, rechatChild, accepted);
                    if (!rechatChild) {
                        noteSharedReplyQueued(chainId, requestId, sessionId, argOriginEpoch, canonical.speakerId, argMessageId, accepted);
                    }
                }
                return;
            }
        }
        // A free-text Interact narration is the narrator's line for one run this load receipted. It has no speaker rid.
        if (const auto early = payload->value("result", nlohmann::json::object()); text(early, "kind") == "interact_narration") {
            SpeechLine narration;
            narration.speakerId = SpeechLine::NARRATOR_ID;
            narration.listenerId = SpeechLine::PLAYER_ID;
            narration.text = text(early.value("speech", nlohmann::json::object()), "text");
            narration.audioPath = audioFile(early);
            narration.requestId = text(*payload, "origin_request_id");
            narration.chainId = text(*payload, "chain_id");
            narration.messageId = argMessageId;
            narration.microphoneEpoch = argMicrophoneEpoch;
            narration.originEpoch = argOriginEpoch;
            narration.utteranceId = "message-" + std::to_string(argMessageId);
            narration.onEnded = [argMessageId, requestId = narration.requestId, chainId = narration.chainId, argOriginEpoch, sessionId](SpeechOutcome argOutcome) {
                reportSpoken(argMessageId, requestId, chainId, argOutcome, argOriginEpoch, sessionId);
            };
            const auto message = InteractRun::deliveryMessage(*payload);
            const auto runId = message.runId;
            const bool claimed = message.bound && InteractCompositions::get().claimNarration(runId, argOriginEpoch, sessionId, argMessageId);
            spdlog::info("interact_narration_received message_id={} run_id={} claimed={} audio={}", argMessageId, Log::shown(runId), claimed,
                !narration.audioPath.empty());
            if (claimed) {
                // The run's reaction waits for this playback to end, however it ends (spoken, skipped, interrupted or failed).
                narration.onEnded = [report = narration.onEnded, runId, argOriginEpoch, sessionId, argMessageId](SpeechOutcome argOutcome) {
                    report(argOutcome);
                    InteractCompositions::get().onNarrationEnded(runId, argOriginEpoch, sessionId, argMessageId);
                };
            }
            const auto finish = narration.onEnded;
            if (!claimed || !SpeakerManager::get().say(std::move(narration))) {
                finish(SpeechOutcome::SKIPPED);
            }
            return;
        }
        auto line = toSpeechLine(*payload);
        if (!line) {
            spdlog::warn("dialogue_message_ignored message_id={} reason=no_speaker_or_text", argMessageId);
            return;
        }
        line->messageId = argMessageId;
        line->microphoneEpoch = argMicrophoneEpoch;
        line->originEpoch = argOriginEpoch;
        // Only NPC replies wait to be confirmed: the server stores the player's own line as spoken when
        // the request arrives. result.kind says which is which ("player_line" or "npc_reply"); servers
        // without it are told apart by the speaker (00000014 is the player).
        const auto result = payload->value("result", nlohmann::json::object());
        const auto kind = text(result, "kind");
        const bool isPlayerLine = kind.empty() ? line->speakerId == SpeechLine::PLAYER_ID : kind == "player_line";
        line->silentPlayerEcho = isPlayerLine && line->speakerId == SpeechLine::PLAYER_ID && line->audioPath.empty() && !line->audio;
        // Older servers do not send the flag: their silent echoes keep the short timer and do not hold the reply.
        const auto speakPlayerLines = result.find("speak_player_lines");
        line->echoHoldsReply = line->silentPlayerEcho && speakPlayerLines != result.end() && speakPlayerLines->is_boolean() &&
            speakPlayerLines->get<bool>();
        const bool playerPresentation = isPlayerLine && line->speakerId == SpeechLine::PLAYER_ID &&
            result.contains("player_presentation") && result["player_presentation"].is_object();
        if (playerPresentation) {
            line->onPresentation = [argMessageId, requestId = line->requestId, chainId = line->chainId,
                                        argOriginEpoch, sessionId](const char* outcome, bool subtitleDispatched) {
                reportSpoken(argMessageId, requestId, chainId, SpeechOutcome::SKIPPED, argOriginEpoch, sessionId,
                    outcome, subtitleDispatched);
            };
        } else if (!isPlayerLine) {
            // An NPC line reports how it ended. Latency durations are not attached. An ordinary reply said
            // to the player may also have meant a vanilla quest line; that is asked after the report.
            const bool directReply = kind == "npc_reply" && line->listenerId == SpeechLine::PLAYER_ID && !result.contains("rechat");
            line->onEnded = [argMessageId, requestId = line->requestId, chainId = line->chainId, argOriginEpoch, sessionId,
                                speakerId = line->speakerId, directReply, feedback = text(result, "action_feedback"),
                                feedbackItem = text(result, "action_feedback_item")](SpeechOutcome argOutcome) {
                const bool spoken = argOutcome == SpeechOutcome::SPOKEN || argOutcome == SpeechOutcome::OUTPUT_COMPLETED ||
                    argOutcome == SpeechOutcome::TEXT_COMPLETED;
                EndConversation::get().noteClosingSpeech(argMessageId, requestId, chainId, sessionId, argOriginEpoch, speakerId, spoken);
                noteSharedReplyPlayback(argMessageId, requestId, chainId, sessionId, argOriginEpoch, speakerId, spoken);
                if (directReply && spoken) {
                    showActionFeedback(feedback, feedbackItem, speakerId, argOriginEpoch, sessionId);
                }
                // Only a reply the server recorded as spoken can be quest evidence, so the vanilla quest
                // decision starts from the played report's own answer, never before it.
                std::function<void()> onRecorded;
                if (directReply && (argOutcome == SpeechOutcome::SPOKEN || argOutcome == SpeechOutcome::OUTPUT_COMPLETED)) {
                    onRecorded = [argMessageId, speakerId, argOriginEpoch, sessionId]() {
                        VanillaQuestDialogue::get().onReplyPlayed(argMessageId, speakerId, argOriginEpoch, sessionId);
                    };
                }
                reportSpoken(argMessageId, requestId, chainId, argOutcome, argOriginEpoch, sessionId, nullptr, false, std::nullopt,
                    std::move(onRecorded));
            };
        }
        // A bark is handled before journal, companion, rechat or ordinary reply handling can touch it. It plays
        // only when CombatBark binds it to its own outstanding request and live speaker; otherwise it is reported
        // skipped. The receipt is the ordinary one: the server ties it to the bark by the stored message.
        if (kind == "combat_bark") {
            line->utteranceId = "message-" + std::to_string(argMessageId);
            const auto report = line->onEnded;
            if (!CombatBark::get().bind(*line, result, text(*payload, "conversation_id"))) {
                if (report) {
                    report(SpeechOutcome::SKIPPED);
                }
                return;
            }
            const auto finish = line->onEnded;
            if (!SpeakerManager::get(line->extraBark ? AudioManager::EXTRA_VOICE : 0).say(std::move(*line)) && finish) {
                finish(SpeechOutcome::SKIPPED);
            }
            return;
        }
        if (result.value("journal_grounded", nlohmann::json()) == true &&
            (isPlayerLine || !DialogueRequests::bindJournalReply(*line, result))) {
            if (line->onEnded) {
                line->onEnded(SpeechOutcome::SKIPPED);
            }
            return;
        }
        if (kind == "companion_comment" && result.contains("interact_run_id")) {
            // The target's reaction to a free-text Interact run. The game did not ask for it as a companion comment, so it is
            // bound to the run instead: its own target, once, played only after that run's narration playback has ended.
            line->utteranceId = "message-" + std::to_string(argMessageId);
            const auto report = line->onEnded;
            const auto message = InteractRun::deliveryMessage(*payload);
            const auto runId = message.runId;
            const auto afterMessage = message.afterMessageId;
            const bool claimed = message.bound && runId == line->chainId &&
                InteractCompositions::get().claimReaction(runId, ReferenceResolver::toRid(line->speakerId), argOriginEpoch, sessionId, afterMessage);
            spdlog::info("interact_reaction_received message_id={} run_id={} claimed={}", argMessageId, Log::shown(runId), claimed);
            if (!claimed) {
                if (report) {
                    report(SpeechOutcome::SKIPPED);
                }
                return;
            }
            line->playbackCurrent = [argOriginEpoch, sessionId]() { return LoadEpoch::matches(argOriginEpoch, sessionId); };
            // Held until that run's narration playback has ended (or there is none), at most 120 s idle; a load,
            // disconnect or cell change drops it. Exactly one of the two closures runs.
            const auto finish = line->onEnded;
            auto held = std::make_shared<SpeechLine>(std::move(*line));
            auto play = [held, finish]() {
                if (!SpeakerManager::get().say(std::move(*held)) && finish) {
                    finish(SpeechOutcome::SKIPPED);
                }
            };
            auto drop = [finish]() {
                if (finish) {
                    finish(SpeechOutcome::SKIPPED);
                }
            };
            InteractCompositions::get().holdReaction(runId, argOriginEpoch, sessionId, afterMessage, std::move(play), std::move(drop));
            return;
        }
        // An NPC greeting is bound and played exactly like a companion comment: it holds the same single slot.
        if (kind == "companion_comment" || kind == "npc_greeting") {
            line->utteranceId = "message-" + std::to_string(argMessageId);
            const auto report = line->onEnded;
            if (!DialogueRequests::bindCompanionComment(*line, result, text(*payload, "conversation_id"))) {
                if (report) {
                    report(SpeechOutcome::SKIPPED);
                }
                return;
            }
            const auto finish = line->onEnded;
            if (!SpeakerManager::get().say(std::move(*line)) && finish) {
                finish(SpeechOutcome::SKIPPED);
            }
            return;
        }
        // A performance is not dropped when the player's turn times out while it waits; a newer player line or a
        // cancel still drops it with the other queued replies.
        if (!isPlayerLine && payload->value("check_player_turn", false) && !line->bardSong && !line->bardPerformance) {
            line->beforePresentation = playerTurnCheck(line->chainId);
        }
        std::size_t turnChannel = 0;
        const auto rechat = result.find("rechat");
        if (!isPlayerLine && rechat != result.end() && rechat->is_object()) {
            const auto ordinal = rechat->find("ordinal");
            const auto speaker = text(result, "speaker_rid");
            const auto speakerCharacter = result.find("speaker_character_id");
            // The NPC whose line this one answers. A line may now be spoken to someone else, so the
            // server names it apart; an older server only sends the line's listener.
            const auto answered = text(*rechat, "answers");
            const auto priorSpeaker = answered.empty() ? text(result.value("speech", nlohmann::json::object()), "listener_rid") : answered;
            std::shared_ptr<RechatLine> playback;
            if (ordinal != rechat->end() && ordinal->is_number_integer() && *ordinal >= 0) {
                const auto index = ordinal->get<unsigned>();
                std::lock_guard lock(rechatMutex);
                const auto exchange = findExchange(line->chainId);
                adoptRetargetedRoot(result, speaker, index, line->chainId, sessionId, argOriginEpoch);
                const bool matches = exchange && exchange->chain == line->chainId && exchange->session.sessionId == sessionId &&
                    exchange->session.localEpoch == argOriginEpoch && exchange->ordinal == index && exchange->responder == speaker &&
                    speakerCharacter != result.end() && *speakerCharacter == exchange->audience.at(speaker).characterId &&
                    (index == 0 || exchange->priorSpeaker == priorSpeaker);
                if (matches) {
                    if (index == 0) {
                        exchange->readRootLimit(*rechat);
                    }
                    line->rechatTurnCurrent = [active = exchange->active]() { return active->load(); };
                    playback = std::make_shared<RechatLine>();
                    playback->session = exchange->session;
                    playback->chain = line->chainId;
                    playback->request = line->requestId;
                    playback->speaker = speaker;
                    playback->priorSpeaker = priorSpeaker;
                    playback->ordinal = index;
                    const auto segment = result.value("segment", nlohmann::json::object());
                    const auto position = segment.find("index");
                    const auto count = segment.find("count");
                    // Only a positive whole count, with this line's index the last below it, marks the last line.
                    // A missing, null or malformed count or index leaves the line as not last.
                    if (position != segment.end() && count != segment.end() && position->is_number_integer() && count->is_number_integer() &&
                        *position >= 0 && *count > 0) {
                        playback->lastSegment = position->get<std::uint64_t>() == count->get<std::uint64_t>() - 1;
                        playback->segmentCount = count->get<std::uint64_t>();
                    }
                    if (position != segment.end() && position->is_number_integer() && *position >= 0) {
                        playback->segmentIndex = position->get<std::uint64_t>();
                    }
                    if (ConversationRegistry::enabled() && !line->audioPath.empty()) {
                        playback->remainingMs = std::make_shared<std::atomic<int>>(INT_MAX);
                        playback->interrupted = std::make_shared<std::atomic_bool>(false);
                        line->remainingMs = playback->remainingMs;
                        line->interruptedByReply = playback->interrupted;
                        if (index && SpeakerManager::extraVoiceAvailable() && playback->segmentIndex == 0 && exchange->line && exchange->line->lastSegment &&
                            exchange->line->reported && exchange->line->remainingMs && exchange->line->ordinal + 1 == index &&
                            !exchange->line->completion && !exchange->line->narrationReceipts) {
                            const auto timing = text(*rechat, "timing");
                            const auto policy = ServerHandshake::get().conversations();
                            playback->emergency = timing == "interrupt";
                            line->emergency = playback->emergency;
                            if (timing == "overlap" && policy.overlapMs > 0 &&
                                std::hash<std::string>{}(line->requestId) % 100 < static_cast<unsigned>(policy.overlap)) {
                                line->waitForOverlap = [playback](int earlyMs) { waitForOverlap(*playback, earlyMs); };
                            }
                            if (playback->emergency || line->waitForOverlap) {
                                exchange->turnChannel = exchange->turnChannel == AudioManager::EXTRA_VOICE
                                    ? exchange->channel : AudioManager::EXTRA_VOICE;
                            }
                        }
                    }
                    turnChannel = exchange->turnChannel;
                    line->backgroundConversation = exchange->channel != 0;
                    line->hideSubtitle = line->backgroundConversation;
                    // Every tracked line records its output; the speaker only stores the proof, so playback is unchanged.
                    playback->output = std::make_shared<std::atomic<SpeechOutputProof>>(SpeechOutputProof::NONE);
                    if (rechat->value("completion", nlohmann::json()) == true) {
                        playback->completion = true;
                    }
                } else if (index > 0 || rechatChainEnded(line->chainId, sessionId)) {
                    // A late root or segment of an exchange a reset ended is skipped like a stale follow-up.
                    spdlog::info("dialogue_line_skipped reason={} ordinal={} {}", index > 0 ? "stale_rechat" : "rechat_ended", index,
                        turnIds(line->requestId, line->chainId, sessionId));
                    line->onEnded(SpeechOutcome::SKIPPED);
                    return;
                }
            }
            if (playback) {
                line->rechatChild = line->backgroundConversation || playback->ordinal > 0;
                line->rechatOutputProof = playback->output;
                line->checkRechatOutput = [playback]() { return checkRechatOutput(playback); };
                // Keep the final voiced segment fresh while a Multichat reply can overlap it. Ordinary input
                // polls can be farther apart than RECHAT_WAIT. Only a follow-up stops on a failed sample.
                if (line->rechatChild || playback->completion || (playback->remainingMs && playback->lastSegment)) {
                    line->rechatActorsCurrent = [playback]() {
                        requestRechatSample();
                        std::lock_guard lock(rechatMutex);
                        const auto exchange = findExchange(playback->chain);
                        if (playback->handedOff) {
                            return exchange && exchange->chain == playback->chain && LoadEpoch::matches(playback->session);
                        }
                        return exchange && exchange->line == playback && playback->phase == RechatLine::Phase::Playing &&
                            RechatClock::now() - playback->sampled < RECHAT_PLAYBACK_FRESH && LoadEpoch::matches(exchange->session);
                    };
                }
                // The receipt is sent once the line starts, with or without audio, so the server can choose
                // and prepare the next turn while this line still plays.
                line->onRechatStarted = [playback, argMessageId]() {
                    std::lock_guard lock(rechatMutex);
                    const auto exchange = findExchange(playback->chain);
                    if (!exchange || exchange->line != playback || playback->phase != RechatLine::Phase::Playing ||
                        exchange->stopped || playback->reported || !LoadEpoch::matches(exchange->session)) {
                        return;
                    }
                    playback->reported = true;
                    const auto session = exchange->session;
                    auto body = playback->receipt;
                    if (ConversationRegistry::enabled() && !exchange->channel) {
                        body["multichat_playing"] = true;
                    }
                    body.update({{"type", "dialogue.spoken"}, {"playthrough_id", session.playthroughId}, {"session_id", session.sessionId},
                        {"chain_id", playback->chain}, {"request_id", playback->request}, {"message_id", argMessageId}, {"status", "spoken"}});
                    spdlog::info("rechat_receipt_sent message_id={} ordinal={} hearers={} {}", argMessageId, playback->ordinal,
                        body["rechat_hearers"].size(), turnIds(playback->request, playback->chain, session.sessionId));
                    if (!ApiClient::get().post(SPOKEN_PATH, std::move(body), [playback](const ApiResponse& response) {
                            std::lock_guard guard(rechatMutex);
                            const auto live = findExchange(playback->chain);
                            if (!live || live->chain != playback->chain || live->ordinal != playback->ordinal) {
                                return;
                            }
                            if (response.withdrawn || response.status != 200) {
                                // The start receipt was withdrawn or rejected, so this turn's offers are dropped.
                                closeServerRechat(live);
                                dropRechatActionOffers(live);
                                clearRechat(live);
                                return;
                            }
                            // The last follow-up is still playing. Its onEnded closes the exchange. A reply whose next
                            // speaker the server chooses after it was played waits for its completion report instead.
                            if (live->isLastTurn(playback->ordinal) || playback->completion) {
                                return;
                            }
                            const auto next = response.body.find("rechat_next");
                            if (next == response.body.end() || !next->is_object()) {
                                // Let an audible final line finish before starting the global idle delay.
                                if (playback->lastSegment && live->channel) {
                                    live->stopped = true;
                                    if (!live->line) {
                                        clearRechat(live);
                                    }
                                }
                                return;
                            }
                            takeRechatNext(live, *next, playback);
                        }, session.localEpoch)) {
                        dropRechatActionOffers(exchange);
                        closeServerRechat(exchange);
                        clearRechat(exchange);
                    }
                };
                const auto ordinary = line->onEnded;
                line->onEnded = [playback, ordinary, argMessageId](SpeechOutcome outcome) {
                    std::lock_guard lock(rechatMutex);
                    const auto exchange = findExchange(playback->chain);
                    const bool played = outcome == SpeechOutcome::SPOKEN || outcome == SpeechOutcome::OUTPUT_COMPLETED;
                    // Early receipts start the next Rechat turn. End only the background scheduling hold here.
                    if (playback->reported && ConversationRegistry::enabled() && LoadEpoch::matches(playback->session)) {
                        const auto& session = playback->session;
                        auto end = playback->receipt;
                        end.erase("rechat_hearers");
                        end.update({{"type", "dialogue.spoken"}, {"playthrough_id", session.playthroughId}, {"session_id", session.sessionId},
                            {"chain_id", playback->chain}, {"request_id", playback->request}, {"message_id", argMessageId},
                            {"status", "spoken"}, {"multichat_ended", true}});
                        ApiClient::get().post(SPOKEN_PATH, std::move(end), {}, session.localEpoch);
                    }
                    if (playback->handedOff && !played) {
                        // A late stop of an already reported prefix must never close the successor.
                        return;
                    }
                    if (!playback->reported || !played) {
                        if (exchange && exchange->chain == playback->chain) {
                            // The first NPC can finish a line without a start receipt. Stop further turns once,
                            // but keep its queued and streamed segments bound to the same cancellation flag.
                            const bool currentReply = played && !exchange->channel && playback->ordinal == 0 &&
                                exchange->line == playback && playback->phase == RechatLine::Phase::Playing &&
                                LoadEpoch::matches(exchange->session);
                            if (!currentReply || !exchange->stopped) {
                                dropRechatActionOffers(exchange);
                                closeServerRechat(exchange);
                            }
                            if (currentReply && playback->segmentIndex && !playback->lastSegment &&
                                (!playback->segmentCount || *playback->segmentIndex < playback->segmentCount)) {
                                exchange->stopped = true;
                                exchange->line.reset();
                            } else {
                                clearRechat(exchange);
                            }
                        }
                        ordinary(outcome);
                        return;
                    }
                    // Already reported as spoken at the start; the next Rechat line may now start.
                    if (exchange && exchange->line == playback) {
                        exchange->line.reset();
                        if (exchange->isLastTurn(playback->ordinal)) {
                            if (playback->lastSegment) {
                                // The last turn played out. Admitted sleep offers stay until taken or expiry.
                                clearRechat(exchange);
                            }
                        } else if (playback->completion) {
                            attestRechatOutput(exchange, playback, argMessageId);
                        } else {
                            noteTurnOutput(exchange, playback);
                        }
                    }
                };
            }
        }
        line->utteranceId = "message-" + std::to_string(argMessageId);
        // Requests travel in order on the API worker, so a fetch answered after the confirming cancel
        // or request never returns an interrupted reply; only fetches answered before it are dropped.
        if (!line->backgroundConversation && repliesReleased.load() < repliesHeld.load()) {
            spdlog::info("dialogue_result_dropped message_id={} reason=cancel_unconfirmed", argMessageId);
            if (line->onEnded) {
                line->onEnded(SpeechOutcome::SKIPPED);
            } else if (line->onPresentation) {
                line->onPresentation("skipped", false);
            }
            return;
        }
        spdlog::info("dialogue_result_received message_id={} speaker={:08X} audio={} {}", argMessageId, line->speakerId, !line->audioPath.empty(),
            turnIds(line->requestId, line->chainId, sessionId));
        // A drunk NPC's reply says how long it stays drunk; a reply without it means the NPC is sober now
        // (time ran out, it died, or the feature was switched off), so it stops stumbling.
        if (!isPlayerLine && kind == "npc_reply") {
            const auto drunkHours = result.find("drunk_game_hours");
            if (drunkHours != result.end() && drunkHours->is_number()) {
                DrunkActors::get().note(line->speakerId, drunkHours->get<double>(), argOriginEpoch);
            } else {
                DrunkActors::get().forget(line->speakerId);
            }
        }
        // An order is taken here, at most once, and applied only if its line is accepted for playback.
        auto batch = !isPlayerLine && kind == "npc_reply" && !line->rechatChild ? CompanionOrders::get().takeGroup(result, *line, sessionId)
            : std::vector<CompanionOrderCommand>{};
        auto order = !isPlayerLine && kind == "npc_reply" ? CompanionOrders::get().takeReplyOrder(result, *line, sessionId) : std::nullopt;
        // A sale offer the same way, never from a Rechat follow-up line.
        auto trade = !isPlayerLine && kind == "npc_reply" && !line->rechatChild
            ? ConfirmedTrading::get().takeReplyOffer(result, *line, sessionId) : std::nullopt;
        // Nearby speech does not answer a pending player request.
        if (!isPlayerLine && !line->backgroundConversation) {
            if (const auto* tasks = SKSE::GetTaskInterface()) {
                GameTask::add(tasks, [argOriginEpoch, sessionId]() {
                    if (LoadEpoch::matches(argOriginEpoch, sessionId)) {
                        ChatView::setStatus({});
                    }
                });
            }
        }
        attachResolvedGesture(*line, result);
        const auto tradeChainId = line->chainId;
        const auto tradeRequestId = line->requestId;
        const auto tradeSpeakerId = line->speakerId;
        const auto tradeRechatChild = line->rechatChild;
        const bool accepted = SpeakerManager::get(turnChannel).say(std::move(*line));
        CompanionOrders::get().queueGroup(std::move(batch), accepted);
        if (order && accepted) {
            CompanionOrders::get().queue(std::move(*order));
        } else if (order) {
            spdlog::info("companion_order_rejected reason=reply_not_played chain_id={}", order->chainId);
        }
        if (trade && accepted) {
            ConfirmedTrading::get().queue(std::move(*trade));
        } else if (trade) {
            spdlog::info("trade_offer_rejected reason=reply_not_played chain_id={}", trade->chainId);
        }
        // Direct sales queue above. This latch is what a dialogue.action sale joins, including when that
        // message was fetched before this reply was accepted.
        if (!isPlayerLine && kind == "npc_reply") {
            noteBoundSalePlayback(result, tradeChainId, tradeRequestId, sessionId, tradeSpeakerId, tradeRechatChild, accepted);
            if (!tradeRechatChild) {
                noteSharedReplyQueued(tradeChainId, tradeRequestId, sessionId, argOriginEpoch, tradeSpeakerId, argMessageId, accepted);
            }
        }
    }

    void DialogueResults::releaseOlderReplies(std::uint64_t argTicket) {
        // Only ever raised: an older confirmation arriving late never lowers a newer one.
        auto released = repliesReleased.load();
        while (released < argTicket && !repliesReleased.compare_exchange_weak(released, argTicket)) {
        }
    }

    void DialogueResults::reportSpoken(std::int64_t argMessageId, const std::string& argRequestId, const std::string& argChainId, SpeechOutcome argOutcome,
        std::uint64_t argOriginEpoch, const std::string& argSessionId, const char* argPresentation, bool argSubtitleDispatched,
        std::optional<std::vector<SpeechOutputProof>> argPartProofs, std::function<void()> argOnRecorded) {
        // Speaker thread: the playthrough and the game time are read on the game thread, then the
        // request is queued like any other. A report of a replaced game or session never borrows the
        // new one. The caller passes part proofs only for a result that echoed part receipts. An empty
        // list forces skipped and is left off the wire. A none forces skipped and is still sent.
        const bool played = argOutcome == SpeechOutcome::SPOKEN || argOutcome == SpeechOutcome::OUTPUT_COMPLETED;
        // A full plugin turn waiting for this reply ends with it.
        PluginTurns::get().onReplyEnded(argChainId, played);
        const auto* tasks = SKSE::GetTaskInterface();
        if (!tasks) {
            return;
        }
        const char* status = played ? "spoken" : argOutcome == SpeechOutcome::INTERRUPTED ? "interrupted" : "skipped";
        std::optional<nlohmann::json> parts;
        if (argPartProofs) {
            if (argPartProofs->empty()) {
                status = "skipped";
                spdlog::info("presentation_parts_refused message_id={} reason=invalid_receipt", argMessageId);
            } else {
                parts = presentationPartNames(*argPartProofs);
                for (const auto proof : *argPartProofs) {
                    if (proof == SpeechOutputProof::NONE) {
                        status = "skipped";
                        break;
                    }
                }
            }
        }
        // Game time is read on the game thread. Latency durations are left off the report.
        GameTask::add(tasks, [argMessageId, argRequestId, argChainId, status, argOriginEpoch, argSessionId, argPresentation, argSubtitleDispatched,
                           parts = std::move(parts), argOnRecorded = std::move(argOnRecorded)]() {
            if (!LoadEpoch::matches(argOriginEpoch, argSessionId)) {
                spdlog::info("dialogue_spoken_dropped message_id={} reason=game_replaced {}", argMessageId, turnIds(argRequestId, argChainId, argSessionId));
                return;
            }
            nlohmann::json body = {{"type", "dialogue.spoken"}, {"playthrough_id", SaveState::playthroughId()}, {"session_id", argSessionId}, {"message_id", argMessageId},
                {"request_id", argRequestId}, {"chain_id", argChainId}, {"status", status}, {"gamets", SaveState::currentGamets()},
                {"gametm", ContextEvents::currentGametm()}};
            if (argPresentation) {
                body["player_presentation"] = {{"outcome", argPresentation}, {"subtitle_dispatched", argSubtitleDispatched}};
            }
            // The result already echoed part receipts, so the vector stays with this load even if the
            // connection has since changed. A result without that echo never reaches here with parts.
            if (parts) {
                body["presentation_parts"] = *parts;
            }
            const auto onAnswer = [argMessageId, argRequestId, argChainId, argOriginEpoch, argSessionId, status, argOnRecorded](const ApiResponse& argResponse) {
                if (argResponse.withdrawn) {
                    return;
                }
                if (argResponse.status == 200) {
                    spdlog::info("dialogue_spoken_recorded message_id={} status={} {}", argMessageId, status, turnIds(argRequestId, argChainId, argSessionId));
                    if (std::string_view(status) == "spoken" && argMessageId > 0 && argResponse.body.is_object()) {
                        const auto thought = argResponse.body.find("private_thought");
                        if (thought != argResponse.body.end() && thought->is_string() && !thought->get_ref<const std::string&>().empty()) {
                            if (const auto* gameTasks = SKSE::GetTaskInterface()) {
                                auto thoughtText = thought->get<std::string>();
                                GameTask::add(gameTasks, [argOriginEpoch, argSessionId, argMessageId, thoughtText = std::move(thoughtText)]() {
                                    if (LoadEpoch::matches(argOriginEpoch, argSessionId)) {
                                        ChatView::attachThought("npc:" + std::to_string(argMessageId), thoughtText);
                                    }
                                });
                            }
                        }
                    }
                    if (argOnRecorded && std::string_view(status) == "spoken") {
                        argOnRecorded();
                    }
                } else {
                    spdlog::warn("dialogue_spoken_failed message_id={} status={} http_status={} {} {}", argMessageId, status, argResponse.status,
                        turnIds(argRequestId, argChainId, argSessionId), Log::answer(argResponse.body));
                }
            };
            ApiClient::get().post(SPOKEN_PATH, std::move(body), onAnswer, argOriginEpoch);
        });
    }

    std::optional<std::string> DialogueResults::inlineNarrationCheckpoint(const LoadSession& argSession) {
        // Only a selected ordinary narrator is named. Object entries and an empty selection stay off the request.
        const auto view = NarratorCheckpoint::view(argSession);
        if (!view || view->narratorId.empty() || view->definitionId.empty() || view->name.empty() || !Uuid::isValid(view->token)) {
            return std::nullopt;
        }
        const auto entry = view->narrators.find(view->narratorId);
        if (entry == view->narrators.end() || !entry->is_object()) {
            return std::nullopt;
        }
        const auto definition = entry->find("definition_id");
        if (definition == entry->end() || !definition->is_string() || definition->get_ref<const std::string&>() != view->definitionId) {
            return std::nullopt;
        }
        return view->token;
    }

    std::optional<SpeechLine> DialogueResults::toSpeechLine(const nlohmann::json& argPayload) {
        // result.speech holds what to say; the speaker comes from result.speaker_rid (or result.speaker.rid).
        const auto result = argPayload.find("result");
        if (result == argPayload.end() || !result->is_object()) {
            return std::nullopt;
        }
        const auto  speech = result->value("speech", nlohmann::json::object());
        auto        speakerRid = text(*result, "speaker_rid");
        if (speakerRid.empty()) {
            speakerRid = text(result->value("speaker", nlohmann::json::object()), "rid");
        }
        SpeechLine line;
        line.speakerId = formId(speakerRid);
        line.text = text(speech, "text");
        line.subtitle = text(speech, "subtitle");
        if (line.speakerId == 0 || (line.text.empty() && line.subtitle.empty())) {
            return std::nullopt;
        }
        if (line.text.empty()) {
            line.text = line.subtitle;
        }
        auto listenerRid = text(speech, "listener_rid");
        if (listenerRid.empty()) {
            listenerRid = text(result->value("listener", nlohmann::json::object()), "rid");
        }
        line.listenerId = formId(listenerRid);
        line.audioPath = audioFile(*result);
        line.bardSong = result->value("bard_song", nlohmann::json(false)) == true;
        line.bardPerformance = result->value("bard_performance", nlohmann::json(false)) == true;
        // Legacy wire name identifies book passages; it no longer makes audio mandatory.
        line.readingPassage = result->value("requires_audio", nlohmann::json(false)) == true;
        setMood(line, speech);
        line.requestId = text(argPayload, "origin_request_id");
        line.chainId = text(argPayload, "chain_id");
        return line;
    }

    std::string DialogueResults::audioFile(const nlohmann::json& argResult) {
        // audio_file is the cache key (the file name); audio.path is the server's own absolute path,
        // of which only the part below cache/audio/ is meaningful to the plugin.
        auto file = text(argResult.value("speech", nlohmann::json::object()), "audio_file");
        if (!file.empty()) {
            return file;
        }
        auto       path = text(argResult.value("audio", nlohmann::json::object()), "path");
        std::replace(path.begin(), path.end(), '\\', '/');
        const auto marker = std::string("cache/audio/");
        const auto found = path.rfind(marker);
        return found == std::string::npos ? std::string() : path.substr(found + marker.size());
    }

    std::string DialogueResults::expressionFor(const std::string& argMood) {
        // Exact expression names (DialogueHappy, MoodSad...) are kept as they are.
        std::string lower;
        for (const auto character : argMood) {
            lower += static_cast<char>(std::tolower(static_cast<unsigned char>(character)));
        }
        if (const auto found = MOOD_EXPRESSIONS.find(lower); found != MOOD_EXPRESSIONS.end()) {
            return found->second;
        }
        return argMood;
    }

    void DialogueResults::setMood(SpeechLine& argLine, const nlohmann::json& argSpeech) {
        const auto mood = text(argSpeech, "mood");
        argLine.expression = expressionFor(mood);
        // Both words are read trimmed and in lower case. The emotion word goes to DCMF as the model wrote it when it holds
        // only letters, digits, spaces, '-' and '_'.
        const auto trimmed = [](const std::string& argText) {
            const auto first = argText.find_first_not_of(SPACES);
            return first == std::string::npos ? std::string() : argText.substr(first, argText.find_last_not_of(SPACES) - first + 1);
        };
        std::string emotion;
        for (const auto character : trimmed(mood)) {
            const auto code = static_cast<unsigned char>(character);
            if (!std::isalnum(code) && character != ' ' && character != '-' && character != '_') {
                emotion.clear();
                break;
            }
            emotion += static_cast<char>(std::tolower(code));
        }
        if (emotion.size() > MAX_EMOTION_LENGTH) {
            emotion.clear();
        }
        argLine.emotion = std::move(emotion);
        auto intensity = trimmed(text(argSpeech, "emotion_intensity"));
        std::ranges::transform(intensity, intensity.begin(), [](unsigned char argCode) { return static_cast<char>(std::tolower(argCode)); });
        if (intensity == "weak") {
            argLine.emotionIntensity = WEAK_EMOTION;
        } else if (intensity == "strong") {
            argLine.emotionIntensity = STRONG_EMOTION;
        } else {
            argLine.emotionIntensity = MEDIUM_EMOTION;
        }

        // A server that resolves the mood sends speech.expression: the expression to show, its strength and
        // whether it ends with the line. An older server, or a mood it did not know (null), keeps the
        // reading above.
        const auto resolved = argSpeech.is_object() ? argSpeech.find("expression") : argSpeech.end();
        if (resolved == argSpeech.end() || !resolved->is_object()) {
            return;
        }
        const auto name = text(*resolved, "name");
        if (name.empty()) {
            return;
        }
        argLine.expression = name;
        // A number outside 0 to 1 is not the server's scale and is ignored.
        const auto unit = [&resolved](const char* argKey) -> std::optional<float> {
            const auto found = resolved->find(argKey);
            if (found == resolved->end() || !found->is_number()) {
                return std::nullopt;
            }
            const auto value = found->get<double>();
            return value >= 0.0 && value <= 1.0 ? std::optional<float>(static_cast<float>(value)) : std::nullopt;
        };
        if (const auto intensity = unit("intensity")) {
            argLine.emotionIntensity = *intensity;
        }
        if (const auto strength = unit("strength")) {
            argLine.expressionStrength = *strength;
        }
        const auto clear = resolved->find("clear_on_end");
        argLine.clearExpression = clear != resolved->end() && clear->is_boolean() && clear->get<bool>();
        // DCMF gets the canonical emotion (happy, sad, angry, fearful, surprised, puzzled, disgusted, neutral), so one
        // DCMF config (Data/SKSE/Plugins/DCMF/CHIM) covers every synonym the model writes. A mood the server did
        // not resolve keeps the model's own word above.
        const auto canonical = text(*resolved, "emotion");
        if (!canonical.empty() && canonical.size() <= MAX_EMOTION_LENGTH &&
            std::ranges::all_of(canonical, [](unsigned char argCode) { return std::islower(argCode) != 0; })) {
            argLine.emotion = canonical;
        }
    }
}
