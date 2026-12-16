# Strategies

A plan recycles servers one after another. The strategies differ in where the sites are while their server is
rebuilt, and in where they end up.

## Restore in place (`in_place`)

Every group of sites ends up on the machine it lives on today. While a machine is rebuilt its sites are parked on a
neighbouring server, so most sites move twice and DNS is switched twice.

Needs at least two servers, or one server and a server that is already on Vito to park sites on.

## Rotate (`rotate`)

Each emptied machine takes over the sites of the next server. Most sites move only once, but every group ends up on
a different machine than today.

## Rebuild in place from a local backup (`offline`)

Every site is saved to the machine that runs the tool, its server is rebuilt and added to Vito, and the sites are
restored on it. **DNS is never touched**: the same machine answers on the same IP address again. This is the way for
sites whose DNS you have no access to. The price is that the sites of a server are offline from the moment they are
saved for the last time until they are restored.

One server is enough. For servers managed by SpinupWP.

Per server:

1. **For every site, while everything runs**: *Record the settings of the running site* (PHP settings in effect,
   extensions, cron entries, everything SpinupWP reports, for applications their database) and *Save files and
   database to this machine* as a rehearsal. The rehearsal changes nothing on the server and tells how long the
   last backup will take at least.
2. **For the server**: *Back up the server configuration* (by hand, with sudo; it also saves the certificates and
   password files of the sites), *Take the sites offline* (typed confirmation), *Save every site for the last time*,
   Hetzner snapshot, removal from the panel, rebuild, preparation, adding to Vito, waiting for the installation.
3. **For every site**: create it in Vito, *Restore files and database from this machine*, set up page cache, Nginx
   rules, PHP settings and certificate, look at it, finish (cron entries, workers).

What it guarantees:

- Nothing goes offline before every site of the server had its settings recorded and its backup rehearsed, and
  before everything the migration does not carry over was decided.
- A server is only removed from its panel and rebuilt when every site has a complete backup that was taken after
  the sites went offline, checked against what the server reported: number of files, number of database tables, an
  intact archive and a dump that ran to its end.
- A site answers over HTTPS as soon as it is restored: the certificate it had is put back from the configuration
  backup and then replaced by a new one that renews by itself.

Where the backups are: `storage/app/private/site-backups/<server>-<ip>/<domain>/` with `files.tar.gz`, `db.sql.gz`,
`manifest.json` and `setup.json`. Files stay a tar archive and are never unpacked locally: a Mac's file system does
not tell upper from lower case, and it knows nothing about the owners on the server.

## Rebuild in place, data parked on a Hetzner volume (`offline_volume`)

The same idea, but the copy the sites come back from never leaves the data centre. A volume is attached to the
server, the Hetzner rescue system copies the sites and the configuration onto it, the server is rebuilt, and the
sites are restored from the volume on the server itself. While the sites are offline nothing travels through your
own connection, so the downtime is mostly the rebuild and the installation by Vito, whatever the size of the sites.

It also needs **no sudo on the old server**: the rescue system is root on the server's disk, and it builds the
configuration archive (with certificates and password files) that the other strategy needs a person with sudo for.

Per server:

1. **For every site, while everything runs**: record the settings. No backup travels to this machine. Instead the
   site is measured on the server (number and size of its files) and its database is read once, so that a site
   whose database cannot be dumped is found before anything goes offline.
2. **For the server**: create the volume and attach it (the server keeps running), take the sites offline (typed
   confirmation), let every site dump its database next to its files, boot the rescue system and copy everything to
   the volume, snapshot, removal from the panel, rebuild, preparation, adding to Vito, attach the volume again.
3. **For every site**: create it in Vito, restore it from the volume, set it up, look at it, finish.
4. **At the end**: delete the volume (typed confirmation), only possible once every site was restored and looked at.

How the copy is kept private: the volume is only ever attached to this one server; what is on it belongs to root
with no access for anybody else; the rescue system accepts the SSH key of the machine that runs the tool; the dumps
are readable by their site user only; the volume is protected against deletion at Hetzner until the last step. It
is not encrypted, like the disk of the server it sits next to.

A server is only wiped when the copy on the volume was checked against the server's disk (number of files of every
site, size of every dump) and the configuration archive arrived on this machine. The copies of the sites are the
volume and the Hetzner snapshot of the old server; both are at Hetzner, and nothing of the sites is on this machine.

The volume is billed by Hetzner from the step that creates it to the step that deletes it.

## A stand-in for sites that must not go offline (`offline_volume` with `--live`)

A rebuild in place takes every site of the server offline for the time of the copy and the rebuild. A site that
cannot afford that gets a stand-in: another server answers for it in the meantime.

```
php artisan migrator:standin <name> --for=<server> --type=<hetzner type>
php artisan migrator:plan:create <server> --project=<project> --strategy=offline_volume --parking=<name> --live=<domain>
```

`migrator:standin` creates a server at Hetzner next to the old one: same project, same location, same private
networks. It is billed by the hour until you delete it. A server that is on Vito already can stand in as well.

For every site named with `--live`:

1. *Copy the running site and what it needs to the stand-in server*: files, the home directory of the old user,
   fonts, the browsers of Puppeteer, the configuration of the web server and the certificate travel from server to
   server while the site runs. The old server is only read. The stand-in gets the packages and software the old
   server had.
2. The site is created, restored and set up on the stand-in by the same steps that restore it on its own server
   later. Its background processes start, what it schedules does not yet.
3. *Verify the site on the target*: by hand, against the address of the stand-in. DNS is not touched before this
   step is ticked off.
