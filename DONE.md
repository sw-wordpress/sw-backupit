# DONE

Chronological log of completed work (newest last). Test counts refer to the state at the end of each phase.

Admin build tooling: added a plugin-root `make build` entry point with automatic,
lockfile-based npm dependency installation and the existing typechecked UI build.

## 2026-10-24 – Phase 1: Core / MVP
- Analysed `PLAN.md` and `CODE-STYLE.md`; wrote `docs/implementation-plan.md` (ADRs, phases), `AGENTS.md`, `docs/rest-api.md` (REST contract), git repo, monorepo (core / restore / wordpress).
- Job engine: persistent state machine, lease/lock, checkpoints, pause/cancel/retry with backoff; resumable file scanner (canonical order, NDJSON index instead of SQLite); ZIP64 volumes with chunking of huge files; streaming resumable DB exporter (opt-in consistent snapshot); manifest v1; local verification.
- Standalone restore engine + CLI (verify, list, restore, selective, dry-run) with zip-slip / symlink / zip-bomb protection, resumable file and DB restore, wp-config rewrite.
- WordPress adapter: schema + migrations, wpdb repositories, REST API, WP-Cron watcher, WP-CLI, capabilities, settings, health. Vue 3 / Quasar / TypeScript SPA (built by a delegated frontend sub-agent), build scripts for plugin ZIP and standalone restore distribution.

## Phase 2: Storage & Recovery
- Flysystem 3 storage layer (local, SFTP, S3) with capability handling, SSRF endpoint policy, retry with backoff + jitter, upload with temp names/atomic finalisation, per-target status, remote verification (size + SHA-256, S3 via object metadata), success policies, remote catalog discovery/import, backup + chain download.
- SWBE1 streaming authenticated encryption (libsodium secretstream, Argon2id or raw key), encrypt step with decrypt round-trip proof, key providers (constant/env/stored), restore-side decryption, verification without key.
- Retention: count / age / storage / GFS, protected + newest full + chain dependencies, unreliable metadata never deleted, dry-run, executor with failure isolation, catalogs (directory, WordPress).
- Restore: serialization-safe URL/path migration (own parser, never `unserialize`), transactional resumable DB migration, table prefix migration, file comparator (merge-join in canonical order, metadata/SHA-256), selective restore, secured web wizard (token hash, rate limit, CSRF, CSP, typed confirmations, self-lock/removal).
- WordPress: storage targets (encrypted credentials), encryption keys API, e-mail notifications with de-duplication, compare/restore-prepare endpoints, WP-CLI storage/retention/compare/restore.

## Phase 3: Advanced backup
- Incremental and differential backups with a complete per-backup index (`b` references), base selection with fallback to full, chain-aware retention, restore/verification across chains, `fetch --with-chain`.
- Resumable S3 multipart upload (JSON state, part granularity), step-level hook events (`before_step`/`after_step`/`step_failed`), `docs/hooks.md`.

## Phase 4: Enterprise
- Audit log (append-only table, REST + hooks), isolated restore tests (temp dir + scratch database, documented result), background verification and scheduled restore tests, health monitor (overdue schedules, low disk), job watchdog, pre-update backups (core/plugins/themes; recency window, wait limit, optional blocking), multisite semantics (network-wide data, network admin UI, one cron watcher), immutable targets / lock periods / S3 Object Lock, load and failure tests (20,000 files, 300 MB file, concurrent workers, full disk), REST security regression tests, SPA features for all of the above (second delegated round).

## Test and quality status (end of Phase 4)
- Main PHPUnit suites (unit + integration + e2e): 133 tests green (private MariaDB and S3 mock); load suite 4 tests green; WordPress integration suite 35 tests green in single-site and multisite mode.
- PHPStan level 8: clean. PHPCS: PSR-12 (core/restore/tests) and WordPress Coding Standards (adapter) clean (documented exceptions in the rulesets).
- SPA: `vue-tsc`, ESLint, Vitest (41 tests) and production build green.

