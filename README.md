# worktime-tracker

worktime-tracker is a self-hosted web app for tracking your own work hours: office vs.
home, when you clocked in and out, and how much overtime you've banked over time. It's
built for a single user running everything locally — no team accounts, no cloud service,
no Docker, just PHP and SQLite. See [Features](#features) below for the full list.

## Why this exists

I wanted a single, accurate source of truth for my own work hours — office vs. home,
overtime banked and spent — instead of juggling loose notes and a spreadsheet that drifted
out of sync. This app is that source of truth: everything else (reports, TXT/CSV export,
the Google Calendar entries) is just a view generated from the one SQLite file.

## Features

- **Live clock in/out** — start/stop a session for Office or Home with one click; the
  month-to-date balance and the overtime bank are shown right above.

  ![Time tracking screen](screenshots/index.png)

- **Manual entry & editing** — add or correct historical sessions by hand. Green badges
  mark sessions already exported to Google Calendar.

  ![Edit entries screen](screenshots/manual.png)

- **Import** — load existing TXT, CSV or JSONL time logs into the database from the
  **"Import TXT / CSV / JSONL"** card in `manual.php` (or with the CLI scripts
  `import_txt.php`, `import_csv.php`, `import_jsonl.php`):
  1. Pick a `.txt`, `.csv` or `.jsonl` file.
  2. If the filename doesn't already encode the date (e.g. `praca-202601.txt` is read as
     January 2026), fill in the **Year and month** field — it overrides whatever the filename
     would otherwise imply.
  3. Click **Import**.

  Re-importing is meant for *replacing* data, not appending: for every date in the file, any
  sessions previously brought in by an import are deleted and replaced (sessions you added by
  hand on that date are left alone) — but **any special day on that date (vacation, sick
  leave, holiday, ...) is always deleted and recreated, even one you added or annotated by
  hand**, and the recreated entry loses its note. Only re-import a date when you mean to
  overwrite it.

  TXT files are one block per day, separated by a blank line, starting with a date line —
  several date formats are accepted (`2026-06-01`, `2026.06.01`, `27.03`, `Friday, 27.03`, …);
  the year falls back to the filename/override when the line itself doesn't have one:

  ```
  2026-06-01
  [B] 09:30 - 16:20
  [D] 2h
  ```

  | Marker | Meaning | Notes |
  |---|---|---|
  | `[B]` or no marker | office session | |
  | `[D]` | home session | `[D] 2h` (no times given) defaults to 2h |
  | `[K]` | conference | stored as an office session with a "Conference" note; no time range given = full 7h30min day |
  | `[OD]` | overtime taken | whole-day special day, no session |
  | `[L4]` | sick leave | whole-day special day, no session |
  | `[W]` / `[S]` / `[U]` | day off / holiday / vacation | whole-day special day, no session |

  A `HH:MM - HH:MM` range may be followed by `(XXX min)`, taken as the source of truth (and
  cross-checked against the calculated duration); without it, the duration is computed from
  the times.

  CSV mirrors the files in `data/demo/`: `date` is `DD.MM` (year comes from the
  filename/override), and the `week` column is only read for the literal value `L4` — no other
  special-day type has a CSV column, use TXT for those.

  ```
  date,week,day,office:start,office:end,office:h:min,office:min,remote:start,remote:end,remote:h:min,remote:min,total:min
  05.01,W2,Mon,8:15,17:10,8:55,535,,,,,535
  ```

  JSONL is one JSON object per day — the most complete format (special days with notes,
  `info` annotations), see `data/demo/demo-202601.jsonl`:

  ```
  {"date":"2026-02-11","special":"L4","sessions":[{"type":"home","start":"10:00","end":"11:30"}]}
  ```
- **Export** — download a given month back out as TXT, CSV or JSONL.
- **Reports**
  - Monthly report: table + Chart.js bar chart (office vs. home) with the monthly norm
    line overlaid.

    ![Monthly report screen](screenshots/reports.png)
  - Weekly report.
  - Overtime statistics, accumulated month over month.
- **Special days** — vacation, sick leave, holiday, day off, "overtime taken" (spending
  banked overtime as a day off), and a plain info annotation. All but the info annotation
  reduce the effective monthly norm.
- **Backup** — one-click DB snapshot from the UI, plus an automated daily/monthly backup via
  cron with rotation (see `backup.php`).
- **Google Calendar export (optional)** — push an individual session to a dedicated "Work
  Time" Google Calendar with one click; each session can only be exported once. One-way
  (database → Calendar, never the other direction). See setup below.

## Tech stack

- **PHP 8.x** — backend, no Composer, no framework
- **SQLite** — single-file database
- **Bootstrap 5** + **Chart.js** — UI and charts, both via CDN
- **Vanilla JS** + `fetch` — frontend talks to the backend through a small JSON API (`api.php`)

