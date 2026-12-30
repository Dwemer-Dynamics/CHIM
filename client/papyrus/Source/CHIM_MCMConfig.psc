; CHIM page in SkyUI's Mod Configuration Menu. Configuration pages show the settings chim.dll uses,
; and the Status page shows the plugin's state when the page was opened. Every value comes from the
; CHIM_Functions getters, and every setting row can be changed and has a Default (its built-in value):
; - Keys (Controls page): a new key applies at once, without a restart, through setConfigKey, which
;   also writes the line back into chim.ini. SkyUI's conflict prompt guards keys of the game and other
;   mods; a key another CHIM control has is moved after asking, since no two CHIM keys share a code.
;   The unmap button unbinds a key.
; - On/off settings and numbers (sliders): saved to chim.ini through setConfigFlag and setConfigNumber, and
;   used from the next time the game starts except for live settings like automatic portraits. The server addresses are not offered here; they are set in
;   CHIM Settings or chim.ini.
;   chim.dll checks every value against the setting's range, step or allowed form before saving it.
; Status rows are not settings and stay read-only.
; - Send All Factions (Status page): sends every faction of the load order to the server, as the previous
;   CHIM's Send Factions/Locations option did. The player starts it and stays on the page: the option
;   shows the progress and a message box the final result. chim.dll also runs it once on its own for
;   each new load order, and notifies the end when the page was left.
; It overrides SkyUI's OnConfigManagerReady, which SkyUI's SDK copy of SKI_ConfigBase.psc leaves
; out, so it compiles against SkyUI's full script sources (see docs/build-and-deploy.md). Those sources
; are SkyUI 4's.
Scriptname CHIM_MCMConfig extends SKI_ConfigBase

; Name of this menu in the MCM list. CHIM.esp sets no ModName on the quest, and SkyUI does not
; list a menu registered under an empty name.
string property MOD_NAME = "CHIM" autoReadonly

string property PAGE_CONTROLS = "Controls" autoReadonly
string property PAGE_VOICE = "Voice & Audio" autoReadonly
string property PAGE_DIALOGUE = "Dialogue & HUD" autoReadonly
string property PAGE_WORLD = "NPCs & World" autoReadonly
string property PAGE_STATUS = "Status" autoReadonly
; Most options one page shows; the help and row lookups have room for this many. Papyrus array sizes
; must be literals, so OnPageReset repeats this number.
int property MAX_PAGE_OPTIONS = 48 autoReadonly

; Kinds of setting rows.
int property ROW_KEY = 1 autoReadonly
int property ROW_FLAG = 2 autoReadonly
int property ROW_NUMBER = 3 autoReadonly
int property ROW_MENU = 5 autoReadonly
; Longest the Send All Factions option waits on the page for the export to end, in seconds of menu time.
float property MAX_FACTION_WAIT = 300.0 autoReadonly

; Help text of each option on the current page, by option ID; rebuilt on every page reset.
int[] helpOptions
string[] helpTexts
int helpCount

; Setting rows of the current page: option ID, kind, chim.ini name and label, and for numbers the
; slider range and interval, the display format and the text shown for 0 ("" when 0 is a plain value).
; Rebuilt on every page reset.
int[] rowOptions
int[] rowKinds
string[] rowSettings
string[] rowLabels
float[] rowMin
float[] rowMax
float[] rowStep
string[] rowFormats
string[] rowZeroTexts
int rowCount

; The Send All Factions option of the Status page, or -1 on other pages.
int leftPulse = -1
int rightPulse = -1
int testCaption = -1
int refreshVr = -1
int micPicker = -1
int micRefresh = -1
int micTest = -1
int micReconnect = -1
int micCalibrate = -1
int micStatus = -1
int micOpen = -1
bool calibrateOnClose = false
int sendFactionsOption = -1
int exportVoicesOption = -1
int initializeOption = -1
; Counts page resets, so a running Send All Factions stops updating an option of a page that was rebuilt.
int pageGeneration

; The base event initializes new games too. Refresh subscriptions once per load.
event OnGameReload()
	parent.OnGameReload()
	if CHIM_Functions.isDependencyLoaded("VR") && CHIM_Functions.isDependencyLoaded("VRIK") && CHIM_Functions.getConfigFlag("VR.Gestures")
		RegisterGesture("CHIM_VoiceChat", "CHIM Voice Chat")
		RegisterGesture("CHIM_CancelReply", "CHIM Cancel Reply")
		RegisterGesture("CHIM_OpenMic", "CHIM Open Mic")
		RegisterGesture("CHIM_ActivateNPC", "CHIM Activate NPC")
		RegisterGesture("CHIM_Interact", "CHIM Interact")
		RegisterGesture("CHIM_Chat", "CHIM Chat")
		RegisterGesture("CHIM_Menu", "CHIM Menu")
		RegisterGesture("CHIM_HUD", "CHIM HUD")
		RegisterGesture("CHIM_Narrator", "CHIM Narrator")
		RegisterGesture("CHIM_HaltAIActions", "CHIM Halt AI Actions")
		RegisterGesture("CHIM_Soulgaze", "CHIM Describe Scene")
	endif
endEvent

; Re-registering an existing action must not duplicate its callback.
function RegisterGesture(string a_eventName, string label)
	UnregisterForModEvent(a_eventName)
	RegisterForModEvent(a_eventName, "OnChimGesture")
	VRIK.VrikAddGestureAction(a_eventName, label)
endFunction

; The plugin rechecks eligibility when it dispatches this event.
event OnChimGesture(string a_eventName, string text, float value, Form sender)
	CHIM_Functions.vrGesture(a_eventName)
endEvent

; A new game: SkyUI runs this once, from OnInit and before it listens for the menu manager, so the
; name set here is the one the menu is first registered under.
event OnConfigInit()
	if ModName == ""
		ModName = MOD_NAME
	endif
	SetPages()
endEvent

