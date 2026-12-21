# Backup and restore — implementation notes

Engineering record of the backup feature: what was built, why, and what the reviews caught. The design document
was kept outside the repository; its decisions are summarised below. The owner-facing runbook (Polish) is the
*Kopie zapasowe* section of [`docs/deploy.md`](deploy.md).

## Purpose and scope

A daily OVH cron job (`backend/bin/backup.php`) creates, every ~14 days, one uncompressed tar archive with the whole
MongoDB data set (`posts`, `content_items`, `groups`, `themes`, `settings`, `users`; never `sessions` or
`login_attempts`) and the whole `uploads/` tree, and e-mails the owner. The owner downloads it with FileZilla to a
network drive. `backend/bin/restore-backup.php` restores a whole archive locally through Docker (no SSH on OVH).
Out of scope: incremental backups, off-site upload, restoring single documents, compression.

## Architecture

| Class (`backend/src/Backup/`) | Role |
|---|---|
| `BackupCollections` | The ordered list of backed-up collections (single source). |
| `CollectionCodec` | One document per line, canonical Extended JSON, sorted by `_id`; own type map keeps `{}` vs `[]`. `validate()` parses lines without writing. |
| `TarHeader`, `TarWriter`, `TarReader` | Own streaming ustar implementation (regular files only, 1 MiB chunks, checksums, prefix/name split, unsafe-name rejection). The writer is poisoned after any failed write; `addFile()` returns the bytes actually written. |
| `ArchiveValidator` | The archive layout (`manifest.json`, `db/<name>.json`, `uploads/<path>`) and the **only** full check: entry list, truncation, duplicates, unexpected entries, manifest shape, file count, total bytes, every collection line parsed. |
| `BackupArchive` | Writes the archive in one pass (collections via a temp file, then uploads, then the manifest built from what was really written) and verifies it with `ArchiveValidator`. |
| `BackupService` | Orchestration: dir checks, lock, schedule, stale `.part` cleanup, free-space estimate, write, verify, publish, rotation, notifications. |
| `RestoreService` | Guards, validation (same `ArchiveValidator`), extraction of uploads, collection replace, session wipe, index rebuild. |
| `Notifier`, `PhpMailNotifier`, `NullNotifier` | `mail()` with base64 UTF-8 subject; no e-mail when `BACKUP_NOTIFY_EMAIL` is empty. |
| `BackupServiceFactory` | The single construction path for `BackupService`, shared by `bin/backup.php` and the admin endpoint: `BACKUP_DIR` (blank → `BackupDir::default`), `BACKUP_NOTIFY_EMAIL` (empty → `NullNotifier`, invalid → `RuntimeException`), the `<api root>/backups` open_basedir hint. |
| `BackupController`, `BackupStatus` | `GET`/`POST /api/admin/backup` (see *Admin panel button* below); `BackupStatus` is the read-only view of `last-backup.json` plus the archive still on disk. |
| `BackupDir` | Default backup dir next to the site folder (api root `/home/login/site/api` → `/home/login/site-backups`). |
| `App\Support\MongoUriRedactor` | Removes credentials from any `mongodb://` / `mongodb+srv://` URI in messages (CLI output, e-mails); `message()` replaces Dotenv parse errors (which quote the raw env line) with a fixed text. Used by `backup.php`, `restore-backup.php` and `cleanup-uploads.php`. |

**Archive format 1:** plain ustar, `.tar`, mode `0600`, name `backup-YYYY-MM-DD.tar` (Europe/Warsaw). The manifest
(`format`, `createdAt`, per-collection counts, `files`, `bytes`) is written last; readers do not depend on its position.

**Schedule and state:** cron runs daily; a backup is due when no `last-backup.json` exists or ≥ 13 days 12 hours
passed since its `createdAt` (`--force` skips the check). The state file is written atomically (`.tmp` + rename) only
after the new archive is verified and renamed. Deleting the archive after download does not trigger a new backup.

**Rotation:** exactly one archive stays. The previous one is deleted only after the new one is written, verified,
renamed and the state saved. A failure at any step keeps the previous archive and state untouched.

**Notifications:** an e-mail on every successful backup and on every failure (including unwritable dir and lock
contention); none on skipped days. If sending fails, the cron output says so.

**Restore guards:** dry run by default (prints target, counts and the exact `--confirm=` value);
`--confirm=<host(s)>/<db>` must match the target computed from `MONGO_URI`/`MONGO_DB` (never with credentials);
`APP_ENV=prod` additionally needs `--production`; the whole archive is validated before any write; uploads are
extracted first (local disk) into an empty or new directory with `xb` (no overwrite, no symlink following, no `..`).

## Admin panel button

Added after the cron release: an admin-only page `/admin/kopia` („Kopia zapasowa”, nav link after „Użytkownicy”)
with the backup status and a „Zrób kopię teraz” button. It runs exactly the cron backup, with `force: true`.

