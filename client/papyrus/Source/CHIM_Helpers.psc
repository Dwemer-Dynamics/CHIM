; Papyrus helper functions
Scriptname CHIM_Helpers

function FakeDialogueWith(Actor npc,Actor listener, int animation,int movehead) global

	; Should be called after NPC starts speech to listener (every sentence)
	
	
	int handle = ModEvent.Create("CHIM_SpeechStarted")
	if (handle)
		Debug.Trace("[CHIM] Sending event CHIM_SpeechStarted");
		ModEvent.PushForm(handle, npc)
		ModEvent.Send(handle)
	endIf
	
	if ((animation > 0) && !npc.IsInCombat() && !CHIM_API.IsAnimationBusy(npc))
		npc.PlayIdle(Game.GetForm(animation) as Idle)
	else
		;Debug.SendAnimationEvent(npc, "IdleDialogueExpressiveStart")	
	EndIf
	
	if (movehead == 1)
	
		if (npc!=Game.GetPlayer())
			npc.SetLookAt(listener)
		else 
			Debug.Trace("[CHIM] LookAt on Player, avoiding");
		endif
		
		if (listener!=Game.GetPlayer())
			listener.SetLookAt(npc)
		else 
			Debug.Trace("[CHIM] LookAt on Player, avoiding");
		endif


	endif
	
endFunction

function EndDialogue(Actor npc) global
	; Should be called after NPC stops speech. The look-at is not cleared here: chim.dll releases it
	; after the NPC's last line ([Audio] HeadTrackingReleaseSeconds), so the head stays still between lines.
	int handle = ModEvent.Create("CHIM_SpeechStopped")
	if (handle)
		Debug.Trace("[CHIM] Sending event CHIM_SpeechStopped");
		ModEvent.PushForm(handle, npc)
		ModEvent.Send(handle)
		
	endIf
	
endFunction

function ClearLookAt(Actor npc) global
	; Called by chim.dll to end head tracking set by LookAtTracked: after an NPC's last line
	; ([Audio] HeadTrackingReleaseSeconds), or when an NPC waiting to answer the player never spoke.
	if (npc && npc != Game.GetPlayer())
		npc.ClearLookAt()
	endIf
endFunction

function LookAtPlayer(Actor npc) global
	; Kept for scripts that still call it; chim.dll now uses LookAtTracked.
	Actor player = Game.GetPlayer()
	if (npc && npc != player && !npc.IsDead())
		npc.SetLookAt(player)
	endIf
endFunction

function LookAtTracked(Actor npc, Actor target, int token) global
	; Called by chim.dll when an NPC starts speaking, is spoken to, or will answer the player, and only
	; when its target changed. token is checked here, as the call may run late: a look-at chim.dll has
	; released meanwhile is not set again. The player is never turned.
	if (!npc || !target || npc == Game.GetPlayer() || npc.IsDead())
		return
	endIf
	if (CHIM_Functions.headTrackingCurrent(npc, token))
		npc.SetLookAt(target)
	endIf
endFunction

bool function EquipOwnedItem(Actor npc, Form item, String token) global
	; Equips item on npc only after chim.dll accepts this one-shot token.
	; EquipItem is the next call: prevent removal true, silent true.
	if (!CHIM_Functions.beginEquipGear(npc, item, token))
		return false
	endIf
	npc.EquipItem(item, true, true)
	CHIM_Functions.noteEquipGear(npc, item, token)
	return true
endFunction

bool function UnequipOwnedItem(Actor npc, Form item, String token) global
	; Removes worn gear on npc only after chim.dll accepts this one-shot token.
	; UnequipItem is the next call: prevent equip false, silent true.
	if (!CHIM_Functions.beginRemoveGear(npc, item, token))
		return false
	endIf
	npc.UnequipItem(item, false, true)
	CHIM_Functions.noteRemoveGear(npc, item, token)
	return true
endFunction

bool function CastOwnedSpell(Actor caster, Spell knownSpell, Actor target, String token) global
	; Casts knownSpell from caster at target only after chim.dll accepts this one-shot token.
	; Spell.Cast is the next call. target is the captured actor. Self, and a location anchored
	; at the caster, pass the caster. No coordinates are passed, and a missing target is not cast.
	if (!caster || !knownSpell || !target || !CHIM_Functions.beginCastSpell(caster, knownSpell, target, token))
		return false
	endIf
	knownSpell.Cast(caster, target)
	CHIM_Functions.noteCastSpell(caster, knownSpell, target, token)
	return true
endFunction

; Clears KeepOffsetFromActor only when chim.dll still assigns token to npc on this load and chain.
; Does not remove a package. EvaluatePackage runs only after that clear, so the actor's current
; package (companion or Background Life) is left in place and simply runs again.
bool function ReleaseOwnedApproach(Actor npc, String token) global
	if (!npc || !CHIM_Functions.beginApproachClear(npc, token))
		return false
	endIf
	npc.ClearKeepOffsetFromActor()
	npc.EvaluatePackage()
	CHIM_Functions.finishApproachClear(npc, token)
	return true
endFunction

function HoldForConversation(Actor npc, Actor player, String token) global
	; Called by chim.dll when the player starts talking to npc: npc stops where it stands and faces the
	; player until chim.dll releases token through ReleaseOwnedApproach after the reply, or once the player
	; walks away. Offset 0 on the player with a follow radius no gap reaches keeps npc where it stands.
	; A seated npc is left alone, as the offset would slide it out of its furniture.
	if (!npc || !player || npc.IsDead() || npc.IsInCombat() || npc.GetSitState() != 0)
		CHIM_Helpers.ReleaseOwnedApproach(npc, token)
		return
	endIf
	if (!CHIM_Functions.beginApproachIssue(npc, player, token, ""))
		CHIM_Helpers.ReleaseOwnedApproach(npc, token)
		return
	endIf
	; The head turn is chim.dll's (PlayerAttention), so its release stays in one place.
	npc.KeepOffsetFromActor(player, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 100000.0, 100000.0)
	CHIM_Functions.noteApproachIssued(npc, token)
endFunction