## Key architecture decisions
See `docs/implementation-plan.md` and `docs/architecture.md`: NDJSON index (no pdo_sqlite dependency), volume-granular resume, flags/lease outside the job entity, manifest written after verified artifacts and uploaded last, complete index per delta backup, network-wide data on multisite, restore never inside WordPress, secrets only as hashes/encrypted values.

## Languages and default scope (follow-up)
- gettext pipeline: `languages/sw-backupit.pot` (code + generated core message list), `.po/.mo` for de_DE, fr_FR, pl_PL, it_IT, `bin/i18n.sh pot|update|compile|check`, regional locale fallback, core/restore messages translated at presentation time, standalone wizard with its own translator and generated catalogs, SPA catalogs in en/de/fr/pl/it with Quasar language packs; guards: PHPUnit `I18nTest`, Vitest `i18n-parity.test.ts`; documented in `docs/translations.md`, enforced by `AGENTS.md`/`CONTRIBUTING.md`.
- Default scope: "everything except cache" (profile seeded on activation, API/SPA creation defaults); second seeded profile "Content update (uploads, themes, plugins)" (incremental).

## Opus re-review (correctness, security, missing features)
- Realistic read-only test against the local dev site (1.1 GB, 62,870 files, 68 tables): backup 52 s / 32 MB peak memory, deep verify OK,
  restore into a temp dir + private MariaDB byte-identical (files) and checksum-identical (tables); only files edited during the run differed.
- Core/restore fixes: retention never deletes the newest backup of any type; torn chunked files flagged; failed restore entries retried;
  restore state bound to the request; exactly-once SQL resume (transactional progress table), persisted deferred views, session settings on
  resume; ENUM/SET/FLOAT/BIT/binary keys, BIT values, DEFAULT_GENERATED columns, utf8mb4 export connection, view db qualifier; migration
  progress reset, idempotent prefix rename, wp-config warning; lease loss aborts a tick; single-use wizard token; restore notes (symlinks,
  inconsistent files).
- WordPress fixes: multisite capabilities, WP-CLI subcommand names (`list`, `run-due`), watchdog/cancel schedule status and mails, paused
  jobs count as running, serialised job start and atomic schedule claim, system-cron mode, encrypted downloads, no false "corrupt" for
  remote-only backups, pre-update backups for core updates, DST-safe schedules, web-root staging refused, settings booleans, uninstall
  cleanup, verified migrations, logged listener errors, restore-test mails.
- New: complete recovery package as one ZIP (REST `GET /backups/{id}/package`, `wp sw-backupit backup package`, SPA download menu) and
  selective database restore (`--tables`).


## Run destination and backup transfers
- Dashboard quick action: second select for the destination of a single run (as in the profile, local staging only, or one storage
  target); REST `POST /profiles/{id}/run` with `storage_target_id`, the profile is unchanged.
- Copy/move of stored backups between storage targets: core `Storage/BackupTransfer` (resumable per file, checksums verified at the source
  and on the destination, manifest last, encrypted backups stay encrypted), WordPress `Runner/TransferService` (background ticks via
  WP-Cron/system cron, worker lock, retries of temporary storage errors, cancel with cleanup, chain bases copied along and never moved,
  move removes the source copy only after verification and refuses immutable/locked sources), REST `POST /backups/{id}/transfer`,
  `GET /transfers`, `POST /transfers/{id}/cancel`, `wp sw-backupit backup transfer`, SPA dialog and transfer progress panel.
- Fix: deleting a backup in the UI/REST removed only the local copy and the catalog entry; it now deletes every storage target copy, and
  refuses (409) without touching any copy when one location is immutable or within its lock period.

## 2026-10-27 – SonarQube CI configuration
- Prepared PHP/WordPress Clover coverage merging, portable report paths and a SonarQube Cloud workflow following sw-mailgate. Native PHPUnit suites and the admin frontend checks remain separate; release bundles exclude analysis output. Publication and GitHub/SonarQube runtime validation remain pending.

## 2026-10-27 – Configurable restore-test credentials
- Reproduced the CI E2E failure with a non-default private database password. The restored configuration was correct; the assertion assumed `swbi`. The test now checks the configured target password without printing that password in its assertion failure. Default and custom-credential E2E runs validate the same restore contract.