4. *Point DNS at the target*. Files the site wrote on the old server in its last minutes are handed over. Where the
   site is a Laravel application that keeps sessions in the Redis of its server, they go ahead right before the
   switch and those that began in the minutes after it follow, so nobody is signed out. A site that answers for
   every name below its domain takes every address record of the zone along that led to its server and belongs to
   no other site.
5. *Stop the site on the server it left and hand over its waiting jobs and sessions*. For whoever still has the
   old address the site kept running there, with its scheduler and workers beside those of the new server. This
   step puts it into maintenance mode there (`artisan down`: the scheduler starts nothing, workers take no new
   job), closes the connections that are still open to the web server and the socket server, waits until no job
   is being worked on (it answers "waiting"; run it again), and then copies what the application keeps in Redis:
   waiting and delayed jobs, what Horizon knows about them, sessions. The queues are put aside on the old server
   under another name, so nothing is done twice. `artisan up` there undoes the stop. A site that is no Laravel
   application has nothing to stop.
6. The server is rebuilt like any other; the step that takes it offline refuses to run before the stand-in answers.
7. On the rebuilt server the site is restored from the volume as it was, *brought up to date from the stand-in*
   (its directory is mirrored), looked at again, DNS comes back, and the stand-in is stopped and emptied the same way.

Afterwards delete the stand-in at Hetzner and in Vito; the plan does not do that.

What it needs: the site keeps its data elsewhere. A site with a database or Docker volumes on the server itself
would write into a copy on the stand-in, so the copy step refuses it. The cache in a local Redis starts empty on
the stand-in: a cache that was copied would be stale. Sessions in memcached are not handed over. An application
whose maintenance mode is kept in a cache both servers share cannot be stopped on one of them and stops the step.
The machine that runs the migrator needs its SSH key in an agent, which it lends to the servers for the copy.

How Redis travels: it is never opened to another server. A small program reads the keys on the server the site
leaves and writes them out as Redis commands, which go through SSH into `redis-cli --pipe` on the other server.
That works between versions of Redis that cannot read each other's dumps. Which keys belong to which application
is told from their configuration: an application with a prefix of its own owns the keys that carry it, one without
owns whatever no other application of the server marked as its own.

### What else comes along from a Forge server

- **A vhost file with whole server blocks** written by hand: the block that answers for the site becomes its
  vhost; the others (a redirect of one name, a socket server such as Reverb) are written beside it.
- **Every name below a domain** (`*.example.com`): the vhost answers for all of them with the certificate the site
  had. Let's Encrypt issues such certificates through DNS only, so the web server cannot renew it;
  `php artisan migrator:certificate <domain>` issues a new one through the connected DNS provider. A CNAME at
  `_acme-challenge` that hands the challenge to Forge stops that until `--drop-delegation` deletes it.
  With DNS at bunny.net the server can renew it by itself: `--auto` puts a program there and prints a command that
  asks for a key on the server. Create a scoped API key for it (bunny.net, Account > Scoped API keys) with
  `DnsZone.Update` on that one zone and the IPv4 address of the server as the only allowed address. Such a key always
  expires; bunny.net mails before that, and the same command takes the new one. Issuing the certificate by hand
  afterwards (without `--auto`) undoes the setup: run the printed command again then.
- **A vhost that answers from the directory of another site** of the server (a second domain in front of the same
  application): its paths name where that site is now, and its PHP goes to the pool of that site. That site has to
  be set up on the target first.
- **A PHP-FPM pool beside the one of the panel**: set up again at the same socket, running as the user that owns
  the code it serves. Only root reads its file on a Forge server; recording the settings of the site stops with
  the one command that makes it readable.
- **Files beside the configuration of the web server** (lists of addresses, maps, `conf.d`), and a server that
  turns away requests for names no site answers for (over HTTPS; over HTTP Vito's own default server answers).
- **The size of the PHP pool** (`pm.max_children`, spare servers, `request_terminate_timeout`) as the pool the
  site ran in had it, and **Redis that writes every change to disk** (`appendonly`).
- **A hidden directory in the home directory** that a scheduled job of the old user runs scripts in (a backup):
  it goes to `~/from-old-server` with the rest, and its scripts name the new place.

## Sites that are deployed from a repository

A site SpinupWP deployed from Git comes to Vito with releases, so that a push never serves a half-updated
application. Vito creates the site from the repository; inside its directory the tool keeps

- `.deploy/releases/<time>`: one directory per deployment,
- `.deploy/shared`: what belongs to the installation and not to the repository,
- `.deploy/current`: a link to the live release, which the web server answers from.

Which paths are shared is read from the running site while its settings are recorded: everything Git does not track
there, apart from `vendor` and `node_modules`. A file next to tracked code (a configuration file) is shared as a
file; a file in a directory the repository only holds open (caches, logs, uploads) makes the whole directory shared.
The step prints the list. Sites from the same repository may differ in these files; each keeps its own.

The files the site had become the first release, so it comes back exactly as it ran. The deployment script in Vito
fetches the branch, unpacks it into a new release, links the shared paths, runs the commands the site had in
SpinupWP (`composer install`, `npm install` …) and only then switches the link; the last five releases stay. A
deployment that fails leaves the live release untouched. Node.js is installed for the site when its commands use it.

Two things stay with a person: auto deployment (push to deploy) is switched on per site in Vito, which has no API for
it, and packages that do not allow the PHP version of the new server have to be updated in the repository. The step
that records the settings names such packages.

## How long the local backup takes

How long sites are offline with `offline` depends mostly on their size and on your connection, because the last backup comes down
to your machine and goes up again. Small servers take about an hour; a server with 100 GB of sites takes many hours.
The rehearsal gives you the real numbers for the download before anything goes offline.
