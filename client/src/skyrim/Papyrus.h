// Native functions that chim.dll offers to Papyrus, declared in papyrus/Source/CHIM_Functions.psc.
// CHIM's own scripts and other mods call them as global functions, for example
// CHIM_Functions.getChimServerVersion(). This file is the one place where they are registered.

#pragma once

#include <nlohmann/json.hpp>

#include <cstdint>
#include <functional>
#include <string>
#include <vector>

namespace chim {
    struct PluginTurnOptions;

    // Registers the CHIM_Functions native functions with the Papyrus virtual machine and holds
    // their implementations. New functions are added here and to CHIM_Functions.psc together.
    class Papyrus {
    public:
        // Papyrus script that declares the native functions. Must match its Scriptname line.
        static constexpr auto SCRIPT_NAME = "CHIM_Functions";
        // Returned by getConfigNumber for a setting name that is not on its allowlist.
        static constexpr float UNKNOWN_SETTING_NUMBER = -1.0f;

        // Asks SKSE to call registerFunctions when the virtual machine is ready. Must be called from
        // the plugin entry point. Returns false, and logs why, when SKSE has no Papyrus interface;
        // the plugin still works, but scripts calling CHIM_Functions then fail.
        static bool install();

        // Read the saved context corner, falling back to the startup value before the first edit.
        static float contextCorner() { return getConfigNumber(nullptr, "Chat.ContextCorner"); }
        // The HUD reads its corner on the next refresh after a settings change.
        static float infoHudCorner() { return getConfigNumber(nullptr, "Menu.InfoHudCorner"); }
        // The player's Menu Scale in percent; a change in the MCM or CHIM Settings applies at once.
        static float uiScale() { return getConfigNumber(nullptr, "Menu.UiScale"); }

        // Papyrus script with CHIM's global helper functions, papyrus/Source/CHIM_Helpers.psc.
        static constexpr auto HELPERS_SCRIPT = "CHIM_Helpers";

        // Game thread only. Queues CHIM_Helpers.FakeDialogueWith(npc, listener, 0, 0) as an NPC line
        // starts: it sends the CHIM_SpeechStarted mod event. The head is not moved there (0): HeadTracking
        // turns it once per exchange. The talking animation is not used yet (0). Does nothing without
        // the VM or actors.
        static void fakeDialogueWith(RE::Actor* argNpc, RE::Actor* argListener);

        // Game thread only. Queues CHIM_Helpers.EndDialogue(npc) as an NPC line ends: it sends the
        // CHIM_SpeechStopped mod event.
        static void endDialogue(RE::Actor* argNpc);

        // Game thread only. Queues CHIM_Helpers.ClearLookAt(npc): ends head tracking that HeadTracking set.
        // Returns false if the request could not be queued. The player is left alone.
        static bool clearLookAt(RE::Actor* argNpc);

        // Game thread only. Queues CHIM_Helpers.LookAtTracked(npc, target, token): the helper turns npc toward
        // target only while HeadTracking still holds argToken for it, so a call that runs late after a release
        // does nothing. The player is never turned.
        static void lookAtTracked(RE::Actor* argNpc, RE::Actor* argTarget, std::int32_t argToken);

        // Game thread only. Queues CHIM_Helpers.InspectTarget(npc, target, actionId, helperToken): the NPC
        // walks to the target, kneels by a dead one, and calls sendActionObservation and requestActionDialogue.
        // argHelperToken is the token for this call; the helper echoes it if it stops before looking.
        // Returns false when the call could not be queued.
        static bool inspectTarget(RE::Actor* argNpc, RE::Actor* argTarget, const std::string& argActionId, const std::string& argHelperToken);

        // Game thread only. Queues CHIM_Helpers.ComeCloser(npc, player, token). The helper walks npc toward
        // the player when they are far, and reports the measured result. Returns false when it could not
        // be queued.
        static bool comeCloser(RE::Actor* argNpc, RE::Actor* argPlayer, const std::string& argToken);

