// Game event routing. See GameEvents.h.

#include "skyrim/VrHaptics.h"
#include "skyrim/VrWrist.h"
#include "skyrim/Subtitles.h"
#include "skyrim/DrinkAnimation.h"
#include <filesystem>
#include "skyrim/GameEvents.h"
#include "features/books/PhysicalDiaries.h"
#include "audio/AudioManager.h"

#include "skyrim/GameTask.h"
#include "skyrim/Crosshair.h"

#include "core/AgentRegistry.h"
#include "core/Config.h"
#include "core/LoadEpoch.h"
#include "core/Text.h"
#include "features/bgl/BglDrive.h"
#include "features/bgl/BglLetterNotes.h"
#include "features/bgl/BglLocalMap.h"
#include "features/bgl/BglMapTiles.h"
#include "features/bgl/BglNavGraph.h"
#include "features/bgl/BglRoster.h"
#include "features/plugins/PluginActions.h"
#include "features/plugins/ChimCppApi.h"
#include "features/plugins/PluginApi.h"
#include "features/plugins/PluginSync.h"
#include "features/imports/AutoImportSync.h"
#include "features/plugins/PluginTurns.h"
#include "features/plugins/NpcOverrides.h"
#include "features/books/BookReads.h"
#include "features/connection/ConnectionNotice.h"
#include "features/context/ActionEvents.h"
#include "features/context/CrimeEvents.h"
#include "features/context/ContextEvents.h"
#include "features/context/DetailEvents.h"
#include "features/context/FollowerParty.h"
#include "features/context/ItemEvents.h"
#include "features/context/KillDetails.h"
#include "features/context/DrunkActors.h"
#include "features/context/Reanimations.h"
#include "features/context/Resurrections.h"
#include "features/context/SmartWait.h"
#include "features/songs/PlayerSong.h"
#include "features/dialogue/CombatActions.h"
#include "features/dialogue/VampireFeed.h"
#include "features/dialogue/CombatBark.h"
#include "features/dialogue/ComeCloser.h"
#include "features/dialogue/Toast.h"
#include "features/narrator/NarratorActions.h"
#include "features/dialogue/DialogueActions.h"
#include "features/dialogue/EndConversation.h"
#include "features/dialogue/EquipGear.h"
#include "features/dialogue/ConsumeItem.h"
#include "features/dialogue/OpenInventory.h"
#include "features/dialogue/Training.h"
#include "features/dialogue/AddBounty.h"
#include "features/dialogue/ForgiveCrime.h"
#include "features/dialogue/ArrestPlayer.h"
#include "features/dialogue/PayBounty.h"
#include "features/dialogue/GiveGoldTo.h"
#include "features/dialogue/GiveItemTo.h"
#include "features/dialogue/NpcTasks.h"
#include "features/dialogue/GoThrough.h"
#include "features/dialogue/PickUpItem.h"
#include "features/dialogue/TakeHeldItem.h"
#include "features/dialogue/SheatheWeapon.h"
#include "features/dialogue/ConversationManners.h"
#include "features/dialogue/DialogueRequests.h"
#include "features/dialogue/ConversationRegistry.h"
#include "features/dialogue/DialogueResults.h"
#include "features/dialogue/OpenMic.h"
#include "features/dialogue/PushToTalk.h"
#include "features/interact/InteractCompositions.h"
#include "features/interact/InteractPower.h"
#include "features/interact/InteractActions.h"
#include "features/interact/InventoryGrab.h"
#include "features/bgl/BglPlaces.h"
#include "features/factions/FactionExport.h"
#include "features/init/InitializeChim.h"
#include "features/locations/LocationExport.h"
#include "features/locations/MapIconSync.h"
#include "features/locations/NamedPlaces.h"
#include "features/npcs/NpcRegistration.h"
#include "features/npcs/CharacterCreator.h"
#include "features/npcs/ObjectNpcs.h"
#include "features/orders/CompanionOrders.h"
#include "features/schedule/NpcPlanRpc.h"
#include "features/script/ScriptRpc.h"
#include "features/schedule/ScheduleTask.h"
#include "features/actions/CastSpellCapture.h"
#include "features/actions/CastSpellExecute.h"
#include "features/orders/FollowActor.h"
#include "features/orders/FollowPace.h"
#include "features/quests/QuestMemory.h"
#include "features/quests/QuestObjectiveComments.h"
#include "features/quests/QuestMilestones.h"
#include "features/quests/QuestStop.h"
#include "features/quests/VanillaQuestDialogue.h"
#include "skyrim/QuestDialogue.h"
#include "features/narrator/NarratorDialogue.h"
#include "features/narrator/NarratorObject.h"
#include "features/assistant/AssistantDialogue.h"
#include "features/references/PluginEditorIds.h"
#include "features/references/ReferenceResolver.h"
#include "features/rpc/RpcDispatcher.h"
#include "features/saves/RollbackPrompt.h"
#include "features/saves/SaveState.h"
#include "features/speech/MenuVoice.h"
#include "features/speech/SilentLineVoice.h"
#include "features/speech/SpeakerManager.h"
#include "features/speech/HeadTracking.h"
#include "features/speech/VanillaVoiceMute.h"
#include "features/trading/ConfirmedTrading.h"
#include "features/trading/RoomRental.h"
#include "features/trading/CarriageTravel.h"
#include "features/trading/CarriageDestinations.h"
#include "features/orders/MakeFollower.h"
#include "features/trading/HireCarriage.h"
#include "features/vision/AutoPortraits.h"
#include "features/vision/ItemDescriptions.h"
#include "features/vision/BackgroundVision.h"
#include "features/vision/ManualCapture.h"
#include "features/vision/Soulgaze.h"
#include "features/vision/SoulgazeKey.h"
#include "features/vision/UseSoulGaze.h"
#include "features/voices/VoiceExport.h"
#include "skyrim/ActorApproach.h"
#include "skyrim/ActorCondition.h"
#include "skyrim/Papyrus.h"
#include "skyrim/MissingEvents.h"
#include "skyrim/NearbyLooseItems.h"
#include "skyrim/PlayerGrab.h"
#include "ui/ChatView.h"
#include "ui/MasterMenuView.h"
#include "ui/DiariesView.h"
#include "ui/PluginsView.h"
#include "ui/BackgroundLifeView.h"
#include "ui/BrowserView.h"
#include "ui/StatusHudView.h"
#include "ui/UiHost.h"
#include "ui/ConfirmationView.h"
#include "ui/InteractView.h"
#include "features/vision/SoulgazeHandoff.h"
#include "ui/ConfigManagerView.h"
#include "ui/UtilitiesView.h"
#include "ui/ViewSupport.h"
#include "skyrim/VrInput.h"

#include <Windows.h>
#include <cmath>

namespace chim {
    namespace {
        // The player's FormID, for the events that report only plain FormIDs.
        constexpr RE::FormID PLAYER_FORM_ID = 0x14;

        // Runs argWork now when called on the game's main thread, otherwise queues it there.
        void runOnGameThread(std::function<void()> argWork) {
            if (ActorCondition::onMainThread()) {
                argWork();
            } else if (const auto* tasks = SKSE::GetTaskInterface()) {
                GameTask::add(tasks, std::move(argWork));
            }
        }

        // Subscribes argCallback to an engine event source that is not a script event, such as SkillIncrease.
        // A runtime without the source is skipped and logged under argName.
        template <class EventType>
        void listenToSource(RE::BSTEventSource<EventType>* argSource, std::string_view argName, typename CallbackEventSink<EventType>::Callback argCallback) {
            if (!argSource) {
                spdlog::warn("engine_event_unavailable source={}", argName);
                return;
            }
            argSource->AddEventSink(new CallbackEventSink<EventType>(std::move(argCallback)));
        }

        // Game thread. Clears an offset this plugin still owns, then ends the inspect or come-closer
        // walk for that actor. A slot owned by neither is left as it is.
        void releaseOwnedApproach(RE::Actor* argActor) {
            if (!argActor || !ActorCondition::onMainThread()) {
                return;
            }
            if (const auto token = ActorApproach::currentIssuedToken(argActor->GetFormID())) {
                Papyrus::releaseOwnedApproach(argActor, *token);
            }
            ComeCloser::get().onActorLost(argActor->GetFormID());
            GiveGoldTo::get().onActorLost(argActor->GetFormID());
            GiveItemTo::get().onActorLost(argActor->GetFormID());
            TakeHeldItem::get().onActorLost(argActor->GetFormID());
            PickUpItem::get().onActorLost(argActor->GetFormID());
            GoThrough::get().onActorLost(argActor->GetFormID());
            DialogueActions::get().onActorLost(argActor->GetFormID());
        }

        using PlayerUpdate = void (*)(RE::PlayerCharacter*, float);
        std::atomic<PlayerUpdate> originalPlayerUpdate{nullptr};
        // Only the voice features depend on push-to-talk starting.
        std::atomic_bool voicePolling{false};
        // True for either update source. Never enable both for the same plugin instance.
        std::atomic_bool playerUpdateInstalled{false};

        // Game thread. The world part of an idle moment for the narrator's bored poll: the player is not in combat,
        // attacking, sneaking or in a scene, and no dialogue menu is open. The narrator adds its own speech checks.
        // Returns an empty view when the world is idle, else the first check that failed, for the idle_wait log.
        std::string_view playerIdleBlocker(RE::PlayerCharacter& argPlayer) {
            auto* ui = RE::UI::GetSingleton();
            const auto* state = argPlayer.AsActorState();
            if (!ui || !state) {
                return "no_ui";
            }
            if (ui->IsMenuOpen(RE::DialogueMenu::MENU_NAME)) {
                return "dialogue_menu";
            }
            if (state->GetAttackState() != RE::ATTACK_STATE_ENUM::kNone) {
                return "attacking";
            }
            if (argPlayer.IsInCombat()) {
                return "combat";
            }
            if (argPlayer.IsSneaking()) {
                return "sneaking";
            }
            if (argPlayer.GetCurrentScene()) {
                return "scene";
            }
            return CombatBark::get().ownsOutput() ? "combat_bark" : "";
        }

        // Read each local slider once. Dialogue may inherit Master through intermediate categories.
        void updateSpeechMix(bool argReady) {
            auto* defaults = RE::BGSDefaultObjectManager::GetSingleton();
            if (!defaults) {
                return;
            }
            auto& audio = AudioManager::get();
            if (argReady) {
                auto* master = defaults->GetObject<RE::BGSSoundCategory>(RE::DEFAULT_OBJECT::kMasterSoundCategory);
                auto* voice = defaults->GetObject<RE::BGSSoundCategory>(RE::DEFAULT_OBJECT::kDialogueVoiceCategory);
                float gain = master ? master->volumeMult : 1.0f;
                // Bound traversal even for malformed sound records supplied by mods.
                for (int depth = 0; voice && voice != master && depth < 8; ++depth) {
                    gain *= voice->volumeMult;
                    voice = voice->parentCategory;
                }
                static float previous = -1.0f;
                if (std::isfinite(gain) && gain >= 0.0f && gain != previous) {
                    audio.setGameGain(gain);
                    spdlog::info("audio_game_gain value={}", gain);
                    previous = gain;
                }
            }

            // Attenuation is separate from the persisted slider. Leave a later change by the game or another mod alone.
            static bool active = false;
            static std::uint16_t original = 0;
            static std::uint16_t applied = 0;
            const bool wanted = argReady && Config::get().audio.duckMusic && audio.foregroundPlaying();
            if (active == wanted) {
                return;
            }
            auto* music = defaults->GetObject<RE::BGSSoundCategory>(RE::DEFAULT_OBJECT::kMusicSoundCategory);
            if (!music) {
                return;
            }
            const auto current = music->GetCategoryAttenuation();
            if (wanted) {
                constexpr unsigned DUCK_CENTIBELS = 600;
                original = current;
                applied = static_cast<std::uint16_t>(std::min(65535u, current + DUCK_CENTIBELS));
                music->SetCategoryAttenuation(applied);
            } else if (current == applied) {
                music->SetCategoryAttenuation(original);
            }
            active = wanted;
            spdlog::info("music_duck {} before={} after={}", active ? "on" : "off", current, music->GetCategoryAttenuation());
        }

