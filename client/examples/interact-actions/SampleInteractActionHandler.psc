Scriptname SampleInteractActionHandler extends Quest
{Sample registration for CHIM_API.RegisterInteractAction. Not shipped in CHIM.esp.}

String Property SampleActionId = "sample:acknowledge" AutoReadOnly

Event OnInit()
	Subscribe()
EndEvent

; Registrations are not saved. A player alias calls this from OnPlayerLoadGame as well.
Function Subscribe()
	RegisterForModEvent("CHIM_InteractActionsReady", "OnActionsReady")
	RegisterActions()
EndFunction

; CHIM sends this once per load when that load is ready.
Event OnActionsReady(String eventName, String strArg, Float numArg, Form sender)
	RegisterActions()
EndEvent

Function RegisterActions()
	; Living actor, no item, value fixed at 0. The description is data for the player window.
	Int result = CHIM_API.RegisterInteractAction(Self, SampleActionId, "Sample action that reports the event and changes nothing.", 1, 2, 0.0, 0.0, True)
	If result < 0
		Debug.Trace("[SampleInteractAction] registration failed with code " + result)
	EndIf
EndFunction

; step is 0. itemBase is read-only and unused. This sample does not change the target.
Event OnChimInteractAction(String requestId, Int step, String actionId, ObjectReference target, Form itemBase, Float value)
	If actionId != SampleActionId || !CHIM_API.IsInteractActionPending(Self, requestId, step)
		Return
	EndIf
	If !target
		CHIM_API.CompleteInteractAction(Self, requestId, step, "failed", "The target was missing.")
		Return
	EndIf
	CHIM_API.CompleteInteractAction(Self, requestId, step, "skipped", "Sample handler saw the event and changed nothing.")
EndEvent
