// ServerHandshake implementation. See ServerHandshake.h.

#include "features/connection/ServerHandshake.h"
#include "core/Config.h"
#include "audio/AudioManager.h"
#include <cmath>
#include <type_traits>
#include "features/quests/QuestMilestones.h"
#include "features/quests/VanillaQuestDialogue.h"

#include "features/connection/ConnectionNotice.h"
#include "features/actions/CastSpellRequest.h"
#include "features/dialogue/DirectorSceneRequest.h"
#include "features/dialogue/OpenMic.h"
#include "features/plugins/PluginSync.h"
#include "features/imports/AutoImportSync.h"
#include "features/bgl/BglNavGraph.h"
#include "features/interact/InteractCompositions.h"
#include "features/interact/InteractPower.h"
#include "features/interact/InteractRun.h"

#include <spdlog/spdlog.h>

#include <algorithm>
#include <array>
#include <charconv>
#include <cctype>
#include <format>

namespace chim {
    namespace {
        // True when argValue is a whole JSON number from 1 to MAX_PROTOCOL. JSON true and false are
        // not numbers here.
        bool isProtocolNumber(const nlohmann::json& argValue) {
            if (!argValue.is_number_integer()) {
                return false;
            }
            const auto value = argValue.get<std::int64_t>();
            return value >= 1 && value <= ServerHandshake::MAX_PROTOCOL;
        }

        // Both releases use major.minor.patch. Compare numbers so 0.10 is newer than 0.9.
        std::optional<std::array<unsigned, 3>> releaseNumber(std::string_view argText) {
            std::array<unsigned, 3> parts{};
            for (std::size_t index = 0; index < parts.size(); ++index) {
                const auto end = argText.data() + argText.size();
                const auto parsed = std::from_chars(argText.data(), end, parts[index]);
                if (parsed.ec != std::errc()) {
                    return std::nullopt;
                }
                if (index + 1 == parts.size()) {
                    if (parsed.ptr != end) {
                        return std::nullopt;
                    }
                } else if (parsed.ptr == end || *parsed.ptr != '.') {
                    return std::nullopt;
                } else {
                    argText.remove_prefix(parsed.ptr - argText.data() + 1);
                }
            }
            return parts;
        }

        // True when argText is a version the server may send: 1 to 64 letters, digits and . _ + -,
        // starting with a letter or digit. Anything else may not reach the log or Papyrus.
        bool isVersionText(const std::string& argText) {
            if (argText.empty() || argText.size() > ServerHandshake::MAX_VERSION_LENGTH) {
                return false;
            }
            for (std::size_t index = 0; index < argText.size(); ++index) {
                const auto character = static_cast<unsigned char>(argText[index]);
                const bool alphanumeric = character < 0x80 && std::isalnum(character);
                if (!alphanumeric && (index == 0 || (character != '.' && character != '_' && character != '+' && character != '-'))) {
                    return false;
                }
            }
            return true;
        }
    }

    ServerHandshake& ServerHandshake::get() {
        // Heap allocated and never deleted, like the network clients that report to it.
        static auto* instance = new ServerHandshake();
        return *instance;
    }