        // Game thread only. Queues CHIM_Helpers.HoldForConversation(npc, player, token). The helper stops npc
        // where it stands, facing the player, under the approach slot argToken. Returns false when it could
        // not be queued.
        static bool holdForConversation(RE::Actor* argNpc, RE::Actor* argPlayer, const std::string& argToken);

        // Game thread only. Queues CHIM_Helpers.<argFunction>(npc, target, token) for a confirmed combat action:
        // CombatAttack, CombatBrawl or CombatSurrender. Each helper calls notifyCombatAction once with what it
        // observed, and brawl and surrender restore what they changed. Returns false when it could not be queued.
        static bool combatAction(const char* argFunction, RE::Actor* argNpc, RE::Actor* argTarget, const std::string& argToken);

        // Game thread only. Queues CHIM_Helpers.VampireFeed(npc, victim, idle, token): walks npc to the victim, plays the paired
        // feeding idle and heals npc. The helper calls notifyVampireFeed once. Returns false when it could not be queued.
        static bool vampireFeed(RE::Actor* argNpc, RE::Actor* argVictim, RE::TESIdleForm* argIdle, const std::string& argToken);

        // Game thread only. Queues CHIM_Helpers.GiveGoldApproach(npc, recipient, token). The helper walks
        // npc toward the recipient when they are farther than 512, and reports the measured result.
        // Give gold and give item both use this helper. Returns false when it could not be queued.
        // Queuing the helper does not move gold or an item.
        static bool giveGoldApproach(RE::Actor* argNpc, RE::Actor* argRecipient, const std::string& argToken);

        // Game thread only. Queues CHIM_Helpers.TakeHeldItemFromPlayer(npc, player, token). The helper walks
        // npc toward the player when farther than 200, plays IdleTake and calls notifyTakeHeldItem. Queuing it
        // does not move the item. Returns false when it could not be queued.
        static bool takeHeldItemFromPlayer(RE::Actor* argNpc, RE::Actor* argPlayer, const std::string& argToken);

        // Game thread only. Queues CHIM_Helpers.PickUpLooseItem(npc, item, token). The helper walks npc to the
        // loose item with PathToReference when farther than 128 (a seated npc leaves its furniture first), plays
        // IdleTake and calls notifyPickUpItem. Queuing it does not move the item. Returns false when it could not be queued.
        static bool pickUpLooseItem(RE::Actor* argNpc, RE::TESObjectREFR* argItem, const std::string& argToken);

        // Game thread only. Queues CHIM_Helpers.LetterCourierTrip(player, base, name, distance, token): a copy
        // of base appears argDistance units behind the player, named argName, walks up, calls
        // letterCourierArrived or letterCourierFailed, then walks off and fades away. Returns false when
        // the helper could not be queued; queuing it does not mean the courier appeared.
        static bool letterCourierTrip(RE::Actor* argPlayer, RE::TESNPC* argBase, const std::string& argName, float argDistance, const std::string& argToken);

        // Game thread only. Queues CHIM_Helpers.LetterNoteToCourier(note, title, token): a copy of argNote named
        // argTitle is given to the vanilla courier (WICourierScript.addRefToContainer), and the helper calls
        // letterNoteHandedOff or letterNoteFailed. Returns false when the helper could not be queued.
        static bool letterNoteToCourier(RE::TESObjectBOOK* argNote, const std::string& argTitle, const std::string& argToken);

        // Game thread only. Queues CHIM_Helpers.QuestAssetGive(base, count, name): the player receives argCount
        // of argBase, or one copy renamed argName when argName is not empty. Returns false when the helper
        // could not be queued.
        static bool questAssetGive(RE::TESBoundObject* argBase, std::int32_t argCount, const std::string& argName);

