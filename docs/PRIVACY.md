# Passkey data

The plugin stores passkey public keys and IDs, a random account handle, a chosen label,
registration/last-use times, counters, AAGUIDs, backup flags and optional browser transport
hints in the site's database. Private passkey keys and biometric data stay outside this
plugin. Names and AAGUIDs do not prove a device's identity. No external verification or
metadata service is called, and no telemetry is collected.

Fresh-password/passkey proof and ceremony context use short-lived, single-use transactions.
Only token hashes are stored. Session binding is a salted fingerprint, not a raw session
cookie. Proof lasts up to five minutes and enrollment up to two minutes, capped by proof
expiry. Login uses a short-lived secure HttpOnly host-only SameSite=Strict browser-binding cookie.
Rate-limit buckets contain salted hashes of peer/submitted-name identifiers and expire
after five minutes. Identifier-free aggregate proof/failure/anomaly counters expire at
the daily boundary. No raw IP addresses or account names enter these counters. Their retention
ends on hourly WP-Cron cleanup once expired. If cron is delayed, records remain stored
longer but are unusable for authentication after expiry. Inactive plugins cannot run cleanup. Deactivation and uninstall remove the scheduled
maintenance job; activation restores it when the versioned schema is ready.

WordPress's verified personal-data export includes credential management metadata, without
keys, raw session tokens or pending proof data. If credential metadata cannot be read,
the exporter returns a `WP_Error`. WordPress stops the AJAX export so the administrator
can retry after restoring database access.

The eraser removes credentials, handles and account-bound pending transactions. A failed
deletion returns a `WP_Error` and leaves the privacy request open. Retrying from the WordPress
privacy screen runs the eraser from page one and removes any account data left by a partial
deletion. Anonymous login transactions expire within two minutes and cannot authenticate a
deleted or changed account. Deleting a WordPress user performs the same cleanup. These hooks
stay active when enrollment is disabled in plugin settings.

Passwords are checked through WordPress and are never persisted by this plugin. Existing
WordPress password recovery remains available. Passkey login creates ordinary WordPress sessions after successful verification.
Deactivation always preserves data. Uninstall preserves data by default; an administrator
can explicitly opt into deleting this site's plugin tables and settings on uninstall.
The overview explains the scope and asks for additional browser confirmation on saving.
Users, passwords and WordPress sessions remain intact; multisite cleanup is refused.
See [removal instructions](OPERATIONS.md#removal), including withdrawal of consent,
WP-CLI behavior and recovery after partial failure. Backups and database administrator logging follow the site's
own retention policy. Disable SAVEQUERIES and avoid third-party logging of auth requests
or transaction SQL. Never include proof tokens, challenges or passwords in support logs.