    ServerHandshake::Result ServerHandshake::classify(const ApiResponse& argResponse) {
        // Checked from the least to the most specific: no HTTP answer, an answer that is not a
        // health answer, an older server without the fields, then the fields themselves. A read
        // timeout leaves status 0 but connected true, which the link notices count as reached; it
        // still told nothing about the build, so it is Offline here.
        Result result;
        if (!argResponse.connected || argResponse.status == 0) {
            return result;
        }
        result.state = State::Malformed;
        if (argResponse.status < 200 || argResponse.status > 299 || !argResponse.body.is_object()) {
            return result;
        }
        // Both a legacy and an enriched answer carry exactly "status":"ok"; without it the build
        // fields are not believed.
        const auto& body = argResponse.body;
        const auto  status = body.find("status");
        if (status == body.end() || !status->is_string() || status->get<std::string>() != "ok") {
            return result;
        }
        const auto server = body.find("server");
        if (server == body.end()) {
            result.state = State::Legacy;
            return result;
        }
        if (!server->is_object()) {
            return result;
        }
        const auto version = server->find("version");
        const auto protocol = server->find("protocol");
        const auto minClient = server->find("min_client_protocol");
        if (version == server->end() || !version->is_string() || !isVersionText(version->get<std::string>())
            || protocol == server->end() || !isProtocolNumber(*protocol)
            || minClient == server->end() || !isProtocolNumber(*minClient)
            || minClient->get<std::int64_t>() > protocol->get<std::int64_t>()) {
            return result;
        }
        result.version = version->get<std::string>();
        // A missing or invalid optional release number never invalidates a working connection.
        const auto product = server->find("product_version");
        if (product != server->end() && product->is_string()) {
            const auto& text = product->get_ref<const std::string&>();
            if (isVersionText(text) && releaseNumber(text)) {
                result.productVersion = text;
            }
        }
        result.protocol = protocol->get<int>();
        result.minClientProtocol = minClient->get<int>();
        const bool compatible = result.protocol >= MIN_SERVER_PROTOCOL && result.minClientProtocol <= CLIENT_PROTOCOL;
        result.state = compatible ? State::Compatible : State::Mismatch;
        // An older server keeps unknown dialogue fields and would treat an unknown request type as
        // ordinary dialogue, so actor levels, nearby equipment, nearby factions and combat barks are
        // sent only to a compatible server that names each capability with JSON true. A missing, false,
        // 1, "true" or non-object capabilities value leaves it off without changing the state.
        const auto capabilities = server->find("capabilities");
        if (compatible && capabilities != server->end() && capabilities->is_object()) {
            const auto power = capabilities->find("actor_power_observation");
            result.actorPowerObservation = power != capabilities->end() && power->is_boolean() && power->get<bool>();
            const auto equipment = capabilities->find("nearby_equipped_items");
            result.nearbyEquippedItems = equipment != capabilities->end() && equipment->is_boolean() && equipment->get<bool>();
            const auto perception = capabilities->find("npc_perception");
            result.npcPerception = perception != capabilities->end() && perception->is_boolean() && perception->get<bool>();
            const auto sceneObservation = capabilities->find("scene_observation");
            result.sceneObservation = sceneObservation != capabilities->end() && sceneObservation->is_boolean() &&
                sceneObservation->get<bool>();
            // Nearby faction membership is its own boolean. nearby_equipped_items does not turn it on.
            const auto factions = capabilities->find("nearby_actor_factions");
            result.nearbyActorFactions = factions != capabilities->end() && factions->is_boolean() && factions->get<bool>();
            const auto bark = capabilities->find("combat_bark");
            result.combatBark = bark != capabilities->end() && bark->is_boolean() && bark->get<bool>();
            // The addressed NPC's own equipment is a separate field with its own flag.
            const auto targetEquipment = capabilities->find("dialogue_target_equipment");
            result.dialogueTargetEquipment = targetEquipment != capabilities->end() && targetEquipment->is_boolean() &&
                targetEquipment->get<bool>();
            const auto notes = capabilities->find("director_scene_notes");
            result.directorSceneNotes = notes != capabilities->end() && notes->is_boolean() && notes->get<bool>();
            // An older server refuses the "continue" input mode, so the chat sends it only on this explicit true.
            const auto continueSpeaking = capabilities->find("continue_speaking");
            result.continueSpeaking = continueSpeaking != capabilities->end() && continueSpeaking->is_boolean() &&
                continueSpeaking->get<bool>();
            const auto continueSceneNote = capabilities->find("continue_scene_note");
            result.continueSceneNote = continueSceneNote != capabilities->end() && continueSceneNote->is_boolean() &&
                continueSceneNote->get<bool>();
            // Close speech, a typed mood and Group/Random Rechat go only to a server that says it takes them.
            const auto deliveryExtras = capabilities->find("chat_delivery_extras");
            result.chatDeliveryExtras = deliveryExtras != capabilities->end() && deliveryExtras->is_boolean() &&
                deliveryExtras->get<bool>();
            // Cheat Mode lines go only to a server that says it takes dialogue.compliance.
            const auto compliance = capabilities->find("player_compliance");
            result.playerCompliance = compliance != capabilities->end() && compliance->is_boolean() && compliance->get<bool>();
            // The held item is sent, and take_held_item offered, only to a server that says it takes them.
            const auto takeHeldItem = capabilities->find("take_held_item");
            result.takeHeldItem = takeHeldItem != capabilities->end() && takeHeldItem->is_boolean() && takeHeldItem->get<bool>();
            // Typed narrator actions are offered only to a server that says it takes them.
            const auto narratorActions = capabilities->find("narrator_actions");
            result.narratorActions = narratorActions != capabilities->end() && narratorActions->is_boolean() && narratorActions->get<bool>();
            // The two narrator NPC actions are listed only to a server that says it reads them too.
            const auto narratorNpcActions = capabilities->find("narrator_npc_actions");
            result.narratorNpcActions = narratorNpcActions != capabilities->end() && narratorNpcActions->is_boolean() &&
                narratorNpcActions->get<bool>();
            // Nearby loose objects are listed, and pick_up_item offered, only to a server that says it takes them.
            const auto pickUpItem = capabilities->find("pick_up_item");
            result.pickUpItem = pickUpItem != capabilities->end() && pickUpItem->is_boolean() && pickUpItem->get<bool>();
            // Nearby doors are listed, and go_through offered, only to a server that says it takes them.
            const auto goThrough = capabilities->find("go_through");
            result.goThrough = goThrough != capabilities->end() && goThrough->is_boolean() && goThrough->get<bool>();
            // Auto Chat goes only to a server that says it writes the player's line.
            const auto suggestions = capabilities->find("auto_chat_suggestions");
            result.autoChatSuggestions = suggestions != capabilities->end() && *suggestions == true;
            const auto autoChat = capabilities->find("auto_chat");
            result.autoChat = autoChat != capabilities->end() && autoChat->is_boolean() && autoChat->get<bool>();
            // Hypnosis is offered only by a server that answers npc/hypnosis; an older one answers 404.
            const auto hypnosis = capabilities->find("npc_hypnosis");
            result.npcHypnosis = hypnosis != capabilities->end() && hypnosis->is_boolean() && hypnosis->get<bool>();
            // Game event comments go only to a server that says it takes dialogue.event_comment.
            const auto eventComments = capabilities->find("event_comments");
            result.eventComments = eventComments != capabilities->end() && eventComments->is_boolean() && eventComments->get<bool>();
            const auto pluginTurnRequests = capabilities->find("plugin_turn_requests");
            result.pluginTurnRequests = pluginTurnRequests != capabilities->end() && pluginTurnRequests->is_boolean() &&
                pluginTurnRequests->get<bool>();
            // NPC greetings go only to a server that says it takes dialogue.npc_greeting.
            const auto greeting = capabilities->find("npc_auto_greeting");
            result.npcAutoGreeting = greeting != capabilities->end() && greeting->is_boolean() && greeting->get<bool>();
            const auto candidates = capabilities->find("event_comment_candidates");
            result.eventCommentCandidates = result.eventComments && candidates != capabilities->end() && candidates->is_boolean() &&
                candidates->get<bool>();
            // Only short event names are kept, at most 32; anything else in the list is ignored.
            const auto types = capabilities->find("event_comment_types");
            if (result.eventComments && types != capabilities->end() && types->is_array()) {
                for (const auto& type : *types) {
                    if (type.is_string() && !type.get_ref<const std::string&>().empty() && type.get_ref<const std::string&>().size() <= 48 &&
                        result.eventCommentTypes.size() < 32) {
                        result.eventCommentTypes.push_back(type.get<std::string>());
                    }
                }
            }
            const auto pluginSync = capabilities->find("plugin_sync");
            result.pluginSync = pluginSync != capabilities->end() && pluginSync->is_boolean() && pluginSync->get<bool>();
            const auto csvAutoImport = capabilities->find("csv_auto_import");
            result.csvAutoImport = csvAutoImport != capabilities->end() && csvAutoImport->is_boolean() && csvAutoImport->get<bool>();
            const auto openMic = capabilities->find("open_mic");
            result.openMic = openMic != capabilities->end() && openMic->is_boolean() && openMic->get<bool>();
            // An older server refuses smart_wait on a time.skip with 400, which would lose the skip itself.
            const auto smartWait = capabilities->find("smart_wait");
            result.smartWait = smartWait != capabilities->end() && smartWait->is_boolean() && smartWait->get<bool>();
            // An older server answers music/perform with 404.
            const auto playerSong = capabilities->find("player_song");
            result.playerSong = playerSong != capabilities->end() && playerSong->is_boolean() && playerSong->get<bool>();
            const auto scene = capabilities->find("director_scene");
            result.directorScene = scene != capabilities->end() && scene->is_boolean() && scene->get<bool>();
            const auto multichat = capabilities->find("conversation_scopes_v2");
            result.multichat = multichat != capabilities->end() && *multichat == true &&
                capabilities->contains("conversation_settings") && capabilities->at("conversation_settings") == true;
            // Per-actor scene sleep is its own boolean. director_scene does not turn it on.
            const auto sceneSleep = capabilities->find("director_scene_sleep");
            result.directorSceneSleep = sceneSleep != capabilities->end() && sceneSleep->is_boolean() &&
                sceneSleep->get<bool>();
            // Only a server that can return a reply's narration as its own parts may be asked for them.
            // Per-part receipts are a separate boolean, so a parts-only server is not asked to echo them.
            const auto narration = capabilities->find("inline_narration_parts");
            result.inlineNarrationParts = narration != capabilities->end() && narration->is_boolean() && narration->get<bool>();
            const auto receipts = capabilities->find("inline_narration_part_receipts");
            result.inlineNarrationPartReceipts = receipts != capabilities->end() && receipts->is_boolean() && receipts->get<bool>();
            const auto actionReceipts = capabilities->find("action_receipts");
            result.actionReceipts = actionReceipts != capabilities->end() && actionReceipts->is_boolean() && actionReceipts->get<bool>();
            const auto surroundings = capabilities->find("inspect_surroundings");
            result.inspectSurroundings = surroundings != capabilities->end() && surroundings->is_boolean() && surroundings->get<bool>();
            const auto inventory = capabilities->find("check_inventory");
            result.checkInventory = inventory != capabilities->end() && inventory->is_boolean() && inventory->get<bool>();
            // The structured inventory on an action result is its own boolean. A 1 or a string leaves it off.
            const auto inventoryDetail = capabilities->find("check_inventory_detail");
            result.checkInventoryDetail = inventoryDetail != capabilities->end() && inventoryDetail->is_boolean() && inventoryDetail->get<bool>();
            const auto ending = capabilities->find("end_conversation");
            result.endConversation = ending != capabilities->end() && ending->is_boolean() && ending->get<bool>();
            const auto sheathe = capabilities->find("sheathe_weapon");
            result.sheatheWeapon = sheathe != capabilities->end() && sheathe->is_boolean() && sheathe->get<bool>();
            const auto openInventory = capabilities->find("open_inventory");
            result.openInventory = openInventory != capabilities->end() && openInventory->is_boolean() && openInventory->get<bool>();
            const auto acceptGift = capabilities->find("accept_gift");
            result.acceptGift = acceptGift != capabilities->end() && acceptGift->is_boolean() && acceptGift->get<bool>();
            const auto closer = capabilities->find("come_closer");
            result.comeCloser = closer != capabilities->end() && closer->is_boolean() && closer->get<bool>();
            const auto travelTo = capabilities->find("travel_to");
            result.travelTo = travelTo != capabilities->end() && travelTo->is_boolean() && travelTo->get<bool>();
            const auto moveTo = capabilities->find("move_to");
            result.moveTo = moveTo != capabilities->end() && moveTo->is_boolean() && moveTo->get<bool>();
            const auto setPace = capabilities->find("set_pace");
            result.setPace = setPace != capabilities->end() && setPace->is_boolean() && setPace->get<bool>();
            const auto equipGear = capabilities->find("equip_gear");
            const auto removeGear = capabilities->find("remove_gear");
            result.equipGear = equipGear != capabilities->end() && equipGear->is_boolean() && equipGear->get<bool>();
            result.removeGear = removeGear != capabilities->end() && removeGear->is_boolean() && removeGear->get<bool>();
            const auto consume = capabilities->find("consume");
            result.consume = consume != capabilities->end() && consume->is_boolean() && consume->get<bool>();
            const auto toast = capabilities->find("toast");
            result.toast = toast != capabilities->end() && toast->is_boolean() && toast->get<bool>();
            const auto forgive = capabilities->find("forgive_crime");
            result.forgiveCrime = forgive != capabilities->end() && forgive->is_boolean() && forgive->get<bool>();
            const auto bounty = capabilities->find("add_bounty");
            result.addBounty = bounty != capabilities->end() && bounty->is_boolean() && bounty->get<bool>();
            const auto pay = capabilities->find("pay_bounty");
            result.payBounty = pay != capabilities->end() && pay->is_boolean() && pay->get<bool>();
            const auto giveGold = capabilities->find("give_gold_to");
            result.giveGoldTo = giveGold != capabilities->end() && giveGold->is_boolean() && giveGold->get<bool>();
            const auto giveItem = capabilities->find("give_item_to");
            result.giveItemTo = giveItem != capabilities->end() && giveItem->is_boolean() && giveItem->get<bool>();
            const auto npcTasks = capabilities->find("npc_tasks");
            result.npcTasks = npcTasks != capabilities->end() && npcTasks->is_boolean() && npcTasks->get<bool>();
            const auto followActor = capabilities->find("follow_actor");
            result.followActor = followActor != capabilities->end() && followActor->is_boolean() && followActor->get<bool>();
            const auto combatActions = capabilities->find("combat_actions");
            result.combatActions = combatActions != capabilities->end() && combatActions->is_boolean() && combatActions->get<bool>();
            const auto vampireFeed = capabilities->find("vampire_feed");
            result.vampireFeed = vampireFeed != capabilities->end() && vampireFeed->is_boolean() && vampireFeed->get<bool>();
            const auto combatDecideFirst = capabilities->find("combat_decide_first");
            result.combatDecideFirst = combatDecideFirst != capabilities->end() && combatDecideFirst->is_boolean() && combatDecideFirst->get<bool>();
            result.castSpell = CastSpellRequest::capabilityOn(*capabilities);
            const auto takeGoldFromPlayer = capabilities->find("take_gold_from_player");
            result.takeGoldFromPlayer = takeGoldFromPlayer != capabilities->end() && takeGoldFromPlayer->is_boolean() &&
                takeGoldFromPlayer->get<bool>();
            const auto rentRoom = capabilities->find("rent_room");
            result.rentRoom = rentRoom != capabilities->end() && rentRoom->is_boolean() && rentRoom->get<bool>();
            const auto hireCarriage = capabilities->find("hire_carriage");
            result.hireCarriage = hireCarriage != capabilities->end() && hireCarriage->is_boolean() && hireCarriage->get<bool>();
            const auto hireFerry = capabilities->find("hire_ferry");
            result.hireFerry = hireFerry != capabilities->end() && hireFerry->is_boolean() && hireFerry->get<bool>();
            const auto makeFollower = capabilities->find("make_follower");
            result.makeFollower = makeFollower != capabilities->end() && makeFollower->is_boolean() && makeFollower->get<bool>();
            const auto returnBackHome = capabilities->find("return_back_home");
            result.returnBackHome = returnBackHome != capabilities->end() && returnBackHome->is_boolean() && returnBackHome->get<bool>();
            const auto seatOutcomes = capabilities->find("seat_outcomes");
            result.seatOutcomes = seatOutcomes != capabilities->end() && seatOutcomes->is_boolean() && seatOutcomes->get<bool>();
            const auto groupOrders = capabilities->find("group_orders");
            result.groupOrders = groupOrders != capabilities->end() && groupOrders->is_boolean() && groupOrders->get<bool>();
            const auto sleepOrders = capabilities->find("sleep_orders");
            result.sleepOrders = sleepOrders != capabilities->end() && sleepOrders->is_boolean() && sleepOrders->get<bool>();
            const auto arrest = capabilities->find("arrest_player");
            result.arrestPlayer = arrest != capabilities->end() && arrest->is_boolean() && arrest->get<bool>();
            const auto training = capabilities->find("training");
            result.training = training != capabilities->end() && training->is_boolean() && training->get<bool>();
            const auto soulGaze = capabilities->find("use_soulgaze");
            result.useSoulGaze = soulGaze != capabilities->end() && soulGaze->is_boolean() && soulGaze->get<bool>();
            const auto timeSkipNearby = capabilities->find("time_skip_nearby");
            result.timeSkipNearby = timeSkipNearby != capabilities->end() && timeSkipNearby->is_boolean() && timeSkipNearby->get<bool>();
            result.interactCompositions = InteractRun::capabilityOn(*capabilities);
            result.interactPlan = InteractRun::planCapabilityOn(*capabilities);
            const auto authored = capabilities->find("narrator_sync_authored");
            result.narratorSyncAuthored = authored != capabilities->end() &&
                authored->is_boolean() && authored->get<bool>();
            const auto narratorFlag = [&capabilities](const char* argKey) {
                const auto flag = capabilities->find(argKey);
                return flag != capabilities->end() && flag->is_boolean() && flag->get<bool>();
            };
            result.narratorCancel = narratorFlag("narrator_cancel");
            result.narratorRetire = narratorFlag("narrator_retire");
            result.narratorTriggers = narratorFlag("narrator_triggers");
            result.narratorBooks = narratorFlag("narrator_books");
            result.narratorGroup = narratorFlag("narrator_group");
            result.narratorAutomaticSpeaker = narratorFlag("narrator_automatic_speaker");
            result.narratorPromptTexts = narratorFlag("narrator_prompt_texts");
            result.distroAssistant = narratorFlag("distro_assistant");
            result.assistantGameActions = narratorFlag("assistant_game_actions");
            result.assistantConsole = narratorFlag("assistant_console");
            result.assistantProgress = narratorFlag("assistant_progress");
        }
        // server.assistant sits beside the capabilities. Absent on older servers; enabled false switches the
        // assistant off and in_game false keeps it on the web page only, even when the capability is true. Only a
        // clean name string is kept.
        const auto assistant = server->find("assistant");
        if (result.distroAssistant && assistant != server->end() && assistant->is_object()) {
            for (const auto* key : {"enabled", "in_game"}) {
                const auto flag = assistant->find(key);
                if (flag != assistant->end() && flag->is_boolean() && !flag->get<bool>()) {
                    result.distroAssistant = false;
                }
            }
            const auto name = assistant->find("name");
            if (result.distroAssistant && name != assistant->end() && name->is_string()) {
                const auto& text = name->get_ref<const std::string&>();
                const auto first = text.find_first_not_of(" \t");
                const auto last = text.find_last_not_of(" \t");
                auto trimmed = first == std::string::npos ? std::string() : text.substr(first, last - first + 1);
                const bool clean = std::none_of(trimmed.begin(), trimmed.end(), [](char argCharacter) {
                    return static_cast<unsigned char>(argCharacter) < 0x20 || argCharacter == 0x7F;
                });
                if (clean && trimmed.size() <= 128) {
                    result.assistantName = std::move(trimmed);
                }
            }
        }
        return result;
    }

