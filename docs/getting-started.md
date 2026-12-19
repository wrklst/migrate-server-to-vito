# Getting started

## Install

```sh
git clone https://github.com/wrklst/migrate-server-to-vito.git
cd migrate-server-to-vito
composer install
cp .env.example .env && php artisan key:generate
touch database/database.sqlite && php artisan migrate
npm install && npm run build
```

Serve it with [Laravel Herd](https://herd.laravel.com): put the directory into a parked folder or run `herd link`,
then set `APP_URL` in `.env` to the address Herd gives it, for example `http://migrate-server-to-vito.test`.

The tool has no login. It only answers requests that come from the machine it runs on, are addressed to the host in
`APP_URL`, and carry none of the usual headers of a proxy. That does not replace a login: do not put it on a server
and do not share it through a tunnel.

All settings, including API tokens, and what a plan records for its sites, such as database passwords, are stored
encrypted in the local SQLite database with the `APP_KEY` of your `.env`. Keep that key: without it the settings
page no longer opens, and a plan that is under way cannot be finished.

## Connect

Open **Settings** and enter the tokens of the providers you use. Saving a connection tests it. Which token needs
which permissions is listed in [Connections](connections.md).

## Sync

**Sync inventory** on the **Inventory** page reads servers, sites, their setup and the DNS records of your zones. It
changes nothing anywhere. Forge limits how fast it may be asked, so a sync can take a few minutes.

After the sync:

- **Inventory** lists the servers with their sites and where they are in the migration,
- **Setup** lists what the sites and servers are set up with, split into what is carried over and what is not.

## Decide about what is not carried over

Every kind of setup listed as not carried over stops the site or server it belongs to. For each you can:

- **add support** for it (the code is in `app/Services/SetupAudit.php` and the step that should carry it over), or
- **take it on by hand**: you promise to recreate it yourself after the move. The item then no longer stops anything.

See [What is carried over](setup.md).

## Create a plan

Choose a [strategy](strategies.md), the servers in the order they are to be migrated, and the Vito project the
rebuilt servers are added to. Creating a plan changes nothing on any server. A plan can be discarded and created
again until it has moved a site or a database or taken a server offline; the inventory is not affected. What its
steps created by then stays (sites, databases and their users in Vito, a volume at Hetzner that is billed). A new plan
picks up none of it, except a stand-in server and the databases copied to it: delete the rest first. Once a site or a
database has moved or a server is offline, the plan holds what the sites need to come back, and for a server that has
left its old panel no new plan can be made. The tool does not stop you from discarding the plan even then.

## Work through the plan

The plan is a list of rounds, blocks and steps. Inside a block the steps run in order. Each step shows what it will
do; automatic steps have a **Run** button, steps done by hand show the commands to run and **Mark as done**.

Steps that take sites offline, detach or wipe a server, or delete an old copy or a volume ask you to type the name of
the server or site.

Some steps take minutes (snapshots, the installation by Vito). They then show **Check again**; press it until they are
done. A backup or a restore runs for minutes to hours in one go: start it on the command line
([Commands](commands.md)), because the page may give up before it ends, and pressing the button again can start a
second run beside the first. Where a step says that its result appears there when it is done, it is still working: wait
for that and do not run it a second time, see [When a step does not finish](steps.md#when-a-step-does-not-finish).

## With an assistant

Everything above can be done with `php artisan migrator:*` commands instead, which is how an AI assistant operates
the tool. See [Commands](commands.md) and [Working with an AI assistant](ai-assistant.md).
