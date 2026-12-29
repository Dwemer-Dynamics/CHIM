# CHIM Prisma theme packs

All eleven CHIM pages in `Data/PrismaUI/views/CHIM` share one look: dark translucent panels in the
kit's thin silver knotwork frame, off-white text and a white keyboard focus ring. Red (stop, danger),
green (online) and cool blue (Soulgaze) keep their meaning. A theme pack changes this look by replacing
one file, `theme/override.css`, and may add its own images beside it. It cannot add controls or
settings, and it changes no page logic: no HTML, script or DLL file is replaced.

For an existing custom theme, move its override and images into
`PrismaUI/views/CHIM/theme/`. Keep the original files until the theme has
been checked in game. Install the DLL and its matching pages together.

## Files and load order

Each of the eleven pages loads these styles in order.

1. The page's own stylesheets. For example, `chat.css` imports the styles in `chat/`.
2. `theme/layout.css` sets shared control sizes.
3. `theme/default.css` imports `theme/foundation.css` for the `:root` tokens and shared frames,
   then the page styles and finally `theme/shared-controls.css`.
4. `theme/override.css` ships without rules. A theme pack replaces this file.

A token set on `:root` in `override.css` takes precedence over the same token in `foundation.css`.
For other rules, use a selector at least as specific as the one you want to override. Start each
page-specific selector with a root ID from this table to keep the change on that page.

| Page | Root IDs |
| --- | --- |
| CHIM Chat (`chat.html`) | `#chim-chatbox` (idle viewer), `#focus-chatbox-shell` (focused window), `#narrator-panel` (private narrator popover, inside the window), `#narrator-cue` (narrator line above the viewer), `#profile-dialog` (the NPC profile popup, outside the window) |
| CHIM menu (`master_menu.html`) | `#master-modal`, `#startup` (the Connection window shown when the server is not reached), `#npc-wheel` (the NPC wheel a tap of the menu key opens; it takes its colours and fonts from the tokens, so a pack usually needs no rules for it) |
| Utilities (`utilities.html`) | `#utilities-modal`, `#utilities-modal-help-tip` (compact help tip) |
| Interact (`interact.html`) | `#chim-interact` |
| Confirmation (`confirmation.html`) | `#chim-confirmation` |
| Info HUD (`status_hud.html`) | `#chim-status-hud` |
| Diaries (`diaries.html`) | `#chim-diaries-panel` |
| CHIM Settings (`config_manager.html`) | `#settings-shell` (the window, including the unsaved-changes question `#unsaved-dialog`), `#editor-backdrop` (the dimmed layer behind the NPC editor), `#editor-modal` (the NPC editor, inside the backdrop) |
| Plugins (`plugins.html`) | `#settings-shell` with `.plugins-shell`: it shares CHIM Settings' window and rules, so a pack styles both at once; start a rule with `#settings-shell.plugins-shell` to reach Plugins alone |
| Server browser (`browser.html`) | `#browser-container` |
| Background Life (`background_life.html`) | `#bgl-panel` (the window; its map tokens `--bgl-map-*` and state colours `--bgl-travel`, `--bgl-stay`, `--bgl-own` are set on it) |

## Install tree

A pack is loose files installed into `Data`. Its archive holds, from the archive root:

```
PrismaUI/views/CHIM/theme/override.css
PrismaUI/views/CHIM/theme/<pack>-<name>.png     (optional, any number)
```

After installing, the game's `Data` folder (or the mod manager's virtual `Data`) contains
`Data/PrismaUI/views/CHIM/theme/override.css`. Nothing else in `PrismaUI/views/CHIM` may be part of a
pack. Name every image with a prefix of your own, such as `my-frame.png`, so it never replaces a
CHIM file (`theme/default.css`, `images/*.png`) or another pack's image.

## Installing, choosing and removing a pack

- **One pack at a time.** Every pack provides the same file, `theme/override.css`, and CHIM itself
  provides the shipped empty copy. The copy the game reads is the one that wins that file conflict
  in the mod manager. Make the pack you want the winner of the conflict over CHIM and over any other
  pack. Check your mod manager's file-conflict view or rules to confirm which mod supplies the file.
- **Without a mod manager**, copying the pack into `Data` overwrites CHIM's `override.css`. Keep a
  copy of the shipped file first.
