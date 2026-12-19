# What is carried over

The sync records what every site and server is set up with on its old panel. Each kind of setup has one of two
states:

- **Carried over**: the migration recreates it.
- **Not carried over**: it stops the site or server until support was added or you took it on by hand.

## From SpinupWP

The table describes the move from SpinupWP to Vito. Where `in_place` or `rotate` then moves a site on to another Vito
server, its certificate, page cache, hardening rules, password protection, PHP settings and extensions, the redirects
of its additional domains and the cron entries of its user do not come along, and no step stops for it. Set them up by
hand in Vito (Settings, Domains and CronJobs of the site; the extensions on the PHP page of the server), the password
protection before DNS is switched, the cron entries after it. Page cache and hardening rules go into the VHost
Template in the Settings; a site with a template of its own ignores the PHP settings entered there, so write those
into the template too. What is changed on the server itself, in the vhost or the crontab, is lost when Vito writes
them anew: the vhost while it waits for DNS, when HTTPS is switched on and with most later changes to the domains or
settings of the site, the crontab with every cron job it creates.

On such a move, and on one from Forge to Vito with `in_place` or `rotate`, HTTPS fails from the switch of DNS on until
Vito has a certificate for the site. Before you switch, choose "Generate Let's Encrypt Certificate" in Vito for every
domain of the site on the new server (Domains of the site, **Edit**). Vito gets it once it sees that DNS leads to that
server, for which it looks every five minutes, and answers for additional domains only from then on. A day after your
choice it stops looking: from then on press **Validate** at the domain (Vito 4.3.0).

| Setup | What happens |
| --- | --- |
| Additional domains | Aliases of the Vito site, repointed in DNS; they redirect to the main domain, also where the site answered under them itself (a multisite with several domains, a second language) |
| PHP version | Every site runs on the one PHP version the tool installs. Test sites that come from an older version |
| PHP settings and extensions | Read from the running site and set again |
| HTTPS | With `offline` and `offline_volume` the old certificate is put back where it was saved, then replaced by a new one that renews by itself. With `in_place` and `rotate` a new one is issued through DNS before the switch: a site whose domain no connected DNS provider serves is not set up |
| Database | WordPress: new database, credentials written to `wp-config.php`. Applications: with `offline` and `offline_volume` found in their configuration and created again with the same name, user and password; with `in_place` and `rotate` the move stops until you take the database on by hand |
| Cron | WordPress cron and the cron entries of the site user, with paths adjusted, started only at the end. The entries of the site user do not last: Vito does not know them and writes the crontab anew with every cron job it creates, in the same step already where the WordPress cron was on in SpinupWP. Create them as cron jobs in Vito; they are in `/root/<user>.crontab` on the Vito server the site first came to |
| Nginx page cache | Same duration, same path, cookie and query parameter rules. WordPress purges it through the SpinupWP plugin as before |
| Nginx hardening rules | XML-RPC and PHP in the uploads directory blocked where they were. The rewrite rules of a multisite in subdirectories are listed with them, but do not come along |
| Nginx rules of your own | At most `index`, `try_files`, `error_page` and some locations closed with `deny all` come along, read from the configuration backup of the old server. With `in_place` and `rotate` the plan lists that backup only after the sites, as the first step of recycling the server. Take it earlier: after the last site that is parked there has arrived, and before the first one goes from there to Vito. Otherwise these are missing too, without a word. Everything else is left behind without a stop: redirects, a password for one directory, rules for certain addresses, what included files hold |
| Password protection | With the password file from the configuration backup. Without it the site is not set up |
| Git deployment | The site is created in Vito from the repository, with the deploy script. Push-to-deploy is switched on again through the plugin Backup Policies; where that does not work the tool leaves a reminder |
| Scheduled backups | Every site is backed up every night (files and databases in one archive) with the last step of the plan; the old schedule and bucket are not taken over |
| Redirects of additional domains elsewhere, disabled sites | Not carried over |

## From Forge