    void ServerHandshake::onSocketConnected() {
        // The new connection may lead to a restarted or different server build, so the old answer
        // and any earlier API failure are dropped before the request is queued.
        std::uint64_t requestGeneration = 0;
        {
            std::lock_guard lock(stateMutex);
            ++generation;
            conversationSettings = {};
            nextSettingsRead = {};
            AudioManager::get().setBackgroundVolume(40);
            socketOpen = true;
            apiDown = false;
            apiRecheckQueued = false;
            apiRecheckGeneration = 0;
            apiDownProbe = 0;
            apiDownFromReceipt = false;
            pendingRecoveryProbe = 0;
            current = Result{};
            current.state = State::Pending;
            requestGeneration = generation;
        }
        InteractCompositions::get().onConnectionLost();
        requestHealth(requestGeneration, HealthRequest::Connect);
    }

    bool ServerHandshake::onApiResult(bool argReachable, std::optional<std::uint64_t> argProbeGeneration, bool argReceiptProbe) {
        // A failure on the open socket may mean the server process restarted with another build, so
        // the version is forgotten and the generation raised. That also fences the failed request's
        // own callback, which ApiClient runs right after this. Only a request that reached the
        // server again asks once more. A failed recheck does not ask from here. With the socket down
        // there is nothing to do: the next connect asks anyway. A receipt probe, and a reachable
        // probe's failure, return before any of that when the generation has moved. A reachable
        // probe's success does not: the server answered, so the down mark can still clear.
        std::uint64_t probeGeneration = 0;
        bool lost = false;
        bool ignored = false;
        {
            std::lock_guard lock(stateMutex);
            const auto previous = current.state;
            if (argProbeGeneration) {
                const auto role = argReceiptProbe ? InteractRun::HealthProbeRole::Receipt : InteractRun::HealthProbeRole::Reachable;
                if (!InteractRun::healthProbeMayReport(role, argReachable, *argProbeGeneration, generation, socketOpen)) {
                    ignored = true;
                }
            }
            // An ignored probe must not change this generation. Its callback clears only its own mark.
            // A closed socket was already handled by the disconnect path.
            if (!ignored && socketOpen && !argReachable) {
                // Only the ordinary recovery probe moves Pending to Offline. onRecheckFailed tells the receipt
                // after the handshake lock is released. Any other failure leaves that notice clear.
                pendingRecoveryProbe = 0;
                if (previous == State::Pending && argProbeGeneration && !argReceiptProbe) {
                    pendingRecoveryProbe = *argProbeGeneration;
                }
                ++generation;
                conversationSettings = {};
                nextSettingsRead = {};
                AudioManager::get().setBackgroundVolume(40);
                apiDown = true;
                apiDownProbe = argProbeGeneration.value_or(0);
                apiDownFromReceipt = argProbeGeneration.has_value() && argReceiptProbe;
                current = Result{};
                logChangeLocked(current);
                lost = true;
            } else if (!ignored && socketOpen && apiDown) {
                apiDown = false;
                apiDownProbe = 0;
                apiDownFromReceipt = false;
                pendingRecoveryProbe = 0;
                current = Result{};
                current.state = State::Pending;
                probeGeneration = generation;
            }
        }
        if (ignored) {
            spdlog::info("server_handshake_recheck_ignored reason=stale_probe generation={}", argProbeGeneration.value_or(0));
            return false;
        }
        if (lost) {
            InteractCompositions::get().onConnectionLost();
            return true;
        }
        if (probeGeneration == 0) {
            return true;
        }
        spdlog::info("server_handshake_recheck reason=api_reachable");
        requestHealth(probeGeneration, HealthRequest::Reachable);
        return true;
    }

    bool ServerHandshake::recheckApiDown(std::uint64_t argGeneration) {
        // One probe for the generation the receipt wait published. The socket has to be open, and the
        // handshake has to be down or already offline. A failed receipt probe leaves the down mark
        // set, so this call can still run. Pending is the connect's own health request and is not
        // asked again from here.
        std::uint64_t probeGeneration = 0;
        {
            std::lock_guard lock(stateMutex);
            const bool needsProbe = apiDown || current.state == State::Offline;
            if (!socketOpen || apiRecheckQueued || generation != argGeneration || !needsProbe) {
                const char* reason = "already_queued";
                if (!socketOpen) {
                    reason = "socket_down";
                } else if (generation != argGeneration) {
                    reason = "generation";
                } else if (!needsProbe) {
                    reason = "api_up";
                }
                spdlog::info("server_handshake_recheck_skipped reason={}", reason);
                return false;
            }
            apiRecheckQueued = true;
            apiRecheckGeneration = argGeneration;
            probeGeneration = argGeneration;
        }
        spdlog::info("server_handshake_recheck reason=interact_receipt generation={}", probeGeneration);
        if (!requestHealth(probeGeneration, HealthRequest::Receipt)) {
            std::lock_guard lock(stateMutex);
            if (InteractRun::healthProbeMayReleaseReceipt(InteractRun::HealthProbeRole::Receipt, probeGeneration, apiRecheckGeneration,
                    apiRecheckQueued)) {
                apiRecheckQueued = false;
                apiRecheckGeneration = 0;
            }
            return false;
        }
        return true;
    }

