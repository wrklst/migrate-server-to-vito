# Connections

All connections are entered on the **Settings** page or with `php artisan migrator:connect`. Tokens are stored
encrypted in the local database and are never shown again after saving.

| Provider | What it is used for | What to enter |
| --- | --- | --- |
| SpinupWP | Inventory and setup of servers and sites; creating sites on a SpinupWP server while sites are staged there; removing an emptied server from the panel | API token with access to the servers; the sudo user your SSH key is authorised for |
| Laravel Forge | Inventory and setup of servers and sites of every organisation the token can see; archiving an emptied server | API token; the SSH user (normally `forge`) |
| Hetzner Cloud | Snapshot, rebuild, rescue system and protection of the machines; creating and deleting volumes; creating stand-in servers | One read & write token per Hetzner project that holds servers; the image to rebuild with |
| bunny.net DNS | Reading zones; repointing A/AAAA records; DNS challenges for certificates | One API key per account |
| Cloudflare DNS | The same for zones at Cloudflare | One token per account with Zone: Read and DNS: Edit |
| Vito | Adding rebuilt servers, creating sites, databases, cron jobs, workers | URL of the instance, a read & write API key, the SSH user on Vito servers (normally `vito`), Vito's public SSH key |

Notes:

- **Archived Forge servers are ignored.** Forge keeps listing servers it has archived. They are not read, and a
  server that is archived later disappears from the inventory with the next sync, together with its sites.
- **Forge never deletes.** Deleting a server in Forge destroys the machine at the provider, so the tool only
  archives servers there.
- **Hetzner tokens cover one project.** Servers are matched by IP address. A server that is in no connected project
  cannot be snapshotted or rebuilt from here. The inventory tells two cases apart: "Hetzner project not connected"
  (the address belongs to Hetzner, so a token is missing) and "Not at Hetzner".
- **DNS providers are optional**, and both can be connected at once. Without the provider of a zone the tool cannot
  repoint its records or check that nothing points at a server any more, and with `in_place` and `rotate` it cannot
  set up a site from SpinupWP on Vito: its certificate is issued through DNS before the switch. The
  [offline strategy](strategies.md) was made for sites whose DNS you cannot change.
- **SSH** is not configured here. The machine that runs the tool needs a key in `~/.ssh`, named `id_ed25519` or
  `id_rsa`, that is authorised on your servers: on SpinupWP for the user of each site and for the sudo user, on Forge
  for `forge`. The tool never logs in to SpinupWP or Forge servers as root, except with `offline_volume`: it boots
  them into the Hetzner rescue system, where it is root with access to the whole disk.