        // Game thread only. Queues CHIM_Helpers.QuestAssetDelete(ref), which flags argReference for deletion
        // (it goes once it is not seen). Returns false when the helper could not be queued.
        static bool questAssetDelete(RE::TESObjectREFR* argReference);

        // Game thread only. Queues CHIM_Helpers.PlanApproach(npc, target, token): an NPC plan step walks argNpc toward
        // argTarget on the approach offset argToken was granted. argReturned runs as a game task once the helper returned
        // (in the same load). Returns false when the helper could not be queued.
        static bool planApproach(RE::Actor* argNpc, RE::Actor* argTarget, const std::string& argToken, std::function<void()> argReturned);

        // Game thread only. Queues CHIM_Helpers.PlanWalkTo(npc, target, token): an NPC script's approach walks argNpc to
        // argTarget, a world object, with PathToReference. argReturned runs as a game task once the helper returned (in
        // the same load). Returns false when the helper could not be queued.
        static bool planWalkTo(RE::Actor* argNpc, RE::TESObjectREFR* argTarget, const std::string& argToken, std::function<void()> argReturned);

        // Game thread only. Queues CHIM_Helpers.PlanNoteGive(recipient, note, title): argRecipient receives one copy of
        // argNote named argTitle. Returns false when the helper could not be queued.
        static bool planNoteGive(RE::Actor* argRecipient, RE::TESObjectBOOK* argNote, const std::string& argTitle);

        // Game thread only. Queues CHIM_Helpers.ReleaseOwnedApproach(npc, token), which clears the offset
        // only when argToken still owns it.
        static void releaseOwnedApproach(RE::Actor* argNpc, const std::string& argToken);

        // Game thread only. Queues CHIM_Helpers.EquipOwnedItem(npc, item, token). The helper calls
        // beginEquipGear and, only when that returns true, Actor.EquipItem(item, true, true) next.
        // Returns false when the helper could not be queued.
        static bool equipOwnedItem(RE::Actor* argNpc, RE::TESForm* argItem, const std::string& argToken, bool argRemoving);

        // Game thread only. Queues CHIM_Helpers.CastOwnedSpell(caster, spell, target, token). The helper
        // calls beginCastSpell and, only when that returns true, Spell.Cast(caster, target) next.
        // target is the captured actor, or the caster for self and for a location anchored at the caster.
        // Returns false when the helper could not be queued. Queuing it does not mean the cast was witnessed.
        static bool castOwnedSpell(RE::Actor* argCaster, RE::SpellItem* argSpell, RE::Actor* argTarget, const std::string& argToken);

        // Game thread only. Queues CHIM_Helpers.OpenInventoryMenu(npc, kind, token). The helper calls
        // beginOpenInventory and, only when that returns true, ShowGiftMenu, OpenInventory(true) or
        // ShowBarterMenu for kind 2, 1 or 0. Returns false when the helper could not be queued.
        static bool openInventoryMenu(RE::Actor* argNpc, std::int32_t argKind, const std::string& argToken);

        // Game thread only. Queues CHIM_Helpers.ShowTrainingMenu(npc, token). The helper calls
        // beginTraining and, only when that returns true, Game.ShowTrainingMenu(npc).
        // Returns false when the helper could not be queued.
        static bool showTrainingMenu(RE::Actor* argNpc, const std::string& argToken);

        // Game thread only. Queues CHIM_Helpers.ResistOwnedArrest(guard, player, faction, token).
        // The helper calls beginResistArrest and, only when that returns true, SetPlayerEnemy(true)
        // and StartCombat as the next calls. Returns false when the helper could not be queued.
        static bool resistOwnedArrest(RE::Actor* argGuard, RE::Actor* argPlayer, RE::TESFaction* argFaction, const std::string& argToken);

        // Game thread only. Queues a bounded journal sample for the ready load.
        static void captureSkyrimStats();