## Project structure

```
worktime-tracker/
├── index.php       — today's sessions + clock in/out + Google Calendar export button
├── manual.php       — add/edit historical entries, import/export, backup
├── reports.php      — monthly/weekly reports, overtime statistics
├── api.php          — JSON API: all reads/writes go through here
├── gcal_auth.php    — one-time Google Calendar OAuth authorization page
├── parser/          — TXT/CSV/JSONL parsing, report/export helpers, Google Calendar API helpers,
│                      database path (db_path.php)
├── data/
│   ├── init.sql     — database schema
│   ├── worktime-tracker.db   — SQLite database (not tracked in git)
│   ├── gcal_client_secret.json, gcal_token.json — Google OAuth secrets (not tracked in git)
│   └── demo/        — fictional demo data (Jan–Mar 2026) as TXT, CSV and JSONL
├── assets/          — frontend JS (app.js, charts.js, manual.js, reports.js)
├── tools/           — demo data generator, README screenshot script, isolation tests
├── init.php         — creates an empty database from data/init.sql
├── backup.php       — daily/monthly backup script (cron or systemd timer)
├── migrate_add_gcal.php — one-time DB migration for Google Calendar export
└── import_txt.php, import_csv.php, import_jsonl.php — CLI import scripts
```

## Getting started

```bash
git clone <this-repo>
cd worktime-tracker

# Create your own empty SQLite database from the schema (data/init.sql).
# Safe to re-run: it won't touch data/worktime-tracker.db if one already exists.
php init.php

# (optional) load the fictional demo data (Jan–Mar 2026). Skip this if you'd
# rather start from a clean, empty database — or use a separate demo database
# instead, see "Try the demo" below.
php import_jsonl.php data/demo/demo-202601.jsonl

# Run it
php -S localhost:7530
# → open http://localhost:7530
```

`data/worktime-tracker.db` is gitignored, so it's never committed — what you create with `php init.php`
(or load into it) stays local to your machine.

For always-on local use, this project normally runs as a `systemd --user` service so it
autostarts on login — see "Advanced setup" below.

## Try the demo

The environment variable `WORKTIME_DB` points the app at a different SQLite file (absolute
path, or relative to the project directory), so you can explore the app on fictional data
without touching your own database:

```bash
export WORKTIME_DB=data/demo.db          # gitignored
php init.php
for f in data/demo/demo-*.jsonl; do php import_jsonl.php "$f"; done
php -S localhost:7531
# → open http://localhost:7531 and pick January–March 2026 in Reports / Edit Entries
```

With a non-default database, backups (`backup.php` and the button in `manual.php`) and Google
Calendar export are disabled, so a demo can never touch your real backups or calendar.
`tools/test_isolation.sh` checks this on temporary databases: demo mode never changes the real
database, backups or Google Calendar (needs `strace`).

The demo files are generated deterministically (fixed random seed) and the README
screenshots are taken from them:

```bash
php tools/generate_demo_data.php        # rewrites data/demo/*.txt|csv|jsonl
python3 tools/make_screenshots.py       # rebuilds data/demo.db, rewrites screenshots/*.png
                                        # (needs: pip install playwright && playwright install chromium)
```

## Advanced setup

Three independent, optional pieces of configuration: autostart on login, pushing sessions
to Google Calendar, and automated local backups.

### Autostart on login (systemd)

`systemd --user` services start when you log in and stop when you fully log out (this is
different from running at boot — see `loginctl enable-linger` if you need that instead).

Create `~/.config/systemd/user/worktime-tracker.service`:

```ini
[Unit]
Description=worktime-tracker PHP dev server
After=network.target

[Service]
WorkingDirectory=/path/to/worktime-tracker
ExecStart=/usr/bin/php -S localhost:7530
Restart=on-failure
RestartSec=2

[Install]
WantedBy=default.target
```

Then enable and start it:

```bash
systemctl --user daemon-reload
systemctl --user enable --now worktime-tracker

# Status / logs
systemctl --user status worktime-tracker
journalctl --user -u worktime-tracker -f
```

### Google Calendar export (optional)

Pushes individual sessions to a dedicated "Work Time" Google Calendar, one click at a time, from
`index.php`. Entirely optional — skip this section if you don't need it. No Composer is used, so
OAuth2 and all Calendar API calls are made by hand over cURL (see `parser/gcal_helpers.php`).

1. **Create a Google Cloud project** at https://console.cloud.google.com/ and enable the
   **Google Calendar API** (APIs & Services → Library).