; SkyUI's manager sends this every few seconds; the base script registers the menu on the first one
; and ignores the rest. Saves made with the earlier placeholder ran OnConfigInit without a name, so
; the manager may hold this menu under the empty name and hands that entry back on every later
; registration. Only then is this menu's own entry removed and registered again under MOD_NAME;
; other mods' menus are left as they are. A menu that already has a name is left alone.
event OnConfigManagerReady(string a_eventName, string a_strArg, float a_numArg, Form a_sender)
	if ModName == ""
		SKI_ConfigManager manager = a_sender as SKI_ConfigManager
		if manager == none
			return
		endif
		; -2 means the manager is busy; its next ready event tries again.
		if manager.UnregisterMod(self) == -2
			return
		endif
		ModName = MOD_NAME
		; Forgets the manager the unnamed entry was made with, so the base script registers again.
		OnConfigManagerReset(a_eventName, a_strArg, a_numArg, a_sender)
		Debug.Trace("CHIM_MCMConfig: registering again as " + MOD_NAME + "; the earlier registration had no name.")
	endif
	parent.OnConfigManagerReady(a_eventName, a_strArg, a_numArg, a_sender)
endEvent

; Existing saves ran OnConfigInit with the earlier placeholder, which set no pages, and do not run it
; again. Setting the pages each time the menu opens gives every save the same page order.
event OnConfigOpen()
	SetPages()
endEvent

; Builds one page. SkyUI passes "" before a page is chosen, so Controls is the landing page.
event OnPageReset(string a_page)
	helpOptions = new int[48]
	helpTexts = new string[48]
	helpCount = 0
	rowOptions = new int[48]
	rowKinds = new int[48]
	rowSettings = new string[48]
	rowLabels = new string[48]
	rowMin = new float[48]
	rowMax = new float[48]
	rowStep = new float[48]
	rowFormats = new string[48]
	rowZeroTexts = new string[48]
	rowCount = 0
	leftPulse = -1
	rightPulse = -1
	testCaption = -1
	refreshVr = -1
	micPicker = -1
	micRefresh = -1
	micTest = -1
	micReconnect = -1
	micCalibrate = -1
	sendFactionsOption = -1
	exportVoicesOption = -1
	initializeOption = -1
	pageGeneration += 1
	SetCursorFillMode(TOP_TO_BOTTOM)

	if CHIM_Functions.getChimVersion() == ""
		; Native getters are missing, so every value would be a default and not the real setting.
		AddHeaderOption("CHIM")
		AddHelp(AddTextOption("CHIM Plugin", "Not loaded", OPTION_FLAG_DISABLED), "The CHIM plugin did not load. Check that SKSE and CHIM are installed.")
	elseif a_page == "" || a_page == PAGE_CONTROLS
		ShowControls()
	elseif a_page == PAGE_VOICE
		ShowVoice()
	elseif a_page == PAGE_DIALOGUE
		ShowDialogue()
	elseif a_page == PAGE_WORLD
		ShowWorld()
	elseif a_page == "NPC Activation"
		AddHeaderOption("NPC Types")
		AddNpcMode("Humanoids", "Npcs.Humanoids", NpcModeHelp("People of every race."))
		AddNpcMode("Followers And Teammates", "Npcs.Followers", NpcModeHelp("Your followers. This wins over every other type."))
		AddNpcMode("Undead", "Npcs.Undead", NpcModeHelp("Draugr, skeletons and other undead creatures. Vampires and ghosts of people count as Humanoids."))
		AddNpcMode("Daedra", "Npcs.Daedra", NpcModeHelp(""))
		AddNpcMode("Dragons", "Npcs.Dragons", NpcModeHelp(""))
		AddNpcMode("Dwarven Automatons", "Npcs.Automatons", NpcModeHelp(""))
		AddNpcMode("Other Creatures", "Npcs.Creatures", NpcModeHelp("Giants, Falmer, hagravens, spriggans and other creatures."))
		AddNpcMode("Animals And Wildlife", "Npcs.Wildlife", NpcModeHelp(""))
		AddNpcMode("Pets And Mounts", "Npcs.Pets", NpcModeHelp("Horses, dogs, farm animals and named animals."))
		AddNpcMode("Children", "Npcs.Children", NpcModeHelp(""))
		SetCursorPosition(1)
		AddHeaderOption("Restrictions")
		AddNpcMode("Guards", "Npcs.Guards", "Makes guards stricter than their NPC type. Auto: guards follow their type. Manual: AI stays off until you use the Activate NPC key. Off: CHIM ignores them.")
		AddFlag("Named/Unique Only", "Npcs.NamedOnly", "Only named NPCs are added by themselves. Generic NPCs, such as bandits, are skipped, but the Activate NPC key still works on them.")
	elseif a_page == "VR Controls"
		ShowVrControls()
	elseif a_page == "VR Interface"
		ShowVrInterface()
	elseif a_page == "VR Status"
		ShowVrStatus()
	elseif a_page == PAGE_STATUS
		ShowStatus()
	endif
endEvent

; Shows the help text recorded for the highlighted option.
event OnOptionHighlight(int a_option)
	int i = 0
	while i < helpCount
		if helpOptions[i] == a_option
			SetInfoText(helpTexts[i])
			return
		endif
		i += 1
	endWhile
endEvent

; A key option got a new key from SkyUI's key dialog, or the unmap button (-1).
event OnOptionKeyMapChange(int a_option, int a_keyCode, string a_conflictControl, string a_conflictName)
	int row = RowOf(a_option, ROW_KEY)
	if row >= 0
		RequestKey(row, a_keyCode, a_conflictControl, a_conflictName)
	endif
endEvent

; Default restores the built-in value of any setting row.
event OnOptionDefault(int a_option)
	int row = RowOf(a_option, 0)
	if row < 0
		return
	endif
	int kind = rowKinds[row]
	string setting = rowSettings[row]
	if kind == ROW_KEY
		int defaultCode = CHIM_Functions.getConfigKeyDefault(setting)
		if defaultCode < 0
			return
		endif
		string conflictControl = ""
		if defaultCode > 0
			conflictControl = Input.GetMappedControl(defaultCode)
		endif
		RequestKey(row, defaultCode, conflictControl, "")
	elseif kind == ROW_FLAG
		SaveFlag(a_option, setting, CHIM_Functions.getConfigFlagDefault(setting))
	elseif kind == ROW_NUMBER
		float defaultValue = CHIM_Functions.getConfigNumberDefault(setting)
		if defaultValue >= 0.0
			SaveNumber(a_option, row, defaultValue)
		endif
	elseif kind == ROW_MENU && setting == "VR.TargetMode"
		SaveTargetMode(a_option, 0)
	elseif kind == ROW_MENU
		SaveNpcMode(a_option, setting, CHIM_Functions.getConfigNumberDefault(setting) as int)
	endif
