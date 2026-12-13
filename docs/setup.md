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
| Wildcard domains, redirect rules, security rules, PostgreSQL, Node applications, maintenance mode | Not carried over |

## Adding support

`App\Services\SetupAudit` decides the state of every item and holds the text shown for it. The step that should
carry the setup over is in `App\Services\StepRunner`; for sites from SpinupWP most of it is in
`App\Services\VitoSiteSetup`. Add a test next to the existing ones in `tests/Feature`.