2. **Configure the OAuth consent screen** (APIs & Services → OAuth consent screen): User type
   *External*, add scope `https://www.googleapis.com/auth/calendar`, and add your own Google
   account under **Test users**. **Then click "Publish app" so the status is "In production"**
   — for personal use (a single account, the calendar scope) this needs no Google review.
   ⚠️ If you leave the app in **"Testing"** status, Google revokes the refresh token after
   **7 days**, so the export starts failing weekly with *"Token has been expired or revoked"*;
   publishing avoids that (see Troubleshooting below).
3. **Create an OAuth Client ID** (APIs & Services → Credentials → Create Credentials → OAuth
   client ID), application type **Web application**, with this exact Authorized redirect URI:
   ```
   http://localhost:7530/gcal_auth.php
   ```
   Download the resulting JSON and save it as `data/gcal_client_secret.json` (gitignored,
   never committed).
4. **Run the one-time DB migration** (adds the column that tracks which sessions were already
   exported): `php migrate_add_gcal.php`.
5. **Authorize**: open `http://localhost:7530/gcal_auth.php` in your browser and click
   "Authorize with Google". This stores a refresh token in `data/gcal_token.json` (gitignored)
   and creates the dedicated "Work Time" calendar on first run.
6. Done — closed sessions (with both a start and end time) on `index.php` (today) and
   `manual.php` (any month — including yesterday's, or any historical session) now show a
   **Calendar** button next to **Delete**. Once exported, it's replaced by an "Exported ✓"
   badge — each session can only be pushed once. Deleting an exported session also removes
   its Calendar event.

**Troubleshooting — export fails with "Token has been expired or revoked" (400):** Google
revoked the stored refresh token. The most common cause is leaving the OAuth consent screen in
**"Testing"** status, where refresh tokens expire after 7 days (hence the roughly weekly
recurrence). Fix it in two steps: (a) *immediately* — re-open `http://localhost:7530/gcal_auth.php`
and authorize again to store a fresh token; (b) *permanently* — publish the OAuth consent screen
("In production", step 2 above) so tokens stop expiring. The app detects this case and shows a
message pointing you back to `gcal_auth.php` instead of the raw Google error.

### Automated backups (cron)

Besides the manual "Save database backup" button in `manual.php`, `backup.php` is a CLI
script meant to run once a day via a regular system cron job — independent of any login
session, so it works even if `systemd --user` isn't currently active:

- **Daily**: a `VACUUM INTO` snapshot saved to `_backup/worktime-tracker-backup-<timestamp>.db`,
  then rotated to keep only the 10 most recent.
- **Monthly archive**: if `_backup/worktime-tracker-monthly-YYYY-MM.db` for the *previous* calendar
  month doesn't exist yet, create it. This check is idempotent, so a missed day (laptop
  asleep at 3am) doesn't lose the monthly archive — it's created on the next run instead.
  These files are never rotated/deleted.

Add to your crontab (`crontab -e`), using absolute paths since cron has a minimal
environment:

```
0 3 * * * /usr/bin/php /path/to/worktime-tracker/backup.php >> /path/to/worktime-tracker/_backup/cron.log 2>&1
```

```bash
# Check recent runs
cat _backup/cron.log

# Run the same thing manually
php backup.php
```

#### Alternative: systemd timer

Instead of cron you can use a `systemd --user` timer. With `Persistent=true` a run missed while
the laptop was off or asleep is caught up at the next login.

`~/.config/systemd/user/worktime-tracker-backup.service`:

```ini
[Unit]
Description=worktime-tracker database backup (daily + monthly archive)

[Service]
Type=oneshot
WorkingDirectory=/path/to/worktime-tracker
ExecStart=/usr/bin/php backup.php
```

`~/.config/systemd/user/worktime-tracker-backup.timer`:

```ini
[Unit]
Description=Daily timer for worktime-tracker database backup (03:00, catches up if missed)

[Timer]
OnCalendar=*-*-* 03:00:00
Persistent=true

[Install]
WantedBy=timers.target
```

```bash
systemctl --user daemon-reload
systemctl --user enable --now worktime-tracker-backup.timer

# Next/last run and logs
systemctl --user list-timers worktime-tracker-backup.timer
journalctl --user -u worktime-tracker-backup
```

Use either cron or the timer, not both.

## Roadmap / status

- ✅ Import (TXT + CSV + JSONL) and database
- ✅ Reports (monthly, weekly, overtime statistics)
- ✅ Live tracking (clock in/out, manual entries)
- ✅ Export to TXT/CSV/JSONL, local backup (manual + automated via cron or systemd timer)
- ✅ Google Calendar export (one-way: database → Calendar; per-session, manual button)

## A note on language

The UI, code and identifiers are in English; code comments are in Polish.

## License

MIT — see [LICENSE](LICENSE).
