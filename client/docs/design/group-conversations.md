# Group conversations

With [Conversations](multi-conversation.md), choose up to six NPCs in the chat. Only the player's
choice adds a member: aiming at an NPC, saying its name or an NPC walking up never does. Returning
actors get a new joining number. Proximity alone gives no order authority. Changing exterior cells
within the same worldspace preserves eligible members. The full hearing range
controls exits. A legacy connection keeps the three-member picker.

## NPC settings in chat

In **Scene → NPCs**, open the gear beside an NPC. This leaves the group and the next speaker
unchanged. **NPC Settings** uses the wheel's eight switches for that row, including Background Life.
Changing an inherited switch sets an override for that NPC. The separate **Actions** shortcut still
uses the NPC chat opened on. **Assigned Profile** changes the selected NPC's profile.
In **Profile & Services**, **Random Model** changes the shared profile for everyone using it.

## Direct line or group line

Whether a line is for one NPC or for the group depends only on whether the player picks someone when
sending it:

- **Direct line.** The player aims at an NPC with the crosshair (or opened the chat on it), chose it in the
  Scene drawer, or starts the line with its name ("Lydia, ..."). The routing reason is `crosshair` or
  `chosen`. That NPC answers first. The line never joins or extends the group and carries no `rechat_roster`
  and no `group_orders`, so the server makes no group order plan. It still opens Rechat, open to the NPCs
  who heard it, as a line with no group chosen does. An order in it is that NPC's own. The plugin logs
  `dialogue_target listener=... reason=crosshair direct=true` (and `group_orders_skipped reason=targeted`
  when followers were nearby). An NPC talking with others nearby leaves that conversation when the player
  speaks to it directly or by voice, push-to-talk or open mic (`background_ended reason=player_address`).
  An unaimed typed line leaves it talking.
- **Group line.** The player aims at nobody. With a group chosen, the nearest member
  answers, and only members may follow up (the roster). With no group chosen, the nearest
  NPC answers and the NPCs who heard the line may follow up (Rechat with an open audience). Collective orders
  ("Everyone, wait here") are only read on a group line.

The chat header says which one the next line is: the NPC's name for a direct line, `Group: A, B` with a
chosen group, or `<name> (group: nearby)` with none.

Only eligible members who heard the qualifying line can answer a group line.

## Giving several companions orders

You can type or say "Both of you, wait here" or "Lydia, follow me. Aela, sit down."
One NPC can answer for the group. Rechat is optional. You do not need Director Mode.

- Give the order without aiming at anyone: a direct line to one NPC never carries the group roster.
- With a group selected, only those members are candidates. Otherwise CHIM uses nearby active
  followers in hearing range, including teammates. Selecting a group lets you include other NPCs.
- Use names to address a subset or exclude someone. For "both of you" there must be exactly two.
  A group larger than five, an incomplete roster or ambiguous names can prompt a clarification.
  Select a smaller group and repeat the instruction.
- Supported orders are Follow, Wait, Release, Sit, Sleep and following another member.
  Each companion can take one order per turn. Release ends a CHIM order and keeps recruitment intact.
- The server uses the configured action decision model to recognize group requests and check the
  proposed actions. Without a usable decision lane the usual dialogue flow remains in place.
  A model can misunderstand a request. The spoken reply alone does not prove an action happened.
- The decision model receives the eligible companions' profiles, feelings toward you and
  memories together in one request. It decides separately for each companion, so one can agree
  while another refuses or asks for clarification. An unanswered order is skipped.
- Only accepted orders reach the game for individual checks. A companion who declined can explain
  if they speak next. A new line or load cancels pending orders. Already applied orders keep their
  usual lifetime.

## Choosing the group

Open **Scene** in chat. Tick the box beside an NPC to add them. Untick it to remove them, or use
**End group** to clear everyone. Picking an NPC as the direct target leaves the boxes unchanged.
Return to Auto and aim away from NPCs to speak to the group.

An NPC can join when it is loaded, alive, of a kind the plugin manages, not disabled, within
`min(1024, [Context] ListenDistance)` units of the player, and registered by the server and active in
this session. The plugin checks this again when the button is pressed, so a list that went out of date
cannot add an NPC that has left.

## Who answers

While a group is chosen:

- A line aimed at an NPC, inside or outside the group, is a direct line to that NPC (see above). A line aimed at
  nobody goes to the nearest member. With no group the usual rule applies (the nearest managed NPC).
  Soulgaze, book summaries and action results keep the usual rule.
