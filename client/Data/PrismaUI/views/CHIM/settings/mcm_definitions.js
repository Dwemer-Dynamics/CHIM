// The CHIM Mod Configuration Menu layout and keyboard/gamepad mappings shared by its rows.
window.ChimSettings.mcmDefinitions = (function () {
    'use strict';

    // The options of CHIM's page in SkyUI's Mod Configuration Menu (papyrus/Source/CHIM_MCMConfig.psc),
    // with the same pages, labels, ranges and help. The plugin reads and writes each value through the
    // natives the MCM calls, so a change here is checked, saved and applied exactly as one made there:
    // keys apply at once, the rest from the next time the game starts. Each change
    // is sent as soon as it is made; there is no Save button, as in the MCM.

    // The MCM's pages in its order. Each row: kind ("key", "flag", "number", "menu", "address"),
    // label, chim.ini name and help; numbers add the slider range and step, the decimals and unit of
    // the shown value, and the text shown for 0 when 0 has its own meaning.
    var MCM_PAGES = [
        {id: 'controls', label: 'Controls', columns: [
            {title: 'Chat & Tools', rows: [
                {kind: 'key', label: 'CHIM Menu', setting: 'Menu.ToggleKey', help: 'Opens and closes the CHIM menu.'},
                {kind: 'key', label: 'Chat', setting: 'Chat.ToggleKey', help: 'Opens the CHIM chat window.'},
                {kind: 'key', label: 'Recent Context', setting: 'Chat.ContextKey', help: 'Shows or hides the Recent Context viewer.'},
                {kind: 'key', label: 'Push-To-Talk', setting: 'Voice.PushToTalkKey', help: 'Hold to speak to the targeted or nearest NPC.'},
                {kind: 'key', label: 'Open Mic', setting: 'Voice.OpenMicKey', noEnding: true, help: 'Press to mute or unmute; hold to calibrate. Restart after unbinding.'},
                {kind: 'key', label: 'Soulgaze', setting: 'Soulgaze.Key', help: 'Lets NPCs see your screen.'},
                {kind: 'flag', label: 'Soulgaze Gestures', setting: 'Soulgaze.Gestures', help: 'Tap: remember this view. Double-tap: remember your target. Hold: your target comments.'}
            ]},
            {title: 'NPC Controls', rows: [
                {kind: 'key', label: 'Activate NPC', setting: 'Npcs.ActivateKey', help: 'Turns AI on or off for the NPC you target.'},
                {kind: 'key', label: 'Release CHIM Orders', setting: 'Npcs.ResetKey', help: 'Ends CHIM orders and Background Life tasks on your target.'},
                {kind: 'key', label: 'Interact', setting: 'Interact.Key', help: 'Opens Interact on what you target.'},
                {kind: 'key', label: 'Configure CHIM NPC', setting: 'Npcs.EditKey', help: 'Opens the editor for the NPC you target.'}
            ]}
        ]},
        {id: 'voice', label: 'Voice & Audio', columns: [
            {title: 'Playback', rows: [
                {kind: 'number', label: 'Main Volume', setting: 'Audio.Volume', min: 0, max: 200, step: 5, decimals: 0, unit: '%', zero: '', help: 'Volume of every AI voice.'},
                {kind: 'number', label: 'Narrator & Player Volume', setting: 'Audio.HeadVoiceVolume', min: 0, max: 200, step: 5, decimals: 0, unit: '%', zero: '', help: 'Narrator and your lines, added to Main Volume.'},
                {kind: 'flag', label: 'Directional Audio', setting: 'Audio.Spatial', help: 'Plays each voice from the speaker. Off plays it centred.'},
                {kind: 'number', label: 'Interior Playback Dropoff', setting: 'Audio.InteriorPlaybackDropoff', optional: true, min: 25, max: 200, step: 1, decimals: 0, unit: '%', zero: '', help: 'How quickly NPC voices fade with distance indoors. Higher fades faster. Requires Directional Audio.'},
                {kind: 'number', label: 'Exterior Playback Dropoff', setting: 'Audio.ExteriorPlaybackDropoff', optional: true, min: 25, max: 200, step: 1, decimals: 0, unit: '%', zero: '', help: 'How quickly NPC voices fade with distance outdoors. Higher fades faster. Requires Directional Audio.'},
                {kind: 'flag', label: 'Lower Music During Speech', setting: 'Audio.DuckMusic', help: 'Lowers music while NPCs speak or bards sing.'},
                {kind: 'flag', label: 'Muffle Obstructed Voices', setting: 'Audio.Muffle', help: 'Softens NPC voices out of sight or underwater.'},
                {kind: 'flag', label: 'Pause In Menus', setting: 'Audio.PauseWithMenus', help: 'Pauses speech while a menu pauses the game.'}
            ]},
            {title: 'Voice & Face', rows: [
                {kind: 'number', label: 'Max Recording Time', setting: 'Voice.MaxSeconds', min: 1, max: 30, step: 0.5, decimals: 1, unit: ' s', zero: '', help: 'Longer push-to-talk recordings are discarded.'},
                {kind: 'number', label: 'Lip-Sync Intensity', setting: 'LipSync.Intensity', min: 0, max: 5, step: 0.1, decimals: 1, unit: '', zero: '', help: 'Strength of mouth movement while NPCs speak.'},
                {kind: 'flag', label: 'Better Facial Animations', setting: 'LipSync.BetterFacialAnimations', help: 'Lets Better Facial Animations animate faces when installed.'},
                {kind: 'flag', label: 'DCMF Emotions', setting: 'LipSync.DCMFEmotions', help: 'Lets DCMF show NPC emotions. Needs DCMF; not in VR.'}
            ]}
        ]},
        {id: 'dialogue', label: 'Dialogue & HUD', columns: [
            {title: 'Scenes', rows: [
                {kind: 'flag', label: 'Scene Safety', setting: 'Dialogue.SceneSafety', help: 'Leaves NPCs alone during game scenes and vanilla dialogue.'}
            ]},
            {title: 'HUD', rows: [
                {kind: 'flag', label: 'Background Subtitles', setting: 'Dialogue.BackgroundSubtitles', optional: true, live: true, help: 'Shows Skyrim subtitles for nearby NPC-to-NPC conversations when nobody in your conversation is speaking.'},
                {kind: 'flag', label: 'Recent Context At Startup', setting: 'Chat.ShowRecentContext', help: 'Shows the Recent Context viewer when a game loads.'},
                {kind: 'flag', label: 'Info HUD At Startup', setting: 'Menu.ShowInfoHud', help: 'Shows the Info HUD when a game loads.'},
                {kind: 'number', label: 'Menu Scale', setting: 'Menu.UiScale', min: 100, max: 200, step: 10, decimals: 0, unit: '%', zero: '', live: true, help: 'Makes every CHIM window bigger.'}
            ]}
        ]},
        {id: 'activation', label: 'NPC Activation', columns: [
            {title: 'Actor Categories', rows: [
                {kind: 'number', label: 'Humanoids', setting: 'Npcs.Humanoids', min: 0, max: 2, step: 1, optional: true, mode: true, help: ''},
                {kind: 'number', label: 'Followers & Teammates', setting: 'Npcs.Followers', min: 0, max: 2, step: 1, optional: true, mode: true, help: ''},
                {kind: 'number', label: 'Undead', setting: 'Npcs.Undead', min: 0, max: 2, step: 1, optional: true, mode: true, help: ''},
                {kind: 'number', label: 'Daedra', setting: 'Npcs.Daedra', min: 0, max: 2, step: 1, optional: true, mode: true, help: ''},
                {kind: 'number', label: 'Dragons', setting: 'Npcs.Dragons', min: 0, max: 2, step: 1, optional: true, mode: true, help: ''},
                {kind: 'number', label: 'Dwarven Automatons', setting: 'Npcs.Automatons', min: 0, max: 2, step: 1, optional: true, mode: true, help: ''},
                {kind: 'number', label: 'Other Creatures', setting: 'Npcs.Creatures', min: 0, max: 2, step: 1, optional: true, mode: true, help: ''},
                {kind: 'number', label: 'Animals & Wildlife', setting: 'Npcs.Wildlife', min: 0, max: 2, step: 1, optional: true, mode: true, help: ''},
                {kind: 'number', label: 'Pets & Mounts', setting: 'Npcs.Pets', min: 0, max: 2, step: 1, optional: true, mode: true, help: ''},
                {kind: 'number', label: 'Children', setting: 'Npcs.Children', min: 0, max: 2, step: 1, optional: true, mode: true, help: ''},
            ]},
            {title: 'Restrictions', rows: [
                {kind: 'number', label: 'Guards', setting: 'Npcs.Guards', min: 0, max: 2, step: 1, optional: true, mode: true, help: 'Off skips them even when their category is on.'},
                {kind: 'flag', label: 'Named NPCs Only', setting: 'Npcs.NamedOnly', optional: true, help: 'Skips generic unnamed NPCs.'}
            ]}
        ]},
        {id: 'world', label: 'NPCs & World', columns: [
            // Ranges stay stored in game units; metres: true shows them in metres (about 70 units each).
            {title: 'Ranges', rows: [
                {kind: 'number', label: 'NPC Discovery Range', setting: 'Npcs.AddDistance', min: 0, max: 16384, step: 256, metres: true, zero: 'No limit', help: 'NPCs join CHIM once this close. No limit adds every loaded NPC.'},
                {kind: 'number', label: 'Hearing Range', setting: 'Context.ListenDistance', min: 256, max: 16384, step: 128, metres: true, zero: '', help: 'Ambient dialogue farther than this is ignored.'},
                {kind: 'number', label: 'Nearby NPC Range', setting: 'Context.NearbyDistance', min: 512, max: 32768, step: 256, metres: true, zero: '', help: 'NPCs this close can be mentioned by name.'},
                {kind: 'flag', label: 'Perception', setting: 'Perception.Enabled', optional: true, help: 'Lets NPCs use what they see. Also turn it on in server settings.'}
            ]},
            {title: 'Seats', rows: [
                {kind: 'number', label: 'Seat Search Range', setting: 'Seat.SearchRadius', min: 100, max: 8100, step: 100, metres: true, zero: '', help: 'How far an NPC looks for a seat.'},
                {kind: 'number', label: 'Seat Duration', setting: 'Seat.DurationGameHours', min: 0.5, max: 72, step: 0.5, decimals: 1, unit: ' h', zero: '', help: 'How many game hours a seated NPC stays seated.'}
            ]}
        ]},
        {id: 'status', label: 'Status', columns: [
            {title: 'Plugin', rows: [{kind: 'status'}], extra: [
                {title: 'Factions', rows: [{kind: 'factions'}]}
            ]},
            {title: 'Server Address', rows: [
                {kind: 'address', label: 'Server', setting: 'Connection.ApiUrl', help: 'CHIM defaults to http://127.0.0.1:8100/chim. For a separate server, use its address and port.'},
                {kind: 'address', label: 'Live Updates', setting: 'Connection.SocketUrl', help: 'Leave empty to use the Server address.'}
            ]}
        ]}
    ];

    // DirectX scan codes (the codes chim.ini and SkyUI use) by KeyboardEvent.code.
    var SCAN_CODES = {
        Escape: 1, Digit1: 2, Digit2: 3, Digit3: 4, Digit4: 5, Digit5: 6, Digit6: 7, Digit7: 8, Digit8: 9, Digit9: 10, Digit0: 11,
        Minus: 12, Equal: 13, Backspace: 14, Tab: 15, KeyQ: 16, KeyW: 17, KeyE: 18, KeyR: 19, KeyT: 20, KeyY: 21, KeyU: 22, KeyI: 23,
        KeyO: 24, KeyP: 25, BracketLeft: 26, BracketRight: 27, Enter: 28, ControlLeft: 29, KeyA: 30, KeyS: 31, KeyD: 32, KeyF: 33,
        KeyG: 34, KeyH: 35, KeyJ: 36, KeyK: 37, KeyL: 38, Semicolon: 39, Quote: 40, Backquote: 41, ShiftLeft: 42, Backslash: 43,
        KeyZ: 44, KeyX: 45, KeyC: 46, KeyV: 47, KeyB: 48, KeyN: 49, KeyM: 50, Comma: 51, Period: 52, Slash: 53, ShiftRight: 54,
        NumpadMultiply: 55, AltLeft: 56, Space: 57, CapsLock: 58, F1: 59, F2: 60, F3: 61, F4: 62, F5: 63, F6: 64, F7: 65, F8: 66,
        F9: 67, F10: 68, NumLock: 69, ScrollLock: 70, Numpad7: 71, Numpad8: 72, Numpad9: 73, NumpadSubtract: 74, Numpad4: 75,
        Numpad5: 76, Numpad6: 77, NumpadAdd: 78, Numpad1: 79, Numpad2: 80, Numpad3: 81, Numpad0: 82, NumpadDecimal: 83,
        IntlBackslash: 86, F11: 87, F12: 88, NumpadEnter: 156, ControlRight: 157, NumpadDivide: 181, PrintScreen: 183, AltRight: 184,
        Pause: 197, Home: 199, ArrowUp: 200, PageUp: 201, ArrowLeft: 203, ArrowRight: 205, End: 207, ArrowDown: 208, PageDown: 209,
        Insert: 210, Delete: 211, MetaLeft: 219, MetaRight: 220, ContextMenu: 221
    };
    // The same by Windows virtual-key code, for a browser that leaves KeyboardEvent.code empty. Keys
    // whose left and right sides share one code (Shift, Ctrl, Alt) are taken as the left one.
    var SCAN_CODES_BY_KEY_CODE = {
        8: 14, 9: 15, 13: 28, 16: 42, 17: 29, 18: 56, 19: 197, 20: 58, 27: 1, 32: 57, 33: 201, 34: 209, 35: 207, 36: 199, 37: 203,
        38: 200, 39: 205, 40: 208, 45: 210, 46: 211, 48: 11, 49: 2, 50: 3, 51: 4, 52: 5, 53: 6, 54: 7, 55: 8, 56: 9, 57: 10,
        65: 30, 66: 48, 67: 46, 68: 32, 69: 18, 70: 33, 71: 34, 72: 35, 73: 23, 74: 36, 75: 37, 76: 38, 77: 50, 78: 49, 79: 24,
        80: 25, 81: 16, 82: 19, 83: 31, 84: 20, 85: 22, 86: 47, 87: 17, 88: 45, 89: 21, 90: 44, 91: 219, 92: 220, 93: 221,
        96: 82, 97: 79, 98: 80, 99: 81, 100: 75, 101: 76, 102: 77, 103: 71, 104: 72, 105: 73, 106: 55, 107: 78, 109: 74, 110: 83,
        111: 181, 112: 59, 113: 60, 114: 61, 115: 62, 116: 63, 117: 64, 118: 65, 119: 66, 120: 67, 121: 68, 122: 87, 123: 88,
        144: 69, 145: 70, 186: 39, 187: 13, 188: 51, 189: 12, 190: 52, 191: 53, 192: 41, 219: 26, 220: 43, 221: 27, 222: 40
    };
    // Names of the keys the tab shows, by key code; other codes show as "Key <code>".
    var KEY_NAMES = {
        1: 'Esc', 14: 'Backspace', 15: 'Tab', 28: 'Enter', 29: 'Left Ctrl', 42: 'Left Shift', 54: 'Right Shift', 55: 'Num *',
        56: 'Left Alt', 57: 'Space', 58: 'Caps Lock', 69: 'Num Lock', 70: 'Scroll Lock', 71: 'Num 7', 72: 'Num 8', 73: 'Num 9',
        74: 'Num -', 75: 'Num 4', 76: 'Num 5', 77: 'Num 6', 78: 'Num +', 79: 'Num 1', 80: 'Num 2', 81: 'Num 3', 82: 'Num 0',
        83: 'Num .', 86: '\\ (102nd key)', 156: 'Num Enter', 157: 'Right Ctrl', 181: 'Num /', 183: 'Print Screen', 184: 'Right Alt',
        197: 'Pause', 199: 'Home', 200: 'Up', 201: 'Page Up', 203: 'Left', 205: 'Right', 207: 'End', 208: 'Down', 209: 'Page Down',
        210: 'Insert', 211: 'Delete', 219: 'Left Win', 220: 'Right Win', 221: 'Menu',
        266: 'D-Pad Up', 267: 'D-Pad Down', 268: 'D-Pad Left', 269: 'D-Pad Right', 270: 'Gamepad Start', 271: 'Gamepad Back',
        272: 'Left Stick Click', 273: 'Right Stick Click', 274: 'Left Bumper', 275: 'Right Bumper', 276: 'Gamepad A',
        277: 'Gamepad B', 278: 'Gamepad X', 279: 'Gamepad Y', 280: 'Left Trigger', 281: 'Right Trigger'
    };

    return {MCM_PAGES, SCAN_CODES, SCAN_CODES_BY_KEY_CODE, KEY_NAMES};
}());
