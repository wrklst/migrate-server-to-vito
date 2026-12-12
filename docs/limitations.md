# Limitations

The tool does what we needed so far. Known gaps:

- **Machines**: only Hetzner Cloud servers can be snapshotted and rebuilt. Servers at other providers can be read
  and their sites moved away, but not recycled.
- **The offline strategy** is for SpinupWP servers. It refuses Forge servers.
- **One copy per domain.** A site that is deployed on several servers at once (behind a load balancer, or an old
  and a new generation) is known on one of them only.
- **One PHP version** for every server that comes to Vito, set with the Vito connection (8.5 by default).
  Applications that need an older version have to be updated first. A newer one only works once Vito offers it and
  the package sources of the server's Ubuntu release carry it with the extensions Vito installs.
- **Vito has no API** for backups, the Security page, automatic updates and auto deployment. Backups are set up
  through the plugin [Backup Policies](https://github.com/wrklst/vito-backup-policies); for the others the tool
  leaves a reminder.
- **Source controls**: a site is created from its repository only when the Vito project has a source control whose
  name is the owner of the repository. Otherwise it is created without Git and the tool says so.
- **Public folder**: the vhost written for sites from SpinupWP serves the root of the site directory.
- **Forge**: wildcard domains, redirect and security rules, PostgreSQL, Node applications, and processes or jobs
  that belong to no site on the same server are not carried over.
- **Downtime of the offline strategy** grows with the size of the sites, because the last backup travels through
  your own connection in both directions.
- Parts of the tool were built from the documentation and source code of the providers and have tests, but have not
  yet been run against every provider in every situation. The tool tells you when it stops; read what it says.
