# Visual IVR Designer (AiPBX Plugin)

Drag-and-drop Visual IVR call-flow designer for AiPBX that compiles published graphs directly into native Asterisk Dialplan (no ARI daemon required).

## Features

- **20 Node Types:**
  - *Entry / Speech:* `start`, `announce` (WAV or TTS), `tts` (dynamic variables + speech filters)
  - *Input / Directory:* `menu` (single/multi-digit DTMF, timeout, retries), `get_key` (PIN / code capture), `directory` (Turkish-aware T9 dial-by-name)
  - *API & Data:* `api` (HTTP GET/POST/PUT/PATCH/DELETE, SSRF protection, JSONPath mapping, live Test button, encrypted Secrets), `db_query` (AiPBX Saved Read-Only DB Queries)
  - *Logic:* `condition` (13 operators including `regex`, `area_code`, `country_code`), `time_condition` (AiPBX Time Conditions or inline `open`/`lunch`/`closed`/`holiday`), `set_var`, `caller_id` (Caller ID rewrite + CDR tag)
  - *Control:* `wait` (silence or MOH, 1–600s), `language`, `subflow` (`Gosub`/`Return`, depth limit 5)
  - *Routing:* `transfer` (extension busy pre-check + `noanswer`/`busy`/`chanunavail`, or any AiPBX destination), `queue` (priority + `timeout`/`full`/`no_agents`), `ai_agent` (Built-in AI Voice Agent), `voicemail`, `hangup`
- **Encrypted Secret Vault:** Secrets stored in `plg_visual_ivr_secrets` using AiPBX core `SecretBox` (AES-256). Referenced by ID only — never exported in flow JSON.
- **Speech Filters (`{{var|filter}}`):**
  - `il` / `province`: Turkish plate code (`06` → `Ankara`)
  - `rakam` / `digits`: Digit-by-digit readout (`03128440695` → `0 3 1 2 8 4 4 0 6 9 5`)
  - `tamsayi` / `round`: Round to integer (`15.72` → `16`)
  - `tl` / `amount`: Natural Turkish spoken currency (`49.578` → `kırk dokuz virgül elli sekiz`)
  - `amount_en`: English number words
  - `ascii`: URL-safe ASCII folding (`İzmir` → `izmir`)
- **Live Step-by-Step Simulator:** Run draft flows with caller ID, DID, date/time, schedule override, DTMF sequence, and optional mock API JSON (or hit the real endpoint with encrypted secrets), with animated canvas replay and variable inspection.
- **Draft / Published Versioning & Rollback:** Strict pre-publish validation, immutable version snapshots, one-click rollback, JSON import/export, and versioned Asterisk contexts (`[aipbx-plg-visual-ivr-<id>-v<ver>]`) so in-flight calls complete safely on the version they started with.
- **First-Class PBX Destination & Optional Internal Numbers:** Published flows appear automatically in Inbound DID, Time Condition, Classic IVR, Ring Group, and Announcement destination dropdowns, and each flow can carry an optional 2–6 digit internal dial number with full central conflict validation.