endEvent

; Selecting an on/off setting switches it and saves it to chim.ini for the next game start.
event OnOptionSelect(int a_option)
	if refreshVr >= 0
		if a_option == refreshVr
			ForcePageReset()
		elseif a_option == testCaption
			SetTextOptionValue(a_option, CHIM_Functions.vrStatus(12))
		elseif a_option == leftPulse
			SetTextOptionValue(a_option, CHIM_Functions.vrStatus(10))
		elseif a_option == rightPulse
			SetTextOptionValue(a_option, CHIM_Functions.vrStatus(11))
		elseif a_option == micTest
			TestMicrophone()
		endif
		return
	endif
	if micPicker >= 0
		if a_option == micRefresh || a_option == micReconnect
			if a_option == micReconnect
				CHIM_Functions.microphoneSetup("reconnect")
			endif
			RefreshMicrophones()
			return
		elseif a_option == micTest
			TestMicrophone()
			return
		elseif a_option == micCalibrate
			calibrateOnClose = !calibrateOnClose
			SetTextOptionValue(micCalibrate, StatusText(calibrateOnClose, "On close", "Start"))
			return
		endif
	endif
	if a_option == initializeOption && initializeOption >= 0
		if ShowMessage("Initialize CHIM?\n\nSends your locations, factions and missing voice samples, then builds the map of this world. It continues after you close this menu.", true, "$Yes", "$No")
			ShowMessage(CHIM_Functions.startInitialize(), false)
		endif
		return
	endif
	if a_option == exportVoicesOption && exportVoicesOption >= 0
		if ShowMessage("Send game voice samples to your CHIM server?\n\nThe export continues after you close this menu.", true, "$Yes", "$No")
			ShowMessage(CHIM_Functions.startVoiceExport(), false)
		endif
		return
	endif
	if a_option == sendFactionsOption && sendFactionsOption >= 0
		SendAllFactions(a_option)
		return
	endif
	int row = RowOf(a_option, ROW_FLAG)
	if row >= 0
		SaveFlag(a_option, rowSettings[row], !CHIM_Functions.getConfigFlag(rowSettings[row]))
	endif
endEvent

; Opens a number's slider at its current value, with its built-in value as the dialog's default. The
; range grows to take in a chim.ini value outside it, so opening the slider never changes the value.
event OnOptionSliderOpen(int a_option)
	int row = RowOf(a_option, ROW_NUMBER)
	if row < 0
		return
	endif
	float value = CHIM_Functions.getConfigNumber(rowSettings[row])
	float defaultValue = CHIM_Functions.getConfigNumberDefault(rowSettings[row])
	float low = rowMin[row]
	float high = rowMax[row]
	if value < low
		low = value
	endif
	if value > high
		high = value
	endif
	SetSliderDialogStartValue(value)
	SetSliderDialogDefaultValue(defaultValue)
	SetSliderDialogRange(low, high)
	SetSliderDialogInterval(rowStep[row])
endEvent

event OnOptionSliderAccept(int a_option, float a_value)
	int row = RowOf(a_option, ROW_NUMBER)
	if row >= 0
		SaveNumber(a_option, row, a_value)
	endif
endEvent

event OnOptionMenuOpen(int a_option)
	if micPicker >= 0 && a_option == micPicker
		SetMenuDialogOptions(CHIM_Functions.microphoneChoices())
		SetMenuDialogStartIndex(0)
		SetMenuDialogDefaultIndex(0)
		return
	endif
	int row = RowOf(a_option, ROW_MENU)
	if row < 0
		return
	endif
	if rowSettings[row] == "VR.TargetMode"
		SetMenuDialogOptions(VoiceTargets())
		SetMenuDialogStartIndex(CHIM_Functions.getConfigNumber("VR.TargetMode") as int)
		SetMenuDialogDefaultIndex(0)
		return
	else
		SetMenuDialogOptions(NpcModes())
		SetMenuDialogStartIndex(CHIM_Functions.getConfigNumber(rowSettings[row]) as int)
		SetMenuDialogDefaultIndex(CHIM_Functions.getConfigNumberDefault(rowSettings[row]) as int)
	endif
endEvent

event OnOptionMenuAccept(int a_option, int a_index)
	if micPicker >= 0 && a_option == micPicker
		string result = CHIM_Functions.microphoneSetup("select", a_index)
		if result == "Could not save microphone" || result == "Refresh devices"
			ShowMessage(result, false)
		endif
		RefreshMicrophones()
		return
	endif
	int row = RowOf(a_option, ROW_MENU)
	if row >= 0 && rowSettings[row] == "VR.TargetMode"
		SaveTargetMode(a_option, a_index)
		return
	elseif row >= 0
		SaveNpcMode(a_option, rowSettings[row], a_index)
	endif
endEvent

; Lets SkyUI warn other mods' menus about a key CHIM uses.
string function GetCustomControl(int a_keyCode)
	return KeyOwner(a_keyCode, "")
endFunction

; Page order: Controls first, then NPC Activation just above Status; VR pages last.
function SetPages()
	if CHIM_Functions.isDependencyLoaded("VR")
		Pages = new string[9]
		Pages[6] = "VR Controls"
		Pages[7] = "VR Interface"
		Pages[8] = "VR Status"
	else
		Pages = new string[6]
	endif
	Pages[0] = PAGE_CONTROLS
	Pages[1] = PAGE_VOICE
	Pages[2] = PAGE_DIALOGUE
	Pages[3] = PAGE_WORLD
	Pages[4] = "NPC Activation"
	Pages[5] = PAGE_STATUS
endFunction

