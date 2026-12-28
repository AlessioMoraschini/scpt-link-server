# SCPT Link Server protocol, version 1

HTTP + JSON. Every call is under one base URL: `https://site/wp-json/scpt-link/v1` (WordPress) or
`https://host/scpt/index.php/v1` (standalone). Paths below are relative to it. Answers are JSON with `Cache-Control: no-store`;
errors are `{ "error": "<code>", "message": "..." }` with the HTTP status shown.

The server routes. It sees public keys, names people chose, sealed blobs and their sizes (and, like any web server, the network address of each request, which it does not store: see PRIVACY.md). It holds no secret and
cannot read a message: live chats are the apps' own Noise sessions carried through `pipe`, offline messages are sealed by
the sender with a key only the two contacts have.

When the operator asks for an **access code** (`code_required` in `GET /info`), every other call must send one in `X-Scpt-Code`; else `401 access_code`.
It is the one code of the server or, when the operator keeps a list of people, a personal one: for the app there is no difference.

## Identity and signatures

A user is an ECDSA P-256 key pair made by the app for this purpose. Sent as base64 of the X.509 SubjectPublicKeyInfo (91
bytes: what Java's `PublicKey.getEncoded()` gives). **handle** = first 32 hex digits of SHA-256 of those 91 bytes: nobody can
use a handle without its key. Signatures are ECDSA with SHA-256, DER encoded (Java `SHA256withECDSA`), base64.

The signed text is UTF-8, fields joined by `\n`, no trailing newline. `ts` is unix **milliseconds**; the server accepts
±5 minutes (`400 clock`, with `time` = server seconds, so the app can see the skew).

## GET /info
`{ name, proto: 1, version, time, code_required, signatures, features: [directory,pipe,invites,contacts,letters,news], limits: {...} }`

## POST /presence  (directory)
Announces "I am here" every ~60 s. Body: `key, handle, username, name, app, allow, sealed, ts, sig`.
- `username`: empty, or 3-24 of `a-z A-Z 0-9 . _ -`, starting with a letter/digit. Kept as written, compared without case (0.1.2 and older
  refuse capital letters). First come, first served, bound to the key: `409 username_taken` otherwise.
- `name`: display name, up to 40 characters. `app`: label such as `ScreepT 0.9.120`, `[A-Za-z0-9 ._-]`, up to 40.
- `allow`: comma separated handles (up to 200) that may see me online. Empty = nobody.
- `sealed`: `handle:blob,handle:blob`: my address (`host:port`) encrypted by the app for each handle in `allow` (base64, 16-400 characters). The server stores the blobs for `ip_ttl` seconds and hands each one only to the handle it is for. It never stores a readable address; the app learns its public address from `seen`.
- signed text: `SCPT-LINK-PRESENCE-2`, handle, ts, username, name, app, SHA-256 hex of the `allow` string as sent, SHA-256 hex of the `sealed` string as sent.
- `ts` must be greater than the previous update's (`409 stale`): old messages cannot be replayed.
- Answer: `{ ok, handle, created, seen, time }`; `seen` = the address the server sees (useful to learn one's public address).
- With `contacts: true` (feature `contacts`, since 0.1.4) the answer also holds `contacts`: `[{handle, online, last_seen, sealed?, called?}]` for the handles of
  `allow` that list the caller too, and `every`: seconds until the next update is expected. The optional `calling` (handles of `allow`, comma separated) says which
  of them the caller is looking for and cannot reach; they get it as `called` = seconds ago. It is replaced at every update and forgotten with `online_window`.
- `invites` is added to the answer when some are waiting: `[{from, username, name, blob}]` (see invite). They come again until `invite/done`.
- Errors: `400 bad_key|bad_handle|bad_username|bad_name|bad_app|bad_allow|bad_sealed|clock`, `403 bad_signature`, `409`, `429`, `503 full`.

## POST /lookup
Body: `req` (my handle), `who` (a handle or a user name), `ts`, `sig` over `SCPT-LINK-LOOKUP-1`, req, ts, who. The requester must
be registered (`403` otherwise). Answer `{ found: false }` or `{ found, handle, username, name, key, online, last_seen }`; `online` and
`last_seen` are real only when the target lists the requester in `allow` (else `false` / `0`). `sealed` (the blob the target left for the requester) is
added when there is one: only the requester's app can open it.

## POST /invite  (feature `invites`)
Leaves an invite for somebody found by user name. Body: `req` (my handle), `who` (their handle, from `lookup`), `ttl` (60-86400 seconds),
`blob` (base64, up to 6000), `ts`, `sig` over `SCPT-LINK-INVITE-1`, req, ts, who, ttl, SHA-256 hex of blob. Both must have a user name. One
invite for each sender and receiver: a new one takes the place of the old. `201 { ok }`; `403 no_name|bad_signature`, `404 unknown_user`,
`429`, `507 invites_full`.

The blob is base64 of: 91 bytes X.509 public key of a one-time P-256 key + AES-GCM of the invite text, with key SHA-256 of
`SCPT-Link/server-invite/v1|req|who|` + one-time key + receiver key + ECDH secret. The server never holds what opens it. It does say
which key a name belongs to: the safety number of the chat shows if it lied.

`POST /invite/done` `{ req, who, ts, sig }`, `sig` over `SCPT-LINK-INVITE-DONE-1`, req (the receiver), ts, who (the sender): deletes it.

## POST /forget
Deletes my record. Body `key, ts, sig` over `SCPT-LINK-FORGET-1`, handle, ts.

## Live chat: pipe
Two apps that know the same secret derive the same 32-byte **token** (64 hex) and meet at it; one is side 0 and the other
side 1 (the app decides, e.g. by comparing fingerprints). The pipe carries the Noise session bytes in order; every chunk has
a sequence number starting at 1, per side.
- `POST /pipe/{token}/{side}` `{ seq, data }` (`data` base64, up to `pipe_chunk_max` characters). Retrying a seq is harmless
  (`dup: true`). `429 pipe_full` when a pipe has carried its quota.
- `GET /pipe/{token}/{side}?after=N&wait=S` returns the **other** side's chunks with seq > N (up to 64) and deletes those <= N:
  `{ chunks: [{seq, data}], peer, closed, next }`. `peer` = the other side polled in the last 40 s. `wait` was the seconds to hold the request; since 0.1.4 no
  request waits (`pipe_wait_max` is 0) and `next` is the shortest pause, in milliseconds, before asking again. `closed` is true once the other side closed and everything was read.
- `POST /pipe/{token}/{side}/close` tells the other side the stream ended.
- The same two apps meet with the same token until they succeed. A side that calls again after closing starts from nothing (its old
  chunks are deleted), and who arrives (`after=0`) when the other one has already left sees nobody (`peer: false`) and waits.
Pipes expire 15 minutes after their last use.

## POST /news  (feature `news`)
One small question for a whole device: `{ pipes: "token/side/after,...", mail: "drop,..." }` -> `{ pipes: [i...], mail: [i...], next }`, the positions in the
two lists that have something new. It is answered from small files, without the database (only now and then a single statement says that the resting
pipes are still in use). An app with quiet chats asks this and polls a pipe only when it is named. `next` = the shortest pause before asking again, in
milliseconds: it grows with the people online. `404 no_news` when the server cannot keep those files: then every pipe is polled as before.

## Messages for who is away: letters  (feature `letters`)
The receiver makes a random **box** (32 bytes, 64 hex) for each contact and gives the secret it comes from to that contact inside the encrypted chat; its
**drop** is `hex(SHA-256(box bytes))`. Who knows the drop can leave letters, not read them; only the box takes them. The box of a contact changes with
the sessions of the chat.
- `POST /mail/put` `{ req, drop, ts, blob, sig }`: `blob` is base64, up to `mailbox_blob_max`; `req` is the handle of a registered user, who signs
  `SCPT-LINK-MAIL-1 \n req \n ts \n drop \n hex(SHA-256(blob))` -> `201`. `429 rate_limited`: `rate_mail` (90) a minute for each person and `rate_mail_box` (40)
  for each contact, counted only after the signature is good, so nobody can use up the limit of somebody else.
  `507 box_full | sender_full | server_full`: no room until something is taken (200 letters for each contact, 500 and 1 MB for each person, 50 MB in all).
- `POST /mail` `{ boxes: "box:after,..." }` (at most 200) -> `{ items: [{ box, id, blob }], more }`: `box` is the position in the list. What has
  id <= `after` is deleted, so a letter goes away only when the app says that it is safe on its disk.
Letters are deleted after 30 days. They are sealed by the apps and padded to a few sizes: the server cannot tell what they are.
The old `/mailbox/...` calls are gone (`get` answers with nothing, for older apps).

## Limits and privacy
`503 busy` (with `Retry-After`): too many requests at this moment, or no room for another chat (`requests_max`, `pipes_max`). It is not a failure of the
chat: wait and ask again. `401 access_code`: stop calling until the person writes the code.

`GET /info` also tells the caller's own address (`seen`); it is not kept. It may hold `fast`: a path on the same site that speaks the same protocol and weighs much less: `fast` + `?r=/v1/...`, with the other parameters after
`&`. Never another host (the access code goes there). Go back to the first address when it does not answer in JSON.

Per-address request limit (`429 rate_limited`; the counter is keyed by a daily-salted hash of the address, kept about an hour), presence 30/min and lookups 60/min per user. The sealed addresses of a user are
forgotten `ip_ttl` seconds after its last update; inactive users are deleted after `user_retention_days`. Statistics are hourly
counters with no identifiers.