    private:
        // The C++ interface for other SKSE plugins calls the integration natives below with the same rules.
        friend class ChimCppApi;
        // The Settings window's CHIM MCM tab reads and writes the MCM's settings through the same natives,
        // so both menus share the allowlists, the checks and when a change applies.
        friend class ConfigManagerView;
        // The title screen uses the same validated connection settings as the in-game editor.
        friend class MasterMenuView;
        // CHIM_API.CallRoute and Ask read their JSON with parsePapyrusJson, as SendContextEvent does.
        friend class PluginApi;

        // Accepts one callback from the most recent capture, only while its load is ready.
        static void reportSkyrimStats(RE::StaticFunctionTag*, std::string argRequestId, std::vector<std::int32_t> argValues);

        // SKSE callback: binds every native function to SCRIPT_NAME. Runs once on the main thread
        // while the game starts. Returns false when the virtual machine is missing.
        static bool registerFunctions(RE::BSScript::IVirtualMachine* argVm);

        // CHIM_Functions.getChimServerVersion(). Returns the version the server of the current
        // connection reported (ServerHandshake::serverVersion), or "unknown"
        // (ServerHandshake::UNKNOWN_VERSION).
        static std::string getChimServerVersion(RE::StaticFunctionTag*);

        // CHIM_Functions.sendActionObservation(npc, target, actionId): reads what npc sees of target for the
        // started dialogue action actionId (DialogueActions::sendObservation). False when no such action runs.
        static bool sendActionObservation(RE::StaticFunctionTag*, RE::Actor* argNpc, RE::Actor* argTarget, std::string argActionId);

        // CHIM_Functions.requestActionDialogue(npc, actionId): asks the server for npc's comment on what it
        // saw (DialogueActions::requestDialogue) and ends the action. False when nothing was sent.
        static bool requestActionDialogue(RE::StaticFunctionTag*, RE::Actor* argNpc, std::string argActionId);

        // Finishes a bound Inspect and dispatches the read if the native runs on the VM thread.
        static void completeInspect(RE::StaticFunctionTag*, RE::Actor* argNpc, RE::Actor* argTarget,
            std::string argActionId, std::string argHelperToken);

        // CHIM_Functions.notifyInspectFailed(npc, actionId, helperToken, reason): the inspect helper stopped
        // before it looked. The reason is one of actors_unavailable, out_of_reach, interrupted or not_game_thread. The pending
        // inspect is removed only when helperToken is the one chim.dll passed for this call.
        static bool notifyInspectFailed(RE::StaticFunctionTag*, RE::Actor* argNpc, std::string argActionId, std::string argHelperToken,
            std::string argReason);

        // CHIM_Functions.beginApproachIssue: last check before the helper calls KeepOffsetFromActor.
        static bool beginApproachIssue(RE::StaticFunctionTag*, RE::Actor* actor, RE::Actor* target, std::string token, std::string actionId);

        // CHIM_Functions.noteApproachIssued: the helper has just called KeepOffsetFromActor for argToken.
        static bool noteApproachIssued(RE::StaticFunctionTag*, RE::Actor* argActor, std::string argToken);

        // CHIM_Functions.approachOwned: true while argToken still holds argActor on this load and chain.
        static bool approachOwned(RE::StaticFunctionTag*, RE::Actor* argActor, std::string argToken);

        // CHIM_Functions.beginApproachClear: true once when the helper may ClearKeepOffsetFromActor.
        static bool beginApproachClear(RE::StaticFunctionTag*, RE::Actor* argActor, std::string argToken);

        // CHIM_Functions.finishApproachClear: drops the slot after that clear.
        static void finishApproachClear(RE::StaticFunctionTag*, RE::Actor* argActor, std::string argToken);

        // CHIM_Functions.notifyComeCloser: the come-closer helper finished. Arrival is measured in C++.
        static void notifyComeCloser(RE::StaticFunctionTag*, RE::Actor* argNpc, std::string argToken, std::string argReason);