; VR-only bindings and feedback settings.
function ShowVrControls()
	AddHeaderOption("Conversation")
	AddKey("Cancel Reply", "VR.CancelReplyKey", "Stops your recording, or cancels the current reply.")
	AddFlag("Controller Haptics", "VR.Haptics", "Vibrates the controller when you talk, mute, confirm or hand over an item.")
	AddNumber("Haptic Strength", "VR.Strength", 0.0, 100.0, 1.0, "{0}", "", "How long each vibration lasts. 0 turns vibration off.")
	AddNumber("Haptic Hand", "VR.HapticHand", 0.0, 2.0, 1.0, "{0}", "", "Which controller vibrates: 0 automatic, 1 right, 2 left. Handing over an item always uses the hand holding it.")
	AddFlag("Left Hand Dominant", "VR.LeftHanded", "Turn on if you are left-handed. CHIM then uses your left hand when it cannot tell which hand you used.")
	AddFlag("Show Conversation Target", "VR.ShowTarget", "Briefly shows who will hear you when you start talking.")
	string[] targets = VoiceTargets()
	int targetOption = AddMenuOption("Conversation Target", targets[CHIM_Functions.getConfigNumber("VR.TargetMode") as int])
	AddRow(targetOption, ROW_MENU, "VR.TargetMode", "Conversation Target")
	AddHelp(targetOption, "Who hears you. Automatic: the NPC you point at with your main hand, or else the one you look at. Headset: the NPC you look at. Right Hand or Left Hand: the NPC you point at. Conversation Focus: the last NPC you spoke to, even when you look away.")
	AddFlag("Head Gestures", "VR.HeadGestures", "After an NPC answers, look at them and nod or shake your head twice to answer without speaking. Experimental.")
	AddFlag("Wave To Greet", "VR.Wave", "Look at a nearby NPC and wave an empty hand twice to greet them. Needs HIGGS. Experimental.")
	AddFlag("VRIK Gestures", "VR.Gestures", "Adds CHIM actions to VRIK, so you can bind them to VRIK gestures.")
endFunction

; Headset presentation preferences.
function ShowVrInterface()
	AddHeaderOption("Wrist")
	AddNumber("Wrist Display", "VR.WristMode", 0.0, 2.0, 1.0, "{0}", "", "Shows CHIM info on your wrist: 0 off, 1 when you look at it, 2 always.")
	AddNumber("Display Hand", "VR.WristHand", 0.0, 2.0, 1.0, "{0}", "", "Which wrist shows it: 0 your off hand, 1 right, 2 left.")
	AddHeaderOption("Subtitles")
	AddFlag("Directional Subtitles", "VR.Directional", "Adds the speaker's name and direction to subtitles of normal game dialogue.")
	AddFlag("Speaker Names", "VR.CaptionNames", "Shows who is speaking. Turn off if another subtitle mod already shows names.")
	AddFlag("Direction Indicators", "VR.CaptionArrows", "Starts each subtitle with where the speaker is: left, right or behind.")
	AddNumber("Maximum Captions", "VR.CaptionLimit", 1.0, 8.0, 1.0, "{0}", "", "Most CHIM subtitles shown at once.")
endFunction

; Status labels distinguish installation from runtime capability and player-confirmed feedback.
function ShowVrStatus()
	int generation = pageGeneration
	ScanMicrophones()
	if generation != pageGeneration
		return
	endif
	AddHeaderOption("Game")
	AddStatus("Skyrim VR", CHIM_Functions.vrStatus(0), "Your Skyrim VR version.")
	AddStatus("CHIM", CHIM_Functions.getChimVersion(), "The CHIM plugin version you are running.")
	AddStatus("Server", StatusText(CHIM_Functions.isServerConnected(), "Connected", "Offline"), "Whether CHIM can reach your server. If Offline, check the server address in CHIM Settings.")
	AddStatus("VR Address Library", CHIM_Functions.vrStatus(13), "Whether VR Address Library is installed. CHIM needs it in VR.")
	AddStatus("Input Tracking", CHIM_Functions.vrStatus(1), "How CHIM reads your controls. Fallback is normal when another mod uses the main method; CHIM still works.")
	AddHeaderOption("Integrations")
	AddStatus("VRIK", CHIM_Functions.vrStatus(2), "Whether VRIK is found. Bind CHIM gestures in VRIK to use them.")
	AddStatus("HIGGS", CHIM_Functions.vrStatus(3), "Whether HIGGS is found. Hand features such as Wave To Greet need it.")
	AddStatus("Spell Wheel VR", CHIM_Functions.vrStatus(4), "Whether Spell Wheel VR is found. To use it with CHIM, install the CHIM preset and turn on menu orbs.")
	AddStatus("Magelight UI", CHIM_Functions.vrStatus(5), "Whether Magelight UI is found and supports VR.")
	AddStatus("Controllers", CHIM_Functions.vrStatus(6), "Your controllers. Use the pulse tests below to check vibration.")
	SetCursorPosition(1)
	AddHeaderOption("Voice")
	AddStatus("Microphone", CHIM_Functions.microphoneSetup("device"), "The microphone CHIM uses. Change or test it on the Voice & Audio page.")
	AddStatus("Open Mic", CHIM_Functions.microphoneSetup("status"), "Whether open mic is on, muted or listening. Use Calibrate Open Mic or Reconnect Microphone on the Voice & Audio page.")
	AddStatus("Recognition", CHIM_Functions.microphoneSetup("recognition"), "The open mic settings your server last reported.")
	AddStatus("Playback", CHIM_Functions.vrStatus(7), "Whether CHIM's voice playback started. Listen to a reply to be sure.")
	AddHeaderOption("Conversation")
	AddStatus("Targeting", CHIM_Functions.vrStatus(9), "How CHIM picks who hears you. Change it with Conversation Target on the VR Controls page.")
	AddStatus("Listener", CHIM_Functions.vrStatus(8), "Who would hear you if you spoke now.")
	AddHeaderOption("Tests")
	leftPulse = AddTextOption("Left Controller", "Pulse")
	AddHelp(leftPulse, "Vibrates this controller once.")
	rightPulse = AddTextOption("Right Controller", "Pulse")
	AddHelp(rightPulse, "Vibrates this controller once.")
	micTest = AddTextOption("Test Microphone", "Start")
	AddHelp(micTest, "Speak for five seconds to see your microphone level. Nothing is sent.")
	testCaption = AddTextOption("Test Subtitles", "Preview")
	AddHelp(testCaption, "Shows a sample subtitle after you close this menu.")
	refreshVr = AddTextOption("Refresh Status", "Refresh")
	AddHelp(refreshVr, "Checks everything on this page again.")