    bool ServerHandshake::requestHealth(std::uint64_t argGeneration, HealthRequest argRequest) {
        // Goes through the shared API queue in order with the other requests. It is never withdrawn
        // by a game load, because the server build does not belong to a save. A receipt probe and a
        // reachable probe each bring their own link report. Their callbacks clear different marks.
        ApiClient::LinkHandler link;
        if (argRequest != HealthRequest::Connect) {
            const bool receipt = argRequest == HealthRequest::Receipt;
            link = [argGeneration, receipt](const ApiResponse& argResponse, const std::string& argPath) {
                ConnectionNotice::get().onApiResult(argResponse, argPath, argGeneration, receipt);
            };
        }
        const bool queued = ApiClient::get().get(
            ConnectionNotice::HEALTH_PATH,
            [argGeneration, argRequest](const ApiResponse& argResponse) {
                auto& handshake = ServerHandshake::get();
                bool receiptOwned = false;
                if (argRequest == HealthRequest::Receipt) {
                    std::lock_guard lock(handshake.stateMutex);
                    if (InteractRun::healthProbeMayReleaseReceipt(InteractRun::HealthProbeRole::Receipt, argGeneration,
                            handshake.apiRecheckGeneration, handshake.apiRecheckQueued)) {
                        handshake.apiRecheckQueued = false;
                        handshake.apiRecheckGeneration = 0;
                        receiptOwned = true;
                    }
                } else if (argRequest == HealthRequest::Reachable && !argResponse.withdrawn && !argResponse.connected) {
                    // This callback does not touch the receipt queue. A receipt-owned down mark stays set.
                    handshake.onRecheckFailed(argGeneration);
                }
                handshake.onHealthAnswer(argGeneration, argResponse);
                if (receiptOwned) {
                    // A failed receipt probe leaves apiDown set. A withdrawn probe was not sent.
                    // A success counts only when this handshake accepted it. An ignored success on an
                    // open socket that is still down asks the receipt wait for its next delay.
                    bool retry = false;
                    {
                        std::lock_guard lock(handshake.stateMutex);
                        const bool reported = InteractRun::healthProbeMayReport(InteractRun::HealthProbeRole::Receipt,
                            !argResponse.withdrawn && argResponse.connected, argGeneration, handshake.generation, handshake.socketOpen);
                        const bool openAndDown = handshake.socketOpen &&
                            (handshake.apiDown || handshake.current.state == ServerHandshake::State::Offline);
                        retry = InteractRun::receiptProbeArmsRetry(argResponse.withdrawn, argResponse.connected, reported, openAndDown);
                    }
                    if (!argResponse.withdrawn && !argResponse.connected) {
                        spdlog::info("server_handshake_recheck_held reason=receipt generation={}", argGeneration);
                    }
                    InteractCompositions::get().onReceiptHealthProbe(argGeneration, !retry);
                }
            },
            0, std::move(link));
        if (!queued) {
            spdlog::warn("server_handshake_skipped reason=request_refused");
        }
        return queued;
    }

    void ServerHandshake::onRecheckFailed(std::uint64_t argGeneration) {
        // ApiClient told onApiResult() about this same failure just before this callback, on the same
        // worker, so the generation is one past the probe when this reachable probe still owns it.
        // A receipt-owned mark is not cleared here. The next ordinary success still asks for health.
        // A pending recovery that this probe moved to offline tells the sealed receipt only after the lock.
        bool wakeReceipt = false;
        {
            std::lock_guard lock(stateMutex);
            const auto owner = apiDownFromReceipt ? InteractRun::HealthProbeRole::Receipt : InteractRun::HealthProbeRole::Reachable;
            if (!InteractRun::healthProbeMayDisarm(InteractRun::HealthProbeRole::Reachable, argGeneration, generation, socketOpen, owner,
                    apiDownProbe)) {
                spdlog::info("server_handshake_recheck_failed ignored=stale generation={}", argGeneration);
                return;
            }
            wakeReceipt = pendingRecoveryProbe == argGeneration && socketOpen && current.state == State::Offline;
            if (pendingRecoveryProbe == argGeneration) {
                pendingRecoveryProbe = 0;
            }
            apiDown = false;
            apiDownProbe = 0;
            apiDownFromReceipt = false;
            spdlog::info("server_handshake_recheck_failed");
        }
        if (wakeReceipt) {
            InteractCompositions::get().onRecoveryProbeFailed();
        }
    }

    void ServerHandshake::onSocketDisconnected() {
        // Every failed retry lands here too; only the first one after a connection changes the log.
        {
            std::lock_guard lock(stateMutex);
            ++generation;
            conversationSettings = {};
            nextSettingsRead = {};
            AudioManager::get().setBackgroundVolume(40);
            socketOpen = false;
            apiDown = false;
            apiRecheckQueued = false;
            apiRecheckGeneration = 0;
            apiDownProbe = 0;
            apiDownFromReceipt = false;
            pendingRecoveryProbe = 0;
            current = Result{};
            logChangeLocked(current);
        }
        // The lock is released first. A dropped connection does not post an Interact receipt.
        InteractCompositions::get().onConnectionLost();
        PluginSync::get().onConnectionLost();
        AutoImportSync::get().onConnectionLost();
    }

    std::uint64_t ServerHandshake::connectionGeneration() const {
        // Read under the lock so the value always belongs to a finished connect, disconnect or API
        // failure.
        std::lock_guard lock(stateMutex);
        return generation;
    }

    void ServerHandshake::onHealthAnswer(std::uint64_t argGeneration, const ApiResponse& argResponse) {
        // A withdrawn request reached nothing and says nothing. An answer asked before the last
        // connect, disconnect or API failure, or one that arrives while the socket is down, would
        // describe a server that may be gone.
        if (argResponse.withdrawn) {
            return;
        }
        const auto result = classify(argResponse);
        bool offerCompositions = false;
        std::uint64_t toldGeneration = 0;
        {
            std::lock_guard lock(stateMutex);
            if (argGeneration != generation || !socketOpen) {
                spdlog::debug("server_handshake_answer_ignored reason=stale_answer");
                return;
            }
            current = result;
            logChangeLocked(current);
            offerCompositions = current.state == State::Compatible && (current.interactCompositions || current.interactPlan);
            toldGeneration = generation;
        }
        refreshConversations(true);
        if (offerCompositions) {
            InteractCompositions::get().onHandshake(toldGeneration);
        } else {
            InteractCompositions::get().clearOffers();
        }
        // The Interact power follows interact_plan and the server's interact.config on every answer.
        std::optional<std::uint64_t> planGeneration;
        if (result.state == State::Compatible && result.interactPlan) {
            planGeneration = toldGeneration;
        }
        InteractPower::get().onHandshake(planGeneration, result.state == State::Compatible);
        // A compatible server is asked for its vanilla quest switches again; anything else keeps them as read.
        if (result.state == State::Compatible) {
            VanillaQuestDialogue::get().refreshSettings("connect");
            QuestMilestones::get().onHandshake();
            // The navmesh graph is checked with each compatible server, and uploaded when it does not have it.
            BglNavGraph::get().onServerReady();
        }
        // Open mic reads its settings from a server that reports them, and stops for any other answer.
        OpenMic::get().refreshSettings("connect");
        // Plugin sync runs once per connection that offers it; a compatible or legacy server without it is too old.
        auto support = PluginSync::ServerSupport::Unknown;
        if (result.state == State::Compatible) {
            support = result.pluginSync ? PluginSync::ServerSupport::Available : PluginSync::ServerSupport::Missing;
        } else if (result.state == State::Legacy) {
            support = PluginSync::ServerSupport::Missing;
        }
        // Compare product versions, never build stamps. Protocol incompatibility takes precedence.
        std::string warning;
        const auto server = releaseNumber(result.productVersion);
        const auto client = releaseNumber(CHIM_PRODUCT_VERSION);
        const bool incompatible = result.state == State::Mismatch;
        if (incompatible || (result.state == State::Compatible && server && client && *server != *client)) {
            const bool updateMod = incompatible ? result.minClientProtocol > CLIENT_PROTOCOL : *server > *client;
            warning = updateMod ? "Update the CHIM mod." : "Update CHIM in DwemerDistro.";
            if (incompatible) {
                warning += "\nYour mod and server are incompatible.";
            } else {
                warning += updateMod ? "\nYour mod is older than your server." : "\nYour server is older than your mod.";
            }
            if (server) {
                warning += std::format("\n\nMod {} · Server {}", CHIM_PRODUCT_VERSION, result.productVersion);
            }
        }
        PluginSync::get().onHandshake(toldGeneration, support, std::move(warning), incompatible);
        AutoImportSync::get().onHandshake(toldGeneration, result.state == State::Compatible && result.csvAutoImport);
    }

    std::string ServerHandshake::serverVersion() const {
        // A mismatching server still told its version truthfully, so it is returned as well.
        std::lock_guard lock(stateMutex);
        if (current.state == State::Compatible || current.state == State::Mismatch) {
            return current.version;
        }
        return UNKNOWN_VERSION;
    }

    std::optional<std::uint64_t> ServerHandshake::actorPowerObservationGeneration() const {
        // Every connect, disconnect and API failure raises the generation and resets current, and an
        // API recovery leaves current pending, so only an answer kept for this open connection counts.
        std::lock_guard lock(stateMutex);
        if (!socketOpen || apiDown || current.state != State::Compatible || !current.actorPowerObservation) {
            return std::nullopt;
        }
        return generation;
    }

    std::optional<std::uint64_t> ServerHandshake::nearbyEquippedItemsGeneration() const {
        // The same rule as actorPowerObservationGeneration(), for the nearby_equipped_items capability.
        std::lock_guard lock(stateMutex);
        if (!socketOpen || apiDown || current.state != State::Compatible || !current.nearbyEquippedItems) {
            return std::nullopt;
        }
        return generation;
    }

    std::optional<std::uint64_t> ServerHandshake::npcPerceptionGeneration() const {
        // The same rule as nearbyEquippedItemsGeneration(), for the npc_perception capability.
        std::lock_guard lock(stateMutex);
        if (!socketOpen || apiDown || current.state != State::Compatible || !current.npcPerception) {
            return std::nullopt;
        }
        return generation;
    }

    std::optional<std::uint64_t> ServerHandshake::sceneObservationGeneration() const {
        // The same rule as nearbyEquippedItemsGeneration(), for the scene_observation capability.
        std::lock_guard lock(stateMutex);
        if (!socketOpen || apiDown || current.state != State::Compatible || !current.sceneObservation) {
            return std::nullopt;
        }
        return generation;
    }

    std::optional<std::uint64_t> ServerHandshake::nearbyActorFactionsGeneration() const {
        // The same rule as nearbyEquippedItemsGeneration(), for the nearby_actor_factions capability.
        std::lock_guard lock(stateMutex);
        if (!socketOpen || apiDown || current.state != State::Compatible || !current.nearbyActorFactions) {
            return std::nullopt;
        }
        return generation;
    }