        // Shared by the native update and the VR input pump. Only the native hook calls the engine.
        void pollPlayerServices(RE::PlayerCharacter* argPlayer) {
            if (!ActorCondition::onMainThread()) {
                static std::atomic_bool loggedRejection{false};
                if (!loggedRejection.exchange(true)) {
                    spdlog::warn("player_update_poll_skipped reason=wrong_thread");
                }
                RpcDispatcher::get().pollBoundGameCall(false);
                return;
            }
            if (!argPlayer || argPlayer != RE::PlayerCharacter::GetSingleton()) {
                return;
            }
            updateSpeechMix(LoadEpoch::ready());
            // A subtitle can appear between topic events or without a topic notification.
            static std::chrono::steady_clock::time_point nextSubtitleScan{};
            const auto now = std::chrono::steady_clock::now();
            if (now >= nextSubtitleScan) {
                nextSubtitleScan = now + std::chrono::milliseconds(250);
                ContextEvents::scanSubtitles();
                CrimeEvents::get().pollCrimeStats();
            }
            if (voicePolling.load() && LoadEpoch::ready()) {
                static bool logged = false;
                if (!logged) {
                    logged = true;
                    spdlog::info("push_to_talk_update_actor_thread_ready");
                }
                PushToTalk::get().onInputPoll();
                // After push-to-talk, so a key press in the same update wins over open mic.
                OpenMic::get().onInputPoll();
            }
            // Before the comment and bark polls, so a bark asked for in this fight is queued behind the cancel.
            ConversationManners::onPlayerUpdate(*argPlayer);
            // Companion comments, post-combat comments and combat barks run without push-to-talk: a player who
            // only types, or has no push-to-talk key, still hears the followers react to a fight.
            if (LoadEpoch::ready()) {
                // Idle pairs must advance even when the player sends no input.
                ConversationRegistry::poll();
                PhysicalDiaries::poll();
                DialogueRequests::pollCompanionComment(*argPlayer, true);
                CombatBark::get().onPlayerUpdate(*argPlayer);
            }
            // Keep the journal witness fresh before a bound call, including when push-to-talk is off.
            if (LoadEpoch::ready()) {
                DialogueRequests::pollJournalFollower(*argPlayer);
                RpcDispatcher::get().pollBoundGameCall(true);
            }
            // Reanimations that began or ended are noticed here; it returns at once between its checks.
            Reanimations::get().poll();
            // Drunk NPCs stumble now and then; it too returns at once between its checks.
            DrunkActors::get().poll();
            // So are the dead NPCs that came back to life; it too returns at once between its checks.
            Resurrections::get().poll();
            // A recruit or a dismissal is told to the server here; it returns at once between its checks.
            FollowerParty::get().poll();
            CompanionOrders::get().onPlayerUpdate(*argPlayer);
            // An item sent from the inventory to the player's hands is grabbed once the game runs again.
            InventoryGrab::get().onPlayerUpdate();
            // A seated NPC sent over with the Follow order is switched to Wait here. Returns at once when none is.
            ComeCloser::get().onPlayerUpdate(*argPlayer);
            ConfirmedTrading::get().onPlayerUpdate(*argPlayer);
            // A room question, helper note or stock expiry waits here. It returns at once when none is open.
            RoomRental::get().onPlayerUpdate(*argPlayer);
            HireCarriage::get().onPlayerUpdate();
            MakeFollower::get().onPlayerUpdate();
            // A timed Stay ends here once its game time has passed, without a server status call.
            ScheduleTask::get().onPlayerUpdate();
            // An NPC sent through a door is noticed on the other side here. Returns at once when none is on its way.
            GoThrough::get().onPlayerUpdate();
            CarriageTravel::get().onPlayerUpdate();
            // An equip waiting for worn proof expires here. The call returns at once when none is waiting.
            EquipGear::get().onPlayerUpdate();
            EquipGear::remover().onPlayerUpdate();
            // A known-spell cast waiting for its witness expires here. The call returns at once when none is waiting.
            CastSpellExecute::get().onPlayerUpdate();
            // An arrest dialog that lost the screen is withdrawn here. It returns at once when none is open.
            ArrestPlayer::get().onPlayerUpdate();
            // A combat question that lost the screen or expired is withdrawn here. It returns at once when none is open.
            CombatActions::get().onPlayerUpdate();
            // An Ask-first action waiting for its reply, a free screen or the player's answer is shown or ended here.
            DialogueActions::get().onPlayerUpdate();
            // The next automatic NPC headshot starts here, at most once a second. It returns at once when there is none.
            AutoPortraits::get().onPlayerUpdate();
            // An item kept under the crosshair is asked about here, at most every 750 ms. It returns at once otherwise.
            ItemDescriptions::get().onPlayerUpdate();
            VrHaptics::poll();
            Subtitles::pollTimedSubtitles();
            VrWrist::poll();
            ConfirmationView::pollVrPrompt();
            PluginSync::get().pollCompatibilityNotice();
            // A narrator action waiting for the player's Allow or Cancel is shown or expired here. It returns at once when none waits.
            NarratorActions::get().onPlayerUpdate();
            // A plugin's CHIM_API.Confirm question that timed out or lost the screen ends here. Returns at once when none is open.
            PluginApi::get().onPlayerUpdate();
            // Finish a lazy page opening only while the original game is still active.
            UiHost::pollOpening();
            // A waiting plugin turn is asked for here once the floor is free. Returns at once when none waits.
            PluginTurns::get().poll();
            // A gold gift waiting for its Yes/No box is shown or expired here. It returns at once when none is waiting.
            GiveGoldTo::get().onPlayerUpdate();
            // A trade menu waiting for its open expires here even when no later menu event arrives.
            OpenInventory::get().onPlayerUpdate();
            // A training menu waiting for its open expires here even when no later menu event arrives.
            Training::get().onPlayerUpdate();
            // A toast waiting for its release idle is checked here. It returns at once when none has started.
            Toast::get().onPlayerUpdate();
            // A drink or toast pose waiting for its timed IdleStop ends here. Returns at once when none waits.
            DrinkAnimation::get().onPlayerUpdate();
            // A VR take waiting for the player's hand to let go is finished or expired here. Returns at once when none waits.
            TakeHeldItem::get().onPlayerUpdate();
            ActionEvents::pollGrabs();
            // An armed narrator welcome waits here for the closed game world; it returns at once when none is armed.
            NarratorDialogue::pollWelcome();
            // An archived save rollback waits here for the clear game world before asking Keep or Delete.
            RollbackPrompt::poll();
            // A due web-authored narrator sync is sent from here; it returns at once when none is waiting.
            NarratorDialogue::pollAuthoredSync();
            // A narrator book reading armed by Shift and the chat key, or its next item, waits here the same way.
            NarratorDialogue::pollBook();
            // An assistant turn past its deadline is dropped and cancelled here; it returns at once when none is pending.
            AssistantDialogue::poll();
            // A Rechat follow-up waiting for or parked by a random narrator line resumes or ends here.
            DialogueResults::pollNarratorWait();
            // A live combat bark owns the output, so neither poll below may claim the narrator lane until it is
            // released; the idle poll waits and its quiet time starts over.
            const auto worldBlocker = playerIdleBlocker(*argPlayer);
            const bool idle = worldBlocker.empty();
            // A prepared quest comment waits here for the same quiet world and is posted before an idle roll can
            // claim the narrator lane; it returns at once when none is armed.
            QuestObjectiveComments::poll(idle);
            // The followers' copy of the journal quests; it looks only every few seconds.
            QuestMemory::onPlayerUpdate(*argPlayer);
            // The sole idle (bored) poll: the narrator rolls first, and only an occurrence it did not take is offered on.
            if (const auto candidate = NarratorDialogue::pollIdle(idle, worldBlocker)) {
                // One attempt with the same session and occurrence_id; the consumer validates exactly one NPC.
                DialogueRequests::requestNpcBored(candidate->session, candidate->occurrenceId);
            }
            StatusHudView::poll();
        }

        // Run the previous update (including any earlier hook) once before polling our services.
        void pollAfterPlayerUpdate(RE::PlayerCharacter* argPlayer, float argDelta) {
            originalPlayerUpdate.load()(argPlayer, argDelta);
            pollPlayerServices(argPlayer);
        }

        // Input continues in menus and during loads. Keep the existing UI polling there, without advancing gameplay.
        void pollVrPlayerServices() {
            if (!playerUpdateInstalled.load()) {
                return;
            }
            auto* ui = RE::UI::GetSingleton();
            if (!LoadEpoch::ready() || !ui || ui->GameIsPaused() || ui->IsMenuOpen(RE::LoadingMenu::MENU_NAME)
                || ui->IsMenuOpen(RE::MainMenu::MENU_NAME)) {
                UiHost::pollOpening();
                if (ui && LoadEpoch::ready()) {
                    StatusHudView::poll();
                }
                return;
            }
            pollPlayerServices(RE::PlayerCharacter::GetSingleton());
        }

        // Identify the image containing the slot target without following a trampoline or logging a local path.
        std::string updateModule(std::uintptr_t argAddress) {
            HMODULE module = nullptr;
            constexpr auto FLAGS = GET_MODULE_HANDLE_EX_FLAG_FROM_ADDRESS | GET_MODULE_HANDLE_EX_FLAG_UNCHANGED_REFCOUNT;
            if (!argAddress || !GetModuleHandleExA(FLAGS, reinterpret_cast<const char*>(argAddress), &module)) {
                return "unknown";
            }
            char path[MAX_PATH]{};
            const auto length = GetModuleFileNameA(module, path, sizeof(path));
            if (!length || length >= sizeof(path)) {
                return "unknown";
            }
            const std::string name(path, length);
            return name.substr(name.find_last_of("\\/") + 1);
        }

        // A chained callback must stay callable for the lifetime of the player update hook.
        // Reject private trampolines, non-code pages and unexpected targets in the game or our own image.
        bool retainUpdateHook(std::uintptr_t argAddress) {
            const auto* target = reinterpret_cast<const char*>(argAddress);
            MEMORY_BASIC_INFORMATION page{};
            MEMORY_BASIC_INFORMATION ownPage{};
            if (!argAddress || !VirtualQuery(target, &page, sizeof(page)) || page.State != MEM_COMMIT || page.Type != MEM_IMAGE ||
                (page.Protect != PAGE_EXECUTE && page.Protect != PAGE_EXECUTE_READ &&
                    page.Protect != PAGE_EXECUTE_READWRITE && page.Protect != PAGE_EXECUTE_WRITECOPY) ||
                page.AllocationBase == GetModuleHandleW(nullptr) ||
                !VirtualQuery(reinterpret_cast<const void*>(&pollAfterPlayerUpdate), &ownPage, sizeof(ownPage)) ||
                page.AllocationBase == ownPage.AllocationBase) {
                return false;
            }
            HMODULE module = nullptr;
            constexpr auto FLAGS = GET_MODULE_HANDLE_EX_FLAG_FROM_ADDRESS | GET_MODULE_HANDLE_EX_FLAG_PIN;
            return GetModuleHandleExA(FLAGS, target, &module) && module == page.AllocationBase;
        }

        // Chain a verified desktop hook. VR keeps its separate input pump for occupied slots.
        bool installPlayerUpdate(bool argVoice) {
            if (playerUpdateInstalled.load()) {
                return true;
            }
            const auto version = REL::Module::get().version();
            const bool vr = REL::Module::IsVR();
            const bool se = !vr && version == REL::Version{1, 5, 97, 0};
            if (vr ? version != REL::Version{1, 4, 15, 0} : !se && version != REL::Version{1, 6, 1170, 0}) {
                spdlog::warn("player_update_hook_refused reason=unsupported_runtime version={} vr={} supported=1.5.97.0,1.6.1170.0,vr-1.4.15.0",
                    version.string("."), vr);
                return false;
            }

            REL::Relocation<std::uintptr_t> table{RE::VTABLE_PlayerCharacter[0]};
            // PlayerCharacter::Update. On 1.6.1170 it is slot 0xAD and Address Library ID 40447 (RVA 0x732660).
            // SE 1.5.97 uses the same slot 0xAD and ID 39375.
            // VR's Actor table has two more entries before it, so it is slot 0xAF there (CommonLib's own
            // Actor::Update relocates 0xAD to 0xAF), and the VR Address Library gives SE ID 39375 the VR
            // function. Both VR values were read from SkyrimVR.exe 1.4.15.0 offline: slot 0xAF of the
            // PlayerCharacter table holds 0x1406BEC10, the VR address of ID 39375.
            // Desktop 1.5.97 uses slot 0xAD too, with SE ID 39375.
            const std::size_t UPDATE_SLOT = vr ? 0xAF : 0xAD;
            const REL::Relocation<std::uintptr_t> expectedUpdate{REL::ID{vr || se ? 39375u : 40447u}};
            const auto* slots = reinterpret_cast<const std::uintptr_t*>(table.address());
            const auto current = slots[UPDATE_SLOT];
            const auto expected = expectedUpdate.address();
            const auto owned = reinterpret_cast<std::uintptr_t>(&pollAfterPlayerUpdate);
            if (current == owned && originalPlayerUpdate.load()) {
                if (argVoice) {
                    voicePolling = true;
                }
                spdlog::info("player_update_hook_already_installed voice={}", voicePolling.load());
                return true;
            }
            const bool chained = current != expected;
            if (chained && (vr || originalPlayerUpdate.load() || !retainUpdateHook(current))) {
                spdlog::warn("player_update_hook_refused reason=slot_mismatch version={} slot={:#x} current={:#x} expected={:#x} module={}",
                    version.string("."), UPDATE_SLOT, current, expected, updateModule(current));
                if (vr && current && current != owned && !originalPlayerUpdate.load() && GameTask::setVrUpdate(pollVrPlayerServices)) {
                    voicePolling = argVoice;
                    spdlog::info("player_update_fallback_installed source=vr_input voice={}", argVoice);
                    return true;
                }
                return false;
            }

            // Publish the predecessor before installing our callback. Recheck the slot at the write.
            originalPlayerUpdate = reinterpret_cast<PlayerUpdate>(current);
            const auto slot = reinterpret_cast<std::uintptr_t>(&slots[UPDATE_SLOT]);
            if (!REL::safe_write(slot, &owned, sizeof(owned), &current, sizeof(current)) || slots[UPDATE_SLOT] != owned) {
                spdlog::warn("player_update_hook_refused reason=slot_write_failed version={} slot={:#x}", version.string("."), UPDATE_SLOT);
                return false;
            }
            voicePolling = argVoice;
            if (chained) {
                spdlog::info("player_update_hook_chained version={} module={} voice={}", version.string("."), updateModule(current), argVoice);
            } else {
                spdlog::info("player_update_hook_installed version={} voice={}", version.string("."), argVoice);
            }
            return true;
        }

        // Game-thread task of an NPC key ([Npcs] ActivateKey or ResetKey): the actor under the crosshair,
        // or nullptr while a menu pauses the game or a confirmation is open. argKeyName is logged, so a
        // press that did nothing can be told apart from one that never arrived.
        RE::Actor* crosshairActorForKey(const char* argKeyName) {
            auto* ui = RE::UI::GetSingleton();
            if ((ui && ui->GameIsPaused()) || ConfirmationView::isVisible() || InteractView::isVisible()) {
                spdlog::info("npc_key_ignored key={} reason={}", argKeyName, InteractView::isVisible() ? "interact" : (ConfirmationView::isVisible() ? "confirmation" : "paused"));
                return nullptr;
            }
            auto*      pick = RE::CrosshairPickData::GetSingleton();
            const auto target = Crosshair::target(pick);
            auto*      actor = target ? target->As<RE::Actor>() : nullptr;
            spdlog::info("npc_key_target key={} actor={:08X}", argKeyName, actor ? actor->GetFormID() : 0);
            return actor;
        }