endFunction

; Bind ordinary controls on all runtimes.
function ShowControls()
	AddHeaderOption("Chat & Tools")
	AddKey("CHIM Menu", "Menu.ToggleKey", "Opens and closes the CHIM menu.")
	AddKey("Chat", "Chat.ToggleKey", "Opens the chat window, where you type to NPCs.")
	AddKey("Context Window", "Chat.ContextKey", "Shows or hides the Recent Context window: the last lines of the conversation.")
	AddKey("Push-to-Talk", "Voice.PushToTalkKey", "Hold and speak to talk to the NPC you look at, or the nearest one.")
	AddKey("Open Mic", "Voice.OpenMicKey", "Press to mute or unmute open mic. Hold to calibrate it. Open mic must also be on in your server settings. To turn open mic off, unbind this key and restart the game.")
	AddKey("Soulgaze", "Soulgaze.Key", "Shows your screen to a nearby NPC so they can comment on it. Needs vision set up on your server. Unbind it to turn Soulgaze off.")
	AddFlag("Soulgaze Gestures", "Soulgaze.Gestures", "Tap: remember how this place looks. Double-tap: remember how the NPC you look at looks, and take their portrait. Hold: the NPC comments. Off: every press makes the NPC comment.")
	AddFlag("Automatic NPC Portraits", "Vision.AutoPortraits", "Takes portraits of NPCs who have none, at most one every 15 seconds. Needs Phantasm. Turn off if the game stutters in crowds. Not in VR.")

	SetCursorPosition(1)
	AddHeaderOption("NPC Controls")
	AddKey("Activate NPC", "Npcs.ActivateKey", "Turns AI on or off for the NPC you look at.")
	AddKey("Release CHIM Orders", "Npcs.ResetKey", "Ends every CHIM order and Background Life task on the NPC you look at, so they go back to their normal routine.")
	AddKey("Interact", "Interact.Key", "Opens Interact for what you look at, like the Interact power.")
	AddKey("Configure CHIM NPC", "Npcs.EditKey", "Opens the NPC editor for the NPC you look at, or the last one you spoke to. Change their bio, voice and settings there.")
endFunction

; How AI voice lines are played and recorded.
function ShowVoice()
	AddHeaderOption("Playback")
	AddNumber("Main Volume", "Audio.Volume", 0.0, 200.0, 5.0, "{0}%", "", "Volume of all AI voices.")
	AddNumber("Head Voice Volume", "Audio.HeadVoiceVolume", 0.0, 200.0, 5.0, "{0}%", "", "Volume of the narrator and your own voice, on top of Main Volume.")
	AddFlag("Directional Audio", "Audio.Spatial", "Plays each voice from where the speaker stands. Off plays every voice from the centre.")
	AddNumber("Interior Playback Dropoff", "Audio.InteriorPlaybackDropoff", 25.0, 200.0, 1.0, "{0}%", "", "How fast NPC voices get quieter with distance indoors. Higher is faster. Needs Directional Audio.")
	AddNumber("Exterior Playback Dropoff", "Audio.ExteriorPlaybackDropoff", 25.0, 200.0, 1.0, "{0}%", "", "How fast NPC voices get quieter with distance outdoors. Higher is faster. Needs Directional Audio.")
	AddFlag("Lower Music During Speech", "Audio.DuckMusic", "Turns the music down while an NPC speaks or a bard sings.")
	AddFlag("Muffle Obstructed Voices", "Audio.Muffle", "Muffles NPC voices out of sight or underwater. Needs Directional Audio.")
	AddFlag("Pause In Menus", "Audio.PauseWithMenus", "Pauses NPC speech while a menu pauses the game.")
	if CHIM_Functions.isDependencyLoaded("VR")
		; Wait only for the device list. No microphone is opened by this request.
		int micGeneration = pageGeneration
		ScanMicrophones()
		if micGeneration != pageGeneration || !UI.IsMenuOpen("Journal Menu")
			return
		endif
		AddHeaderOption("Microphone")
		micPicker = AddMenuOption("Voice Input", CHIM_Functions.microphoneSetup("device"))
		AddHelp(micPicker, "The microphone for push-to-talk. Open mic uses it too, unless you picked another one in CHIM Settings.")
		micOpen = AddTextOption("Open Mic Device", CHIM_Functions.microphoneSetup("open"), OPTION_FLAG_DISABLED)
		AddHelp(micOpen, "The microphone open mic listens with. Change it in CHIM Settings.")
		micStatus = AddTextOption("Open Mic Status", CHIM_Functions.microphoneSetup("status"), OPTION_FLAG_DISABLED)
		AddHelp(micStatus, "Whether open mic is on, muted or listening.")
		micRefresh = AddTextOption("Refresh Devices", "Scan")
		AddHelp(micRefresh, "Looks for microphones you plugged in.")
		micTest = AddTextOption("Test Microphone", "Start")
		AddHelp(micTest, "Speak for five seconds to see your microphone level. Nothing is sent.")
		micReconnect = AddTextOption("Reconnect Microphone", "Retry")
		AddHelp(micReconnect, "Restarts the microphone if it stopped working.")
		micCalibrate = AddTextOption("Calibrate Open Mic", StatusText(calibrateOnClose, "On close", "Start"))
		AddHelp(micCalibrate, "Calibrates open mic when you close this menu. Open mic must be on and unmuted.")
	endif

	SetCursorPosition(1)
	AddHeaderOption("Voice & Face")
	AddNumber("Max Recording Time", "Voice.MaxSeconds", 1.0, 30.0, 0.5, "{1} s", "", "Longest push-to-talk recording. Hold the key longer and the recording is thrown away.")
	AddNumber("Lip-Sync Intensity", "LipSync.Intensity", 0.0, 5.0, 0.1, "{1}", "", "How much NPC mouths move while they speak.")
	AddFlag("Better Facial Animations", "LipSync.BetterFacialAnimations", "Lets the Better Facial Animations mod move NPC faces, if you have it.")
	AddFlag("DCMF Emotions", "LipSync.DCMFEmotions", "Shows the emotion of each NPC line on their face through the DCMF mod. Needs DCMF. Not in VR.")
