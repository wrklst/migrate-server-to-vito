# Steps

A plan consists of these steps. "Automatic" steps call the provider APIs or log in to servers with your SSH key;
steps "by hand" show commands or instructions and are ticked off by you. Steps marked ⚠ need the name of the server
or site typed in.

## Moving a site between servers (`in_place`, `rotate`)

| Step | How | What it does |
| --- | --- | --- |
| Create site and database on the target | automatic | Creates the database and the site in Vito (or on SpinupWP while sites are staged there). A site that was deployed from a repository is created from that repository when the Vito project has a source control of the same owner. Refuses while the site has setup that is not carried over. |
| Move the site with "Move Site" in SpinupWP | by hand | Between two SpinupWP servers the panel moves the site itself. It has no API for that. |
| Verify the moved site on the target | automatic | Checks that SpinupWP deployed the site, that it answers there, and compares its settings with the original. |
| Copy files and database | by hand | Prints the commands that copy files and the database from server to server. |
| Set up page cache, Nginx rules, PHP settings and certificate | automatic | For sites that come from SpinupWP: writes the vhost with page cache, hardening rules, redirects and password protection, sets the PHP values the site ran with, gets a certificate. |
| Verify the site on the target | by hand | Shows how to look at the site on the new server before DNS points there. |
| Point DNS at the target | automatic | Changes only the A/AAAA records of the site's hostnames, at the provider that is authoritative for the zone. |
| Finish on the target | automatic | HTTPS renewal, cron entries and workers. They start only now, so nothing runs twice. |
| ⚠ Remove the old copy of the site | automatic | Only after the site is served elsewhere. |

## Recycling a server

| Step | How | What it does |
| --- | --- | --- |
| Back up the server configuration | by hand | Commands that collect Nginx, PHP, MySQL and Redis configuration, settings in effect, cron tables, each site's configuration files, certificate and password file, and download them. Ticked off only when the archive is on this machine and readable. |
| Verify nothing points at the server any more | automatic | No site and no DNS record may point at it. Not part of `offline` plans. |
| Take a Hetzner snapshot | automatic | Waits until the snapshot is finished. |
| ⚠ Detach the server from its old panel | automatic | Removes it from SpinupWP or archives it in Forge. The machine stays. |
| ⚠ Rebuild the server with a fresh Ubuntu image | automatic | Lifts rebuild protection, rebuilds, and switches delete and rebuild protection on again. |
| Prepare the rebuilt server for Vito | automatic | Keys, timezone, hostname. Boots the Hetzner rescue system once if the rebuilt server accepts no key. |
| Add the server to Vito | automatic | With the services the server ran before: web server, database, Redis, one PHP version, ufw, fail2ban. |
| Wait until Vito finished the installation | automatic | Then deploys your key for the Vito user and switches SSH to keys only, without root login. |

## Rebuilding in place (`offline`)

| Step | How | What it does |
| --- | --- | --- |
| Record the settings of the running site | automatic | Adds the SSH key of this machine to the user of the site in SpinupWP where it is missing (the key has to be one of the team's keys). Reads what cannot be looked up once the server is gone and keeps it in `setup.json`. For an application it finds the database in the configuration files and checks that it can log in. |
| Save files and database to this machine (rehearsal) | automatic | A complete backup while the site keeps running. |
| ⚠ Take the sites of the server offline | automatic | WordPress sites answer "briefly unavailable" from here on. Refuses until every site was recorded and rehearsed. |
| Save every site to this machine for the last time | automatic | One site per run; run it again until all are saved. |
| Restore files and database from this machine | automatic | Waits for Vito to finish creating the site, uploads the archives, puts them in place, checks the numbers. |
| Set up daily backups of every site in Vito | automatic | The last step of a plan: every site of the server is backed up every night by the plugin Backup Policies, files and databases in one archive that is packed from a copy of the files, kept as 7 daily, 4 weekly and 12 monthly unless the plugin is set otherwise. The first backups start at once, one site after the other. Vito's own backups are not used: they fail on sites that change while they are packed. |

## Parking the sites on a Hetzner volume (`offline_volume`)

| Step | How | What it does |
| --- | --- | --- |
| Create a Hetzner volume and attach it to the server | automatic | Sized from what was measured when the settings were recorded, in the location of the server, formatted, protected against deletion. Attached but not mounted; the server keeps running. |
| Dump the database of every site on the server | automatic | Every site writes its dump next to its files as its own user. Checked for all tables and a complete end. |
| Copy sites and configuration to the volume through the rescue system | automatic | Boots the rescue system with a clean shutdown, copies `/sites` and `/etc`, builds the configuration archive, checks the copy against the disk, fetches the archive, boots the server's own system again. Run it again while it answers "in progress". |
| Attach the volume to the rebuilt server | automatic | Mounted read-only, for root only. |
| ⚠ Delete the volume with the copy of the sites | automatic | Refuses until every site was restored and looked at. |

## When a step does not finish

- **"Stopped: …"** means the tool refuses because something would be lost. Do not tick the step off; decide about
  the cause.
- **"In progress"** means it waits for a provider. Run it again.
- **"Failed"** shows the reason the API or the server gave. A failed step can be run again after the cause is fixed.
