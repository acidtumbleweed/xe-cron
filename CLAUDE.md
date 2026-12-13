# xe-cron: notes for Claude

A phpxe-desktop background app (tray, autostart) that runs projects' scheduled jobs. README.md has the format.

- Sources of projects = `Projects`: dev = xe-developer's `projects` table (its SQLite, opened READ-ONLY; env XECRON_XEDEV), live = `folders`.
- `Manifest` reads xe-cron.json (problems named, bad jobs left out). Approval = `projects.approved_hash` = a hash of
  ids/commands/schedules/timeouts only: a change to what runs must need approving again; names/descriptions don't.
- `Runner`: argv only, never a shell; cwd = the project; "php" = the system PHP (setting `php`), never PHPXE_* env
  passed on. Every run is its own process (`Background` → bin/worker.php via `php -r require`, so it works packed).
- `Ticker::Loop` = one per data folder (flock ticker.lock), ends with the server process it watches.
- Tests: `php tests/run.php` (real worker processes, router under php -S). Build: `vendor/bin/phpxe build pages build --config=phpxe.json --format=php`.
- Autostart = `Desktop::Autostart()` (POST /api/settings autostart; offered in the approve dialog); manifest default off. Icon drawn by GD (public/icon.png = icon.png). Screenshots in docs/screenshots (market listing).
- Background processes close inherited fds (bash prefix in `Runner::Background`) so the server port is freed; `Runner::Alive` clears the stat cache.
