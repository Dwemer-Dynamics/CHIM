# ReferenceResolver: DLL contract

How the DLL tells the server about its load order, and how it sends runtime
references (`rid`) that the server turns into stable IDs.

## 1. Load order

Send it when the game starts and whenever the session or load order changes,
**before** any request that contains a `rid`.

`POST /api/v1/load-order`

```json
{
  "type": "load_order",
  "game_files": [
    { "name": "Skyrim.esm", "compile_index": 0 },
    { "name": "MyMod.esp", "compile_index": 7 },
    { "name": "Light.esl", "is_light": true, "small_file_compile_index": 1 }
  ]
}
```

| Field | Required | Notes |
|---|---|---|
| `name` | yes | File name as the game reports it. Matched case-insensitively. |
| `is_light` | no | `true` for ESL-flagged plugins. A `.esl` extension is always light. |
| `compile_index` | normal plugins | `0`–`253` (`00`–`FD`). |
| `small_file_compile_index` | light plugins | `0`–`4095` (`FE000`–`FEFFF`). |
| `partial_index` | no | Defaults to the prefix as a number (`7`, `0xFE001`). |
| `formid_prefix` | no | If sent, it must match the index (`07`, `FE001`); it is never trusted on its own. |

Send only **loaded** game files (.esm, .esp, .esl). Game files missing from the load order keep their
stored data but no runtime ID will match them until they appear again.

Responses: `200 {"type":"load_order.synchronized","game_files":N}`, `400 {"error":...}`
for an invalid load order (nothing is stored), `503` on server failure.

## 2. Runtime IDs

A `rid` is the runtime FormID as hexadecimal text: up to 8 digits, optional
`0x`, any case. The server stores and returns it as 8 uppercase digits
(`0x14` → `00000014`). Do not send it as a JSON number.

## 3. Sending references

Typed form (preferred):

```json
{ "dialogue": { "speaker": { "reference_type": "actor", "rid": "00000014" } },
  "routing":  { "listener": { "reference_type": "actor", "rid": "0700ABCD" } } }
```

Legacy form, still accepted: `dialogue.speaker_rid` and `routing.listener_rid`.
If both forms are sent they must name the same `rid`. Any `character_id` sent
by the client is ignored; the server always derives it from the `rid`.

## 4. What comes back

`dialogue.result` keeps the received `speaker_rid` / `speech.listener_rid` and
adds the resolved values:

```json
{
  "speaker_rid": "00000014",
  "speaker_character_id": 42,
  "speaker": { "reference_type": "actor", "rid": "00000014", "character_id": 42,
               "status": "resolved", "reason": null },
  "listener": { "reference_type": "actor", "rid": "0700ABCD", "character_id": null,
                "status": "unresolved", "reason": "unknown_reference" },
  "speech": { "listener_rid": "0700ABCD", "listener_character_id": null }
}
```

An unresolved actor does not reject the dialogue. `reason` is one of
`invalid_rid`, `unknown_plugin_prefix`, `unknown_reference`,
`ambiguous_reference`, `unsupported_reference_type`.

## 5. Runtime (`FF`) references

A rid starting with `FF` belongs to a form created while the game runs, not
to a plugin, so the manifest cannot decode it. An actor `FF` rid resolves
through the NPC registered for it with `npc.add`, stored in `core_npc_actor`
under `plugin = ''` with the full rid (see `../NpcRegistration/README.md`).
A resolved runtime actor has no `plugin`/`baseid`. Until the actor is
registered it is `unknown_reference`; context events keep it in
`unresolved_references` and resolve it when it is registered. Other
reference types keep answering `unknown_plugin_prefix` for `FF` rids.
