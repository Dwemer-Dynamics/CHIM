# Conversations

Open **Settings → Global → Conversations** on the server. Multiple voice
channels are available whenever both ends support them. You can talk to
a group and request a Director scene even with **NPC conversations** off.

## Starting a conversation

**NPC conversations** is off on a fresh install. Turn it on to let NPCs
answer one another. Set **Background conversations** to zero to keep
follow-ups in your group but stop new groups forming nearby. One background
group is allowed by default, or two at most, in addition to your own.

A group starts with two idle NPCs who can hear each other and the player
can hear. The first group waits at least six seconds after loading. When
a group ends, **Next conversation delay** blocks new starts for 180 seconds
by default. An existing group continues. A passing NPC cannot answer.
A new arrival must stay close, join and hear a qualifying turn first.
Leaving and returning cannot restore a queued turn from a previous joining.

**Max turns** counts replies after the opening NPC line. The default of
two permits up to three NPC turns. Zero removes the cap and can incur
ongoing model charges. Membership changes never refresh the budget.
Aim at a member of a nearby conversation to talk to it directly: it leaves that
conversation and only it answers (see [Group conversations](group-conversations.md),
"Direct line or group line"). Speaking to it never joins the player into that group.
Other groups keep their channels.

## Choosing a reply

- **The decision model** chooses the next listener or ends the exchange. It chooses timing
  and genre in the same request. **Turn model** overrides the Decisions
  connector for this choice.
- **System** picks one of Tight, Conversational and Group for the exchange.
  The ordinary scene cue chooses genre and timing without a speaker question.
- When a choice is unavailable, the addressed eligible listener comes first,
  then the eligible listener who last spoke longest ago. The previous speaker
  cannot immediately answer. Uncertain timing means wait.

## Advanced controls

| Control | Default | Effect |
| --- | --- | --- |
| Background group size | 3 | Two to six NPCs |
| Your group members | 6 | Capacity of your group |
| Order recipients | 5 | Bound by the five native slots |
| Line start gap | 1 s | Across channels, excluding parts of one reply |
| Timing variation | 20% | Varies the gap and shortens allowed overlap |
| Overlap chance | 10% | Applies only after an overlap decision |
| Max overlap | 400 ms | Upper bound for a normal early start |
| Simultaneous voices | 4 | Includes barks and acknowledgements |
| Concurrent AI requests | 2 | One slot reserved for your reply |
| Quiet while sneaking | On | Pauses recruitment and stops follow-ups |
| Cancel on player combat | On | Cancels pending turns on entering combat |
| Strict reply | Off | Directs each follow-up to the NPC it answers |

Background volume defaults to 40% while you speak into the microphone or
your conversation plays. By default only your conversation uses native subtitles;
enable **Background Subtitles** (`[Dialogue] BackgroundSubtitles=1` in `chim.ini` or the MCM)
to show native subtitles for nearby conversations whenever no foreground line is speaking and
the speaker is within subtitle range.
A nearby line without playable audio is skipped and cannot create a memory.
Speech in a nearby group cannot issue actions or invite a private narrator.
[Director scenes](director-mode.md) require a player or plugin request.

## Upgrade

On first connection the plugin submits only explicit values from the old
settings file. Import requires a direct local connection or a connection
authenticated by the server. Remote clients without permission read the
server settings without changing them. Existing server choices win. A previous conversation count
of three means two background groups. Off stays off. Other legacy modes
select System and turn NPC conversations on. A previous unlimited turn
budget stays unlimited. Import happens once, even if settings are reset.
A server without the settings capability supports ordinary dialogue and
requested scenes but the new plugin starts no Rechat exchanges.
