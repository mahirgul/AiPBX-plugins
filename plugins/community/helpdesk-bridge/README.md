# Helpdesk Bridge

Lets PBX users open tickets on the company helpdesk without leaving AiPBX, and follow them.

- **Open-source helpdesks:** GLPI 10, Zammad, osTicket, Redmine.
- **In-house helpdesks:** *Custom HTTP* describes any HTTP interface with templates: address, headers, JSON or form body, where the ticket ID is in the answer, and an optional status address.
- **Any other helpdesk:** *E-mail* sends the ticket to the helpdesk mailbox, with Reply-To set to the user.

## What users get

**Call Center → Helpdesk** (`/apps/helpdesk-bridge`; under *Apps* on AiPBX before 1.81) has two parts:

- **Open a ticket:** title, description and priority. The requester is the signed-in user (name, e-mail, login and
  extension), or the colleague the ticket is for (see *For a colleague* below).
- **My tickets:** the tickets opened from the PBX, with a link to each and an *Update state* button.

The form can be pre-filled from the address, so a chat or call action only has to open a link:

```
/apps/helpdesk-bridge?title=…&description=…&source=chat&reference=msg:1234
```

The same `reference` opens one ticket only, so a double click or a resent form does not create duplicates. Scripts can post `hb_action=open&format=json` (with the CSRF token) and get JSON back.

With AiPBX 1.87 or later (older versions ignore these and keep the rest):

- **Chat:** every message has an *Open ticket* button. It opens this page with the message filled in
  (the first line as title, the text as description, `source=chat`, `reference=chat-msg-<id>`); when
  someone else wrote it, the description starts with *Message from <name> (<extension>):*. The same
  message opens one ticket only.
- **Calls:** on *Call Center → Operator*, the call in progress and every recent call have an
  *Open ticket* button. It opens this page with the call filled in: the title says who called
  (*Call from <name> (<number>)*, or *Call to …*), the description starts with the queue, date and
  time, duration and call ID, `source=call`, `reference=call-<call id>`. The same call opens one
  ticket only.
- **Call Center → Operator:** an *Open tickets* card lists the user's tickets that are not closed
  (number, title, state, date, at most 10, with the total), refreshed every minute from what the
  plugin stored (no request to the helpdesk). A click opens the ticket here
  (`?focus=<ticket>`): it comes first, highlighted, and its state is asked again from the helpdesk.

### For a colleague (0.3.0)

Whoever handles a colleague's problem from the chat or a call opens the ticket **for that colleague**:
the helpdesk sees the colleague as requester (GLPI user, Zammad/osTicket customer, Redmine user,
`{requester_*}`, e-mail Reply-To), so it answers the person who has the problem, and the colleague
finds the ticket under *My tickets* too, marked *Opened for you by …*. The form shows a *Requester*
choice, the colleague first and *For me* second, and warns when the colleague has no e-mail address
in the PBX. The description ends with *Ticket written by <agent> for <colleague> from the PBX*.

- **Chat:** the colleague is the author of the message, only when the user still takes part in that
  conversation. The description starts with the conversation: the text messages of the last 30
  minutes up to the one clicked (at most 8), which the user can edit before sending.
- **Calls:** the colleague is the internal user at the other end (an active user, not a fax or a
  device), only for the support roles (`admin`, `cc_agent`, `cc_manager`), and only when the PBX
  confirms the call (0.4.1): for a recent call, a call record of that call from the last 7 days
  between the two extensions (admins and users who see every call on the operator panel: with the
  colleague on it); for the call in progress, both extensions in the same call right now, from the
  channels Asterisk reports. Otherwise, and for other users, the ticket is for the user themselves,
  and the colleague's name and e-mail are not shown. Outside numbers stay in the description.

Everything is worked out again on the server when the form is sent, from the reference (never from
the form): when the colleague cannot be confirmed the ticket is refused. The helpdesk state is asked
once, for the opener's copy, and the colleague's copy follows it.

## Ticket states in the background