- A push-to-talk line keeps the listener chosen at key press. A direct line is sent to that NPC while it can
  still hear. A group line is sent only if that NPC is still the member of the same joining when the transcript is ready; removed, dropped, chosen again or a group that
  ended means nothing is sent and the player is told the NPC can no longer hear them. A line pinned without
  a group is likewise not sent if a group chosen meanwhile leaves that NPC out. It is never given to another NPC.
- Each turn freezes its membership. A newly joined NPC can answer only after
  witnessing a qualifying turn. Rejoining does not restore an earlier turn.
- `conversation_id` is unchanged: every line of the conversation keeps the same ID, and each line
  starts a new `chain_id`.

## Leaving and ending

The group is checked whenever it is used: when the chat opens, when a member is toggled, when a line
is sent and before a follow-up is asked for. A member that is no longer eligible (it walked out of
range, died, unloaded or lost its registration) is dropped, and the chat log says
"<name> left the group conversation." A member who comes back must be chosen again. If the member
chosen for the next follow-up has left, that exchange ends. The same check runs when a follow-up line
that is already on its way or queued is about to start: if its speaker is no longer the member captured
with the line (removed, dropped, chosen again, or the group ended), the line is skipped before it plays
and the exchange ends, through the existing Rechat start check. Lines already played and their receipts
are unchanged.

The whole group ends, with "The group conversation ended.", when the player changes cell, the game is
loaded or started, or the server connection is replaced, the same rules that start a new
`conversation_id`. A player cell change is also checked from the existing cell event, in a game-thread
task, so the line appears without waiting for the next use. Hearing still uses distance only, so
members in an adjacent exterior cell keep hearing; only the player's own cell change ends the group.

## Wire contract

A root `dialogue.request` that opts into Rechat carries, besides the unchanged `rechat_audience`, the
optional `rechat_roster`:

```json
"rechat_roster": [{"rid": "0001A694", "character_id": 11}, {"rid": "0001A695", "character_id": 12}]
```

- A group starting Rechat sends two or three distinct `{rid, character_id}` pairs by default,
  up to six on a negotiated connection. Each must be in `rechat_audience` with the same ID, including the NPC
  answering the line (`routing.listener_rid`). A chosen member that is resting, asleep or otherwise not
  in the audience is left out. With fewer than two members left, the line carries no Rechat fields.
- `rechat_audience` stays the managed NPCs who can hear, members or not. `actors.present` and the
  `rechat_hearers` of each spoken receipt are unchanged, so the server's history still records every
  NPC that was present. Choosing a group never makes an NPC a witness.
- `dialogue.rechat` and `dialogue.spoken` are unchanged. The server stores the roster with the root
  request and picks the next speaker only among members who heard every line. The plugin also refuses a
  `rechat_next` naming a non-member, closing only that exchange (`rechat_only` cancel).
- An older server ignores `rechat_roster` and may pick any hearer; the plugin then refuses a
  non-member and ends the exchange.

Request, receipt, cancel, session, epoch, chain and ordinal checks are the existing ones, so a late,
duplicate or cancelled reply of a replaced exchange is still dropped.

## Chat page (version 15)

- Native to page: `chimChatSetGroup({"page", "opening", "token", "limit", "choices": [{"rid", "name",
  "selected"}], "connection", "cell", "target"})`, sent when the chat opens and after each toggle.
  `connection` and `cell` are the conversation's server connection epoch and player cell FormID, as
  decimal text. A list for another page, opening or game token, or a malformed one, is ignored. A new
  opening clears the old list first.
- Page to native: `{"action": "group", "rid", "selected", "token", "opening", "connection", "cell"}`,
  echoing the list's `connection` and `cell`. It is refused when the opening, page load or game token is
  not current, or when the server connection was replaced or the player changed cell since that list
  (the chat then says the list was out of date and gets the current one). One press sends one command;
  the buttons wait for the next list.

## Verification

Built (Release). The page wiring was checked headless (stale lists, the limit, one command per press with
the list's connection and cell, focus). The server side was checked against a disposable PostgreSQL: two
inputs of one group conversation, where only members may answer, every NPC present keeps what it heard,
a member absent then does not, and a cancelled follow-up stays out after a late duplicate receipt.
Not verified: the native gates themselves (reconnect fence, a removed and re-chosen member, a queued
follow-up skipped at start) have no native test harness and were reviewed and built only; selecting in
the in-game chat, live hearing samples and a real server exchange need in-game acceptance. Requires the
paired chim change for the server to narrow its choice.
