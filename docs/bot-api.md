# Bot API

The endpoints dt-signal-bot-server calls. All live under `/wp-json/dt-signal-bot/v1/`.

## Authentication

### Site link (bot endpoints)

Requests to the bot endpoints carry a site link transfer token:

```
Authorization: Bearer <transfer token>
```

- `site_key = md5( token + site1 + site2 )`, using the token and the two site values exactly as stored on the site link (`Site_Link_System::generate_key`).
- `transfer token = md5( site_key + gmdate('Y-m-dH') )`. It changes every hour (GMT). The site accepts the previous, current and next hour, so clock skew of under an hour is fine; if a request still fails with 401 right at the turn of the hour, recompute and retry once.
- The site link's connection type must be **Signal Bot**. Any other type, an anonymous request or a logged-in user gets `403 rest_forbidden`.
- The theme refuses tokens over plain HTTP unless the site has `WP_DEBUG` on or the `dt_disable_site_link_https_check` filter.
- A request carrying a session token header is a *user* request, never a site link request: don't send both.

### Session token (acting as a user)

To call the DT API as a linked user, send the session token from `/session`:

```
X-DT-Signal-Session: <token>
```

The request then runs as that user, and DT applies that user's permissions. Tokens last 15 minutes (`expires_at` in the response). They stop working immediately when the user is unlinked or relinked, loses DT access, when an admin revokes all sessions, or when the feature is turned off: treat a 401/403 as "get a new session" once, then as "no longer linked".

A session token reaches only these routes; anything else gets `403 signal_session_route_not_allowed` (a new session won't help, so don't retry it):

- `GET /dt/v1/user/my` and `GET /wp/v2/users/me`
- everything under `/dt-posts/v2/`

This keeps a leaked token from changing the user's password or email, creating users or changing roles. A plugin can add routes with the `dt_signal_bot_session_routes` filter (route pattern => allowed methods). Never add one that can change credentials.

For `whoami`, `GET /wp-json/dt/v1/user/my` returns the user's `ID` and `display_name`. `GET /wp-json/wp/v2/users/me` also works (DT allows it).

## Errors

Errors use the WordPress REST format: `{"code": "...", "message": "...", "data": {"status": 403}}`.

| Status | `code` | Meaning |
|---|---|---|
| 400 | `invalid_request` | Missing or malformed ACI |
| 403 | `rest_forbidden` | Not a Signal Bot site link |
| 403 | `signal_session_route_not_allowed` | A session token was used on a route outside the allowlist |
| 403 | `activation_failed` | The code didn't work (wrong, expired, used, cancelled, or its user has no DT access: deliberately not distinguished) |
| 404 | `not_linked` | No active link for this ACI / user |
| 409 | `aci_already_linked` | The ACI is already linked to another user on this site |
| 429 | `rate_limited` | Too many attempts or requests |
| 503 | `signal_bot_disabled` | An admin turned the Signal bot off |

## Endpoints

### `POST /activate`

```json
{ "aci": "<sender ACI>", "code": "K7QM-3XPD" }
```

Codes are matched ignoring spaces, dashes and letter case. On success:

```json
{ "user_id": 12, "display_name": "Jane Doe", "previous_aci": null }
```

`previous_aci` is the ACI this replaced, if the user was already linked to a different Signal account; tell that account it was unlinked. The link-events feed also carries an `unlinked` event with reason `replaced` for it.

Failed attempts are rate limited: by default 5 failures per ACI in 15 minutes blocks that ACI for an hour, and 50 failures through one site link in an hour blocks activation through that link for an hour (`429`). Successful activation clears the ACI's counter. Never log the code or send it anywhere else.

### `POST /lookup`

```json
{ "aci": "<sender ACI>" }
```

→ `{ "user_id": 12, "display_name": "Jane Doe" }`, or `404 not_linked` (also for a linked user who has lost DT access). Every lookup is written to the DT activity log, so cache the result briefly.

### `POST /session`

```json
{ "user_id": 12, "aci": "<sender ACI>" }
```

→ `{ "token": "v1....", "expires_at": 1767012345, "user_id": 12 }`

Both the user id and the ACI must match an active link. Cache the token until shortly before `expires_at`. Rate limited per site link (default 600 an hour).

### `GET /link-events?since=<cursor>&limit=100`

```json
{
  "events": [
    { "id": 41, "event": "linked", "reason": "activation", "user_id": 12, "aci": "...", "created_at": 1767012000 },
    { "id": 42, "event": "unlinked", "reason": "manual", "user_id": 12, "aci": "...", "created_at": 1767012300 }
  ],
  "cursor": 42
}
```

- Call it **without** `since` the first time: it returns no events and the current `cursor`, so a new bot doesn't replay history. Store the cursor and pass it as `since` next time.
- Events are oldest first, at most `limit` (max 500) per call; keep calling while you get a full page.
- On `unlinked`: drop cached mappings and sessions for that user and ACI, and tell the ACI "Your Signal account is no longer linked to …" unless the reason is `replaced` (already handled from the `/activate` response).
- Reasons for `unlinked`: `manual` (by someone with `manage_signal_bot`), `self`, `replaced`, `user_removed`, `user_deleted`, `access_lost` (all DT roles removed).
- Events are kept for 30 days. The newest one is always kept, so ids never start over.

### `GET /status`

```json
{ "enabled": true, "site_name": "My DT Site", "session_header": "X-DT-Signal-Session", "session_ttl": 900 }
```

A cheap way to check the site link credentials, and the site name for "Linked to *site name*" replies. Works while the feature is turned off.
