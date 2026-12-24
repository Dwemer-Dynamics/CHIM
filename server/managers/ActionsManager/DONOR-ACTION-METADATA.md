# Donor action metadata import

Pinned donor: HerikaServer `2bdde7173c133a70153a80a17d415c2767c689d1`.

`data/core_action_seed.sql` stores these six functions without `metadata.custom_config`. Fares and driver lists in that seed are `editor_fields` defaults. An operator value is written only by merging it into `metadata.custom_config`. `core_action_custom.metadata` keeps that object.

| Donor code | Core id | Explicit `is_activated` | Explicit `metadata.custom_config` |
| --- | --- | --- | --- |
| `WaitHere` | `wait_here` | `enabled` | none |
| `GoToSleep` | `go_to_sleep` | `enabled` | none |
| `TakeGoldFromPlayer` | `take_gold_from_player` | `enabled` | none |
| `RentRoom` | `rent_room` | `enabled` | `cost_gold` |
| `HireCarriage` | `hire_carriage` | `enabled` | `cost_gold`, `allowed_npc_names` |
| `HireFerry` | `hire_ferry` | `enabled` | `cost_gold`, `allowed_npc_names` |

A present custom value is proposed when `ActionMetadata::checkEdit` accepts it, including a value equal to the declared default. `ActionMetadata::nextOverrides` then omits that default from the stored object. An explicit `RentRoom` `custom_config.cost_gold` of 10 clears a stored override such as 23, and the effective fee is 10. Reversal posts the prior supplied 23. An absent key and an `editor_fields` default are not proposed. Any other `custom_config` key, a list of names, a numeric string, or a non-integer fare refuses the whole row. Descriptions, scopes, parameter templates, scripts, and action-name aliases are not edit fields. A prior `supplied` value equal to the declared default is rejected, because the store never keeps that override.

`editBatch(array $preview, int $expectedRevision)` and `reversalBatch(array $preview, int $expectedRevision, ?bool $suppliedBefore)` remain the single-`WaitHere` helpers. They still take the preview array they already took. For the pinned Wait Here seed at revision 0, the apply batch uses `"expected_revision": 0` and `"set": {"enabled": true}`. An explicit donor false uses `"enabled": false`. A saved null resets `enabled`. A saved false sets `"enabled": false`. The rollback revision is the revision in the saved response.

`plan(string $donor, string $format, array $snapshots, ?array $applied = null, string $filename = ''): array` is what the four- and five-argument shell commands print. The shell itself is in the donor section of `managers/ActionsManager/README.md`. `$format` is `csv` or `records`. `plan` re-reads `$donor` with the same bounds as `previewCsv` and `previewRecords`. It does not accept a preview document. `$filename` is the donor basename. `$snapshots` is the list of `action` objects from `GET /api/v1/edit/action-metadata/core/{id}`, one for every proposed action and no others, captured together before any write and passed through unchanged. The useful fields are `id`, `revision`, `problems`, and `fields.<name>.supplied`. `revision` becomes `expected_revision`.

A snapshot whose `problems` is not an empty list, or whose `supplied` value is not one the store would have kept, throws before a batch is returned. Malformed donor text, a malformed action read, a repeated id, a snapshot that is not exactly the proposed ids, and a revision that cannot be incremented throw as well. An unsupported script-proxy row stays out of the batch and does not drop the other proposals. `plan` checks that the copy is coherent with the derived edit. It does not prove the snapshot came from the server.

With `$applied` omitted, the result is the review and the apply body. `current` is the effective pre-apply value. `proposed` is the donor value. `after_supplied` is null when the donor value equals the declared default. `transition` is `same` when stored overrides do not change, `insert` when the first row is created at revision 1, and `increment` when a stored row changes. A change that would increment `PHP_INT_MAX` throws. Before the apply body is returned, `plan` builds the rollback from those predicted actions and requires `ActionMetadataEditor` to accept it. Two 1024-character rosters of astral characters can exceed that editor's 16 KiB limit once JSON escapes non-ASCII, and then `plan` returns no apply body.

```json
{
  "kind": "donor_action_migration_plan",
  "phase": "apply",
  "pinned_donor": "2bdde7173c133a70153a80a17d415c2767c689d1",
  "outcome": "ready",
  "side_effects": false,
  "apply": false,
  "review": [
    {
      "owner": "core",
      "id": "rent_room",
      "donor_code": "RentRoom",
      "expected_revision": 3,
      "revision_after": 4,
      "transition": "increment",
      "fields": [
        {"name": "cost_gold", "current_supplied": 23, "current": 23, "proposed": 10, "after_supplied": null}
      ]
    }
  ],
  "batch": "{\"changes\":[{\"owner\":\"core\",\"id\":\"rent_room\",\"expected_revision\":3,\"set\":{\"cost_gold\":10},\"reset\":[]}]}"
}
```

1. Preview the donor file with three arguments. Continue when `outcome` is `preview` and `proposals` lists the edits to post. The diagnostics you expect remain on the records. A refused preview has no plan.
2. Save each proposal's original `action` object in `<snapshots.json>` before changing anything.
3. Run the command with that snapshot file. Compare `current` and `proposed`. Post `batch`, not the plan document, to `POST /api/v1/edit/action-metadata/batch`. `409` with `stale_revision` writes nothing.
4. On `200`, save the response body unchanged: `{"actions": [<action>, ...], "changed": <bool>}`. Keep the snapshot from step 2. A later GET is not the revision source.
5. Call `plan` again with the same donor bytes, filename, and snapshots, and pass that body as `$applied`. Do not copy the new revisions into a fresh snapshot. Each returned action must equal the projection of the pre-apply read after that edit, in proposal order. `changed` must be true only when some transition is not `same`. A stale snapshot or any other response throws, and no rollback batch is returned.
6. When `changed` is false, stop. When it is true and you need to undo, post the rollback `batch`. `phase` is `rollback`. `review` is the same array as the apply phase. `changed` is the flag from the saved body. `expected_revision` is `actions[n].revision`. `null` supplied resets that field. Any other prior supplied value is posted back. For the example above, that batch is `{"changes":[{"owner":"core","id":"rent_room","expected_revision":4,"set":{"cost_gold":23},"reset":[]}]}`. `plan` does not apply it.