## 2026-11-05 – SonarQube findings validation
- Reviewed all 16 open findings; guarded backup download/import/catalog and wizard paths against traversal and symlinks,
  removed regex backtracking, and made Quasar card labels explicit. Found and fixed an additional SQL prefix interpolation
  in restore testing. Preserved deliberate constructor validation, keyboard-scrollable previews and nonsecurity dedupe hashes.
- Added security/UI regression tests and recorded per-finding rationale in `docs/sonarqube-review.md`. PHP and frontend line
  coverage exceed 80%; Composer style/static checks, TypeScript, ESLint, tests and production frontend build pass locally.
  Cloud analysis is pending publication; no remote issue statuses were changed.

## 2026-11-05 – CI dependency audit fix
- CI stopped before PHP tests on advisory GHSA-6prc-h956-hxjq, published November 4, affecting the AWS SDK's transitive
  `symfony/filesystem` dependency. Updated only that package from 7.4.21 to patched 7.4.23 in both Composer lockfiles.
- Production dependency audits and Composer validation pass; no advisory suppressions or dependency constraints changed.

- #2: Enforce resolved staging privacy before job creation/execution and restore preparation; never cache new public fallbacks. Existing backups stay in place. Refusals produce job/REST errors, allow cancellation cleanup and honor required pre-update backups.

- #24: Protect restore state itself on Apache/IIS, cover extensionless markers and default standalone state to private temporary storage.

- #22: Guard comparison paths before metadata classification or hashing, rejecting traversal and symlinks.
- #21: Require download capability for live comparison; retain read-only file listings and hide the comparison action from viewers.
- #4: Confirm verified backups participate in retention; document upgrade dry runs and regression-test bulk verified catalogs with chain/protection safety.
- #27: Discover storage backups on the first sheet opening; regression covered by the storage view test.
- #5: Upgrade the coupled Vite/Quasar/Vue build plugins and ESLint toolchain; retain Vitest 5, TypeScript 5.9 and strict coverage gates.
- #5 browser validation: tolerate backend profiles without optional GFS retention settings.

- #18: Resolve remaining development-tool advisories through scoped patched minimatch/glob overrides without downgrading the toolchain.
- #23: Reserve network-wide schedule/profile mutations and job execution to multisite super administrators.
- #3: Resolve release/source autoloaders and register monorepo mappings during independent uninstall; release bootstrap smoke checks now execute uninstall in a fresh process.

- #20: Require storage management before assigning or overriding backup destinations, including new profiles.

## 2026-11-12 – PR #31 CI repair
- Close the comparison permission regression test after a merge dropped its method delimiter. Validated 165 PHP tests (3 skips), 80 WordPress tests (6 skips), 13 multisite security/capability tests, PHPStan and coding standards; merged PHP line coverage 81.16%. Frontend lint, 138 tests, typecheck and build pass; line coverage 82.52%. PHP 8.5 emits existing deprecations.
## 2026-11-09 – Draft release signing pipeline
- Resolve draft metadata through `gh release view` and fetch its REST API URL after uploading the ZIP; the tag endpoint returned 404 and skipped signing/publishing for 0.8.0.
- Regression tests execute the workflow upload step with a simulated GitHub CLI: new/existing drafts, published-release protection and metadata API failure.

## 2026-11-09 – Release Make command
- `make release VERSION=X.Y.Z` updates both plugin versions, commits, creates an annotated tag and atomically pushes the current branch and tag to origin.
- Disposable Git repositories cover successful publication, unchanged versions, rejected inputs/dirty trees/existing tags, and atomic rejection of divergent branch pushes.

## 2026-11-09 – Storage targets in isolated releases
- Reproduced the missing local Flysystem adapter through `StorageFactory` in the release build. Mozart 1.2.3 isolated
  dependencies but left application references unchanged; the build now applies its AST replacements to all three source trees.
