# Safety

This tool can delete servers from their panels and rebuild machines. What guards against mistakes, and what does
not:

## Guards in the tool

- **Local only.** No login, no remote access: requests must come from the machine itself, for the host in `APP_URL`,
  without proxy headers.
- **Typed confirmation**, the name of the server or site, before sites are taken offline, a server is detached or
  wiped, or an old copy or a volume is deleted. None is asked for when any other step is reopened and run again: a
  restore, or bringing a site up to date from its stand-in, then overwrites what the site took in since, and preparing
  a server that is in use can boot it into the rescue system. Nor when the move to a stand-in or back stops a site on
  the server it left.
- **Order.** Steps of a block run in order; a later step refuses while an earlier one is open.
- **Setup the tool lists as not carried over stops the site or server.** What it does not find, what the chosen
  strategy leaves behind and what comes out changed does not, see [below](#what-it-does-not-stop-for).
- **A server is only wiped when it is dispensable.** When sites are moved away (`in_place`, `rotate`): no site and no
  DNS record of an authoritative zone points at it (DNS at a provider that is not connected cannot be checked), and
  its configuration backup is on this machine; whether a site arrived whole is for you to check. When it is rebuilt
  where it stands (`offline`, `offline_volume`): every site has a complete, checked backup taken after the sites went
  offline, and its settings were recorded. Only the sites of the last sync count, each on one server only:
  a site created since, or a second copy of one that is known on another server, can be wiped unnoticed. After
  creating a site, sync, and create the plan again as long as it has not moved a site or a database or taken a server
  offline. From then on it must not be replaced, see [Getting started](getting-started.md#create-a-plan): create no
  new site on a server it has yet to wipe.
- **Forge servers are archived, never deleted.** Deleting in Forge destroys the machine at the provider.
- **Hetzner protection** against deletion and rebuild is switched on at the end of every rebuild, whether it was on
  before or not. That also holds when Hetzner refuses the rebuild. Once the server is ready in Vito the tool looks
  again, switches the protection back on if it is off, and says what it found.
- **Rebuilt servers are hardened** by the step that waits for Vito: ufw, fail2ban, SSH with keys only, no root login.
  Run it before you create a site there; the tool does not check that.
- **Demo data blocks every step and the sync**, and nothing else: testing a connection, the form for a new plan and
  `admin:*` still ask the provider.

## What it does not stop for

The gaps we know of. Look for them yourself before you run a plan:

- **On every server**, outside Docker, at most one database per site comes along; a second one is not noticed. From a
  Forge server `offline_volume` takes only the one that `DB_DATABASE` in the `.env` of a site names, not one named in
  `DB_URL` or in another file such as `wp-config.php`. What waits in the Redis of a server (queued jobs, sessions) and
  the SSH keys of other people stay behind. Only `--live` takes more along: the jobs and sessions of the Laravel sites
  named with it and, where Forge lists a database for one of them, the whole MySQL.
- **From a Forge server** only `offline_volume` brings over applications in Docker, inbound mail, wildcard domains,
  vhosts with rules of their own, PHP settings, jobs of the `forge` user and packages installed by hand. `in_place`
  and `rotate` leave them behind.
- **No strategy finds on a Forge server** Docker that the user `forge` may only use with `sudo` (it counts as not
  installed), jobs added by hand to the crontab of root or written as `@daily` or `@reboot`, firewall rules, scripts
  and programs in `/opt`, or in `/usr/local/bin` unless Postfix hands mail to them, and packages installed more than
  a year ago. A wildcard on an additional domain is taken for one of the main domain.
- **A SpinupWP server** is not searched for Docker or other software installed by hand, jobs of root, or files of a
  site beside its directory `files`. Of Nginx rules of your own only a few kinds come along, and the cron entries of
  a site user do not last: see [What is carried over](setup.md#from-spinupwp).
- **A move from one Vito server to another**, which `in_place` and `rotate` make for many sites, leaves the
  certificate, page cache, hardening rules, password protection, PHP settings, redirects of additional domains and,
  for a site from SpinupWP, the crontab of its user behind. A move from Forge to Vito with these strategies brings no
  certificate either. HTTPS then fails from the switch of DNS on until Vito has got one, which it does only when you
  choose it there, see [What is carried over](setup.md#from-spinupwp).
- **Listed as carried over, but changed:** where the tool writes a new vhost instead of taking the old one over,
  additional domains that a site answered under itself redirect to its main domain, unless a wildcard set in Forge
  covers them, and a WordPress multisite in subdirectories loses its rewrite rules.

## What is on your machine afterwards

- `database/database.sqlite`: in plain text the inventory and the conversations on the **Assistant** page, with the
  commands and what they printed; encrypted with `APP_KEY` the API tokens and the database passwords a plan needs.
- `storage/app/private/config-backups/`: configuration of the old servers, including passwords in configuration
  files and the certificates of the sites **with their private keys**.
- `storage/app/private/site-backups/`: with `offline` all files and database dumps of the sites, with
  `offline_volume` only their recorded settings (`setup.json`).

None of it is committed (see `.gitignore`), and the tool does not clear the two directories. A plan you discard or
replace takes the database passwords it holds with it, and a conversation is gone once you delete it on its page
(Claude Code keeps a copy of its own). Keep the machine's disk encrypted, and delete the backups yourself when a
migration is long through.

## What it cannot guard against

- A token with more rights than needed, on a machine other people use.
- A site that works differently on a newer PHP version. The tool installs one PHP version for every site.
- Changes made on a site after its last backup by something that ignores its maintenance mode, and all changes on
  sites the tool cannot take offline. It can do that for WordPress on SpinupWP, Laravel on Forge and applications
  in Docker; every other site goes on answering. With `in_place` and `rotate` it puts no site into maintenance mode:
  what changes on the old copy of a site after it was last copied, such as an order in a shop, is missing afterwards.
  That goes on after the switch of DNS, as long as visitors still have the old address.
- A snapshot is a fallback for the machine, not for its place in the panel: a server removed from SpinupWP is not
  managed by SpinupWP again when its snapshot is restored.
