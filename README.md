# Telegram bot and Mini App for a Laravel learning platform

This repository holds the Telegram part of a university platform for independent study: the bot, the
Mini App sign-in, the notification queue, the bot texts in four languages (Uzbek, Karakalpak, Russian,
English) and their tests. The website, the bot and the Mini App share one Laravel backend, one user table
and one set of roles.

**This is an extract, not a complete application.** It does not run on its own: it needs the host
application's models and services listed under "What the host application must provide". The host
application is not part of this repository.

Code comments are in Uzbek.

## What is inside

| Path | Purpose |
|---|---|
| `app/Telegram/Api.php` | Telegram Bot API client |
| `app/Telegram/Bot.php` | Handles every update: commands, buttons, multi-step dialogues, menus per role |
| `app/Telegram/WebAppAuth.php` | Checks the signature and age of Mini App `initData` |
| `app/Telegram/Notify.php`, `Messages.php`, `Reports.php`, `ErrorAlert.php` | Notifications, message texts, reports, error alerts |
| `app/Jobs/TelegramMessage.php` | Queued delivery of one message to one user |
| `app/Http/Controllers/TelegramController.php` | Account linking and the webhook |
| `app/Http/Controllers/TelegramAppController.php` | Mini App sign-in and hand-off to the browser |
| `app/Http/Middleware/NotInTelegramApp.php` | Keeps camera-supervised tasks out of the Mini App |
| `app/Console/Commands/Telegram*.php` | Setup, long polling, timed messages, scheduled reports |
| `app/Models/Notice.php` | On-site copy of a student's Telegram messages |
| `lang/{uz,kaa,ru,en}/bot.php` | Bot texts |
| `routes/telegram.php`, `routes/telegram-schedule.php` | Routes and schedule |
| `tests/Feature/Telegram*.php` | 28 tests |

## How it works

- **One entry point.** Webhook and long polling both pass updates to `Bot::handle()`. The mode is set by
  `TELEGRAM_MODE`; polling needs no HTTPS.
- **Linking an account.** A signed-in user gets a one-time token (15 minutes) and opens the bot through
  `t.me/<bot>?start=<token>`. One Telegram account is linked to one platform account.
- **Webhook.** The secret in the URL and the `X-Telegram-Bot-Api-Secret-Token` header are both checked.
  A repeated `update_id` is ignored for one hour.
- **Mini App sign-in.** `initData` is verified with HMAC-SHA256 and must not be older than 24 hours. Only
  users who linked their account can enter.
- **Hand-off to the browser.** Supervised tasks do not open inside Telegram. The Mini App asks for a
  one-time link (2 minutes) that opens the same page, signed in, in the browser.
- **Delivery.** Messages go through the queue, with up to 4 attempts. On a rate limit reply the job is
  released for 5 seconds; `retry_after` is not read. If the user blocked the bot, the account is unlinked.

## Adding it to a host application

1. Copy the folders into a Laravel 12 application (PHP 8.2 or later).
2. Add `require __DIR__.'/telegram.php';` to `routes/web.php` and
   `require __DIR__.'/telegram-schedule.php';` to `routes/console.php`.
3. In `bootstrap/app.php`, add the middleware alias `'not.tgapp' => NotInTelegramApp::class` and
   `$middleware->validateCsrfTokens(except: ['telegram/webhook/*'])`.
4. Copy the variables from `.env.example` into `.env` and fill them in. Never commit the bot token.
5. Run `php artisan migrate`, then `php artisan telegram:setup`.
6. Run the Laravel scheduler from cron every minute. It starts the queue worker and, in polling mode, the bot.

## What the host application must provide

- Models: `User`, `AcademicGroup`, `Subject`, `Course`, `Task`, `Attempt`, `AttemptGrant`, `Certificate`,
  `AuditLog`, `AiUsage`
- Enums: `Role`, `UserStatus`, `TaskStatus`, `AttemptStatus`, `QuestionKind`
- Services: `Analytics`, `AttemptService`, `CertificateService`, `DiskUsage`, `GradeSheet`, `GroupJournal`,
  `OralDefense`, `RetakeGrants`, `Settings`, `WeeklySheet`
- AI helpers and jobs: `App\Ai\{AiException, Announcement, Assistant, DeepSeek, ErrorExplainer, ReportSummary}`,
  `App\Jobs\{AssistantReply, ExplainError, WeeklyReportTo}`
- `App\Observers\TaskObserver`, the Blade layouts (`layouts.app`, `layouts.guest`, `layouts.student`), the `role`
  middleware, and the login and home routes
- The `users` and `tasks` tables must exist before the migrations run

## Tests

The tests use the host application's models, so they run only inside it:

```
php vendor/bin/phpunit tests/Feature/TelegramBotTest.php tests/Feature/TelegramMiniAppTest.php \
  tests/Feature/TelegramBotLanguagesTest.php tests/Feature/TelegramReplyKeyboardTest.php
```

Set `APP_URL` to an `https://` address, because the Mini App button is shown only over HTTPS. The tests use an
in-memory SQLite database and fake HTTP replies; nothing is sent to Telegram.

Result inside the host application on 27 December 2026 (PHP 8.5.12, PHPUnit 11.5.58): 28 tests,
241 assertions, all passed.

Not covered by tests: expiry times of the linking and hand-off links, and the reply to a Telegram rate limit.

## Differences from the deployed code

The bot name, the site address, the university's name and the sample names and group in the tests were replaced
with neutral ones. The routes and the schedule were moved into their own files, and the `notices` table into its
own migration. The rest of the code is unchanged.

## Licence

MIT, see `LICENSE`.
