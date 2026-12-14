# Changelog

Published releases [1.0.0](https://github.com/sw-wordpress/sw-backupit/releases/tag/1.0.0) and [0.8.1](https://github.com/sw-wordpress/sw-backupit/releases/tag/0.8.1) have no release-note text. Their tags remain the source of historical versions; no feature-to-version assignments or release dates have been inferred here.

## Unreleased

### Feature

- Show the cause of unexpected backup failures (`swbi_unexpected`): the job error names the PHP error with file and line, the job log keeps the redacted stack trace, and each failed backup writes a report to `<staging>/logs/` plus a line to the PHP error log when `error_log()` is available. Reports follow the job log retention.
- Add a health check for PHP functions the host has disabled (`disable_functions`), with the effect of each missing function.
- Add FTP storage targets with FTPS (explicit or implicit TLS) enabled by default. The server certificate is checked unless **Skip certificate check** is turned on; plain FTP is possible with a warning. Changing server, login, encryption or certificate check requires the password again. Requires the PHP extension curl. See [storage and encryption](./storage-and-encryption.md#ftp-encryption-and-certificate-check).
- Write the single-file restore `backupit-restore.php` to a storage target (**Storage targets → Restore script**). It is protected by a password of at least 12 characters, entered when writing; the file contains only its SHA-256 hash, and the password replaces the token file as the sign-in. See [restore script on a storage target](./backups-and-restore.md#restore-script-on-a-storage-target).
- The restore wizard no longer asks to type the target directory and the database name a second time. It checks the target directory while you type (exists, writable, permitted, separate from the backups), and the new path of the migration follows the target directory until you edit it. The check page still names target and database before the start. Write access to the target is only required when files are restored.
- Copy a backup as **Recovery package (ZIP)** to a storage target (**Copy / move**, WP-CLI `backup transfer --package`): the ZIP with all base backups lands in the root of the target, where the restore script finds it. The ZIP is built in steps across worker runs and continues after an interruption, as does an S3 upload. It is an external copy, not a managed location of the backup. See [copy or move to another target](./backups-and-restore.md#copy-or-move-to-another-target).
- Add the single-file restore `backupit-restore.php` (built by `make dist`): it lists the recovery packages next to it, extracts them step by step and guides through the restore with new database credentials and URL/path migration; before the start it checks PHP, write access, free space and the database. See [single-file restore](./backups-and-restore.md#single-file-restore-backupit-restore-php).

### Bugs

- In the web restore wizard, unchecking **Restore files** had no effect: the files were restored anyway. A database-only restore now leaves the files untouched.
- The web restore wizard could fail on *Lock and remove* because it removed its own classes before rendering the final page.
- `make dist` stops when code files are untracked instead of building a package without them (which ended in "Class not found").
- Keep backups running when the host disables `disk_free_space()`, `readlink()`, `memory_get_usage()` or `getenv()`. Since PHP 8, calling a disabled function throws an error that `@` does not suppress, so these backups failed with `swbi_unexpected`.

- Update the admin development dependency `cross-spawn` to 7.1.0 to fix [GHSA-ghv9-86vm-4v8m](https://github.com/advisories/GHSA-ghv9-86vm-4v8m).
- Update the admin development dependencies `cross-spawn` to 7.1.2 and `minimatch` to 11.0.10 to resolve their reported security advisories, including [GHSA-w3gc-668g-rf8f](https://github.com/advisories/GHSA-w3gc-668g-rf8f) and [GHSA-3924-r96c-gp9w](https://github.com/advisories/GHSA-3924-r96c-gp9w).
- Uploads to FTP servers without `SIZE` failed with curl 8: a missing file was reported as existing, so replacing it failed ("server refused the operation").

### Other topics

- Update the development tool szepeviktor/phpstan-wordpress to 2.0.5 (with php-stubs/wordpress-stubs 7.2.0) and fix the two type errors it reports: core messages are now looked up with `translate()`, because `__()` accepts only literal strings.
- Update the shipped libraries guzzlehttp/guzzle (8.7.0) and phpseclib/phpseclib (3.0.59) to fix published security advisories (proxy and URI handling, X.509 URL check).
- Make the browser test of the update check wait for the server response instead of the re-enabled button, which failed intermittently in CI.
- SonarQube no longer counts the SPA translation catalogs as duplicated code: each language repeats the same keys by design.

## 1.0.1 – 2026-11-25

### Bugs

- Require both storage-management and download permissions when transferring backups; moving backups additionally requires delete permission. Hide the transfer action when the required permissions are missing.
- Require storage-management permission when duplicating profiles that contain storage targets.
- Require backup-run permission to create, enable or edit active schedules. Users with profile-management permission alone can still create and edit disabled schedules and disable active ones; the admin interface reflects these restrictions.
- Bind saved SFTP credentials to the server, port, username and host-key settings. Changing these settings requires a password or private key to be entered again; changing the storage type discards the previous credentials.

### Other topics

- Add English user documentation for installation, profiles, schedules, storage, encryption, recovery and troubleshooting, with real demo screenshots, a searchable GitHub Pages site and a documentation build check.
- Explain the explicit **Lock and remove the restore application** finishing step and manual cleanup when automatic file removal fails.
- Update the admin interface's Vue, Quasar, Vue Router and Vue I18n dependencies, along with frontend development and test tooling.
- Update PHPStan to 2.3.7 and simplify the restore wizard's HTTPS check without changing its behavior.
- Keep ZipStream on the PHP 8.2-compatible 3.1 series and stop Dependabot from proposing incompatible releases.
