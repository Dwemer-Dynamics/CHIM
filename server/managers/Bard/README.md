# Bard performances

Ask a nearby bard in normal typed or voice dialogue, for example “Mikael, would you sing
about the dragon we fought outside Whiterun?” The NPC can accept or decline. On acceptance
you hear an introduction in the regular NPC voice, then a song with vocals and accompaniment.
By default the music provider chooses the singing voice. You can match a bard to an ElevenLabs voice.

## Setup

1. Run `php bin/migrate.php` from the server directory. Configure dialogue and action decisions. The server needs PHP curl and FFmpeg.
2. For cloud music, save one matching key in **DwemerDistro Launcher → Global API Keys**. Core checks the provider and exact destination. Missing or ambiguous keys prevent cloud generation.
3. Open **Connectors → Music** after ITT. Choose **New**, name the connector and choose its service, model, style and voice conversion. Choose 10–120 seconds for ElevenLabs or 10–180 seconds for Suno and ACE-Step. MiniMax chooses its own duration. ACE-Step uses the server's loaded model.
4. Save the connector. **Generate sample** uses a fixed verse and the saved settings, even when a different connector is active. It counts towards the daily limit, may spend credits and shares a cooldown with other operator previews. Play the returned WAV in the editor.
5. Open **Global Settings → Connectors → Other connectors → Music connector**, choose a saved connector and save the settings. Only one is active. A new install selects the **Suno** preset, which needs a SunoAPI.org key; an upgraded install keeps **Off** until you choose one. Switch away from an active connector before deleting it.

Bard eligibility, autonomy, memory use, caching, cooldown and daily limits remain under **World rules → Game dialogue voice**. Earlier local builds used a provider dropdown. Recreate that choice as a saved connector and select it.