The table describes the volume strategy (`offline_volume`). Of its rows, `in_place` and `rotate` carry over only the
domains, the scheduled jobs, the repository with its deploy script and the background processes of a site. The rest
of what it names as carried over stays on the old server, which is wiped afterwards, and no step stops for it. The
certificate does not come along either: see [above](#from-spinupwp) for what to do before DNS is switched.

| Setup | What happens |
| --- | --- |
| Domains | Read from the domains of the site. The `www.` name of a main domain is added when it points at the same server, but not for one with more than one dot, such as `example.co.uk`. With the volume strategy additional domains redirect to the main domain, unless a wildcard covers them or they answered with an old vhost that is taken over (see below). The added `www.` name redirects there with such a vhost too, whichever way Forge redirected, unless a wildcard or a server block of its own in that vhost covers it. With `in_place` and `rotate` they all answer with the site itself |
| Scheduled jobs of a site | Cron jobs in Vito, started at the end |
| Git deployment | The site is created in Vito from the repository. The deploy script is rewritten: other paths, the installed PHP version, no Forge variables, no lines that need sudo |
| Zero-downtime deployments | With the volume strategy every deployment builds a new release and goes live by switching a link. With `in_place` and `rotate` the site is created as one that is updated in place, but the copied files lie in Forge's release directories: put them in place by hand. Vito's modern deployment is free of downtime too, but it is a beta for Laravel sites that Vito does not recommend for live ones. To use it, switch it on after the site's last move, fill in the build and pre-flight scripts, which start empty, and add `/current` to the site's path in its cron jobs and workers. Name every directory the site writes to as a shared resource (`.env` and `storage` are preset) and have Git ignore what it writes there: anything else can be gone after the next deployment |
| Background processes in the directory of a site | Workers of the site in Vito, created at the end; with a stand-in (`--live`) before DNS is switched |
| Background processes and scheduled jobs set up in Forge that belong to no site on the server | Not carried over: they run scripts or software installed on the old machine by hand, or belong to a site that lives on another server |
| Applications in Docker (Compose projects in the directory of a site) | Carried over with the volume strategy: Docker is installed on the rebuilt server, every named volume is copied from the disk as it is, every image a container was made from travels as a file, and the project is started in the directory of the site on Vito. See "Docker" below |
| A vhost that passes requests on (`proxy_pass`) | The body of the server block Forge wrote is taken over as it is; domains of the site that answered with it keep doing so |
| Jobs in the crontab of the `forge` user | Cron jobs in Vito: as root for a job that runs something in the directory of a site (with the directory named where it is now), as `vito` for the others. The configuration of rclone moves to `/home/vito/.config/rclone` |
| Cache and rate-limit zones in the main `nginx.conf` (`proxy_cache_path`, `fastcgi_cache_path`, `limit_req_zone`, `limit_conn_zone`) | Defined again in `conf.d/zones-from-old-server.conf`; what a cache holds is copied with the volume |
| Packages somebody installed with apt (read from apt's history, with the user who asked; it goes back about a year, and older ones are not noticed) | Installed again, without their data and settings. What a panel or the migration installs itself is left out. One that cannot be installed is named |
| A PHP vhost with rules of its own (caches, own locations, rewrites, limits, addresses passed on to another service) | The body of the server block is taken over; PHP is pointed at the pool of the site on Vito, and paths name where the site is now. A cache zone Forge kept in `forge-conf/<id>/before/` whose cache lies in the directory of the site is defined again in `conf.d/zones-<domain>.conf`, the cache itself travels with the site. A location that is no longer needed is left out when a person says so before the settings of the site are recorded: `migrator:setup --site=<domain> --omit=<text the location holds>` |
| memcached, snaps, packages of npm installed for everybody, AppArmor profiles that belong to no package | Put in place again; memcached listens on this server only |
| Fonts in `/usr/local/share/fonts` | Copied with the volume and made known to fontconfig; a server is not wiped before they are on the volume. The licence of `ttf-mscorefonts-installer` is confirmed again, so its fonts are fetched |
| Browsers Puppeteer downloaded into the home directory of `forge` | Moved to `/opt/puppeteer`, where every site user can run them; the `.env` of a site with zero-downtime deployments and an AppArmor profile that named the old place name the new one |
| Files the application makes for its owner only and the web server serves (on Forge the web server ran as the owner) | For a site that is not WordPress, directories the web root links to in the storage of the application are watched by a small service (`vito-web-readable-<domain>`): what appears there is opened for the group of the site user at once. `configure_site` names what the web server still cannot read; `migrator:readable` checks every site at any time. The lasting fix is in the application: let it make such files readable, in Laravel with `'visibility' => 'public'` and `'directory_visibility' => 'public'` on the disk |
| Postfix that accepts mail for domains | Installed again with the configuration, lookup tables and delivery programs of the old server; waiting mail is queued again; port 25 is opened as a firewall rule in Vito |
| Wildcard of the main domain of a site (`*.example.com`) | Carried over with the volume strategy: over HTTPS the vhost answers for every name below the domain, with the certificate the site had; over HTTP it sends them all to the main domain, unless the old vhost is taken over. Where the site had no certificate that is valid for all its names, `configure_site` stops until a new one was issued through DNS. Neither renews by itself, see [Strategies](strategies.md#what-else-comes-along-from-a-forge-server). A wildcard on an additional domain is taken for one of the main domain; set that one up by hand |
| Redirect rules, security rules, PostgreSQL outside Docker, Node applications, maintenance mode | Not carried over |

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
| Record the settings of the running site | Every image of the site is written to a file on the old server (`docker save`), while the site runs. Needs free disk space of about 70 % of the image size and 2 GB more |
| Take the sites offline | Checks that the containers still run from the images that were saved. Stops the containers that serve the application, leaves databases and caches running, and sets every container to `restart=no`, so nothing starts again on the old server |
| Dump the databases | PostgreSQL, MySQL and MariaDB in containers are dumped as a second copy; then every container stops |
| Copy to the volume | The rescue system copies `/var/lib/docker/volumes/<name>/_data` of every volume, the saved images and the dumps, and compares file counts |
| Attach the volume to the rebuilt server | Installs Docker, creates the volumes with their Compose labels and fills them, loads the images. A volume is filled once only |
| Restore the site | Starts the project with `docker compose up -d` in its new directory and waits until every container is up and healthy. Mounted directories keep the owners they had inside the containers; scripts and Compose files that named the old directory by its full path name the new one |

From version 0.5.0 on, the plugin Backup Policies takes the volumes of a site's containers into the nightly backup,
with dumps in place of the data of running PostgreSQL, MySQL and MariaDB databases. Older versions save the directory
of the site, not Docker's volumes. So that their backups hold the databases too, a program on the server
(`/usr/local/bin/vito-docker-dumps`, a cron job of root in Vito at 00:30) dumps every PostgreSQL, MySQL and MariaDB
that runs in a container into `.dumps` in the directory of its Compose project. Data that an application keeps in a
volume as plain files is not in the backups of those versions.

Docker is operated by root (or the `vito` user with sudo) on the rebuilt server. The user of a site owns the
files of its project and cannot talk to Docker. Scripts that lay in the home directory of the `forge` user beside
the sites are copied to `/home/vito/from-old-server`, with the paths of the sites adjusted.

## Adding support

`App\Services\SetupAudit` decides the state of every item and holds the text shown for it. The step that should
carry the setup over is in `App\Services\StepRunner`; for sites from SpinupWP most of it is in
`App\Services\VitoSiteSetup`. Add a test next to the existing ones in `tests/Feature`.
