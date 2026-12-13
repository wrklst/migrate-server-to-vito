# Commands

Everything the web interface does is available as a command. Every command answers in JSON.

| Command | Purpose |
| --- | --- |
| `php artisan migrator:status` | Connections, inventory counts, open setup items, plan progress |
| `php artisan migrator:connect <provider> [--set=key=value] [--add-account=Name] [--rename-account="Old=New"] [--remove-account=Name]` | Change the settings of `spinupwp`, `forge`, `hetzner`, `bunny`, `cloudflare` or `vito` and test the connection. `--add-account` reads its token from the environment variable `MIGRATOR_TOKEN` |
| `php artisan migrator:sync` | Read servers, sites, setup and DNS from all providers. Changes nothing. Takes minutes |
| `php artisan migrator:inventory [--server=]` | Servers and their sites |
| `php artisan migrator:setup [--site=] [--server=] [--kind=] [--all] [--take-on] [--reopen]` | What sites and servers use, and what is not carried over |
| `php artisan migrator:vito-projects` | The projects of the Vito instance |
| `php artisan migrator:plan:create <server>... --project= [--strategy=in_place\|rotate\|offline] [--parking=] [--replace]` | Create the plan. Changes nothing on any server |
| `php artisan migrator:plan [--next] [--round=]` | The plan with the ID and state of every step; `--next` lists what can be worked on |
| `php artisan migrator:step <id> [--run] [--done] [--reopen] [--confirm=] [--services=]` | Show a step with its commands, run it, tick it off or reopen it |
| `php artisan migrator:backups <server> [--apply] [--retry-failed] [--native]` | The backups of the sites of a Vito server; `--apply` has every site backed up every night, files and databases in one archive. Needs the plugin [Backup Policies](https://github.com/wrklst/vito-backup-policies) from version 0.2.0 on in Vito. `--native` also lists the backups Vito takes itself. |
| `php artisan migrator:plan:discard` | Discard the plan and its progress |

A step that destroys data or takes sites offline only runs with `--confirm=<name>`, the name of the server or site
exactly as the step shows it.

Backups and restores run for minutes to hours. Run those steps from the command line, not in the browser, and give
them time.