| Provider | Key |
| --- | --- |
| Suno via SunoAPI.org | Use a [SunoAPI.org](https://docs.sunoapi.org/suno-api/generate-music) gateway key for apibox.erweima.ai. A Suno subscription alone will not work. |
| ACE-Step | [Local service](https://github.com/ACE-Music/ACE-Step-1.5/blob/main/docs/en/API.md). No key needed. |
| Eleven Music | Use the existing [ElevenLabs](https://elevenlabs.io/docs/api-reference/music/compose) key with music access. |
| MiniMax Music via fal | Use a [fal.ai key](https://fal.ai/models/fal-ai/minimax-music/v2.6/api) for fal.run. |

ACE-Step defaults to `http://127.0.0.1:8026`, where the DwemerDistro launcher's **ACE-Step music** component
serves it. Change the origin in the connector editor.
Use HTTPS or loopback HTTP. CHIM sends no key, so the ACE-Step server must accept requests without one.

## Match a bard to an ElevenLabs voice

Set **Voice conversion** to **ElevenLabs** on the music connector. This is optional and defaults to Off.
In **Edit NPC → General → ElevenLabs singing voice**, choose a value and save the NPC.

- Leave it blank to keep the original singer. No conversion calls are made.
- Older `auto` settings keep the original singer.
- Enter an authorised ElevenLabs voice ID to use that voice with any speech connector.

To create a voice from a WAV you have permission to use, run this once from the server directory.

```sh
php bin/bard-preview.php --clone-authorised-wav "Bard voice" "/path/to/clean-sample.wav"
```

This uploads one WAV (up to 24 MiB) and creates a persistent voice in the ElevenLabs account.
Complete any required verification there, then put the returned ID in the NPC field. Existing
account voices need no upload. Game dialogue never creates voices or sends local speech samples.

Conversion needs PHP zip, FFmpeg and one global ElevenLabs key with stem separation and Voice
Changer access. Creating a voice also requires voice creation access. For each new performance,
CHIM sends the generated mix to ElevenLabs, even for local ACE-Step music. It separates the
instruments and vocals, applies Voice Changer v2 in singing mode to the vocals, then remixes
locally. These two extra requests can cost credits. The daily limit counts songs, not API calls.
A failed conversion cancels the song. It never silently substitutes the original singer.
The voice ID is part of both the song cache and the idle repertoire. The operator's generic
song preview has no NPC and uses the original singer.

## Who can sing

The game checks the Bard class, BardSingerFaction and JobBardFaction. This also covers modded
NPCs using those records. **Bard capability** on an NPC or profile can explicitly allow or deny
performances. **Restrict songs to bards** defaults to on. Instrumental-only actors, seated speakers,
combatants and actors with weapons drawn do not offer a vocal performance.

The built-in `perform_song` action uses the normal action gates and resolver. The server checks
that a direct request asks for a performance now. A gesture, a topic mentioned in passing,
Auto Chat or a plugin command cannot directly start generation. The player performs songs through
the chat's Perform mode instead (below), never through this action.
The verse uses the request and bard name. **Use memories in songs** also supplies the spoken
introduction, which can include events the NPC remembers and shares. The verse writer does
not fetch private diaries. Only the verse and musical directions go to the music service.

## Perform mode

The player can perform too. In the chat, choose **Mode → Perform**, type what the song is about and
press Enter. The chat closes and a notice says the song is being composed. The verse writer uses the
player's name as performer, the active music connector records the song, and the song plays in the
player's voice with lyric subtitles. The player plays no lute idle or other animation. It is a chat mode, not an action: no NPC or dialogue
model can start it, and it has no entry on the Actions page.

- The game offers it when the server reports `player_song`, a game is loaded, and the player is not
  in combat, mounted or holding a drawn weapon. The server refuses it while the music connector is Off.
- Each request writes a new song. **Reuse bard songs** does not apply. The daily limit, the
  five-minute cooldown (the player counts as one singer) and the one-job-at-a-time lock still apply.
- The song is saved in **Roleplay → Songs** with the player as performer.
- Once the song has played to the end, the NPCs who were nearby, at most 12, get one public event
  with the title and lyrics, so they remember it. An interrupted song is not remembered.
- A load or a new game drops the song. Perform takes one song at a time.
- Only the topic and the verse leave the server, as for NPC bards.

The route is `POST /api/v1/music/perform` (`start`, then `performed`); the song arrives in a
`player_song` message. See [music/perform.php](../../api/v1/music/perform.php).

## Roleplay → Songs

Open Songs beside Diaries. Search by title, lyrics, performer or location, filter by bard or
playthrough, and mark favourites. Select a song to play or pause it. The player provides seeking,
volume and a WAV download. Delete permanently removes the library entry and its playback copy.

Recorded shows the in-game date when the bard first performed the song. Replays keep that date.
Older songs with no game timestamp show Unknown.

The library keeps completed game generations in PostgreSQL, even when reuse is disabled.
Deleting a playthrough removes its songs. Clearing temporary audio does not. A minute of audio
adds about 2.9 MB before database overhead. Previews and older cache-only files are excluded.

With reuse on, ask the original bard to sing a saved title again. The same playthrough, connector
settings and singing voice can replay it without another music job. Changing any of them can
produce a new song. The provider list reports key matches, not a live authentication check.

## Autonomy and costs

**Autonomous bard songs** defaults to off. When enabled, NPC conversations can generate songs
if the responding bard's profile also allows Rechat actions. In an inn, the normal idle NPC system
can select a bard to reprise their most recent cached song. Idle comments need a nonzero bored
event chance and the Director connector. Their 15-second window only permits local replay.
Turning on autonomy does not schedule separate polling or change who gets the idle turn.

By default each bard waits five minutes between new songs. The server allows five generation
attempts per UTC day. A zero daily limit allows cached playback only. Failed or interrupted calls
may still incur charges. Limits count requests, not currency. The server processes one generation
at a time and never automatically switches paid providers.

**Reuse bard songs** defaults to on. A repeated request for the same NPC, playthrough, provider
and memory setting can reuse the WAV and lyrics. Renaming a connector preserves its repertoire. Switching connectors or changing audio settings or the singing voice selects a separate repertoire. The cache contains game data. Deleting the
whole cache also clears the local usage ledger. Music generation times out after 180 seconds.
The client uses spatial NPC playback and tries Skyrim's lute idle where the actor is free.
A new turn, combat, losing the actor or a load can interrupt the performance.

## Operator preview and game checks

From the server directory, a local operator can run `php bin/bard-preview.php --generate "Winter in the Pale"`.
This can spend credits and counts toward the daily limit. It prints the WAV path without creating
a game turn. Preview songs stay out of the in-game repertoire.

1. Ask a bard by voice and text. Verify the introduction, singing, instruments, lute, subtitles and distance falloff.
2. Check a non-bard and a denied bard. Explicitly enable a modded performer and ask again.
3. Repeat the request and check cache reuse. Test a zero generation limit and a missing key.
4. Interrupt generation and playback. Check combat, menu pause, cell change, speaker unload and save loads.
   Confirm the lute clears, the regular schedule resumes and no stale song plays.
5. Enable autonomy and verify a Rechat request and an idle inn reprise with no new music job for the reprise.

## Music connector icons

The server serves all four icons locally. ElevenLabs reuses the existing connector icon.
The Suno and MiniMax icons come from [Lobe Icons](https://github.com/lobehub/lobe-icons)
([MIT license](../../ui/assets/connector-icons/LICENSE-LobeHub.txt)).
ACE-Step uses the [ACE Music project avatar](https://github.com/ACE-Music).