- Release smoke tests construct local/S3/SFTP targets through the application factory and exercise the local connection test.
- Validation: extracted release ZIP and disposable signing check pass; PHPStan and both coding standards pass. PHP suites:
  182 tests (3 skipped), WordPress: 180 (6 skipped); merged PHP lines 81.94%, admin lines 82.52% (137 tests).

## 2026-11-12 – PR #30 browser CI compatibility
- Pin the frontend job to Ubuntu 24.04: Playwright 1.55.1 cannot install Chromium on the Ubuntu 26.04 `ubuntu-latest` image.
- Local validation: comparison regression (3 tests, 26 assertions), targeted PHPCS, workflow YAML, browser update check (100% lines), frontend lint, 138 tests (82.52% lines), typecheck and build pass. Existing PR-head CI has PHP coverage 82.09% and a passing release ZIP/signing check. Local browser validation uses Playwright's Ubuntu 24.04 platform override; the hosted runner change awaits CI.

## 2026-11-12 – PR #34 merge preparation
- Synchronize with main; retain staging refusals and comparison/storage permission regressions. PHP: 169 unit/integration, 188 WordPress (6 skips), 6 multisite, 101 multisite updates and 14 e2e tests; 82.17% merged line coverage. Frontend: 138 tests, 82.55% line coverage, lint/typecheck/build. PHPStan, coding standards, translations and signed real ZIP validation pass. Three optional storage integration tests skip without their services.
- PR #34 audit follow-up: patch shipped phpseclib 3.0.57 to 3.0.58 for GHSA-w3p9-g4p2-h3rr; shipped Composer/npm audits, storage tests and dependency bootstrap smoke checks pass.

## 2026-11-12 – PR #35 review correction
- Fix the valid P1 review: allocate random state with exclusive mkdir(0700); reject foreign-owned, group/world-writable or symlinked state/session directories before authentication. Verify chmod and use path guards for protection files and session writes. Ownership uses the effective process user without requiring ext-posix.
- Eight new state regressions (25 assertions), ten wizard tests (71 assertions), WordPress/multisite suites, PHPStan, coding standards, translations and shipped dependency audits pass. A disposable UID-65534 fixture is rejected without modification. Frontend: 138 tests, 82.52% line coverage and browser update check pass. Windows private ACLs and remaining server-matrix validation stay explicit requirements in docs/security.md and TODO.md.

## 2026-11-17 – Shared authorship line
- Add the translated open-source line below the plugin administration content and below the README title; remove the duplicate README license attribution. Update all PHP catalogs and compile them with gettext. WordPress regression checks the English rendering and the exact German translation from the compiled catalog.
- Validation: PHP unit/integration/e2e 192 tests (3 optional skips), WordPress 189 tests (6 skips), merged PHP line coverage 82.09%; frontend 138 tests, 82.55% lines. PHPStan, coding standards and translation checks pass.

## 2026-11-23 – PHPStan update (#58)
- Evaluate the restore wizard's HTTPS flag once and cover the existing detection behavior with PHPUnit.

## 2026-11-24 – Delegated permissions
- Require download rights for transfers, storage rights for copying assigned destinations, run rights for enabled schedules, and credential replacement when changing an SFTP server or login.

## 2026-12-06 – Diagnosable unexpected failures
- `swbi_unexpected` keeps the PHP error (class, message, file:line) in `job.error.detail`/message, the redacted trace in the job log, a report file in `<staging>/logs/` and a PHP error-log line. Disabled `disk_free_space`/`readlink`/`memory_get_usage`/`getenv`/`error_log` no longer break backups; the health check lists disabled functions (`SystemRequirements`, kept in sync by `SystemRequirementsTest`).

## 2026-12-06 – Single-file restore
- `backupit-restore.php` (bin/build-restore-single.php, `make dist`/`make restore-single`, smoke check bin/verify-restore-single.sh): self-extracting restore
  application with SHA-256 checked payload, token file, private working directory above the web root, fatal-error safe bootstrap.
- Wizard single-file mode: ZIP catalog (ArchiveCatalog), step-wise extraction with symlink/traversal protection (ArchiveExtractor), environment check
  incl. database permissions (EnvironmentCheck), prefilled migration and database settings (wp-config read without execution), step indicator, self removal.
