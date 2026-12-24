# Sample: Camp Rest

The finished plugin of [Tutorial 1](../../tutorials/1-content-only.md): content files and a tiny Papyrus
bridge, with no PHP, on plugin API 1.0.

```text
CHIM/Plugins/camp-rest/
  plugin.json                          the manifest, with the camp_made event type
  assets/lore.json                     one Oghma article
  assets/prompt_fragments.json         one prompt fragment
  assets/prompt/camp_rest_road.md      its text
  assets/scripts.json                  the "rest at camp" NPC script
  assets/triggers.json                 the trigger that starts it on camp_made
Scripts/Source/CampRestChim.psc        the bridge your own camp code calls
```

`CampRest.esp` is not included: your mod decides what "making camp" means and calls
`CampRestChim.CampMade(companion, seat)` ([Tutorial 1, step 6](../../tutorials/1-content-only.md#6-the-papyrus-bridge)).