    std::optional<std::uint64_t> ServerHandshake::combatBarkGeneration() const {
        // Same rule as actorPowerObservationGeneration(): only an answer kept for this open connection,
        // with no API failure since, counts.
        std::lock_guard lock(stateMutex);
        if (!socketOpen || apiDown || current.state != State::Compatible || !current.combatBark) {
            return std::nullopt;
        }
        return generation;
    }

    std::optional<std::uint64_t> ServerHandshake::dialogueTargetEquipmentGeneration() const {
        // The same rule as actorPowerObservationGeneration(), for the dialogue_target_equipment capability.
        std::lock_guard lock(stateMutex);
        if (!socketOpen || apiDown || current.state != State::Compatible || !current.dialogueTargetEquipment) {
            return std::nullopt;
        }
        return generation;
    }

    std::optional<std::uint64_t> ServerHandshake::directorSceneNotesGeneration() const {
        std::lock_guard lock(stateMutex);
        if (!socketOpen || apiDown || current.state != State::Compatible || !current.directorSceneNotes) {
            return std::nullopt;
        }
        return generation;
    }

    bool ServerHandshake::chatDeliveryExtras() const {
        // Same connection rule as Continue Speaking: a compatible, open connection that reported the flag.
        std::lock_guard lock(stateMutex);
        return socketOpen && !apiDown && current.state == State::Compatible && current.chatDeliveryExtras;
    }

    bool ServerHandshake::playerCompliance() const {
        // Same connection rule as the delivery extras.
        std::lock_guard lock(stateMutex);
        return socketOpen && !apiDown && current.state == State::Compatible && current.playerCompliance;
    }

    std::optional<std::uint64_t> ServerHandshake::narratorActionsGeneration() const {
        // The same connection rule as toastGeneration(), for the typed narrator actions alone.
        std::lock_guard lock(stateMutex);
        if (!socketOpen || apiDown || current.state != State::Compatible || !current.narratorActions) {
            return std::nullopt;
        }
        return generation;
    }

    bool ServerHandshake::narratorNpcActions() const {
        // Read with the offer, which already holds the narrator_actions generation of this connection.
        std::lock_guard lock(stateMutex);
        return socketOpen && !apiDown && current.state == State::Compatible && current.narratorActions && current.narratorNpcActions;
    }

    std::optional<std::uint64_t> ServerHandshake::takeHeldItemGeneration() const {
        // The same connection rule as toastGeneration(), for take_held_item alone.
        std::lock_guard lock(stateMutex);
        if (!socketOpen || apiDown || current.state != State::Compatible || !current.takeHeldItem) {
            return std::nullopt;
        }
        return generation;
    }

    std::optional<std::uint64_t> ServerHandshake::pickUpItemGeneration() const {
        // The same connection rule as takeHeldItemGeneration(), for pick_up_item alone.
        std::lock_guard lock(stateMutex);
        if (!socketOpen || apiDown || current.state != State::Compatible || !current.pickUpItem) {
            return std::nullopt;
        }
        return generation;
    }

    std::optional<std::uint64_t> ServerHandshake::goThroughGeneration() const {
        // The same connection rule as takeHeldItemGeneration(), for go_through alone.
        std::lock_guard lock(stateMutex);
        if (!socketOpen || apiDown || current.state != State::Compatible || !current.goThrough) {
            return std::nullopt;
        }
        return generation;
    }

    bool ServerHandshake::autoChatSuggestions() const {
        std::lock_guard lock(stateMutex);
        return socketOpen && !apiDown && current.state == State::Compatible && current.autoChat && current.autoChatSuggestions;
    }

    bool ServerHandshake::autoChat() const {
        // Same connection rule as the delivery extras.
        std::lock_guard lock(stateMutex);
        return socketOpen && !apiDown && current.state == State::Compatible && current.autoChat;
    }

    bool ServerHandshake::npcHypnosis() const {
        std::lock_guard lock(stateMutex);
        return socketOpen && !apiDown && current.state == State::Compatible && current.npcHypnosis;
    }

    bool ServerHandshake::narratorCancel() const {
        std::lock_guard lock(stateMutex);
        return socketOpen && !apiDown && current.state == State::Compatible && current.narratorCancel;
    }

    bool ServerHandshake::narratorRetire() const {
        std::lock_guard lock(stateMutex);
        return socketOpen && !apiDown && current.state == State::Compatible && current.narratorRetire;
    }

    bool ServerHandshake::narratorTriggers() const {
        std::lock_guard lock(stateMutex);
        return socketOpen && !apiDown && current.state == State::Compatible && current.narratorTriggers;
    }

    bool ServerHandshake::narratorBooks() const {
        std::lock_guard lock(stateMutex);
        return socketOpen && !apiDown && current.state == State::Compatible && current.narratorBooks;
    }

    bool ServerHandshake::narratorGroup() const {
        std::lock_guard lock(stateMutex);
        return socketOpen && !apiDown && current.state == State::Compatible && current.narratorGroup;
    }

    bool ServerHandshake::narratorAutomaticSpeaker() const {
        std::lock_guard lock(stateMutex);
        return socketOpen && !apiDown && current.state == State::Compatible && current.narratorAutomaticSpeaker;
    }

    bool ServerHandshake::narratorPromptTexts() const {
        std::lock_guard lock(stateMutex);
        return socketOpen && !apiDown && current.state == State::Compatible && current.narratorPromptTexts;
    }

    bool ServerHandshake::distroAssistant() const {
        std::lock_guard lock(stateMutex);
        return socketOpen && !apiDown && current.state == State::Compatible && current.distroAssistant;
    }

    std::string ServerHandshake::assistantName() const {
        // The name is only meaningful while the assistant is offered on this connection.
        std::lock_guard lock(stateMutex);
        const bool offered = socketOpen && !apiDown && current.state == State::Compatible && current.distroAssistant;
        return offered ? current.assistantName : std::string();
    }

    bool ServerHandshake::assistantGameActions() const {
        // Only meaningful while the assistant itself is offered on this connection.
        std::lock_guard lock(stateMutex);
        return socketOpen && !apiDown && current.state == State::Compatible && current.distroAssistant && current.assistantGameActions;
    }

    bool ServerHandshake::assistantConsole() const {
        // Only meaningful while the assistant itself is offered on this connection.
        std::lock_guard lock(stateMutex);
        return socketOpen && !apiDown && current.state == State::Compatible && current.distroAssistant && current.assistantConsole;
    }

    bool ServerHandshake::assistantProgress() const {
        // Only meaningful while the assistant itself is offered on this connection.
        std::lock_guard lock(stateMutex);
        return socketOpen && !apiDown && current.state == State::Compatible && current.distroAssistant && current.assistantProgress;
    }

    std::optional<std::uint64_t> ServerHandshake::pluginSyncGeneration() const {
        // The same rule as nearbyEquippedItemsGeneration(), for the plugin_sync capability.
        std::lock_guard lock(stateMutex);
        if (!socketOpen || apiDown || current.state != State::Compatible || !current.pluginSync) {
            return std::nullopt;
        }
        return generation;
    }

    bool ServerHandshake::openMic() const {
        std::lock_guard lock(stateMutex);
        return socketOpen && !apiDown && current.state == State::Compatible && current.openMic;
    }

    bool ServerHandshake::eventComments() const {
        // Same connection rule as Auto Chat.
        std::lock_guard lock(stateMutex);
        return socketOpen && !apiDown && current.state == State::Compatible && current.eventComments;
    }

    bool ServerHandshake::pluginTurnRequests() const {
        std::lock_guard lock(stateMutex);
        return socketOpen && !apiDown && current.state == State::Compatible && current.pluginTurnRequests;
    }

    bool ServerHandshake::npcAutoGreeting() const {
        // Same connection rule as event comments.
        std::lock_guard lock(stateMutex);
        return socketOpen && !apiDown && current.state == State::Compatible && current.npcAutoGreeting;
    }

    bool ServerHandshake::eventCommentCandidates() const {
        std::lock_guard lock(stateMutex);
        return socketOpen && !apiDown && current.state == State::Compatible && current.eventCommentCandidates;
    }

    bool ServerHandshake::eventCommentType(std::string_view argEvent) const {
        static constexpr std::string_view FIRST_FOUR[] = {"level_up", "shout_learned", "word_learned", "bleedout"};
        std::lock_guard lock(stateMutex);
        if (!socketOpen || apiDown || current.state != State::Compatible || !current.eventComments) {
            return false;
        }
        if (current.eventCommentTypes.empty()) {
            return std::find(std::begin(FIRST_FOUR), std::end(FIRST_FOUR), argEvent) != std::end(FIRST_FOUR);
        }
        return std::find(current.eventCommentTypes.begin(), current.eventCommentTypes.end(), argEvent) != current.eventCommentTypes.end();
    }

    std::optional<std::uint64_t> ServerHandshake::smartWaitGeneration() const {
        // Same connection rule as Continue Speaking: only a compatible, open connection that reported the flag.
        std::lock_guard lock(stateMutex);
        if (!socketOpen || apiDown || current.state != State::Compatible || !current.smartWait) {
            return std::nullopt;
        }
        return generation;
    }

    bool ServerHandshake::playerSong() const {
        // Same connection rule as the delivery extras.
        std::lock_guard lock(stateMutex);
        return socketOpen && !apiDown && current.state == State::Compatible && current.playerSong;
    }

    std::optional<std::uint64_t> ServerHandshake::continueSpeakingGeneration() const {
        // Same connection rule as scene notes: only a compatible, open connection that reported the flag.
        std::lock_guard lock(stateMutex);
        if (!socketOpen || apiDown || current.state != State::Compatible || !current.continueSpeaking) {
            return std::nullopt;
        }
        return generation;
    }

