Scriptname ShrineBlessingsChim extends ReferenceAlias
{Game half of the Shrine Blessings sample. Attach to the player alias of the quest ShrineBlessingsQuest
(start game enabled). Tells CHIM about prayers, asks a nearby NPC for a line and runs the GrantBlessing action.}

; Blessing magic effects of the vanilla shrines, in the same order as DeityNames.
FormList Property BlessingEffects Auto
; The god of each entry of BlessingEffects, for example "Talos".
String[] Property DeityNames Auto
; Blessing spells this mod casts for GrantBlessing, in the same order as DeityNames.
FormList Property BlessingSpells Auto

; Called by chim.dll after every game load and new game while the plugin is enabled (plugin.json "load_script").
; Mod event registrations do not survive a load, so this is the one place that registers them.
Function OnChimGameLoaded() Global
    ShrineBlessingsChim handler = (Game.GetFormFromFile(0x00000D62, "ShrineBlessings.esp") as Quest).GetAliasById(0) as ShrineBlessingsChim
    handler.RegisterForModEvent("CHIM_PluginsReady", "OnChimPluginsReady")
    ; CHIM sends it after a save changed this plugin's settings, on Server Plugins or in the in-game Plugins window.
    handler.RegisterForModEvent("CHIM_Plugin_shrine_blessings_SettingsChanged", "OnChimSettingsChanged")
EndFunction

; After each later sync, logs when the server half stopped running, so a broken install is easy to spot.
Event OnChimPluginsReady(String eventName, String strArg, Float numArg, Form sender)
    If !CHIM_API.IsPluginEnabled("shrine-blessings", "1.0.0")
        Debug.Trace("[ShrineBlessings] server plugin not enabled, status " + CHIM_API.GetPluginStatus("shrine-blessings"))
    EndIf
EndEvent

; strArg = the changed setting names, comma-joined; numArg = how many changed. The new values are already readable.
Event OnChimSettingsChanged(String eventName, String strArg, Float numArg, Form sender)
    Debug.Trace("[ShrineBlessings] settings changed: " + strArg + "; comment_on_prayer = " + CHIM_API.GetPluginSettingBool("shrine-blessings", "comment_on_prayer", True))
EndEvent

; A shrine blessing landed on the player: record the prayer and ask a nearby NPC to react.
Event OnMagicEffectApply(ObjectReference akCaster, MagicEffect akEffect)
    Int index = BlessingEffects.Find(akEffect)
    ; The SKSE check comes first, so CHIM_API is never called when CHIM is missing.
    If index < 0 || SKSE.GetPluginVersion("CHIM") <= 0 || CHIM_API.GetApiVersion() < 1
        Return
    EndIf
    String deity = DeityNames[index]
    Actor player = Game.GetPlayer()

    Actor[] actors = new Actor[1]
    actors[0] = player
    String[] roles = new String[1]
    roles[0] = "worshipper"
    CHIM_API.SendContextEvent("plugin.shrine-blessings.prayed", actors, roles, "{\"text\":\"The player prayed at a shrine of " + deity + ".\",\"deity\":\"" + deity + "\"}")

    ; The server half answers in plugin.turn.requested with one short line, or skips it. With "Comment On Prayers"
    ; off there is no turn to ask for.
    Actor witness = Game.FindClosestActorFromRef(player, 1024.0)
    If witness && witness != player && CHIM_API.GetPluginSettingBool("shrine-blessings", "comment_on_prayer", True)
        CHIM_API.RequestTurn(witness, "plugin.shrine-blessings.prayed", "{\"deity\":\"" + deity + "\"}", False)
    EndIf
EndEvent

; Called by chim.dll for the plugin's actions (manifest actions.GrantBlessing.game.script).
Function OnChimAction(String requestId, String asAction, Actor akActor, ObjectReference akTarget, Float value, String argsJson) Global
    If asAction != "GrantBlessing"
        CHIM_API.CompleteRequest(requestId, "skipped", "unknown action")
        Return
    EndIf
    ShrineBlessingsChim handler = (Game.GetFormFromFile(0x00000D62, "ShrineBlessings.esp") as Quest).GetAliasById(0) as ShrineBlessingsChim
    String deity = handler.DeityFromArgs(argsJson)
    Int index = handler.DeityNames.Find(deity)
    If index < 0
        index = handler.DeityNames.Find("Arkay")
    EndIf
    Spell blessing = handler.BlessingSpells.GetAt(index) as Spell
    If !blessing
        CHIM_API.CompleteRequest(requestId, "failed", "no blessing spell")
        Return
    EndIf
    blessing.Cast(akActor, Game.GetPlayer())
    CHIM_API.CompleteRequest(requestId, "succeeded", deity)
EndFunction

; Reads "deity" from the small JSON object the server sends, without a JSON library.
String Function DeityFromArgs(String argsJson)
    Int start = StringUtil.Find(argsJson, "\"deity\":\"")
    If start < 0
        Return "Arkay"
    EndIf
    start += 9
    Int stop = StringUtil.Find(argsJson, "\"", start)
    Return StringUtil.Substring(argsJson, start, stop - start)
EndFunction
