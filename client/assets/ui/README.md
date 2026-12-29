# UI art

`skyrim-ui-kit.png` is the UI kit image Augusto provided for the Prisma views (2026-10-29). Its pieces
are cut, unchanged, into `Data/PrismaUI/views/CHIM/images/`:

| File | Use |
| --- | --- |
| `panel-small.png` | Panel frame of every CHIM page: a nine-slice border image with 28 px corners (`theme/foundation.css`) |
| `divider.png` | Ornament under the headers of Chat, the menus, the purchase dialog and Diaries |
| `close.png`, `close-hover.png` | Close buttons |
| `frame.png`, `input.png`, `button-small.png`, `button.png`, `title-bar.png`, `panel-wide.png`, `corner.png`, `ornament.png` | Not used by any page; kept for theme packs (`url('../images/<file>')`) |

The kit already has a transparent background; the pieces were cropped to their visible pixels.

The look built from these pieces was approved on 2026-11-15: dark translucent panels in the thin
silver knotwork frame, off-white text, a white focus ring, and red, green and blue kept for stop and
danger, online, and Soulgaze. Theme packs replace `theme/override.css`; see
[docs/design/prisma-themes.md](../../docs/design/prisma-themes.md).