        // An input sink for one NPC key. The engine's input thread is not assumed to be the game thread:
        // the key-down is only matched and logged here, and argAction runs as a game-thread task.
        // The key is read on every batch, so a key the MCM changes or binds applies at once.
        void addNpcKeySink(RE::BSInputDeviceManager& argInput, Hotkey argKey, const char* argKeyName, void (*argAction)()) {
            argInput.AddEventSink<RE::InputEvent*>(new CallbackEventSink<RE::InputEvent*>([argKey, argKeyName, argAction](RE::InputEvent* const& argEvents) {
                const auto code = Config::key(argKey);
                if (code == 0 || ChatView::isVisible()) {
                    return;
                }
                for (auto* event = argEvents; event; event = event->next) {
                    const auto* button = event->GetEventType() == RE::INPUT_EVENT_TYPE::kButton ? event->AsButtonEvent() : nullptr;
                    if (!button || !button->IsDown() || ViewSupport::keyCode(*button) != code) {
                        continue;
                    }
                    spdlog::info("npc_key_pressed key={} code={} game_thread={}", argKeyName, code, ActorCondition::onMainThread());
                    auto* tasks = SKSE::GetTaskInterface();
                    if (!tasks) {
                        spdlog::warn("npc_key_ignored key={} reason=no_task_interface", argKeyName);
                        continue;
                    }
                    GameTask::add(tasks, argAction);
                }
            }));
        }

        // [Npcs] ActivateKey on the game thread: activates the actor under the crosshair by hand.
        void activateCrosshairActor() {
            auto* actor = crosshairActorForKey("activate");
            auto* ui = RE::UI::GetSingleton();
            if (actor) {
                NpcRegistration::activateManually(actor);
            } else if (!(ui && ui->GameIsPaused()) && !ConfirmationView::isVisible() && !InteractView::isVisible()) {
                RE::SendHUDMessage::ShowHUDMessage("CHIM: look at an NPC to activate it.", nullptr, false);
            }
        }

        // [Npcs] ResetKey on the game thread: gives the actor under the crosshair back to its own AI. Its
        // Background Life slot is released now (and further drives refused until the server knows), and
        // every companion order ends on the next player update, which also shows the notice.
        void resetCrosshairActor() {
            auto* actor = crosshairActorForKey("reset");
            auto* ui = RE::UI::GetSingleton();
            if (!actor || actor->IsPlayerRef()) {
                if (!(ui && ui->GameIsPaused()) && !ConfirmationView::isVisible() && !InteractView::isVisible()) {
                    RE::SendHUDMessage::ShowHUDMessage("CHIM: look at an NPC to reset it.", nullptr, false);
                }
                return;
            }
            const bool bglReleased = BglDrive::get().releaseByPlayer(*actor);
            if (!CompanionOrders::get().requestReset(*actor, bglReleased)) {
                spdlog::info("companion_orders_reset actor={:08X} slots=0 other_released={} orders=unavailable", actor->GetFormID(), bglReleased);
                const std::string name = actor->GetDisplayFullName();
                const auto notice = bglReleased ? "CHIM: " + name + " is back to its own behaviour." : "CHIM: " + name + " had no CHIM packages.";
                RE::SendHUDMessage::ShowHUDMessage(notice.c_str(), nullptr, false);
            }
        }

        // [Npcs] EditKey on the game thread: CHIM Settings opens on the NPC editor of the crosshair NPC, or of
        // the NPC last spoken to; the view makes its own checks and tells the player when it cannot.
        void editNpcFromKey() {
            ConfigManagerView::openNpcEditorFromKey();
        }

        // Holding [Voice] OpenMicKey this long (seconds) calibrates the microphone instead of muting.
        constexpr float OPEN_MIC_CALIBRATE_HOLD_SECONDS = 1.5f;
        // Open mic acts on release. Opening chat disarms a keyboard press even if its release is missed.
        std::atomic_uint32_t openMicPress{0};

        // An empty batch may still service pending dialogue work. Process keys first so a
        // new press can invalidate an earlier exchange.
        // The keys are read on every batch, so keys the MCM changes apply at once. The open mic key counts
        // only while open mic is installed.
        // Both optional integrations reach the same game-thread commands and checks.
        void dispatchVrAction(std::string_view action, std::uint64_t epoch) {
            if (action == "CHIM_CancelReply") {
                ChatView::cancelPlayerWork(epoch);
            } else if (action == "CHIM_Chat") {
                ChatView::toggle();
            } else if (action == "CHIM_Context") {
                ChatView::toggleContextFromKey();
            } else if (action == "CHIM_Menu") {
                MasterMenuView::toggleFromKey();
            } else if (PushToTalk::inputBlocked()) {
                return;
            } else if (action == "CHIM_VoiceChat") {
                PushToTalk::get().toggleGesture();
            } else if (action == "CHIM_OpenMic") {
                auto& mic = OpenMic::get();
                if (mic.installed()) {
                    mic.toggleMute();
                } else if (mic.start(true)) {
                    mic.refreshSettings("vr_gesture");
                    RE::SendHUDMessage::ShowHUDMessage("CHIM: Open mic requested for this session.");
                }
            } else if (action == "CHIM_ActivateNPC") {
                activateCrosshairActor();
            } else if (action == "CHIM_Interact") {
                InteractPower::get().onKey();
            } else if (action == "CHIM_Soulgaze") {
                if (!Config::key(Hotkey::Soulgaze)) {
                    RE::SendHUDMessage::ShowHUDMessage("CHIM: bind Soulgaze in Controls first.", nullptr, false);
                } else if (PushToTalk::gameInForeground()) {
                    SoulgazeKey::describe();
                }
            } else if (action == "CHIM_HUD") {
                StatusHudView::toggleFromMenu();
            } else if (action == "CHIM_Narrator" || action == "CHIM_HaltAIActions") {
                ChatView::vrCommand(epoch, action == "CHIM_Narrator");
            }
        }

        class PushToTalkInputSink final : public RE::BSTEventSink<RE::InputEvent*> {
        public:
            RE::BSEventNotifyControl ProcessEvent(RE::InputEvent* const* argEvents, RE::BSTEventSource<RE::InputEvent*>*) override {
                // Desktop input preserves the native key timing and the existing thread checks.
                process(argEvents ? *argEvents : nullptr, {});
                return RE::BSEventNotifyControl::kContinue;
            }

            // VR actions run from one game task, even when another plugin owns the player update slot.
            static void onVrInput(std::span<const VrInput::Key> argKeys, bool argCancelTalk) {
                if (argCancelTalk && PushToTalk::get().keyTakeActive()) {
                    PushToTalk::get().cancel("vr_input_reset");
                }
                process(nullptr, argKeys);
            }

        private:
            // Share voice delivery, interruptions and narrator admission between both input paths.
            static void process(RE::InputEvent* argEvents, std::span<const VrInput::Key> argKeys) {
                const auto talkKey = Config::key(Hotkey::PushToTalk);
                const auto chatKey = Config::key(Hotkey::ChatToggle);
                const auto visionKey = Config::key(Hotkey::Soulgaze);
                const auto openMicKey = OpenMic::get().installed() ? Config::key(Hotkey::OpenMic) : 0;
                auto& ptt = PushToTalk::get();
                bool deferDelivery = false;
                std::optional<bool> actorThread;
                const auto onActorThread = [&]() {
                    if (!actorThread.has_value()) {
                        actorThread = ActorCondition::onMainThread();
                    }
                    return *actorThread;
                };
                while (argEvents || !argKeys.empty()) {
                    std::uint32_t key;
                    bool down;
                    bool up;
                    float held;
                    const bool desktop = argEvents != nullptr;
                    const auto binding = desktop ? Hotkey::Count : argKeys.front().binding;
                    if (desktop) {
                        auto* event = argEvents;
                        argEvents = event->next;
                        const auto* button = event->GetEventType() == RE::INPUT_EVENT_TYPE::kButton ? event->AsButtonEvent() : nullptr;
                        key = button ? ViewSupport::keyCode(*button) : 0;
                        if (key == 0) {
                            continue;
                        }
                        down = button->IsDown();
                        if (down && key == 1) {  // Escape before a deferred page takes focus.
                            UiHost::cancelOpening();
                        }
                        up = button->IsUp();
                        held = button->HeldDuration();
                        // Keep releases for an existing take and still service dialogue after the batch.
                        if (ChatView::isVisible() && !(up && key == talkKey)) {
                            continue;
                        }
                    } else {
                        const auto& press = argKeys.front();
                        argKeys = argKeys.subspan(1);
                        // Chat may have opened since the keyboard event was queued. Controllers keep
                        // their own bindings, including the shortcut that dismisses chat.
                        if (press.code < Config::FIRST_VR_KEY && ChatView::isVisible() &&
                            !(press.binding == Hotkey::PushToTalk && press.up)) {
                            continue;
                        }
                        if (press.wheelAction) {
                            if (const auto epoch = LoadEpoch::ready(); epoch && PushToTalk::gameInForeground()) {
                                dispatchVrAction(press.wheelAction, epoch);
                            }
                            continue;
                        }
                        if (Config::key(press.binding) != press.code) {
                            // A rebind between input and dispatch must not swallow the old take's release.
                            if (press.binding == Hotkey::PushToTalk && press.up && ptt.keyTakeActive()) {
                                ptt.cancel("vr_key_changed");
                            }
                            continue;
                        }
                        key = press.code;
                        down = press.down;
                        up = press.up;
                        held = press.seconds;
                        // A VR event already names its action. Never reinterpret another binding as a voice press.
                        if (press.binding != Hotkey::PushToTalk && press.binding != Hotkey::OpenMic) {
                            if (press.binding == Hotkey::Soulgaze) {
                                SoulgazeKey::get().onButton(down, up, held);
                            } else if (down) {
                                switch (press.binding) {
                                    case Hotkey::CancelReply: ChatView::cancelPlayerWork(LoadEpoch::ready()); break;
                                    case Hotkey::NpcActivate: activateCrosshairActor(); break;
                                    case Hotkey::NpcReset: resetCrosshairActor(); break;
                                    case Hotkey::NpcEdit: editNpcFromKey(); break;
                                    case Hotkey::Interact: InteractPower::get().onKey(); break;
                                    default: ViewSupport::onVrKeyDown(key); break;
                                }
                            }
                            if (down && (press.binding == Hotkey::ChatToggle || press.binding == Hotkey::Soulgaze)) {
                                deferDelivery = true;
                            }
                            continue;
                        }
                    }
                    if (down && ((chatKey != 0 && key == chatKey) || (visionKey != 0 && key == visionKey))) {
                        // Let the other sink handle this interrupt before the next poll.
                        deferDelivery = true;
                    }
                    if ((desktop || binding == Hotkey::OpenMic) && openMicKey != 0 && key == openMicKey) {
                        if (key < Config::FIRST_VR_KEY) {
                            if (down) {
                                openMicPress = key;
                            }
                            if (!up || openMicPress.exchange(0) != key) {
                                continue;
                            }
                        }
                        // Acted on at release: a short press mutes or unmutes, a long hold calibrates. Both run on
                        // the game thread, where menus and the chat can be checked.
                        const auto* tasks = up ? SKSE::GetTaskInterface() : nullptr;
                        if (tasks) {
                            const bool calibrate = held >= OPEN_MIC_CALIBRATE_HOLD_SECONDS;
                            GameTask::add(tasks, [calibrate]() {
                                if (PushToTalk::inputBlocked()) {
                                    return;
                                }
                                if (calibrate) {
                                    OpenMic::get().startCalibration();
                                } else {
                                    OpenMic::get().toggleMute();
                                }
                            });
                        }
                        continue;
                    }
                    if ((desktop || binding == Hotkey::PushToTalk) && talkKey != 0 && key == talkKey) {
                        if (down && onActorThread() && (ConfirmationView::isVisible() || InteractView::isVisible())) {
                            continue;
                        }
                        if ((down && ptt.onNarratorKeyDown()) || (up && ptt.onNarratorKeyUp())) {
                            spdlog::info("push_to_talk_input_receipt key={} outcome=narrator_{}", talkKey, down ? "down" : "up");
                            continue;
                        }
                        if (voicePolling.load()) {
                            if (down) {
                                ptt.queueKeyDown();
                            } else if (up) {
                                ptt.onKeyUp();
                            }
                            continue;
                        }
                        if ((!down && !up) || !onActorThread()) {
                            if (down) {
                                spdlog::info("push_to_talk_input_receipt key={} outcome=input_thread_refused", talkKey);
                            }
                            continue;
                        }
                        if (down) {
                            spdlog::info("push_to_talk_input_receipt key={} outcome=dispatch", talkKey);
                            Soulgaze::get().cancel();
                            ptt.onKeyDown();
                        } else {
                            ptt.onKeyUp();
                        }
                    }
                }
                if (!deferDelivery && onActorThread()) {
                    if (!voicePolling.load()) {
                        ptt.onInputPoll();
                    }
                    DialogueResults::onInputPoll();
                }
            }
        };
    }

