# Privacy and GDPR notes for operators

*Technical notes, not legal advice. Whoever runs a server is the data controller for it: have your own privacy policy checked.*

## What the server holds, and for how long
| Data | Readable by the server? | Kept |
|---|---|---|
| Public key and its handle (hash), user name and display name chosen by the person, application label, first/last seen, update counter | yes (pseudonymous; names can identify a person) | until `user_retention_days` (90) without activity, or until the person leaves or you remove them |
| List of handles of the contacts a person allows ("allow list") | yes (who may see whom: a social graph of pseudonyms) | with the record |
| The person's address (IP:port) | **no**: encrypted by the app for each contact with a key only the two share | `ip_ttl` (10 min) after the last update |
| Live chat data (pipe) | **no**: end-to-end encrypted, opaque; only its size and timing are visible | until picked up, at most `pipe_ttl` (15 min) |
| Sealed invites by user name, with the handles of who sends and who receives | **no** for the invite: encrypted for the receiver; the handles are pseudonymous | until picked up or expired (at most 1 day) |
| Sealed messages for who is away (letters), with the handle of who left them and a random name for the box | **no** for the message: sealed by the apps, and padded; the handle is pseudonymous | until the receiver has them on their device, at most 30 days |
| List of people with a personal access code (only if you use it) | the name or note you write, when the code was made and when it ends; of the code only a hash. The server does not record which code was used by which key | until you remove the person |
| Rate-limit counters | a daily-salted hash of the address, never the address | about 1 hour |
| Small files that spare the database (`uploads/scpt-link`) | only a number and a time for each live chat; their names are hashes | until `pipe_ttl` (15 min) after the last use |
| Statistics (dashboard) | counters per hour, no identifiers | `stats_retention_days` (120) |
| Connection diary (off by default) | results of the calls and of the meetings, with a code per device or meeting made with a random secret that is deleted the day after; no address, name, handle, token or content | `diary_keep` (2 days; from never to always), at most `diary_max_mb` (500 MB) |

The server never stores a readable IP address. It does see the address of every request while it is served, as any web server
does: **your web host's access logs and any security plugin keep them** according to their own settings. Configure those
(retention, anonymisation of the last octet) and list them in your policy.

## What the server can still infer (metadata)
Which pseudonymous handles are online and when, who allows whom, and, from host logs plus timing, which network addresses
met at the same pipe. It cannot read content or learn a person's real address from the database. State this honestly to users.

## Checklist (GDPR, EU/EEA)
1. **Roles and basis**: you are the controller; basis: contract/service requested (Art. 6(1)(b)) and legitimate interest in secure operation (6(1)(f)). Users opt in per chat inside ScreepT and see a warning before.
2. **Information (Art. 13)**: publish a privacy policy. The plugin carries the text for this server (English or Italian, filled with your site name, contact and retention settings): see *Settings > Privacy > Policy guide*, or put the shortcode `[scpt_link_privacy]` in your privacy page.
3. **Hosting**: use HTTPS only. Your host processes the data for you (it is your *processor*, Art. 28): most hosts include the required terms in their standard contract or customer panel, so normally there is nothing to sign: check that they do, and where the servers are (transfers outside the EEA).
4. **Rights**: access/erasure: a person can delete their record from ScreepT (turn the server off or change it); you can remove one from *SCPT Link > Settings > Remove a person* (WordPress) or by deleting the handle's rows. Nothing else identifies a person.
5. **Records (Art. 30)** and security measures: this file and `PROTOCOL.md` describe them; keep the access codes private, and turn off the personal code of who leaves; update PHP and WordPress.
6. **Breach**: the database holds no message content and no readable address; a leak exposes pseudonymous keys, names and allow lists.
7. A DPIA is normally not needed for this scale; reassess if you run it for many people.

## Licence
GPL-2.0-or-later, no third-party code or libraries. ScreepT (the client) is separate software with its own licence.
