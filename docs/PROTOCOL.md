# SCPT Link Server protocol, version 1

HTTP + JSON. Every call is under one base URL: `https://site/wp-json/scpt-link/v1` (WordPress) or
`https://host/scpt/index.php/v1` (standalone). Paths below are relative to it. Answers are JSON with `Cache-Control: no-store`;
errors are `{ "error": "<code>", "message": "..." }` with the HTTP status shown.

The server routes. It sees public keys, names people chose, sealed blobs and their sizes (and, like any web server, the network address of each request, which it does not store: see PRIVACY.md). It holds no secret and
cannot read a message: live chats are the apps' own Noise sessions carried through `pipe`, offline messages are sealed by
the sender with a key only the two contacts have.

When the operator sets an **access code**, every call but `GET /info` must send it in `X-Scpt-Code`; else `401 access_code`.

## Identity and signatures

A user is an ECDSA P-256 key pair made by the app for this purpose. Sent as base64 of the X.509 SubjectPublicKeyInfo (91
bytes: what Java's `PublicKey.getEncoded()` gives). **handle** = first 32 hex digits of SHA-256 of those 91 bytes: nobody can
use a handle without its key. Signatures are ECDSA with SHA-256, DER encoded (Java `SHA256withECDSA`), base64.

The signed text is UTF-8, fields joined by `\n`, no trailing newline. `ts` is unix **milliseconds**; the server accepts
±5 minutes (`400 clock`, with `time` = server seconds, so the app can see the skew).

## GET /info
`{ name, proto: 1, version, time, code_required, signatures, features: [directory,pipe,mailbox], limits: {...} }`

## POST /presence  (directory)
Announces "I am here" every ~60 s. Body: `key, handle, username, name, app, allow, sealed, ts, sig`.
- `username`: empty, or 3-24 of `a-z 0-9 . _ -`, starting with a letter/digit, **lower case** (nothing is rewritten under a
  signature). First come, first served, bound to the key: `409 username_taken` otherwise.
- `name`: display name, up to 40 characters. `app`: label such as `ScreepT 0.9.120`, `[A-Za-z0-9 ._-]`, up to 40.
- `allow`: comma separated handles (up to 200) that may see me online. Empty = nobody.
- `sealed`: `handle:blob,handle:blob`: my address (`host:port`) encrypted by the app for each handle in `allow` (base64, 16-400 characters). The server stores the blobs for `ip_ttl` seconds and hands each one only to the handle it is for. It never stores a readable address; the app learns its public address from `seen`.
- signed text: `SCPT-LINK-PRESENCE-2`, handle, ts, username, name, app, SHA-256 hex of the `allow` string as sent, SHA-256 hex of the `sealed` string as sent.
- `ts` must be greater than the previous update's (`409 stale`): old messages cannot be replayed.
- Answer: `{ ok, handle, created, seen, time }`; `seen` = the address the server sees (useful to learn one's public address).
- Errors: `400 bad_key|bad_handle|bad_username|bad_name|bad_app|bad_allow|bad_sealed|clock`, `403 bad_signature`, `409`, `429`, `503 full`.

## POST /lookup
Body: `req` (my handle), `who` (a handle or a user name), `ts`, `sig` over `SCPT-LINK-LOOKUP-1`, req, ts, who. The requester must
be registered (`403` otherwise). Answer `{ found: false }` or `{ found, handle, username, name, key, online, last_seen }`; `online` and
`last_seen` are real only when the target lists the requester in `allow` (else `false` / `0`). `sealed` (the blob the target left for the requester) is
added when there is one: only the requester's app can open it.

## POST /forget
Deletes my record. Body `key, ts, sig` over `SCPT-LINK-FORGET-1`, handle, ts.

## Live chat: pipe
Two apps that know the same secret derive the same 32-byte **token** (64 hex) and meet at it; one is side 0 and the other
side 1 (the app decides, e.g. by comparing fingerprints). The pipe carries the Noise session bytes in order; every chunk has
a sequence number starting at 1, per side.
- `POST /pipe/{token}/{side}` `{ seq, data }` (`data` base64, up to `pipe_chunk_max` characters). Retrying a seq is harmless
  (`dup: true`). `429 pipe_full` when a pipe has carried its quota.
- `GET /pipe/{token}/{side}?after=N&wait=S` returns the **other** side's chunks with seq > N (up to 64) and deletes those <= N:
  `{ chunks: [{seq, data}], peer, closed }`. `peer` = the other side polled in the last 40 s. `wait` (0..`pipe_wait_max`
  seconds) holds the request until a chunk arrives. `closed` is true once the other side closed and everything was read.
- `POST /pipe/{token}/{side}/close` tells the other side the stream ended.
- The same two apps meet with the same token until they succeed. A side that calls again after closing starts from nothing (its old
  chunks are deleted), and who arrives (`after=0`) when the other one has already left sees nobody (`peer: false`) and waits.
Pipes expire 15 minutes after their last use.

## Messages for offline contacts: mailbox
A **box** is 32 random-looking bytes (64 hex) derived by the receiver and the sender from their shared secret; its **drop** is
`hex(SHA-256(box bytes))`. Whoever knows the drop can deposit but not read; only the box reads.
- `POST /mailbox/put/{drop}` `{ blob, ttl_days }` (base64, up to `mailbox_blob_max`) -> `201 { id }`. `507 box_full|server_full`.
- `GET /mailbox/get/{box}?after=ID&limit=50` -> `{ items: [{id, ts, blob}] }`.
- `POST /mailbox/ack/{box}` `{ upto }` deletes the messages with id <= upto.
Blobs are sealed by the apps; the server cannot tell what they are.

## Limits and privacy
Per-address request limit (`429 rate_limited`; the counter is keyed by a daily-salted hash of the address, kept about an hour), presence 12/min and lookups 60/min per user. The sealed addresses of a user are
forgotten `ip_ttl` seconds after its last update; inactive users are deleted after `user_retention_days`. Statistics are hourly
counters with no identifiers.