    std::string GameEvents::vrStatus(RE::StaticFunctionTag*, std::int32_t argRow) {
        // Snapshot only when the player opens or refreshes the MCM. No server requests.
        const auto& config = Config::get();
        if (!config.vr) {
            return {};
        }
        switch (argRow) {
            case 0: return REL::Module::get().version().string(".");
            case 1: return !playerUpdateHooked() ? "Unavailable" : originalPlayerUpdate.load() ? "Native hook" : "Input fallback";
            case 2: return !config.vrGestures ? "Disabled" : GetModuleHandleW(L"VRIK.dll") ? "Plugin loaded" : "Not loaded";
            case 3: return PlayerGrab::connected() ? "Connected" : "Unavailable";
            case 4: return VrInput::wheelInstalled() ? "Preset found" : GetModuleHandleW(L"SpellWheelVR.dll") ? "No preset" : "Not loaded";
            case 5: return UiHost::supportsVr() ? "VR supported" : "Unavailable";
            case 6: return VrHaptics::controllers();
            case 7: return AudioManager::get().outputReady() ? "Initialized" : "Unavailable";
            case 8: {
                const auto session = LoadEpoch::sessionOf(LoadEpoch::ready());
                if (session && NarratorDialogue::isTarget(*session)) {
                    return "Narrator";
                }
                if (session && AssistantDialogue::isTarget(*session)) {
                    return "Assistant";
                }
                std::string problem;
                const auto target = DialogueRequests::prepareTarget(problem, false, true, true);
                return target ? target->listenerName : "None";
            }
            case 9: return std::array{"Automatic", "Headset", "Right hand", "Left hand", "Focus"}[static_cast<int>(config.vrTargetMode)];
            case 10:
            case 11:
                // The normal update loop can be paused while this menu is open.
                if (!config.vrHaptics || config.vrStrength <= 0) {
                    return "Haptics disabled";
                }
                VrHaptics::play(VrHaptics::Cue::START, argRow == 10 ? VrHaptics::Hand::LEFT : VrHaptics::Hand::RIGHT);
                VrHaptics::poll();
                return "Pulse requested";
            case 12:
                Subtitles::requestPreview();
                return "Close menu";
            case 13: {
                std::error_code error;
                return std::filesystem::is_regular_file("Data/SKSE/Plugins/version-1-4-15-0.csv", error) ? "File found" : "Not verified";
            }
            default: return {};
        }
    }

    void GameEvents::vrGesture(RE::StaticFunctionTag*, std::string argAction) {
        // A gesture belongs to the game that received it. Never perform UI work inside the VM callback.
        const auto epoch = LoadEpoch::ready();
        if (!epoch || !Config::get().vr || !Config::get().vrGestures || !GetModuleHandleW(L"VRIK.dll")) {
            return;
        }
        GameTask::add(SKSE::GetTaskInterface(), [epoch, action = std::move(argAction)]() {
            if (!LoadEpoch::isReady(epoch)) {
                return;
            }
            dispatchVrAction(action, epoch);
        });
    }

    bool GameEvents::start() {
        // SKSE delivers its lifecycle messages to this listener on the game's main thread.
        const auto* messaging = SKSE::GetMessagingInterface();
        if (!messaging || !messaging->RegisterListener(onSkseMessage)) {
            spdlog::error("game_events_disabled reason=no_messaging_interface");
            return false;
        }
        return true;
    }

    void GameEvents::onServerConnected() {
        // TESDataHandler is engine data, so the load order is built on the game thread. NPCs are
        // resent in the same task, after the load order, so the server knows the load order first. The
        // on-screen notice learns first that the link is back.
        ConnectionNotice::get().onSocketConnected();
        PluginApi::get().onServerConnected();
        const auto* tasks = SKSE::GetTaskInterface();
        if (!tasks) {
            spdlog::error("load_order_skipped reason=no_task_interface");
            return;
        }
        GameTask::add(tasks, []() {
            // A load the server missed while it was down goes first, so the rest lands on that save.
            SaveState::resendFailedActivation();
            ReferenceResolver::sendLoadOrderIfDataLoaded();
            NpcRegistration::sendUnfinished();
            // A restarted server may hold a roster changed meanwhile.
            BglRoster::synchronize();
            NarratorDialogue::onServerConnected();
        });
    }

    void GameEvents::onServerDisconnected(bool argWasOpen, const std::string& argDetail) {
        DialogueRequests::invalidateCompanionComment();
        CombatBark::get().invalidate("disconnect");
        if (argWasOpen) {
            CompanionOrders::get().onDisconnected();
            FollowActor::get().clear();
            CombatActions::get().clear();
            VampireFeed::get().clear();
            FollowPace::get().clear();
            CastSpellCapture::get().clear();
            CastSpellExecute::get().clear();
            ConfirmedTrading::get().onDisconnected();
            RoomRental::get().onDisconnected();
            HireCarriage::get().cancel("cancelled");
            MakeFollower::get().cancel("cancelled");
            DialogueResults::resetRechat(true);
            if (const auto* tasks = SKSE::GetTaskInterface()) {
                GameTask::add(tasks, []() { ConversationManners::releaseAttention("disconnect"); });
            }
            PushToTalk::get().cancel("disconnect");
            VrHaptics::clear();
            OpenMic::get().onServerLost();
            if (const auto session = LoadEpoch::sessionOf(LoadEpoch::ready())) {
                NarratorDialogue::cancel(*session);
                AssistantDialogue::cancel(*session, "disconnect");
            }
        }
        ConnectionNotice::get().onSocketDisconnected(argWasOpen, argDetail);
        if (argWasOpen) {
            PluginApi::get().onServerLost();
        }
    }

    void GameEvents::onApiResult(const ApiResponse& argResponse, const std::string& argPath) {
        // Only the on-screen notice reacts; ApiClient already logged a failed request.
        ConnectionNotice::get().onApiResult(argResponse, argPath);
    }

    bool GameEvents::playerUpdateHooked() {
        return playerUpdateInstalled.load();
    }

    void GameEvents::enableVoicePolling() {
        // Without a player update there is nothing to poll from, and the key presses keep their input-thread path.
        if (!playerUpdateInstalled.load() || voicePolling.exchange(true)) {
            return;
        }
        spdlog::info("push_to_talk_voice_polling_enabled reason=key_bound");
    }

    void GameEvents::onServerMessage(const nlohmann::json& argMessage) {
        // Messages are already logged by ServerSocket. Three shapes arrive: {"type":"message_available"}
        // announces a queued message (AI dialogue) to fetch, {"type":"rpc.request"} is a game call the
        // server waits on, and {"type":"notification","data":{"type":...}} carries a result; each data
        // type is routed here. Handlers that touch the game must go through SKSE::GetTaskInterface()->AddTask.
        if (argMessage.value("type", nlohmann::json()) == "message_available") {
            DialogueResults::onMessageAvailable(argMessage);
            NarratorDialogue::onMessageAvailable(argMessage);
            AssistantDialogue::onMessageAvailable(argMessage);
            NarratorActions::onMessageAvailable(argMessage);
            PlayerSong::onMessageAvailable(argMessage);
            return;
        }
        if (argMessage.value("type", nlohmann::json()) == RpcDispatcher::REQUEST_TYPE) {
            RpcDispatcher::get().onRequest(argMessage);
            return;
        }
        const auto data = argMessage.find("data");
        if (argMessage.value("type", nlohmann::json()) != "notification" || data == argMessage.end() || !data->is_object()) {
            return;
        }
        const auto type = data->value("type", nlohmann::json());
        if (type == "npc.add.result") {
            NpcRegistration::onResult(*data);
        } else if (type == "npc.settings") {
            // The NPC editor saved new settings of an object NPC.
            const auto id = data->find("character_id");
            ObjectNpcs::applySettings(id != data->end() && id->is_number_integer() ? id->get<std::int64_t>() : 0, std::string(),
                data->value("object_settings", nlohmann::json()));
        } else if (type == "plugins.status") {
            // A plugin's state changed outside a sync (sync.md, "Report"); CHIM_API's status cache follows it.
            PluginSync::get().onStatusPush(*data);
        } else if (type == "dialogue.private_thought") {
            // A private thought finished storing after its spoken line was already confirmed played.
            const auto playthrough = data->find("playthrough_id");
            const auto messageId = data->find("message_id");
            const auto thought = data->find("thought");
            if (playthrough != data->end() && playthrough->is_string()
                && messageId != data->end() && messageId->is_number_integer() && messageId->get<std::int64_t>() > 0
                && thought != data->end() && thought->is_string() && !thought->get_ref<const std::string&>().empty()) {
                if (const auto* tasks = SKSE::GetTaskInterface()) {
                    auto playthroughId = playthrough->get<std::string>();
                    const auto id = messageId->get<std::int64_t>();
                    auto text = thought->get<std::string>();
                    GameTask::add(tasks, [playthroughId = std::move(playthroughId), id, text = std::move(text)]() {
                        if (SaveState::playthroughId() == playthroughId) {
                            ChatView::attachThought("npc:" + std::to_string(id), text);
                        }
                    });
                }
            }
        }
    }