        // CHIM_Functions.notifyCombatAction: a combat helper reports what it observed.
        static void notifyCombatAction(RE::StaticFunctionTag*, RE::Actor* argNpc, std::string argToken, std::string argReason);

        // CHIM_Functions.notifyVampireFeed: the feeding helper reports what it observed.
        static void notifyVampireFeed(RE::StaticFunctionTag*, RE::Actor* argNpc, std::string argToken, std::string argReason);

        // Lets a suspended Come Closer helper stop when the line or connection changed.
        static bool comeCloserCurrent(RE::StaticFunctionTag*, RE::Actor* actor, std::string token);

        // CHIM_Functions.notifyGiveGold: the shared approach helper finished. Arrival is measured in C++.
        static void notifyGiveGold(RE::StaticFunctionTag*, RE::Actor* argNpc, std::string argToken, std::string argReason);

        // Lets a suspended give-gold or give-item helper stop when the line or connection changed.
        static bool giveGoldCurrent(RE::StaticFunctionTag*, RE::Actor* actor, std::string token);

        // CHIM_Functions.notifyTakeHeldItem: the take helper finished. TakeHeldItem measures before the item moves.
        static void notifyTakeHeldItem(RE::StaticFunctionTag*, RE::Actor* argNpc, std::string argToken, std::string argReason);

        // Lets a suspended take helper stop when the line or connection changed.
        static bool takeHeldItemCurrent(RE::StaticFunctionTag*, RE::Actor* actor, std::string token);

        // CHIM_Functions.notifyPickUpItem: the pick-up helper finished. PickUpItem measures before the item moves.
        static void notifyPickUpItem(RE::StaticFunctionTag*, RE::Actor* argNpc, std::string argToken, std::string argReason);

        // Lets a suspended pick-up helper stop when the line or connection changed.
        static bool pickUpItemCurrent(RE::StaticFunctionTag*, RE::Actor* actor, std::string token);

        // CHIM_Functions.letterCourierCurrent: the letter courier's helper may keep walking for this token.
        static bool letterCourierCurrent(RE::StaticFunctionTag*, std::string argToken);

        // CHIM_Functions.letterCourierArrived: the courier reached the player; the fee is taken on the game thread.
        static void letterCourierArrived(RE::StaticFunctionTag*, RE::Actor* argCourier, std::string argToken);

        // CHIM_Functions.letterCourierFailed: the courier could not appear or could not reach the player.
        static void letterCourierFailed(RE::StaticFunctionTag*, std::string argToken, std::string argReason);

        // CHIM_Functions.letterNoteHandedOff: the vanilla courier took the letter note of argToken.
        static void letterNoteHandedOff(RE::StaticFunctionTag*, std::string argToken);

        // CHIM_Functions.letterNoteFailed: the letter note of argToken could not be placed or handed over.
        static void letterNoteFailed(RE::StaticFunctionTag*, std::string argToken, std::string argReason);

        // Checks the pending Inspect action before the helper resumes its walk.
        static bool inspectApproachCurrent(RE::StaticFunctionTag*, RE::Actor* actor, std::string actionId, std::string token);

        // CHIM_Functions.beginEquipGear: last check before the helper calls EquipItem. True once per token.
        static bool beginEquipGear(RE::StaticFunctionTag*, RE::Actor* argNpc, RE::TESForm* argItem, std::string argToken);
        static bool beginRemoveGear(RE::StaticFunctionTag*, RE::Actor* argNpc, RE::TESForm* argItem, std::string argToken);

        // CHIM_Functions.beginOpenInventory: last check before the helper opens the donor menu.
        // True once per token. A false result must not open a menu.
        static bool beginOpenInventory(RE::StaticFunctionTag*, RE::Actor* argNpc, std::int32_t argKind, std::string argToken);

        // CHIM_Functions.beginTraining: last check before the helper calls Game.ShowTrainingMenu.
        // True once per token. A false result must not open the training menu.
        static bool beginTraining(RE::StaticFunctionTag*, RE::Actor* argNpc, std::string argToken);