function InspectTarget(Actor npc, Actor target, String actionId, String helperToken) global
	; Called by chim.dll for a dialogue.action "inspect": npc walks to target, kneels by a dead one,
	; looks, then reports what it saw so the server makes npc comment on it. helperToken binds
	; the completion or failure to this exact helper.
	; The walk uses the shared approach slot. Clear happens only inside ReleaseOwnedApproach.
	if (!npc || !target || npc.IsDead() || npc.IsInCombat())
		CHIM_Helpers.ReleaseOwnedApproach(npc, helperToken)
		Debug.Trace("[CHIM] InspectTarget " + actionId + ": actor unavailable")
		CHIM_Functions.notifyInspectFailed(npc, actionId, helperToken, "actors_unavailable")
		return
	endIf
	Debug.Trace("[CHIM] InspectTarget " + actionId + ": start, distance " + npc.GetDistance(target))
	if (!CHIM_Functions.inspectApproachCurrent(npc, actionId, helperToken))
		CHIM_Helpers.ReleaseOwnedApproach(npc, helperToken)
		CHIM_Functions.notifyInspectFailed(npc, actionId, helperToken, "interrupted")
		return
	endIf

	npc.SetLookAt(target)
	; Close enough (about 5 m, 384 units) to look without walking. Farther, KeepOffsetFromActor moves
	; npc without blocking this script, and the walk is bounded to 15 s. 160 stops the wait; 512 is
	; still close enough to look. Those three numbers match ActorApproach.
	if (npc.GetDistance(target) > 384.0)
		if (!CHIM_Functions.beginApproachIssue(npc, target, helperToken, actionId))
			Debug.Trace("[CHIM] InspectTarget " + actionId + ": approach not ours")
			CHIM_Helpers.ReleaseOwnedApproach(npc, helperToken)
			if (npc.IsDead() || npc.IsInCombat())
				CHIM_Functions.notifyInspectFailed(npc, actionId, helperToken, "interrupted")
			else
				CHIM_Functions.notifyInspectFailed(npc, actionId, helperToken, "out_of_reach")
			endIf
			npc.ClearLookAt()
			return
		endIf
		npc.KeepOffsetFromActor(target, 0.0, -80.0, 0.0, 0.0, 0.0, 0.0, 50.0, 20.0)
		CHIM_Functions.noteApproachIssued(npc, helperToken)
		float waited = 0.0
		while (waited < 15.0 && npc.GetDistance(target) > 160.0 && !npc.IsDead() && !npc.IsInCombat() && CHIM_Functions.approachOwned(npc, helperToken) && CHIM_Functions.inspectApproachCurrent(npc, actionId, helperToken))
			Utility.Wait(0.5)
			waited += 0.5
		endWhile
	endIf
	bool released = CHIM_Helpers.ReleaseOwnedApproach(npc, helperToken)
	if (!CHIM_Functions.inspectApproachCurrent(npc, actionId, helperToken))
		if (released)
			npc.ClearLookAt()
		endIf
		CHIM_Functions.notifyInspectFailed(npc, actionId, helperToken, "interrupted")
		return
	endIf
	if (npc.GetDistance(target) > 512.0)
		Debug.Trace("[CHIM] InspectTarget " + actionId + ": could not reach the target, distance " + npc.GetDistance(target))
		npc.ClearLookAt()
		CHIM_Functions.notifyInspectFailed(npc, actionId, helperToken, "out_of_reach")
		return
	endIf
	if (npc.IsDead() || npc.IsInCombat())
		Debug.Trace("[CHIM] InspectTarget " + actionId + ": interrupted")
		npc.ClearLookAt()
		CHIM_Functions.notifyInspectFailed(npc, actionId, helperToken, "interrupted")
		return
	endIf
	Debug.Trace("[CHIM] InspectTarget " + actionId + ": arrived, target dead " + target.IsDead())

	bool knelt = target.IsDead() && !CHIM_API.IsAnimationBusy(npc)
	if (knelt)
		; Kneels by the body while searching it.
		Debug.SendAnimationEvent(npc, "IdleSearchingChest")
		Utility.Wait(2.5)
	else
		Utility.Wait(1.0)
	endIf

	CHIM_Functions.completeInspect(npc, target, actionId, helperToken)
	if (!CHIM_API.IsAnimationBusy(npc))
		Debug.SendAnimationEvent(npc, "IdleForceDefaultState")
	endIf
	npc.ClearLookAt()
endFunction

function GiveGoldApproach(Actor npc, Actor recipient, String token) global
	; Walks npc toward recipient with the same bounded KeepOffsetFromActor as ComeCloser.
	; Does not take a package, and does not move gold. chim.dll transfers only after it measures 512.
	if (!npc || !recipient || !token)
		CHIM_Functions.notifyGiveGold(npc, token, "actors_unavailable")
		return
	endIf
	Debug.Trace("[CHIM] GiveGoldApproach " + token + ": start, distance " + npc.GetDistance(recipient))
	if (!CHIM_Functions.giveGoldCurrent(npc, token))
		CHIM_Helpers.ReleaseOwnedApproach(npc, token)
		CHIM_Functions.notifyGiveGold(npc, token, "interrupted")
		return
	endIf
	if (npc.IsDead() || npc.IsInCombat() || recipient.IsDead())
		CHIM_Helpers.ReleaseOwnedApproach(npc, token)
		CHIM_Functions.notifyGiveGold(npc, token, "interrupted")
		return
	endIf
	if (npc.GetDistance(recipient) <= 512.0)
		CHIM_Helpers.ReleaseOwnedApproach(npc, token)
		CHIM_Functions.notifyGiveGold(npc, token, "arrived")
		return
	endIf
	if (!CHIM_Functions.beginApproachIssue(npc, recipient, token, "give_gold_to"))
		CHIM_Helpers.ReleaseOwnedApproach(npc, token)
		if (npc.IsDead() || npc.IsInCombat())
			CHIM_Functions.notifyGiveGold(npc, token, "interrupted")
		else
			CHIM_Functions.notifyGiveGold(npc, token, "movement_held")
		endIf
		return
	endIf
	npc.KeepOffsetFromActor(recipient, 0.0, -80.0, 0.0, 0.0, 0.0, 0.0, 50.0, 20.0)
	CHIM_Functions.noteApproachIssued(npc, token)
	float waited = 0.0
	while (waited < 15.0 && npc.GetDistance(recipient) > 512.0 && !npc.IsDead() && !npc.IsInCombat() && !recipient.IsDead() && CHIM_Functions.approachOwned(npc, token) && CHIM_Functions.giveGoldCurrent(npc, token))
		Utility.Wait(0.5)
		waited += 0.5
	endWhile
	if (!CHIM_Helpers.ReleaseOwnedApproach(npc, token))
		Debug.Trace("[CHIM] GiveGoldApproach " + token + ": offset no longer ours")
		CHIM_Functions.notifyGiveGold(npc, token, "interrupted")
		return
	endIf
	if (npc.IsDead() || npc.IsInCombat() || recipient.IsDead())
		CHIM_Functions.notifyGiveGold(npc, token, "interrupted")
		return
	endIf
	CHIM_Functions.notifyGiveGold(npc, token, "arrived")
endFunction

function TakeHeldItemFromPlayer(Actor npc, Actor player, String token) global
	; Called by chim.dll for a dialogue.action "take_held_item": npc walks to the player when farther
	; than 200 (bounded to 15 s, stops at 160, the shared approach slot), then plays IdleTake facing the
	; player. "arrived" only says the animation played: chim.dll measures again before the item moves.
	if (!npc || !player || !token)
		CHIM_Functions.notifyTakeHeldItem(npc, token, "actors_unavailable")
		return
	endIf
	Debug.Trace("[CHIM] TakeHeldItemFromPlayer " + token + ": start, distance " + npc.GetDistance(player))
	if (!CHIM_Functions.takeHeldItemCurrent(npc, token) || npc.IsDead() || npc.IsInCombat())
		CHIM_Helpers.ReleaseOwnedApproach(npc, token)
		CHIM_Functions.notifyTakeHeldItem(npc, token, "interrupted")
		return
	endIf
	npc.SetLookAt(player)
	if (npc.GetDistance(player) > 200.0)
		if (!CHIM_Functions.beginApproachIssue(npc, player, token, "take_held_item"))
			CHIM_Helpers.ReleaseOwnedApproach(npc, token)
			npc.ClearLookAt()
			if (npc.IsDead() || npc.IsInCombat())
				CHIM_Functions.notifyTakeHeldItem(npc, token, "interrupted")
			else
				CHIM_Functions.notifyTakeHeldItem(npc, token, "movement_held")
			endIf
			return
		endIf
		npc.KeepOffsetFromActor(player, 0.0, -80.0, 0.0, 0.0, 0.0, 0.0, 50.0, 20.0)
		CHIM_Functions.noteApproachIssued(npc, token)
		float waited = 0.0
		while (waited < 15.0 && npc.GetDistance(player) > 160.0 && !npc.IsDead() && !npc.IsInCombat() && CHIM_Functions.approachOwned(npc, token) && CHIM_Functions.takeHeldItemCurrent(npc, token))
			Utility.Wait(0.5)
			waited += 0.5
		endWhile
		if (!CHIM_Helpers.ReleaseOwnedApproach(npc, token))
			Debug.Trace("[CHIM] TakeHeldItemFromPlayer " + token + ": offset no longer ours")
			npc.ClearLookAt()
			CHIM_Functions.notifyTakeHeldItem(npc, token, "interrupted")
			return
		endIf
	endIf
	if (!CHIM_Functions.takeHeldItemCurrent(npc, token) || npc.IsDead() || npc.IsInCombat())
		npc.ClearLookAt()
		CHIM_Functions.notifyTakeHeldItem(npc, token, "interrupted")
		return
	endIf
	if (npc.GetDistance(player) > 300.0)
		Debug.Trace("[CHIM] TakeHeldItemFromPlayer " + token + ": could not reach the player, distance " + npc.GetDistance(player))
		npc.ClearLookAt()
		CHIM_Functions.notifyTakeHeldItem(npc, token, "out_of_reach")
		return
	endIf
	; IdleTake, Skyrim.esm 0x000B5E1F: reaching out to take something.
	Idle takeIdle = Game.GetFormFromFile(0x000B5E1F, "Skyrim.esm") as Idle
	if (takeIdle && !CHIM_API.IsAnimationBusy(npc))
		npc.PlayIdle(takeIdle)
	endIf
	Utility.Wait(1.0)
	CHIM_Functions.notifyTakeHeldItem(npc, token, "arrived")
	Utility.Wait(0.5)
	npc.ClearLookAt()
