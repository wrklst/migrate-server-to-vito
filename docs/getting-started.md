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
`APP_URL`, and did not pass a proxy or tunnel. Do not put it on a server and do not share it through a tunnel.

All settings, including API tokens, are stored encrypted in the local SQLite database with the `APP_KEY` of your
`.env`. Losing the key means entering the tokens again; nothing else depends on it.

## Connect

Open **Settings** and enter the tokens of the providers you use. Each connection has a **Test** button. Which token
needs which permissions is listed in [Connections](connections.md).

## Sync

**Sync** on the dashboard reads servers, sites, their setup and the DNS records of your zones. It changes nothing
anywhere. Forge limits how fast it may be asked, so a sync can take a few minutes.

After the sync:

- the **dashboard** lists the servers with their sites and where they are in the migration,
- **Setup** lists what the sites and servers are set up with, split into what is carried over and what is not.

## Decide about what is not carried over

Every kind of setup the tool does not carry over stops the site or server it belongs to. For each you can:

- **add support** for it (the code is in `app/Services/SetupAudit.php` and the step that should carry it over), or
- **take it on by hand**: you promise to recreate it yourself after the move. The item then no longer stops anything.

See [What is carried over](setup.md).

## Create a plan

Choose a [strategy](strategies.md), the servers in the order they are to be migrated, and the Vito project the
rebuilt servers are added to. Creating a plan changes nothing on any server. A plan can be discarded and created
again at any time; the inventory is not affected.

## Work through the plan

The plan is a list of rounds, blocks and steps. Inside a block the steps run in order. Each step shows what it will
do; automatic steps have a **Run** button, steps done by hand show the commands to run and a **Done** button.

Steps that destroy data or take sites offline ask you to type the name of the server or site.

Some steps take minutes (snapshots, the installation by Vito, backups). They answer "in progress"; run them again
until they are done.

## With an assistant

Everything above can be done with `php artisan migrator:*` commands instead, which is how an AI assistant operates
the tool. See [Commands](commands.md) and [Working with an AI assistant](ai-assistant.md).
