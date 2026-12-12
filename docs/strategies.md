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

## How long the local backup takes

How long sites are offline with `offline` depends mostly on their size and on your connection, because the last backup comes down
to your machine and goes up again. Small servers take about an hour; a server with 100 GB of sites takes many hours.
The rehearsal gives you the real numbers for the download before anything goes offline.
