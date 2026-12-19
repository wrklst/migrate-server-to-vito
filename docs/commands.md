# Commands

Everything the web interface does is available as a command, except the **Assistant** page and loading and removing the
demo data. Every command answers in JSON, except for errors it did not expect, which come as plain text.

| Command | Purpose |
| --- | --- |
| `php artisan migrator:status` | Connections, inventory counts, open setup items, plan progress |
| `php artisan migrator:connect <provider> [--set=key=value] [--add-account=Name] [--rename-account="Old=New"] [--remove-account=Name]` | Change the settings of `spinupwp`, `forge`, `hetzner`, `bunny`, `cloudflare` or `vito` and test the connection. `--add-account` reads its token from the environment variable `MIGRATOR_TOKEN` |
| `php artisan migrator:sync` | Read servers, sites, setup and DNS from all providers. Changes nothing. Takes minutes |
| `php artisan migrator:inventory [--server=]` | Servers and their sites |
| `php artisan migrator:setup [--site=] [--server=] [--kind=] [--all] [--take-on] [--reopen] [--omit=]` | What sites and servers use, and what is not carried over. `--omit=<text>` with `--site` leaves locations of its vhost that hold the text out of the vhost on Vito, from the next time its settings are recorded |
| `php artisan migrator:vito-projects` | The projects of the Vito instance |
| `php artisan migrator:plan:create <server>... --project= [--strategy=in_place\|rotate\|offline\|offline_volume] [--parking=] [--live=] [--replace]` | Create the plan. Changes nothing on any server. `--live=<domain>` with `offline_volume` and `--parking`: that site of a Forge server stays reachable on the parking server while its own is rebuilt |
| `php artisan migrator:plan [--next] [--round=]` | The plan with the ID and state of every step; `--next` lists the first open step of every block, also where the server is not ready yet |
| `php artisan migrator:step <id> [--run] [--done] [--reopen] [--confirm=] [--services=]` | Show a step with its commands, run it, tick it off or reopen it |
| `php artisan migrator:backups <server> [--apply] [--retry-failed] [--native] [--remove-native]` | The backups of the sites of a Vito server; `--apply` has every site backed up every night, files and databases in one archive. Needs the plugin [Backup Policies](https://github.com/wrklst/vito-backup-policies) from version 0.2.0 on in Vito. `--native` also lists the backups Vito takes itself; `--remove-native` deletes them with their files, without asking, for sites the plugin has a good backup of. |
| `php artisan migrator:plan:discard` | Discard the plan and its progress, without asking, as `--replace` does. Use neither once a site or a database has moved or a server is offline: the plan then holds what the sites need to come back, see [Getting started](getting-started.md#create-a-plan) |
| `php artisan migrator:standin <name> --for=<server> --type= [--location=]` | Create a temporary server at Hetzner that stands in for the sites of another one. Billed by the hour until you delete it |
| `php artisan migrator:readable [server]` | What the web server of a Vito server cannot read below the web roots of its sites. Only reads |
| `php artisan migrator:certificate <domain> [--auto] [--drop-delegation] [--staging]` | Issue the certificate of a site on Vito again through DNS. `--auto` has the server renew it by itself instead and adds an NS record at bunny.net; `--drop-delegation` deletes a CNAME at `_acme-challenge`; `--staging` puts a test certificate in place that browsers do not trust: not for a site people visit |

A step that takes sites offline, detaches or wipes a server, or deletes an old copy or a volume only runs with
`--confirm=<name>`, the name of the server or site exactly as the step shows it.

Backups and restores run for minutes to hours. Run those steps from the command line, not in the browser, and give
them time.

## Admin mode

Once the servers are on Vito, `php artisan admin:mode admin` makes the tool a console for Vito. These commands ask
Vito, not the inventory of the migration, and answer in JSON like the others.

| Command | Purpose |
| --- | --- |
| `admin:status [--fresh]` | What needs attention and what is in order, from the Dashboard plugin of every project |
| `admin:sites [domain] [--server=]` | Servers and sites; with a domain its server, user, path, repository, cron jobs and workers |
| `admin:deploy <domain> [--no-wait]` | Deploy a site and wait for the result |
| `admin:cron <domain> [--add=] [--every=]` | List or add cron jobs, as the user of the site |
| `admin:worker <domain> [--add=] [--processes=] [--name=]` | List or add workers, as the user of the site |
| `admin:mode [admin\|migration]` | Show or switch the mode |
