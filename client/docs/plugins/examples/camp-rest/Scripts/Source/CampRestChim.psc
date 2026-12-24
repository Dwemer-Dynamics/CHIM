Scriptname CampRestChim Hidden
{Game half of Camp Rest: tells CHIM the player made camp. Call CampMade from your own camp code.}

; Records the context event plugin.camp-rest.camp_made, which starts the "rest at camp" automation.
; akCompanion sits on akSeat: furniture with a free sitting marker (a chair, bench, stool or camp seat, not a
; campfire or bedroll), loaded near the player. Returns True when sent; a refusal is logged on the server as
; plugin_event_refused.
Bool Function CampMade(Actor akCompanion, ObjectReference akSeat) Global
    If !akCompanion || !akSeat
        Return False
    EndIf
    Actor[] actors = new Actor[1]
    actors[0] = akCompanion
    String[] roles = new String[1]
    roles[0] = "companion"
    String text = "The player made camp, and " + akCompanion.GetDisplayName() + " sat down to rest."
    Return CHIM_API.SendContextEvent("plugin.camp-rest.camp_made", actors, roles, "{\"text\":\"" + text + "\",\"seat\":" + akSeat.GetFormID() + "}")
EndFunction
