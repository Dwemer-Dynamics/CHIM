Scriptname CHIM_Interact Hidden
{Engine helpers for the free-text Interact executors in chim.dll. See docs/design/plugin-actions.md, "Free-text plans". Not a public API.}

; chim.dll queues each helper once for one planned step and takes the evidence itself afterwards. A helper
; acts only while IsCurrent still names that step (requestId:index) or the open run (requestId:alarm), so a
; call that runs after a load, a cancel or a newer run does nothing. No helper retries.
Bool Function IsCurrent(String token) Global Native
; A reading only Papyrus can take, kept by chim.dll for the step that token names.
Function Report(String token, Float before, Float after) Global Native

; Skyrim's own assault response for one hostile result. Bounty and witnesses are the engine's.
Function AssaultAlarm(String token, Actor victim) Global
    If victim && IsCurrent(token)
        victim.SendAssaultAlarm()
    EndIf
EndFunction

Function StartCombatWithPlayer(String token, Actor victim) Global
    If victim && IsCurrent(token)
        victim.StartCombat(Game.GetPlayer())
    EndIf
EndFunction

Function Impulse(String token, ObjectReference target, Float x, Float y, Float z, Float magnitude) Global
    If target && IsCurrent(token)
        target.ApplyHavokImpulse(x, y, z, magnitude)
    EndIf
EndFunction

Function PushActor(String token, Actor victim, Float magnitude) Global
    If victim && IsCurrent(token)
        Game.GetPlayer().PushActorAway(victim, magnitude)
    EndIf
EndFunction

; Lock creates the lock data a reference without one needs; the level is set after it exists.
Function LockReference(String token, ObjectReference target, Int level) Global
    If target && IsCurrent(token)
        target.Lock(True)
        target.SetLockLevel(level)
    EndIf
EndFunction

Function DamageReference(String token, ObjectReference target, Float amount) Global
    If target && IsCurrent(token)
        Int before = target.GetCurrentDestructionStage()
        target.DamageObject(amount)
        Report(token, before as Float, target.GetCurrentDestructionStage() as Float)
    EndIf
EndFunction

Function ResizeReference(String token, ObjectReference target, Float scale) Global
    If target && IsCurrent(token)
        target.SetScale(scale)
    EndIf
EndFunction

; Passing the reference itself moves that exact item; passing its base form would create a copy.
Function TakeReference(String token, ObjectReference target, Bool consume) Global
    If !target || !IsCurrent(token)
        Return
    EndIf
    Actor player = Game.GetPlayer()
    Form base = target.GetBaseObject()
    If target.IsOffLimits()
        target.SendStealAlarm(player)
    EndIf
    player.AddItem(target, 1, True)
    If consume && base
        player.EquipItem(base, False, True)
    EndIf
EndFunction

; Angles in degrees, as SetAngle takes them.
Function RotateReference(String token, ObjectReference target, Float x, Float y, Float z) Global
    If target && IsCurrent(token)
        target.SetAngle(x, y, z)
    EndIf
EndFunction