- **Uninstall or switch off:** disable or remove the pack in the mod manager. CHIM's shipped empty
  `override.css` wins again and the default look returns exactly. Without a mod manager, put the
  shipped `override.css` back (or reinstall CHIM's files) and delete the pack's images. Leftover pack
  images are harmless: only `override.css` refers to them.
- **Restart the game** after installing, changing, switching or removing a pack. Whether Prisma
  reloads a changed `override.css` while the game runs, and whether it caches it, is not known yet.

## Tokens

Set these on `:root` in `override.css`. Colours take any CSS colour; fills may be gradients. Every
default below is the shipped value, so a pack that leaves a token unset keeps that part of the default.

| Group | Tokens |
| --- | --- |
| Surfaces | `--chim-surface`, `--chim-surface-strong`, `--chim-surface-sunken`, `--chim-surface-popover`, `--chim-surface-raised`, `--chim-surface-raised-hover`, `--chim-backdrop-band`, `--chim-option-fill` |
| Lines | `--chim-frame`, `--chim-frame-dim`, `--chim-frame-bright` |
| Text | `--chim-text`, `--chim-text-strong`, `--chim-text-muted`, `--chim-text-dim`, `--chim-heading`, `--chim-speaker-player`, `--chim-speaker-npc` |
| Footer help line | `--chim-help-idle` (resting line, `#999`), `--chim-help-active` (help or a status, `#e8e8e8`; also the text of the compact help tip), `--chim-help-error` (a refused action or save, `var(--chim-text-muted)`) |
| Focus | `--chim-focus`, `--chim-focus-halo`, `--chim-input-focus-ring` (the Chat message box's quieter inset line) |
| Buttons | `--chim-button-fill`, `--chim-button-fill-hover`, `--chim-primary-fill`, `--chim-primary-fill-hover`, `--chim-confirm-fill`, `--chim-confirm-fill-hover`, `--chim-confirm-text` (the one solid confirming answer: Buy, Give Gold, Submit, Allow), `--chim-chat-button-fill`, `--chim-chat-button-fill-hover` (Chat's own neutral buttons) |
| Switches, open tabs | `--chim-toggle-on-border`, `--chim-toggle-on-fill`, `--chim-toggle-on-fill-hover` |
| Meaning | `--chim-danger-border`, `--chim-danger-fill`, `--chim-danger-border-hover`, `--chim-danger-fill-hover`, `--chim-stop-border`, `--chim-stop-fill`, `--chim-stop-fill-hover`, `--chim-stop-border-hover`, `--chim-soulgaze-border`, `--chim-soulgaze-fill`, `--chim-soulgaze-border-hover`, `--chim-soulgaze-fill-hover`, `--chim-good-border`, `--chim-good-fill`, `--chim-good-text`, `--chim-bad-border`, `--chim-bad-fill`, `--chim-bad-text`, `--chim-progress-fill` |
| Small washes | `--chim-wash-faint` (Info HUD squares), `--chim-wash` (Chat distance badge), `--chim-wash-ring` (Chat's chosen target), `--chim-paused-fill` (Chat's paused badge) |
| Info HUD | `--chim-hud-surface`, `--chim-hud-good-fill`, `--chim-hud-bad-fill`, `--chim-badge-fill` |
| CHIM Settings | `--chim-panel-soft`, `--chim-mark-edited` (green edge of a changed field), `--chim-mark-error` (red edge of a refused field) |
| Type | `--chim-font-display`, `--chim-font-body`, `--chim-font-control`, `--chim-font-hud` (see Type) |
| Art | `--chim-frame-image`, `--chim-frame-slice`, `--chim-close-image`, `--chim-close-hover-image`, `--chim-divider-image`, `--chim-icon-image` (see Images) |

Drop shadows under the panels stay fixed dark shadows. A pack that needs lighter ones may restyle
`box-shadow` on the panel hooks below.

## Type

| Token | Reaches | Default |
| --- | --- | --- |
| `--chim-font-display` | Headings and small labels | A condensed list ending in `sans-serif` |
| `--chim-font-body` | All panel text of every page | Unset: each page keeps the face its stylesheet names |
| `--chim-font-control` | Buttons, lists and text boxes; falls back to `--chim-font-body` | Unset: each control keeps the face it has now |
| `--chim-font-hud` | Info HUD; falls back to `--chim-font-body` | Unset |

Only faces change: every size, weight and spacing stays with the pages. Close (×) and refresh (↻)
buttons keep their faces so their symbols stay centred, and Settings' raw metadata box keeps its
fixed-width face. A different face has different letter widths, so check long labels and the
narrow layout after changing one.

**Fallback.** A font token is a normal CSS font list. The engine uses the first face that is
installed and skips the rest, so always end with a generic family (`serif`, `sans-serif` or
`monospace`). A list that names only missing faces makes the engine use its own default face, which
in a desktop browser is a serif. While a token is unset, its `var()` fallback keeps the page's
own face; buttons that use the engine's own control face keep it through the `revert` keyword.

**Local custom fonts.** CHIM bundles no font, and the shipped look uses installed system faces only.
Prefer widely available system fonts. Loading font files from a pack
(`@font-face` with a local `url()`) is not tested in Prisma and not recommended; if you try it, ship
only a font whose licence allows redistribution, never a font copied from a game or another product,
and keep a full fallback list. Whether Prisma's renderer uses installed fonts, `revert` and the
fallback order exactly as a desktop browser does is not yet verified in the game.

## Images

A `url()` in `override.css` is relative to the `theme` folder, like those in `foundation.css`.
`url('../images/panel-small.png')` is the shipped kit art, `url('my-frame.png')` is the pack's own
file beside `override.css`. Use local files in the `theme` folder or the shipped `images` folder only:
no web addresses, no `data:` URLs, no paths outside `PrismaUI/views/CHIM`. Existing kit images do not
need to be copied. Use PNG with a transparent outside.

**Panel frame** (`--chim-frame-image`, `--chim-frame-slice`): a nine-slice image drawn with
`border-image` over each panel's existing border.

- The image is cut `--chim-frame-slice` pixels from each edge (28 for the kit's 353 x 126
  `panel-small.png`; 24 for the example's 96 x 96 frame). The slice must be less than half the
  image's width and height.
- The four corners are scaled evenly to the band width, never distorted; the edges stretch. Put
  ornaments in the corners and keep the edges plain straight lines.
- The band is 12 px wide (14 px on the CHIM menu and Utilities, 9 px on the Info HUD)
  and reaches 3 to 5 px outside the panel. A slice about twice the band width (about 24 px) stays
  sharp. The panel's own edge falls about a third of the way into the band: draw the main line there.
- The frame does not change layout or click areas. Tokens do not recolour frame art; a different
  frame colour needs a different image.

**Divider** (`--chim-divider-image`): drawn at 114 x 22 px under the menu, Chat, confirmation and
History headers. Draw it at 228 x 44 so it stays sharp.

**Close buttons** (`--chim-close-image`, `--chim-close-hover-image`): fitted inside their buttons,
unstretched. Any square-ish image works; the kit's are 77 x 79 and 84 x 82.

**CHIM icon** (`--chim-icon-image`): the picture beside the CHIM menu and Utilities titles, shown
in its existing 32 x 32 px box. Draw it at 64 x 64. It is drawn with `content`, which replaces the
picture the page names; an engine without that feature keeps the shipped icon.

## Component hooks

These selectors are the supported places to style. All begin with a root ID. Their class names
follow the pages; a hook not listed here may change in a later CHIM version.

| Part | Hooks |
| --- | --- |
| Panels (frame, fill) | `#focus-chatbox-shell .focus-chatbox-panel`, `#focus-chatbox-shell .chatbox-targets-window`, `#chim-chatbox`, `#narrator-panel`, `#narrator-cue`, `#master-modal`, `#utilities-modal`, `#chim-confirmation .confirmation-panel`, `#chim-status-hud`, `#chim-diaries-panel`, `#settings-shell`, `#editor-backdrop`, `#editor-modal`, `#browser-container`, `#browser-container #confirm section` |
| Headers and titles | `.focus-chatbox-header`, `.focus-chatbox-context-header`, `.chatbox-side-header`, `.modal-header`, `.breadcrumb`, `.group-title`, `.confirmation-header`, `.confirmation-title`, `.panel-header`, `.panel-title`, `#settings-shell h1`, `h2`, `h3`, `#browser-container header` |
| Buttons | Chat: `.focus-btn`, `.focus-btn-primary`, `.focus-btn-danger`, `.focus-btn-stop`, `.focus-btn-soulgaze`, `.focus-btn-close`, `.chatbox-profile-menu-toggle`, `.focus-chatbox-position-btn`. Menus: `.setting-btn`, `.setting-btn[aria-pressed="true"]`, `.layout-toggle-btn`, `.layout-reset-btn`, `.close-btn`. Others: `.confirmation-button-accept`, `.confirmation-button-cancel`, `.confirmation-button-resist`, `.confirmation-close`, `.panel-controls button`, `.button.primary`, `.button.secondary`, `.button.danger`, `.icon-button`, `#browser-container button`, `#browser-container #discard` |
| Fields | `.focus-chatbox-input`, `.profile-menu-select`, `.narrator-form input`, `.narrator-form textarea`, `#settings-shell select`, `#editor-modal select` |
| Footer help line | `.menu-footer`, `.hint-text`, and its states `.hint-text.is-help-idle`, `.hint-text.is-help-active` |
| Compact help tip | `#master-modal-help-tip`, `#utilities-modal-help-tip` (each `.chim-help-tip`, shown beside the control under the mouse or with keyboard focus; it never takes the mouse) |
| Chat text | `.story-entry`, `.story-entry.player`, `.story-entry.npc`, `.story-entry.system`, `.story-entry-speaker`, `.story-entry-time` |
| Status | `#chim-status-hud .status-icon`, `.status-icon.active`, `.status-icon.offline`, `.badge`, `.badge.on`, `.badge.offline`, `#utilities-modal .tool-progress`, `.tool-progress-bar` |
| Icon | `#master-modal .master-menu-icon`, `#utilities-modal .master-menu-icon` |

## Layout and menu icons

The loose mod folder uses the default three-column layout. The [installer](../build-and-deploy.md#build-the-pictured-installer)
offers Classic and six optional CHIM styles named for their visual references. Classic installs the empty override. Each alternate
combines `installer/themes/shared.css` with its own stylesheet in a single override.
Only the selected file is installed. The pictures in `installer/previews` stay in the installer.
When changing a style, refresh its matching picture from the master menu.
Each pack supplies only `override.css` and optional local PNG artwork. Install one pack at a time.

CHIM owns the buttons, labels, tab order, visibility, input and actions. Use the following custom
properties on `:root`. Never add controls or scripts, replace pages, change the order of actions,
or use generated text to imitate an action. The pages constrain lengths and switch to fewer
columns on smaller screens. CSS values must still be valid for their property.

| Property | Default | Supported values |
| --- | --- | --- |
| `--chim-menu-columns` | 3 | 2, 3 or 4. Use a wide panel or stacked icons for four columns. |
| `--chim-menu-width` | 850px | 640–1120px |
| `--chim-menu-height` | 54px | Minimum button height, 44–96px |
| `--chim-menu-gap` | 10px | 6–18px |
| `--chim-menu-stack` | row | row or column |
| `--chim-menu-align` | flex-start | flex-start or center |
| `--chim-state-margin` | auto | Use 0 for stacked buttons to center On and Off. |
| `--chim-icon-size`, `--chim-icon-gap` | 21px, 10px | 16–32px, 4–14px |
| `--chim-close-size` | 28px | 26–36px on shared close controls |
| `--chim-chat-width`, `--chim-chat-height` | 700px, 560px | 600–960px, 480–850px |
| `--chim-drawer-width`, `--chim-chat-gap` | 300px, 10px | 280–360px subject to viewport width, 8–20px |
| `--chim-line-gap` | 3px | Padding above and below dialogue, 1–7px |
| `--chim-editor-width`, `--chim-editor-columns` | 1180px, 6 | 920–1480px, 3–6 tabs per row |
| `--chim-setting-gap` | 9px | MCM row padding, 5–16px |
| `--chim-diary-width`, `--chim-author-width` | 1000px, 260px | 860–1360px, 210–320px |
| `--chim-roster-width`, `--chim-tools-width`, `--chim-hud-width` | 1180px, 870px, 208px | 1080–1500px, 690–1100px, 190–280px |

`--chim-accent` controls active choices, primary outlines and menu icons.
`--chim-enabled` and `--chim-enabled-border` mark enabled or routine states.
To replace a glyph, set `--chim-menu-icon` on the existing button only. Omit it for the built-in line icon.
Use a square PNG beside your stylesheet. A missing image can leave a blank glyph. The text stays visible.

```css
:root {
    --chim-menu-columns: 2;
    --chim-menu-width: 720px;
    --chim-accent: #e2b97f;
}
#master-modal #settings-button { --chim-menu-icon: url('my-settings.png'); }
```

Existing button IDs are `chim-chat-button`, `interact-button`, `creator-button`, `object-npc-button`,
`diaries-button`, `background-life-button`, `custom-location-button`, `utilities-button`, `browser-home-button`,
`plugins-button`, `context-window-button`, `info-hud-button` and `settings-button`.

## Appearance rules

A pack may set, on the hooks above:

- colours and fills: `color`, `background`, `background-color`, `background-image`, `border-color`,
  `border-radius`, `border-image-*`, `box-shadow`, `text-shadow`, `outline-color`, `accent-color`;
- faces through the font tokens, and `letter-spacing` or `text-transform` on headings only (both
  change text width, so check the narrow layout);
- the header and button images through the icon tokens above.

A pack must not set `display`, `visibility`, `position`, `top`/`left`/`right`/`bottom`, `width`,
`height`, `min-*`/`max-*`, `margin`, `padding`, `border-width`, `font-size`, `line-height`,
`overflow`, `z-index`, `transform`, `opacity`, `pointer-events`, `cursor`, `content` (other than the
icon token), `animation` or `transition`, and must not use `!important`, `@import`, `@font-face` with
a remote file, or a remote or `data:` `url()`. These belong to the pages: changing them can hide,
move or cover controls, break the narrow layout or let the Info HUD catch the mouse.

## Meaning, focus and accessibility

- Keep red for stop and danger, green for online and edited, and cool blue for Soulgaze. Players
  read these at a glance.
- Keep the keyboard focus ring clearly different from the On fill of switches and open tabs, visible
  on every surface, and never remove it (`outline: none`). The focus colour is `--chim-focus` with a
  contrasting `--chim-focus-halo` around it.
- Keep text readable: at least 4.5:1 against its background for panel text and the footer help
  line, and 3:1 for borders that mark a control. A light theme must set the text, help and focus
  tokens as well as the surfaces.
- Do not make disabled controls look enabled, or hide the unavailable mark. Keep the words and marks
  that go with a colour (On/Off, ONLINE/OFFLINE, the footer's error text): a pack may change colours,
  never remove what they label.
- The Info HUD is passive: it never takes the mouse. Keep it
  translucent enough to see the game through.

## Fallback

- A missing or broken image leaves the plain `--chim-frame` border (or no ornament) in its place. A
  missing icon file shows the engine's broken-image mark in the icon's 32 px box (a desktop browser
  draws a small torn-picture sign): `content` has no image fallback, so ship the icon with the pack
  or leave `--chim-icon-image` unset. Layout and controls do not change.
- A font that is not installed is skipped, as described under Type.
- A token with an invalid value makes that one property fall back to the browser's own value, which
  can be unreadable: check every page after each change.

## Limits

- **CSS is not a sandbox.** An override is arbitrary CSS and is trusted like any other mod file. It
  can hide, move or cover controls, remove the focus ring or make text unreadable. Install packs only
  from authors you trust, and test every page with the keyboard.
- The server browser themes only its local frame, buttons and close question. The server page inside
  the frame is remote content and keeps its own look. The separate SkyUI MCM and the server's web interface are not
  themed by a pack either.
- Not yet verified in the game: `border-image-outset`, custom properties, `revert` and `inherit` as
  `var()` fallbacks, `content` on the icon, `outline-offset`, `:focus-visible`, installed fonts and the
  Prisma cache. All checks so far ran in a desktop browser against the packaged pages,
  with the plugin stood in for by the pages' own entry points.

## Troubleshooting

| Symptom | Check |
| --- | --- |
| Nothing changed | The file is at `Data/PrismaUI/views/CHIM/theme/override.css`, not inside an extra folder; the pack wins the `override.css` conflict; the game was restarted. |
| Only part of the pack works | A CSS syntax error (often a missing `}` or `;`) drops the rest of a rule or file. A misspelt token name is ignored without a message. |
| Plain line instead of the frame | The image name or folder is wrong (paths are relative to `theme`), the file is not a PNG, or `--chim-frame-slice` is half the image size or more. |
| Frame corners blurred or squashed | Draw the corners at about twice the band width and keep the slice equal to the corner size. |
| Broken-picture sign beside the CHIM title | The icon file name is wrong or the file is missing. |
| Text unreadable or focus ring lost | Set the text, help and focus tokens together with the surfaces; check contrast. |
| A control is hidden, moved or unclickable | Remove layout, size, `display` or `pointer-events` rules from the pack. |
| Wrong font | The face is not installed; the next face in the list is used. End the list with a generic family. |

## Author checklist

1. Archive root holds only `PrismaUI/views/CHIM/theme/override.css` and your prefixed images.
2. Every rule starts with a root ID; tokens are set on `:root`.
3. Use only documented layout tokens and appearance properties. Avoid `!important`, `@import`, remote or `data:` URLs.
4. Frame, divider and icon are original or licensed for redistribution, transparent PNGs, with the
   sizes above; the pack still reads well with each image removed.
5. Font lists end with a generic family; no bundled font without a redistribution licence.
6. Red, green, blue and the On fill keep their meaning; the focus ring is visible and differs from On.
7. Text and footer help reach 4.5:1 on every page, including CHIM Settings and the NPC editor.
8. With the keyboard alone: open every page, move through every control, press Escape. Check the
   narrow and ultrawide layouts, a long NPC name, a long footer help text and a refused save.
9. The Info HUD stays see-through and never catches the mouse.
10. Install with a mod manager, confirm the pack wins the `override.css` conflict, restart the game,
    then uninstall and confirm the default look returns.
