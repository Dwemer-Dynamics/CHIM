Scriptname SampleInteractActionPlayerAlias extends ReferenceAlias
{Player alias for SampleInteractActionHandler. Not shipped in CHIM.esp.}

Event OnPlayerLoadGame()
	(GetOwningQuest() as SampleInteractActionHandler).Subscribe()
EndEvent
