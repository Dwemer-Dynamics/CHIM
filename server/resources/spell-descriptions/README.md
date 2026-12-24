# Spell descriptions

This immutable reference maps Skyrim.esm local FormIDs to generic spell
descriptions. It preserves the exact description text and all 102 keys from
[HerikaServer's spell SQL](https://github.com/Dwemer-Dynamics/HerikaServer/blob/5fe38b770ac5f0c989d24ae2e2e24ac758e35351/data/spell_descriptions.sql).
The donor blob is `749a95bc3d251decc20af752b14901e263d71488` and its SHA-256 is
`dd5f58e0e93b0a7c8f4eb32bbcf4fc2b7eca9d213508ef66d07e369b2c5f9968`.
The source names and line numbers remain in the
[original archive](../item-descriptions/herikaserver-5fe38b7-items-20260611005/not-shipped.json).
The full donor [MIT notice](LICENSE-HerikaServer) accompanies the data.

The spellbook formatter checks the reported origin and the active plugin
manifest before using an exact key. The catalogue can describe a spell
already present in a capture. It cannot establish ownership or current
mechanics. The archived Magelight key `000A26E2` has no ordinary spell
record in the examined Skyrim.esm and is retained for provenance.

The separate crosshair item catalogue continues to exclude these records.