    std::optional<std::uint64_t> ServerHandshake::continueSceneNoteGeneration() const {
        // A Continue Speaking turn names the scene note only on a connection that also takes Continue Speaking.
        std::lock_guard lock(stateMutex);
        if (!socketOpen || apiDown || current.state != State::Compatible || !current.continueSpeaking || !current.continueSceneNote) {
            return std::nullopt;
        }
        return generation;
    }

    // Never expose a partial answer to the mixer, speech workers or the game thread.
    ServerHandshake::Conversations ServerHandshake::conversations() const {
        std::lock_guard lock(stateMutex);
        return socketOpen && !apiDown && current.state == State::Compatible && current.multichat ? conversationSettings : Conversations{};
    }

    void ServerHandshake::refreshConversations(bool argImmediate) {
        constexpr auto path = "/api/v1/dialogue/settings";
        std::uint64_t connection;
        std::uint64_t ticket;
        {
            std::lock_guard lock(stateMutex);
            const auto now = std::chrono::steady_clock::now();
            if (!socketOpen || apiDown || current.state != State::Compatible || !current.multichat ||
                (!argImmediate && now < nextSettingsRead)) {
                return;
            }
            nextSettingsRead = now + std::chrono::seconds(15);
            connection = generation;
            ticket = ++settingsTicket;
        }
        const auto receive = [this, connection, ticket](const ApiResponse& argResponse) {
            const auto& body = argResponse.body;
            Conversations next;
            bool valid = argResponse.status == 200 && body.is_object() && body.contains("type") && body.at("type") == "dialogue.settings";
            const auto number = [&](const char* name, auto& value, int minimum, int maximum) {
                const auto found = body.find(name);
                if (found == body.end() || !found->is_number()) {
                    valid = false;
                    return;
                }
                const auto raw = found->get<double>();
                if (!(raw >= minimum && raw <= maximum) || (std::is_integral_v<std::remove_reference_t<decltype(value)>> && raw != std::floor(raw))) {
                    valid = false;
                    return;
                }
                value = static_cast<std::remove_reference_t<decltype(value)>>(raw);
            };
            const auto flag = [&](const char* name, bool& value) {
                const auto found = body.find(name);
                if (found == body.end() || !found->is_boolean()) {
                    valid = false;
                    return;
                }
                value = found->get<bool>();
            };
            if (valid) {
                flag("enabled", next.enabled);
                flag("sneaking", next.sneaking);
                flag("combat", next.combat);
                number("max_turns", next.maxTurns, 0, 1000);
                number("background", next.background, 0, 2);
                number("delay", next.delay, 0, 900);
                number("volume", next.volume, 1, 60);
                number("group_size", next.groupSize, 2, 6);
                number("members", next.members, 1, 6);
                number("orders", next.orders, 1, 5);
                number("voices", next.voices, 1, 4);
                number("generations", next.generations, 1, 2);
                number("variation", next.variation, 0, 50);
                number("overlap", next.overlap, 0, 100);
                number("overlap_ms", next.overlapMs, 0, 400);
                number("gap", next.gap, 0, 3);
            }
            next.ready = valid;
            bool start = false;
            {
                std::lock_guard lock(stateMutex);
                if (connection != generation || ticket != settingsTicket || !socketOpen || !current.multichat) {
                    return;
                }
                start = valid && !conversationSettings.ready;
                conversationSettings = valid ? next : Conversations{};
                AudioManager::get().setBackgroundVolume(conversationSettings.volume);
            }
            if (!valid) {
                spdlog::warn("config_read_failed section=conversations status={}", argResponse.status);
            } else if (start) {
                DirectorSceneRequest::startMultichat();
                spdlog::info("conversation_settings enabled={} background={} max_turns={}", next.enabled, next.background, next.maxTurns);
            }
        };
        if (!ApiClient::get().get(path, receive)) {
            spdlog::warn("config_read_failed section=conversations reason=queue");
        }
    }

    bool ServerHandshake::multichatAvailable() const {
        // A missing capability keeps old servers on the single-scene path.
        std::lock_guard lock(stateMutex);
        return socketOpen && !apiDown && current.state == State::Compatible && current.multichat && conversationSettings.ready;
    }

    std::optional<std::uint64_t> ServerHandshake::directorSceneGeneration() const {
        // Same connection rule as scene notes. A missing or non-boolean director_scene leaves this empty.
        std::lock_guard lock(stateMutex);
        if (!socketOpen || apiDown || current.state != State::Compatible || !current.directorScene) {
            return std::nullopt;
        }
        return generation;
    }

    std::optional<std::uint64_t> ServerHandshake::directorSceneSleepGeneration() const {
        // Same connection rule as a Director scene. A missing or non-boolean director_scene_sleep leaves this empty.
        std::lock_guard lock(stateMutex);
        if (!socketOpen || apiDown || current.state != State::Compatible || !current.directorSceneSleep) {
            return std::nullopt;
        }
        return generation;
    }


    std::optional<std::uint64_t> ServerHandshake::inlineNarrationPartsGeneration() const {
        // The same rule as actorPowerObservationGeneration(), for the inline_narration_parts capability.
        std::lock_guard lock(stateMutex);
        if (!socketOpen || apiDown || current.state != State::Compatible || !current.inlineNarrationParts) {
            return std::nullopt;
        }
        return generation;
    }

    std::optional<std::uint64_t> ServerHandshake::inlineNarrationPartReceiptsGeneration() const {
        // The same connection generation rule, for inline_narration_part_receipts alone.
        std::lock_guard lock(stateMutex);
        if (!socketOpen || apiDown || current.state != State::Compatible || !current.inlineNarrationPartReceipts) {
            return std::nullopt;
        }
        return generation;
    }

    std::optional<std::uint64_t> ServerHandshake::actionReceiptsGeneration() const {
        std::lock_guard lock(stateMutex);
        if (!socketOpen || apiDown || current.state != State::Compatible || !current.actionReceipts) {
            return std::nullopt;
        }
        return generation;
    }

    std::optional<std::uint64_t> ServerHandshake::inspectSurroundingsGeneration() const {
        // The same connection rule as actionReceiptsGeneration(), for inspect_surroundings alone.
        std::lock_guard lock(stateMutex);
        if (!socketOpen || apiDown || current.state != State::Compatible || !current.inspectSurroundings) {
            return std::nullopt;
        }
        return generation;
    }

    std::optional<std::uint64_t> ServerHandshake::checkInventoryGeneration() const {
        // The same connection rule as actionReceiptsGeneration(), for check_inventory alone.
        std::lock_guard lock(stateMutex);
        if (!socketOpen || apiDown || current.state != State::Compatible || !current.checkInventory) {
            return std::nullopt;
        }
        return generation;
    }

    std::optional<std::uint64_t> ServerHandshake::checkInventoryDetailGeneration() const {
        // The same connection rule as checkInventoryGeneration(), for check_inventory_detail alone.
        std::lock_guard lock(stateMutex);
        if (!socketOpen || apiDown || current.state != State::Compatible || !current.checkInventoryDetail) {
            return std::nullopt;
        }
        return generation;
    }

    std::optional<std::uint64_t> ServerHandshake::endConversationGeneration() const {
        // The same connection rule as actionReceiptsGeneration(), for end_conversation alone.
        std::lock_guard lock(stateMutex);
        if (!socketOpen || apiDown || current.state != State::Compatible || !current.endConversation) {
            return std::nullopt;
        }
        return generation;
    }

    std::optional<std::uint64_t> ServerHandshake::sheatheWeaponGeneration() const {
        // The same connection rule as actionReceiptsGeneration(), for sheathe_weapon alone.
        std::lock_guard lock(stateMutex);
        if (!socketOpen || apiDown || current.state != State::Compatible || !current.sheatheWeapon) {
            return std::nullopt;
        }
        return generation;
    }

    std::optional<std::uint64_t> ServerHandshake::interactCompositionsGeneration() const {
        // JSON true on this connection only. A number or a missing field leaves compositions off.
        std::lock_guard lock(stateMutex);
        if (!socketOpen || apiDown || current.state != State::Compatible || !current.interactCompositions) {
            return std::nullopt;
        }
        return generation;
    }

    std::optional<std::uint64_t> ServerHandshake::interactPlanGeneration() const {
        // JSON true on this connection only. A number or a missing field leaves the free-text plan off.
        std::lock_guard lock(stateMutex);
        if (!socketOpen || apiDown || current.state != State::Compatible || !current.interactPlan) {
            return std::nullopt;
        }
        return generation;
    }

    std::optional<std::uint64_t> ServerHandshake::interactRunsGeneration() const {
        // Either Interact capability posts runs and receipts. A server with neither has no receipt route for them.
        std::lock_guard lock(stateMutex);
        if (!socketOpen || apiDown || current.state != State::Compatible || (!current.interactCompositions && !current.interactPlan)) {
            return std::nullopt;
        }
        return generation;
    }

    bool ServerHandshake::interactPlanAbsent() const {
        // Only a kept compatible answer can say the capability is missing. Pending and offline say nothing.
        std::lock_guard lock(stateMutex);
        return socketOpen && !apiDown && current.state == State::Compatible && !current.interactPlan;
    }

    std::optional<std::uint64_t> ServerHandshake::openInventoryGeneration() const {
        // The same connection rule as actionReceiptsGeneration(), for open_inventory alone.
        std::lock_guard lock(stateMutex);
        if (!socketOpen || apiDown || current.state != State::Compatible || !current.openInventory) {
            return std::nullopt;
        }
        return generation;
    }

    std::optional<std::uint64_t> ServerHandshake::acceptGiftGeneration() const {
        // The same connection rule as actionReceiptsGeneration(), for accept_gift alone.
        std::lock_guard lock(stateMutex);
        if (!socketOpen || apiDown || current.state != State::Compatible || !current.acceptGift) {
            return std::nullopt;
        }
        return generation;
    }