endFunction

function PickUpLooseItem(Actor npc, ObjectReference item, String token) global
	; Called by chim.dll for a dialogue.action "pick_up_item": npc walks to the loose item with PathToReference
	; when farther than 128 (a seated npc leaves its furniture to walk), then plays IdleTake facing it.
	; It takes no KeepOffset slot. "arrived" only says the walk ended: chim.dll measures again (within 300)
	; and moves the item with Actor::PickUpObject.
	if (!npc || !item || !token)
		CHIM_Functions.notifyPickUpItem(npc, token, "actors_unavailable")
		return
	endIf
	Debug.Trace("[CHIM] PickUpLooseItem " + token + ": start, distance " + npc.GetDistance(item) + ", sit state " + npc.GetSitState())
	if (!CHIM_Functions.pickUpItemCurrent(npc, token) || npc.IsDead() || npc.IsInCombat())
		CHIM_Functions.notifyPickUpItem(npc, token, "interrupted")
		return
	endIf
	if (item.IsDisabled() || item.IsDeleted() || !item.Is3DLoaded())
		CHIM_Functions.notifyPickUpItem(npc, token, "item_absent")
		return
	endIf
	if (npc.GetDistance(item) > 128.0)
		if (!npc.PathToReference(item, 1.0))
			Debug.Trace("[CHIM] PickUpLooseItem " + token + ": path failed, distance " + npc.GetDistance(item))
		endIf
	endIf
	if (!CHIM_Functions.pickUpItemCurrent(npc, token) || npc.IsDead() || npc.IsInCombat())
		CHIM_Functions.notifyPickUpItem(npc, token, "interrupted")
		return
	endIf
	if (item.IsDisabled() || item.IsDeleted() || !item.Is3DLoaded())
		CHIM_Functions.notifyPickUpItem(npc, token, "item_absent")
		return
	endIf
	if (npc.GetDistance(item) > 300.0)
		Debug.Trace("[CHIM] PickUpLooseItem " + token + ": could not reach the item, distance " + npc.GetDistance(item))
		CHIM_Functions.notifyPickUpItem(npc, token, "out_of_reach")
		return
	endIf
	npc.SetLookAt(item)
	; IdleTake, Skyrim.esm 0x000B5E1F: reaching out to take something.
	Idle takeIdle = Game.GetFormFromFile(0x000B5E1F, "Skyrim.esm") as Idle
	if (takeIdle && !CHIM_API.IsAnimationBusy(npc))
		npc.PlayIdle(takeIdle)
	endIf
	Utility.Wait(1.0)
	CHIM_Functions.notifyPickUpItem(npc, token, "arrived")
	Utility.Wait(0.5)
	npc.ClearLookAt()
endFunction

function ComeCloser(Actor npc, Actor player, String token) global
	; Walks npc (never runs) to about 150 units from the player, then chim.dll gives it a CHIM Wait
	; order where it stopped, so it stays there instead of going back to its own package.
	; KeepOffsetFromActor walks because its catch-up radius is huge, and stops 150 units short of the
	; player so npc does not walk into them. It does not stand a seated npc up, and a sandbox or home
	; package can hold npc in place. A seated npc is walked first with PathToReference (which plays the
	; stand-up) to a marker 150 units from the player on npc's side, and gets the offset only once it
	; stands. A standing npc that has not closed 64 units after 3 s gets the same path. An actively
	; following teammate is left to its follow package, which PathToReference could wait on forever. chim.dll reports arrival only after it measures the distance itself.
	if (!npc || !player || !token)
		CHIM_Functions.notifyComeCloser(npc, token, "actors_unavailable")
		return
	endIf
	Debug.Trace("[CHIM] ComeCloser " + token + ": start, distance " + npc.GetDistance(player))
	if (!CHIM_Functions.comeCloserCurrent(npc, token))
		CHIM_Helpers.ReleaseOwnedApproach(npc, token)
		CHIM_Functions.notifyComeCloser(npc, token, "interrupted")
		return
	endIf
	if (npc.IsDead() || npc.IsInCombat())
		CHIM_Helpers.ReleaseOwnedApproach(npc, token)
		CHIM_Functions.notifyComeCloser(npc, token, "interrupted")
		return
	endIf
	; 250 matches ComeCloser::WALK_DISTANCE in chim.dll.
	if (npc.GetDistance(player) <= 250.0)
		CHIM_Helpers.ReleaseOwnedApproach(npc, token)
		CHIM_Functions.notifyComeCloser(npc, token, "arrived")
		return
	endIf
	if (!CHIM_Functions.beginApproachIssue(npc, player, token, ""))
		CHIM_Helpers.ReleaseOwnedApproach(npc, token)
		if (npc.IsDead() || npc.IsInCombat())
			CHIM_Functions.notifyComeCloser(npc, token, "interrupted")
		else
			CHIM_Functions.notifyComeCloser(npc, token, "movement_held")
		endIf
		return
	endIf
	bool seated = npc.GetSitState() != 0
	bool pathed = false
	Debug.Trace("[CHIM] ComeCloser " + token + ": sit state " + npc.GetSitState())
	; A seated npc must get up through PathToReference first. KeepOffsetFromActor on a seated npc slides
	; it out of the furniture without the stand-up animation and leaves it stuck in the furniture.
	if (seated)
		pathed = true
		CHIM_Helpers.ComeCloserPath(npc, player, token)
		Debug.Trace("[CHIM] ComeCloser " + token + ": after path, sit state " + npc.GetSitState() + ", distance " + npc.GetDistance(player))
	endIf
	float startDistance = npc.GetDistance(player)
	npc.SetLookAt(player)
	; Offset 0 on the player, catch-up radius 100000 (always walk), follow radius 150 (stop short).
	; A npc still in its furniture after the path gets no offset: it would only slide.
	if (npc.GetSitState() == 0)
		npc.KeepOffsetFromActor(player, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 100000.0, 150.0)
	endIf
	CHIM_Functions.noteApproachIssued(npc, token)
	float waited = 0.0
	while (waited < 20.0 && npc.GetSitState() == 0 && npc.GetDistance(player) > 200.0 && !npc.IsDead() && !npc.IsInCombat() && CHIM_Functions.approachOwned(npc, token) && CHIM_Functions.comeCloserCurrent(npc, token))
		if (!pathed && waited >= 3.0 && npc.GetDistance(player) > startDistance - 64.0 && !(npc.IsPlayerTeammate() && npc.GetActorValue("WaitingForPlayer") == 0.0))
			pathed = true
			Debug.Trace("[CHIM] ComeCloser " + token + ": offset alone did not move npc (seated " + seated + ", distance " + npc.GetDistance(player) + "), walking it with PathToReference")
			CHIM_Helpers.ComeCloserPath(npc, player, token)
		else
			Utility.Wait(0.5)
			waited += 0.5
		endIf
	endWhile
	npc.ClearLookAt()
	if (!CHIM_Helpers.ReleaseOwnedApproach(npc, token))
		Debug.Trace("[CHIM] ComeCloser " + token + ": offset no longer ours")
		CHIM_Functions.notifyComeCloser(npc, token, "interrupted")
		return
	endIf
	if (npc.IsDead() || npc.IsInCombat())
		CHIM_Functions.notifyComeCloser(npc, token, "interrupted")
		return
	endIf
	; Still in furniture: it did not come, and a Wait order there would hold it in the furniture.
	if (npc.GetSitState() != 0)
		Debug.Trace("[CHIM] ComeCloser " + token + ": still seated, sit state " + npc.GetSitState())
		CHIM_Functions.notifyComeCloser(npc, token, "out_of_reach")
		return
	endIf
	Debug.Trace("[CHIM] ComeCloser " + token + ": done, distance " + npc.GetDistance(player))
	CHIM_Functions.notifyComeCloser(npc, token, "arrived")
