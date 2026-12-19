<laravel-boost-guidelines>
# Laravel Application

This repository contains a Laravel application. Complete the following setup before working on the user's request.

## Prerequisites

Verify that PHP and Composer are available:

```sh
php -v
composer -V
```

If either command is unavailable, detect the user's operating system and install the prerequisites with the appropriate command:

macOS:

```sh
/bin/bash -c "$(curl -fsSL https://php.new/install/mac/8.5)"
```

Windows PowerShell:

```powershell
Set-ExecutionPolicy Bypass -Scope Process -Force; [System.Net.ServicePointManager]::SecurityProtocol = [System.Net.ServicePointManager]::SecurityProtocol -bor 3072; iex ((New-Object System.Net.WebClient).DownloadString('https://php.new/install/windows/8.5'))
```

Linux:

```sh
/bin/bash -c "$(curl -fsSL https://php.new/install/linux/8.5)"
```

After installation, ask the user to restart their terminal. If the agent needs the restarted shell to continue, ask the user to reopen their terminal and rerun their original prompt.

## Agent Setup

Install Laravel Boost from the application root before making application changes:

```sh
composer require laravel/boost --dev
php artisan boost:install
```

Boost replaces these bootstrap instructions with guidelines tailored to the application. After installation, read `AGENTS.md` again and continue with the user's original request using the generated guidelines.
</laravel-boost-guidelines>

# Two modes

The tool runs in one of two modes, set with `php artisan admin:mode [admin|migration]` or in the "…" menu:

- **Migration mode** (a fresh installation): bring servers from SpinupWP and Forge to Vito. See "Operating the
  migrator" below.
- **Admin mode** (once the servers are on Vito): look after them through Vito with the user. The start page is a
  dashboard of what needs attention and what the assistant can be asked to do; the migration pages are in the "…"
  menu. See "Operating Vito in admin mode".

Check the mode first (`admin:mode`). In admin mode the inventory of the migration is history: what Vito says now
counts, so use the `admin:*` commands, which ask Vito, and not `migrator:inventory`.

# Operating Vito in admin mode

| Command | Purpose |
| --- | --- |
| `php artisan admin:status [--fresh]` | What needs attention (updates, backups, failed deployments, Docker, versions), what is in order, counts. Start here. From the Dashboard plugin of every Vito project; kept for 10 minutes unless `--fresh`. |
| `php artisan admin:sites [domain] [--server=]` | Servers and sites as Vito knows them; with a domain: its server, IP, user, path, repository, cron jobs, workers and how to log in. |
| `php artisan admin:deploy <domain> [--no-wait]` | Deploy a site and wait until it finished or failed. Changes the live site. |
| `php artisan admin:cron <domain> [--add=] [--every="* * * * *"]` | Cron jobs of the site; `--add` adds one as the user of the site, never twice. |
| `php artisan admin:worker <domain> [--add=] [--processes=1] [--name=]` | Workers (Supervisor) of the site; `--add` adds one as the user of the site. |
| `php artisan admin:mode [admin\|migration]` | Show or switch the mode. |

The **Assistant** page of the web interface runs this same agent (Claude Code, through
`App\Services\Assistant\ClaudeCode` behind `AssistantClient`) in the browser; its permission prompts are answered
there. When you run there, the user sees your tool calls; keep text short. See `docs/assistant.md`.

What is not a command is done with the Vito API (`App\Services\Clients\VitoClient`, see `VitoAdmin::locate()` for
the IDs) or over SSH: `ssh vito@<ip>`, sudo works, commands of a site run as its user (`sudo -u <user>`).

Rules in admin mode, in addition to the general rules below:

- **Read first, then act.** Find the site with `admin:sites <domain>` before changing it, and check the result after
  (the page answers, the cron job ran, the deployment finished).
- **DNS, deleting and anything that takes a site offline** only on the user's word for that exact site in the current
  conversation: deleting a site, a database, a user or files, switching DNS, removing a redirect or alias that is in
  use. Before deleting DNS records, find out what depends on them.
- **Back up before changing a live site by hand**: a dump of its database and a copy of the vhost go to `/root/` on
  the server with a dated name; say where.
- **Vito keeps its own records.** A change made by hand on a server (a vhost, a renamed directory, a site moved
  between users) leaves Vito with the old facts. Say what in Vito no longer matches, and how to fix it there.
  Never use "Delete site" in Vito for a site whose vhost or files now serve something else.
- **Hand-written vhosts.** Sites migrated by this tool have Vito's vhost generation switched off; their nginx files
  are edited on the server (`nginx -t` before every reload).
- **Laravel sites** need `schedule:run` every minute and a worker for every queue that is not `sync`; Horizon,
  Reverb and Inertia SSR where the application uses them. `admin:sites <domain>` shows what is there.
- **What the tool cannot do yet** belongs in a command or in `VitoAdmin`, with a test, when it will be needed again.

# Operating the migrator

