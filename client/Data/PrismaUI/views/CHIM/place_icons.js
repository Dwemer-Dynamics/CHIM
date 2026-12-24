/* Place icons for the Background Life map: the game's map icon of each map marker (ExtraMapMarker MARKER_TYPE,
   0-65) drawn as chim's own glyph (16 x 16 path data) in a family colour on a dark disc. The glyphs, colours and
   marker table are the server's (server/ui/assets/place-icons.js), so a place reads the same in game and on the
   server's Background Life and Locations pages; keep the two in step.
   window.ChimPlaceIcons.kindOfMarker(type) returns the kind of a map icon, or null; draw(context, x, y, r, kind)
   draws it and returns false when this browser cannot draw path data (the map then keeps its plain dot).
   setGame(icons, onLoaded) takes the game's own icons ({type: svg}, converted by the server from this game's
   map.swf) and drawGame(context, x, y, r, type) draws one, returning false until it has loaded. */
(function () {
    'use strict';
    var FAMILIES = {settled: '#f1c86d', sacred: '#ece3c8', military: '#a9bfd4', work: '#cfa66b', hostile: '#e88a5c', dungeon: '#d9675a',
        dwarven: '#6fc9bd', dragon: '#bb92dc', water: '#86b8e0', wild: '#93c97c', other: '#cbbd98'};
    var KINDS = {
        city: {family: 'settled', fill: true, path: 'M2 14V6h2.5v2H6V4.5h4V8h1.5V6H14v8z'},
        castle: {family: 'settled', path: 'M2.5 12.5l1-7 3 3L8 4l1.5 4.5 3-3 1 7z'},
        temple: {family: 'sacred', path: 'M8 2.5l5.5 4h-11zM4 8v5M8 8v5M12 8v5M2.5 13.5h11'},
        fort: {family: 'military', path: 'M8 2l5.5 2v4c0 3.2-2.5 5.2-5.5 6-3-.8-5.5-2.8-5.5-6V4z'},
        warcamp: {family: 'military', path: 'M1.5 13.5h13M3 13.5L8 5l5 8.5M8 13.5v-3M8 5V2l3 1-3 1'},
        tower: {family: 'military', path: 'M5.5 14l1-9h3l1 9zM5 5h6M6 2.5h4V5H6zM4 14h8'},
        farm: {family: 'work', path: 'M8 14V3M8 5.5L5.5 3.5M8 5.5l2.5-2M8 8.5L5.5 6.5M8 8.5l2.5-2M8 11.5L5.5 9.5M8 11.5l2.5-2'},
        mill: {family: 'work', path: 'M3 8a5 5 0 1 0 10 0a5 5 0 1 0-10 0M8 3v10M3 8h10'},
        mine: {family: 'work', path: 'M2 6.5C5 3 11 3 14 6.5M8 4.2V14'},
        town: {family: 'settled', path: 'M1.5 13.5v-5L5 5.5l3.5 3v5zM8.5 13.5V7l3-2.5 3 2.5v6.5zM1.5 13.5h13'},
        orc: {family: 'hostile', path: 'M2 14V5l3 2 3-4 3 4 3-2v9zM6 14v-3h4v3'},
        dragon: {family: 'dragon', path: 'M8 5L1.5 2.5l2 6-1.5 3L8 9.5l6 2-1.5-3 2-6zM8 5v8.5'},
        crypt: {family: 'dungeon', path: 'M3.5 9a4.5 4.5 0 1 1 9 0v2h-2v2.5h-5V11h-2zM6.2 8.6h.2M9.6 8.6h.2'},
        dwarven: {family: 'dwarven', path: 'M5 8a3 3 0 1 0 6 0a3 3 0 1 0-6 0M8 1.5V4M8 12v2.5M1.5 8H4M12 8h2.5M3.4 3.4l1.8 1.8M10.8 10.8l1.8 1.8M12.6 3.4l-1.8 1.8M5.2 10.8l-1.8 1.8'},
        giant: {family: 'hostile', path: 'M3.5 13.5l5-6M8 4.5a3 3 0 1 1 4 4l-2.5 1.5-3-3z'},
        camp: {family: 'hostile', path: 'M1.5 13.5h13M3 13.5L8 4l5 9.5M8 13.5l-1.5-3h3z'},
        ship: {family: 'water', path: 'M8 4.5v9.5M5.5 6.5h5M3 10c0 2.5 2.5 4 5 4s5-1.5 5-4M8 1.5a1.5 1.5 0 1 1 0 3a1.5 1.5 0 1 1 0-3'},
        grove: {family: 'wild', path: 'M3 13C3 7 7 3 13 3c0 6-4 10-10 10zM3 13l6-6'},
        stone: {family: 'wild', path: 'M5.5 14V5.5L8 2l2.5 3.5V14zM4 14h8M8 7v4'},
        pass: {family: 'wild', path: 'M1.5 13.5l4.5-8 3 5 2-3 3.5 6zM1.5 13.5h13'},
        dungeon: {family: 'dungeon', path: 'M1.5 13.5C2.5 7 5 3.5 8 3.5s5.5 3.5 6.5 10M5 13.5c0-3 1.3-5 3-5s3 2 3 5'},
        house: {family: 'settled', path: 'M2.5 8L8 3.5 13.5 8M4 7v6.5h8V7M7 13.5v-3h2v3'},
        place: {family: 'other', path: 'M8 2.5L13 8l-5 5.5L3 8z'}
    };
    // 35-52 alternate a hold's castle (odd) and its capital (even).
    var MARKERS = {1: 'city', 2: 'town', 3: 'town', 4: 'dungeon', 5: 'camp', 6: 'fort', 7: 'crypt', 8: 'dwarven', 9: 'ship', 10: 'grove',
        11: 'place', 12: 'dragon', 13: 'farm', 14: 'mill', 15: 'mine', 16: 'warcamp', 17: 'warcamp', 18: 'stone', 19: 'mill', 20: 'mine',
        21: 'farm', 22: 'tower', 23: 'pass', 24: 'pass', 25: 'temple', 26: 'pass', 27: 'tower', 28: 'orc', 29: 'giant', 30: 'house',
        31: 'tower', 32: 'house', 33: 'ship', 34: 'temple', 53: 'temple', 54: 'town', 55: 'stone', 56: 'tower', 57: 'ship', 58: 'ship', 59: 'castle'};
    var type;
    for (type = 35; type <= 52; type++) { MARKERS[type] = type % 2 === 1 ? 'castle' : 'city'; }
    var canDraw = typeof Path2D === 'function';
    var key;
    for (key in KINDS) {
        if (Object.prototype.hasOwnProperty.call(KINDS, key)) {
            KINDS[key].key = key;
            try { KINDS[key].glyph = canDraw ? new Path2D(KINDS[key].path) : null; } catch (e) { canDraw = false; }
        }
    }

    function kindOfMarker(argType) {
        return Object.prototype.hasOwnProperty.call(MARKERS, argType) ? KINDS[MARKERS[argType]] : null;
    }

    // A dark disc ringed in the family colour, the glyph inside; a city gets a second ring.
    function draw(context, x, y, r, kind) {
        if (!canDraw || !kind || !kind.glyph) { return false; }
        var colour = FAMILIES[kind.family], s = r * 1.25 / 16;
        context.save();
        context.beginPath(); context.arc(x, y, r, 0, Math.PI * 2);
        context.fillStyle = 'rgba(12, 14, 18, 0.88)'; context.fill();
        context.lineWidth = 1.2; context.strokeStyle = colour; context.stroke();
        if (kind.key === 'city') { context.beginPath(); context.arc(x, y, r + 2.5, 0, Math.PI * 2); context.lineWidth = 1; context.stroke(); }
        context.translate(x - 8 * s, y - 8 * s); context.scale(s, s);
        context.lineCap = 'round'; context.lineJoin = 'round'; context.lineWidth = 1.6;
        if (kind.fill) { context.fillStyle = colour; context.fill(kind.glyph); } else { context.strokeStyle = colour; context.stroke(kind.glyph); }
        context.restore();
        return true;
    }

    // The game's own icons by marker type, as images of the server's SVGs.
    var game = {};
    function setGame(icons, onLoaded) {
        game = {};
        var type;
        for (type in icons) {
            if (Object.prototype.hasOwnProperty.call(icons, type) && /^\d+$/.test(type) && typeof icons[type] === 'string'
                && icons[type].indexOf('<svg') === 0) {
                game[type] = new Image();
                game[type].onload = onLoaded;
                game[type].src = 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent(icons[type]);
            }
        }
    }

    // The icon about 2.4 radii tall, centred on the place, as the game's own map draws it.
    function drawGame(context, x, y, r, argType) {
        var image = game[argType];
        if (!image || !image.complete || !image.naturalWidth || !image.naturalHeight) { return false; }
        var height = r * 2.4, width = height * image.naturalWidth / image.naturalHeight;
        context.drawImage(image, x - width / 2, y - height / 2, width, height);
        return true;
    }

    window.ChimPlaceIcons = {kindOfMarker: kindOfMarker, draw: draw, setGame: setGame, drawGame: drawGame};
})();