    std::optional<std::uint64_t> ServerHandshake::equipGearGeneration() const {
        // The same connection rule as actionReceiptsGeneration(), for equip_gear alone.
        std::lock_guard lock(stateMutex);
        if (!socketOpen || apiDown || current.state != State::Compatible || !current.equipGear) {
            return std::nullopt;
        }
        return generation;
    }

    std::optional<std::uint64_t> ServerHandshake::removeGearGeneration() const {
        // The same connection rule as actionReceiptsGeneration(), for remove_gear alone.
        std::lock_guard lock(stateMutex);
        if (!socketOpen || apiDown || current.state != State::Compatible || !current.removeGear) {
            return std::nullopt;
        }
        return generation;
    }

    std::optional<std::uint64_t> ServerHandshake::consumeGeneration() const {
        // The same connection rule as actionReceiptsGeneration(), for consume alone.
        std::lock_guard lock(stateMutex);
        if (!socketOpen || apiDown || current.state != State::Compatible || !current.consume) {
            return std::nullopt;
        }
        return generation;
    }

    std::optional<std::uint64_t> ServerHandshake::comeCloserGeneration() const {
        // The same connection rule as actionReceiptsGeneration(), for come_closer alone.
        std::lock_guard lock(stateMutex);
        if (!socketOpen || apiDown || current.state != State::Compatible || !current.comeCloser) {
            return std::nullopt;
        }
        return generation;
    }

    std::optional<std::uint64_t> ServerHandshake::travelToGeneration() const {
        // The same connection rule as actionReceiptsGeneration(), for travel_to alone.
        std::lock_guard lock(stateMutex);
        if (!socketOpen || apiDown || current.state != State::Compatible || !current.travelTo) {
            return std::nullopt;
        }
        return generation;
    }

    std::optional<std::uint64_t> ServerHandshake::moveToGeneration() const {
        // The same connection rule as actionReceiptsGeneration(), for move_to alone.
        std::lock_guard lock(stateMutex);
        if (!socketOpen || apiDown || current.state != State::Compatible || !current.moveTo) {
            return std::nullopt;
        }
        return generation;
    }

    std::optional<std::uint64_t> ServerHandshake::setPaceGeneration() const {
        // The same connection rule as actionReceiptsGeneration(), for set_pace alone.
        std::lock_guard lock(stateMutex);
        if (!socketOpen || apiDown || current.state != State::Compatible || !current.setPace) {
            return std::nullopt;
        }
        return generation;
    }

    std::optional<std::uint64_t> ServerHandshake::toastGeneration() const {
        // The same connection rule as actionReceiptsGeneration(), for toast alone.
        std::lock_guard lock(stateMutex);
        if (!socketOpen || apiDown || current.state != State::Compatible || !current.toast) {
            return std::nullopt;
        }
        return generation;
    }

    std::optional<std::uint64_t> ServerHandshake::forgiveCrimeGeneration() const {
        // The same connection rule as actionReceiptsGeneration(), for forgive_crime alone.
        std::lock_guard lock(stateMutex);
        if (!socketOpen || apiDown || current.state != State::Compatible || !current.forgiveCrime) {
            return std::nullopt;
        }
        return generation;
    }

    std::optional<std::uint64_t> ServerHandshake::addBountyGeneration() const {
        // The same connection rule as actionReceiptsGeneration(), for add_bounty alone.
        std::lock_guard lock(stateMutex);
        if (!socketOpen || apiDown || current.state != State::Compatible || !current.addBounty) {
            return std::nullopt;
        }
        return generation;
    }

    std::optional<std::uint64_t> ServerHandshake::payBountyGeneration() const {
        // The same connection rule as actionReceiptsGeneration(), for pay_bounty alone.
        std::lock_guard lock(stateMutex);
        if (!socketOpen || apiDown || current.state != State::Compatible || !current.payBounty) {
            return std::nullopt;
        }
        return generation;
    }

    std::optional<std::uint64_t> ServerHandshake::giveGoldToGeneration() const {
        // The same connection rule as actionReceiptsGeneration(), for give_gold_to alone.
        std::lock_guard lock(stateMutex);
        if (!socketOpen || apiDown || current.state != State::Compatible || !current.giveGoldTo) {
            return std::nullopt;
        }
        return generation;
    }

    std::optional<std::uint64_t> ServerHandshake::giveItemToGeneration() const {
        // The same connection rule as actionReceiptsGeneration(), for give_item_to alone.
        std::lock_guard lock(stateMutex);
        if (!socketOpen || apiDown || current.state != State::Compatible || !current.giveItemTo) {
            return std::nullopt;
        }
        return generation;
    }

    std::optional<std::uint64_t> ServerHandshake::npcTasksGeneration() const {
        // The same connection rule as actionReceiptsGeneration(), for npc_tasks alone.
        std::lock_guard lock(stateMutex);
        if (!socketOpen || apiDown || current.state != State::Compatible || !current.npcTasks) {
            return std::nullopt;
        }
        return generation;
    }

    std::optional<std::uint64_t> ServerHandshake::followActorGeneration() const {
        // The same connection rule as actionReceiptsGeneration(), for follow_actor alone.
        std::lock_guard lock(stateMutex);
        if (!socketOpen || apiDown || current.state != State::Compatible || !current.followActor) {
            return std::nullopt;
        }
        return generation;
    }

    bool ServerHandshake::combatDecideFirst() const {
        std::lock_guard lock(stateMutex);
        return socketOpen && !apiDown && current.state == State::Compatible && current.combatDecideFirst;
    }

    std::optional<std::uint64_t> ServerHandshake::combatActionsGeneration() const {
        // The same connection rule as actionReceiptsGeneration(), for combat_actions alone.
        std::lock_guard lock(stateMutex);
        if (!socketOpen || apiDown || current.state != State::Compatible || !current.combatActions) {
            return std::nullopt;
        }
        return generation;
    }

    std::optional<std::uint64_t> ServerHandshake::vampireFeedGeneration() const {
        // The same connection rule as actionReceiptsGeneration(), for vampire_feed alone.
        std::lock_guard lock(stateMutex);
        if (!socketOpen || apiDown || current.state != State::Compatible || !current.vampireFeed) {
            return std::nullopt;
        }
        return generation;
    }

    std::optional<std::uint64_t> ServerHandshake::castSpellGeneration() const {
        // The same connection rule as actionReceiptsGeneration(), for cast_spell alone.
        std::lock_guard lock(stateMutex);
        if (!socketOpen || apiDown || current.state != State::Compatible || !current.castSpell) {
            return std::nullopt;
        }
        return generation;
    }

    std::optional<std::uint64_t> ServerHandshake::takeGoldFromPlayerGeneration() const {
        // The same connection rule as actionReceiptsGeneration(), for take_gold_from_player alone.
        std::lock_guard lock(stateMutex);
        if (!socketOpen || apiDown || current.state != State::Compatible || !current.takeGoldFromPlayer) {
            return std::nullopt;
        }
        return generation;
    }

    std::optional<std::uint64_t> ServerHandshake::rentRoomGeneration() const {
        // The same connection rule as actionReceiptsGeneration(), for rent_room alone.
        std::lock_guard lock(stateMutex);
        if (!socketOpen || apiDown || current.state != State::Compatible || !current.rentRoom) {
            return std::nullopt;
        }
        return generation;
    }

    std::optional<std::uint64_t> ServerHandshake::hireCarriageGeneration() const {
        std::lock_guard lock(stateMutex);
        if (!socketOpen || apiDown || current.state != State::Compatible || !current.hireCarriage) {
            return std::nullopt;
        }
        return generation;
    }

    std::optional<std::uint64_t> ServerHandshake::hireFerryGeneration() const {
        // An old, disconnected or incompatible server cannot offer a ferry trip.
        std::lock_guard lock(stateMutex);
        if (!socketOpen || apiDown || current.state != State::Compatible || !current.hireFerry) {
            return std::nullopt;
        }
        return generation;
    }

    std::optional<std::uint64_t> ServerHandshake::seatOutcomesGeneration() const {
        std::lock_guard lock(stateMutex);
        if (!socketOpen || apiDown || current.state != State::Compatible || !current.seatOutcomes || !current.actionReceipts) {
            return std::nullopt;
        }
        return generation;
    }

    // Older servers continue to receive the ordinary single-listener request.
    std::optional<std::uint64_t> ServerHandshake::groupOrdersGeneration() const {
        std::lock_guard lock(stateMutex);
        if (!socketOpen || apiDown || current.state != State::Compatible || !current.groupOrders || !current.actionReceipts) {
            return std::nullopt;
        }
        return generation;
    }

    std::optional<std::uint64_t> ServerHandshake::sleepOrdersGeneration() const {
        std::lock_guard lock(stateMutex);
        if (!socketOpen || apiDown || current.state != State::Compatible || !current.sleepOrders || !current.actionReceipts) {
            return std::nullopt;
        }
        return generation;
    }

    std::optional<std::uint64_t> ServerHandshake::returnBackHomeGeneration() const {
        std::lock_guard lock(stateMutex);
        if (!socketOpen || apiDown || current.state != State::Compatible || !current.returnBackHome) {
            return std::nullopt;
        }
        return generation;
    }

    std::optional<std::uint64_t> ServerHandshake::makeFollowerGeneration() const {
        // An old, disconnected or incompatible server cannot authorize a follower recruitment.
        std::lock_guard lock(stateMutex);
        if (!socketOpen || apiDown || current.state != State::Compatible || !current.makeFollower) {
            return std::nullopt;
        }
        return generation;
    }

    std::optional<std::uint64_t> ServerHandshake::arrestPlayerGeneration() const {
        // The same connection rule as actionReceiptsGeneration(), for arrest_player alone.
        std::lock_guard lock(stateMutex);
        if (!socketOpen || apiDown || current.state != State::Compatible || !current.arrestPlayer) {
            return std::nullopt;
        }
        return generation;
    }