**Endpoints** (inside the existing admin group in `Routes::adminRoutes`, i.e. `AuthMiddleware` + `RoleMiddleware('admin')`;
anonymous → 401, role `user` → 403 before the controller is reached):

- `GET /api/admin/backup` → `{"lastBackupAt": ISO-8601|null, "archive": {"name", "sizeBytes"}|null, "nextDueAt": ISO-8601|null}`
  (ATOM, Europe/Warsaw offset). The archive is reported only if the name in `last-backup.json` matches
  `^backup-YYYY-MM-DD\.tar$` and the file still exists, so a tampered state file cannot point outside the dir.
- `POST /api/admin/backup` → `ignore_user_abort(true)`, `@set_time_limit(0)`, `BackupService::run(force: true)`.
  200 `{"status": "done", "archive": {"name", "sizeBytes"}, "files", "mailSent"}`; lock held → 409 `BACKUP_RUNNING`;
  any other failure (including an invalid `BACKUP_NOTIFY_EMAIL`) → 500 `BACKUP_FAILED` with the Polish `BackupResult`
  message. Both errors use the standard `ApiException` JSON shape.

**Decisions:**

- **Synchronous POST.** Simplest, reuses login and roles, and the owner sees the result at once. Rejected: a secret URL
  without login (token in history and logs, anyone with it can fill the disk) and a flag picked up by the next cron run
  (the owner wants the backup now; can be added later if web timeouts happen in practice).
- **One factory for CLI and web.** `BACKUP_DIR`/`BACKUP_NOTIFY_EMAIL` and the default dir must resolve identically, or
  the button and the cron would write to different places. `public/index.php` passes `$_ENV + $_SERVER` and the same
  root used for `EnvFile::load`. The service is built lazily per request, so a bad `BACKUP_NOTIFY_EMAIL` breaks only
  this endpoint, not the rest of the API.
- **Lock contention is a flag, not message matching.** `BackupResult::$locked` is set only on the `flock` `LOCK_NB`
  failure; the controller maps it to 409.
- **Paths hidden in HTTP responses.** `BackupResult` messages are written for cron and contain absolute server paths.
  The controller replaces the backup dir, `UPLOAD_DIR` and the API root with `[katalog kopii]`, `[katalog uploads]`,
  `[folder api]` (`strtr`, longest match first; only absolute paths). The MongoDB URI is already redacted by
  `BackupService`. No archive download over HTTP — it holds password hashes and stays FileZilla-only.
- **`mailSent`** is true only when an address is configured and `mail()` accepted the message (a `done` result with a
  message means the e-mail failed).
- **Frontend error mapping** (`backup-admin.page.ts`): 409 → fixed "already running" text; status 0/502/503/504 and a
  500 **without** the API JSON body (PHP killed by the hosting time limit returns an HTML 500) → a timeout text pointing
  to e-mail, FileZilla and the cron `--force` fallback; a 500 with the API message → that message. Progress and success
  are in a `role="status"` region present from the first render; errors use `role="alert"`; focus returns to the button
  after the run.

**Limits:**

- OVH web requests have a shorter, unknown time limit than cron; `set_time_limit(0)` may be ignored. A killed run
  leaves only a `.part` (cleaned by the next run); the previous archive and `last-backup.json` stay, because rotation
  and the state write happen only after verification. The runbook points to the one-off cron with `--force`.
- A manual backup writes `last-backup.json`, so it shifts the 14-day schedule, and it replaces the single archive.
- A click while another backup holds the lock returns 409 but still sends the existing "Kopia zapasowa NIEUDANA" e-mail
  (cron relies on e-mail for every failure). Documented in the runbook; could later be skipped when `locked` is true.
- There is no client-side HTTP timeout; the browser or the OVH proxy decides when the request fails.

## Key decisions

- **Own ustar writer instead of `PharData`/`ZipArchive`.** `phar` may be disabled or restricted on shared hosting
  (and `phar.readonly` affects writing), `PharData` gives no control over streaming or per-write error checks, and zip
  needs `ext-zip` on the server. A few hundred lines of streaming tar have predictable memory, check every write, and
  GNU tar / 7-Zip can open the result.
- **Uncompressed.** Photos and PDFs are already compressed; gzip would cost CPU time on a cron with an unknown limit.
- **Collections streamed through a temp file** (`db-export.part`, mode 0600) rather than built in memory: memory stays
  constant with database size; the `.part` suffix means an interrupted run's leftovers are cleaned by the next run.
- **Daily cron + 13d12h threshold + state file.** The OVH panel cannot schedule "every 14 days"; the 12-hour margin
  absorbs cron jitter. The state file (not the archive) drives the schedule so that downloading and deleting the
  archive is allowed.
- **Single copy on the server.** Hosting quota is small; the network drive is the real history.
- **E-mail on every failure**, every night until it succeeds — a silent failure is the worst outcome.
- **Whole-database restore only.** Partial restores of related collections (posts ↔ groups ↔ uploads) would produce
  inconsistent states; the backup is for disaster recovery.