The card and *My tickets* show the state the plugin stored. A background job (`worker/tick.php`, run
by the PBX's webhook worker) keeps it current for GLPI, Zammad, Redmine and Custom HTTP with a status
address (osTicket and e-mail cannot report states):

- one round every 5 minutes, only tickets that are not closed, each at most every 10 minutes, the
  longest unchecked first;
- at most 20 tickets per round, in slices of 2 per worker tick with 1.5 seconds per request, so the
  worker, which also delivers the PBX's events, is held for about two seconds at worst;
- when the helpdesk does not answer, refuses the credentials or the settings are wrong, the round
  stops and the next one waits twice as long (10, 20, 40 minutes, at most an hour); the
  *Delivery* tab shows the last check or the error;
- a ticket the helpdesk no longer knows (HTTP 404) is dropped from the list after 3 tries; a closed
  ticket leaves it at once.

### Chat notices (0.4.0, AiPBX 1.87+)

When a check finds a new state (taken in charge, answered, closed…), the person the ticket is for
(the colleague it was opened for, else whoever opened it) gets a notice in the PBX chat, in the app's
own read-only conversation, with an *Open* link to the ticket on their Helpdesk page
(`PluginChat::notice()`, scope `chat.notice`). The background check and an opener's *Refresh* both
notify; a user refreshing their own ticket does not get a notice of what they just saw. The first
check of a Custom HTTP ticket only counts when it is already closed (an in-house helpdesk may call
"new" something else). *Chat notices* in the settings turns them off; a user stops them by leaving the
conversation. From this version the plugin needs AiPBX 1.87: older PBXs refuse the `chat.notice` scope.

The open tickets are listed in 8 KV collections (`watch_0` … `watch_7`, 500 each). Tickets opened
before this version join the list the first time their owner's card or page is shown.

## Setup per helpdesk

Checked against real installations: GLPI 10.0.20, Zammad 7.3.1, osTicket 1.17.5 and Redmine 6.0.13. *Test connection* checks the address, the credentials and the rights listed here.

| Helpdesk | Credentials | Requester |
|---|---|---|
| GLPI | Setup → General → API: enable the REST API, add an API client for the PBX's IP address (its *App-Token* if set), and a user's *API token*. The user's profile needs to create tickets and **read users** (e.g. *Technician*); with *Self-Service* tickets are created but the requester is only an e-mail. The address is the folder that contains `apirest.php`; the "URL of the API" shown by GLPI works too | The GLPI user with the same e-mail, otherwise the e-mail as a notified requester |
| Zammad | An agent's access token with the `ticket.agent` permission; the agent needs *create* and *read* access to the group (default *Users*) | `guess:<e-mail>`: Zammad finds or creates the customer, who is the author of the first article. An e-mail is required |
| osTicket | API key created **for the PBX's IP address**, with *Can create tickets* | Name and e-mail (required); osTicket's API cannot read states. osTicket removes emoji and HTML tags from the subject and emoji from the message |
| Redmine | API key (Administration → Settings → API: enable the REST web service) of a user with *Add issues* and *View issues* in the project; with *Act as the requester*, an administrator's key | The issue author is the Redmine user with the PBX login; a login Redmine does not know falls back to the key's user |
| Custom HTTP | `{token}` in headers or body | `{requester_email}`, `{requester_login}`, `{requester_extension}`… |
| E-mail | The PBX e-mail settings | Reply-To |

On GLPI, Zammad, osTicket and Redmine the description ends with the requester and the extension to call back: `— Mario Rossi (mario.rossi@example.com) · ☎ 1002`. The priority (low / normal / high) is sent to all four; on Redmine *normal* is the default priority of its list, *low* the one before it and *high* the one after it.

Errors that are easy to misread:

- *refused the request: the account lacks a permission (HTTP 403)*: the token is right, its account may not do this (Zammad group access, Redmine role).
- Redmine *HTTP 422 "Project cannot be blank"*: the key's user cannot add issues in that project.
- osTicket *HTTP 500 "Incomplete client information"*: osTicket did not accept the requester's e-mail address (for example a reserved domain such as `.test`).

Custom HTTP placeholders:

- `{title}`, `{description}`, `{priority}` (low / normal / high)
- `{requester_name}`, `{requester_email}`, `{requester_login}`, `{requester_extension}`
- `{source}` (chat / call / manual), `{reference}`, `{token}`

Values are escaped for the body format. A placeholder name that does not exist is refused when the settings are saved.

## Security

- Requests run in the plugin's isolated service, when the PBX has one.
- Helpdesks on the company LAN (RFC 1918) are allowed. Loopback, link-local and cloud metadata addresses, unspecified and multicast addresses are refused, after DNS resolution too.
- The checked address is pinned for the connection. Redirects are not followed and answers are capped at 256 KB.
- HTTPS is required unless *Allow plain HTTP* is on, which is meant for test systems.
- Tokens are secret settings. They are never logged or shown to users.
- Users only see and refresh their own tickets (a ticket opened for a colleague is theirs as well).
- The colleague a ticket is for is read from the PBX database (chat participants, active users) on
  the server, with prepared statements; nothing in the address or the form can choose another user.

## Tests

```
php plugins/community/helpdesk-bridge/tests/helpdesk_bridge_test.php
```

Each helpdesk is faked from its documented API with answers captured from real installations. The test checks the requests the connectors send and how they read the answers, the background state check (rounds, limits, backoff, dropped tickets), the call pre-fill and every language: 170 checks.
