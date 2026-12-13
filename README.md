# xe-cron

![xe-cron](docs/screenshots/jobs.png)

A [phpxe-desktop](https://github.com/acidtumbleweed/phpxe-desktop) app that runs the scheduled jobs of the apps and
sites you work on while your computer is on — or when you click **Run now**.

- **Dev**: every project open in xe-developer that has an `xe-cron.json` shows up by itself.
- **Live**: add any other folder (a live copy of a site, another app) with **＋ Add a folder**.
- Nothing runs until you approve a project's jobs. If its commands or schedules change, xe-cron asks again.
- Each run keeps its output and exit code (the last 50 per job). Jobs over their timeout are stopped.
- **Pause all** stops every schedule. **Run on schedule** switches one project's schedule off, and its jobs still run by hand.
- **Start when I sign in** (Settings, or when you approve your first project) keeps the jobs running whenever the computer is on: xe-cron sits in the tray. Off by default.
- The tray shows how many jobs there are and lights up when one failed.

## xe-cron.json

Put it at the project's root:

```json
{
    "name": "TCG Merchants",
    "jobs": [
        {"id": "cron", "name": "Scheduler", "run": ["php", "bin/cron.php"], "every": "1m", "timeout": 900,
         "description": "Prices, sets and sealed products: decides itself what's due."},
        {"id": "sealed", "name": "Fill sealed products", "run": ["php", "bin/sealed.php"], "manual": true}
    ]
}
```

| Key | |
|---|---|
| `id` | a-z, 0-9, `-`, `_`; unique |
| `name`, `description` | shown in the list |
| `run` | the program and its arguments, as a list. No shell. Runs in the project's folder. `php` = the computer's PHP (Settings), not xe-cron's own. |
| `every` | `1m`, `15m`, `2h`, `1d`… (the first run is right away) |
| `cron` | five fields, local time: `*/5 * * * *` |
| `manual` | `true` = only run by hand |
| `timeout` | seconds, default 3600 |

A job gets `XE_CRON=1` and `XE_CRON_TRIGGER` (`schedule` or `manual`) in its environment.

## How it works

At start (`background.onStart` → `/start`), the app runs `bin/worker.php loop`. Once a minute this loop starts every due
job as its own process (`bin/worker.php run`), for as long as the app's server runs. xe-developer's project list is read
from its database, read-only.

Working on it: `composer install`, `vendor/bin/phpxe build pages build --config=phpxe.json --format=php`,
`php tests/run.php`, `phpxe-desktop run`.
