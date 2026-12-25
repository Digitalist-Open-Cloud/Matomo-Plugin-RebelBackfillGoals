# Changelog

## [6.0.0] - 2026-12-25

### Changed

- Requires Matomo 6.

### Added

- Backfill of a goal: the conversions that earlier visits would have had are added for a period, for goals triggered by a page address, a page title, a download, an outlink or an event.
- "Backfill" in the Goals menu, for admins of the website: preview, add, and the list of backfills with undo.
- A preview of up to seven days that shows what a backfill would add, by day and with examples, and changes nothing.
- Undo of a backfill. Conversions that Matomo tracked itself are never removed.
- The console command `rebelbackfillgoals:run`, with `--dry-run` to see what would be added and `--undo` to take a run away.
- A limit on the days of one backfill, 90 by default, as a system setting or as `max_days` under `[RebelBackfillGoals]` in the config file.