    void GameEvents::onSkseMessage(SKSE::MessagingInterface::Message* argMessage) {
        // The load order is sent when the load order is known and again when each new game or
        // loaded save starts its session, so a restarted server learns it before the session sends any
        // rid. Known NPCs are forgotten before each game starts, and the actors already loaded are
        // scanned once its session started.
        if (!argMessage) {
            return;
        }
        switch (argMessage->type) {
            case SKSE::MessagingInterface::kPostPostLoad:
                // Every plugin has loaded and registered its listeners, so HIGGS can be asked for its API (VR only).
                PlayerGrab::connect();
                // The same moment SKSE plugins that extend CHIM listen for CHIM's C++ interface (CHIM_API.h).
                ChimCppApi::get().announce();
                break;
            case SKSE::MessagingInterface::kDataLoaded:
                spdlog::info("game_data_loaded");
                CharacterCreator::restoreFaces();
                GameTask::installVrPump();
                // Plugin folders are scanned and hashed on a background thread; the sync waits for that scan.
                PluginSync::get().startScan();
                // Loose Data/CHIM/ CSV and JSON packs are scanned on a background thread too.
                AutoImportSync::get().startScan();
                // Vanilla quest dialogue: groups every topic by its owner quest now, and indexes the plugins'
                // INFO records on a background thread, so no listing ever scans a file on the game thread.
                QuestDialogue::get().buildIndex();
                // Background Life travel times: the navmesh graph is copied now and completed on a background thread.
                BglNavGraph::get().start();
                // Faction and location editor IDs for the exports, read from the plugin files on a background thread.
                PluginEditorIds::get().start();
                // Companion orders, trading, the narrator welcome and the narrator book reading need the player
                // update too, so select a source even when push-to-talk, orders and trading are all off.
                {
                    const bool openMic = OpenMic::get().start();
                    if (openMic) {
                        // The server usually connects before game data loads, while open mic was not running to read its settings.
                        OpenMic::get().refreshSettings("start");
                    }
                    const bool voice = PushToTalk::get().start(openMic ||
                        (Config::get().vr && (VrInput::wheelInstalled() || (Config::get().vrGestures && GetModuleHandleW(L"VRIK.dll")))));
                    const bool orders = CompanionOrders::get().install();
                    const bool trading = ConfirmedTrading::get().install();
                    // Background Life drive mode only needs its records and the alias helpers.
                    BglDrive::get().install();
                    const bool updateInstalled = installPlayerUpdate(voice);
                    RpcDispatcher::get().setBoundGameAvailable(updateInstalled);
                    if (updateInstalled) {
                        // Schedule tasks require regular updates for native expiry.
                        ScheduleTask::get().install();
                        if (orders) {
                            CompanionOrders::get().enable();
                        }
                        if (trading) {
                            ConfirmedTrading::get().enable();
                        }
                    }
                    playerUpdateInstalled = updateInstalled;
                }
                registerScriptEvents();
                // Background frames for stored looks; starts nothing unless [Vision] Background is on.
                BackgroundVision::get().start();
                // A typed line, Cancel reply and opening the chat each end a push-to-talk take first, so
                // its late transcript is never sent after them. Opening the chat then checks the server
                // connection. A typed line carries the session of the epoch the chat captured before its
                // game-thread queue, looked up here synchronously on the game thread.
                ChatView::init(
                    [](const std::string& argText, std::uint64_t argOriginEpoch, bool argDirector) {
                        Soulgaze::get().cancel();
                        PushToTalk::get().cancel("typed_line");
                        const auto session = LoadEpoch::sessionOf(argOriginEpoch);
                        return argDirector ? DialogueRequests::sendDirectorLine(argText, session) : DialogueRequests::sendPlayerLine(argText, session);
                    },
                    DialogueRequests::describeTarget,
                    []() {
                        Soulgaze::get().cancel();
                        PushToTalk::get().cancel("player_cancel");
                        // Withdraws a waiting purchase even while the narrator is the target, where the
                        // NPC replies below are left alone.
                        ConfirmedTrading::get().cancelPending("player_cancel");
                        // A grant already started on this save is rolled back. A paid room is left to its timer.
                        RoomRental::get().cancelPending("player_cancel");
                        HireCarriage::get().cancel("player_cancel");
                        MakeFollower::get().cancel("player_cancel");
                        CombatBark::get().invalidate("player_cancel");
                        // NPC replies are left alone while the narrator or the assistant is the target, as before.
                        const auto session = LoadEpoch::sessionOf(LoadEpoch::ready());
                        if (!session || (!NarratorDialogue::isTarget(*session) && !AssistantDialogue::isTarget(*session))) {
                            DialogueRequests::cancelReplies();
                        }
                    },
                    []() {
                        openMicPress = 0;
                        Soulgaze::get().cancel();
                        PushToTalk::get().cancel("chat_opened");
                        ConnectionNotice::get().checkNow();
                        // The NPC a typed line would go to stops and faces the player while the player types.
                        GameTask::add(SKSE::GetTaskInterface(), []() {
                            std::string problem;
                            const auto target = DialogueRequests::prepareTarget(problem, false, true, true);
                            if (target) {
                                ConversationManners::holdForChat(target->listenerHandle.get().get());
                            }
                        });
                    });
                initUtilities();
                // Opened from the title of the chat or of the Utilities window, so it is created after both.
                MasterMenuView::init();
                if (Config::get().vr) {
                    // All view key handlers are now registered. The VR sink replaces the desktop listeners.
                    if (auto* input = RE::BSInputDeviceManager::GetSingleton()) {
                        input->AddEventSink<RE::InputEvent*>(new VrInput(PushToTalkInputSink::onVrInput, PushToTalk::gameInForeground));
                    } else {
                        spdlog::warn("vr_input_disabled reason=no_input_manager");
                    }
                }
                DiariesView::init();
                PluginsView::init();
                BackgroundLifeView::init();
                BrowserView::init();
                StatusHudView::init();
                ConfirmationView::init();
                InteractView::init();
                InteractActions::get().setCompletionHandler(InteractView::notifyCompletion);
                ConfigManagerView::init();
                SaveState::setEndingHandler([]() {
                    // Every epoch move reaches here, including revert and reactivate. Those two do not
                    // pass the pre-load or new-game action cleanup. Drop the open plugin attempt on
                    // this thread. The view cleanup stays deferred and is unchanged.
                    InteractActions::get().onGameEnding();
                    InteractCompositions::get().onGameEnding();
                    // Plugin actions still open are reported expired; a Confirm question of the old game is dropped.
                    PluginActions::get().onGameEnding();
                    PluginApi::get().onGameEnding();
                    // An assistant turn of the ended game is cancelled on the server and never plays.
                    AssistantDialogue::onGameEnding();
                    RoomRental::get().onGameEnding();
                    HireCarriage::get().clear();
                    MakeFollower::get().clear();
                    CarriageTravel::get().onGameEnding();
                    // Revert-only transitions follow the same path; queued work keeps its original epoch.
                    const auto epoch = LoadEpoch::current();
                    ViewSupport::onGameThread([epoch]() {
                        if (LoadEpoch::current() == epoch) {
                            updateSpeechMix(false);
                            UiHost::clearPortraits();
                            MasterMenuView::onGameEnding();
                            DiariesView::onGameEnding();
                            PluginsView::onGameEnding();
                            BackgroundLifeView::onGameEnding();
                            BrowserView::onGameEnding();
                            StatusHudView::onGameEnding();
                            ConfirmationView::onGameEnding();
                            InteractView::onGameEnding();
                            SoulgazeHandoff::onGameEnding();
                            ConfigManagerView::onGameEnding();
                            ChatView::clearContext();
                        }
                    });
                });
                ReferenceResolver::sendLoadOrder();
                // Runs once per session, on the game thread, after save/created or save/loaded was
                // queued: the load order first, so the server knows the load order before any rid, then the
                // NPCs of the loaded game.
                SaveState::setReadyHandler([]() {
                    CrimeEvents::get().onLoad();
                    // Read once: SaveState changes the ready session only on this thread, so it holds
                    // for the whole handler.
                    const auto session = LoadEpoch::sessionOf(LoadEpoch::ready());
                    if (session) {
                        NarratorDialogue::onLoad(*session, NarratorDialogue::LoadOrigin::LoadReady);
                    }
                    // Once this load's load order is accepted, the location and faction catalogs are checked against it.
                    ReferenceResolver::sendLoadOrder([epoch = LoadEpoch::ready()]() {
                        LocationExport::get().onManifestAccepted(epoch);
                        FactionExport::get().onManifestAccepted(epoch);
                        MapIconSync::get().onManifestAccepted(epoch);
                        // After the two checks above, so Initialize CHIM waits on the exports they start.
                        InitializeChim::get().onManifestAccepted(epoch);
                    });
                    // The Recent Context starts with the save's latest lines.
                    if (session) {
                        ChatView::showRecentLines(*session);
                    }
                    // Object NPCs of this save are registered again, before anything else unfinished is resent.
                    ObjectNpcs::registerAll();
                    ObjectNpcs::grantPower();
                    NpcRegistration::sendUnfinished();
                    NpcRegistration::scanLoadedActors();
                    // Queued after save/loaded, so the server has restored its NPCs when it answers.
                    BglRoster::synchronize();
                    // The policy read is queued after the load order and the NPCs. Until it answers,
                    // every named pickup is reported as before.
                    if (session) {
                        ActionEvents::onLoadReady(*session);
                    }
                    Reanimations::get().onLoadReady();
                    Resurrections::get().onLoadReady();
                    // Handlers that subscribed before this load was ready register again from this event.
                    InteractActions::get().onLoadReady();
                    // CHIM_API accepts calls for this load: plugins hear CHIM_Ready.
                    PluginApi::get().onLoadReady();
                    // The server's overrides of this load start empty, and the player's place is known for cell changes.
                    NpcOverrides::get().onLoadReady();
                    // The Interact power follows the server's interact.config for this load.
                    InteractPower::get().onLoadReady();
                });
                break;
            case SKSE::MessagingInterface::kSaveGame:
                // The save's name, sent with its save/created as player.save_file.
                SaveState::noteSaveFile(argMessage->data, argMessage->dataLen);
                break;
            case SKSE::MessagingInterface::kPreLoadGame:
                // Before anything else: readiness and the session end and a new local epoch starts, so
                // queued work and late answers of the old game are dropped from here on. The save's
                // name is noted first for save/loaded and for the playthrough ID of a save without one.
                SaveState::noteLoadFile(argMessage->data, argMessage->dataLen);
                SaveState::invalidate("pre_load");
                InteractActions::get().onGameEnding();
                InteractCompositions::get().onGameEnding();
                DialogueRequests::invalidateCompanionComment();
                CombatBark::get().invalidate("load");
                LocationExport::get().onGameEnding();
                FactionExport::get().onGameEnding();
                InitializeChim::get().onGameEnding();
                BglMapTiles::get().onGameEnding();
                CompanionOrders::get().onGameEnding();
                FollowActor::get().clear();
                CombatActions::get().clear();
                VampireFeed::get().clear();
                FollowPace::get().clear();
                CastSpellCapture::get().clear();
                CastSpellExecute::get().clear();
                ConfirmedTrading::get().onGameEnding();
                DialogueActions::get().clear();
                EndConversation::get().clear();
                SheatheWeapon::get().clear();
                ComeCloser::get().clear();
                EquipGear::get().clear();
                EquipGear::remover().clear();
                ConsumeItem::get().clear();
                Toast::get().clear();
                DrinkAnimation::get().clear();
                NarratorActions::get().clear();
                ForgiveCrime::get().clear();
                AddBounty::get().clear();
                PayBounty::get().clear();
                ArrestPlayer::get().clear();
                GiveGoldTo::get().clear();
                GiveItemTo::get().clear();
                NpcTasks::get().clear();
                TakeHeldItem::get().clear();
                PickUpItem::get().clear();
                GoThrough::get().clear();
                OpenInventory::get().clear();
                Training::get().clear();
                AgentRegistry::get().clear();
                NpcRegistration::clearPending();
                // The server cancels pending dialogue on load; lines of the old game are not spoken.
                Soulgaze::get().cancel();
                ManualCapture::get().cancel();
                BackgroundVision::get().cancel();
                UseSoulGaze::get().clear();
                PushToTalk::get().cancel("load");
                VrHaptics::clear();
                VrWrist::hide();
                VrWrist::cancel();
                DialogueResults::resetRechat();
                QuestObjectiveComments::cancel("pre_load");
                updateSpeechMix(false);
                SpeakerManager::get().stopAll();
                VanillaVoiceMute::restoreAll("pre_load");
                HeadTracking::forgetAll("pre_load");
                break;
            case SKSE::MessagingInterface::kNewGame:
                // The old game ends first; the load order and NPCs follow as soon as the new game's
                // session started (SaveState's ready handler).
                SaveState::invalidate("new_game");
                InteractActions::get().onGameEnding();
                InteractCompositions::get().onGameEnding();
                DialogueRequests::invalidateCompanionComment();
                CombatBark::get().invalidate("new_game");
                LocationExport::get().onGameEnding();
                FactionExport::get().onGameEnding();
                InitializeChim::get().onGameEnding();
                BglMapTiles::get().onGameEnding();
                CompanionOrders::get().onGameEnding();
                FollowActor::get().clear();
                CombatActions::get().clear();
                VampireFeed::get().clear();
                FollowPace::get().clear();
                CastSpellCapture::get().clear();
                CastSpellExecute::get().clear();
                ConfirmedTrading::get().onGameEnding();
                DialogueActions::get().clear();
                EndConversation::get().clear();
                SheatheWeapon::get().clear();
                ComeCloser::get().clear();
                EquipGear::get().clear();
                EquipGear::remover().clear();
                ConsumeItem::get().clear();
                Toast::get().clear();
                DrinkAnimation::get().clear();
                NarratorActions::get().clear();
                ForgiveCrime::get().clear();
                AddBounty::get().clear();
                PayBounty::get().clear();
                ArrestPlayer::get().clear();
                GiveGoldTo::get().clear();
                GiveItemTo::get().clear();
                NpcTasks::get().clear();
                TakeHeldItem::get().clear();
                PickUpItem::get().clear();
                GoThrough::get().clear();
                OpenInventory::get().clear();
                Training::get().clear();
                CompanionOrders::get().onGameStarted(true);
                BglDrive::get().onGameStarted();
                ScheduleTask::get().onGameStarted(true);
                NpcPlanRpc::get().onGameStarted();
                ScriptRpc::get().onGameStarted();
                AgentRegistry::get().clear();
                NpcRegistration::clearPending();
                Soulgaze::get().cancel();
                BackgroundVision::get().cancel();
                UseSoulGaze::get().clear();
                PushToTalk::get().cancel("new_game");
                VrHaptics::clear();
                VrWrist::hide();
                VrWrist::cancel();
                DialogueResults::resetRechat();
                QuestObjectiveComments::cancel("new_game");
                updateSpeechMix(false);
                SpeakerManager::get().stopAll();
                VanillaVoiceMute::restoreAll("new_game");
                HeadTracking::forgetAll("new_game");
                SaveState::onNewGame();
                ConnectionNotice::get().onGameStarted();
                PluginSync::get().queueCompatibilityNotice();
                break;
            case SKSE::MessagingInterface::kPostLoadGame:
                // data is true when the save loaded; after a failed load the game state is unchanged. Either
                // way the order quest's aliases are cleaned up before another order is offered.
                CompanionOrders::get().onGameStarted(argMessage->data != nullptr);
                BglDrive::get().onGameStarted();
                ScheduleTask::get().onGameStarted(argMessage->data != nullptr);
                NpcPlanRpc::get().onGameStarted();
                ScriptRpc::get().onGameStarted();
                if (!argMessage->data) {
                    spdlog::warn("game_load_failed");
                    break;
                }
                // The session starts here, without waiting for the server; NPCs are registered from the
                // ready handler. A failed load above stays not ready until a new load.
                SaveState::onGameLoaded();
                ConnectionNotice::get().onGameStarted();
                PluginSync::get().queueCompatibilityNotice();
                break;
            default:
                break;
        }
    }

    void GameEvents::initUtilities() {
        // The window shows the export's progress each time it changes and when it opens; its buttons
        // start and stop the export. Everything here runs on the game thread.
        // Each export also tells Initialize CHIM, which runs them as its steps.
        const auto showProgress = [](const VoiceExport::Progress& argProgress) {
            UtilitiesView::setVoiceExport({argProgress.running, argProgress.total, argProgress.stored, argProgress.failed, argProgress.missing, argProgress.message});
            InitializeChim::get().onStepProgress(InitializeChim::Step::Voices, argProgress.running, argProgress.message);
        };
        VoiceExport::get().setProgressHandler(showProgress);
        const auto showLocations = [](const LocationExport::Progress& argProgress) {
            UtilitiesView::setLocationExport({argProgress.running, argProgress.total, argProgress.sent, argProgress.stored, argProgress.refused, argProgress.message});
            InitializeChim::get().onStepProgress(InitializeChim::Step::Locations, argProgress.running, argProgress.message);
        };
        LocationExport::get().setProgressHandler(showLocations);
        FactionExport::get().setProgressHandler([](const FactionExport::Progress& argProgress) {
            InitializeChim::get().onStepProgress(InitializeChim::Step::Factions, argProgress.running, argProgress.message);
        });
        const auto showMapTiles = [](const BglMapTiles::Progress& argProgress) {
            UtilitiesView::setMapTiles({argProgress.running, argProgress.total, argProgress.done, argProgress.ready, argProgress.missing, argProgress.uploaded,
                argProgress.refused, argProgress.message});
            InitializeChim::get().onStepProgress(InitializeChim::Step::MapTiles, argProgress.running, argProgress.message);
        };
        BglMapTiles::get().setProgressHandler(showMapTiles);
        const auto showInitialize = [](const InitializeChim::Progress& argProgress) {
            UtilitiesView::setInitialize({argProgress.running, argProgress.step, argProgress.steps, argProgress.message});
        };
        InitializeChim::get().setProgressHandler(showInitialize);
        // Every terrain tile that finishes, the in-game map's as well, is sent to the server from here on.
        BglMapTiles::get().init();
        NamedPlaces::get().setStateHandler([](const NamedPlaces::State& argState) {
            UtilitiesView::setNamedPlace({argState.busy, argState.outdoors, argState.hasPlace, argState.placeId, argState.placeName, argState.placeKind,
                argState.placeTags, argState.placeDescription, argState.placeParent, argState.placeHold, argState.bglPlace, argState.count,
                argState.limit, argState.message});
        });
        UtilitiesView::init(
            []() { VoiceExport::get().start(); }, []() { VoiceExport::get().stop(); },
            [showProgress, showLocations, showMapTiles, showInitialize]() {
                showInitialize(InitializeChim::get().getProgress());
                showProgress(VoiceExport::get().getProgress());
                showLocations(LocationExport::get().getProgress());
                showMapTiles(BglMapTiles::get().getProgress());
                // Opening the window asks which named place the player stands in.
                NamedPlaces::get().look();
                QuestStop::get().show();
            });
        UtilitiesView::setLocationActions([]() { LocationExport::get().start(); }, []() { LocationExport::get().stop(); });
        UtilitiesView::setMapTileActions([]() { BglMapTiles::get().start(); }, []() { BglMapTiles::get().stop(); });
        UtilitiesView::setInitializeActions([]() { InitializeChim::get().start(); }, []() { InitializeChim::get().stop(); });
        UtilitiesView::setPlaceActions(
            [](const std::string& argName, double argRadius, bool argShared, const std::vector<std::string>& argTags, const std::string& argDescription) {
                NamedPlaces::get().create(argName, argRadius, argShared, argTags, argDescription);
            },
            [](std::int64_t argPlaceId, const std::string& argName, double argRadius, const std::vector<std::string>& argTags,
                const std::string& argDescription) { NamedPlaces::get().update(argPlaceId, argName, argRadius, argTags, argDescription);
            },
            [](std::int64_t argPlaceId) { NamedPlaces::get().remove(argPlaceId); });
        QuestStop::get().setStateHandler([](const QuestStop::State& argState) { UtilitiesView::setQuestStop({argState.busy, argState.message}); });
        UtilitiesView::setQuestStopAction([]() { QuestStop::get().stopAll(); });
    }

