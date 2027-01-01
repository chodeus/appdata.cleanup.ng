# Appdata Cleanup NG

Finds appdata folders left behind by removed Docker containers and lets you review
and delete them. A modernized revival of Andrew Zawadzki's (Squid) original
**CA Cleanup Appdata**, brought up to date for current Unraid.

![Appdata Cleanup NG](screenshot/mainpage-full.png)

> ⚠️ **Always review the folders offered before deleting — deletion is permanent.**
> The core — finding leftovers, safe deletes, and build/install — is
> verified on current Unraid. A few paths can only be proven on hardware the
> author doesn't have; see [Status](#status--whats-still-being-verified).

## Install

Unraid → **Plugins → Install Plugin**, and paste:

```
https://raw.githubusercontent.com/chodeus/appdata.cleanup.ng/main/plugins/appdata.cleanup.ng.plg
```

Then open **Settings → Cleanup Appdata**.

For the beta, which gets fixes and features first, paste `https://raw.githubusercontent.com/chodeus/appdata.cleanup.ng/beta/plugins/appdata.cleanup.ng.plg` instead.

## Differences from Squid's original

- **Safer deletes.** Only inside your appdata share, and every folder is checked
  again right before it is deleted.
- **ZFS-aware.** Dataset folders are removed with `zfs destroy` and their snapshots
  (opt-in), not a partial `rm`.
- **Custom pools.** Appdata on a non-standard pool (e.g. a dedicated cache pool)
  is matched automatically — no configuration.
- **Docker Compose aware.** Appdata used by Compose Manager stacks (including
  stopped/`down` stacks) is protected.
- **More to work with.** Folder sizes, a look inside each folder, an ignore list, an
  optional list of the folders it can't match to an app, a cleaner for the saved
  settings (templates) of removed apps, and a one-click diagnostics export.

## What it leaves alone

A folder isn't offered while one of these uses it, something in it, or a folder it is in:

- an installed container, running or stopped
- a Compose Manager stack, also one that is down
- a VM (its folders are only known while the VM service is on)
- a Docker volume, also one that no container uses any more. For a volume made with a
  `device` option, `docker volume rm <name>` removes the volume and leaves the folder.
  With any other volume, its data can be deleted too
- Docker's and the VM service's own storage
- a script in User Scripts, or Mover Tuning's settings, that names the folder. The folder of
  an app you removed isn't offered either while a script still names it. In a script that
  works through a list of names, every name in the script counts

If one of these can't be read, nothing is offered. It can't check other plugins, other
scripts, or stacks you took down in Portainer or Dockge. Scripts are read, not run: a folder
that a script names in an unusual way, or only finds as it runs, can still be offered. Apps
that can open all of appdata, like a file manager, are named above the list instead.

## Status — what's still being verified

Verified on the author's system:

- Finding leftovers — by the templates of removed containers **and** the optional list of other folders
- Delete safety — only inside the appdata share, whatever the browser sends (audited and unit-tested)
- ZFS dataset deletion — a real dataset destroyed, and one with an unmounted child dataset refused
- Build / install / uninstall on current Unraid (6.10+/7.x)

Needs real-world confirmation — the author's box can't exercise these, so **reports are welcome**:

- **Non-standard appdata pools** — appdata on a secondary/custom pool. Path matching
  is unit-tested and simulated, but not yet confirmed on real hardware with a genuine
  second pool through the full scan → delete cycle.
- **Docker Compose stacks** — protection of compose-referenced appdata is tested against
  real and sample compose files; broad coverage of Compose Manager indirect files,
  `${VAR}`/`.env` resolution, and stopped (`down`) stacks wants more real setups.

If you hit any of the above, the one-click **diagnostics export** attached to a GitHub
issue is the most useful thing you can share.

---

Original *CA Cleanup Appdata* © 2015–2024 Andrew Zawadzki (Squid). Revived 2026 by chodeus.
