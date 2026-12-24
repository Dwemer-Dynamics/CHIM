# Automatic NPC profiles

Open **Profiles → Assignment rules**. The dialog shows the order a new NPC is checked in: "A new NPC appears", each rule in turn, then "Otherwise Global". The first rule that matches gives the NPC its profile. A rule only applies when an NPC is first met. You can still change that NPC's profile later.

## Basic and Advanced

- **Basic** shows each rule as one sentence: "When a new [who] appears, give them [profile]", with an optional "Only: Anyone / Women / Men". Who can be possible followers, guards, shopkeepers, people of a race, members of a faction or the NPCs of one mod. New rules go to the top. Moving a rule (drag, or Move up / Move down) renumbers every rule 10 apart, so two rules never share a priority.
- **Advanced** shows the exact fields: name, profile, race ID, gender, class, mod plugin file, record ID, faction, priority and on/off. A rule that uses a class, a record ID or more than one "who" shows an **Exact conditions** pill in Basic and is changed in Advanced.
- A rule's name is made from its sentence unless you type one in Advanced.
- The shortcut "Possible followers" is the faction `Skyrim.esm|0005C84D` (PotentialFollowerFaction). "Guards" and "Shopkeepers" are the factions with the editor ID or game name `GuardDialogueFaction` and `JobMerchantFaction` that this server has seen. A shortcut whose faction the server has not seen yet is hidden.
- Each rule shows how many NPCs you have met it would decide now. The editor's preview says how many it catches, names some of them, and warns when a rule above takes some of them.

## How a rule matches

- Every filled condition must match. Race, gender and class use exact text, ignoring case and surrounding spaces. Race uses the identifier sent by the game, such as `NordRace`. Class uses the localized display name sent by the game.
- For placed NPCs, **Mod plugin file** means the plugin that owns the base NPC record. For an actor spawned at run time, it means the plugin that owns the decoded template record. An unknown base or template cannot match a plugin condition.
- **Record ID** is optional and requires the plugin. Enter the hexadecimal ID within that plugin, without the load-order prefix. Short IDs are padded to eight digits. The reference ID of the placed actor is separate.
- **Faction** matches any membership the game reported for the NPC, whether or not a prompt may name it. Give the faction's name (the game's or the one shown on the Factions page, ignoring case) or `Plugin.esp|0001BCC0` with the local FormID.
- The highest priority wins. When priorities tie, the rule with the lower ID (the older rule) wins. Disabled rules and rules with a deleted target profile are skipped. With no match, the NPC uses Global.
- The hidden Global profile (ID 1) is the fallback and is never a rule's target.

## Previews and counts

The counts and previews use the same match conditions as registration (`NpcProfileRuleDAO::matches()`), applied to what the server stored about each NPC you have met:

- race, gender and class, and the base record's plugin and FormID (the template's for a run-time actor), from one actor row of the NPC: the one with the lowest plugin, then reference ID, when it has several;
- the factions stored for the NPC, named as registration names them (`plugin|FormID`, game name, shown name), with today's names.

Characters made in the creator are left out, as rules never give them a profile. A preview is refused above 50,000 NPCs. Opening the dialog reads the rules, profiles, picker choices and one count of what each rule decides; it changes nothing.

## Apply to existing NPCs

Rules never change NPCs you already met by themselves. **Apply to existing NPCs** lists exactly what would change if the rules ran once now: each NPC, its current profile, the profile it would get and the rule that gives it.

- By default only NPCs with no profile are listed. **Also change NPCs that already have a profile** adds the others. The server cannot tell a profile a rule gave from one picked by hand, so check the list first.
- NPCs whose profile is locked are never changed; they are listed as skipped.
- At most 500 NPCs change at once; run it again for the rest.
- The confirmation repeats the count and the list ("Change N NPCs"). Each change goes through the same NPC save as the NPC editor. An NPC whose profile changed since the list, or whose rule now chooses another profile, is skipped and reported.
- **Undo** puts the old profiles back, only for NPCs still unchanged since the apply.
- The follower profile and each NPC's own settings are not touched.

## Starter profiles

**Profiles → Starter profiles** previews and creates the shipped starter: the
**Companion** profile and the rule **Possible followers** (faction
`Skyrim.esm|0005C84D`, PotentialFollowerFaction, priority 100, the same FormID
as the Basic shortcut and the client's `PlayerFollowers.h`). The preview shows how many NPCs you have met the rule
catches, with the same count as the rule editor.

- Create adds only what is missing. A rule is added only when no rule names the
  same faction alone and gives the same starter profile (on or off).
- A profile of yours with the same name is never changed; the starter is named
  "Followers (starter)".
- The follower profile (**While following you**) is set to Companion only when
  it is empty.
- NPCs you already met keep their profile. The result links to **Apply to
  existing NPCs**.
- **Remove starter profiles…** deletes the starter rule and each starter profile
  no NPC, rule or narrator uses, lists the ones it kept, and empties the follower
  profile when it pointed at a deleted starter.

## Rules and the follower profile

Profile rules apply once, when an NPC first registers. They never run again on their own, so a rule cannot react to an NPC joining or leaving your party.

For followers, use **While following you** at the top of the rules (the **Follower profile** setting, also under Settings → Conversations → How NPCs reply). While an NPC is in your party, that profile applies in place of its own; when it leaves, its own profile applies again. Nothing is reassigned. See the ConfigManager README, "Follower profile".

How the game decides who is in your party:

- A follower is an NPC the game flags as the player's teammate, or one in `CurrentFollowerFaction` with a rank of 0 or more. Vanilla followers, quest companions such as Serana and follower frameworks that set the teammate flag all count.
- Summoned creatures, reanimated thralls and other commanded actors also carry the teammate flag. They never count.
- A follower that is not loaded, such as one told to wait at home or left in another cell, still counts. The plugin remembers up to 16 followers. It drops one when it is seen and is no longer a follower, when another save is loaded, or after 3 game days unseen if the game no longer holds it in memory.
- When someone joins or leaves, the plugin sends a `player.action` `party_changed` event within a few seconds, so the follower profile switches without waiting for another event.

To give likely companions a profile the first time they are seen, add a "Possible followers" rule (faction `Skyrim.esm|0005C84D`, PotentialFollowerFaction). That assigns the profile at registration and stays after they leave your party. It catches a mod follower only if the mod adds it to that faction. **While following you** works for any follower the game flags as a teammate.

The release schema starts with an empty rule table. Follow the [server update and restore procedure](../../SERVER-RELEASES.md).
