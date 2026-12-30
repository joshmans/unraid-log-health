# Log Health

## 2026.12.29d

- **Clear or rotate a log.** A log that is spamming, or a container's log, can be emptied from the page, or rotated, which saves a compressed copy first and checks it. You see the file and what will happen, and nothing is done until you confirm. Only files under `/var/log` and Docker's container logs can be changed. Log limits are still suggestions to copy.

## 2026.12.29c

- **How to fix.** Findings and large Docker logs now offer suggestions to copy: a log limit suited to how the container was made (Unraid template or Compose), a logrotate rule for a plugin log that nothing rotates, and the support page of the plugin or container. The plugin still changes nothing.

## 2026.12.29b

- **Dashboard tile.** Shows what is flooding or noisy right now and how many Docker logs are large, from the last scan. Switch it off under Settings.

## 2026.12.29

- **Flood notifications.** Turn on **Notify me when something starts flooding** under Settings to get an Unraid notification naming what is flooding. It is off by default, sends one message per scan, and does not repeat the same message within a day. Lines from your logs are never included.

## 2026.12.28

- The Plugins page now shows the plugin as Log Health instead of unraid-log-health.

## 2026.12.19b

- **Explain this.** Each finding can now show a short note under it saying what it usually means and what to do about it. Built-in notes cover the common cases (daily Radarr/Sonarr/Lidarr refreshes, Silo and arr scan progress, Jellyfin and Plex chatter, healthchecks and similar). Add your own in `custom-explanations.json`, and if the Lookout plugin is installed its rules are read too. Nothing is hidden or muted by a note; it only explains.

## 2026.12.19

- **The package no longer touches system folders.** Earlier releases also stored entries for `/usr`, `/usr/local`, `/usr/local/emhttp` and `/usr/local/emhttp/plugins`, owned by the build machine's user, so installing one changed who owns those folders on the server. The package now holds only the plugin's own folder, owned by root, and the build refuses to produce one that holds anything else. If an earlier version changed them on your server they stay that way until the next reboot, or run `chown root:root /usr /usr/local /usr/local/emhttp /usr/local/emhttp/plugins` once.
- Scan results moved from `/tmp/unraid-log-health` to `/var/run/unraid-log-health`, so a local user can no longer create that folder first and have a root scan write into it.

## 2026.09.21b

First release.

- Finds the logs that are spamming and tells you who is doing it, in **Tools > System Information > Log Health**. Each finding is named after the plugin (with file and line), program or container behind it.
- Looks at PHP errors, the system log, the log of every Docker container (its size, growth, limit, and what is repeating inside it) and other plugin logs. Each source can be switched off.
- A message is flagged when it repeats a lot and either fast or as most of its own log. Findings are ranked flooding, noisy and chatty (slow but repetitive, such as healthchecks), still-happening first. A traceback that prints many lines is one finding.
- Mute any finding you know about and don't care about, and unmute it later.
- Choose how often to scan in words (every 5, 10, 15 or 30 minutes, every hour, every 3, 6 or 12 hours, once a day, or off). The default is every 15 minutes. The plugin writes the cron entry for you and keeps it across reboots and updates.
- Reads only. It never changes a log, a Docker setting or a file outside its own settings. It reads only what a log gained since the last scan, and keeps its working data in RAM, so it does not write to your flash drive.
- Works on Unraid 7.2 and newer.
