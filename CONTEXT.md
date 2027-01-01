# Keeplore

Keeplore helps people understand which possessions earn their place through use. Proposal history provides additional context for deciding which items to keep or get rid of.

## Language

**Item**:
A tracked entity or object for which an interaction or use can be recorded, including games and other item types. Any such item can also have proposal outcomes recorded. Deleting an item deletes its uses and item proposals; a proposal where it was the item chosen instead keeps the name.
_Avoid_: Game (when referring to all supported item types).

**Type**:
One of the owner's own categories for items, such as table game, book or film. Each item has at most one. Deleting a type moves its items to another of the owner's types or leaves them without one.
_Avoid_: Artifact type, ObjectType.

**Items page**:
The owner's browsing page, whose filters determine its controls, navigation, columns and asynchronously loaded Item rows. Empty or blank Type choices on the initial form are omitted from its later data request, which selects all the owner's Types again: with Types it excludes untyped Items, while without Types it can include them; a direct data request with an explicit blank Type choice can include untyped Items.

**Edit Item page**:
The owner's page for changing one Item and viewing its BGG ratings, Use history, Item proposal history and merge choices. A refused save keeps the submitted values visible alongside the stored history.

**Item tag**:
One of the owner's free-form labels on an item, such as portable or beach-safe, stored lowercase with spaces collapsed and at most 64 characters. Distinct from BoardGameGeek's own categories. Every read and write of them goes through the Items module, scoped to the owner.
_Avoid_: Category.

**Use**:
A recorded occasion when an item was used, on a date, optionally with people, a Setting (where it was used) and notes. One Record Use submit can record several identical uses at once through its Number of uses. Every read of an owner's uses, their people, their use counts and the Setting of their most recently recorded use goes through one module, scoped to the owner. Distinct from an item proposal, which is never a use.

**Item Interactions page**:
The owner's recorded Uses filtered by Type and minimum date, with optional Item attributes and counts for distinct group-and-Setting and group/Setting/Item combinations.

**Use count**:
The number of an item's uses in a period, or in all recorded history: the owner's uses of it plus the legacy plays their own person took part in. Explore's uses by item pages show it.

**Last use**:
The date of an item's most recent use, or none if it has never been used. The use-by date, the Items page, To get rid of, Candidates, Analysis and the agent collection list all read it from one rule.

