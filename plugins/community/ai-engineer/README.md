# AI VoIP Engineer plugin

Two AI engineers for an AiPBX phone system. **Aster** is on duty and **Sage**
covers the relief window. Each engineer can use its own Cloud AI account
(`model_source` / `relief_model_source`), or both can use the same one.

An administrator does not need telecom knowledge. They ask in plain words and
the engineer answers from the handover documents, the latest health results,
call quality data and the official Asterisk reference. It can also make
supported changes (add/remove extension, create IVR, create on-call schedule),
all of which wait in the normal Apply queue.

## What a non-telecom admin can do now

An administrator with no telecom background can do these things in plain
language, in the chat page, or on the plugin page at AI → AI Engineer.

**Ask and understand**

- Ask any question about the phones and get an answer from the system's own
  notes: the business brief, the systems map, engineer notes, latest health
  results and call quality data.
- Type `onboard me` to teach the system about the business through six simple
  questions. Say "later" to pause and resume again.
- Paste or upload a short business brief and a systems map.
- See two scores: a readiness score (how much the system knows) and an
  observability score (how much an answer can be backed by facts).
- Get automatic notices when a health check fails, with e-mail outside quiet
  hours.
- Fetch and quote the official Asterisk phone-system docs (one click on the
  admin page).
- Ask about phone errors or debug logs when the Gigapipe Logs plugin is
  installed. The engineer reads the log store for you and answers in plain
  words, or points to the 24-hour chart on the Gigapipe Logs page.

**Ask for real changes**

- Add a phone extension (a new internal number with a name).
- Remove an extension.
- Create a phone menu (IVR): a greeting with keypad options that go to
  extensions.
- Create an on-call schedule: days, open and closed hours, a work number and an
  after-hours number.

**Stay in control of changes**

- Each change is proposed first. Say `apply the last change` or `discard the
  last change`. You can also use the change number: `apply change #12`,
  `undo change #12`.
- Changes wait while calls are active. If you truly want to drop the calls,
  say `drop the calls now and apply the last change`. This consent is recorded.
- The page lists pending changes, recent changes and past AI jobs, with before
  and after values and a full audit log.
- Undo works for all four change types. A removed extension comes back with a
  new password.

**Two engineers, one or two AI accounts**

- Aster works by day and Sage covers the relief hours. Each can use its own AI
  account (for example OpenAI and Grok) or the same one.
- You can turn on an optional opencode assistant behind them: off, approval (you
  press Apply), or automatic (safe changes run at once, still guarded by active
  calls).
- The default opencode model is free and needs no API key. It works at once,
  but it is limited. The page and answers warn you until you add a real paid
  key and a paid model.

## Hooks used

- `admin_page` — `/plugins/ai-engineer` under the AI menu (settings, duty
  status, manual handoff, handover documents, readiness, reference docs,
  notices).
- `user_page` — `/apps/ai-engineer` for administrators while the engineers are
  enabled (chat and notices).
- `worker` — every 5 minutes, reads `HealthService::checks()` and records a
  notice for every warn/fail result.
- `settings_validate` — checks names, model sources, hours, opencode mode and
  model names.

## Handover: what the engineer knows about this PBX

Stored in the plugin key-value store (`sys_plugin_kv`), so the plugin owns no
files outside its folder and an update never overwrites what the engineer
learned.

- **Onboarding conversation** — type `onboard me` in the chat (or start it on
  the admin page). Six plain questions about the business and the phones, one
  at a time. Each answer is written into the brief as it arrives; say "later"
  to pause and "onboard me" again to resume. Re-running skips answered topics.
- **Onboarding brief** — the business: who calls, hours, the numbers that
  matter, carriers, who to approve changes. Paste, upload `.md`/`.txt`, or let
  the conversation write it.
- **Systems map** — what the PBX is connected to: carriers and trunks,
  connected systems, what the engineer should watch, access and ownership,
  constraints and history. A template is shown on the page.
- **Engineer notes (AGENTS.md) and captain's log** — working notes both
  engineers read before every answer, plus a dated log written by the plugin.
