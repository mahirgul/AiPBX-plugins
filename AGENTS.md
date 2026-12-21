# AiPBX Plugins — Agent Instructions

## Repository Map

- `plugins/community/<slug>/` — Installable community plugins (each has `plugin.json`, PHP backend, optional `public/` assets, and `tests/`).
- `plugins/shared/` — Shared inbox/admin JS, CSS, and PHP helpers synced into messaging plugins (`telegram`, `whatsapp`, `messenger`) during catalog build.
- `templates/crm/` — CRM integration templates.
- `scripts/` — `build-catalog.php` and cross-plugin tests (`scripts/tests/`).
- `.github/workflows/catalog.yml` — Validates every plugin against both `minimum` and `stable` AiPBX core versions on PHP 8.5 + MySQL 8.0, then publishes signed `.zip` packages to the `catalog` release.

## Plugin Standards & Invariants

- **Branching:** Keep `main` and `next` aligned when releasing community plugins; `catalog.yml` publishes on pushes to `main`.
- **CI PHP Extensions (NO `pdo_sqlite`):** CI runs PHP 8.5 with `curl, dom, mbstring, pcntl, pdo_mysql, xmlwriter, zip`. Never require `pdo_sqlite` in unit tests; use lightweight fake `PDO` stubs or the MySQL test DSNs.
- **Security:**
  - Validate and allowlist every AMI/SIP/channel target; never allow `ChanSpy` on `voicemail`, `spy`, or unprivileged channels.
  - Write cache/state files atomically (temp file + rename) with `0640` permissions and avoid timestamp-granularity invalidation races.
  - Use parameterized SQL queries and CSRF + RBAC checks on every mutating endpoint.
  - In JS `String.prototype.replace()`, pass callback replacers (`() => value`) when user/data values may contain `$`.
- **`plugin.json` UX:** Keep setting `label` concise (1–3 words) and put explanatory text in `help` tooltips.
- **PR Policy:** Audit every contributor PR line by line before merging, fix and verify all issues, and report every fix back to the contributor.

## Validation Commands

```bash
# PHP & JS syntax
find plugins/community -name '*.php' -print0 | xargs -0 -n1 php -l
find plugins/community plugins/shared -name '*.js' -print0 | xargs -0 -n1 node --check

# Manifest validation (point to an AiPBX core checkout)
for dir in plugins/community/*/; do
  python3 /path/to/AiPBX/scripts/check_plugins.py --path "$dir"
done

# Shared & plugin unit tests (add AIPBX_CORE_DIR=/path/to/AiPBX where needed)
node scripts/tests/inbox-core.mjs
php scripts/tests/crm-templates.php
AIPBX_CORE_DIR=/path/to/AiPBX php scripts/tests/crm-integrations.php
AIPBX_CORE_DIR=/path/to/AiPBX php scripts/tests/plugin-isolation-runners.php
```

## Workspace Skills

- Community plugin PR review & hardening: `.agents/skills/plugin-pr-review/SKILL.md`
