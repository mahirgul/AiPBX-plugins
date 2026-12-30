# Operator Panel

One screen with the whole PBX for a receptionist or supervisor, in the tradition of the Asterisk operator panels that started with the Flash Operator Panel and its successor [FOP2](https://www.fop2.com/). The layout follows the idea of FOP2's overview: every extension as a button with its live state. This plugin is an original implementation for AiPBX. It uses no FOP2 code, design or assets, and it is not affiliated with or endorsed by FOP2's authors.

It is not the operator card on the call-center agent page (favourites to transfer to); that one is part of the core.

- **Extensions as tiles**, in groups you define. Each tile shows its state: free, ringing (blinking), dialing, in a call, do not disturb or offline. A tile in a call also shows the other party and a live call timer, along with which devices are registered (desk phone, browser, mobile) and whether the agent is paused in a queue (with the reason).
- **Favorites pinned at the top**: extensions starred in **Contacts** (or directly from the star button on a tile) appear in a dedicated **Favorites** section above all groups, per signed-in user.
- **One-click calling from every tile**: click the phone button on any tile to dial immediately via the portal WebPhone (or desk phone in SIP mode), plus video call when enabled and one-click transfer/consult during an active WebPhone call.
- **Queues**: callers waiting, with their number and wait time (red after 60 s). It also shows ready/total agents, answered and abandoned calls, and each agent's state.
- **Parked calls**: slot, caller, who parked it and time parked.
- **Conference rooms**: who is in each room, and who is muted.
- **Trunks**: up/down and calls in progress on each one.
- Search by name or number, filter by state, hide offline extensions, compact mode. The view choices are kept per browser.
- **Call actions** from the ⋮ button on a tile in a call, or a click on the tile:
  - **Hang up** (any call, also one still ringing). It takes two clicks.
  - **Transfer** an answered call to an extension or a number. Dragging a tile onto another extension opens the same form with that extension filled in.
  - **Listen**, **whisper** (only the extension hears you) or **barge in** (both parties hear you). Your own phones ring first; when you answer, you hear the call. It ends when the call ends.

The panel speaks English, Spanish, Turkish and German (the portal language); other languages get English.

The page refreshes every 2 seconds by default. Durations tick in the browser between refreshes, and polling pauses while the browser tab is hidden or the admin page shows its Settings tab.

Each refresh is a request of the signed-in user, so a panel left open and visible keeps that session active: the portal's idle sign-out does not happen while it polls. Lock the screen of an unattended reception desk. While the tab is hidden, the panel does not poll, so the session can time out as usual.

## Settings

| Setting | Default | |
|---|---|---|
| Roles that may open the panel | `admin,cc_manager,read_only_admin` | The panel shows every call and caller number. Only these roles see it in the sidebar or can open `/apps/operator-panel`. |
| Roles that may hang up and transfer | `admin,cc_manager` | Empty: nobody. Must also be able to open the panel. `read_only_admin` is always refused. |
| Roles that may listen, whisper or barge in | `admin,cc_manager` | Empty: nobody. The user needs an extension of their own. `read_only_admin` is always refused. |
| Refresh interval | `2` | Seconds, 1–30. |
| Extension groups | empty | One per line: `Reception: 100-109` or `Sales: 200-219, 250`. Extensions in no group are listed last. |
| Show queues / parked calls / conferences / trunks | on | Hide the side panels you don't use. |

The panel is in the sidebar under **Call Center → Operator Panel**:

- for the roles in the first setting, at `/apps/operator-panel`;
- for admins, the core puts the plugin's own page there (`/plugins/operator-panel`), which opens on a **Panel** tab with the live panel; the settings are in the **Settings** tab next to it. An admin needs the `admin` role in the first setting to see the panel (it is there by default).

## How it works

- `user/page.php` and `admin/page.php` draw the same empty frame (`lib/view.php`). `public/operator-panel.js` posts `opp_action=state` to `/apps/operator-panel`, which the core gates with the session, CSRF and `user/visible.php`. `user/action.php` returns the live picture as JSON. The role check is repeated in `user/action.php`.
- `lib/OperatorPanel.php` reads only the Asterisk CLI commands that `www-data` may already run under `cli_permissions.conf`: `pjsip show endpoints`, `core show channels concise`, `queue show`, `parking show default` and `confbridge list [room]`. It also reads `sys_users`, `pbx_queues`, `pbx_trunks` and `pbx_conferences`.
- Channels and `queue show` go through the core's `CcAsteriskSnapshot`. The whole picture is cached for 1.5 s in `/var/lib/aipbx/cc-snapshot/operator-panel.json`, so many open panels cost one round of CLI commands.
- `public/handler.php` serves only `operator-panel.css` and `operator-panel.js` (GET). That URL has no sign-in, so it never returns call data.
- Call actions (`lib/Actions.php`, `opp_action=hangup|transfer|spy|whisper|barge`):
  - The browser sends the extension and the id of the call the tile showed (the device leg's uniqueid), never a channel name. The server reads `core show channels concise` again, past the cache, and finds that same call. If it ended or changed, nothing is sent and the panel says so.
  - Asterisk is reached through the core's own AMI helpers in `web/src/services/AgentCallControl.php`, the ones the call-center agent and supervisor pages use. The plugin needs no AMI user of its own.
  - **Hang up**: AMI `Hangup` on the extension's device leg of that call.
  - **Transfer**: the core's `findCallerChannelForAgent()` finds the other party, across the Local channel pair of a queue call, and `redirectAgentCaller()` redirects it. The call is dialed under the operator's outbound route group and permission group, so an operator cannot reach numbers their own extension may not call. Only an answered two-party call can be transferred.
  - **Listen / whisper / barge**: AMI `Originate` of `Local/<operator ext>@from-internal-pbx-ortak` into `ChanSpy(<device leg>,q|qw|qB + E)`, the same shape as the core's supervisor listen.
  - Every value on an AMI line is digits or a whitelisted channel name.
  - Each successful action is written to the core audit log (area *plugins*, type `operator-panel`) with the operator. After an action the cache is dropped, so every open panel shows the change on its next refresh.
- If Asterisk does not answer, extensions show as *unknown* (never as free) and the page shows a warning. If the page stops getting updates it says so too.
- Every value from the PBX (names, caller IDs) is inserted with `textContent`, never as HTML.

## Tested

- `php tests/parsers.php`: 54 checks of the parsers and the builder against fixtures in Asterisk 22 format (`tests/fixtures.php`). They cover incoming, outgoing and internal calls, a queue call through a Local channel pair, voicemail, conference, DND, paused agents with a reason, waiting callers with hours, parking, trunks, groups, Asterisk down, a hostile caller ID, a queue member without a display name, trunk names that prefix each other and role checks. They also check that the Spanish, Turkish and German word lists have the same keys and `%1`/`%2` placeholders as English.
- `php tests/actions.php`: 31 checks of the call actions without Asterisk. They cover the role matrix (`read_only_admin` never acts, an empty setting means nobody), input checks against AMI line injection, the AMI command strings, finding the shown call by its id, and refusals.
- `AIPBX_CORE_DIR=<AiPBX checkout> php tests/actions_flow.php`: 15 checks that run hangup, transfer and listen end to end with the core's own call-control functions, against both AiPBX 1.84.0 and 1.85.0. Only Asterisk is simulated. They check that a transfer redirects the caller (the trunk leg, across the Local pair on a queue call) with the operator's permission group and outbound context, that a stale call id sends nothing, and that a PBX refusal is reported and not audited.
- `admin/page.php` was rendered inside the core's own `plugins/detail.php` from 1.84.0 and 1.85.0: the Panel tab opens first, and the page says so when the plugin is disabled or the admin's role may not open the panel. A headless browser with the core's tab scripts checked that the panel stops polling on the Settings tab, polls at once on coming back, and that the call menu opens next to its tile.
- In the preview page, a headless browser opened the menu, hung up with two clicks, rejected a bad transfer number, dragged a call onto another extension and closed the menu with Escape and with a click outside. There were no console errors.
- The same page was also run with live polling, with the server's answers simulated in the browser:
  - each action posts only the extension, the call id and the CSRF token, plus the number for a transfer;
  - an error keeps the menu open and enabled; the "call ended" error closes it;
  - a success polls again at once;
  - leaving the page removes the menu and the toast.
- `scripts/check_plugins.py --path …` from AiPBX 1.84.0 and 1.85.0 passes. `php -l` is clean on PHP 8.5. The PHP and Python checks ran in Docker (`php:8.5-cli`).
- Rendered in a local copy of the portal layout with the portal's own CSS.
- **On a live PBX:** the author installed it on an AiPBX 1.85.0 installation in use, where it works.
- No results are recorded yet for the checks below. Please report what you find:
  - real `pjsip show endpoints`, `queue show` and `confbridge list` output;
  - an extension ringing from a ring group;
  - a click-to-call started from the portal (`Local/<ext>@cc-internal`): the tile's call direction (in/out);
  - attended transfers;
  - the sidebar: **Call Center → Operator Panel** for a `cc_manager` (`/apps/operator-panel`) and for an admin (`/plugins/operator-panel`, Panel tab);
  - a user without one of the allowed roles getting a 404 on `/apps/operator-panel`;
  - hang up, transfer and listen on a real call: a direct outside call, a queue call (the caller must stay connected and reach the new extension), an internal call and a call to an outside number within the operator's restrictions;
  - a transfer to a number the operator's permission group forbids is refused;
  - listen, whisper and barge with the operator's desk phone and browser phone;
  - a `read_only_admin` user sees the panel without action buttons, and a forged POST is refused;
  - the entries in the audit log.

Requires AiPBX 1.84.0. The automated checks ran against 1.84.0 and 1.85.0; the live installation runs 1.85.0.