    void GameEvents::registerScriptEvents() {
        // Every script event the plugin listens to is added here, one line each.
        if (!RE::ScriptEventSourceHolder::GetSingleton()) {
            spdlog::error("script_events_disabled reason=no_event_source_holder");
            return;
        }

        // A reference's 3D was loaded: if it is an actor, it may be an NPC the player is meeting (it waits
        // for [Npcs] NameSettleSeconds and AddDistance). The game sends this event from worker threads too,
        // and NpcRegistration keeps its waiting list on the game thread, so the actor is handed over by ID.
        listen<RE::TESObjectLoadedEvent>([](const RE::TESObjectLoadedEvent& argEvent) {
            // An object NPC that unloads ends its reply; only the plain ID is compared.
            if (!argEvent.loaded) {
                ObjectNpcs::onObjectChanged(argEvent.formID, 0);
            }
            const auto* tasks = SKSE::GetTaskInterface();
            if (!argEvent.loaded || !tasks || !RE::TESForm::LookupByID<RE::Actor>(argEvent.formID)) {
                return;
            }
            GameTask::add(tasks, [formId = argEvent.formID]() {
                HeadTracking::onActorLoaded(formId);
                NpcRegistration::onActorLoaded(RE::TESForm::LookupByID<RE::Actor>(formId));
            });
        });

        // Cell transitions can happen within one named location. Use the event payload as
        // an invalidation signal without trying to re-read the actor or the scene here.
        // Skyrim 1.7.99 added a base class to PlayerCharacter, so its cell event source moved from 0x2D8 to
        // 0x2E0. The pinned CommonLib only knows 0x2D0 and 0x2D8 and would add the sink into the wrong object,
        // so the flat runtimes read 0x2D0 / 0x2D8 / 0x2E0 by version, as current CommonLibSSE-NG does.
        // VR PlayerCharacter has three extra VR event sink bases at 0x2D0-0x2E0, so its cell event source is at
        // 0x2E8. The pinned CommonLib reads 0x2D0 there, the VROverlayChange sink; current CommonLibSSE-NG reads 0x2E8.
        if (auto* player = RE::PlayerCharacter::GetSingleton()) {
            auto* cellEvents = player->AsBGSActorCellEventSource();
            constexpr REL::Version RUNTIME_SSE_1_7_99(1, 7, 99, 0);
            if (REL::Module::IsVR()) {
                cellEvents = &REL::RelocateMember<RE::BSTEventSource<RE::BGSActorCellEvent>>(player, 0x2E8);
            } else if (REL::Module::get().version() >= RUNTIME_SSE_1_7_99) {
                cellEvents = &REL::RelocateMember<RE::BSTEventSource<RE::BGSActorCellEvent>>(player, 0x2E0);
            }
            cellEvents->AddEventSink(
                new CallbackEventSink<RE::BGSActorCellEvent>([](const RE::BGSActorCellEvent&) {
                    DialogueRequests::invalidateNearbyScene(SpeechLine::PLAYER_ID);
                    BackgroundVision::get().onPlayerCellChanged();
                    // A free-text Interact run belongs to the place it was asked in.
                    if (const auto* tasks = SKSE::GetTaskInterface()) {
                        GameTask::add(tasks, []() { InteractView::onPlayerCellChanged(); });
                    }
                    VanillaQuestDialogue::get().invalidate("cell_change");
                    // A pending private narrator reply belongs to the place it was asked in; the scene is read on
                    // the game thread, since this event may arrive off it.
                    if (const auto* tasks = SKSE::GetTaskInterface()) {
                        GameTask::add(tasks, []() {
                            NarratorDialogue::onPlayerCellChanged();
                            // A Rechat exchange belongs to the place its root line was spoken in.
                            DialogueResults::onPlayerCellChanged();
                            // An assistant answer belongs to the place it was asked in, like a narrator reply.
                            AssistantDialogue::onPlayerCellChanged();
                            // A plugin's scene overrides end when the player leaves their place.
                            NpcOverrides::get().onPlayerCellChanged();
                        });
                    }
                }));
        }
        // A reference attached with its cell: a door that is not persistent becomes a building of the
        // Background Life map. BglPlaces takes only the ID of a door and reads it on the game thread.
        listen<RE::TESCellAttachDetachEvent>([](const RE::TESCellAttachDetachEvent& argEvent) {
            if (argEvent.attached && argEvent.reference) {
                BglPlaces::onReferenceAttached(argEvent.reference.get());
            }
        });
        listen<RE::TESMoveAttachDetachEvent>([](const RE::TESMoveAttachDetachEvent& event) {
            if (event.movedRef) {
                DialogueRequests::invalidateNearbyScene(event.movedRef->GetFormID());
                if (!event.isCellAttached) {
                    ObjectNpcs::onObjectChanged(event.movedRef->GetFormID(), 0);
                }
            }
        });

        // The player's location changed, also into no location. Nothing guarantees this event arrives on
        // the game thread, so only the new location's ID, the ready epoch and the event time are taken
        // here, and the location is read in a game-thread task. Changes before the session is ready are
        // not sent, as for every context event.
        listen<RE::TESActorLocationChangeEvent>([](const RE::TESActorLocationChangeEvent& argEvent) {
            if (!argEvent.actor || !argEvent.actor->IsPlayerRef()) {
                return;
            }
            const RE::FormID locationId = argEvent.newLoc ? argEvent.newLoc->GetFormID() : 0;
            BackgroundVision::get().onPlayerLocationChanged(locationId);
            const auto       originEpoch = LoadEpoch::ready();
            const auto       gametm = ContextEvents::currentGametm();
            const auto*      tasks = SKSE::GetTaskInterface();
            if (originEpoch == 0 || !tasks) {
                return;
            }
            GameTask::add(tasks, [locationId, originEpoch, gametm]() { ContextEvents::onPlayerLocationChanged(locationId, originEpoch, gametm); });
        });

        // An actor began or finished a dialogue line: the moment to read dialogue menu lines and
        // ambient subtitles.
        listen<RE::TESTopicInfoEvent>([](const RE::TESTopicInfoEvent& argEvent) {
            if (argEvent.type == RE::TESTopicInfoEvent::TopicInfoEventType::kTopicBegin) {
                VanillaVoiceMute::onTopicInfoBegin(argEvent.speakerRef.get());
                // A voice type still without a sample takes this line's voice file.
                const auto speaker = argEvent.speakerRef.get();
                VoiceExport::get().onTopicBegin(speaker ? speaker->GetFormID() : 0, argEvent.topicInfoFormID);
            }
            if (argEvent.type == RE::TESTopicInfoEvent::TopicInfoEventType::kTopicEnd) {
                const auto speakerRef = argEvent.speakerRef.get();
                VanillaQuestDialogue::get().onTopicInfoEnded(speakerRef ? speakerRef->GetFormID() : 0, argEvent.topicInfoFormID);
            }
            const auto topicSpeaker = argEvent.speakerRef.get();
            ContextEvents::onTopicInfo(argEvent.type == RE::TESTopicInfoEvent::TopicInfoEventType::kTopicEnd,
                topicSpeaker ? topicSpeaker->GetFormID() : 0, argEvent.topicInfoFormID);
            if (argEvent.type == RE::TESTopicInfoEvent::TopicInfoEventType::kTopicEnd) {
                MenuVoice::get().onTopicEnded();
            }
            // A game line without a voice file may be voiced with the NPC's own CHIM voice.
            SilentLineVoice::get().onTopicInfo(topicSpeaker ? topicSpeaker->GetFormID() : 0, argEvent.topicInfoFormID,
                argEvent.type == RE::TESTopicInfoEvent::TopicInfoEventType::kTopicEnd);
            CarriageDestinations::noteStockFerryActivity(argEvent.topicInfoFormID);
        });
        listen<RE::TESQuestStageEvent>([](const RE::TESQuestStageEvent& argEvent) {
            CarriageDestinations::noteStockFerryActivity(argEvent.formID, argEvent.stage);
            VanillaQuestDialogue::get().onQuestStage(argEvent.formID, argEvent.stage);
            // Only stages the server watches go further; every other stage ends at one hash lookup.
            QuestMilestones::get().onQuestStage(argEvent.formID, argEvent.stage);
            // A stage can complete or rename what the journal shows.
            QuestMemory::markJournalStale();
        });
        listen<RE::TESQuestStartStopEvent>([](const RE::TESQuestStartStopEvent& argEvent) {
            if (argEvent.started) {
                VanillaQuestDialogue::get().onQuestStarted(argEvent.formID);
            }
        });

        // Every key sink below is registered even while its key is unbound, since the MCM can bind or change
        // a key while the game runs; each sink reads its key on every batch of input events.
        auto* input = RE::BSInputDeviceManager::GetSingleton();
        // Leave other plugins' update hooks intact. Empty input batches also service pending windows.
        if (!playerUpdateHooked() && input) {
            input->AddEventSink<RE::InputEvent*>(new CallbackEventSink<RE::InputEvent*>([](RE::InputEvent* const&) {
                // Normally idle. If the engine dispatches input off-thread, queue at most one
                // desktop task. VR already runs CHIM game tasks on this same input batch.
                if (!UiHost::openingPending() && (!LoadEpoch::ready() || (!StatusHudView::isEnabled() && !PluginSync::get().noticePending()))) {
                    return;
                }
                static std::atomic<bool> queued{false};
                if (queued.exchange(true)) {
                    return;
                }
                // Serialize the deadline with the same flag as the work, so the HUD alone
                // never queues a task for every frame.
                static std::chrono::steady_clock::time_point nextHud{};
                const auto now = std::chrono::steady_clock::now();
                if (!UiHost::openingPending() && now < nextHud) {
                    queued = false;
                    return;
                }
                nextHud = now + StatusHudView::POLL_INTERVAL;
                const auto poll = []() {
                    UiHost::pollOpening();
                    if (LoadEpoch::ready()) {
                        PluginSync::get().pollCompatibilityNotice();
                        StatusHudView::poll();
                    }
                    queued = false;
                };
                if (REL::Module::IsVR()) {
                    GameTask::run(poll);
                } else if (ActorCondition::onMainThread()) {
                    poll();
                } else if (auto* tasks = SKSE::GetTaskInterface()) {
                    GameTask::add(tasks, poll);
                } else {
                    queued = false;
                }
            }));
        }
        if (playerUpdateHooked() || input) {
            UiHost::enableOpeningPump();
        }
        // Input batches continue while the map pauses player updates.
        if (input && !REL::Module::IsVR()) {
            input->AddEventSink<RE::InputEvent*>(new CallbackEventSink<RE::InputEvent*>([](RE::InputEvent* const&) {
                BglLocalMap::onInputBatch();
            }));
        }
        // [Npcs] ActivateKey: a key-down outside menus activates the actor under the crosshair by hand.
        if (input && !Config::get().vr) {
            addNpcKeySink(*input, Hotkey::NpcActivate, "activate", activateCrosshairActor);
        }

        // [Npcs] ResetKey: a key-down outside menus ends every companion order and Background Life slot
        // CHIM holds on the actor under the crosshair, so its own packages (a follower framework's too)
        // run again.
        if (input && !Config::get().vr) {
            addNpcKeySink(*input, Hotkey::NpcReset, "reset", resetCrosshairActor);
        }
        // [Npcs] EditKey: opens CHIM Settings on the NPC editor of the crosshair NPC or the NPC last spoken to.
        if (input && !Config::get().vr) {
            addNpcKeySink(*input, Hotkey::NpcEdit, "edit", editNpcFromKey);
        }
        spdlog::info("npc_keys_registered activate={} reset={} edit={} input={}", Config::key(Hotkey::NpcActivate), Config::key(Hotkey::NpcReset),
            Config::key(Hotkey::NpcEdit), input != nullptr);

        // [Interact] Key: opens Interact like the power and the Master Menu entry. The press is only matched
        // here; the view's own checks run on the game thread and refuse menus, a paused game or a busy view.
        if (input && !Config::get().vr) {
            input->AddEventSink<RE::InputEvent*>(new CallbackEventSink<RE::InputEvent*>([](RE::InputEvent* const& argEvents) {
                const auto interactKey = Config::key(Hotkey::Interact);
                if (interactKey == 0 || ChatView::isVisible()) {
                    return;
                }
                for (auto* event = argEvents; event; event = event->next) {
                    const auto* button = event->GetEventType() == RE::INPUT_EVENT_TYPE::kButton ? event->AsButtonEvent() : nullptr;
                    if (button && button->IsDown() && ViewSupport::keyCode(*button) == interactKey) {
                        InteractPower::get().onKey();
                    }
                }
            }));
        }
        spdlog::info("interact_key_registered key={} input={}", Config::key(Hotkey::Interact), input != nullptr);

        // [Inventory] GrabKey: inside the inventory, puts one of the selected item in the player's hands. The press
        // is only matched here; the game-thread task checks that the inventory is open and does the rest.
        if (input) {
            input->AddEventSink<RE::InputEvent*>(new CallbackEventSink<RE::InputEvent*>([](RE::InputEvent* const& argEvents) {
                const auto grabKey = static_cast<std::uint32_t>(Config::get().inventoryGrabKey);
                if (grabKey == 0 || ChatView::isVisible()) {
                    return;
                }
                for (auto* event = argEvents; event; event = event->next) {
                    const auto* button = event->GetEventType() == RE::INPUT_EVENT_TYPE::kButton ? event->AsButtonEvent() : nullptr;
                    if (button && button->IsDown() && ViewSupport::keyCode(*button) == grabKey) {
                        InventoryGrab::get().onKey();
                    }
                }
            }));
        }
        spdlog::info("inventory_grab_key_registered key={} input={}", Config::get().inventoryGrabKey, input != nullptr);

        // [Voice] PushToTalkKey: held to speak to the NPC. IsDown is only the first press (repeats are
        // held events), so holding the key never starts a second take.
        if (input && !Config::get().vr) {
            input->AddEventSink<RE::InputEvent*>(new PushToTalkInputSink());
        }

        if (input && !Config::get().vr) {
            input->AddEventSink<RE::InputEvent*>(new CallbackEventSink<RE::InputEvent*>([](RE::InputEvent* const& argEvents) {
                const auto visionKey = Config::key(Hotkey::Soulgaze);
                if (visionKey == 0 || ChatView::isVisible()) {
                    return;
                }
                for (auto* event = argEvents; event; event = event->next) {
                    const auto* button = event->GetEventType() == RE::INPUT_EVENT_TYPE::kButton ? event->AsButtonEvent() : nullptr;
                    // Press, hold and release go to SoulgazeKey: tap, double-tap and hold, or a plain press with
                    // [Soulgaze] Gestures=0. Every action stops push-to-talk and a background frame first.
                    if (button && ViewSupport::keyCode(*button) == visionKey) {
                        SoulgazeKey::get().onButton(button->IsDown(), button->IsUp(), button->HeldDuration());
                    }
                }
            }));
        }

        // The dialogue menu opened: a new vanilla conversation starts. The book menu opened: the player
        // reads a book, from the world or the inventory (TESBookReadEvent is not used, the menu covers
        // both). The loading menu closed: the HUD shows again after a load. Menus that take over the game
        // also end a push-to-talk take. The UI sends this on the main thread.
        if (auto* ui = RE::UI::GetSingleton()) {
            ui->AddEventSink<RE::MenuOpenCloseEvent>(new CallbackEventSink<RE::MenuOpenCloseEvent>([](const RE::MenuOpenCloseEvent& argEvent) {
                StatusHudView::onGameMenuChanged();
                if (argEvent.opening && Config::get().vr && (Config::get().vrWristMode > 0 || Config::get().vrHeadGestures || Config::get().vrWave)) {
                    GameTask::add(SKSE::GetTaskInterface(), []() { VrWrist::hide(); });
                }
                if (argEvent.opening) {
                    OpenMic::get().onGameMenuOpened();
                }
                // Plugins hear every menu as CHIM_MenuOpened or CHIM_MenuClosed with its name.
                PluginApi::get().onMenuChanged(std::string(argEvent.menuName.c_str()), argEvent.opening);
                ConfirmationView::onGameMenuChanged(argEvent.menuName, argEvent.opening);
                InteractView::onGameMenuChanged(argEvent.menuName, argEvent.opening);
                ChatView::onNarratorMenu(argEvent.menuName, argEvent.opening);
                if (!argEvent.opening && argEvent.menuName == RE::RaceSexMenu::MENU_NAME) {
                    GameTask::add(SKSE::GetTaskInterface(), [epoch = LoadEpoch::ready()] {
                        if (LoadEpoch::isReady(epoch)) {
                            AutoPortraits::get().onFaceChanged();
                        }
                    });
                }
                // Follower exchanges and the player's InventoryMenu; both open on a UI thread, which
                // ItemEvents allows for.
                ItemEvents::get().onMenu(argEvent.menuName, argEvent.opening);
                if (argEvent.menuName == RE::ContainerMenu::MENU_NAME) {
                    GameTask::add(SKSE::GetTaskInterface(), [epoch = LoadEpoch::ready(), opening = argEvent.opening]() {
                        if (LoadEpoch::isReady(epoch)) {
                            CrimeEvents::get().onContainerMenu(opening);
                        }
                    });
                }
                // The name is copied here. OpenInventory reads the target only on the game thread.
                OpenInventory::get().onMenu(std::string(argEvent.menuName.c_str()), argEvent.opening);
                // Training reads its trainer only on the game thread, and only after its own claim.
                Training::get().onMenu(std::string(argEvent.menuName.c_str()), argEvent.opening);
                if (!argEvent.opening && argEvent.menuName == RE::MainMenu::MENU_NAME) {
                    ViewSupport::onGameThread(&MasterMenuView::onTitleClosed);
                }
                if (argEvent.menuName == RE::LoadingMenu::MENU_NAME && argEvent.opening) {
                    CarriageTravel::get().onLoadingMenuOpened();
                }
                // The local map is drawn while the map menu is open; Background Life may save it for the town.
                if (argEvent.menuName == RE::MapMenu::MENU_NAME) {
                    BglLocalMap::onMapMenu(argEvent.opening);
                }
                // Quests may have been tracked or untracked in the journal.
                if (!argEvent.opening && argEvent.menuName == RE::JournalMenu::MENU_NAME) {
                    QuestMemory::markJournalStale();
                }
                // A Smart Wait scene belongs to the Wait menu it opened; SmartWait's state lives on the game thread.
                if (argEvent.menuName == RE::SleepWaitMenu::MENU_NAME) {
                    const bool opening = argEvent.opening;
                    GameTask::add(SKSE::GetTaskInterface(), [opening]() { SmartWait::onSleepWaitMenu(opening); });
                }
                if (argEvent.opening && argEvent.menuName == RE::DialogueMenu::MENU_NAME) {
                    RoomRental::get().onVanillaDialogueOpened();
                    HireCarriage::get().cancel("interrupted");
                    MakeFollower::get().cancel("interrupted");
                    ContextEvents::onDialogueMenuOpened();
                    MenuVoice::get().onMenuOpened();
                    SilentLineVoice::get().onMenuOpened();
                } else if (!argEvent.opening && argEvent.menuName == RE::DialogueMenu::MENU_NAME) {
                    // The player's dialogue-menu line stops with the menu, and the server stops preparing choices.
                    MenuVoice::get().onMenuClosed();
                    SilentLineVoice::get().onMenuClosed();
                } else if (argEvent.opening && argEvent.menuName == RE::BookMenu::MENU_NAME) {
                    BookReads::onBookMenuOpened();
                } else if (!argEvent.opening && argEvent.menuName == RE::BookMenu::MENU_NAME) {
                    // Without BookMenuPatch, a letter note closed to show its letter opens again with that text.
                    BglLetterNotes::get().onBookMenuClosed();
                } else if (!argEvent.opening && argEvent.menuName == RE::InventoryMenu::MENU_NAME) {
                    BglLetterNotes::showDropped(BglLetterNotes::INVENTORY_CLOSED);
                } else if (!argEvent.opening && argEvent.menuName == RE::LoadingMenu::MENU_NAME) {
                    // The HUD is visible again, so a connection notice can now be seen.
                    ConnectionNotice::get().onLoadingFinished();
                    PluginSync::get().onLoadingFinished();
                }
                if (argEvent.opening) {
                    Soulgaze::get().onMenuOpened();
                    ManualCapture::get().onMenuOpened();
                    BackgroundVision::get().onMenuOpened();
                    UseSoulGaze::get().cancel("menu_opened");
                    PushToTalk::get().onMenuOpened(argEvent.menuName);
                }
            }));
        } else {
            spdlog::warn("menu_events_disabled reason=no_ui");
        }

        // Actions of the player and nearby NPCs (ActionEvents decides who is worth reporting).
        listen<RE::TESDeathEvent>([](const RE::TESDeathEvent& argEvent) {
            // dead is false at the moment of death and true when the body is processed later.
            if (!argEvent.dead && argEvent.actorDying) {
                auto* dying = argEvent.actorDying->As<RE::Actor>();
                auto* killer = argEvent.actorKiller ? argEvent.actorKiller->As<RE::Actor>() : nullptr;
                ActionEvents::onDeath(dying, killer);
                CrimeEvents::get().onKill(killer, dying);
                if (dying) {
                    SheatheWeapon::get().onActorLost(dying->GetFormID());
                    OpenInventory::get().onActorLost(dying->GetFormID());
                    Training::get().onActorLost(dying->GetFormID());
                    Toast::get().onActorLost(dying->GetFormID());
                    releaseOwnedApproach(dying);
                    EquipGear::get().onActorLost(dying->GetFormID());
                    EquipGear::remover().onActorLost(dying->GetFormID());
                    ConsumeItem::get().onActorLost(dying->GetFormID());
                    CastSpellExecute::get().onActorLost(dying->GetFormID());
                }
            }
        });
        // The newest hits tell what brought a dying actor down; reanimation magic raises it again.
        listen<RE::TESHitEvent>([](const RE::TESHitEvent& argEvent) { KillDetails::onHit(argEvent); });
        // A disease reaches the player as a spell whose effects then apply, so the player's spell list is looked at again.
        listen<RE::TESMagicEffectApplyEvent>([](const RE::TESMagicEffectApplyEvent& argEvent) {
            Reanimations::get().onEffectApplied(argEvent);
            if (argEvent.target && argEvent.target->IsPlayerRef()) {
                DetailEvents::onPlayerSpellsChanged();
            }
        });
        listen<RE::TESCombatEvent>([](const RE::TESCombatEvent& argEvent) {
            const auto state = argEvent.newState.get();
            if (argEvent.actor && state != RE::ACTOR_COMBAT_STATE::kSearching) {
                auto* actor = argEvent.actor->As<RE::Actor>();
                ActionEvents::onCombat(actor, argEvent.targetActor ? argEvent.targetActor->As<RE::Actor>() : nullptr,
                    state == RE::ACTOR_COMBAT_STATE::kCombat);
                if (actor && state == RE::ACTOR_COMBAT_STATE::kCombat) {
                    releaseOwnedApproach(actor);
                }
            }
        });
        listen<RE::TESEnterBleedoutEvent>([](const RE::TESEnterBleedoutEvent& argEvent) {
            auto* actor = argEvent.actor ? argEvent.actor->As<RE::Actor>() : nullptr;
            ActionEvents::onBleedout(actor);
            if (actor) {
                SheatheWeapon::get().onActorLost(actor->GetFormID());
                OpenInventory::get().onActorLost(actor->GetFormID());
                Training::get().onActorLost(actor->GetFormID());
                Toast::get().onActorLost(actor->GetFormID());
                releaseOwnedApproach(actor);
                EquipGear::get().onActorLost(actor->GetFormID());
                EquipGear::remover().onActorLost(actor->GetFormID());
                ConsumeItem::get().onActorLost(actor->GetFormID());
                CastSpellExecute::get().onActorLost(actor->GetFormID());
            }
        });
        // Level-ups, learned shouts and Words of Power, and the crime counts arrive as the game's
        // tracked statistics. Crimes read who detects the player, so they need the game thread.
        listen<RE::TESTrackedStatsEvent>([](const RE::TESTrackedStatsEvent& argEvent) {
            ActionEvents::onTrackedStat(argEvent.stat);
            const std::string stat = argEvent.stat.empty() ? std::string() : std::string(argEvent.stat.c_str());
            // Persuasion, intimidation, bribes and jail; the speaker is read while the dialogue menu still has it.
            DetailEvents::onTrackedStat(stat);
            if (ActorCondition::onMainThread()) {
                CrimeEvents::get().onTrackedStat(stat);
            } else if (const auto* tasks = SKSE::GetTaskInterface()) {
                GameTask::add(tasks, [stat]() { CrimeEvents::get().onTrackedStat(stat); });
            }
        });
        // The player's hits, as the possible victim of an assault. Every fighter's hits come through
        // here, so anything not hit by the player is dropped before any other work.
        listen<RE::TESHitEvent>([](const RE::TESHitEvent& argEvent) {
            auto* player = RE::PlayerCharacter::GetSingleton();
            auto* target = argEvent.target ? argEvent.target->As<RE::Actor>() : nullptr;
            if (!player || !target || argEvent.cause.get() != static_cast<RE::TESObjectREFR*>(player)) {
                return;
            }
            if (ActorCondition::onMainThread()) {
                CrimeEvents::get().onHit(player, target);
                return;
            }
            const auto targetHandle = target->GetHandle();
            if (const auto* tasks = SKSE::GetTaskInterface()) {
                GameTask::add(tasks, [targetHandle]() {
                    if (const auto hitTarget = targetHandle.get()) {
                        CrimeEvents::get().onHit(RE::PlayerCharacter::GetSingleton(), hitTarget.get());
                    }
                });
            }
        });
        listen<RE::TESSleepStartEvent>([](const RE::TESSleepStartEvent&) {
            ActionEvents::onSleep(true, false);
            BglRoster::onTimeSkip(true, "sleep");
        });
        listen<RE::TESSleepStopEvent>([](const RE::TESSleepStopEvent& argEvent) {
            ActionEvents::onSleep(false, argEvent.interrupted);
            BglRoster::onTimeSkip(false, "sleep");
        });
        listen<RE::TESWaitStartEvent>([](const RE::TESWaitStartEvent&) {
            ActionEvents::onWait(true, false);
            BglRoster::onTimeSkip(true, "wait");
        });
        listen<RE::TESWaitStopEvent>([](const RE::TESWaitStopEvent& argEvent) {
            ActionEvents::onWait(false, argEvent.interrupted);
            BglRoster::onTimeSkip(false, "wait");
        });

        // An AI package started, changed or ended. This fires constantly for every loaded actor, so only
        // plain IDs are taken and BglRoster drops everyone who is not a Background Life NPC first.
        listen<RE::TESPackageEvent>([](const RE::TESPackageEvent& argEvent) {
            if (argEvent.actor) {
                BglRoster::onPackageEvent(argEvent.actor->GetFormID(), argEvent.package, static_cast<std::uint32_t>(argEvent.type.get()));
            }
        });
        listen<RE::TESSpellCastEvent>([](const RE::TESSpellCastEvent& argEvent) {
            auto* caster = argEvent.object ? argEvent.object->As<RE::Actor>() : nullptr;
            // The Interact power opens the view and is never reported as an ordinary spell cast.
            if (InteractPower::isPower(argEvent.spell)) {
                if (caster && caster->IsPlayerRef()) {
                    InteractPower::get().onPowerCast();
                }
                return;
            }
            // So does the Make this an NPC power, which opens the CHIM menu on Make this an NPC.
            if (const auto* objectPower = ObjectNpcs::powerSpell(); objectPower && argEvent.spell == objectPower->GetFormID()) {
                if (caster && caster->IsPlayerRef()) {
                    ViewSupport::onGameThread([]() { MasterMenuView::openForObjectNpc(); });
                }
                return;
            }
            CastSpellExecute::get().onSpellCast(caster, argEvent.spell);
            ActionEvents::onSpellCast(caster, argEvent.spell);
        });
        listen<RE::TESFurnitureEvent>([](const RE::TESFurnitureEvent& argEvent) {
            ActionEvents::onFurniture(argEvent.actor ? argEvent.actor->As<RE::Actor>() : nullptr, argEvent.targetFurniture.get(),
                argEvent.type == RE::TESFurnitureEvent::FurnitureEventType::kEnter);
        });
        if (!REL::Module::IsVR()) {
            listen<RE::TESGrabReleaseEvent>([](const RE::TESGrabReleaseEvent&) {
                PlayerGrab::changed();
            });
        }
        listen<RE::TESActivateEvent>([](const RE::TESActivateEvent& argEvent) {
            ActionEvents::onActivate(argEvent.actionRef.get(), argEvent.objectActivated.get());
            CrimeEvents::get().onActivate(argEvent.actionRef.get(), argEvent.objectActivated.get());
        });
        // Keys turning in locks; DetailEvents keeps only the player's.
        listen<RE::TESLockChangedEvent>([](const RE::TESLockChangedEvent& argEvent) { DetailEvents::onLockChanged(argEvent.lockedObject.get()); });
        listen<RE::TESFastTravelEndEvent>([](const RE::TESFastTravelEndEvent& argEvent) {
            CarriageTravel::get().onFastTravelEnd(argEvent.fastTravelEndHours);
            ActionEvents::onFastTravel(argEvent.fastTravelEndHours);
        });
        listen<RE::TESSwitchRaceCompleteEvent>([](const RE::TESSwitchRaceCompleteEvent& argEvent) {
            ActionEvents::onRaceSwitched(argEvent.subject ? argEvent.subject->As<RE::Actor>() : nullptr);
        });

        // The item last aimed at, for Item NPC when a power or menu has cleared the crosshair. SKSE sends this on the game thread.
        if (auto* crosshair = SKSE::GetCrosshairRefEventSource()) {
            crosshair->AddEventSink(new CallbackEventSink<SKSE::CrosshairRefEvent>([](const SKSE::CrosshairRefEvent& argEvent) {
                NarratorObject::noteAimed(argEvent.crosshairRef.get());
            }));
        }

        // Weapon draw and sheathe and shouts come from SKSE's action events, which the game may send
        // from an animation thread. Only IDs are copied here; the actor is read later on the game thread.
        if (auto* actions = SKSE::GetActionEventSource()) {
            actions->AddEventSink(new CallbackEventSink<SKSE::ActionEvent>([](const SKSE::ActionEvent& argEvent) {
                const auto type = argEvent.type.get();
                const bool isWeapon = type == SKSE::ActionEvent::Type::kEndDraw || type == SKSE::ActionEvent::Type::kEndSheathe;
                const bool isShout = type == SKSE::ActionEvent::Type::kVoiceFire;
                const auto* tasks = SKSE::GetTaskInterface();
                if ((!isWeapon && !isShout) || !argEvent.actor || !tasks) {
                    return;
                }
                const auto actorHandle = argEvent.actor->GetHandle();
                const auto formId = argEvent.sourceForm ? argEvent.sourceForm->GetFormID() : 0;
                const bool drawn = type == SKSE::ActionEvent::Type::kEndDraw;
                GameTask::add(tasks, [actorHandle, formId, isShout, drawn]() {
                    const auto actor = actorHandle.get();
                    auto*      form = formId ? RE::TESForm::LookupByID(formId) : nullptr;
                    if (actor && isShout) {
                        ActionEvents::onShout(actor.get(), form);
                    } else if (actor) {
                        ActionEvents::onWeapon(actor.get(), form, drawn);
                        SheatheWeapon::get().onWeaponEvent(actor.get(), drawn);
                    }
                });
            }));
        } else {
            spdlog::warn("action_events_disabled reason=no_action_event_source");
        }

        // GRIP sends the affected NPC on the game thread. Ignore unrelated callbacks before reading a sender.
        if (Config::get().gripEvents) {
            if (auto* modEvents = SKSE::GetModCallbackEventSource()) {
                modEvents->AddEventSink(new CallbackEventSink<SKSE::ModCallbackEvent>([](const SKSE::ModCallbackEvent& argEvent) {
                    const std::string_view name = argEvent.eventName.empty() ? "" : argEvent.eventName.c_str();
                    if (!name.starts_with("GRIP_") || name.size() > 32 || name == "GRIP_TouchEnd") {
                        return;
                    }
                    const auto epoch = LoadEpoch::ready();
                    auto* npc = argEvent.sender ? argEvent.sender->As<RE::Actor>() : nullptr;
                    const auto* tasks = SKSE::GetTaskInterface();
                    if (!epoch || !npc || !tasks || !std::isfinite(argEvent.numArg)) {
                        return;
                    }
                    // Bound copied text and recheck both the load and the actor before recording the action.
                    GameTask::add(tasks, [epoch, name = std::string(name), text = Text::limit(Text::from(argEvent.strArg.c_str()), 64),
                                          number = argEvent.numArg, npcHandle = npc->GetHandle()]() {
                        if (LoadEpoch::isReady(epoch)) {
                            if (const auto actor = npcHandle.get()) {
                                ActionEvents::onGrip(actor.get(), name, text, number);
                            }
                        }
                    });
                }));
            } else {
                spdlog::warn("grip_events_disabled reason=no_mod_event_source");
            }
        }

        // Items moved between containers; ItemEvents keeps only those of a followed exchange. An item
        // that reaches the player from no container came from the world when it has a reference; one
        // without a reference was created or added by a script, and is only logged.
        listen<RE::TESContainerChangedEvent>([](const RE::TESContainerChangedEvent& argEvent) {
            ItemEvents::get().onContainerChanged(argEvent);
            // Check after the transfer completes so the game has updated its theft counter.
            if (argEvent.newContainer == PLAYER_FORM_ID && argEvent.itemCount > 0) {
                GameTask::add(SKSE::GetTaskInterface(), [epoch = LoadEpoch::ready()] {
                    if (LoadEpoch::isReady(epoch)) {
                        CrimeEvents::get().checkStolenItems();
                    }
                });
            }
            // Any move of an object NPC's base ends its reply; the binding itself stays.
            ObjectNpcs::onObjectChanged(0, argEvent.baseObj);
            // The player dropped a world reference: the nearby-items scan offers it first while it lies in range.
            if (argEvent.oldContainer == PLAYER_FORM_ID && argEvent.newContainer == 0 && argEvent.reference) {
                NearbyLooseItems::noteDropped(argEvent.reference.native_handle());
            }
            // A carried object NPC lives on the reference its dropped item becomes; a scripted drop may name none.
            if (argEvent.oldContainer == PLAYER_FORM_ID && argEvent.newContainer == 0) {
                ObjectNpcs::onDropped(argEvent.reference ? argEvent.reference.native_handle() : 0, argEvent.baseObj);
            }
            if (argEvent.oldContainer == PLAYER_FORM_ID && argEvent.newContainer == 0 && argEvent.baseObj == BglLetterNotes::NOTE_BOOK) {
                // Letters already on the ground near the player are fixed too, so they are looked for.
                BglLetterNotes::showDropped(argEvent.reference ? "drop_with_reference" : "drop_without_reference");
            }
            if (argEvent.oldContainer != 0 || argEvent.newContainer == 0 || argEvent.itemCount <= 0) {
                return;
            }
            if (!argEvent.reference) {
                if (argEvent.newContainer == PLAYER_FORM_ID) {
                    spdlog::info("item_added_without_reference base={:08X} count={}", argEvent.baseObj, argEvent.itemCount);
                }
                return;
            }
            // The ready epoch is taken here and checked again in the task, so a pickup queued before a
            // load is never measured against the next load's threshold nor sent into its session.
            const auto originEpoch = LoadEpoch::ready();
            if (originEpoch == 0) {
                return;
            }
            const auto* tasks = SKSE::GetTaskInterface();
            if (!tasks) {
                spdlog::warn("item_pickup_dropped reason=no_task_interface base={:08X}", argEvent.baseObj);
                return;
            }
            if (argEvent.newContainer != PLAYER_FORM_ID &&
                !ActionEvents::claimPickup(argEvent.newContainer, argEvent.baseObj, argEvent.reference.native_handle(), originEpoch)) {
                return;
            }
            GameTask::add(tasks, [receiver = argEvent.newContainer, itemId = argEvent.baseObj, count = argEvent.itemCount, originEpoch]() {
                if (!LoadEpoch::isReady(originEpoch)) {
                    return;
                }
                if (receiver == PLAYER_FORM_ID) {
                    ActionEvents::onItemPickedUp(itemId, count, ActionEvents::pickupMinimum());
                } else {
                    ActionEvents::onWorldPickup(receiver, itemId, count, originEpoch);
                }
            });
        });
        // Equip receipts; ItemEvents keeps only the player's and an exchange partner's inside a window.
        listen<RE::TESEquipEvent>([](const RE::TESEquipEvent& argEvent) {
            ItemEvents::get().onEquip(argEvent);
            // Equip gear only settles its own watched base, and only on the main thread.
            auto* actor = argEvent.actor ? argEvent.actor->As<RE::Actor>() : nullptr;
            if (!actor || argEvent.baseObject == 0) {
                return;
            }
            const auto baseId = argEvent.baseObject;
            // The player eating, drinking a potion or applying a poison.
            if (argEvent.equipped && actor->IsPlayerRef()) {
                runOnGameThread([baseId]() { DetailEvents::onPlayerEquipped(baseId); });
            }
            // Actor::GetHandle is the handle the offer stored. The refr handle is a different type.
            const auto actorId = actor->GetFormID();
            const auto handle = actor->GetHandle().native_handle();
            runOnGameThread([actorId, handle, baseId, equipped = argEvent.equipped]() {
                EquipGear::get().onEquipEvent(actorId, handle, baseId, equipped);
                EquipGear::remover().onEquipEvent(actorId, handle, baseId, equipped);
            });
        });

        spdlog::info("script_events_registered count=24");

        // Engine event sources for the player's smaller deeds. Only plain values leave the callback, so a queued
        // call never reads an event the game has already freed.
        listenToSource<RE::LocationDiscovery::Event>(RE::LocationDiscovery::GetEventSource(), "location_discovery",
            [](const RE::LocationDiscovery::Event& argEvent) {
                const auto* name = argEvent.mapMarkerData ? argEvent.mapMarkerData->locationName.GetFullName() : nullptr;
                runOnGameThread([place = Text::from(name)]() { DetailEvents::onLocationDiscovered(place); });
            });
        listenToSource<RE::SpellsLearned::Event>(RE::SpellsLearned::GetEventSource(), "spells_learned",
            [](const RE::SpellsLearned::Event&) { runOnGameThread([]() { DetailEvents::onPlayerSpellsChanged(); }); });
        listenToSource<RE::SoulsTrapped::Event>(RE::SoulsTrapped::GetEventSource(), "souls_trapped", [](const RE::SoulsTrapped::Event& argEvent) {
            if (!argEvent.trapper || !argEvent.target || !argEvent.trapper->IsPlayerRef()) {
                return;
            }
            runOnGameThread([victimId = argEvent.target->GetFormID()]() {
                DetailEvents::onSoulTrapped(RE::TESForm::LookupByID<RE::Actor>(victimId));
            });
        });
        listenToSource<RE::ItemCrafted::Event>(RE::ItemCrafted::GetEventSource(), "item_crafted", [](const RE::ItemCrafted::Event& argEvent) {
            if (argEvent.item) {
                runOnGameThread([itemId = argEvent.item->GetFormID()]() { DetailEvents::onItemCrafted(RE::TESForm::LookupByID(itemId)); });
            }
        });
        listenToSource<RE::SkillIncrease::Event>(RE::SkillIncrease::GetEventSource(), "skill_increase", [](const RE::SkillIncrease::Event& argEvent) {
            runOnGameThread([skill = argEvent.actorValue]() { DetailEvents::onSkillIncreased(skill); });
        });
        listenToSource<RE::TESHarvestedEvent::ItemHarvested>(RE::TESHarvestedEvent::GetEventSource(), "item_harvested",
            [](const RE::TESHarvestedEvent::ItemHarvested& argEvent) {
                if (!argEvent.produceItem || !argEvent.harvester || !argEvent.harvester->IsPlayerRef()) {
                    return;
                }
                runOnGameThread([produceId = argEvent.produceItem->GetFormID()]() {
                    DetailEvents::onHarvested(RE::TESForm::LookupByID<RE::TESBoundObject>(produceId));
                });
            });

        // A quest objective changed state. This is the engine's own objective source, not a script event; it is
        // subscribed only on the runtime whose journal QuestObjectiveComments reads, and each callback first
        // checks its own thread before it follows the objective.
        if (!QuestObjectiveComments::supported()) {
            spdlog::info("quest_objective_events_disabled reason=unsupported_runtime");
        } else if (auto* objectives = RE::ObjectiveState::GetEventSource()) {
            objectives->AddEventSink(new CallbackEventSink<RE::ObjectiveState::Event>(
                [](const RE::ObjectiveState::Event& argEvent) {
                    QuestMemory::onObjectiveChanged(argEvent);
                    QuestObjectiveComments::onObjectiveChanged(argEvent);
                }));
            spdlog::info("quest_objective_events_registered");
        } else {
            spdlog::warn("quest_objective_events_disabled reason=no_event_source");
        }
    }
}
