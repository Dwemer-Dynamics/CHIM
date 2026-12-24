# Character asset packs

Use an asset pack to add custom faces and outfit presets to **Create Character** in Magelight or PrismaUI. The CSV files refer to game records. Keep the original mods installed and enabled.

You do not need a pack for mod armour. Create Character lists every wearable armour piece and outfit of your installed plugins on its own: outfits show their plugin after the name, and pieces appear in the item search. Use a pack for faces, preview pictures, descriptions or hand-picked sets. With Phantasm installed, outfit cards show the main piece as worn.

## Try the vanilla example

1. Copy the [TrailTrader](TrailTrader) folder into `Data/CHIM/CharacterAssets/` or install it through a mod manager with the same directory layout.
2. Open **Create Character → Advanced → Outfit & inventory**.
3. Expand **Asset packs** to check the scan. Open **Browse outfits**, set the source to **Custom** and select **Trail Trader**. The preset combines clothes, leather boots and a silver ring from Skyrim.esm.
4. Use **Refresh** after editing the files. Save your draft first. Refresh reloads the editor. To disable the example, rename its folder to `TrailTrader.disabled` and refresh.

Each pack has its own folder. Use 1–48 ASCII letters, digits, hyphens or underscores for folder names and outfit IDs. Use UTF-8, one record per line, with the headers shown below. Quote values containing commas and double any embedded quotes. Save IDs as text in your spreadsheet.

## Local IDs for every CSV

Use the filename of the plugin that introduced the **base record**. Copy its local hexadecimal ID without a load-order prefix or `0x`. Every CSV accepts 1–6 digits or eight digits starting with `00`. Light plugins allow up to three significant digits. For example, a light record displayed as `FE041801` becomes `000801` or `00000801`.

- Use `form_id` in face and outfit packs.
- Items uploads accept `form_id` or `baseid`. The dashboard stores and exports eight digits.

## faces.csv — template only

[NorthFaces/faces.csv](NorthFaces/faces.csv) uses a fictional `MyFollowers.esp`. Replace the plugin, NPC base IDs and names with records from your installed mod. Supply your own portraits or clear the preview cells. Put the edited file in `Data/CHIM/CharacterAssets/NorthFaces/`.

```csv
plugin,form_id,name,tags,preview
MyFollowers.esp,000804,Freya,freckles|auburn|scar,freya.png
MyFollowers.esp,000807,Halvar,grey hair|beard,
```

Keep both protection columns **out of the header** for this format. CHIM offers normal, protected and essential versions automatically. The NPC supplies appearance through Traits. CHIM places a separate actor with its own inventory and behaviour. Keep the original plugin, FaceGen, hair and texture dependencies installed. Choose a non-templated NPC with head parts and a voice from one of the ten adult vanilla races. A portrait or standalone face preset alone cannot supply a face.

On first placement CHIM reserves one of 128 persistent face slots shared across saves. Reordering the CSV or removing a row does not reassign a used slot. Back up `CHIM/FaceSlots` beside the SKSE folder under My Games with your saves, including when changing machines. Never delete or renumber these files while keeping saves that depend on them. A missing donor can leave placed actors with a fallback appearance. Restore the original mod and restart Skyrim.

- Include `plugin`, `form_id` and a short `name` for the selector. The display name does not set the new character's identity. Optional tags describe the appearance for AI selection. Names and tags can be sent to the model.
- Install an optional 360 × 400 PNG portrait at `Data/PrismaUI/views/CHIM/creator/packs/NorthFaces/freya.png`. Use a filename only. Without a portrait, the face remains selectable by name.
- Refresh **Create Character**. Select the matching race and sex in **Advanced → Appearance**. The new card shows the preset and pack names. A missing pack blocks saving and placement until restored or the face is replaced. Placed characters require their original dependencies.

### Existing dedicated face packs

Include `protected_id` or `essential_id` in the header **only** when the plugin already supplies dedicated actor bases. This selects direct placement for the entire file, including rows with empty variant cells. Use a separate pack for donors. Keep the normal base non-unique, non-respawning and unplaced, without gear, outfits, scripts, factions or custom behaviour. Inherit Traits only. Optional variants must match race and sex and carry the corresponding protection flag. Only supplied modes appear in Advanced.

```csv
plugin,form_id,name,tags,preview,protected_id,essential_id
NorthFaces.esp,000804,Freya,freckles|auburn|scar,freya.png,000805,000806
NorthFaces.esp,000807,Halvar,grey hair|beard,halvar.png,,
```

### Optional matching outfit heads

A plain portrait uses a labelled outfit reference of the same race and sex. For matching head tiles, name the portrait `freya-layers.png` in the CSV. Put these optional transparent 128 × 160 PNGs beside it. Clip each tile to the collar and headwear at x=96, y=0 on the 320 × 512 body.

- Vanilla outfits use `freya-<body>.png`. Read the first value of the outfit entry in [previews.js](../../Data/PrismaUI/views/CHIM/creator/previews.js) for that sex. For example, the female body for `09593C` uses `freya-09593C.png`. Outfits sharing a body share a tile. Fully enclosed helmets omit the head.
- Layered custom outfits use `freya-<outfitPack>-<outfitId>.png`, for example `freya-Merchants-silk.png`. Static outfit artwork remains unchanged. Missing tiles fall back to the reference model or piece list.

## Inventory from Items