- **`confirm=<host>/<db>` + `--production`.** Typing the exact target makes a wrong `.env` file visible; production
  needs a second, deliberate flag.
- **One validator for backup and restore.** "Verified" must mean "restorable" (see review history below).
- **Uploads listed after the DB export.** A post created during the export cannot reference a photo missing from the
  archive (a photo without a post is harmless and is removed by `cleanup-uploads.php`). A file deleted between the
  listing and the copy still fails the run loudly (retried the next night) rather than being skipped silently: a
  skipped file could be referenced by the already exported database.
- **`BACKUP_DIR` must be absolute.** Cron's working directory on OVH is unknown; the error and the open_basedir hint
  print the exact fallback `<api root>/backups`, protected by `api/backups/.htaccess` (`Require all denied`).

## What the reviews caught

Per-task reviews (all fixed before the task was closed):

- Tar writer kept accepting writes after a failed entry → writer is poisoned; `close()` refuses to finalise a broken archive.
- Collections were buffered in memory → streamed through a temp file.
- Failures in the early steps (unwritable dir, lock held) sent no e-mail → every failure e-mails.
- Driver exceptions could print `MONGO_URI` with the password in CLI output and the cron e-mail → `MongoUriRedactor`
  in both CLIs and in failure e-mails; restore target is computed without credentials and supports host lists.
- Follow-up: the pre-existing `cleanup-uploads.php` cron leaked the URI the same way (uncaught driver exception), and
  a Dotenv syntax error (e.g. a space in the password) quoted the raw env line in all three CLIs → shared
  `MongoUriRedactor::message()` in every outer catch, with CLI tests for both cases.
- Restore rescanned the archive per entry (O(n²)) and did not reject duplicate entries → single-pass extraction by
  offset (`copyEntryTo`), duplicates rejected.

Final whole-branch review:

- **Important:** manifest `bytes` came from the directory listing while tar entry sizes came from `fstat` at copy time,
  and backup verification did not compare bytes while restore did. A photo replaced during the backup produced an
  archive that passed verification, replaced the last good copy, and was refused by restore. Fix: `addFile()` returns
  the written size and the manifest is built from it; `ArchiveValidator` is shared by `BackupArchive::verify` and
  `RestoreService`. New tests: file changed after listing → restore `plan()` accepts the published archive; corrupted
  `.part` → verification fails, failure e-mail, previous archive and state intact; failure in the middle of the
  collection export → no `db-export.part`, no `.part`. Each was also checked by mutation (the test fails when the fix
  is reverted).
- Minor: dead `TarReader::copyTo()` removed; relative `BACKUP_DIR` rejected with an exact suggestion; uploads listed
  after the DB export; `verify-package.mjs` also rejects any `*.part` and `last-backup.json.tmp`; docs: re-upload
  `uploads/.htaccess` from `deploy/` after a production restore (chosen over skipping it in code so that the restored
  file count still equals the count in the e-mail), photos do not show in a local test restore, disk quota vs
  `disk_free_space`, MB rounding, reserved `example.com` addresses.

## Known limitations

- ext-mongodb 1.15: a small Int64 value comes back from import as Int32 (the app only stores PHP ints, which are
  encoded as Int32 when they fit, so data round-trips).
- The OVH cron time limit is unknown; a very large `uploads/` could be cut off (no archive, no e-mail, a `.part` left
  for the next run to clean). The runbook tells the owner to check the cron log.
- `PhpMailNotifier` sets no `From:` header; OVH uses the hosting default sender, which may land in spam.
- `disk_free_space()` on OVH reports the server disk, not the account quota; a quota hit shows up as a write error.
- The schedule threshold uses wall-clock arithmetic in Europe/Warsaw (DST shifts it by ±1 h — irrelevant at 14 days).

## Running the tests

```bash
docker compose up -d mongo
docker compose run --rm php vendor/bin/phpunit                          # full suite
docker compose run --rm php vendor/bin/phpunit --filter BackupServiceTest
docker compose run --rm php vendor/bin/phpunit --filter 'BackupAdminTest|BackupServiceFactoryTest'
(cd frontend && npx ng test --watch=false)                              # includes backup-admin.page.spec.ts
node --test scripts/verify-package.test.mjs
```

The local `mongo:7` container may crash with "Too many open files" during the full suite (many databases and
indexes are created and dropped). Raise its `nofile` limit, e.g. with an override file passed as a second `-f`:

```yaml
services:
  mongo:
    ulimits:
      nofile: {soft: 64000, hard: 64000}
```

In the Docker container the suite runs as root, so one `UploadCleanerTest` permission test is skipped (the expected
"1 skipped"); a few `TarTest` cases skip themselves when `tar` or `/dev/full` is unavailable. CLI scripts can be smoke-tested
against temporary local databases only — never point tests at a non-local `MONGO_URI`.
