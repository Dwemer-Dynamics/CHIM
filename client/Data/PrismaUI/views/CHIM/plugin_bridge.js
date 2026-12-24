/*
 * window.chimPlugin for a plugin's own in-game page ("ingame_page" in plugin.json). The Plugins window
 * shows the page in a sandboxed frame; this script is the page's only way to reach CHIM. Include it
 * from the page's folder in Data/CHIM/Plugins/<id>/ingame/, for example from ingame/index.html:
 *   <script src="../../../../PrismaUI/views/CHIM/plugin_bridge.js"></script>
 *
 * Every call returns a Promise and acts only for the plugin whose page is shown:
 *   getSettings()             the settings form, as the window draws it: {plugin, sections, connectors}, or null
 *                             when it cannot be read. A secret has no value, only "isSet".
 *   saveSettings(values)      saves {name: value} of the changed settings; null resets one to its default and
 *                             clears a secret. Answers {outcome, error, fields, form}: outcome "saved", "refused"
 *                             (fields holds a message per setting), "unknown", "not_sent", "busy" or "invalid".
 *   callRoute(method, path, {query, body})  calls one of the plugin's own server routes, with the rules of
 *                             CHIM_API.CallRoute. Answers {httpStatus, routeStatus, body}; httpStatus 0 when no
 *                             answer came.
 *   back()                    returns to the plugin list.
 *   close()                   closes the Plugins window.
 * The page's saves, like the window's own, go through the game's connection to the CHIM server.
 */
(function () {
    'use strict';
    var parentWindow = window.parent;
    var waiting = {};
    var nextId = 0;

    window.addEventListener('message', function (event) {
        var message = event.data;
        if (event.source !== parentWindow || !message || message.chimPlugin !== 1 || typeof message.reply !== 'number') { return; }
        var resolve = waiting[message.reply];
        delete waiting[message.reply];
        if (resolve) { resolve(message.answer === undefined ? null : message.answer); }
    });

    // Sends one request to the Plugins window and resolves with its answer.
    function ask(type, fields) {
        return new Promise(function (resolve) {
            if (!parentWindow || parentWindow === window) {
                resolve(null);
                return;
            }
            var id = ++nextId;
            waiting[id] = resolve;
            var message = {chimPlugin: 1, id: id, type: type};
            Object.keys(fields || {}).forEach(function (key) { message[key] = fields[key]; });
            parentWindow.postMessage(message, '*');
        });
    }

    window.chimPlugin = {
        getSettings: function () { return ask('getSettings'); },
        saveSettings: function (values) { return ask('saveSettings', {values: values}); },
        callRoute: function (method, path, options) {
            var extra = options || {};
            return ask('callRoute', {method: method, path: path, query: extra.query || null, body: extra.body === undefined ? null : extra.body});
        },
        back: function () { return ask('back'); },
        close: function () { return ask('close'); }
    };
}());
