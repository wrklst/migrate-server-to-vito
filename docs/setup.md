# What is carried over

The sync records what every site and server is set up with on its old panel. Each kind of setup has one of three
states:

- **Carried over**: the migration recreates it.
- **A step of the plan**: it cannot be done through an API, so the plan contains a step for a person.
- **Not carried over**: it stops the site or server until support was added or you took it on by hand.

## From SpinupWP

| Setup | What happens |
| --- | --- |
| Additional domains | Aliases of the Vito site, repointed in DNS; they redirect to the main domain |
| PHP version | Every site runs on the one PHP version the tool installs. Test sites that come from an older version |
| PHP settings and extensions | Read from the running site and set again |
| HTTPS | The old certificate is put back where it was saved, then replaced by a new one that renews by itself |
| Database | WordPress: new database, credentials written to `wp-config.php`. Applications: found in their configuration and created again with the same name, user and password |
| Cron | WordPress cron and the cron entries of the site user, with paths adjusted, started only at the end |
| Nginx page cache | Same duration, same path, cookie and query parameter rules. WordPress purges it through the SpinupWP plugin as before |
| Nginx hardening rules | XML-RPC and PHP in the uploads directory blocked where they were |
| Password protection | With the password file from the configuration backup. Without it the site is not set up |
| Git deployment | The site is created in Vito from the repository, with the deploy script. Push-to-deploy has to be switched on in Vito |
| Scheduled backups | Every site is backed up every night (files and databases in one archive) with the last step of the plan; the old schedule and bucket are not taken over |
| Redirects of additional domains elsewhere, disabled sites | Not carried over |

## From Forge

| Setup | What happens |
| --- | --- |
| Domains | Read from the domains of the site. The `www.` name of a main domain is added when it points at the same server |
| Scheduled jobs of a site | Cron jobs in Vito, started at the end |
| Git deployment | The site is created in Vito from the repository. The deploy script is rewritten: other paths, the installed PHP version, no Forge variables, no lines that need sudo |
| Zero-downtime deployments | The site becomes one that is updated in place. Switch on modern deployment in Vito if deployments have to stay free of downtime |
| Background processes in the directory of a site | Workers of the site in Vito, created at the end |
| Background processes and scheduled jobs that belong to no site on the server | Not carried over: they run scripts or software installed on the old machine by hand, or belong to a site that lives on another server |
| Applications in Docker (Compose projects in the directory of a site) | Carried over with the volume strategy: Docker is installed on the rebuilt server, every named volume is copied from the disk as it is, every image a container was made from travels as a file, and the project is started in the directory of the site on Vito. See "Docker" below |
| A vhost that passes requests on (`proxy_pass`) | The body of the server block Forge wrote is taken over as it is; domains of the site that answered with it keep doing so |
| Jobs in the crontab of the `forge` user | Cron jobs in Vito: as root for a job that runs something in the directory of a site (with the directory named where it is now), as `vito` for the others. The configuration of rclone moves to `/home/vito/.config/rclone` |
| Cache and rate-limit zones in the main `nginx.conf` (`proxy_cache_path`, `fastcgi_cache_path`, `limit_req_zone`, `limit_conn_zone`) | Defined again in `conf.d/zones-from-old-server.conf`; what a cache holds is copied with the volume |
| Packages somebody installed with apt (read from apt's history, with the user who asked) | Installed again, except what a panel or the migration installs itself. One that cannot be installed is named |
| A PHP vhost with rules of its own (caches, own locations, rewrites, limits, addresses passed on to another service) | The body of the server block is taken over; PHP is pointed at the pool of the site on Vito, and paths name where the site is now. A cache zone Forge kept in `forge-conf/<id>/before/` whose cache lies in the directory of the site is defined again in `conf.d/zones-<domain>.conf`, the cache itself travels with the site. A location that is no longer needed is left out when a person says so: `migrator:setup --site=<domain> --omit=<text the location holds>` |
| memcached, snaps, packages of npm installed for everybody, AppArmor profiles that belong to no package | Put in place again; memcached listens on this server only |
| Fonts in `/usr/local/share/fonts` | Copied with the volume and made known to fontconfig; a server is not wiped before they are on the volume. The licence of `ttf-mscorefonts-installer` is confirmed again, so its fonts are fetched |
| Browsers Puppeteer downloaded into the home directory of `forge` | Moved to `/opt/puppeteer`, where every site user can run them; an `.env` and an AppArmor profile that named the old place name the new one |
| Files the application makes for its owner only and the web server serves (on Forge the web server ran as the owner) | For a site that is not WordPress, directories the web root links to in the storage of the application are watched by a small service (`vito-web-readable-<domain>`): what appears there is opened for the group of the site user at once. `configure_site` names what the web server still cannot read; `migrator:readable` checks every site at any time. The lasting fix is in the application: let it make such files readable, in Laravel with `'visibility' => 'public'` and `'directory_visibility' => 'public'` on the disk |
| Postfix that accepts mail for domains | Installed again with the configuration, lookup tables and delivery programs of the old server; waiting mail is queued again; port 25 is opened as a firewall rule in Vito |
| Wildcard domains, redirect rules, security rules, PostgreSQL, Node applications, maintenance mode | Not carried over |

### Docker

Forge does not know what runs in Docker, so every Forge server is asked over SSH when the inventory is read
(`App\Services\ServerProbe`). A server that never answered is not wiped. What stops a server:

- a container that was started without Docker Compose,
- a Compose project or a mounted directory outside the directory of every site,
- a port that is published to every network (Docker opens it past the firewall),
- a volume that is not a plain local volume.

What happens, step by step:

| Step | For Docker |
| --- | --- |
| Record the settings of the running site | Every image of the site is written to a file on the old server (`docker save`), while the site runs. Needs free disk space of about 70 % of the image size |
| Take the sites offline | Checks that the containers still run from the images that were saved. Stops the containers that serve the application, leaves databases and caches running, and sets every container to `restart=no`, so nothing starts again on the old server |
| Dump the databases | PostgreSQL, MySQL and MariaDB in containers are dumped as a second copy; then every container stops |
| Copy to the volume | The rescue system copies `/var/lib/docker/volumes/<name>/_data` of every volume, the saved images and the dumps, and compares file counts |
| Attach the volume to the rebuilt server | Installs Docker, creates the volumes with their Compose labels and fills them, loads the images. A volume is filled once only |
| Restore the site | Starts the project with `docker compose up -d` in its new directory and waits until every container is up and healthy. Mounted directories keep the owners they had inside the containers; scripts and Compose files that named the old directory by its full path name the new one |

The nightly backup of a site saves the directory of the site, not Docker's volumes. So a program on the server
(`/usr/local/bin/vito-docker-dumps`, a cron job of root in Vito at 00:30) dumps every PostgreSQL, MySQL and MariaDB
that runs in a container into `.dumps` in the directory of its Compose project, where the backup picks it up. Data
that an application keeps in a volume as plain files is not in the backup of the site.

Docker is operated by root (or the `vito` user with sudo) on the rebuilt server. The user of a site owns the
files of its project and cannot talk to Docker. Scripts that lay in the home directory of the `forge` user beside
the sites are copied to `/home/vito/from-old-server`, with the paths of the sites adjusted.

## Adding support

`App\Services\SetupAudit` decides the state of every item and holds the text shown for it. The step that should
carry the setup over is in `App\Services\StepRunner`; for sites from SpinupWP most of it is in
`App\Services\VitoSiteSetup`. Add a test next to the existing ones in `tests/Feature`.
