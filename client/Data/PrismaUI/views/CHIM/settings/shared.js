// Shared DOM, receipt and field helpers for CHIM Settings. Feature scripts register their factories here.
window.ChimSettings = (function () {
    'use strict';

    // A receipt as the plugin writes it: a whole number above 0 as text, never longer than 20 digits.
    var NUMBER_PATTERN = /^[1-9][0-9]{0,19}$/;

    var WEB_NOTE = 'Edit it in the CHIM web settings.';
    var READ_ONLY_NOTE = 'Read-only: this plugin version cannot save settings.';

    // What the two connector choices are called; the full key stays in the tooltip.
    var CONNECTOR_LABELS = {'tts.npc_connector_id': 'NPC Voice', 'vision.connector_id': 'NPC Vision',
        'llm.dialogue_fallback_connector_id': 'Dialogue Fallback', 'bgl.llm_connector_id': 'Background Life Model',
        'stt.connector_id': 'Speech-To-Text Connector', 'player.tts_connector_id': 'Player Text-To-Speech Connector'};
    // Names of global settings whose key alone reads badly, such as the one switch of automatic item descriptions.
    var SETTING_LABELS = {'vision.items.enabled': 'Item Descriptions', 'background_life.runs.interval_minutes': 'Run Every (Minutes)',
        'context.history.ambient': 'Include Ambient Dialogue'};

    // What is said for each way a save can end without being stored for certain.
    var OUTCOME_TEXT = {
        conflict: 'It changed on the server meanwhile. Press Refresh, check the value and save again.',
        refused: 'The server refused this value.',
        not_sent: 'The request was not sent. Press Save to try again.',
        too_large: 'This batch is too large. Shorten or undo some edits, then save again.',
        unknown: 'Not sure the save worked. Press Refresh to check.',
        unreconciled: 'An earlier save was not confirmed. Press Refresh to see the stored value first.',
        unavailable: 'This plugin version cannot save settings.',
        busy: 'Another save was still running. Press Save to try again.',
        invalid: 'The plugin did not accept this change. Press Refresh and try again.'
    };

    // Finds one element of the page by its ID.
    function byId(id) { return document.getElementById(id); }

    // Creates an element with a class and plain text; data is never written as markup.
    function el(tag, className, text) {
        var node = document.createElement(tag);
        if (className) { node.className = className; }
        if (text !== undefined && text !== null) { node.textContent = text; }
        return node;
    }

    // Empties an element before it is drawn again.
    function clear(node) { while (node.firstChild) { node.removeChild(node.firstChild); } }

    // True when left is a later receipt than right; compared as text so large numbers stay exact.
    function isNewer(left, right) {
        return left.length !== right.length ? left.length > right.length : left > right;
    }

    // The receipt after argNumber, as text; '1' after ''.
    function nextNumber(argNumber) {
        var digits = argNumber.split('');
        var index = digits.length - 1;
        while (index >= 0 && digits[index] === '9') { digits[index--] = '0'; }
        if (index < 0) { digits.unshift('1'); } else { digits[index] = String(Number(digits[index]) + 1); }
        return digits.join('');
    }

    // True when two plain values are equal, compared as JSON.
    function same(left, right) { return JSON.stringify(left) === JSON.stringify(right); }

    // Bytes of a text in UTF-8, the unit of the plugin's length limit.
    function byteLength(text) {
        var bytes = 0;
        for (var index = 0; index < text.length; index++) {
            var code = text.charCodeAt(index);
            bytes += code < 0x80 ? 1 : code < 0x800 ? 2 : (code >= 0xD800 && code <= 0xDFFF) ? 2 : 3;
        }
        return bytes;
    }

    // "context.max_events" -> "Max Events"; the full key stays in the tooltip.
    function labelOf(key) {
        if (key === 'bgl.encounter.participate') return 'Combat Participation';
        if (key === 'bgl.encounter.initiate') return 'Initiate Combat';
        if (key === 'bgl.encounter.lethal') return 'Lethal Outcomes';
        if (key === 'bgl.encounter.loot') return 'Loot Encounters';
        if (key === 'memory.middle_term.enabled') return 'Recollections';
        if (key === 'memory.middle_term.llm_connector_id') return 'Recollections Model';
        if (key === 'memory.middle_term.min_memories') return 'New Memories Per Recollections Update';
        if (key === 'memory.middle_term.keep') return 'Recollections Versions Kept Per NPC';
        var text = key.split('.').slice(1).join(' ').replace(/_/g, ' ') || key;
        return humanize(text);
    }

    // Product names written as their makers write them.
    var BRAND_NAMES = {elevenlabs: 'ElevenLabs', openai: 'OpenAI', openrouter: 'OpenRouter', xtts: 'XTTS', pockettts: 'PocketTTS'};

    // A group or card id as a title: "background_life" -> "Background Life", "tts" -> "TTS".
    function humanize(id) {
        var words = String(id).replace(/[_.]+/g, ' ').trim().split(/\s+/);
        return words.map(function (word) {
            var lower = word.toLowerCase();
            if (lower === 'bgl') { return 'Background Life'; }
            if (lower === 'npcs') { return 'NPCs'; }
            if (BRAND_NAMES.hasOwnProperty(lower)) { return BRAND_NAMES[lower]; }
            if (/^(tts|stt|fts|llm|npc|hud|ui|api|ai|mcm|id|url)$/.test(lower)) { return lower.toUpperCase(); }
            return word.charAt(0).toUpperCase() + word.slice(1);
        }).join(' ');
    }

    // The setting of a list with the given key.
    function findSetting(settings, key) {
        return settings.filter(function (setting) { return setting.key === key; })[0];
    }

    return {
        byId, el, clear, isNewer, nextNumber, NUMBER_PATTERN, same, byteLength, findSetting,
        labelOf, humanize, CONNECTOR_LABELS, SETTING_LABELS, WEB_NOTE, READ_ONLY_NOTE, OUTCOME_TEXT
    };
}());
