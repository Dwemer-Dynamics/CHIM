/**
 * Place icons shared by the Background Life map (roleplay-bgl-map.js) and the Locations page (locations.js): chim's own
 * glyphs (16 x 16 path data) in a family colour, so one place reads the same on both pages.
 *
 *   ChimPlaceIcons.kindOf(tags)          the first kind whose catalog tags match (lower-case tags), so the most specific
 *                                         kind wins (an inn is an inn before it is a house); the last kind otherwise
 *   ChimPlaceIcons.kindOfMarker(type)    the kind of the game's map icon (ExtraMapMarker MARKER_TYPE, 0-65), or null
 *   ChimPlaceIcons.svgHtml(kind, size)   the icon as inline SVG markup: a dark disc ringed in the family colour
 *   ChimPlaceIcons.loadGame(apiRoot)     fetches the game's own map icons (GET locations/map-icons), once; resolves
 *                                         true when there are some. They exist after the game sent its map.swf.
 *   ChimPlaceIcons.gameIconHtml(type, size, title)   the game's icon of a marker type as an <img>, or null
 *   ChimPlaceIcons.gameImage(type)       the game's icon as a loaded Image for a canvas, or null
 *
 * The colour says the family: settled places gold, sacred ivory, military steel, work tan, hostile camps orange,
 * dungeons red, Dwarven teal, dragons violet, water blue, wilds green.
 */
