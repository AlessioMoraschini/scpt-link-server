# Changelog

## 0.1.6
- Personal access codes (SCPT Link > People): one code for each person, with an optional end, to turn off, renew or remove without touching the others.
- "Who may use the server" is a setting: who has the code of the server (as before), also who has a personal code (to move people over with nobody
  cut off), or only who has a personal code. Nothing changes until it is chosen; the apps need no update.
- Only a hash of each personal code is kept: the code is shown once. Codes are checked before the database is opened, and one turned off stops at once.

## 0.1.5
- Messages wait here for who is away: sealed by the app, deleted as soon as the receiver has them, at most 30 days. Before, both had to be online at the same moment.
- One question for a whole device: "is there anything new?", answered from tiny files without the database. Quiet chats no longer ask one by one.
- Less work for the database: from 12 to 7 statements for a piece of chat sent, from 36 to 14 for a presence with 20 contacts.
- Limits for each person and for each contact (90 and 40 messages a minute, 200 waiting for each contact, 500 and 1 MB for each person); they are counted only
  after the signature is checked, so nobody can use up the limit of somebody else.
- The body of a request is read only when the access code is right.
- Behind more than one proxy the counter of the requests uses the last forwarded address, the one that cannot be made up.

## 0.1.4
- One presence update now tells everything about the contacts of the person (online, sealed address, who is looking for them): before it took one call for
  each contact, again and again. Only people who list each other learn anything, as before.
- "I am looking for you": an app that lost a contact says it, so the other one drops a line that only looks alive and comes back at once.
- The site comes first. No request waits on the server any more: each one held a PHP process of the site.
- Calls without the right access code are refused before the database is opened and, with the fast entry point, before WordPress is loaded. Refusals
  are only sampled in the statistics and in the diary (one every 10 seconds).
- Polls without news, almost all of them, are answered from a tiny file: no WordPress, no database.
- At most 5 requests at once go further (setting "Requests at the same moment") and at most 40 chats pass through the server ("Chats through the
  server at the same time"): above that the apps are told that it is busy and try again by themselves. Open chats go on.
- `live.php`, a fast entry point that loads only the database part of WordPress. The apps find it by themselves; the address to give them stays the same.
- The server tells the apps how often to come back: every 30 seconds, every minute with more than 200 people online.

## 0.1.3
- Invites by user name: an invite is encrypted by the app for the person who has that name and waits here (a day at most) until their app picks
  it up. The server cannot read it. Both need a user name; 5 a minute for each sender, 20 waiting for each receiver.
- User names keep their capital letters; "Mario" and "mario" are still the same name, so nobody can take a lookalike.

## 0.1.2
- Connection diary: turned on from the dashboard for 24 hours, 7 days or without an end, it says how each meeting between two apps went and which calls were
  refused and why (missing or wrong access code, wrong clock, user name taken, contact that has not turned the server on, errors of the server).
  No address, name, key or content; codes change every day; it can be copied as text.
- How long the diary is kept is a setting (never, 1 hour ... 90 days, always; 2 days at first), and it never takes more than about 500 MB: the oldest
  lines make room for the new ones.
- The dashboard updates itself while it is in sight; how often is a setting (never, 1 second ... 1 minute; 2 seconds at first).
- Saving the settings no longer loses the values that page does not show; uninstalling also removes the sealed addresses.

## 0.1.1
- Fixed: after a live connection that failed, the same two contacts could not meet through the server again.

## 0.1.0
- First version: directory with signed presence and name claims, live relay (pipe), sealed-message mailbox, rate limits,
  access code, dashboard, WordPress plugin and standalone entry points.
- Addresses are encrypted by the app for each contact: the server stores no readable IP.
- Privacy text for the site built in (Policy guide and `[scpt_link_privacy]`), erasure form, PRIVACY.md.
