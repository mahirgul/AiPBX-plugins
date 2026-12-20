---
name: plugin-pr-review
description: >-
  Use when reviewing, auditing, hardening, testing, or merging contributor pull
  requests in mahirgul/AiPBX-plugins.
---

# AiPBX Community Plugin PR Review & Hardening

Never merge a community plugin PR without a full line-by-line security, runtime, and catalog-CI audit.

## Workflow

1. **Read every file in the PR:**
   - Inspect `plugin.json`, PHP hooks/routes/API endpoints, JS/CSS assets, SQL schemas, and tests.
   - Check that `.github/workflows/catalog.yml` runs the new plugin's syntax checks and unit tests.
2. **Security & correctness audit:**
   - Auth/RBAC & CSRF on all admin/API actions.
   - Input validation on extension numbers, channels, URLs (SSRF checks), filenames, and AMI commands.
   - File writes: atomic rename, restrictive permissions (`0640`), no cache invalidation races.
   - JS DOM & templating: escape untrusted values, avoid `$` substitution bugs in `String.prototype.replace()` by using `() => val`.
   - `plugin.json`: check `requires_aipbx`, clean `label` vs `help` split, valid slug/version.
3. **Run validation locally:**
   - `php -l` on all PHP files, `node --check` on all JS files.
   - `python3 <aipbx-core>/scripts/check_plugins.py --path plugins/community/<slug>/`
   - Run the plugin's own unit tests against PHP without `pdo_sqlite` and with `AIPBX_CORE_DIR` set.
4. **Harden, merge, and verify `Community catalog` CI:**
   - Push hardening fixes, ensure both `main` and `next` are updated when releasing, and watch `Community catalog` CI until `validate (minimum)`, `validate (stable)`, and `publish` all pass.
5. **Report back to the contributor:**
   - Post a clear PR comment thanking them and detailing every bug or security hardening change applied.

## Gotchas

- **`pdo_sqlite` is NOT installed in CI:** `.github/workflows/catalog.yml` only installs `curl, dom, mbstring, pcntl, pdo_mysql, xmlwriter, zip`. A test calling `new PDO('sqlite::memory:')` will pass locally on machines with SQLite but fail in CI; replace with a minimal `new class extends PDO { public function __construct() {} }` stub or use the CI MySQL DSN.
- **AMI / `ChanSpy` abuse:** When a plugin exposes live monitoring/barge/whisper, explicitly reject `voicemail`, `spy`, and non-allowlisted channels before invoking AMI.
- **Same-second cache invalidation race:** Comparing `filemtime()` with `<=` or `time()` alone breaks when a write and read occur in the same second; use atomic writes + explicit cache delete/busting.
- **Shared assets in messaging plugins:** `catalog.yml` verifies byte-for-byte parity between `plugins/shared/` and the copies inside `telegram`, `whatsapp`, and `messenger`. Never edit one copy without syncing `plugins/shared/`.
