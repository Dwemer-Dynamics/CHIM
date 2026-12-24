# WorldManager

`WorldManagerInterface::describe($gamets, $locationName, $crosshairTarget, $observation = null, $nearbyItems = null)`
returns `location`, `hold`, `interior`, `weather`, `date`, `time`, `period` and `items`.

The location, independent crosshair item and game time come from the dialogue
request. `date` and `time`
are derived from `gamets` (GameDaysPassed × 10,000,000): gamets 0 is the
**Skyrim start date** and the fraction of the day is the time of day after it.

## Skyrim start date

The global setting `context.skyrim_start_date` (default
`0201-08-17 00:00:00`, the 17th of Last Seed, 4E 201, at midnight) is the
in-game date and time at gamets 0. Change it only when an alternate start mod
begins the game on another date. `WorldManager::clock()` adds the elapsed game
time to it, so the `<world>` section, history timestamps, memory dates, the
background-life texts and the event calendar all count from the same date.
Stored `gamets`, the game protocol and every gamets difference are unchanged;
only the written dates and times move. With the default every date is
written exactly as before.

- The value is exactly `YYYY-MM-DD HH:MM:SS`: the Fourth Era year as four
  digits from `0001`, a month 01 to 12 and a day that exists in the Skyrim
  calendar, which has no leap years (`02-29` is refused). Nothing is trimmed
  or completed, so a saved value reads back as typed. Reset in Settings
  removes the stored value and the default applies.
- The setting is read once per process, the first time a date is written.
  A value that cannot be read, or a stored value that is not a valid date
  (edited by hand, say), dates from the default instead of failing.
  `WorldManager::useStartDate()` sets it directly (tests) or, with `null`,
  makes the next date read it again; `ConfigManager::set()` does that when
  the setting is saved.
- A start time other than midnight moves where calendar days change.
  `WorldManager::calendarDay($gamets)` is the calendar day of a game time;
  history time blocks, "yesterday" in memory ages and the event calendar's
  game days use it. With a midnight start it is the whole game days passed.

## Hold, interior and weather

`hold`, `interior` and `weather` are copied from `$observation`, an optional
array the caller passes in. It does no database query, lookup or caching of
its own. `ContextManager::buildSections()` passes the dialogue request's
`location`, which the dialogue endpoint has already checked.

The observation shape:

```php
[
    'hold' => ?string,   // hold name, e.g. 'Whiterun Hold'
    'interior' => ?bool, // true inside a building or dungeon, false outdoors
    'weather' => ?string, // one of the weather words below
]
```

Every key is optional. A missing key, `null`, an empty hold, a non-boolean
`interior` or a weather word not in the list gives `null`. When `interior`
is `true`, `weather` is `null` whatever the game sends. When `interior` is
unknown, a known weather is still reported.

When the observation has a `vicinity` (`LocationManager::vicinity()`, added by
the ContextManager from the player's position), `describe()` copies it as
`vicinity`, after `location`; without one the key is absent. The prompt writes
it as a `<place>` line (see `../LocationManager/README.md`).

Weather words, as the game plugin sends them: `clear`, `cloudy`, `rain`,
`snow` (`LocationObservation::WEATHER`). `describe()` turns anything else into
`null`.

## Checking the observation

`LocationObservation::canonical($location, $field)` checks the location the
game observed. The dialogue endpoint calls it for the request's `location`,
before and after plugins change the request, and `ContextEventInput` calls
it for the payload of a `location` event. The game sends only the fields it
knows; a field that is sent must be valid, and `null` is refused:

| Field | Rule | Stored as |
| --- | --- | --- |
| `name`, `hold` | string, not empty once trimmed | trimmed |
| `location_rid`, `cell_rid` | runtime FormID | eight uppercase hex digits |
| `interior` | `true` or `false` | as sent |
| `weather` | one of the weather words, exact | as sent |
| `position` | object with a `worldspace_rid` FormID and finite `x`, `y` (`z` optional); outdoors only | rid canonical, numbers as floats |

An empty object is a valid observation with nothing known; a non-empty list is
refused. Other keys, such as `passages`, `text`, `description` or a nested
`location_id`, are left to the caller and kept. The rids belong to the current
game session; they never identify a location for the server. No length limit
is added to the size and depth limits of the request body.

The dialogue endpoint writes the canonical fields back into the request after
plugins have run and before it is stored, so the stored request and the
prompt use the same observation as the request's origin. This is the
observation of that request only: it is not checked against the save
currently loaded when the prompt is built.

In the prompt, `interior` is shown as `indoors` or `outdoors`, and is left
out when it is unknown.

## Nearby loose objects

An optional, already checked NPC observation adds `looseItems` and
`looseItemsPartial` when there are usable items. Distance is measured from the
answering NPC. The placed reference identifies the observed instance. The
active plugin prefix and local base ID identify its catalog description.
The projection keeps separate placed instances, skips the exact crosshair
duplicate, and checks the active owners and descriptions together in one
bounded query. An absent observation keeps the original world output.

Rows may carry two optional booleans. `stealing` means the player taking the
object would be theft, as the game's own Steal prompt decides. `looking_at`
marks the player's crosshair target, and at most one row may carry it. Older
plugins leave both out, which reads as false. The prompt writes them as
"would be stealing" and "player is looking at it". The crosshair item in
`items` is always marked as looked at, and takes `stealing` from its row in the
sample.

The client takes a short-lived sample when a typed or push-to-talk request
starts for a direct listener in the same loaded cell. Chim can redeem that
sample once for the final admitted listener. The two optional dialogue
observations share a 150 ms request budget. The `ground_items` part of the
NPC's `context.prompt_excluded_sections` controls disclosure to Chim and use
in the reply. The client can still hold the bounded sample briefly in memory.

Only the answering NPC receives the sample. The prompt describes potentially
visible objects, limits the escaped text to 2,000 Unicode characters, and
marks incomplete samples. The sample stays out of narrator and rechat
prompts, history, memory and full prompt logs.

# Crosshair item descriptions

Player dialogue can include a catalog description for the object under the crosshair. The DLL sends the placed `rid` and, when it knows the base form's owner, `base_rid` and `base_plugin`. Chim decodes the base against the active manifest and looks up the exact plugin and local FormID only if the owner agrees. Missing or conflicting observations keep the ordinary crosshair context. Plugins that replace the observed target cannot attach a catalog description to it.

Run `php bin/migrate.php` before updating the DLL. It imports the bundled catalog. To verify or refresh it separately from the server root, run the following commands.

```sh
php bin/item-descriptions.php verify
php bin/item-descriptions.php import --bundled --dry-run
php bin/item-descriptions.php import --bundled
php bin/item-descriptions.php status
```

Keys the catalog does not cover can get a description from the game's own item text or a picture of the item (VisionManager README, "Item descriptions"); those rows are written to `core_item_description_custom` with `origin` `game` or `picture`, never to the catalog table, and an import that describes the key removes them. A nonblank custom description wins for the same key. Removing it with `ItemDescriptionCustom::remove($plugin, $baseid)` exposes the factory text. Repeat factory imports preserve custom rows. There is no automatic import of legacy edits.

The [bundled catalog](../../resources/item-descriptions/) preserves the original text and donor license. Its manifest records the donor commit and checksums. Format 2 adds a CHIM-owned `tags` row field (pipe-separated, empty for most rows; `alcohol` on the vanilla and DLC drinks), stored in `core_item_description.tags` and read by `CharacterManager/DrunkState`. The companion audit file keeps the two ambiguous item rows and the separate spell and faction rows. The crosshair lookup uses only the exact-key item catalog.