- **Readiness score (0–100)** — 50 for the business brief, 35 for the systems
  map, 15 for the notes. Cheap and local: storage reads only, no model call.
- **Observability score (0–100)** — says how much of an answer can be evidence:
  health checks (25), recent call quality data (20), brief (20), systems map
  (15), notes (10), reference docs (10). Detection is passive; no port scans,
  no shell commands.
- **Asterisk reference docs** — a curated slice of the official
  `asterisk/documentation` pages (CC BY-SA 3.0 US), fetched once when an
  administrator clicks Fetch, cached in the plugin store, and quoted with its
  URL and licence when relevant. Nothing downloads on a page view or chat
  message, so it works on a server without internet.

Before every answer the chat prompt includes the brief, systems map, notes,
observability limits, a compact snapshot of the latest core health results and
call quality status, and the most relevant reference excerpts for the question.
Documents are bounded in the prompt (brief 14k chars, systems 8k, docs 4.2k) so
a large file never floods the model window.

## Tables

- `plg_ai_engineer_notices` — notices shown on the pages and e-mailed for
  warn/critical outside quiet hours.
- `plg_ai_engineer_turns` — one row per chat turn, claimed before the model
  runs and completed after it answers. An install that started on plugin 1.0.0
  gets the missing `user_id` column added once on the first chat turn.

## Model sources

- `system` — uses a configured legacy `assistant/chat` binding when present, otherwise automatically falls back to the first configured Cloud AI LLM account (`CloudAiService::withCap('llm')`).
- `cloud:<account-id>` — a specific Cloud AI account configured under AI → Cloud AI.

Set different accounts for Aster and Sage if you want two providers (for
example OpenAI for one and Grok for the other), or the same account for both.

## Opencode behind the engineers (optional, off by default)

Opencode is the harness (tool loop, file reads, one job per chat turn); Aster
and Sage are the face and the guard rails. An administrator never installs or
drives opencode. `opencode_mode` has three values:

- `disabled` (default) — no opencode; chat uses the Cloud AI account as before.
- `approval` — opencode works, and each change it proposes waits for **Apply**
  on the plugin page.
- `automatic` — opencode applies a change at once through the same guard rails.

Each engineer has its own model setting (`opencode_model` for the on-duty
engineer, `relief_opencode_model` for the relief engineer), for example
`opencode/big-pickle`, `openai/gpt-5.4-mini` or `xai/grok-4.5`. They may use
different providers or the same one. Opencode uses the server's own opencode
sign-in or `OPENAI_API_KEY` / `XAI_API_KEY` / `OPENROUTER_API_KEY` in the web
service environment. Keys set by Apache `SetEnv` or FPM are read from
`$_SERVER`. If the web user's home is not writable, opencode gets a temporary
writable home inside the job workspace. The plugin finds `opencode` on `PATH`
or at `AIPBX_OPENCODE_BIN`. If opencode is missing or a job fails, chat falls
back to the normal model and the job is logged.

**Free opencode until a real API key is added.** The default model is
`opencode/big-pickle`, a free opencode model that needs no API key. You can
turn opencode on and try it at once. It is limited: answers can be slower,
shorter or less accurate, and free capacity can be busy. The admin page shows
a warning while a free model is in use, and chat answers and proposals add one
line that says the free model is limited and that a real paid key and paid
model give full results. A paid model set in the settings without a key (or
with an opencode sign-in for that provider) falls back to the free model; a
failed paid job is also tried once with the free model.

What one chat turn does:

- The plugin writes a temporary workspace with `AGENTS.md` (rules and persona)
  and `context/context.md` (the same handover, health, call quality and
  reference context the chat model gets), then runs
  `opencode run --standalone --format json --model <model> <prompt>`.
- The workspace `opencode.json` denies `bash`, `edit`, `webfetch` and `task`.
  Opencode cannot run shell commands or edit PBX files. The workspace is
  removed after the job.
- Opencode answers in plain words. If the administrator clearly asked for a
  supported change, it adds one JSON block naming the action and arguments.
  The plugin validates it with `AiEngineerActions`, never trusts it raw. The
  plugin writes the change message in chat itself, so a proposal cannot claim
  a change was made before Apply or invent a password.