**Account**:
The Keeplore account someone registers and logs in to, holding their name, email, username and password; it owns the people list, items and Preferences. A password reset needs the key emailed to the account's address, which lasts one day and is used up by the reset. A successful reset records when the password changed and revokes the account's active Agent keys. A session or access token issued before that time, or in that same second, no longer authenticates the account, including the browser that completed the reset. A login after the reset still signs the account in.
_Avoid_: User (except in the table's name).

**Access token**:
The signed credential issued at Account login, carried by the `access_token` cookie and used for session restoration and request authentication, subject to the Account's password-reset cutoff. Distinct from an Agent key and from the PHP session it can restore.

**Agent key**:
A key the owner issues on Settings so a remote agent can read their items, uses and proposals and flip kept over HTTP, and nothing else (ADR-0002). Its token is shown once, when issued; revoking it stops it working at once. A completed password reset revokes all the account's active Agent keys; new ones can be created on Settings after the reset.
_Avoid_: API key (the master key).

**Person**:
Someone on the owner's people list who can be recorded on uses, item proposals and events. One person can be marked as the owner themself. Whether a chosen person is on the owner's people list is answered by the People module, scoped to the owner, for every module that records people. Deleting a person removes them from uses, item proposals, events and the Playgroup, deletes their Aversions, and keeps their legacy plays without them. Merging one person into another moves everything to the survivor, dropping the merged person's record where the survivor already has one for the same occasion.
_Avoid_: User (the Keeplore account the list belongs to), Player (except for an event's players).

**Playgroup**:
The people from the owner's people list whom the owner is choosing items for on Choose for group. Its size is the number of distinct people in it.
_Avoid_: User group (the page's label), Group (alone).

**Item proposal**:
A suggestion to a group to use a particular item, as observed by the Keeplore user. Its recorded outcome describes the proposal as a whole, with optional participants and a note identifying individual objections.

**Unsuccessful proposal**:
An item proposal recorded as either an explicit decline or “chose something else.” It is not a use of the item and does not restart the time since its last use.

**Explicit decline**:
A direct refusal of a proposed item, including a temporary refusal such as “not tonight,” optionally accompanied by a recorded reason. This outcome takes precedence when the group also chooses something else.
_Avoid_: Dislike (a decline does not necessarily indicate dislike).

**Aversion**:
A legacy record, from before item proposals, that a person was averse to an item on a date. It is recorded and edited only on the archived Aversion pages, and Choose for group shows the latest one. Distinct from an Explicit decline, which is the outcome of an item proposal.
_Avoid_: Response (the legacy table also holds plays), Dislike.

**Chose something else**:
A proposal outcome in which the group selected something else without explicitly declining the proposed item.
_Avoid_: Explicit decline (when another selection is the only observed response).

**Rejection count**:
The number of an item's proposals recorded as explicit declines within the selected date range, or all recorded history by default, counting each proposal once regardless of how many people objected.
_Avoid_: Combined unsuccessful-proposal count.

**Chose something else count**:
The number of an item's proposals recorded as “chose something else” within the selected date range, or all recorded history by default, counted separately from explicit declines.

**Item chosen instead**:
The alternative selected by the group, optionally recorded as an existing item or a name without adding it to the collection. Selection does not establish actual use, so recording it does not create a use or change the alternative's use history.

**App day**:
The calendar day in America/New_York that Keeplore counts today from. Every reader of today goes through one module: use-by dates, snooze-until dates, the Daily email's hour, the dates forms start with, Quick record's starting date, people-list age, the person page's age, the latest birth year People accepts, an undated Event's year, and the day the Candidates page and the uses-list hint count an interval back from. That interval is the owner's default use interval. Quick record's date starts as this day, the same day Record Use and Edit User's form start with. The browser's calendar is not a reader of today.

**Use-by date**:
The date by which an item should next be used, shown as "Interact by". With no recorded use, or a most recent use before acquisition, it is the acquisition date plus the item's interval; otherwise the most recent use plus twice the interval. An item with neither an acquisition date nor a use has none. A use-by date before today is overdue.
_Avoid_: Play by.

**Use-by queue**:
The kept items not flagged to get rid of, plus the secondary collection when asked for, each with its last use, the interval its use-by date was counted from, its use-by date, whether it is overdue, due today or upcoming, and whether it is Snoozed. The dashboard, Interact By, the daily email and notifications show it. The Interact By page reads it through the Interact By page module, which turns the page's filters into the queue's options and presents each entry as a row.
_Avoid_: Interaction queue.

**Daily email**:
The email listing the owner's overdue items, items due today and items due in the coming week from the Use-by queue, sent at the hour set in their Preferences while it is on. Nothing is sent when nothing is due.

**Native notification**:
A reminder the owner's device schedules for an item, either that many days before the use-by date, on the use-by date, or overdue (the next day, or the next device-local hour when that day has passed and the item is already overdue). The days are counted on the app day. The hour is the device's own clock, the native notification hour from Preferences. Tapping one opens Edit Item. The browser's calendar does not choose the day.
_Avoid_: push notification.

**Interaction frequency**:
An item's own interval in days. When it has one, the use-by date uses it in place of the default use interval; when it has none, the use-by date uses the owner's default use interval, including after that default changes. Saving Create Item or Edit Item without typing an interval does not give the item one. A page's interval setting changes only the default, never an item's own frequency.

**Kept**:
An item the user has chosen to keep in the primary collection.
_Avoid_: Tracked (a legacy form label for the same idea).

**Owned**:
Agent shorthand for Kept. An item is owned exactly when it is kept; format flags never affect ownership.
_Avoid_: Owned (as a separate status), In collection.

**Secondary collection**:
A separate overflow collection an item can belong to whether or not it is kept.

**To get rid of**:
An item flagged for removal, whether or not it is kept.

**Snoozed**:
An item hidden from the dashboard's priority queue until its snooze-until date, set for the owner's default snooze days or a number chosen when snoozing. The snooze-until date is counted from [the app's day](#app-day), the same day the Use-by queue compares it with, and the item shows again on that date. Snoozing changes no use and no use-by date.

**Physical item**:
An item with a physical form. Independent of whether it is kept.

**Youngest age**:
The age of the youngest person expected to use an item, as chosen on the Items page. It keeps items whose recorded minimum recommended age is at or below it; an item with no recorded minimum age is left out.
_Avoid_: Minimum age (that is the item's own recommended floor).

**Community age**:
The age BoardGameGeek's player-age poll recommends for a game, such as 6 for "6+". Search BGG's "good for ages 6+" keeps games whose community age is 6 or under. Distinct from an item's own recommended minimum age.

**Best player count**:
A player count BoardGameGeek's community voted Best for a game. An open-ended vote such as "Best with 9+" counts for every larger group, unless Search BGG is told to leave open-ended Best out; then it counts only at 9.

**Sweet spot**:
The player counts an item plays best at, recorded on the item from BoardGameGeek's Best votes or by hand, in any spelling such as "03,04", "3, 4" or "06-8". Every page that filters or labels items by it reads it from one rule. An item with no recorded sweet spot is not best at any count, and a blank sweet spot is not the count 1. Distinct from Best player count, BoardGameGeek's own community vote for a game.

**BoardGameGeek polls**:
What one BoardGameGeek poll reply says the community voted: the Best player counts, the text of those votes, the player-poll vote count, the Community age, the Sweet spot an Item records from the Best votes, and the recommended player range used to fill an Item's player counts. An open-ended vote records only its stated minimum on the Sweet spot. Create Item and the Search BGG index both read this from one module. The module does not fetch BoardGameGeek and does not store the index.
_Avoid_: BGG poll index (the stored Search BGG index).

**Candidate**:
An item's free-text note of the group and setting it is earmarked for, as in '03: Ann, Ben at home'. Blank or '0' means the item is not a candidate. Explore's Candidates page lists them, and every page that marks an item as a Candidate reads it from one rule. The Candidates page module reads the owner's filtered Items, prepares both parts of each note (Users and Group and Setting), and marks Group Date and Last use independently on or before the cutoff. It counts the owner's default use interval back from the App day to find that cutoff.

**BGG reviewer**:
A BoardGameGeek user, such as Gyges, whose ratings and comments on the owner's items are imported or entered by hand. The owner names their own reviewer on Settings, whether their own BGG account or someone else's, and may have older ones from earlier imports. Settings imports all of their ratings in the background as a **BGG import**. Items and Search BGG show one column per reviewer; Search BGG fills it from the owner's items that link to the game, kept or not.

**BGG import**:
A full import of all the owner's BGG reviewer's ratings and comments. Settings queues it, it runs in the background one at a time, and Settings shows its progress. Every read and write of it goes through one module, scoped to the owner.

**BGG rating**:
A BGG reviewer's rating, comment or both on one of the owner's items, imported from BoardGameGeek or entered by hand on Edit Item. The import never replaces a hand entry; Request data on Edit Item replaces one only when BoardGameGeek has an entry. A collection reply that is not an answer, including one BoardGameGeek has only queued, leaves the stored rating alone. An answer whose first item has neither a rating nor a comment clears an imported rating. Every read and write of them goes through one module, scoped to the owner.

**BoardGameGeek link**:
The page an item points at on boardgamegeek.com, rpggeek.com, or videogamegeek.com. It names one thing, a board game, expansion, accessory, videogame, or RPG item. The BGG average and the vote basis are stored only with a link. A typed http link or a bare host is stored as https. Anything else is no link.
_Avoid_: BGG URL, geekdo link.

**BGG average**:
BoardGameGeek's average rating for the game an item links to, copied onto the item by the BGG average import. The shown value has trailing zeros stripped, so 8 not 8.00, and a value outside 1 to 10 is not stored.

**Type for BoardGameGeek items**:
The owner's type, such as table game, for items filled from a BoardGameGeek match on Create Item, set on Settings. A type the owner already picked on the form stays. Every read and write of it goes through the Types module, scoped to the owner.
_Avoid_: BGG type (reads like BoardGameGeek's own subtype, such as boardgame or expansion).

**Preferences**:
The owner's own defaults and reminders, set on Settings: the default use interval, default snooze days, default Setting for a use, the daily email and its hour, and native notifications. Each has one default and one allowed range.
_Avoid_: Settings (the page), User settings.

**Settings page**:
The owner's page for their Account profile, Preferences, BGG reviewer, and Type for BoardGameGeek items. Its form saves each section independently through handled refusals. The page shows the current BGG import status.

**Digital item**:
An item with a digital form. Independent of whether it is kept. An item can be both physical and digital.

**Event**:
An occasion the user plans which items to bring to, such as a beach week. Each planned item can carry the event's own setting (where it will be played), a note, and a packed mark; its facts and tags are read from the item through the Items module, scoped to the owner. The players coming to it are chosen from the user's people list.

**Event plan**:
An Event's planned games as its page shows them under the chosen grouping: the groups, the plain-text list, the games that can stay home and the smaller list, the shopping list, and the players' ages. Distinct from the Event itself, which holds the planned items, players and dates.

**Event page**:
Shows one owner's Event plan and the Items and players available to add. It remembers the grouping selection separately for each Event.

**Adult**:
A player 18 or older in the year an event starts, counted from their birth year alone. An event's players are summarized as adults, then children by age.

**Players' ages grouping**:
An event's games grouped by who is coming: a group for each child's age and one for adults, each game under the youngest of them its minimum age allows. Distinct from Youngest age, which filters the Items page rather than grouping.

**Event setting**:
Where a planned item will be used at an event, such as the beach. Belongs to the event, not the item, and is distinct from a use's Setting.

**Use group**:
The People, date, and Setting saved by the last Use from Record Use, available through "Record another use with this group" with the saved date only if present and saved on the current App day. A reopened group otherwise starts on the App day, and Quick record always starts fresh and leaves the Use group intact.
_Avoid_: Group (alone; proposals and event groupings also have groups).

**Quick record**:
A use recorded without leaving the page: from the Quick record popup on the dashboard or Use By, or from Edit User's form. A quick record does not change the Use group.

**Quick item action**:
Snoozing an item, keeping or no longer keeping it, or marking it to get rid of or restoring it, without leaving the page: from the dashboard, Interact By, Items, To get rid of, Create Item's lookup or a Daily email link. Each changes only its own field of the item.

**Number of uses**:
How many identical uses one Record Use submit saves, from 1 to 20, such as two rounds of Old Maid with the same family on the same day.

**Games in each group**:
The number of planned games an event should keep in every group its grouping makes, such as 2 in each of "6 players · casual" and "6 players · main". It can hold for only some of the chosen tags, such as casual and main but not kids. Games the plan can leave home and still meet it are spare, marked "Can stay home"; a group with fewer games than the number is short and needs all of them.
_Avoid_: Minimum age (an item's own recommended floor).

**Curated collection**:
A saved list of items (UI label: Collection) for viewing, benchmarking, and culling an owner's game shelf, distinct from **Kept**, **Secondary collection**, and **Event**. Items may be kept or not kept (acquisition proposals), and each entry can carry an optional shelf tier (`front`, `bench`, `exception`, or `occasion`) and a short note. The Curated collection page prepares the owner's saved or live view per individual sweet-spot count (with role contrast and shelf tiers), compares it with Kept games, and returns the settings to remember. **My Kept Collection** uses the same games for its list and its play coverage comparison.
_Avoid_: Legacy survey tables (`collections` / `collectiontitles`).

**Occasion-buy**:
A conditional buy (`shelf = 'occasion'`) attached to a curated collection with an optional reason note and `http(s)` buy links (`Label | https://...`, one per line), to revisit before a specific gathering or event. Kept separate from active shelf counts and sweet-spot targets.

**Collection target**:
A curated collection's minimum floor per sweet-spot player count (`2..max_count`) — never a maximum cap: **flat minimum** (`≥N` everywhere), **play-proportional with unscaled top-up** (floor-1 Hamilton apportionment of a slot budget against multiplayer `≥2`-participant uses, then lifting counts below `N` to `N` without rescaling the rest), **play-proportional scaled to floor** (iterative floor-`N` Hamilton apportionment), or **custom per count** (explicit per-count targets, also usable as overrides on top of any formula mode; `0` clears a count's target).
