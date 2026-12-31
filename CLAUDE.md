# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

Carob Mailer is a transactional email API (Laravel 12, PHP ^8.3) with a small Breeze/AdminLTE dashboard where users manage the Sanctum tokens used to call it.

## Commands

Development runs in Laravel Sail (app, MySQL, Mailpit UI on port 8025).

```bash
make start / make stop
vendor/bin/sail composer install
vendor/bin/sail composer copy-assets                 # copies resources/{plugins,dist} to public/
vendor/bin/sail artisan test
vendor/bin/sail artisan test tests/Feature/SendMailTest.php
vendor/bin/sail artisan test --filter=test_email_is_queued_after_api_call
vendor/bin/sail bin pint                             # fix code style
vendor/bin/sail bin pint --test                      # check only (make pint-test)
vendor/bin/sail bin phpstan analyse --memory-limit=400M   # level 6, app/ only (make phpstan)
```

- There is no JS build step (no npm or Vite); frontend assets are vendored under `resources/`.
- CI (`.github/workflows/pipeline.yml`) runs Pint, PHPStan and the tests on PHP 8.3 and 8.4, using SQLite instead of MySQL.

### Stale route cache

A leftover `bootstrap/cache/routes-v7.php` makes many tests fail (for example, `/register` or the API domain route is missing) because it is used instead of `routes/`. Clear it with `vendor/bin/sail artisan route:clear`.

## Architecture

### Which bootstrap files are live

The app uses the Laravel 11+ style `bootstrap/app.php`, but pre-11 files are still present. Some of them do nothing:

- **Unused:** `app/Http/Kernel.php` and `app/Console/Kernel.php`. Editing middleware, aliases or the schedule there has no effect. The custom classes in `app/Http/Middleware` that only the HTTP kernel references (TrustProxies, etc.) are unused too.
- **Used:** `bootstrap/app.php` for middleware, and the providers listed in `config/app.php` (including `RouteServiceProvider`).

Consequences:

- `IpAddressBlocker` is appended **globally**, so it covers the dashboard as well as the API. There is no `ip.blocker` alias, despite what the README says.
- `$middleware->group('api', [...])` replaces the whole `api` group with just `BridgeCustomTokenToBearer` (lets clients send `X-Carob-Token` instead of a Bearer header). The only API throttle is the `throttle:20,1` on the route.
- No trusted proxies are configured, so `$request->ip()` is the direct peer.
- `routes/api.php` is registered twice: under the `/api` prefix (`bootstrap/app.php`) and on the `API_URL` domain without a prefix (`RouteServiceProvider`). Tests and clients use the domain form, `API_URL/mailer/send`.
- Nothing is scheduled. The README says the scheduler runs `queue:work` and `emails:send-pending`, but those entries are commented out, and in the unused kernel anyway. `cron-run.sh` (written by `deploy-prod.sh`) only calls `schedule:run`.

### Email delivery flow

`Api\MailerController@send` validates the payload, writes decoded attachments to the `attachments` disk (`storage/attachments`, UUID file names), saves a `Mail` row (table `emails`) and dispatches the `SendEmail` job.

`MailDeliveryService::send()` is the single delivery path, shared by the job and by `emails:send-pending`. It skips rows already marked sent, sends the `MailSent` mailable, deletes the attachment files, sets `is_sent`, and rethrows on failure. It takes no lock, so a queue worker and the command running together can send a message twice.

With `QUEUE_CONNECTION=sync` (the `.env.example` default), delivery happens inside the API request, and an SMTP failure returns a 500 although the row has been saved.

The sender address is always `MAIL_FROM_ADDRESS`; the API caller supplies only the sender name.

`Mail` is used through its explicit getters and setters rather than attribute access.

### Configuration

The app's own settings are at the bottom of `config/app.php`: `API_URL`, `REGISTRATION_ENABLED` (gates the register routes in `routes/auth.php`), `ALLOW_COUNTRY_CODE` and `ALLOW_IPS`.

`ALLOW_COUNTRY_CODE` must be lowercase: `IpAddressBlocker` lowercases only the looked-up code, so `US` blocks every non-allowlisted IP. Lookups go to ip-api.com through `IpApiService` and are cached.
