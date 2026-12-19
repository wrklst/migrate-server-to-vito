# Strategies

A plan recycles servers one after another. The strategies differ in where the sites are while their server is
rebuilt, and in where they end up.

## Restore in place (`in_place`)

Every group of sites ends up on the machine it lives on today. While a machine is rebuilt its sites are parked on a
neighbouring server, so most sites move twice and DNS is switched twice.

Needs at least two servers, or one server and a server that is already on Vito to park sites on.

## Rotate (`rotate`)

Each emptied machine takes over the sites of the next server: they move only once, but end up on a different machine
than today. The sites of the first server move twice. Without a server on Vito to park on, those of the second do
too, and those of the first come back to their own machine. With two servers in all it is the same as `in_place`.

## Rebuild in place from a local backup (`offline`)

Every site is saved to the machine that runs the tool, its server is rebuilt and added to Vito, and the sites are
restored on it. **DNS is never touched**: the same machine answers on the same IP address again. This is the way for
sites whose DNS you have no access to. The price is that the sites of a server are offline from the moment they are
saved for the last time until they are restored. A site that is not WordPress goes on answering until the rebuild,
and what changes on it after its last backup does not come along.

One server is enough. For servers managed by SpinupWP. Where the inventory holds only this one server, the **Plan**
page offers no form; create the plan with
`php artisan migrator:plan:create <server> --project=<project> --strategy=offline` (or `offline_volume`).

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