endFunction

function ComeCloserPath(Actor npc, Actor player, String token) global
	; Walks npc (PathToReference 0.5, which walks; 0.0 may not move at all) to an XMarker 150 units from the player on npc's
	; side, so it stands up from furniture and does not end inside the player. The marker is deleted after.
	; XMarker, Skyrim.esm 0x0000003B.
	Form markerBase = Game.GetFormFromFile(0x0000003B, "Skyrim.esm")
	if (!markerBase)
		return
	endIf
	ObjectReference spot = player.PlaceAtMe(markerBase, 1, false, false)
	if (!spot)
		return
	endIf
	float dx = npc.GetPositionX() - player.GetPositionX()
	float dy = npc.GetPositionY() - player.GetPositionY()
	float f_length = Math.sqrt(dx * dx + dy * dy)
	if (f_length > 1.0)
		spot.SetPosition(player.GetPositionX() + dx / f_length * 150.0, player.GetPositionY() + dy / f_length * 150.0, player.GetPositionZ())
	endIf
	Debug.Trace("[CHIM] ComeCloser " + token + ": path to marker, marker distance " + npc.GetDistance(spot))
	if (!npc.PathToReference(spot, 0.5))
		Debug.Trace("[CHIM] ComeCloser " + token + ": path failed, distance " + npc.GetDistance(player))
	endIf
	spot.Disable()
	spot.Delete()
endFunction

; Capture the vanilla journal counters and return them with the request that owns the load.
Function CaptureSkyrimStats(String requestId) Global
	Int[] values = new Int[79]
	values[0] = Game.QueryStat("Mauls")
	values[1] = Game.QueryStat("Werewolf Transformations")
	values[2] = Game.QueryStat("Days as a Werewolf")
	values[3] = Game.QueryStat("Necks Bitten")
	values[4] = Game.QueryStat("Days as a Vampire")
	values[5] = Game.QueryStat("Locations Discovered")
	values[6] = Game.QueryStat("Dungeons Cleared")
	values[7] = Game.QueryStat("Days Passed")
	values[8] = Game.QueryStat("Hours Slept")
	values[9] = Game.QueryStat("Hours Waiting")
	values[10] = Game.QueryStat("Standing Stones Found")
	values[11] = Game.QueryStat("Gold Found")
	values[12] = Game.QueryStat("Most Gold Carried")
	values[13] = Game.QueryStat("Chests Looted")
	values[14] = Game.QueryStat("Skill Increases")
	values[15] = Game.QueryStat("Skill Books Read")
	values[16] = Game.QueryStat("Food Eaten")
	values[17] = Game.QueryStat("Training Sessions")
	values[18] = Game.QueryStat("Books Read")
	values[19] = Game.QueryStat("Horses Owned")
	values[20] = Game.QueryStat("Houses Owned")
	values[21] = Game.QueryStat("Stores Invested In")
	values[22] = Game.QueryStat("Barters")
	values[23] = Game.QueryStat("Persuasions")
	values[24] = Game.QueryStat("Bribes")
	values[25] = Game.QueryStat("Intimidations")
	values[26] = Game.QueryStat("Diseases Contracted")
	values[27] = Game.QueryStat("Dragonborn Quests Completed")
	values[28] = Game.QueryStat("Dawnguard Quests Completed")
	values[29] = Game.QueryStat("Quests Completed")
	values[30] = Game.QueryStat("Misc Objectives Completed")
	values[31] = Game.QueryStat("Main Quests Completed")
	values[32] = Game.QueryStat("Side Quests Completed")
	values[33] = Game.QueryStat("The Companions Quests Completed")
	values[34] = Game.QueryStat("College of Winterhold Quests Completed")
	values[35] = Game.QueryStat("Thieves' Guild Quests Completed")
	values[36] = Game.QueryStat("The Dark Brotherhood Quests Completed")
	values[37] = Game.QueryStat("Civil War Quests Completed")
	values[38] = Game.QueryStat("Daedric Quests Completed")
	values[39] = Game.QueryStat("Questlines Completed")
	values[40] = Game.QueryStat("Spells Learned")
	values[41] = Game.QueryStat("Favorite Spell")
	values[42] = Game.QueryStat("Favorite School")
	values[43] = Game.QueryStat("Dragon Souls Collected")
	values[44] = Game.QueryStat("Words Of Power Learned")
	values[45] = Game.QueryStat("Words Of Power Unlocked")
	values[46] = Game.QueryStat("Shouts Learned")
	values[47] = Game.QueryStat("Shouts Mastered")
	values[48] = Game.QueryStat("Times Shouted")
	values[49] = Game.QueryStat("Favorite Shout")
	values[50] = Game.QueryStat("Soul Gems Used")
	values[51] = Game.QueryStat("Souls Trapped")
	values[52] = Game.QueryStat("Magic Items Made")
	values[53] = Game.QueryStat("Weapons Improved")
	values[54] = Game.QueryStat("Weapons Made")
	values[55] = Game.QueryStat("Armor Improved")
	values[56] = Game.QueryStat("Armor Made")
	values[57] = Game.QueryStat("Potions Mixed")
	values[58] = Game.QueryStat("Potions Used")
	values[59] = Game.QueryStat("Poisons Mixed")
	values[60] = Game.QueryStat("Poisons Used")
	values[61] = Game.QueryStat("Ingredients Harvested")
	values[62] = Game.QueryStat("Ingredients Eaten")
	values[63] = Game.QueryStat("Nirnroots Found")
	values[64] = Game.QueryStat("Wings Plucked")
	values[65] = Game.QueryStat("Total Lifetime Bounty")
	values[66] = Game.QueryStat("Largest Bounty")
	values[67] = Game.QueryStat("Locks Picked")
	values[68] = Game.QueryStat("Pockets Picked")
	values[69] = Game.QueryStat("Items Pickpocketed")
	values[70] = Game.QueryStat("Times Jailed")
	values[71] = Game.QueryStat("Days Jailed")
	values[72] = Game.QueryStat("Fines Paid")
	values[73] = Game.QueryStat("Jail Escapes")
	values[74] = Game.QueryStat("Items Stolen")
	values[75] = Game.QueryStat("Assaults")
	values[76] = Game.QueryStat("Murders")
	values[77] = Game.QueryStat("Horses Stolen")
	values[78] = Game.QueryStat("Trespasses")
	CHIM_Functions.reportSkyrimStats(requestId, values)
EndFunction

bool function OpenInventoryMenu(Actor npc, int kind, String token) global
	; Opens one donor menu only after chim.dll accepts this one-shot token.
	; kind 2 calls ShowGiftMenu(true, None, false, false).
	; kind 1 calls OpenInventory(true). kind 0 calls ShowBarterMenu().
	if (!npc || !CHIM_Functions.beginOpenInventory(npc, kind, token))
		return false
	endIf
	if (kind == 2)
		npc.ShowGiftMenu(true, None, false, false)
	elseif (kind == 1)
		npc.OpenInventory(true)
	else
		npc.ShowBarterMenu()
	endIf
	return true