endFunction

; Let the existing listener finish its scan without blocking the game thread.
function RefreshMicrophones()
	int generation = pageGeneration
	ScanMicrophones()
	if generation == pageGeneration && UI.IsMenuOpen("Journal Menu")
		SetMenuOptionValue(micPicker, CHIM_Functions.microphoneSetup("device"))
		SetTextOptionValue(micOpen, CHIM_Functions.microphoneSetup("open"))
		SetTextOptionValue(micStatus, CHIM_Functions.microphoneSetup("status"))
	endif
endFunction

; Enumeration runs on the listener thread even when open mic is disabled.
function ScanMicrophones()
	CHIM_Functions.microphoneSetup("refresh")
	int tries = 0
	while tries < 20 && CHIM_Functions.microphoneSetup("scan") == "Scanning"
		Utility.WaitMenuMode(0.1)
		tries += 1
	endWhile
endFunction

; A bounded meter, with a separate native timeout if the menu disappears.
function TestMicrophone()
	int generation = pageGeneration
	string result = CHIM_Functions.microphoneSetup("test")
	if result != "Testing"
		ShowMessage(result, false)
		return
	endif
	int ticks = 0
	while ticks < 25 && generation == pageGeneration && UI.IsMenuOpen("Journal Menu")
		SetTextOptionValue(micTest, CHIM_Functions.microphoneSetup("level"))
		Utility.WaitMenuMode(0.2)
		ticks += 1
	endWhile
	CHIM_Functions.microphoneSetup("stop")
	if generation == pageGeneration && UI.IsMenuOpen("Journal Menu")
		SetTextOptionValue(micTest, "Start")
	endif
endFunction

; Leave the menu before calibration so the player can see the instructions.
event OnConfigClose()
	if calibrateOnClose
		calibrateOnClose = false
		CHIM_Functions.microphoneSetup("calibrate")
	endif
endEvent

function ShowDialogue()
	AddHeaderOption("Scenes")
	AddFlag("Scene Safety", "Dialogue.SceneSafety", "CHIM waits while an NPC is in a game scene or normal dialogue with you, so it never cuts them off. Leave on unless NPCs stay silent too long.")
	AddHeaderOption("HUD")
	AddFlag("Background Subtitles", "Dialogue.BackgroundSubtitles", "Shows Skyrim subtitles for nearby NPC-to-NPC conversations when nobody in your conversation is speaking. Applies at once.")
	AddFlag("Recent Context At Startup", "Chat.ShowRecentContext", "Shows the Recent Context window when the game starts. The CHIM menu and the Context Window key still show or hide it.")
	AddFlag("Info HUD At Startup", "Menu.ShowInfoHud", "Shows the Info HUD when the game starts: your target, server link, voice, open mic, AI mode and profile. The CHIM menu still turns it on or off.")
	if !CHIM_Functions.isDependencyLoaded("VR")
		AddNumber("Menu Scale", "Menu.UiScale", 100.0, 200.0, 10.0, "{0}%", "", "Makes every CHIM window bigger. Raise it if the text is too small.")
	endif
endFunction

; Distances that decide which NPCs CHIM sees and hears, and the Sit companion order.
function ShowWorld()
	AddHeaderOption("Ranges")
	AddNumber("NPC Discovery Range", "Npcs.AddDistance", 0.0, 16384.0, 256.0, "{0} units", "No limit", "NPCs join CHIM once they are this close. No limit adds every loaded NPC at once. About 70 units is 1 metre.")
	AddNumber("Hearing Range", "Context.ListenDistance", 256.0, 16384.0, 128.0, "{0} units", "", "How far NPCs hear what you and others say or do. Chatter farther away is ignored. About 70 units is 1 metre.")
	AddNumber("Nearby NPC Range", "Context.NearbyDistance", 512.0, 32768.0, 256.0, "{0} units", "", "NPCs and creatures this close are known when you talk, so you can mention them by name.")
	AddFlag("Perception", "Perception.Enabled", "Lets NPCs react to what they see. Also turn on NPC perception in your server settings.")

	SetCursorPosition(1)
	AddHeaderOption("Seats")
	AddNumber("Seat Search Range", "Seat.SearchRadius", 100.0, 8100.0, 100.0, "{0} units", "", "How far from you CHIM looks for a seat when you ask an NPC to sit.")
	AddNumber("Seat Duration", "Seat.DurationGameHours", 0.5, 72.0, 0.5, "{1} game hours", "", "How many game hours an NPC stays seated.")
endFunction

; The plugin's state when the page opened, and the server catalog exports.
function ShowStatus()
	AddHeaderOption("Plugin & Server")
	AddStatus("CHIM Plugin", CHIM_Functions.getChimVersion(), "The CHIM plugin version you are running.")
	AddStatus("Server", StatusText(CHIM_Functions.isServerConnected(), "Connected", "Not connected"), "Whether CHIM is connected to your server. If not, check that the server is running and its address in CHIM Settings.")

	AddHeaderOption("Send Game Data")
	int[] progress = CHIM_Functions.getFactionExportProgress()
	initializeOption = AddTextOption("Initialize CHIM", "Start")
	AddHelp(initializeOption, "Sends your locations, factions and missing voice samples to the server, then builds the map of this world. Use it outdoors. It runs by itself when your load order changes.")
	exportVoicesOption = AddTextOption("Export Game Voices", "Send")
	AddHelp(exportVoicesOption, "Sends a sample of each game voice to your server. Then set up AI voices from them in TTS Studio.")
	sendFactionsOption = AddTextOption("Send All Factions", StatusText(progress.Length == 6 && progress[0] == 1, "Running", "Send"))
	AddHelp(sendFactionsOption, "Sends every faction in your load order to the server. It runs by itself for each new load order. Use it after adding faction mods mid-game, and stay on this page until it finishes.")
