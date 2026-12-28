# Changelog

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
