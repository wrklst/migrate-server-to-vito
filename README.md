# Vito Migrator

Moves servers and their sites from **SpinupWP** and **Laravel Forge** to a self-hosted
[VitoDeploy](https://vitodeploy.com) instance, by recycling the machines they already run on: a server is emptied
or backed up, rebuilt with a fresh Ubuntu image at Hetzner, added to Vito, and gets its sites back.

> [!IMPORTANT]
> This is an internal tool of [WRKLST](https://github.com/wrklst), published as it is. It was built for our own
> servers, one migration at a time, and it holds API keys that can wipe machines. Read
> [Safety](docs/safety.md) before you connect anything. There is no support and no promise of stability.

## What it is

A Laravel application that runs **on your own computer only**. It has no login; it answers only requests from the
machine it runs on. It reads your inventory from the providers, records what every site is set up with, tells you
what a migration would lose, and then walks through a plan of small steps, each of which can be looked at before it
runs.

- **Inventory**: servers and sites from SpinupWP and Forge, matched with Hetzner Cloud servers by IP address and with DNS records
  at bunny.net and Cloudflare.
- **Setup audit**: page cache, Nginx rules, redirects, password protection, cron, Git deployment, workers, backups,
  PHP settings. What it finds is either carried over, or it **stops the migration** until somebody decided what to do
  about it. [Safety](docs/safety.md#what-it-does-not-stop-for) names the exceptions.
- **Plans** with four strategies: restore in place, rotate, or rebuild a server where it stands without touching
  DNS, from a backup on your machine or from a Hetzner volume next to the server. See [Strategies](docs/strategies.md).
- **Steps** that call the provider APIs, with a typed confirmation before sites go offline, a server is wiped or
  a copy is deleted. See [Steps](docs/steps.md).
- **The same functions as commands** (`php artisan migrator:*`, JSON output), so an AI assistant can operate it.

Once the servers are on Vito, switch to **admin mode** (the "…" menu, or `php artisan admin:mode admin`). The start
page then shows what needs attention in Vito (updates, backups, failed deployments, Docker, versions, from the
[Dashboard plugin](https://github.com/wrklst/vito-dashboard) of each project), the servers with their sites, and what
an AI assistant can be asked to do: move a site, create one, take a staging site live, deploy, add cron jobs and
workers, find out why a site fails. The assistant works through `php artisan admin:*`, the Vito API and SSH with sudo
on the servers, and asks before anything that changes DNS or deletes. The migration stays in the "…" menu.

The **Assistant** page runs the local Claude Code in the browser, with your login, like Herd Studio does: you see
which version and model answer, every tool call and its output, and you answer its permission prompts there. Other
command line agents like Codex can be added behind the same interface. See [The assistant in the browser](docs/assistant.md).

## How it is meant to be used

Two things make this tool pleasant, and it was built around both.

**Laravel Herd, ideally Herd Studio.** Herd serves the checkout at a local `.test` domain. The web interface
answers only at the address set as `APP_URL`. In Herd Studio the application, its terminal and an AI assistant sit
next to each other in one window: you look at the plan in the preview while the assistant runs the commands.

**An AI assistant, in concert with you.** A migration is a clear scenario with many small steps and the occasional
surprise: a site that uses something the tool does not carry over yet, a server that locks you out after a rebuild,
an API that changed. The assistant reads the plan, runs what is safe, shows you what is not, and when a step stops
it can look at the cause and extend the tool on the spot, with a test, instead of working around it. You stay the
one who decides: taking sites offline, detaching or wiping a server, and deleting an old copy or a volume need your
explicit yes for that exact server or site. The rules the assistant follows are in [`AGENTS.md`](AGENTS.md); how that
works in practice is described in [Working with an AI assistant](docs/ai-assistant.md).

You can use it without either. Then you click through the plan and run the printed commands yourself.

## Quick start

```sh
git clone https://github.com/wrklst/migrate-server-to-vito.git
cd migrate-server-to-vito
composer install
cp .env.example .env && php artisan key:generate
touch database/database.sqlite && php artisan migrate
npm install && npm run build
```

With Herd, park or link the directory and open `http://migrate-server-to-vito.test`. Set `APP_URL` in `.env` to that
address: the tool refuses requests for any other host. Then:

1. Open **Settings** and connect the providers ([Connections](docs/connections.md)).
2. Press **Sync inventory** on the inventory page. This only reads.
3. Look at **Setup**: what would be lost, per site and server.
4. Create a **plan** and work through it ([Getting started](docs/getting-started.md)).

"Try it with demo data" on the empty inventory loads an invented inventory. While it is loaded, no step and no sync
sends anything to an API.

## Documentation

- [Getting started](docs/getting-started.md): install, connect, sync, first plan
- [Connections](docs/connections.md): which token is needed for what
- [Strategies](docs/strategies.md): in place, rotate, and the rebuild from a local backup or a Hetzner volume
- [Steps](docs/steps.md): the steps of a plan, what they do and what they refuse to do
- [What is carried over](docs/setup.md): the setup audit and what happens to each kind of setup
- [Commands](docs/commands.md): the `migrator:*` commands
- [Working with an AI assistant](docs/ai-assistant.md)
- [The assistant in the browser](docs/assistant.md): Claude Code in the web interface
- [Safety](docs/safety.md): what can go wrong and what guards against it
- [Limitations](docs/limitations.md)

## Requirements

PHP 8.4.1 or newer, Composer, Node.js, SQLite, and on the machine that runs it: `ssh` with a key that is authorised
on your servers, `tar`, `gzip`, `rsync`, `openssl`. Built and used on macOS with Laravel Herd.

## Development

```sh
php artisan test     # the whole suite; nothing in it talks to a real provider
vendor/bin/pint      # code style
```

Every behaviour that protects a server or a site should have a test; not all have one yet. If you extend a step,
extend its test, or write the missing one.

## License

MIT. See [LICENSE](LICENSE).