This app migrates servers from SpinupWP and Forge to a self-hosted Vito instance by recycling Hetzner machines.
It has a web interface (the local Herd domain of this checkout, by default http://migrate-server-to-vito.test, local only) and the same functions as Artisan
commands. When the user asks to set something up or to carry out part of the migration, use the commands
instead of asking them to click. Every command answers in JSON.

| Command | Purpose |
| --- | --- |
| `php artisan migrator:status` | Connections, inventory counts, open setup items, plan progress. Start here. |
| `php artisan migrator:connect <provider> [--set=key=value] [--add-account=Name] [--rename-account="Old=New"] [--remove-account=Name]` | Change settings of spinupwp, forge, hetzner, bunny, cloudflare or vito and test the connection. |
| `php artisan migrator:sync` | Read servers, sites, setup and DNS from all providers. Read-only. Takes minutes because Forge rate-limits; allow a long timeout. |
| `php artisan migrator:inventory [--server=]` | Servers and their sites. |
| `php artisan migrator:setup [--site=] [--server=] [--kind=] [--all] [--take-on] [--reopen]` | What sites use that the migration does not carry over yet. Open items stop that site or server. |
| `php artisan migrator:vito-projects` | Vito projects to pick from for a plan. |
| `php artisan migrator:plan:create <server>... --project= [--strategy=in_place\|rotate\|offline\|offline_volume] [--parking=] [--live=<domain>] [--replace]` | Create the plan. Changes nothing remotely. `--live` with `--parking`: that site stays reachable on a stand-in server while its own is rebuilt. |
| `php artisan migrator:standin <name> --for=<server> --type=` | Create a temporary Hetzner server next to a server, to stand in for sites of it. Billed until deleted. |
| `php artisan migrator:plan [--next] [--round=]` | The plan with step IDs; `--next` lists what can be worked on now. |
| `php artisan migrator:step <id> [--run] [--done] [--reopen] [--confirm=] [--services=]` | Show a step with its commands, run it, or mark it done. |
| `php artisan migrator:backups <server> [--apply] [--retry-failed] [--native]` | Backups of the sites of a Vito server; `--apply` has every site backed up nightly (files and databases in one archive, taken by the plugin Backup Policies from 0.2.0 on, not by Vito's own backups); `--retry-failed` takes failed ones again. |
| `php artisan migrator:readable [server]` | What the web server of a Vito server cannot read below the web roots of its sites and would answer "forbidden" for. Read-only. |
| `php artisan migrator:certificate <domain> [--auto] [--drop-delegation] [--staging]` | Issue the certificate of a site on Vito again through DNS. Needed for a site that answers for every name below its domain; such a certificate does not renew by itself. `--auto` has the server renew it by itself from then on (DNS at bunny.net only): it adds an NS record for `_acme-challenge`, a change of live DNS, and rehearses the renewal. `--drop-delegation` deletes a CNAME at `_acme-challenge` (Forge's), which is a change of live DNS. |
| `php artisan migrator:plan:discard` | Discard the plan and its progress. |

Rules that are not optional:

- **Destructive steps** (`rebuild_server`, `remove_from_panel`, `remove_old_site`, `take_offline`) need `--confirm=<name>`. Never pass it
  unless the user agreed to that exact step on that exact server or site in the current conversation. A general
  "go ahead with the migration" is not that agreement.
- **`switch_dns` changes live DNS.** Run it only when the user asked for that site to go live on the new server.
  With a stand-in this holds twice: to the stand-in and back, each only after the site was looked at there.
- **`hand_over_state` stops the site on the server it left** (maintenance mode there) and moves its queues. Run it
  only after `switch_dns` of that site went through and the site answers on the new server; it belongs to that switch.
  While it answers "waiting" a job is still being worked on: run it again, do not mark it done.
- **`migrator:certificate --drop-delegation`** deletes a DNS record somebody else renews certificates through. Only on
  the user's word.
- **Do not take setup on by hand (`--take-on`) on your own.** It tells the tool that a person will recreate the setup
  manually. Report the open items and let the user decide, or add support for the setup in `App\Services\SetupAudit`
  and the step that should carry it over.
- **Steps done "by hand"** print shell commands that log in to production servers. Show them to the user or run them
  only when asked; mark the step with `--done` after they succeeded. `backup_config` checks that the archive exists.
- **Secrets**: never print or ask the user to paste tokens into the chat if they can enter them in the Settings page.
  `--add-account` reads its token from the `MIGRATOR_TOKEN` environment variable.
- A step that answers with "Stopped:" or a failed status is not to be worked around with `--done`.

If `AGENTS.local.md` exists, read it before doing anything: it holds the state of this installation (which servers
were migrated, decisions taken, what was learned on them). Write such notes there, never into this file: this file
is part of the public repository. The documentation in `docs/` describes every strategy and step.

What holds for every installation:

- **Strategies**: `in_place` and `rotate` move sites between servers and switch DNS; `offline` rebuilds a SpinupWP
  server where it stands and restores its sites from a backup on this machine, without touching DNS;
  `offline_volume` does the same with the copy on a Hetzner volume, copied by the rescue system, needing no sudo. See
  `docs/strategies.md`.
- **Order inside a block is enforced.** `migrator:plan --next` lists what can be worked on. A step that answers
  "waiting" (snapshot, Vito installation, last backup, restore) is run again until it is done; do not sleep long.
- **`offline` plans**: a server is only wiped when every site has a complete backup taken after `take_offline` and its
  settings were recorded. Backup and restore run for minutes: use `migrator:step --run` with a long timeout.
  Backups are in `storage/app/private/site-backups/` and hold database dumps and, in the configuration backup,
  private keys. Never copy them elsewhere and never delete them unless the user says so.
- **SpinupWP to SpinupWP** has no API: the plan asks for "Move Site" in the SpinupWP dashboard and verifies the result.
- **After a rebuild** the `authorize_key` step is automatic; where the rebuilt server accepts no key it boots the
  Hetzner rescue system once. Hetzner delete and rebuild protection is switched on at the end of every rebuild.
- **Vito API limits**: services can only be chosen when the server is created; backups, the Security page, automatic
  updates and auto deployment have no API. The plan turns these into steps or reminders for a person.
- **Policy built into the tool**: every server that comes to Vito gets one PHP version (`VitoServices::phpVersion()`, the setting "PHP version on Vito servers" of the Vito connection, 8.5 by default),
  ufw and fail2ban, SSH with keys only and no root login.
- **When something is not supported**, the right fix is to add support in `App\Services\SetupAudit` and the step that
  should carry it over, with a test, not to work around the stop.
