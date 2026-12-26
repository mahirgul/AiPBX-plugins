# Helpdesk Bridge

Lets PBX users open tickets on the company helpdesk without leaving AiPBX, and follow them.

- **Open-source helpdesks:** GLPI 10, Zammad, osTicket, Redmine.
- **In-house helpdesks:** *Custom HTTP* describes any HTTP interface with templates: address, headers, JSON or form body, where the ticket ID is in the answer, and an optional status address.
- **Any other helpdesk:** *E-mail* sends the ticket to the helpdesk mailbox, with Reply-To set to the user.

## What users get

**Apps → Helpdesk** (`/apps/helpdesk-bridge`) has two parts:

- **Open a ticket:** title, description and priority. The requester is the signed-in user: name, e-mail, login and extension.
- **My tickets:** the tickets opened from the PBX, with a link to each and an *Update state* button.

The form can be pre-filled from the address, so a chat or call action only has to open a link:

```
/apps/helpdesk-bridge?title=…&description=…&source=chat&reference=msg:1234
```

The same `reference` opens one ticket only, so a double click or a resent form does not create duplicates. Scripts can post `hb_action=open&format=json` (with the CSRF token) and get JSON back.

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
- Users only see and refresh their own tickets.

## Tests

```
php plugins/community/helpdesk-bridge/tests/helpdesk_bridge_test.php
```

Each helpdesk is faked from its documented API. The test checks the requests the connectors send and how they read the answers, with the answers the real helpdesks gave: 128 checks.
