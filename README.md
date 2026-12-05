# Todo App

A self-hosted task manager written in PHP 8.1+, SQLite, Alpine.js, and Tailwind CSS (loaded from a CDN). Copy the files onto a PHP host, edit `config.php`, and schedule the minute cron job.

## Features

- Create, edit, complete, and delete tasks, including subtasks and priorities
- New tasks inherit the selected sidebar tag. Press Enter in the title field to save; when autocomplete is open, Enter selects the suggestion first.
- Click a task's title in its detail view to edit its title, date/time, and tags directly. Use the circular checkbox beside the title to complete or reopen your task, including tasks opened from notification links.
- Color-coded tags for grouping work
- Recurring tasks: daily, weekly, monthly, or a custom interval. Completing a recurring task schedules the next future occurrence.
- Share tasks by display name or verified email address. Set a name and verify your email in Settings. Use `+Peter` or `<+email>` in Telegram or the title field.
- Comments and file attachments on a task
- Email and Telegram notifications before a task’s activation time (SMTP, PHP `mail()`, or a Telegram bot). Due messages include a link to open and complete the task.
- One Telegram bot from `config.php`. Users tap **Link Telegram** in Settings. Operators can configure instant replies through the CLI. Keep the minute cron for due notifications.
- Create tasks by messaging the bot. Dates can sit at the start or end (`16 Uhr bügeln`, `tomorrow 9am`) or in quotes (`"morgen 9 Uhr"`); `#tag`, `p1`, `+Peter`, and `<+email>` still work. Timed creates attach a `.ics` calendar file on the confirmation.
- Ask the bot `?` for today and tomorrow, or `today?` / `heute?` / `tomorrow?` / `morgen?` for one day (overdue is included in today).
- English and German UI. Dates use `YYYY.MM.DD`. German uses 24-hour time; English uses 12-hour AM/PM.
- User accounts: registration (can be disabled after the first user), login with a 90-day remember-me cookie, password change in Settings, and **Forgot password?** on the login page (email plus Telegram if the account is linked)
- Add a date at the start or end of a task title, for example `Rechnung bezahlen fr um 13`. The web editor previews the schedule when creating or editing a task and lets you turn off detection for that task. Explicit shortcuts such as `<morgen 9 Uhr>` and existing `#tags` also work when editing. Telegram recognizes dates when creating tasks.

## Tech stack

- **Backend:** PHP 8.1+, SQLite via PDO
- **Frontend:** Alpine.js, Tailwind CSS (CDN)
- **Email:** SMTP with STARTTLS or implicit SSL, or PHP `mail()`
- **Telegram:** Bot API (notifications and inbound task create; webhook or cron `getUpdates`)
- **Storage:** one SQLite file under `db/`

## Setup

See [DEPLOY.md](DEPLOY.md) for deployment details. In short:

1. Copy the project into the webroot.
2. Edit `config.php` (`APP_URL`, SMTP, optional Telegram bot token).
3. Configure writable database and upload directories outside the webroot.
4. Schedule cron: `* * * * * php /path/to/todo-app/cron.php`
5. Open the URL and register the first account. Keep `ALLOW_REGISTRATION` disabled on private installs.

See [CHANGELOG.md](CHANGELOG.md) for recent changes.

## Import a Todoist backup

Extract the project CSVs to a private directory. The importer supports the German calendar dates in these backups. Select the destination account by its numeric ID and use the timezone in which the app stores scheduled tasks.

```bash
php scripts/import-todoist.php --db /path/to/backup.sqlite3 --user-id 1 \
  --source /path/to/csvs --timezone Europe/Berlin
```

The preview uses PHP’s `sqlite3` extension to rehearse on a temporary snapshot and reports the projected inserts and unresolved dates as JSON. For each unresolved date, use its reported `key` in a JSON object with the calendar year as an integer, or `null` to leave the task unscheduled. Pass that file with `--date-years` and rerun the preview.

Use `--apply` to commit to the explicitly selected database after reviewing the preview and taking a backup. Repeating an identical project export for the same account skips it. A changed export of an already imported project requires manual reconciliation. The original reminder and assignment fields are stored with the import metadata. Task notifications follow the app's normal settings, and sharing is set in the app.

Each Todoist project has a sidebar tag. Section tags appear on their tasks and in the task editor.

## Development checks

The JavaScript regression tests require Node.js 18+ and use its built-in test runner, with no npm dependencies. Run them from the repository root:

```bash
node tests/app-loading.test.cjs
node tests/app-title-submit.test.cjs
node tests/app-drawer-completion.test.cjs
node --check js/app.js
php -l index.php
php -l app.php
php tests/todoist-import.test.php
git diff --check
```

## Project structure

```
todo-app/
├── index.php        # Main UI
├── api.php          # JSON API
├── app.php          # Shared kernel (database, mail, session, CSRF, Telegram)
├── auth.php         # Login and registration
├── cron.php         # Notifications and Telegram polling
├── telegram.php     # Optional Telegram webhook
├── download.php     # Authenticated file downloads
├── config.php       # App configuration
├── lang/            # English and German strings
├── tests/           # JavaScript regression tests
├── db/              # SQLite database (created on first request; not web-accessible)
├── uploads/         # Attachments (created per user and task)
├── css/app.css      # Styles
└── js/app.js        # Alpine.js application
```

## Authorship

This repository was written with AI coding assistants. The original application was implemented with **Claude** (Anthropic). Later features and maintenance were implemented with **Grok** (xAI) and **Codex** (OpenAI).

## License

BSD 3-Clause. See [LICENSE](LICENSE). Copyright (c) 2026 Jan-Hendrik Menke.
