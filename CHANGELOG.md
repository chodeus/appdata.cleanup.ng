# Changelog

ALWAYS VERIFY THE FOLDERS THE PLUGIN OFFERS BEFORE DELETING

## Unreleased

- New: Browse a listed folder and preview its files before you delete it (Joly0)
- Improved: Apps that can open all of appdata are named once, above the list (Joly0)
- Improved: The page says what it checks, what it can't, and what a delete takes
- Improved: Deleting templates says what you lose
- Fixed: Folders used by VMs, Docker volumes or any installed container are no longer offered
- Fixed: Links are never followed, and an ignored folder stays with everything in it
- Fixed: When an app has a ZFS folder open, its snapshots stay and the app is named
- Fixed: Nothing is offered when Docker or a Compose stack can't be read completely
- Fixed: Apps that share one parent folder are each listed
- Fixed: The plugin works with user shares turned off
- Improved: Folders named in your User Scripts or in Mover Tuning's settings are no longer offered
- Fixed: A folder that is a Btrfs subvolume can be deleted
- Fixed: Nothing is deleted from a folder that has a read-only Btrfs snapshot in it
- Fixed: The Delete Selected Templates button stays grey until a template is ticked
- New: Each deleted folder and template is named in Unraid's system log
- Improved: Browse, Ignore and Offer again are clear buttons, and the keyboard reaches all three
- Fixed: Paths, sizes and labels are no longer faded, which made them hard to read in the Gray and Azure themes
- Fixed: Long names and messages are no longer stretched across the line in the Black and White themes

## 2027.01.01.2 (beta)

- New: Each deleted folder and template is named in Unraid's system log
- Improved: Browse, Ignore and Offer again are clear buttons, and the keyboard reaches all three
- Fixed: Paths, sizes and labels are no longer faded, which made them hard to read in the Gray and Azure themes
- Fixed: Long names and messages are no longer stretched across the line in the Black and White themes

## 2027.01.01.1 (beta)

- Improved: Folders named in your User Scripts or in Mover Tuning's settings are no longer offered
- Fixed: A folder that is a Btrfs subvolume can be deleted
- Fixed: Nothing is deleted from a folder that has a read-only Btrfs snapshot in it
- Fixed: The Delete Selected Templates button stays grey until a template is ticked

## 2026.12.31.1 (beta)

- New: Browse a listed folder and preview its files before you delete it (Joly0)
- Improved: Apps that can open all of appdata are named once, above the list (Joly0)
- Improved: The page says what it checks, what it can't, and what a delete takes
- Improved: Deleting templates says what you lose
- Fixed: Folders used by VMs, Docker volumes or any installed container are no longer offered
- Fixed: Links are never followed, and an ignored folder stays with everything in it
- Fixed: When an app has a ZFS folder open, its snapshots stay and the app is named
- Fixed: Nothing is offered when Docker or a Compose stack can't be read completely
- Fixed: Apps that share one parent folder are each listed
- Fixed: The plugin works with user shares turned off

## 2026.11.06

- A stopped Compose stack's folders are no longer offered for deletion
- Stacks in a moved Compose Manager stacks folder are found, and that folder is protected
- A stack that can't be read is named, and deletion waits until it's fixed
- Stacks left behind by an uninstalled Compose Manager are ignored
- The filesystem scan works when a container mounts a whole share, and names it
- A delete can no longer reach data outside the chosen folder
- Every refused delete says what to do next
- The ignore list no longer loses entries
- Rollbacks and reinstalls now install the right package
- The support link points at the Unraid forum thread

## 2026.09.06

- When a folder can't be deleted, the message now says which folders were refused and why
- Deletion is re-checked when you confirm: a folder a container has started using, or one that belongs to a Compose stack, is refused
- A folder that is a link to another folder can no longer be used to delete something the plugin protects
- Compose stacks on a custom pool are recognised; their folders were previously offered for deletion
- The "Appdata location" on the page is now the one the plugin actually uses
- Fixed a security hole where the folder-size cache could be abused to overwrite other files on your server
- The package build no longer drops files with spaces in their names
- The credits panel's support link now points at this project

## 2026.07.09

- "In use by mount" badge now shows which containers reach the folder and via which mounts
- Readable hover tooltip (one block per container) replaces the browser-default tooltip
- Tooltip can be opened with Tab and closed with Escape; clicking the badge no longer ticks the folder's checkbox
- In-use messages clarified: stopped containers count too

## 2026.07.02

- ZFS: destroy re-checks the resolved target is inside appdata
- Delete refuses when Docker is stopped or unreachable
- Folder scan offers nothing when Docker is stopped, not just unreachable

## 2026.07.01 - Safety and security hardening

- Minimum Unraid raised to 6.10 (required for CSRF enforcement)
- Deletes resolve symlinks and re-check the target is inside appdata
- ZFS: recursive destroy only when the dataset has children or snapshots
- Path and mount checks now fail safe when they can't be verified
- Folders are sent individually, so odd names can't hit the wrong one
- Docker unreachable now offers nothing, avoiding false orphans
- Unresolved Compose variables or whole-share mounts disable the filesystem scan
- Folders under a broad bind-mount are flagged "in use by mount"
- Stale-template delete re-checks the live container list
- Hardened dialog escaping and input handling

## 2026.06.20 - First release (BETA)

- Beta: verified on current Unraid; pools, ZFS and Compose still need real-world testing
- Forked from Squid's CA Cleanup Appdata and modernised for current Unraid
- Works on Unraid 6.10+/7.x (sends the csrf_token modern Unraid needs)
- Deletions confined to the appdata share, never crossing a mount boundary
- Path matching handles cache/user, trailing slashes and custom pools
- Skips "borrowed" appdata (owned by one app, mounted by another)
- Shows each folder's size
- Protects appdata used by Compose stacks, including down stacks
- ZFS datasets removed with a gated zfs destroy and snapshot-loss warning
- Ignore list for folders that aren't container appdata
- Optional filesystem scan for template-less folders
- Stale-template cleaner
- Capture Diagnostics button and system-log output
- Renamed to appdata.cleanup.ng; original by Andrew Zawadzki (Squid)