(() => {
    'use strict';
    const FAMILIES = {settled: '#f1c86d', sacred: '#ece3c8', military: '#a9bfd4', work: '#cfa66b', hostile: '#e88a5c', dungeon: '#d9675a',
        dwarven: '#6fc9bd', dragon: '#bb92dc', water: '#86b8e0', wild: '#93c97c', other: '#cbbd98'};
    // Kinds with no tags are reached only through a game map icon.
    const KINDS = [
        {key: 'city', label: 'City', family: 'settled', tags: ['city'], fill: true, path: 'M2 14V6h2.5v2H6V4.5h4V8h1.5V6H14v8z'},
        {key: 'castle', label: 'Castle or palace', family: 'settled', tags: ['castle', "steward's dwelling"], path: 'M2.5 12.5l1-7 3 3L8 4l1.5 4.5 3-3 1 7z'},
        {key: 'temple', label: 'Temple or shrine', family: 'sacred', tags: ['temple'], path: 'M8 2.5l5.5 4h-11zM4 8v5M8 8v5M12 8v5M2.5 13.5h11'},
        {key: 'cemetery', label: 'Hall of the Dead', family: 'sacred', tags: ['cemetery'], path: 'M4.5 13.5V7a3.5 3.5 0 0 1 7 0v6.5zM8 7.5v4M6.3 9h3.4'},
        {key: 'inn', label: 'Inn', family: 'settled', tags: ['inn'], path: 'M4 4.5h6v9H4zM10 6.5h1.5a1 1 0 0 1 1 1v3a1 1 0 0 1-1 1H10M4 7h6'},
        {key: 'store', label: 'Shop', family: 'settled', tags: ['store'], path: 'M8 3v10M5 13.5h6M3 5.5h10M3 5.5l-1.5 4a1.5 1.5 0 0 0 3 0zM13 5.5l-1.5 4a1.5 1.5 0 0 0 3 0z'},
        {key: 'guild', label: 'Guild', family: 'settled', tags: ['guild'], path: 'M3 3l10 10M13 3L3 13M2 10.5l3.5 3.5M14 10.5l-3.5 3.5'},
        {key: 'player', label: 'Player home', family: 'settled', tags: ['player house'], path: 'M2.5 8a2.5 2.5 0 1 0 5 0a2.5 2.5 0 1 0-5 0M7.5 8H14M12 8v2.5M10 8v1.8'},
        {key: 'jail', label: 'Jail', family: 'military', tags: ['jail'], path: 'M3 3h10v10H3zM6.3 3v10M9.7 3v10'},
        {key: 'fort', label: 'Fort or barracks', family: 'military', tags: ['fort', 'barracks'], path: 'M8 2l5.5 2v4c0 3.2-2.5 5.2-5.5 6-3-.8-5.5-2.8-5.5-6V4z'},
        {key: 'warcamp', label: 'Military camp', family: 'military', tags: ['military camp'], path: 'M1.5 13.5h13M3 13.5L8 5l5 8.5M8 13.5v-3M8 5V2l3 1-3 1'},
        {key: 'tower', label: 'Tower or lighthouse', family: 'military', tags: [], path: 'M5.5 14l1-9h3l1 9zM5 5h6M6 2.5h4V5H6zM4 14h8'},
        {key: 'farm', label: 'Farm or stable', family: 'work', tags: ['farm'], path: 'M8 14V3M8 5.5L5.5 3.5M8 5.5l2.5-2M8 8.5L5.5 6.5M8 8.5l2.5-2M8 11.5L5.5 9.5M8 11.5l2.5-2'},
        {key: 'mill', label: 'Mill', family: 'work', tags: ['lumber mill'], path: 'M3 8a5 5 0 1 0 10 0a5 5 0 1 0-10 0M8 3v10M3 8h10'},
        {key: 'mine', label: 'Mine or smelter', family: 'work', tags: ['mine'], path: 'M2 6.5C5 3 11 3 14 6.5M8 4.2V14'},
        {key: 'town', label: 'Town or settlement', family: 'settled', tags: ['town', 'settlement'], path: 'M1.5 13.5v-5L5 5.5l3.5 3v5zM8.5 13.5V7l3-2.5 3 2.5v6.5zM1.5 13.5h13'},
        {key: 'orc', label: 'Orc stronghold', family: 'hostile', tags: ['orc stronghold'], path: 'M2 14V5l3 2 3-4 3 4 3-2v9zM6 14v-3h4v3'},
        {key: 'dragon', label: 'Dragon lair', family: 'dragon', tags: ['dragon lair'], path: 'M8 5L1.5 2.5l2 6-1.5 3L8 9.5l6 2-1.5-3 2-6zM8 5v8.5'},
        {key: 'crypt', label: 'Crypt or barrow', family: 'dungeon', tags: ['draugr crypt', 'dragon priest lair'], path: 'M3.5 9a4.5 4.5 0 1 1 9 0v2h-2v2.5h-5V11h-2zM6.2 8.6h.2M9.6 8.6h.2'},
        {key: 'dwarven', label: 'Dwarven ruin', family: 'dwarven', tags: ['dwarven ruin', 'dwarven automatons'], path: 'M5 8a3 3 0 1 0 6 0a3 3 0 1 0-6 0M8 1.5V4M8 12v2.5M1.5 8H4M12 8h2.5M3.4 3.4l1.8 1.8M10.8 10.8l1.8 1.8M12.6 3.4l-1.8 1.8M5.2 10.8l-1.8 1.8'},
        {key: 'giant', label: 'Giant camp', family: 'hostile', tags: ['giant camp'], path: 'M3.5 13.5l5-6M8 4.5a3 3 0 1 1 4 4l-2.5 1.5-3-3z'},
        {key: 'camp', label: 'Bandit or Forsworn camp', family: 'hostile', tags: ['bandit camp', 'forsworn camp'], path: 'M1.5 13.5h13M3 13.5L8 4l5 9.5M8 13.5l-1.5-3h3z'},
        {key: 'ship', label: 'Ship, shipwreck or docks', family: 'water', tags: ['shipwreck', 'ship'], path: 'M8 4.5v9.5M5.5 6.5h5M3 10c0 2.5 2.5 4 5 4s5-1.5 5-4M8 1.5a1.5 1.5 0 1 1 0 3a1.5 1.5 0 1 1 0-3'},
        {key: 'grove', label: 'Grove or nest', family: 'wild', tags: ['spriggan grove', 'hagraven nest'], path: 'M3 13C3 7 7 3 13 3c0 6-4 10-10 10zM3 13l6-6'},
        {key: 'stone', label: 'Standing stone', family: 'wild', tags: [], path: 'M5.5 14V5.5L8 2l2.5 3.5V14zM4 14h8M8 7v4'},
        {key: 'pass', label: 'Pass or clearing', family: 'wild', tags: [], path: 'M1.5 13.5l4.5-8 3 5 2-3 3.5 6zM1.5 13.5h13'},
        {key: 'lair', label: 'Lair, den or hive', family: 'dungeon', tags: ['vampire lair', 'warlock lair', 'werewolf lair', 'falmer hive', 'animal den'], path: 'M1.5 8C3.5 4.5 12.5 4.5 14.5 8 12.5 11.5 3.5 11.5 1.5 8zM6.5 8a1.5 1.5 0 1 0 3 0 1.5 1.5 0 1 0-3 0'},
        {key: 'dungeon', label: 'Dungeon or cave', family: 'dungeon', tags: ['dungeon'], path: 'M1.5 13.5C2.5 7 5 3.5 8 3.5s5.5 3.5 6.5 10M5 13.5c0-3 1.3-5 3-5s3 2 3 5'},
        {key: 'house', label: 'House', family: 'settled', tags: ['house', 'dwelling', 'habitation'], path: 'M2.5 8L8 3.5 13.5 8M4 7v6.5h8V7M7 13.5v-3h2v3'},
        {key: 'place', label: 'Other place', family: 'other', tags: [], path: 'M8 2.5L13 8l-5 5.5L3 8z'},
    ];
    const BY_KEY = Object.fromEntries(KINDS.map(kind => [kind.key, kind]));
    // The game's map icons (ExtraMapMarker MARKER_TYPE): 35-52 alternate a hold's castle (odd) and its capital (even).
    const MARKERS = {1: 'city', 2: 'town', 3: 'town', 4: 'dungeon', 5: 'camp', 6: 'fort', 7: 'crypt', 8: 'dwarven', 9: 'ship', 10: 'grove',
        11: 'place', 12: 'dragon', 13: 'farm', 14: 'mill', 15: 'mine', 16: 'warcamp', 17: 'warcamp', 18: 'stone', 19: 'mill', 20: 'mine',
        21: 'farm', 22: 'tower', 23: 'pass', 24: 'pass', 25: 'temple', 26: 'pass', 27: 'tower', 28: 'orc', 29: 'giant', 30: 'house',
        31: 'tower', 32: 'house', 33: 'ship', 34: 'temple', 53: 'temple', 54: 'town', 55: 'stone', 56: 'tower', 57: 'ship', 58: 'ship', 59: 'castle'};
    for (let type = 35; type <= 52; type++) MARKERS[type] = type % 2 === 1 ? 'castle' : 'city';

    const kindOf = tags => KINDS.find(kind => kind.tags.some(tag => tags.includes(tag))) || BY_KEY.place;
    const kindOfMarker = type => (Object.hasOwn(MARKERS, type) ? BY_KEY[MARKERS[type]] : null);
    // The same drawing as the map's canvas icon: radius 9 of 22, a city one smaller inside its second ring.
    const svgHtml = (kind, size = 22) => {
        const colour = FAMILIES[kind.family], r = kind.key === 'city' ? 8 : 9, scale = r * 1.25 / 16, offset = 11 - 8 * scale;
        const glyph = kind.fill ? `fill="${colour}"` : `fill="none" stroke="${colour}" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"`;
        return `<svg class="place-icon" width="${size}" height="${size}" viewBox="0 0 22 22" aria-hidden="true" focusable="false">`
            + `<circle cx="11" cy="11" r="${r}" fill="rgba(12, 14, 18, 0.88)" stroke="${colour}" stroke-width="1.2"/>`
            + (kind.key === 'city' ? `<circle cx="11" cy="11" r="${r + 2.5}" fill="none" stroke="${colour}" stroke-width="1"/>` : '')
            + `<path transform="translate(${offset.toFixed(3)} ${offset.toFixed(3)}) scale(${scale.toFixed(4)})" d="${kind.path}" ${glyph}/></svg>`;
    };

    // The game's own icons by marker type: {url, image}. They are drawn from the player's map.swf, never shipped.
    const game = new Map();
    let loading = null;
    const loadGame = apiRoot => {
        loading ??= fetch(apiRoot + '/locations/map-icons', {credentials: 'same-origin', headers: {Accept: 'application/json'}})
            .then(response => (response.ok ? response.json() : null))
            .then(answer => {
                if (!answer || !answer.known || !answer.icons || typeof answer.icons !== 'object') return false;
                const loads = [];
                for (const [type, svg] of Object.entries(answer.icons)) {
                    if (!/^\d+$/.test(type) || typeof svg !== 'string' || !svg.startsWith('<svg')) continue;
                    // The icons come with a viewBox only. Browsers disagree on the size of such an image (Firefox reports
                    // none), which squeezed them; an explicit size from the viewBox keeps their shape everywhere.
                    const box = /viewBox="\s*-?[\d.]+[\s,]+-?[\d.]+[\s,]+([\d.]+)[\s,]+([\d.]+)\s*"/.exec(svg);
                    const sized = box && !/^<svg[^>]*\swidth=/.test(svg)
                        ? svg.replace('<svg', `<svg width="${(Number(box[1]) * 4).toFixed(2)}" height="${(Number(box[2]) * 4).toFixed(2)}"`) : svg;
                    const url = 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent(sized), image = new Image();
                    image.decoding = 'async';
                    loads.push(new Promise(done => { image.onload = image.onerror = done; }));
                    image.src = url;
                    game.set(Number(type), {url, image});
                }
                return Promise.all(loads).then(() => game.size > 0);
            })
            .catch(() => false);
        return loading;
    };
    const escapeAttr = value => String(value).replace(/[&<>"']/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]));
    const gameIconHtml = (type, size = 22, title = '') => {
        const icon = game.get(type);
        return icon ? `<img class="place-icon place-icon-game" src="${escapeAttr(icon.url)}" width="${size}" height="${size}" style="object-fit: contain" alt="" title="${escapeAttr(title)}">` : null;
    };
    const gameImage = type => {
        const image = game.get(type)?.image;
        return image && image.complete && image.naturalWidth > 0 ? image : null;
    };

    window.ChimPlaceIcons = Object.freeze({FAMILIES, KINDS, kindOf, kindOfMarker, svgHtml, loadGame, gameIconHtml, gameImage});
})();
