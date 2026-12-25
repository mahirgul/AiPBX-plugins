# Helpdesk Bridge

Lets PBX users open tickets on the company helpdesk without leaving AiPBX, and follow them.

- **Open-source helpdesks:** GLPI 10, Zammad, osTicket, Redmine.
- **In-house helpdesks:** *Custom HTTP* describes any HTTP interface with templates: address, headers, JSON or form body, where the ticket ID is in the answer, and an optional status address.
- **Any other helpdesk:** *E-mail* sends the ticket to the helpdesk mailbox, with Reply-To set to the user.

## What users get

**Call Center → Helpdesk** (`/apps/helpdesk-bridge`; under *Apps* on AiPBX before 1.81) has two parts:

- **Open a ticket:** title, description and priority. The requester is the signed-in user: name, e-mail, login and extension.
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
- **Call Center → Operator:** an *Open tickets* card lists the user's tickets that are not closed
  (number, title, state, date, at most 10, with the total), refreshed every minute from what the
  plugin stored (no request to the helpdesk). A click opens the ticket here
  (`?focus=<ticket>`): it comes first, highlighted, and its state is asked again from the helpdesk.

## Setup per helpdesk

| Helpdesk | Credentials | Requester |
|---|---|---|
| GLPI | API client *App-Token* (if set) + a user's *API token*; enable the REST API | The GLPI user with the same e-mail, otherwise the e-mail as a notified requester |
| Zammad | An agent's access token (`ticket.agent`) | `guess:<e-mail>`: Zammad finds or creates the customer |
| osTicket | API key created **for the PBX's IP address** | Name and e-mail (required); osTicket's API cannot read states |
| Redmine | API key (REST API enabled); with *Act as the requester*, an administrator's key | The issue author is the Redmine user with the PBX login |
| Custom HTTP | `{token}` in headers or body | `{requester_email}`, `{requester_login}`, `{requester_extension}`… |
| E-mail | The PBX e-mail settings | Reply-To |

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
- Users only see and refresh their own tickets.

## Tests

```
php plugins/community/helpdesk-bridge/tests/helpdesk_bridge_test.php
```

Each helpdesk is faked from its documented API. The test checks the requests the connectors send and how they read the answers: 54 checks.