endFunction

bool function ResistOwnedArrest(Actor guard, Actor player, Faction crimeFaction, String token) global
	; Marks the player an enemy and starts combat only after chim.dll accepts this one-shot token.
	; SetPlayerEnemy(true) and StartCombat are the next calls. A false claim does neither.
	if (!CHIM_Functions.beginResistArrest(guard, player, crimeFaction, token))
		return false
	endIf
	crimeFaction.SetPlayerEnemy(true)
	guard.StartCombat(player)
	CHIM_Functions.noteResistArrest(guard, player, crimeFaction, token)
	return true
endFunction

bool function ShowTrainingMenu(Actor npc, String token) global
	; Opens the stock training menu only after chim.dll accepts this one-shot token.
	; Inventory and gift keep OpenInventoryMenu. This call does not take their kind.
	if (!npc || !CHIM_Functions.beginTraining(npc, token))
		return false
	endIf
	Game.ShowTrainingMenu(npc)
	return true
endFunction

function RentRoomGrant(Int innkeeperId, Int bedId, Int playerBaseId, Int oldActorId, Int oldFactionId, String token) global
	Actor innkeeper = Game.GetFormEx(innkeeperId) as Actor
	ObjectReference bed = Game.GetFormEx(bedId) as ObjectReference
	ActorBase playerBase = Game.GetFormEx(playerBaseId) as ActorBase
	ActorBase oldActorOwner = Game.GetFormEx(oldActorId) as ActorBase
	Faction oldFactionOwner = Game.GetFormEx(oldFactionId) as Faction
	; Grants one unrented bed on this innkeeper's own RentRoomScript. The one-shot begin is the
	; authority. The 24-hour update is registered on that script before Variable09 or the owner,
	; so a suspended grant still has the stock expiry. Does not charge, open a menu, or call
	; RentRoom or ClearRoom: RentRoom takes gold, and ClearRoom replaces a faction with the innkeeper.
	; A different script or owner leaves the bed untouched.
	bool factionOwned = oldFactionOwner && !oldActorOwner
	bool actorOwned = oldActorOwner && !oldFactionOwner
	if (!innkeeper || !bed || !playerBase || !token || (!factionOwned && !actorOwned) || oldActorOwner == playerBase)
		CHIM_Functions.noteRentRoomGrant(innkeeper, bed, token, false)
		return
	endIf
	RentRoomScript rental = innkeeper as RentRoomScript
	if (!rental || rental.Bed != bed)
		CHIM_Functions.noteRentRoomGrant(innkeeper, bed, token, false)
		return
	endIf
	; Idle rental only: Variable09 is 0 and the live owner is exactly the recorded kind.
	; A player-owned bed is refused even when that flag is idle.
	bool ownerMatches = false
	if (factionOwned)
		ownerMatches = bed.GetFactionOwner() == oldFactionOwner && !bed.GetActorOwner()
	else
		ownerMatches = bed.GetActorOwner() == oldActorOwner && !bed.GetFactionOwner()
	endIf
	if (bed.GetActorOwner() == playerBase || innkeeper.GetActorValue("Variable09") != 0.0 || !ownerMatches)
		CHIM_Functions.noteRentRoomGrant(innkeeper, bed, token, false)
		return
	endIf
	if (!CHIM_Functions.beginRentRoomGrant(innkeeper, bed, token))
		CHIM_Functions.noteRentRoomGrant(innkeeper, bed, token, false)
		return
	endIf
	if (factionOwned)
		ownerMatches = bed.GetFactionOwner() == oldFactionOwner && !bed.GetActorOwner()
	else
		ownerMatches = bed.GetActorOwner() == oldActorOwner && !bed.GetFactionOwner()
	endIf
	if (!ownerMatches || innkeeper.GetActorValue("Variable09") != 0.0 || !CHIM_Functions.canContinueRentRoomMutation(innkeeper, bed, token, false))
		CHIM_Functions.noteRentRoomGrant(innkeeper, bed, token, false)
		return
	endIf
	rental.RegisterForSingleUpdateGameTime(24.0)
	if (!CHIM_Functions.canContinueRentRoomMutation(innkeeper, bed, token, false))
		CHIM_Functions.noteRentRoomGrant(innkeeper, bed, token, false)
		return
	endIf
	innkeeper.SetActorValue("Variable09", 1.0)
	if (innkeeper.GetActorValue("Variable09") != 1.0)
		if (innkeeper.GetActorValue("Variable09") != 0.0 && CHIM_Functions.canContinueRentRoomMutation(innkeeper, bed, token, false))
			innkeeper.SetActorValue("Variable09", 0.0)
		endIf
		if (innkeeper.GetActorValue("Variable09") == 0.0 && CHIM_Functions.canContinueRentRoomMutation(innkeeper, bed, token, false))
			rental.UnregisterForUpdateGameTime()
		endIf
		CHIM_Functions.noteRentRoomGrant(innkeeper, bed, token, false)
		return
	endIf
	if (!CHIM_Functions.canContinueRentRoomMutation(innkeeper, bed, token, false))
		CHIM_Functions.noteRentRoomGrant(innkeeper, bed, token, false)
		return
	endIf
	bed.SetActorOwner(playerBase)
	if (bed.GetActorOwner() == playerBase && !bed.GetFactionOwner() && innkeeper.GetActorValue("Variable09") == 1.0)
		CHIM_Functions.noteRentRoomGrant(innkeeper, bed, token, true)
		return
	endIf
	; If ownership changed, leave the timer armed. Only the coordinator can authorize
	; rollback after checking whether another rental may have acquired this bed.
	if (factionOwned)
		ownerMatches = bed.GetFactionOwner() == oldFactionOwner && !bed.GetActorOwner()
	else
		ownerMatches = bed.GetActorOwner() == oldActorOwner && !bed.GetFactionOwner()
	endIf
	if (ownerMatches && CHIM_Functions.canContinueRentRoomMutation(innkeeper, bed, token, false))
		innkeeper.SetActorValue("Variable09", 0.0)
		if (innkeeper.GetActorValue("Variable09") == 0.0 && CHIM_Functions.canContinueRentRoomMutation(innkeeper, bed, token, false))
			rental.UnregisterForUpdateGameTime()
		endIf
	endIf
	CHIM_Functions.noteRentRoomGrant(innkeeper, bed, token, false)
endFunction