        // CHIM_Functions.beginResistArrest: last check before SetPlayerEnemy and StartCombat.
        // True once per token. A false result must not change hostility or start combat.
        static bool beginResistArrest(RE::StaticFunctionTag*, RE::Actor* argGuard, RE::Actor* argPlayer, RE::TESFaction* argFaction,
            std::string argToken);

        // CHIM_Functions.noteResistArrest: SetPlayerEnemy and StartCombat have returned.
        // Reads faction hostility and whether this guard is fighting the player. An unqualified call queues one hop.
        static void noteResistArrest(RE::StaticFunctionTag*, RE::Actor* argGuard, RE::Actor* argPlayer, RE::TESFaction* argFaction,
            std::string argToken);

        // CHIM_Functions.noteEquipGear: EquipItem has returned. The worn read that can report this call.
        // An unqualified call queues one hop and does not call EquipItem again.
        static void noteEquipGear(RE::StaticFunctionTag*, RE::Actor* argNpc, RE::TESForm* argItem, std::string argToken);
        static void noteRemoveGear(RE::StaticFunctionTag*, RE::Actor* argNpc, RE::TESForm* argItem, std::string argToken);

        // CHIM_Functions.beginCastSpell: last check before the helper calls Spell.Cast. True once per token.
        // A false result must not cast. The spell and both actors are the forms chim.dll passed.
        static bool beginCastSpell(RE::StaticFunctionTag*, RE::Actor* argCaster, RE::SpellItem* argSpell, RE::Actor* argTarget,
            std::string argToken);

        // CHIM_Functions.noteCastSpell: Spell.Cast has returned. This is the first moment that return can be witnessed.
        // An unqualified call queues one hop. The return itself is not the witnessed cast.
        static void noteCastSpell(RE::StaticFunctionTag*, RE::Actor* argCaster, RE::SpellItem* argSpell, RE::Actor* argTarget,
            std::string argToken);

        // CHIM_Functions.getConfigNumber(setting): the value chim.dll uses for one allowlisted numeric
        // chim.ini setting, named "Section.Key" (for example "Chat.ToggleKey"). Logs and returns
        // UNKNOWN_SETTING_NUMBER for any other name. Reads only Config, so it never touches game state.
        static float getConfigNumber(RE::StaticFunctionTag*, std::string argSetting);

        // CHIM_Functions.getConfigFlag(setting): the same for an allowlisted on/off setting; false for
        // an unknown name, which is logged.
        static bool getConfigFlag(RE::StaticFunctionTag*, std::string argSetting);

        // CHIM_Functions.getConfigText(setting): the same for an allowlisted text setting, such as the
        // effective server addresses; empty for an unknown name, which is logged.
        static std::string getConfigText(RE::StaticFunctionTag*, std::string argSetting);

        // CHIM_Functions.setConfigKey(setting, keyCode): gives one CHIM key, named "Section.Key" as in
        // chim.ini (for example "Chat.ToggleKey"), the DirectInput code keyCode from now on; 0 or -1
        // unbinds it. Another CHIM key with that code is unbound. Both are written back to chim.ini.
        // Returns 1 when applied and saved, 0 when applied but chim.ini could not be written, -1 when
        // refused (not a CHIM key, or a code above 255).
        static std::int32_t setConfigKey(RE::StaticFunctionTag*, std::string argSetting, std::int32_t argKeyCode);

        // CHIM_Functions.getConfigKeyDefault(setting): the built-in default code of a CHIM key; -1 for
        // any other name.
        static std::int32_t getConfigKeyDefault(RE::StaticFunctionTag*, std::string argSetting);

        // CHIM_Functions.setConfigFlag(setting, value): writes one allowlisted on/off setting to chim.ini.
        // It applies the next time the game starts; getConfigFlag reports the saved value until then.
        // False when the name is not allowlisted or the file could not be written.
        static bool setConfigFlag(RE::StaticFunctionTag*, std::string argSetting, bool argValue);