- Every job writes a core audit-log row and a row in the plugin store: who
  asked, engineer, model, question, tools, status, duration, error.

Guard rails for changes (`lib/AiEngineerChanges.php`):

- **Audit with before and after.** Each change stores the value before it ran
  and the result after, plus the question, engineer, model, mode and active
  call count. Every step (proposed, held, applied, failed, discarded, undone)
  goes to the core audit log and the captain's log.
- **Do not drop active calls.** Before any Apply or Undo the plugin reads
  active calls from Asterisk (`core show channels concise`). While calls are
  up, the change waits. No step here restarts Asterisk or ends a call. It
  moves only when an administrator says so in clear words (for example "drop
  the calls now" or "hang up call 3"); that consent is recorded on the row.
  This rule sits above `automatic` mode. If active calls cannot be read, the
  change waits.
- **Apply and Undo.** Apply and Undo call the same core services as the
  portal pages (`ExtensionService`, `IVRService`, `TimeConditionService`), so
  the change still enters the normal pending-sync queue. Undo runs the
  opposite step: remove an added extension, recreate a removed extension
  (with a new SIP password, because the old hash cannot be shown), delete a
  created IVR, or delete a created on-call condition and time group.
- **Plain-language change commands in chat.** An administrator can say
  `apply the last change`, `apply change #<id>`, `discard the last change`,
  `discard change #<id>`, `undo the last change` or `undo change #<id>`. The
  command runs before opencode, so the plugin does it, not the model. To apply
  or undo while calls are active, put the consent in the same message: `drop
  the calls now and apply the last change`. The whole message goes to the
  active-call guard and the consent is recorded on the change row.
- Pending changes, recent changes and recent jobs are listed on the admin page
  under Console -> Opencode work.

## Admin actions from chat

An administrator can ask for these changes in plain language. Rules handle
simple commands, and a language model handles freer phrasing. The model only
names an action and its arguments; `lib/AiEngineerActions.php` validates them
and calls the core services (`ExtensionService`, `IVRService`,
`TimeConditionService`) with the same checks and pending-sync queue as the
portal pages.

- **Add an extension** — `extension.create` (number, name; SIP password is
  generated and shown once in the live reply — never persisted to audit logs,
  turn history, or session chat context).
- **Remove an extension** — `extension.delete` (number).
- **Create an IVR** — `ivr.create` (title, optional internal number, digit
  options to extensions).
- **Create an on-call schedule** — `oncall.schedule` (days, open/close
  working hours, business destination, on-call destination, optional internal
  number). It creates a time group and a time condition.

## Phone logs (optional Gigapipe Logs plugin)

The companion `gigapipe` plugin in this catalog ships its own Gigapipe log
store and hands the engineers one bounded evidence block. When both plugins
sit side by side in the plugins folder and the Gigapipe plugin is connected
with logs on, every answer context includes:

- total log lines in 24 hours, the busiest hour and the host (source) labels;
- the newest warning/error lines of the last 60 minutes, with clock, source
  and host;
- a rule to answer from that evidence, never invent log lines, and keep the
  reply plain: no Loki, LogQL, Gigapipe or Grafana words unless the user asks
  about the store itself.

So an administrator can ask "any phone errors today?" or "why did the front
desk phone fail to register?" and get a plain answer and a pointer to the
24-hour chart on **Integrations -> Gigapipe Logs**. Nothing in this plugin
queries the store itself: `AiEngineer::logsContext()` loads the sibling
`gigapipe/lib/Gigapipe.php` when it exists and calls `evidenceFor()`. Without
that plugin the context has no log block and the engineers say phone logs are
not connected yet.

## Limits

Nothing on the top bar is changed. The plugin can only draw on its own admin
and user pages, so the notices panel and chat live on those pages.
Extension removal clears the extension from its user record, as the portal
does. IVR menu prompts use the existing `custom/welcome` prompt file.
Observability only reports what the plugin can read without a collector UI:
core health results, call quality capture status, and its own documents. It
never claims to open a capture UI or hear audio.