endFunction

; Send All Factions: starts chim.dll's faction export and waits on this page, showing the progress on the
; option, until it ends; then shows the result. Leaving the page or the menu stops only the waiting: the
; export goes on, and chim.dll notifies its end.
function SendAllFactions(int a_option)
	if !ShowMessage("Send every faction of your load order to the server?\n\nThis takes up to a minute. Stay on this page until the final message.", true, "$Yes", "$No")
		return
	endif
	int generation = pageGeneration
	CHIM_Functions.startFactionExport()
	int[] progress = CHIM_Functions.getFactionExportProgress()
	float waited = 0.0
	while progress.Length == 6 && progress[0] == 1 && waited < MAX_FACTION_WAIT
		if generation != pageGeneration || !UI.IsMenuOpen("Journal Menu")
			return
		endif
		SetTextOptionValue(a_option, progress[2] + " / " + progress[1])
		Utility.WaitMenuMode(0.5)
		waited += 0.5
		progress = CHIM_Functions.getFactionExportProgress()
	endWhile
	if generation != pageGeneration || !UI.IsMenuOpen("Journal Menu")
		return
	endif
	if progress.Length != 6
		SetTextOptionValue(a_option, "Send")
		ShowMessage("chim.dll did not report the export. Check chim.log.", false)
	elseif progress[0] == 1
		SetTextOptionValue(a_option, "Running")
		ShowMessage("Still sending (" + progress[2] + " of " + progress[1] + " factions). It goes on in the background, and a notification reports the end.", false)
	else
		SetTextOptionValue(a_option, StatusText(progress[5] == 1, "Done", "Failed"))
		ShowMessage(CHIM_Functions.getFactionExportMessage(), false)
	endif
endFunction

; A status row: read-only, since it is not a setting, and checked once, when the page opened.
function AddStatus(string a_label, string a_value, string a_help)
	AddHelp(AddTextOption(a_label, a_value, OPTION_FLAG_DISABLED), a_help)
endFunction

; Records a setting row of the current page and returns its index, or -1 when the page is full.
int function AddRow(int a_option, int a_kind, string a_setting, string a_label)
	if rowCount >= MAX_PAGE_OPTIONS
		Debug.Trace("CHIM_MCMConfig: more than " + MAX_PAGE_OPTIONS + " setting rows on one page; " + a_setting + " cannot be changed.")
		return -1
	endif
	rowOptions[rowCount] = a_option
	rowKinds[rowCount] = a_kind
	rowSettings[rowCount] = a_setting
	rowLabels[rowCount] = a_label
	rowCount += 1
	return rowCount - 1
endFunction

; Index of a_option among the setting rows of this page, or -1. a_kind 0 matches any kind.
int function RowOf(int a_option, int a_kind)
	int i = 0
	while i < rowCount
		if rowOptions[i] == a_option
			if a_kind == 0 || rowKinds[i] == a_kind
				return i
			endif
			return -1
		endif
		i += 1
	endWhile
	return -1
endFunction

; A key setting the player can change: its key, or none when it is unbound. The unmap button unbinds it.
function AddKey(string a_label, string a_setting, string a_help)
	int keyCode = CHIM_Functions.getConfigNumber(a_setting) as int
	if keyCode <= 0
		keyCode = -1
	endif
	int option = AddKeyMapOption(a_label, keyCode, OPTION_FLAG_WITH_UNMAP)
	AddRow(option, ROW_KEY, a_setting, a_label)
	AddHelp(option, a_help)
endFunction

; Label of the CHIM key that has a_keyCode, other than a_except (a chim.ini name), or "".
string function KeyOwner(int a_keyCode, string a_except)
	if a_keyCode <= 0
		return ""
	endif
	string[] settings = new string[11]
	string[] labels = new string[11]
	settings[0] = "Menu.ToggleKey"
	labels[0] = "CHIM Menu"
	settings[1] = "Chat.ToggleKey"
	labels[1] = "Chat"
	settings[2] = "Chat.ContextKey"
	labels[2] = "Context Window"
	settings[3] = "Voice.PushToTalkKey"
	labels[3] = "Push-to-Talk"
	settings[4] = "Voice.OpenMicKey"
	labels[4] = "Open Mic"
	settings[5] = "Soulgaze.Key"
	labels[5] = "Soulgaze"
	settings[6] = "Npcs.ActivateKey"
	labels[6] = "Activate NPC"
	settings[7] = "Npcs.ResetKey"
	labels[7] = "Release CHIM Orders"
	settings[8] = "Interact.Key"
	labels[8] = "Interact"
	settings[9] = "Npcs.EditKey"
	labels[9] = "Configure CHIM NPC"
	settings[10] = "VR.CancelReplyKey"
	labels[10] = "Cancel Reply"
	int i = 0
	while i < 11
		if settings[i] != a_except && (CHIM_Functions.getConfigNumber(settings[i]) as int) == a_keyCode
			return "CHIM " + labels[i]
		endif
		i += 1
	endWhile
	return ""
endFunction

; Gives key row a_row the code a_keyCode (-1 or 0 unbinds it) after the conflict prompts: another
; CHIM key with that code is unbound once the player agrees; SkyUI's usual prompt covers the game's
; controls and other mods' keys.
function RequestKey(int a_row, int a_keyCode, string a_conflictControl, string a_conflictName)
	string setting = rowSettings[a_row]
	if a_keyCode < 0
		a_keyCode = 0
	endif
	if a_keyCode == (CHIM_Functions.getConfigNumber(setting) as int)
		return
	endif
	if a_keyCode > 0
		string owner = KeyOwner(a_keyCode, setting)
		if owner != ""
			if !ShowMessage("This key is already used by " + owner + ".\n\nUse it for CHIM " + rowLabels[a_row] + " and unbind " + owner + "?", true, "$Yes", "$No")
				return
			endif
		elseif a_conflictControl != "" && a_conflictName != ModName
			string msg
			if a_conflictName != ""
				msg = "This key is already mapped to:\n\"" + a_conflictControl + "\"\n(" + a_conflictName + ")\n\nAre you sure you want to continue?"
			else
				msg = "This key is already mapped to:\n\"" + a_conflictControl + "\"\n\nAre you sure you want to continue?"
			endif
			if !ShowMessage(msg, true, "$Yes", "$No")
				return
			endif
		endif
	endif
	int result = CHIM_Functions.setConfigKey(setting, a_keyCode)
	if result < 0
		ShowMessage("chim.dll refused this key. Check chim.log.", false)
		return
	elseif result == 0
		ShowMessage("The key works now, but chim.ini could not be saved, so it lasts only until you quit.", false)
	endif
	; Redraws the page, so a CHIM key that gave its code away shows as unbound.
	ForcePageReset()