        // CHIM_Functions.getConfigFlagDefault(setting): the built-in value of an allowlisted on/off setting.
        static bool getConfigFlagDefault(RE::StaticFunctionTag*, std::string argSetting);

        // CHIM_Functions.setConfigNumber(setting, value): writes one editable number (Config::numberSetting)
        // to chim.ini, rounded to its step. It applies the next time the game starts; getConfigNumber
        // reports the saved value until then. Returns 1 when saved, 0 when chim.ini could not be written,
        // -1 when refused (not editable, not finite, outside the range or off the step).
        static std::int32_t setConfigNumber(RE::StaticFunctionTag*, std::string argSetting, float argValue);

        // CHIM_Functions.getConfigNumberDefault(setting): the built-in value of an editable number;
        // UNKNOWN_SETTING_NUMBER for any other name.
        static float getConfigNumberDefault(RE::StaticFunctionTag*, std::string argSetting);

        // Save a validated connection address. Negative results indicate invalid addresses.
        static std::int32_t setConfigText(RE::StaticFunctionTag*, std::string argSetting, std::string argValue);

        // CHIM_Functions.getConfigTextDefault(setting): the built-in value of an editable text setting.
        static std::string getConfigTextDefault(RE::StaticFunctionTag*, std::string argSetting);

        // CHIM_Functions.getChimVersion(): the plain version ("4.0.0") of the running chim.dll. Scripts read an
        // empty result as chim.dll not being loaded, because a missing native function returns "".
        static std::string getChimVersion(RE::StaticFunctionTag*);

        // CHIM_Functions.isServerConnected(): true while the server socket is open and its welcome
        // message arrived (ServerSocket::clientId is set). Safe from any thread.
        static bool isServerConnected(RE::StaticFunctionTag*);

        // CHIM_Functions.isDependencyLoaded(name): true when the allowlisted optional mod ("PrismaUI",
        // "BetterFacialAnimations" or "DCMF") has its DLL loaded in the game. Unknown names are logged.
        static bool isDependencyLoaded(RE::StaticFunctionTag*, std::string argDependency);

        // CHIM_Functions.startInitialize(): the MCM's Initialize CHIM. Starts InitializeChim unless it runs and
        // returns its current line. Game thread.
        static std::string startInitialize(RE::StaticFunctionTag*);

        // Starts the Utilities voice export from the MCM on the game thread.
        static std::string startVoiceExport(RE::StaticFunctionTag*);

        // CHIM_Functions.startFactionExport(): the MCM's Send All Factions. Starts the faction export
        // (FactionExport) unless one runs; a running automatic one becomes the player's. Game thread.
        // Returns the number of factions it sends, 0 when none are loaded (the export ended at once).
        static std::int32_t startFactionExport(RE::StaticFunctionTag*);

        // CHIM_Functions.getFactionExportProgress(): [running, total, sent, stored, refused, succeeded] of the
        // current or last faction export, flags as 0 or 1. Game thread.
        static std::vector<std::int32_t> getFactionExportProgress(RE::StaticFunctionTag*);

        // CHIM_Functions.getFactionExportMessage(): the progress line, or the final summary once it ended. Game thread.
        static std::string getFactionExportMessage(RE::StaticFunctionTag*);

        // Most actors and longest payload CHIM_API.SendContextEvent accepts.
        static constexpr std::size_t MAX_EVENT_ACTORS = 16;
        static constexpr std::size_t MAX_EVENT_PAYLOAD_BYTES = 16 * 1024;

