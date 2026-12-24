# ReplyReview

Lets the player judge stored NPC replies on Roleplay → AI Responses: rate a
reply, see which connector and model score best, and send one recorded
request to other connectors to compare the answers side by side.
The Explain button also asks a question about one recorded prompt and response.

The AI Responses list shows a Compare and an Explain button on each row (Explain
only in the views outside one playthrough). Replies are scored inside the Compare
dialog; the full rating form and the rating summary have no button on the page now,
but their routes and dialogs remain. Those dialogs live in `ui/assets/roleplay-ratings.js`:
the list adds the buttons only when that script is loaded, so removing it hides them silently.

Everything works on rows already in `core_llm_request_log` and is limited to
one playthrough, with the same rule as the AI Responses page
(`DialogueResponses::page()`): a log row belongs to a playthrough when its
`correlation_id` is a dialogue request whose payload names that playthrough.

## Ratings

- One rating per log row, in `core_reply_rating` (entity `ReplyRating`, DAO
  `ReplyRatingDAO`). Saving again replaces
  it in one insert-or-update statement, so two pages saving at once both
  succeed and the later wins; removing it deletes the row. Deleting the log
  row deletes its rating.
- `rating` is a whole number from 1 to 5. `tags` come from the fixed list in
  `ReplyRating::TAGS`. `note` (at most 2000 characters) and `expected_reply`
  (what it should have said, at most 4000) are optional and trimmed.
- The prompt and the reply are never copied into the rating.
- The edit API catalog lists `reply-rating` read-only; writes go only through
  the rating route.

## Summary

`summary()` groups the rated replies of a playthrough by connector, model and
purpose: count, average (two decimals), how many of each score and tag counts.
The period is 1, 7, 30 or 90 days back from now, by the reply's recorded time,
or all time. At most the newest 5000 ratings are counted (`truncated` says so).
No provider call.

## Comparison

`replay()` sends a recorded request again to one chosen connector through
`LlmRequestReplayer`, with a wrapper built by `LLMWrapper::forDialogue()`
(which refuses missing or unusable connectors). The answer is only a new log
row with `replay_of_id`; it is never queued for the game, never voiced, and
writes no event, memory or NPC state. Rules:

- every replay keeps its prompt and reply out of the file logs
  (`omit_payload_logs`), because the log does not record whether the
  original prompt was private;
- the answer is read back by the log ID its own recorder was given
  (`CapturingLlmRequestRecorder`), never as "the newest replay";
- a replay cannot be replayed (compare from its original instead);
- a reply without a recorded prompt cannot be replayed;
- at most 12 replays per original;
- each replay is one provider call and runs only when the player asks.

`comparison()` returns the original with its replays, oldest first, each with
its reply text and rating. On the AI Responses list a replay's dialogue
request status reads `not_sent`.

## Explanation

`explain()` sends the selected log row's recorded prompt messages, raw response
and player's question to the chosen connector using the same prompt and limits
as `tests/llm-response-explain.php`. The UI initially selects the original
connector when it is available. The player can choose another connector and
must explicitly submit the question. A missing prompt or response is refused.
Each submission costs one provider call; the request and explanation are stored
in the local LLM request log with purpose `llm_response_explanation`, kept out
of file logs, and never sent to the game. A model's analysis is not proof of
its actual reasoning. The global request-log view offers the same action for any
row, without assuming that it belongs to a playthrough.

## One paid action at a time

A replay, explanation and new summary text each hold a non-blocking file lock for their
playthrough (`cache/reply-review-{playthrough}.lock`) around the replay limit
check, the provider call and reading the answer back. A second one while it
is held is refused with 409 at once, so two pages cannot pass the limit or
spend calls together. Other playthroughs are not affected.
Global request explanations share a separate `cache/reply-review-global.lock`,
so only one such explanation can run at a time.

## Summary text

`writeInsight()` needs at least 5 ratings. It sends up to 12 replies scored 4
or 5 and 12 scored 1 or 2, with their tags, notes and wanted text, to the
Characters & World connector (`llm.character_connector_id`), else the default
background connector. It is one non-streamed provider call with purpose
`reply.rating.insight` and correlation `rating-insight:{playthrough}`; that log
row is the stored text, and `insight()` reads the latest completed one. The
prompt holds the player's notes, so it is kept out of the file logs. The text
is shown to the player only and is never added to a prompt.

## Routes

See "Reply ratings and comparison" in
[`api/v1/editing/README.md`](../../api/v1/editing/README.md). Changes must
pass `SameOriginRequest` with `X-Chim-Request: reply-review`.

## Tests

`tests/Edit/ReplyRatingTest.php` and `tests/Llm/ReplyComparisonTest.php`, on
in-memory SQLite with the fake LLM transport (`tests/Llm/Support/`). One test
also runs on a temporary PostgreSQL schema built by the real migration (it is
skipped when `config/config.inc.php` names no reachable PostgreSQL).
