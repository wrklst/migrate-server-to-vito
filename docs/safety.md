# Safety

This tool can delete servers from their panels and rebuild machines. What guards against mistakes, and what does
not:

## Guards in the tool

- **Local only.** No login, no remote access: requests must come from the machine itself, for the host in `APP_URL`,
  without proxy headers.
- **Typed confirmation** for every step that destroys data or takes sites offline: the name of the server or site.
- **Order.** Steps of a block run in order; a later step refuses while an earlier one is open.
- **Nothing is lost silently.** Setup that is not carried over stops the site or server.
- **A server is only wiped when it is dispensable.** When sites are moved away: no site and no DNS record of an
  authoritative zone points at it, and its configuration backup is on this machine. When it is rebuilt in place:
  every site has a complete, checked backup taken after the sites went offline, and its settings were recorded.
- **Forge servers are archived, never deleted.** Deleting in Forge destroys the machine at the provider.
- **Hetzner protection** against deletion and rebuild is switched on at the end of every rebuild, whether it was on
  before or not. That also holds when Hetzner refuses the rebuild. Once the server is ready in Vito the tool looks
  again, switches the protection back on if it is off, and says what it found.
- **Rebuilt servers are hardened** before any site reaches them: ufw, fail2ban, SSH with keys only, no root login.
- **Demo data blocks all API calls.**

## What is on your machine afterwards

- `database/database.sqlite`: the inventory and the API tokens, encrypted with `APP_KEY`.
- `storage/app/private/config-backups/`: configuration of the old servers, including passwords in configuration
  files and the certificates of the sites **with their private keys**.
- `storage/app/private/site-backups/`: all files and database dumps of the sites that were rebuilt in place.

None of it is committed (see `.gitignore`), and none of it is deleted by the tool. Keep the machine's disk
encrypted, and delete the backups yourself when a migration is long through.

## What it cannot guard against

- A token with more rights than needed, on a machine other people use.
- A site that works differently on a newer PHP version. The tool installs one PHP version for every site.
- Changes made on a site after its last backup by something that ignores WordPress' maintenance mode, and all
  changes on sites that are not WordPress, which have no maintenance mode the tool could switch on.
- A snapshot is a fallback for the machine, not for its place in the panel: a server removed from SpinupWP is not
  managed by SpinupWP again when its snapshot is restored.