1. Open **Items** in the server dashboard. Add an entry or upload a CSV, review it and apply it. Skip this step for records already in Items or included in an outfit.
2. Enable the owning mod and refresh **Create Character** in Magelight.
3. Search **Advanced → Outfit & inventory** by name, description, tag, plugin or ID.

```csv
plugin,baseid,name,description,tags
Travellers.esp,00000802,"Velvet, Fine Pouch",A small red pouch with a brass clasp.,merchant|trader
```

Only the plugin and local ID are required. Upload existing pack `items.csv` files once in **Items**. The game no longer reads them from packs. Omit a column to keep its saved values.

CHIM checks up to 8,192 installed mod keys, prioritizing authored entries. The game supplies the name, type, equipment slots, weight and value. It skips unsupported or non-playable records, detected quest objects, attached scripts and technical records. Keep quest-specific items out of the catalog. Skyrim.esm stays limited to the bundled selection.

If an item is missing, expand **Advanced → Outfit & inventory → Asset packs**. The summary counts skipped items. The list shows up to 32 plugin and ID pairs with reasons. Check the plugin is loaded and the ID belongs to it, then refresh. If a pack fails, correct the reported row and refresh again.

A custom name overrides the picker label. Separate tags with `|` and keep the field within 120 UTF-8 bytes. A blank description falls back to stock text. Draft requests may include names, tags and short description excerpts for shortlisted items.

## Restoring missing items

When an item disappears from the installed catalog, open **Advanced** to see its plugin and local ID. Restore the mod and its Items entry or outfit pack and refresh the creator, or choose **Replace** beside the missing row and **Use instead** on another item. Replacement preserves the quantity and whether the item was worn or carried. **Remove** drops the row from the draft. Check all changes before saving.

Placement locks the starting inventory. Restore the original dependencies for a locked character. Retrying a link does not grant the starting items again.

Supported playable records include apparel, goods, potions, food, ingredients, soul gems, books, scrolls, weapons and ammunition. Only apparel with known slots can be worn. Use the built-in picker for Skyrim.esm items.

## outfits.csv

Repeat an ID to group pieces. Put the label and optional tags on the first row. Only `id`, `plugin` and `form_id` are required. Modded pieces are automatically included in the item picker. Skyrim.esm pieces must already be in CHIM's vanilla catalog.

```csv
id,name,plugin,form_id,tags,description
silk,Silk Finery,Travellers.esp,000801,merchant|noble,"Deep blue silk, gold embroidery and a wide satin sash. Bareheaded."
silk,,Skyrim.esm,012E4B,,
```

The optional **description** column accepts up to 240 UTF-8 bytes on one line. Describe colours, materials, cut and head coverage. Quote fields containing commas. Use tags for roles and style. Supply each value once per outfit or repeat it identically. You can use a description with or without a preview.

Magelight searches these descriptions. When you request a draft, CHIM uses the idea and any fixed occupation to shortlist outfits. The configured model may receive names, tags and descriptions. Preview images stay local. Older packs still work with names and tags alone.

A row can also point to an outfit record (OTFT) with fixed wearable pieces. Leveled lists, duplicates, missing records and overlapping slots cause the pack to be skipped. Pieces also pass the same quest, script and technical record checks as discovered items. Check **Asset packs** for the reason. Keep the original plugins installed.

## Outfit previews

Use the optional `preview` column for a single picture or a set of layers. Put the filename on the first row and leave the rest of the column blank. If you repeat a name, use the same value on every row.

```csv
id,name,plugin,form_id,tags,preview
silk,Silk Finery,Travellers.esp,000801,merchant|noble,silk.png
silk,,Skyrim.esm,012E4B,,
```

For a pack named `Merchants`, keep the CSV under `Data/CHIM/CharacterAssets/Merchants/`. Put the PNGs under `Data/PrismaUI/views/CHIM/creator/packs/Merchants/` so both UI hosts can read them locally. Include both folder trees in the same mod. Use a base name of 1–48 letters, digits, underscores or hyphens with a lowercase extension. Paths and URLs are rejected.

- **Single picture** — use `silk.png` for a fixed reference. A 320 × 512 portrait works well. Other aspect ratios fit without stretching.
- **Matching face** — use `silk.layers` to select a set of PNGs. No file named `silk.layers` is needed. Supply `silk-male.png` and `silk-female.png` as 320 × 512 body renders. Add one transparent 128 × 160 head tile per supported preset, for example `silk-108431.png`. The UI places that tile at x=96, y=0. Clip the head against the collar and headwear before exporting. Use a transparent tile for a fully closed helmet. The six-character face IDs appear in Advanced mode.
- **No picture** — omit the column or leave it empty. The picker lists the pieces. Missing or unreadable PNGs also fall back to this list without blocking selection.

The UI uses the same files in Basic review, Advanced, the gallery and the enlarged view. The player needs the original mod for its equipment. The game loads the supplied images directly.

## Limits

The scan reads the first 32 enabled folders containing faces.csv or outfits.csv in filename order and reports how many were skipped. Rename unused folders with a `.disabled` suffix to free space. The scan accepts 512 CSV rows in total. Each file can contain up to 128 KiB, each line up to 1,024 bytes, and each name or tag field up to 120 bytes. The combined catalog accepts 128 custom faces, 512 custom outfit pieces, 128 outfits and 192 KiB of metadata. A character can have up to 64 different items. Only use trusted mods. A playable record may still have its own scripts or quest behavior.