function RentRoomRollback(Int innkeeperId, Int bedId, Int playerBaseId, Int oldActorId, Int oldFactionId, String token) global
	Actor innkeeper = Game.GetFormEx(innkeeperId) as Actor
	ObjectReference bed = Game.GetFormEx(bedId) as ObjectReference
	ActorBase playerBase = Game.GetFormEx(playerBaseId) as ActorBase
	ActorBase oldActorOwner = Game.GetFormEx(oldActorId) as ActorBase
	Faction oldFactionOwner = Game.GetFormEx(oldFactionId) as Faction
	; Rolls back one grant only while this innkeeper's bound bed is still owned by playerBase
	; and by no faction. Restores the recorded actor or faction, then clears Variable09.
	; Does not call ClearRoom, so a faction owner is not replaced by the innkeeper's base.
	; A different bed, owner, or script is left on its stock timer.
	bool factionOwned = oldFactionOwner && !oldActorOwner
	bool actorOwned = oldActorOwner && !oldFactionOwner
	if (!innkeeper || !bed || !playerBase || !token || (!factionOwned && !actorOwned) || oldActorOwner == playerBase)
		CHIM_Functions.noteRentRoomRollback(innkeeper, bed, token, false)
		return
	endIf
	RentRoomScript rental = innkeeper as RentRoomScript
	if (!rental || rental.Bed != bed || bed.GetActorOwner() != playerBase || bed.GetFactionOwner())
		CHIM_Functions.noteRentRoomRollback(innkeeper, bed, token, false)
		return
	endIf
	if (innkeeper.GetActorValue("Variable09") != 1.0)
		CHIM_Functions.noteRentRoomRollback(innkeeper, bed, token, false)
		return
	endIf
	if (!CHIM_Functions.beginRentRoomRollback(innkeeper, bed, token))
		CHIM_Functions.noteRentRoomRollback(innkeeper, bed, token, false)
		return
	endIf
	if (rental.Bed != bed || bed.GetActorOwner() != playerBase || bed.GetFactionOwner() || innkeeper.GetActorValue("Variable09") != 1.0 || !CHIM_Functions.canContinueRentRoomMutation(innkeeper, bed, token, true))
		CHIM_Functions.noteRentRoomRollback(innkeeper, bed, token, false)
		return
	endIf
	if (factionOwned)
		bed.SetFactionOwner(oldFactionOwner)
	else
		bed.SetActorOwner(oldActorOwner)
	endIf
	bool ownerRestored = false
	if (factionOwned)
		ownerRestored = bed.GetFactionOwner() == oldFactionOwner && !bed.GetActorOwner()
	else
		ownerRestored = bed.GetActorOwner() == oldActorOwner && !bed.GetFactionOwner()
	endIf
	if (!ownerRestored || !CHIM_Functions.canContinueRentRoomMutation(innkeeper, bed, token, true))
		; Leave the original expiry armed when the recorded owner could not be restored.
		CHIM_Functions.noteRentRoomRollback(innkeeper, bed, token, false)
		return
	endIf
	innkeeper.SetActorValue("Variable09", 0.0)
	bool proved = innkeeper.GetActorValue("Variable09") == 0.0
	if (factionOwned)
		proved = proved && bed.GetFactionOwner() == oldFactionOwner && !bed.GetActorOwner()
	else
		proved = proved && bed.GetActorOwner() == oldActorOwner && !bed.GetFactionOwner()
	endIf
	if (proved && CHIM_Functions.canContinueRentRoomMutation(innkeeper, bed, token, true))
		rental.UnregisterForUpdateGameTime()
	else
		proved = false
	endIf
	CHIM_Functions.noteRentRoomRollback(innkeeper, bed, token, proved)
endFunction

bool function HireCarriageTravel(Actor driver, ObjectReference destination, String token) global
	; Fast-travels to destination only after chim.dll accepts this one-shot token.
	; The driver, destination and token must all be present. beginHireCarriageTravel is the next
	; call, and Game.FastTravel(destination) runs only when that returns true. This does not move
	; gold, refund, change fast travel, wait, or move the driver. chim.dll speaks and takes payment
	; after arrival.
	if (!driver || !destination || !token)
		return false
	endIf
	if (!CHIM_Functions.beginHireCarriageTravel(driver, destination, token))
		return false
	endIf
	Game.FastTravel(destination)
	CHIM_Functions.noteHireCarriageTravel(driver, destination, token)
	return true
endFunction

bool function MakeFollower(Actor npc, String token) global
	; Recruits npc through the stock DialogueFollower quest only when its follower alias is
	; empty, its follower count is zero, and chim.dll accepts this one-shot token.
	; SetFollower is the next call and runs once. Invalid input returns false.
	if (!npc || !token)
		return false
	endIf
	DialogueFollowerScript follower = Game.GetFormFromFile(0x000750BA, "Skyrim.esm") as DialogueFollowerScript
	if (!follower || !follower.pFollowerAlias || follower.pFollowerAlias.GetReference())
		return false
	endIf
	if (!follower.pPlayerFollowerCount || follower.pPlayerFollowerCount.GetValue() != 0.0)
		return false
	endIf
	if (!CHIM_Functions.beginMakeFollower(npc, token))
		return false
	endIf
	follower.SetFollower(npc)
	CHIM_Functions.noteMakeFollower(npc, token)
	return true
endFunction

function LetterCourierTrip(Actor player, ActorBase courierBase, String courierName, float distance, String token) global
	; Called by chim.dll for bgl.letter.collect. A copy of the vanilla courier appears distance units
	; behind the player (the engine sets an actor on the ground when it is moved), walks up and, once close, chim.dll takes the fee
	; (letterCourierArrived). Then it walks off and fades away; it is deleted, so none is left behind.
	; The walk gives up after 90 seconds, or when chim.dll no longer waits for this token.
	if (!player || !courierBase || !token)
		CHIM_Functions.letterCourierFailed(token, "actors_unavailable")
		return
	endIf
	float angle = player.GetAngleZ()
	Actor courier = player.PlaceAtMe(courierBase, 1, false, true) as Actor
	if (!courier)
		CHIM_Functions.letterCourierFailed(token, "not_placed")
		return
	endIf
	courier.MoveTo(player, -distance * Math.Sin(angle), -distance * Math.Cos(angle), 0.0, true)
	courier.SetDisplayName(courierName, true)
	courier.Enable(true)
	Debug.Trace("[CHIM] LetterCourierTrip " + token + ": start, distance " + courier.GetDistance(player))

	courier.KeepOffsetFromActor(player, 0.0, 80.0, 0.0, 0.0, 0.0, 180.0, 50.0, 20.0)
	float waited = 0.0
	while (waited < 90.0 && courier.GetDistance(player) > 192.0 && !courier.IsDead() && !courier.IsInCombat() && !player.IsDead() && CHIM_Functions.letterCourierCurrent(token))
		Utility.Wait(0.5)
		waited += 0.5
	endWhile
	courier.ClearKeepOffsetFromActor()

	if (courier.GetDistance(player) <= 256.0 && !courier.IsDead() && CHIM_Functions.letterCourierCurrent(token))
		courier.SetLookAt(player)
		CHIM_Functions.letterCourierArrived(courier, token)
		Utility.Wait(3.0)
		courier.ClearLookAt()
	else
		Debug.Trace("[CHIM] LetterCourierTrip " + token + ": did not reach the player")
		CHIM_Functions.letterCourierFailed(token, "not_reached")
	endIf

	; Walk off, then fade out and remove the copy.
	courier.KeepOffsetFromActor(player, 0.0, -2000.0, 0.0, 0.0, 0.0, 0.0, 300.0, 100.0)
	Utility.Wait(8.0)
	courier.ClearKeepOffsetFromActor()
	courier.Disable(true)
	courier.Delete()
endFunction

; Vanilla quest dialogue, "say" run method: the NPC says the topic, and the game picks the line by its
; own conditions and runs its script fragments the normal way. Called by chim.dll.
function SayTopic(ObjectReference speaker, Topic dialogueTopic) global
	if speaker && dialogueTopic
		speaker.Say(dialogueTopic)
	endif
endFunction

function EnableNamedCopy(ObjectReference item) global
	; A copy placed disabled stays disabled inside an inventory, so it would be invisible once dropped.
	; It is enabled far below the ground, where nobody sees it before it goes into the inventory.
	item.SetPosition(item.GetPositionX(), item.GetPositionY(), item.GetPositionZ() - 2000.0)
	item.EnableNoWait()
endFunction

function LetterNoteToCourier(Book noteBase, String title, String token) global
	; Called by chim.dll for bgl.letter.queue. Places one copy of noteBase, disabled and persistent,
	; names it with the letter's title and gives it to the vanilla courier, as the old plugin did:
	; WICourierScript keeps it in its container and the courier brings it to the player. chim.dll shows
	; the letter's text when the note is read.
	WICourierScript courier = Game.GetFormFromFile(0x00039F82, "Skyrim.esm") as WICourierScript
	if (!courier || !noteBase || !title)
		CHIM_Functions.letterNoteFailed(token, "no_courier")
		return
	endIf
	ObjectReference note = Game.GetPlayer().PlaceAtMe(noteBase, 1, true, true)
	if (!note)
		CHIM_Functions.letterNoteFailed(token, "not_placed")
		return
	endIf
	note.SetDisplayName(title, true)
	EnableNamedCopy(note)
	courier.addRefToContainer(note)
	Debug.Trace("[CHIM] LetterNoteToCourier " + token + ": given to the courier")
	CHIM_Functions.letterNoteHandedOff(token)
