# Gesture catalog

`core_gesture_variant` holds the vanilla body gestures a speaking NPC could
play. It is one global catalog, shared by every playthrough and save; there
are no per-save copies. It is a `core_` table with the usual three layers:

- mapping: `core/entities/base/AbstractGestureVariant.php`;
- application class: `core/entities/system/GestureVariant.php`;
- reads: `core/dbmanager/dao/GestureVariantDAO.php` (registered in `Database::DAOS`);
- schema and shipped variants in `core/dbmanager/schema/tables.sql` and `core/dbmanager/schema/defaults.sql`
- animation switches: `core/entities/system/GestureVariantAdmin.php` and `core/dbmanager/dao/GestureVariantAdminDAO.php`;
- test: `tests/Dialogue/GestureCatalogTest.php` (PostgreSQL, skipped without it).

The catalog lists 36 shipped variants and enables valid mappings by default.
A compatible direct NPC audio reply can carry one resolved mapping for its
opening segment. The model sees categories with at least one enabled, valid
variant and can leave the choice empty. Delivery rechecks eligibility and
picks at random within the selected category.
Game-side playback and replacement selection remain unverified.

## Source

- Donor: `Dwemer-Dynamics/HerikaServer` at
  `47eaae92c63b1e94ced94fb2139e865acffa9583`, `lib/data_functions.php`, the
  active array of `GetAnimationHex` (36 entries).
- Stock records: an offline scan of the installed Skyrim Special Edition 1.6.1170 official masters. `Skyrim.esm` contains 31 mappings. `Dawnguard.esm` supplies five exact EditorID and event matches. Modded winning overrides, actor conditions and visible playback require runtime checks.

## Columns

| Column | Meaning |
| --- | --- |
| `cue_key` | What the model would answer with, such as `applause`. Lowercase, `^[a-z][a-z0-9_]{0,47}$`. |
| `donor_identity` | The donor's name for the animation, such as `Applause1`. Unique, never changed. |
| `donor_row` | Row in the donor list, 1 to 36. Unique. |
| `donor_event` | The animation event the donor sent to the game. |
| `record_match` | How the official master IDLE record was found (below). |
| `record_editor_id`, `plugin`, `local_form_id` | The record: its EditorID, owning master, and its 8-digit FormID local to that plugin. All empty when there is no record. |
| `record_conditions` | How many conditions the record carries, from the scan. |
| `qualification_status` | `pending` (all rows today), `qualified` or `rejected`. |
| `qualification_note` | What still has to be checked in the game, or what the check found. |
| `enabled` | Whether the variant is eligible for dialogue selection. Valid shipped mappings are enabled by default. |
| `is_custom` | `false` for every donor and other pre-existing row. `true` only for a namespaced custom variant. |

`record_match`:

- `editor_id`: the scan found a record whose EditorID is the donor event.
- `event_only`: the scan found only a record that plays the donor event under
  another EditorID (`TalkingExpressive`, `TalkingHappy`, `TalkingAngry`).
  Its dialogue conditions must be checked before it is trusted.
- `absent`: no stock record. Plugin, FormID and EditorID stay empty.
- `equivalent`: not used by the stock catalog. An author who proves another
  record shows the same gesture sets this together with that record, so the
  scan's own `absent` is never mistaken for a scan match. Custom imports use
  `equivalent` because the record was supplied, not found by the scan.

Database checks: a row with no record must be `absent` and the other way
round; plugin, FormID and EditorID are all set or all empty. The enabled
constraint requires a valid mapped record and
excludes rejected variants. The switch can enable a mapped pending row without
changing its qualification. Runtime record and actor checks still apply.

`is_custom` defaults to false, so rows already stored stay stock. The
ownership check also reserves the key prefix `custom:` and donor rows
1001–1128 (128 rows, the same width as `GestureVariant::MAX_VARIANTS`).
A custom row must use a `custom:` key, a donor row in that band, `record_match =
equivalent`, a plugin basename, an 8-digit local FormID, an EditorID, an
event name and a note of at most 500 characters. Its `record_conditions`
stay empty. A non-custom row cannot take the reserved key or row band.

## Upgrades and edits

The release baseline seeds the stock variants. Use the Enabled column to change playback eligibility. The switch never
writes the stock row: `enabled` there stays the shipped default, and your choice is a row of
`core_gesture_variant_choice` (by `donor_identity`) that overrides it, removed again when you switch back to the
default. The Animations page lists such a variant as Manual.

## Adding custom clips

