![Build Status](https://github.com/cairocoder01/dt-signal-bot/actions/workflows/ci.yml/badge.svg?branch=master)

# Disciple.Tools - Signal Bot

Companion plugin for [dt-signal-bot-server](https://github.com/cairocoder01/dt-signal-bot-server), a Signal bot that lets Disciple.Tools users work with their DT site by text message.

Core DT site links authenticate a *site*, not a *user*. This plugin adds what the bot needs to act **as a specific user**, so DT's normal permission checks apply to that user:

- A site link connection type, **Signal Bot**, that grants no post capabilities of its own.
- One-time **activation codes**: an admin (or the user) creates a code on the user's page, passes it on in person or over a trusted channel, and the user sends it to the bot on Signal. The bot links their Signal account (by ACI, never by phone number). Works for users who never log in to DT.
- Short-lived per-user **session tokens** (15 minutes, HMAC-signed) that the bot sends in an `X-DT-Signal-Session` header to read and update DT records as that user. They can't reach account or credential endpoints.
- A **link events** feed so the bot drops access and tells a Signal account when it's unlinked.
- Rate limits on activation (per Signal account and per site link) and session issuing, DT activity log entries for every step, and an admin switch to turn it all off.

## Requirements

- Disciple.Tools theme 1.19 or later
- PHP 8.2+
- HTTPS (the theme refuses site link tokens over plain HTTP unless `WP_DEBUG` is on)

## Setup

1. Install and activate the plugin.
2. **Admin → Site Links**: add a site link with connection type **Signal Bot**. Restrict it to the bot server's IP address if you can. Give the bot server the token and both site values exactly as entered.
3. **Extensions (D.T) → Signal Bot**: check that the bot is enabled and set how long activation codes last (default 72 hours, at most 7 days).
   Set the **Bot's Signal link** too, so each new code comes with a message to copy and send. Use the bot account's username link, copied from Signal (`https://signal.me/#eu/` and a 64-character code, not the username itself), or `https://signal.me/#p/+15550100123` with its phone number, which shows the number to everyone who gets the message.
4. In **User Management**, open a user and use **Link Signal** to create an activation code. The code is shown once. **Copy message** copies the bot's link, the code and what to do with them: send it over a channel you trust, because whoever sends the code to the bot first is linked as that user. Users can also link themselves from their **Settings** page.

### Who can link users

Administrators get the `manage_signal_bot` capability. User managers, dispatchers and other roles don't, unless an admin grants it on the roles screen. Users who aren't administrators can't link administrators. Anyone with `manage_signal_bot` can link their own Signal account to another user and act as them, so grant it only to people already trusted with those users' data.

Deleting a user, removing them from the site or removing all their DT roles unlinks them.

## For the bot

The REST API the bot uses (activate, lookup, session, link events) is described in [docs/bot-api.md](docs/bot-api.md).

## Development

```bash
composer install
composer lint          # PHPCS
composer test          # PHPUnit, single site
composer test:multi    # PHPUnit, multisite (CI runs both)
composer test:clean    # remove the test WordPress install and database container
```

`composer test` runs [test/run-tests.sh](test/run-tests.sh), which needs Docker and Subversion. On first run it starts a MariaDB container (`dt-signal-bot-test-db`, port 33317), downloads WordPress, the WordPress test library and the latest DT theme release into `$TMPDIR/dt-signal-bot-tests`, and symlinks this checkout in as the plugin. Later runs reuse all of that and take a few seconds. Extra arguments go to PHPUnit (`composer test -- --filter Activation`). Set `DT_THEME_SOURCE=/path/to/disciple-tools-theme` to test against a local theme checkout.

Tests live in `test/*Test.php`. They run against the real theme: site link requests go through the theme's own transfer token check (`Site_Link_System::verify_transfer_token`), and REST requests are dispatched through `WP_REST_Server`. See `test/testcase.php` for the helpers.

## Contribution

Contributions welcome. You can report issues and bugs in the [Issues](https://github.com/cairocoder01/dt-signal-bot/issues) section of the repo. You can contribute code with a pull request.