endFunction

function QuestAssetGive(Form base, int count, String name) global
	; Called by chim.dll for an AI quest step's item or letter given to the player. A named asset is one
	; placed copy, renamed and then added, so the name stays on the player's copy (a letter's name is its
	; title, which chim.dll uses to show the letter's text).
	Actor player = Game.GetPlayer()
	if (!base || count < 1)
		return
	endIf
	if (name)
		ObjectReference item = player.PlaceAtMe(base, 1, true, true)
		if (!item)
			Debug.Trace("[CHIM] QuestAssetGive: not placed")
			return
		endIf
		item.SetDisplayName(name, true)
		EnableNamedCopy(item)
		player.AddItem(item)
	else
		player.AddItem(base, count)
	endIf
endFunction

function QuestAssetDelete(ObjectReference ref) global
	; Called by chim.dll when an AI quest ends: the quest's NPC or placed object goes once nobody sees it.
	if (ref)
		ref.Delete()
	endIf
endFunction

function PlanApproach(Actor npc, Actor target, String token) global
	; Called by chim.dll for an NPC plan step (approach, or give before the hand-over): walks npc toward
	; target on the shared approach offset. chim.dll measures the distance on each status call and clears
	; the offset through ReleaseOwnedApproach when the step ends. chim.dll stands a seated npc up with the
	; CHIM Follow order before it calls this (PathToReference never returns for a seated npc and the offset
	; slides it out of its seat), so a npc still seated here is left alone. As in ComeCloser, a sandbox or
	; home package can hold npc in place under the offset, so a npc that has not closed 64 units after 3 s
	; is walked with ComeCloserPath to a marker beside target, or to target itself when that marker cannot
	; be reached. Such a path cannot be stopped once started: a release clears only the offset, and the
	; path runs until npc arrives or it fails.
	if (!npc || !target || !token || npc.IsDead() || npc.IsInCombat())
		return
	endIf
	if (npc.GetSitState() != 0)
		Debug.Trace("[CHIM] PlanApproach " + token + ": still seated, sit state " + npc.GetSitState())
		return
	endIf
	if (!CHIM_Functions.beginApproachIssue(npc, target, token, "npc_plan"))
		Debug.Trace("[CHIM] PlanApproach " + token + ": movement held")
		return
	endIf
	; Offset 0 on the target, catch-up radius 100000 (always walk), follow radius 150 (stop short).
	npc.KeepOffsetFromActor(target, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 100000.0, 150.0)
	CHIM_Functions.noteApproachIssued(npc, token)
	float startDistance = npc.GetDistance(target)
	Debug.Trace("[CHIM] PlanApproach " + token + ": walking, distance " + startDistance)
	float waited = 0.0
	while (waited < 3.0 && CHIM_Functions.approachOwned(npc, token))
		Utility.Wait(0.5)
		waited += 0.5
	endWhile
	; 300 matches NpcPlanRpc::APPROACH_DISTANCE in chim.dll.
	if (!CHIM_Functions.approachOwned(npc, token) || npc.IsDead() || npc.IsInCombat() || npc.GetDistance(target) <= 300.0 || npc.GetDistance(target) <= startDistance - 64.0)
		return
	endIf
	Debug.Trace("[CHIM] PlanApproach " + token + ": offset alone did not move npc (distance " + npc.GetDistance(target) + "), walking it with PathToReference")
	CHIM_Helpers.ComeCloserPath(npc, target, token)
	Debug.Trace("[CHIM] PlanApproach " + token + ": after path, distance " + npc.GetDistance(target))
	; The marker beside target can sit where npc cannot stand (a fire pit, a counter), and then the path
	; fails at once; npc is then walked to target itself.
	if (CHIM_Functions.approachOwned(npc, token) && !npc.IsDead() && !npc.IsInCombat() && npc.GetDistance(target) > 300.0)
		Debug.Trace("[CHIM] PlanApproach " + token + ": marker not reached, walking to the target itself")
		npc.PathToReference(target, 0.5)
		Debug.Trace("[CHIM] PlanApproach " + token + ": after target path, distance " + npc.GetDistance(target))
	endIf
endFunction

function PlanWalkTo(Actor npc, ObjectReference target, String token) global
	; Called by chim.dll for an NPC script's approach to a world object (not an actor): walks npc to target with
	; PathToReference (0.5 walks). chim.dll stands a seated npc up first and measures arrival on each status call. The
	; path cannot be stopped once started: a released step leaves it to run until npc arrives or it fails.
	if (!npc || !target || !token || npc.IsDead() || npc.IsInCombat() || npc.GetSitState() != 0)
		return
	endIf
	Debug.Trace("[CHIM] PlanWalkTo " + token + ": walking, distance " + npc.GetDistance(target))
	if (!npc.PathToReference(target, 0.5))
		Debug.Trace("[CHIM] PlanWalkTo " + token + ": path failed, distance " + npc.GetDistance(target))
	endIf
endFunction

function PlanNoteGive(Actor recipient, Book noteBase, String title) global
	; Called by chim.dll when an NPC plan step hands a written note to recipient. Places one copy of
	; noteBase named with the note's title and moves it into recipient's inventory, so the name stays on
	; that copy; chim.dll shows the stored text when the note is read. The player sees the usual message.
	if (!recipient || !noteBase || !title)
		return
	endIf
	ObjectReference note = recipient.PlaceAtMe(noteBase, 1, true, true)
	if (!note)
		Debug.Trace("[CHIM] PlanNoteGive: not placed")
		return
	endIf
	note.SetDisplayName(title, true)
	EnableNamedCopy(note)
	recipient.AddItem(note, 1, recipient != Game.GetPlayer())
endFunction

; ---- Combat dialogue actions (attack, brawl, surrender). chim.dll calls these only after the player
; confirmed the action in the CHIM confirmation dialog. Each one reports once through notifyCombatAction.

function CombatAttack(Actor npc, Actor target, String token) global
	; A real fight. Nothing is restored afterwards: the game decides crime and hostility.
	if (!npc || !target || !token || npc.IsDead() || target.IsDead())
		CHIM_Functions.notifyCombatAction(npc, token, "actors_unavailable")
		return
	endIf
	npc.StartCombat(target)
	Utility.Wait(1.0)
	if (npc.IsInCombat())
		CHIM_Functions.notifyCombatAction(npc, token, "combat_started")
	else
		CHIM_Functions.notifyCombatAction(npc, token, "not_observed")
	endIf
endFunction