        // CHIM_API.SendContextEvent(eventType, actors, roles, payloadJson): lets another mod report what
        // happens in the game as a context event of a server plugin. eventType must be
        // plugin.<plugin id>.<name>; actors[i] takes roles[i]; payloadJson is a JSON object with the
        // fields the plugin declares (payload.text at least). NPCs near the player are added as
        // witnesses (ContextEvents::sendExternal). True when the event was queued; false, and logged, when
        // an argument is invalid or no game is ready. The server may still refuse it (its log: plugin_event_refused).
        static bool sendContextEvent(RE::StaticFunctionTag*, std::string argEventType, std::vector<RE::Actor*> argActors,
            std::vector<std::string> argRoles, std::string argPayloadJson);

        // Longest details CHIM_API.RequestTurn accepts; the server takes at most 2 KiB.
        static constexpr std::size_t MAX_TURN_DETAILS_BYTES = 2048;

        // CHIM_API.RequestTurn(speaker, eventType, detailsJson, inCombat): asks speaker to take one turn for a server
        // plugin's event (dialogue.plugin_turn_request). eventType is plugin.<plugin id>.<name>; detailsJson is a small
        // JSON object ("" for none) the owner plugin reads in plugin.turn.requested. inCombat lets the turn be asked for
        // and played while the player or the speaker fights. The turn follows the automatic comment rules
        // (DialogueRequests::requestPluginTurn) on the game thread. True when the attempt was queued for the game
        // thread; every true return ends with one CHIM_PluginTurnResult. False, and logged, when an argument is
        // invalid or no game is ready.
        static bool requestTurn(RE::StaticFunctionTag*, RE::Actor* argSpeaker, std::string argEventType, std::string argDetailsJson, bool argInCombat);

        // The checks and game task of every requested plugin turn (Papyrus and C++). argOptions goes with the turn; true
        // means a result will be reported.
        static bool queuePluginTurn(std::string argEventType, RE::Actor* argSpeaker, std::string argDetailsJson, PluginTurnOptions argOptions);

        // JSON text written in Papyrus, parsed as SendContextEvent parses its payload: literals and object keys lowered,
        // string values kept. Discarded when it is not JSON.
        static nlohmann::json parsePapyrusJson(const std::string& argJson);

        // CHIM_API.SetMouthBusy(npc, busy): another mod says npc's mouth is in use
        // (or free again), so its AI lines wait for it (MouthBusy), and the server is told (NpcOverrides::reportActor),
        // so it does not pick the NPC to answer. Marks end with the load. Safe from any thread.
        static void setMouthBusy(RE::StaticFunctionTag*, RE::Actor* argNpc, bool argBusy);

        // CHIM_API.IsMouthBusy(npc): true while npc is marked mouth-busy in this load. Safe from any thread.
        static bool isMouthBusy(RE::StaticFunctionTag*, RE::Actor* argNpc);

        // CHIM_API.SetAnimationBusy(npc, busy): CHIM sends npc no animation while it is busy. Safe from any thread.
        static void setAnimationBusy(RE::StaticFunctionTag*, RE::Actor* argNpc, bool argBusy);

        // CHIM_API.IsAnimationBusy(npc): true while npc is marked animation-busy in this load. Safe from any thread.
        static bool isAnimationBusy(RE::StaticFunctionTag*, RE::Actor* argNpc);

        // CHIM_API.SetLocked(npc, locked): npc does not talk while locked, and the server is told
        // (NpcOverrides::reportLock). Refuses the player. Safe from any thread.
        static void setLocked(RE::StaticFunctionTag*, RE::Actor* argNpc, bool argLocked);

        // CHIM_API.IsLocked(npc): true while npc is locked from talking in this load. Safe from any thread.
        static bool isLocked(RE::StaticFunctionTag*, RE::Actor* argNpc);

        // CHIM_Functions.headTrackingCurrent(npc, token): true while token is the look-at chim.dll wants on
        // npc now (HeadTracking). Called by CHIM_Helpers.LookAtTracked before it turns the head. Safe from any thread.
        static bool headTrackingCurrent(RE::StaticFunctionTag*, RE::Actor* argNpc, std::int32_t argToken);
    };
}