- Fixed: *Lock and remove* rendered its page after deleting its own classes. `make dist` refuses untracked code files.
- Tests: SingleFileRestoreTest (11), SingleFileRestoreHttpTest (built file behind `php -S`, full restore with database and migration).

## 2026-12-06 – FTP/FTPS storage
- Storage type `ftp` (`Ftp\CurlFtpClient`, `Ftp\FtpAdapter`, `FtpRemoteStorage`) on ext-curl instead of ext-ftp, because `ftp_ssl_connect()` accepts any
  certificate. Explicit TLS with certificate check by default, implicit TLS, plain FTP with UI warning, *Skip certificate check*, passive/active mode,
  relative or absolute base directory, MLSD with LIST fallback (Unix/Windows), PASV address ignored, protocols limited to ftp/ftps, causes in failure
  messages without host/path/secrets. Password bound to host, port, user, encryption and certificate check.
- Tests: FtpStorageTest (throw-away pyftpdlib servers: plain, TLS with self-signed certificate, without MLSD/SIZE), FtpListingTest, factory validation,
  WordPress credential binding, admin sheet defaults.

## 2026-12-11 – Restore script on a storage target
- `SingleFileRestoreBuilder` (core) builds `backupit-restore.php` streamed and atomically; `bin/build-restore-single.php` uses it. An optional
  SHA-256 password hash switches the bootstrap to password sign-in (`WebSetup::initializePassword`, `Auth` password mode, login form).
- `POST /storage-targets/{id}/restore-script` (`RestoreScriptWriter`: install app, build, upload, verify, remove scratch copy), audit action
  `restore_script_written`, admin sheet **Restore script** with password confirmation.
- Tests: SingleFileRestorePasswordTest (6), SingleFileRestoreHttpTest (password sign-in over `php -S`), StoragePhaseTest (REST), sheets.test.ts.
- Transfer mode `package` (REST `package`, WP-CLI `--package`, dialog option): recovery package of the local chain built in the work
  directory (checkpointed), uploaded as `sw-backupit-recovery-<id>.zip` and verified; not registered as a location, cancel never touches a
  managed copy. Tests: TransferTest (2), backup-dialogs.test.ts (2).

## 2026-12-11 – Restore wizard: single entry with live target check
- Settings form without `confirm_target`/`confirm_db`; `WebApp::targetCheck()` (absolute, exists, not `/`, allowed roots, not overlapping the
  backups, writable, WordPress hint) serves `POST ?a=check_target` (CSRF) and the preflight. `restore.js` checks after 350 ms and lets the
  migration's new path follow the target until it is edited by hand. The CLI keeps `--confirm-target`/`--confirm-database`.
- Tests: WebWizardTest (live check), restore-script.test.ts (jsdom, real restore.js), adjusted wizard/single-file/E2E flows.

## 2026-12-11 – Recovery package: resumable build (PR #80 review)
- `ResumableZipWriter` (core): ZIP64 file written entry by entry within the worker budget; CRC/sizes patched into the local header,
  central directory in a side file, checkpoint (next entry, lengths) only after fsync; resume truncates to the checkpoint; a file whose
  size changed between ticks is rejected. `RecoveryPackageWriter::writeFile()`/`RecoveryPackage::build()` use it for `package`
  transfers (restore app of a dev checkout kept in the work dir); download/CLI still stream via ZipStream. S3 multipart state persisted.
  A cancel during the upload stays cancelled (no completion, work dir removed).
- Tests: ResumableZipWriterTest (4, incl. crash garbage, `unzip -t`), TransferTest (multi-tick build, resume, cancel, cancel during upload).
- Restore wizard: write access to the target only when files are restored (`targetCheck(..., $restoreFiles)`, live check sends the
  checkbox state); the form sends a hidden `restore_files=0`, so unchecking **Restore files** works (it was ignored before).
  Tests: WebWizardTest (read-only target, database only), restore-script.test.ts (checkbox re-check).