function CombatBrawl(Actor npc, Actor player, String token) global
	; A vanilla Skyrim brawl with the player: DialogueFavorGeneric.Brawl sends the FavorBrawlEvent story event,
	; which starts DGIntimidateQuest. The quest equips fists, keeps it a brawl (no bounty, no death), escalates it
	; to a real fight when the player uses a weapon or magic, and cleans up at stage 200. Nothing is changed here.
	if (!npc || !player || !token || npc.IsDead() || player.IsDead())
		CHIM_Functions.notifyCombatAction(npc, token, "actors_unavailable")
		return
	endIf
	FavorDialogueScript favorDialogue = Game.GetForm(0x0005A6DC) as FavorDialogueScript
	Quest brawlQuest = Game.GetForm(0x00047AE6) as Quest
	if (!favorDialogue || !brawlQuest || brawlQuest.IsRunning())
		Debug.Trace("[CHIM] CombatBrawl: DGIntimidateQuest is unavailable or already running")
		CHIM_Functions.notifyCombatAction(npc, token, "not_observed")
		return
	endIf
	favorDialogue.Brawl(npc)
	float waited = 0.0
	while (!brawlQuest.IsRunning() && waited < 10.0)
		Utility.Wait(0.2)
		waited += 0.2
	endWhile
	if (!brawlQuest.IsRunning())
		; The story manager refused the event (its conditions rule out this NPC).
		Debug.Trace("[CHIM] CombatBrawl: DGIntimidateQuest did not start for " + npc.GetDisplayName())
		CHIM_Functions.notifyCombatAction(npc, token, "not_observed")
		return
	endIf
	CHIM_Functions.notifyCombatAction(npc, token, "brawl_started")
	; Vanilla sets stage 15 when the NPC bleeds out, 150 on weapon or magic use and 180 when the player bleeds out.
	; GetStageDone keeps the result after stage 200 stopped the quest.
	String outcome = ""
	waited = 0.0
	while (outcome == "" && waited < 600.0)
		if (brawlQuest.GetStageDone(150))
			outcome = "brawl_escalated"
		elseIf (brawlQuest.GetStageDone(180))
			outcome = "brawl_npc_won"
		elseIf (brawlQuest.GetStageDone(15))
			outcome = "brawl_player_won"
		elseIf (!brawlQuest.IsRunning())
			outcome = "brawl_ended"
		else
			Utility.Wait(1.0)
			waited += 1.0
		endIf
	endWhile
	if (outcome == "")
		outcome = "brawl_timeout"
	endIf
	Debug.Trace("[CHIM] CombatBrawl outcome " + outcome + " for " + npc.GetDisplayName())
	CHIM_Functions.notifyCombatAction(npc, token, outcome)
endFunction

function CombatSurrender(Actor npc, Actor player, String token) global
	; The NPC yields. Aggression is set to 0 and combat is stopped again for 60 seconds, then Aggression is put
	; back exactly. Nothing else is changed.
	if (!npc || !player || !token || npc.IsDead())
		CHIM_Functions.notifyCombatAction(npc, token, "actors_unavailable")
		return
	endIf
	float aggression = npc.GetBaseActorValue("Aggression")
	npc.SetActorValue("Aggression", 0.0)
	npc.StopCombat()
	npc.StopCombatAlarm()
	Utility.Wait(0.5)
	if (npc.IsInCombat())
		npc.StopCombat()
		Utility.Wait(0.5)
	endIf
	bool yielded = !npc.IsInCombat()
	if (yielded)
		CHIM_Functions.notifyCombatAction(npc, token, "surrendered")
		float waited = 1.0
		while (waited < 60.0 && !npc.IsDead() && npc.Is3DLoaded())
			if (npc.IsInCombat())
				npc.StopCombat()
			endIf
			Utility.Wait(0.5)
			waited += 0.5
		endWhile
	endIf
	npc.SetActorValue("Aggression", aggression)
	npc.EvaluatePackage()
	if (yielded)
		CHIM_Functions.notifyCombatAction(npc, token, "surrender_ended")
	else
		CHIM_Functions.notifyCombatAction(npc, token, "not_observed")
	endIf
endFunction

; ---- Vampire feed dialogue action. chim.dll checked the vampire and its helpless victim and picked the paired idle.

function VampireFeed(Actor npc, Actor victim, Idle feedIdle, String token) global
	; Walks npc (never runs) to victim, plays a kneeling ritual beside it, then heals npc. The victim
	; lives and stays as it was. Reports once through notifyVampireFeed: fed, actors_unavailable, interrupted,
	; out_of_reach.
	; Evaluate the use of native Papyrys Function StartVampireFeed(Actor akTarget) native

	if (!npc || !victim || !feedIdle || !token || npc.IsDead() || victim.IsDead())
		CHIM_Functions.notifyVampireFeed(npc, token, "actors_unavailable")
		return
	endIf
	if (CHIM_API.IsAnimationBusy(npc) || CHIM_API.IsAnimationBusy(victim))
		CHIM_Functions.notifyVampireFeed(npc, token, "actors_unavailable")
		return
	endIf
	Debug.Trace("[CHIM] VampireFeed " + token + ": start, distance " + npc.GetDistance(victim) + " " + feedIdle.getFormId())
	
	if (npc.IsDead() || victim.IsDead() || npc.IsInCombat())
		CHIM_Functions.notifyVampireFeed(npc, token, "interrupted")
		return
	endIf
	
	Package doNothing = Game.GetForm(0x654e2) as Package ; Package doNothing
	ActorUtil.AddPackageOverride(npc, doNothing,100)
	npc.EvaluatePackage()

	; Keep any lock another mod set on npc while it walked here: release only what this ritual takes.
	bool wasBusy = CHIM_API.IsAnimationBusy(npc)
	CHIM_API.SetAnimationBusy(npc, true)
	npc.SetLookAt(victim,true)

	; PathToReference 0.5 walks. It ends beside the victim, or fails when there is no way there.
	if (npc.GetDistance(victim) > 256.0)
		npc.PathToReference(victim, 0.5)
	endIf

	; An XMarker (Skyrim.esm 0x0000003B) halfway between victim and npc marks where npc kneels. It is deleted after.
	ObjectReference spot = None
	Form markerBase = Game.GetFormFromFile(0x0000003B, "Skyrim.esm")
	if (markerBase)
		spot = victim.PlaceAtMe(markerBase, 1, false, false)
	endIf
	float distance = 0.0
	if (spot)
		float xOffset = (npc.GetPositionX() - victim.GetPositionX()) / 2.0
		float yOffset = (npc.GetPositionY() - victim.GetPositionY()) / 2.0
		float zOffset = (npc.GetPositionZ() - victim.GetPositionZ()) / 2.0
		spot.MoveTo(victim, xOffset, yOffset, zOffset, true)
		distance = npc.GetDistance(spot)
		if (distance <= 640.0 && distance > 100.0)
			Debug.Trace("[CHIM] VampireFeed " + token + ": walk to spot, distance " + distance)
			npc.PathToReference(spot, 0.5)
		endIf
	endIf

	String outcome = "fed"
	int waited = 0
	if (!spot || distance > 640.0)
		Debug.Trace("[CHIM] VampireFeed " + token + ": out of reach, distance " + distance)
		outcome = "out_of_reach"
	else
		if (npc.IsWeaponDrawn())
			npc.SheatheWeapon()
		endIf
		Utility.Wait(1.5)

		Debug.SendAnimationEvent(npc, "IdleRitualSkull1")
		npc.SetDontMove(true)
		Utility.Wait(5)
		Debug.SendAnimationEvent(npc, "IdleRitualSkull2")

		bool wasLocked = CHIM_API.IsLocked(npc)
		CHIM_API.SetLocked(npc, true)

		; Checked before the blood is drunk: a feed cut short by death or combat heals nobody and reports interrupted.
		if (npc.IsDead() || victim.IsDead() || npc.IsInCombat())
			outcome = "interrupted"
		else
			; Fresh blood: the feeder is healed. Nothing touches the victim, so it neither wakes nor counts as an assault.
			npc.RestoreActorValue("Health", npc.GetBaseActorValue("Health"))
			waited = 5
			Utility.Wait(waited)
		endIf
		npc.SetDontMove(false)

		if (!wasLocked)
			CHIM_API.SetLocked(npc, false)
		endIf
	endIf

	if (!wasBusy)
		CHIM_API.SetAnimationBusy(npc, false)
	endIf
	if (spot)
		spot.Disable()
		spot.Delete()
	endIf
	npc.ClearLookAt()
	ActorUtil.RemovePackageOverride(npc, doNothing)
	npc.EvaluatePackage()

	Debug.Trace("[CHIM] VampireFeed " + token + ": " + outcome + " after " + waited + " s")
	CHIM_Functions.notifyVampireFeed(npc, token, outcome)

endFunction
