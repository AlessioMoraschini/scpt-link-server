=== SCPT Link Server ===
Contributors: alessiomoraschini
Tags: chat, relay, privacy, end-to-end
Requires at least: 5.2
Tested up to: 6.7
Requires PHP: 7.2
Stable tag: 0.1.6
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Optional meeting point for the end-to-end encrypted chat of ScreepT. It cannot read messages and never stores a readable IP address.

== Description ==
Lets ScreepT contacts find and reach each other when they cannot connect directly: signed directory, live relay of encrypted sessions, sealed messages for who is away. Dashboard with online people and statistics (inline SVG, no external library). Each chat in ScreepT chooses pure peer to peer or "also through the server".

Privacy: addresses are encrypted by the app for each contact; see PRIVACY.md in the plugin folder for the GDPR notes. A suggested privacy policy text is added to Settings > Privacy.

== Installation ==
Upload the folder to wp-content/plugins, activate, open SCPT Link > Settings, then put https://your-site/wp-json/scpt-link/v1 in ScreepT (Chat > Settings > Server). Use HTTPS.

== Changelog ==
= 0.1.6 =
* Personal access codes: a list of people, each with their own code, to turn off or renew one by one. Off until you choose it.

= 0.1.5 =
* Messages wait here, sealed, for who is away, and are deleted as soon as they are received.
* Far fewer calls and database statements; limits for each person and each contact.

= 0.1.4 =
* People who are away from each other find themselves again sooner, with far fewer requests.
* The site comes first: calls without the access code are refused before the database, no request waits, and only a few at once may use it. Above that the apps are told that the server is busy.

= 0.1.3 =
* Invites by user name, encrypted for who receives them; user names keep their capital letters.

= 0.1.2 =
* Connection diary: why two apps do not reach each other, without personal data. Off by default, kept for the time you choose, at most 500 MB.
* The dashboard updates itself.

= 0.1.1 =
* Two contacts whose first attempt failed can meet again.

= 0.1.0 =
First version (not released yet).