1. Enable the original animation mod and Animation Injector in the SE or AE profile.
2. Open **Configuration → Animations → Batch Upload**. Choose **Upload CSV** for a file or **Review preset** for a bundled pack. Review the ID, cue, gender, switch and path for each clip. Select **Import** to save the whole pack.
3. Under **Database Management**, select **Download combined patch**. Install the ZIP as a mod and restart Skyrim. It contains one generated XML file, no animations. The server needs PHP zip support.
4. Filter by **Custom** to enable clips. Followers Salute Casually and Immersive Folded Hands start disabled pending gameplay checks. Direct playback bypasses the replacer's usual conditions. Test short solo gestures on a standing NPC, including interruption and return to idle.
5. Export one mod's CSV to share it. Keep IDs unique across mods. Reimporting replaces that mod's clips: IDs that stay keep their switches, and IDs the file no longer lists are removed (the review lists them first). Replace the combined patch after adding, removing or remapping clips. Switch changes alone need no restart.

CSV columns are `id,name,category,mod,animation,gender,enabled`. Download a preset for examples.
Use one stable ID per clip, a lowercase cue such as `positive_response`, and a path starting
with `Animations\` relative to `meshes\actors\character`. Gender is `any`, `female` or `male`.
Enabled is `true` or `false`. The limits are 128 clips, 64 total categories and 16 variants per cue.
The model selects a category. Each enabled compatible clip in it has the same chance as a stock idle.

Direct clips live in `core_gesture_clip` because they have no idle record.
They share the table view and switches with stock rows. The reserved record-based custom band stays untouched.

## Reading the stock catalog

Code outside `core/entities` and `core/dbmanager` uses `GestureVariant` only:

- `GestureVariant::enabledCueKeys(int $limit = 64)`: cues with at least one
  playable variant, alphabetical, at most 64.
- `GestureVariant::pickForCue(string $cue, ?Randomizer $r = null)`: one
  playable variant of the cue at random among at most 16, or `null`. A
  malformed cue returns `null` without a query.
- `$variant->resolvedGesture()`: `cue`, `variant`, `event`, `plugin`,
  `form_id` for a later step to send; it throws for a variant that is not
  playable.
- `GestureVariant::all()` (at most 128) and `findByDonorIdentity()`.

Catalog eligibility requires an enabled, valid mapped record and excludes rejected variants. Runtime qualification is tracked separately.

## Cues

Variants share a cue only when they show the same gesture: the four applause
animations, the two far points, and the four dialogue "moving talk" variants.
Close and far pointing, sarcastic and ordinary applause, and the nervous idle
and nervous talk stay separate cues.

The three cues the answer already allows keep their meaning:

- `point_hand`: pointing with the hand at something close (`PointClose`).
  Far pointing is the separate `point_far`.
- `applause`: ordinary clapping (`Applause1` to `Applause4`). Sarcastic
  clapping is the separate `applause_sarcastic`.
- `hands_up`: raising both arms, surrender (`ArmsRaised`, `IdleSurrender`).

## The 36 variants

Seeded rows start `pending`. Valid stock mappings are enabled by default. FormIDs are local to `Skyrim.esm` except where `Dawnguard.esm` is named.

| Row | Cue | Donor identity | Donor event | Match | Record (EditorID, FormID, conditions) | To check in the game |
| --- | --- | --- | --- | --- | --- | --- |
| 01 | `arms_crossed` | ArmsCrossed | IdleExamine | editor_id | IdleExamine, 00075C3D, 2 | Winning record, speech overlap and natural exit. |
| 02 | `point_hand` | PointClose | IdlePointClose | editor_id | IdlePointClose, 000FFA0C, 0 | Winning record, speech overlap and natural exit. |
| 03 | `hands_behind_back` | HandsBehindBack | IdleHandsBehindBack | editor_id | IdleHandsBehindBack, 000B240A, 0 | Winning record, speech overlap and natural exit. |
| 04 | `applause_sarcastic` | ApplauseSarcastic | IdleApplaudSarcastic | editor_id | IdleApplaudSarcastic, 000E9312, 2 | Donor marks it continuous: loop exit and record conditions. |
| 05 | `wave_hand` | WaveHand | IdleWave | editor_id | IdleWave, 0003EA32, 0 | Winning record, speech overlap and natural exit. |
| 06 | `nervous` | Nervous | IdleNervous | editor_id | IdleNervous, 0010ACB1, 0 | Winning record, speech overlap and natural exit. |
| 07 | `hands_up` | ArmsRaised | IdleSurrender | editor_id | IdleSurrender, 00105D47, 0 | Possibly a held pose: natural return while speaking and after interruption. |
| 08 | `nervous_talk` | NervousDialogue | IdleDialogueMovingTalkA | editor_id | `Dawnguard.esm` `00018EFB`, 0 conditions | Verify gesture during speech and return to idle. |
| 09 | `nervous_talk` | NervousDialogue1 | IdleDialogueMovingTalkB | editor_id | `Dawnguard.esm` `00018EFC`, 0 conditions | Verify gesture during speech and return to idle. |
| 10 | `nervous_talk` | NervousDialogue2 | IdleDialogueMovingTalkC | editor_id | `Dawnguard.esm` `00018EFD`, 0 conditions | Verify gesture during speech and return to idle. |
| 11 | `nervous_talk` | NervousDialogue3 | IdleDialogueMovingTalkD | editor_id | `Dawnguard.esm` `00018EFE`, 0 conditions | Verify gesture during speech and return to idle. |
| 12 | `cheer` | Cheer | SpectatorCheer | editor_id | SpectatorCheer, 00066374, 1 | Winning record, speech overlap and natural exit. |
| 13 | `come_this_way` | ComeThisWay | IdleComeThisWay | editor_id | IdleComeThisWay, 000F6CCF, 0 | Winning record, speech overlap and natural exit. |
| 14 | `sarcastic_move` | SarcasticMove | IdleDialogueExpressiveStart | event_only | TalkingExpressive, 0002A060, 1 | Event match only: dialogue conditions and return to normal. |
| 15 | `applause` | Applause1 | IdleApplaud2 | editor_id | IdleApplaud2, 000D8730, 2 | Record conditions, playback and natural exit. |
| 16 | `applause` | Applause2 | IdleApplaud3 | editor_id | IdleApplaud3, 000D8731, 2 | Record conditions, playback and natural exit. |
| 17 | `applause` | Applause3 | IdleApplaud4 | editor_id | IdleApplaud4, 000D8732, 2 | Record conditions, playback and natural exit. |
| 18 | `applause` | Applause4 | IdleApplaud5 | editor_id | IdleApplaud5, 000D8733, 2 | Record conditions, playback and natural exit. |
| 19 | `drink_potion` | DrinkPotion | IdleDrinkPotion | editor_id | IdleDrinkPotion, 000D33B0, 0 | Donor warns against speaking at the same time: prop and speech. |
| 20 | `point_far` | PointFar | IdlePointFar_01 | editor_id | IdlePointFar_01, 000B8F1E, 0 | Winning record, speech overlap and natural exit. |
| 21 | `point_far` | PointFar2 | IdlePointFar_02 | editor_id | IdlePointFar_02, 000B8F1F, 0 | Winning record, speech overlap and natural exit. |
| 22 | `give_something` | GiveSomething | IdleGive | editor_id | IdleGive, 000B5E20, 0 | Prop or activity needs; whether it can run alone while speaking. |
| 23 | `take_something` | TakeSomething | IdleTake | editor_id | IdleTake, 000B5E1F, 0 | Prop or activity needs; whether it can run alone while speaking. |
| 24 | `salute` | Salute | IdleSalute | editor_id | IdleSalute, 000B240C, 0 | Winning record, speech overlap and natural exit. |
| 25 | `clean_sweat` | CleanSweat | IdleWipeBrow | editor_id | IdleWipeBrow, 000977EC, 0 | Winning record, speech overlap and natural exit. |
| 26 | `note_read` | NoteRead | IdleNoteRead | editor_id | IdleNoteRead, 00089975, 2 | Prop or activity needs; whether it can run alone while speaking. |
| 27 | `look_far` | LookFar | IdleLookFar | editor_id | IdleLookFar, 00075C62, 2 | Winning record, speech overlap and natural exit. |
| 28 | `laugh` | Laugh | IdleLaugh | editor_id | IdleLaugh, 00075C5F, 0 | Winning record, speech overlap and natural exit. |
| 29 | `clean_sword` | CleanSword | IdleCleanSword | editor_id | IdleCleanSword, 0003EA33, 3 | Prop or activity needs; whether it can run alone while speaking. |
| 30 | `warm_arms` | WarmArms | IdleWarmArms | editor_id | IdleWarmArms, 00019793, 2 | Winning record, speech overlap and natural exit. |
| 31 | `positive_response` | Positive | LooseDialogueResponsePositive | editor_id | LooseDialogueResponsePositive, 00058B45, 0 | Winning record, speech overlap and natural exit. |
| 32 | `negative_response` | Negative | LooseDialogueResponseNegative | editor_id | LooseDialogueResponseNegative, 00058B46, 0 | Winning record, speech overlap and natural exit. |
| 33 | `happy_talk` | HappyDialogue | IdleDialogueHappyStart | event_only | TalkingHappy, 00058E96, 3 | Event match only: dialogue conditions and return to normal. |
| 34 | `angry_talk` | AngryDialogue | IdleDialogueAngryStart | event_only | TalkingAngry, 0005654C, 3 | Event match only: dialogue conditions and return to normal. |
| 35 | `agitated` | Agitated | IdleCiceroAgitated | editor_id | IdleCiceroAgitated, 00103655, 0 | Winning record, speech overlap and natural exit. |
| 36 | `hand_on_chin` | HandOnChinGesture | IdleDialogueHandOnChinGesture | editor_id | `Dawnguard.esm` `0000D287`, 0 conditions | Verify gesture during speech and return to idle. |

Totals: 36 mapped variants across 29 cues, with 33 `editor_id` and 3 `event_only` matches. The scan establishes record identity and condition counts.

## Remaining work

- Observe a gesture in Skyrim, including the selected clip, speech timing and exit.
- Qualify individual variants and add more model-selectable cues when supported.