- Nothing goes offline before every site the plan has on that server had its settings recorded and its backup
  rehearsed, and before everything the tool found there and does not carry over was decided.
  [Safety](safety.md#what-it-does-not-stop-for) names what it does not find. The plan knows the sites of the last sync
  before it was made: one that came to the server since is not in it, and no step brings it back.
- A server is only removed from its panel and rebuilt when every site the plan has on it has a complete backup that
  was taken after the sites went offline, checked against what the server reported: number of files, number of
  database tables, an intact archive and a dump that ran to its end.
- A site answers over HTTPS as soon as it is restored: the certificate it had is put back from the configuration
  backup and then replaced by a new one that renews by itself.

Where the backups are: `storage/app/private/site-backups/<server>-<ip>/<domain>/` with `files.tar.gz`, `db.sql.gz`,
`manifest.json` and `setup.json`. Files stay a tar archive and are never unpacked locally: a Mac's file system does
not tell upper from lower case, and it knows nothing about the owners on the server.

## Rebuild in place, data parked on a Hetzner volume (`offline_volume`)

The same idea, but the copy the sites come back from never leaves the data centre. A volume is attached to the
server, the Hetzner rescue system copies the sites and the configuration onto it, the server is rebuilt, and the
sites are restored from the volume on the server itself. While the sites are offline only the configuration
archive travels through your own connection, so the downtime is mostly the copy to the volume and back, the
snapshot, the rebuild and the installation by Vito.

One server is enough. For servers at Hetzner managed by SpinupWP or Forge, but not for every Forge server: see
[Limitations](limitations.md).

It also needs **no sudo on the old server**: the rescue system is root on the server's disk, and it builds the
configuration archive (with certificates and password files) that the other strategy needs a person with sudo for.
On a Forge server two things still need a command with sudo, which the step then shows: a PHP-FPM pool beside the
one of the panel, and with `--live` a MySQL whose binary log is off (the command restarts MySQL).

Per server:

1. **For every site, while everything runs**: record the settings. No backup travels to this machine. Instead the
   site is measured on the server (number and size of its files) and the tables of its database are listed, so
   that a site whose database cannot be read is found before anything goes offline.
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
volume and the Hetzner snapshot of the old server; both are at Hetzner. On this machine are the recorded settings and
that archive, with the configuration files of the sites (passwords included) and their certificates with private keys.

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
   server while the site runs. The old server is only read, apart from an archive of the vhosts, the certificate with
   its key and the `.env`, which is fetched to this machine and then removed from the server. The stand-in gets the
   packages and software the old server had.
2. The site is created, restored and set up on the stand-in by the same steps that restore it on its own server
   later. Its background processes start, what it schedules does not yet.
3. *Verify the site on the target*: by hand, against the address of the stand-in. DNS is not touched before this
   step is ticked off.
4. *Point DNS at the target*. What the site wrote into `storage/app` on the old server since it was copied is handed
   over; what it wrote elsewhere in that time (uploads in another directory, an SQLite file) is not. Where the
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
   application is not stopped: its scheduled jobs and workers go on there until that server is rebuilt or deleted.
6. The server is rebuilt like any other; the step that takes it offline refuses to run before the stand-in answers.
7. On the rebuilt server the site is restored from the volume as it was, *brought up to date from the stand-in*
   (its directory is mirrored), looked at again, DNS comes back, and the site is stopped on the stand-in and its jobs
   and sessions are handed over the same way.

Afterwards delete the stand-in at Hetzner and in Vito; the plan does not do that. If it was on Vito before and is to
stay, delete what the plan left there, in this order:

1. the cron jobs of the copied sites, on the CronJobs page of the server in Vito;
2. on the server, if a site has them, `/etc/nginx/conf.d/zones-<domain>.conf` and the PHP pool it brought from the old
   server (in `/etc/php/<version>/fpm/pool.d`): they name its directory and its user, and once those are gone Nginx or
   PHP no longer start;
3. the copies of the sites, in Vito;
4. the databases and the MySQL accounts that came from the old server (not `root`, which Vito uses, nor those that
   start with `mysql.`). Where the databases had moved there, its MySQL refuses every change since they went back,
   deletions included: restart it right before you delete them;
5. `/mnt/vito-migrator` with the configuration and the keys of the old user.

What it needs: a site on a Forge server. If Forge lists a database for it, the plan first moves the whole MySQL of its
server to the stand-in, gives the new address to the sites of the last sync whose `.env` names the old one in a line
such as `DB_HOST` (writes fail for seconds), and brings it back after the rebuild. An application without such a line
(Laravel that relies on the default, or one that keeps its settings in another file, as WordPress does) is left out,
the step does not say so, and from then on it cannot write until the databases are back. Look for these before; for
Laravel it is enough to add `DB_HOST=127.0.0.1`. Do not start with a server that [Limitations](limitations.md) rules
out for this strategy, such as one with a site that Forge lists as WordPress: the plan stops before the rebuild, and
the databases stay on the stand-in. The move needs one private network for both servers, the same series of MySQL on
both, only InnoDB tables, and an empty MySQL on the stand-in. Name every site of that server that uses its MySQL with
`--live`: one without a stand-in is restored with the address of the stand-in in its `.env`, where nothing can be
written any more by then.

A site that runs in Docker or whose MySQL database is still on its server would write into a copy on the stand-in,
so the copy step refuses it. The cache in a local Redis starts empty on the stand-in, unless it shares a Redis
database with the sessions: a cache that was copied would be stale. Sessions in memcached are not handed over. An
application whose maintenance mode is kept in a cache both servers share cannot be stopped on one of them and stops
the step. The machine that runs the migrator needs its SSH key in an agent, which it lends to the servers for the
copy.

How Redis travels: it is never opened to another server. A small program reads the keys on the server the site
leaves and writes them out as Redis commands, which go through SSH into `redis-cli --pipe` on the other server.
That works between versions of Redis that cannot read each other's dumps. Which keys belong to which application
is told from their configuration: an application with a prefix of its own owns the keys that carry it, one without
owns whatever no other application of the server marked as its own.

### What else comes along from a Forge server

- **A vhost file with whole server blocks** written by hand: the block that answers for the site becomes its
  vhost; the others (a redirect of one name, a socket server such as Reverb) are written beside it.
- **Every name below a site's main domain** (`*.example.com`): the vhost answers for all of them with the certificate
  the site had. Let's Encrypt issues such certificates through DNS only, so the web server cannot renew it;
  `php artisan migrator:certificate <domain>` issues a new one through the connected DNS provider. A CNAME at
  `_acme-challenge` that hands the challenge to Forge stops that until `--drop-delegation` deletes it.
  With DNS at bunny.net the server can renew it by itself from then on: `--auto` hands the name of the challenge, and
  nothing else, to the server with one NS record. certbot answers there with a DNS server of its own, which runs, with
  port 53 open in ufw, only during a renewal. No key of the DNS provider is on the server and nothing expires. A cloud
  firewall in front of the server has to let port 53 through.
- **A vhost that answers from the directory of another site** of the server (a second domain in front of the same
  application): its paths name where that site is now, and its PHP goes to the pool of that site. That site has to
  be set up on the target first.
- **A PHP-FPM pool beside the one of the panel**: set up again at the same socket, running as the user that owns
  the code it serves. Only root reads its file on a Forge server; recording the settings of the site stops with
  the one command that makes it readable.
- **Files beside the configuration of the web server** (lists of addresses, maps, `conf.d`), and a server that
  turns away requests for names no site answers for (over HTTPS; over HTTP Vito's own default server answers).
- **The size of the PHP pool** (`pm.max_children`, spare servers, `request_terminate_timeout`) as the pool the
  site ran in had it, and the setting of a **Redis that writes every change to disk** (`appendonly`), not what it
  holds.
- **A hidden directory in the home directory** that a scheduled job of the old user runs scripts in (a backup):
  it goes to `~/from-old-server` with the rest, and its scripts name the new place.

## Sites that are deployed from a repository

With `offline` and `offline_volume` a site SpinupWP deployed from Git comes to Vito with releases, so that a push
never serves a half-updated application; with `in_place` and `rotate` it is updated in place. Vito creates the site
from the repository; for the releases the tool keeps inside its directory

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

Auto deployment (push to deploy) is switched on again where it was on, through the plugin Backup Policies (from 0.2.1
on), because Vito has no API for it; where that does not work, the step that creates the site says so.

Two things stay with a person. With `in_place` and `rotate` the copy step puts the files of the old server over the
clone Vito made, so its Git directory is gone or still names the old remote: put that right before the first
deployment. And packages that do not allow the PHP version of the new server have to be updated in the repository;
where a site comes with releases, the step that records the settings names them, otherwise no step does.

## How long the local backup takes

How long sites are offline with `offline` depends mostly on their size and on your connection, because the last backup comes down
to your machine and goes up again. Small servers take about an hour; a server with 100 GB of sites takes many hours.
The rehearsal gives you the real numbers for the download before anything goes offline.