endFunction

; A numeric setting with a slider from a_min to a_max in steps of a_step. When a_zeroText is given, 0
; has that special meaning: the slider's lowest value (0) shows as that text.
function AddNumber(string a_label, string a_setting, float a_min, float a_max, float a_step, string a_format, string a_zeroText, string a_help)
	float value = CHIM_Functions.getConfigNumber(a_setting)
	int option = AddSliderOption(a_label, value, NumberFormat(a_format, a_zeroText, value))
	int row = AddRow(option, ROW_NUMBER, a_setting, a_label)
	if row >= 0
		rowMin[row] = a_min
		rowMax[row] = a_max
		rowStep[row] = a_step
		rowFormats[row] = a_format
		rowZeroTexts[row] = a_zeroText
	endif
	AddHelp(option, a_help)
endFunction

; The slider's display format for a_value: a_zeroText (no number) when a_value is 0 and 0 has a meaning.
string function NumberFormat(string a_format, string a_zeroText, float a_value)
	if a_zeroText != "" && a_value == 0.0
		return a_zeroText
	endif
	return a_format
endFunction

; Saves a number row's new value; chim.dll checks its range and step.
function SaveNumber(int a_option, int a_row, float a_value)
	string setting = rowSettings[a_row]
	int result = CHIM_Functions.setConfigNumber(setting, a_value)
	if result < 0
		ShowMessage("chim.dll refused this value for " + rowLabels[a_row] + ". Check chim.log.", false)
	elseif result == 0
		ShowMessage(NotSavedText(), false)
	endif
	float value = CHIM_Functions.getConfigNumber(setting)
	SetSliderOptionValue(a_option, value, NumberFormat(rowFormats[a_row], rowZeroTexts[a_row], value))
endFunction

; An on/off setting. Selecting it saves the other value to chim.ini, for the next game start.
function AddFlag(string a_label, string a_setting, string a_help)
	int option = AddToggleOption(a_label, CHIM_Functions.getConfigFlag(a_setting))
	AddRow(option, ROW_FLAG, a_setting, a_label)
	AddHelp(option, a_help)
endFunction

function SaveFlag(int a_option, string a_setting, bool a_value)
	if CHIM_Functions.setConfigFlag(a_setting, a_value)
		SetToggleOptionValue(a_option, a_value)
	else
		ShowMessage(NotSavedText(), false)
	endif
endFunction

; Modes are ordered from least to most restrictive.
string[] function NpcModes()
	string[] modes = new string[3]
	modes[0] = "Auto"
	modes[1] = "Manual"
	modes[2] = "Off"
	return modes
endFunction

; Help of an NPC type row: a_types (which NPCs the row covers, or "") and what each mode does.
string function NpcModeHelp(string a_types)
	string help = "Auto: AI is on. Manual: CHIM knows them, but AI stays off until you use the Activate NPC key. Off: CHIM ignores them; the Activate NPC key still works."
	if a_types == ""
		return help
	endif
	return a_types + " " + help
endFunction

; Reuse the numeric settings and defaults shared with the other menu.
function AddNpcMode(string a_label, string a_setting, string a_help)
	string[] modes = NpcModes()
	int option = AddMenuOption(a_label, modes[CHIM_Functions.getConfigNumber(a_setting) as int])
	AddRow(option, ROW_MENU, a_setting, a_label)
	AddHelp(option, a_help)
endFunction

; Update the displayed choice only after the write succeeds.
function SaveNpcMode(int a_option, string a_setting, int a_index)
	string[] modes = NpcModes()
	if a_index >= 0 && a_index < modes.Length
		if CHIM_Functions.setConfigNumber(a_setting, a_index) == 1
			SetMenuOptionValue(a_option, modes[a_index])
		else
			ShowMessage(NotSavedText(), false)
		endif
	endif
endFunction

; Indices match the plugin's VR.TargetMode setting.
string[] function VoiceTargets()
	string[] choices = new string[5]
	choices[0] = "Automatic"
	choices[1] = "Headset"
	choices[2] = "Right Hand"
	choices[3] = "Left Hand"
	choices[4] = "Conversation Focus"
	return choices
endFunction

; Only show a saved target mode.
function SaveTargetMode(int a_option, int a_index)
	string[] choices = VoiceTargets()
	if a_index >= 0 && a_index < choices.Length
		if CHIM_Functions.setConfigNumber("VR.TargetMode", a_index) == 1
			SetMenuOptionValue(a_option, choices[a_index])
		else
			ShowMessage("Could not save the conversation target.", false)
		endif
	endif
endFunction

string function NotSavedText()
	return "CHIM could not save this setting to chim.ini. Check that the file is not read-only."
endFunction

; Picks the text for a live yes/no signal.
string function StatusText(bool a_isOn, string a_onText, string a_offText)
	if a_isOn
		return a_onText
	endif
	return a_offText
endFunction

; Records the help text OnOptionHighlight shows for an option of the current page.
function AddHelp(int a_option, string a_text)
	if helpCount >= MAX_PAGE_OPTIONS
		Debug.Trace("CHIM_MCMConfig: more than " + MAX_PAGE_OPTIONS + " options with help on one page; help skipped.")
		return
	endif
	helpOptions[helpCount] = a_option
	helpTexts[helpCount] = a_text
	helpCount += 1
endFunction