    std::optional<std::uint64_t> ServerHandshake::trainingGeneration() const {
        // The same connection rule as actionReceiptsGeneration(), for training alone.
        std::lock_guard lock(stateMutex);
        if (!socketOpen || apiDown || current.state != State::Compatible || !current.training) {
            return std::nullopt;
        }
        return generation;
    }

    std::optional<std::uint64_t> ServerHandshake::useSoulGazeGeneration() const {
        // The same connection rule as actionReceiptsGeneration(), for use_soulgaze alone.
        std::lock_guard lock(stateMutex);
        if (!socketOpen || apiDown || current.state != State::Compatible || !current.useSoulGaze) {
            return std::nullopt;
        }
        return generation;
    }

    std::optional<std::uint64_t> ServerHandshake::timeSkipNearbyGeneration() const {
        // The same connection rule as actionReceiptsGeneration(), for time_skip_nearby alone.
        std::lock_guard lock(stateMutex);
        if (!socketOpen || apiDown || current.state != State::Compatible || !current.timeSkipNearby) {
            return std::nullopt;
        }
        return generation;
    }

    ServerHandshake::NarratorAuthoredSync ServerHandshake::narratorAuthoredSync() const {
        // Pending and Offline wait. An explicit compatible capability enables sync.
        std::lock_guard lock(stateMutex);
        if (!socketOpen || apiDown || current.state == State::Offline) {
            return NarratorAuthoredSync::Offline;
        }
        if (current.state == State::Pending) {
            return NarratorAuthoredSync::Pending;
        }
        if (current.state != State::Compatible) {
            return NarratorAuthoredSync::Disabled;
        }
        return current.narratorSyncAuthored ? NarratorAuthoredSync::Enabled : NarratorAuthoredSync::Disabled;
    }

    const char* ServerHandshake::stateName(State argState) {
        // Lower-case words, as the other log keys of the plugin.
        switch (argState) {
            case State::Pending:
                return "pending";
            case State::Compatible:
                return "compatible";
            case State::Mismatch:
                return "mismatch";
            case State::Legacy:
                return "legacy";
            case State::Malformed:
                return "malformed";
            case State::Offline:
                return "offline";
        }
        return "unknown";
    }

    void ServerHandshake::logChangeLocked(const Result& argResult) {
        // The chat check asks again on every opening; an unchanged outcome is not logged again. A
        // mismatch is a warning because features may then fail in ways the server cannot explain.
        if (anythingLogged && logged.state == argResult.state && logged.version == argResult.version && logged.protocol == argResult.protocol
            && logged.minClientProtocol == argResult.minClientProtocol && logged.actorPowerObservation == argResult.actorPowerObservation
            && logged.nearbyEquippedItems == argResult.nearbyEquippedItems && logged.npcPerception == argResult.npcPerception
            && logged.sceneObservation == argResult.sceneObservation
            && logged.nearbyActorFactions == argResult.nearbyActorFactions && logged.combatBark == argResult.combatBark
            && logged.dialogueTargetEquipment == argResult.dialogueTargetEquipment
            && logged.directorSceneSleep == argResult.directorSceneSleep
            && logged.inlineNarrationParts == argResult.inlineNarrationParts
            && logged.inlineNarrationPartReceipts == argResult.inlineNarrationPartReceipts
            && logged.inspectSurroundings == argResult.inspectSurroundings
            && logged.checkInventory == argResult.checkInventory
            && logged.checkInventoryDetail == argResult.checkInventoryDetail
            && logged.endConversation == argResult.endConversation
            && logged.sheatheWeapon == argResult.sheatheWeapon
            && logged.openInventory == argResult.openInventory
            && logged.acceptGift == argResult.acceptGift
            && logged.comeCloser == argResult.comeCloser
            && logged.travelTo == argResult.travelTo
            && logged.moveTo == argResult.moveTo
            && logged.setPace == argResult.setPace
            && logged.equipGear == argResult.equipGear
            && logged.removeGear == argResult.removeGear
            && logged.consume == argResult.consume
            && logged.toast == argResult.toast
            && logged.forgiveCrime == argResult.forgiveCrime
            && logged.addBounty == argResult.addBounty
            && logged.payBounty == argResult.payBounty
            && logged.giveGoldTo == argResult.giveGoldTo
            && logged.giveItemTo == argResult.giveItemTo
            && logged.npcTasks == argResult.npcTasks
            && logged.followActor == argResult.followActor
            && logged.combatActions == argResult.combatActions
            && logged.vampireFeed == argResult.vampireFeed
            && logged.combatDecideFirst == argResult.combatDecideFirst
            && logged.castSpell == argResult.castSpell
            && logged.takeGoldFromPlayer == argResult.takeGoldFromPlayer
            && logged.rentRoom == argResult.rentRoom
            && logged.hireCarriage == argResult.hireCarriage
            && logged.hireFerry == argResult.hireFerry
            && logged.makeFollower == argResult.makeFollower
            && logged.returnBackHome == argResult.returnBackHome
            && logged.seatOutcomes == argResult.seatOutcomes
            && logged.groupOrders == argResult.groupOrders
            && logged.sleepOrders == argResult.sleepOrders
            && logged.arrestPlayer == argResult.arrestPlayer
            && logged.training == argResult.training
            && logged.useSoulGaze == argResult.useSoulGaze
            && logged.timeSkipNearby == argResult.timeSkipNearby
            && logged.interactCompositions == argResult.interactCompositions
            && logged.interactPlan == argResult.interactPlan
            && logged.narratorSyncAuthored == argResult.narratorSyncAuthored
            && logged.narratorCancel == argResult.narratorCancel
            && logged.narratorRetire == argResult.narratorRetire
            && logged.narratorTriggers == argResult.narratorTriggers
            && logged.narratorBooks == argResult.narratorBooks
            && logged.narratorPromptTexts == argResult.narratorPromptTexts
            && logged.narratorGroup == argResult.narratorGroup
            && logged.narratorAutomaticSpeaker == argResult.narratorAutomaticSpeaker
            && logged.narratorActions == argResult.narratorActions
            && logged.distroAssistant == argResult.distroAssistant
            && logged.assistantName == argResult.assistantName
            && logged.assistantGameActions == argResult.assistantGameActions
            && logged.assistantConsole == argResult.assistantConsole
            && logged.assistantProgress == argResult.assistantProgress) {
            return;
        }
        anythingLogged = true;
        logged = argResult;
        switch (argResult.state) {
            case State::Compatible:
                spdlog::info("server_handshake state=compatible version={} protocol={} min_client_protocol={} actor_power_observation={} "
                             "nearby_equipped_items={} nearby_actor_factions={} combat_bark={} dialogue_target_equipment={} inline_narration_parts={} "
                             "inline_narration_part_receipts={} inspect_surroundings={} check_inventory={} check_inventory_detail={} end_conversation={} "
                             "sheathe_weapon={} come_closer={} equip_gear={} remove_gear={} consume={} toast={} forgive_crime={} add_bounty={} pay_bounty={} give_gold_to={} give_item_to={} npc_tasks={} follow_actor={} cast_spell={} take_gold_from_player={} rent_room={} hire_carriage={} hire_ferry={} make_follower={} arrest_player={} open_inventory={} accept_gift={} training={} use_soulgaze={} time_skip_nearby={} interact_compositions={} interact_plan={} narrator_sync_authored={} "
                             "narrator_cancel={} narrator_retire={} narrator_triggers={} narrator_books={} narrator_prompt_texts={} narrator_actions={} narrator_group={} narrator_automatic_speaker={} "
                             "distro_assistant={} assistant_named={}",
                    argResult.version, argResult.protocol, argResult.minClientProtocol, argResult.actorPowerObservation,
                    argResult.nearbyEquippedItems, argResult.nearbyActorFactions, argResult.combatBark, argResult.dialogueTargetEquipment,
                    argResult.inlineNarrationParts, argResult.inlineNarrationPartReceipts, argResult.inspectSurroundings,
                    argResult.checkInventory, argResult.checkInventoryDetail, argResult.endConversation, argResult.sheatheWeapon,
                    argResult.comeCloser, argResult.equipGear, argResult.removeGear, argResult.consume, argResult.toast, argResult.forgiveCrime, argResult.addBounty,
                    argResult.payBounty, argResult.giveGoldTo, argResult.giveItemTo, argResult.npcTasks, argResult.followActor, argResult.castSpell, argResult.takeGoldFromPlayer, argResult.rentRoom,
                    argResult.hireCarriage, argResult.hireFerry, argResult.makeFollower, argResult.arrestPlayer, argResult.openInventory,
                    argResult.acceptGift, argResult.training,
                    argResult.useSoulGaze, argResult.timeSkipNearby, argResult.interactCompositions, argResult.interactPlan, argResult.narratorSyncAuthored,
                    argResult.narratorCancel, argResult.narratorRetire, argResult.narratorTriggers, argResult.narratorBooks,
                    argResult.narratorPromptTexts, argResult.narratorActions, argResult.narratorGroup, argResult.narratorAutomaticSpeaker, argResult.distroAssistant, !argResult.assistantName.empty());
                spdlog::info("server_handshake_movement travel_to={} move_to={} set_pace={} vampire_feed={}", argResult.travelTo, argResult.moveTo,
                    argResult.setPace, argResult.vampireFeed);
                break;
            case State::Mismatch:
                spdlog::warn("server_handshake state=mismatch version={} protocol={} min_client_protocol={} client_protocol={} "
                             "min_server_protocol={}",
                    argResult.version, argResult.protocol, argResult.minClientProtocol, CLIENT_PROTOCOL, MIN_SERVER_PROTOCOL);
                break;
            case State::Malformed:
                spdlog::warn("server_handshake state=malformed version={}", UNKNOWN_VERSION);
                break;
            default:
                spdlog::info("server_handshake state={} version={}", stateName(argResult.state), UNKNOWN_VERSION);
                break;
        }
    }
}
