# Rebel Backfill Goals

[![PHPCS check](https://github.com/Digitalist-Open-Cloud/Matomo-Plugin-RebelBackfillGoals/actions/workflows/phpcs.yaml/badge.svg)](https://github.com/Digitalist-Open-Cloud/Matomo-Plugin-RebelBackfillGoals/actions/workflows/phpcs.yaml)
[![Semgrep OSS scan](https://github.com/Digitalist-Open-Cloud/Matomo-Plugin-RebelBackfillGoals/actions/workflows/semgrep.yaml/badge.svg)](https://github.com/Digitalist-Open-Cloud/Matomo-Plugin-RebelBackfillGoals/actions/workflows/semgrep.yaml)
[![Test plugin with Matomo](https://github.com/Digitalist-Open-Cloud/Matomo-Plugin-RebelBackfillGoals/actions/workflows/matomo.yaml/badge.svg)](https://github.com/Digitalist-Open-Cloud/Matomo-Plugin-RebelBackfillGoals/actions/workflows/matomo.yaml)
[![PHPStan check](https://github.com/Digitalist-Open-Cloud/Matomo-Plugin-RebelBackfillGoals/actions/workflows/phpstan.yaml/badge.svg)](https://github.com/Digitalist-Open-Cloud/Matomo-Plugin-RebelBackfillGoals/actions/workflows/phpstan.yaml)

A Matomo plugin that fills a goal with the conversions earlier visits would have had. Matomo
counts a goal from the moment it is created. This plugin goes through the stored page views,
downloads, outlinks and events of a period, adds a conversion for each one that matches the
goal, and has Matomo process the reports of those days again. A backfill can be undone.

## Install

Put the plugin in `plugins/RebelBackfillGoals` and activate it:

```sh
./console plugin:activate RebelBackfillGoals
```

## What can be backfilled

- Goals triggered by a page address, a page title, a download, an outlink or an event.
  Goals triggered manually or by the length of a visit cannot: earlier visits hold no trace of
  them.
- Days that still have their raw data, up to and including yesterday. Where Matomo deletes old
  raw data, only days whose whole week and month are still there.
- A conversion the goal already has is never added twice. A goal that counts once in a visit
  gets one conversion in a visit.

A backfilled conversion has the revenue of the goal, or the value of the event when the goal
says so, and the referrer, country and device of its own visit.

## Use

You need admin access to the website.

### In Matomo

Open Goals → Backfill. Pick a goal, preview a day or the week up to it, pick the period and add
the conversions. The list below shows every backfill of the website, with undo. A run goes on
while the page is open, and the hourly task of Matomo goes on with it after that.

### Console

Show what a backfill would add. Nothing is changed:

```sh
./console rebelbackfillgoals:run --idsite=<id> --idgoal=<id> --start=<YYYY-MM-DD> --end=<YYYY-MM-DD> --dry-run
```

Add the conversions:

```sh
./console rebelbackfillgoals:run --idsite=<id> --idgoal=<id> --start=<YYYY-MM-DD> --end=<YYYY-MM-DD>
```

The command prints the ID of the run. Take away what a run has added:

```sh
./console rebelbackfillgoals:run --idsite=<id> --run=<id> --undo
```

A run that was interrupted goes on with `--idsite=<id> --run=<id>`. The hourly task of Matomo
goes on with unfinished runs too.

### API

| Method | What it does |
|---|---|
| `RebelBackfillGoals.getGoals` | The goals of a website, and whether they can be backfilled |
| `RebelBackfillGoals.getPeriod` | The days that can be backfilled, and the limits |
| `RebelBackfillGoals.preview` | Searches up to seven days and returns what a backfill would add, by day, with examples. Changes nothing |
| `RebelBackfillGoals.startBackfill` | Creates a run for a period |
| `RebelBackfillGoals.continueRun` | Works on a run for a few seconds. Call it again while `is_working` is true |
| `RebelBackfillGoals.getRun`, `getRuns` | The state of one run, or of all runs of a website |
| `RebelBackfillGoals.undoRun` | Turns a run into the task to take away what it added. Continue with `continueRun` |

A website has one unfinished run at a time. A run stops when its goal is changed or deleted
while it works; undo it, or start a new one.

## Configure

A backfill covers 90 days at most. Change it under Administration → System → General settings
→ RebelBackfillGoals, or in `config/config.ini.php`, which decides when it is set:

```ini
[RebelBackfillGoals]
max_days = 30
```

A long period means that Matomo processes the reports of many days again.

## Audit log

With RebelAuditLog active, a backfill that is started or undone is logged, from Matomo and from
the console.

## Before you uninstall

The conversions a backfill has added stay in Matomo when the plugin is uninstalled, and the
plugin's record of which they are is deleted with it. Undo the runs you do not want to keep
first.

## What the plugin changes

It writes to Matomo's own tables: it adds rows to `log_conversion`, marks the visit as
converted in `log_visit`, and marks the reports of the days for processing. Its own tables are
`rebelbackfillgoals_run` and `rebelbackfillgoals_added`. It makes no requests to other servers.

## License

GPL v3 or later. See [LICENSE.md](LICENSE.md).
