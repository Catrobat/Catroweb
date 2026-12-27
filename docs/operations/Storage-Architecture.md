# Storage Architecture

User-generated content lives under `public/resources/`, a symlink chain so the app never needs to know which disk holds the data:

```
/var/www/share/current/public/resources
  → ../../../shared/public/resources     (Deployer shared dir, survives deploys)
    → /data/resources                    (actual storage)
```

To move storage to another disk, move the data and update the last symlink. Paths are configured in `config/services.php`; images and sounds of uploaded projects are deduplicated into a SHA-256 content-addressed store (`assets/`), garbage-collected by the `catrobat:gc-assets` cron job. Raw project, extract and CAS paths must be denied by the web server; files are delivered through [authorized routes](Protected-Project-Files.md).

## Retention

`StorageLifecycleService::getRetentionTier()` decides how long a project is kept. The first rule that fits counts:

1. Invisible (deleted by its owner or an admin): deleted in the next run.
2. Debug build: 7 days after the upload.
3. Featured (also as a home page banner), example or storage-protected: never deleted.
4. At least 10 downloads: 365 days after the upload or the owner's last login, whichever is later.
5. The owner logged in within the last 365 days: 365 days after that login, or the days of rule 6 or 7 if those end later.
6. Verified owner, and not hidden by moderation: 90 days after the upload.
7. Everything else: 30 days after the upload.

The owner is warned a week before, and told afterwards that the project was removed due to inactivity, but only if it was still visible and not hidden by moderation: nobody is told about a project they deleted themselves or that an admin or moderation hid. The notice is saved after the deletion succeeded.

## Avatars of deleted accounts

The avatar files (`public/resources/images/users/{avatar_key}-*`) are deleted with the account: `UserAvatarRemovalListener` notes the key when the user is removed and deletes the files once the flush has committed, so every way of deleting an account is covered. A file that cannot be deleted is logged and stays. `catrobat:clean:orphaned-avatars [--dry-run]` deletes the avatar files no user points to (files older than a day): run it once after the deployment for the accounts deleted before, and again after such an error.

## Disk pressure

`StorageLifecycleService` shortens project retention as the disk holding the projects fills: usage of 70% is logged as a warning, retention is halved at 85% and quartered at 95%. Uploads are not paused; one that no longer fits on the disk fails. `catrobat:storage:lifecycle` deletes expired projects daily. The retention shown in the admin project list and the API is the shortened one. `/admin/system/maintenance/list` shows disk usage and the pressure level (it follows the symlinks to the real disk).

Shortened retention can put a deadline into the past at once, and a project can wait behind one that failed to delete. The owner still gets the week: for every visible project past its deadline that has an owner, the daily run warns them first and deletes the project once that warning is 7 days old. A warning older than 14 days is stale: the owner is warned again. Hidden projects are deleted at once. A project whose delete fails (a database row still refers to it) is logged and skipped; the run goes on with the next one.

## Projects with lost files

The `.catrobat` zip is only a cache, rebuilt from the extracted directory, so `catrobat:clean:compressed` deletes all of them weekly. It keeps the zip of a project without an extracted, non-empty `code.xml`: there it is the only copy, and a missing directory is rebuilt from it when it is needed. `catrobat:workflow:detect_broken_projects` (cron) sets `has_missing_files` when a project has neither a zip nor an extracted, non-empty `code.xml`, and clears it once files are back; a re-upload clears it right away. Flagged projects are hidden from everyone but their owner and admins (lists, search, featured, studios, detail page), without touching `visible`.

`catrobat:projects:notify-lost-files [--dry-run]` is a one-off: run the detector first, then it sends each affected owner one in-app notice listing their projects (re-runs only announce projects that no notice since their last upload lists). `catrobat:storage:lifecycle` deletes a project still flagged 14 days after such a notice (a lost Scratch import at once), unless a zip or extracted `code.xml` is on disk again: it checks the disk and does not wait for the detector, so files restored from a backup are safe. The detector re-indexes the projects whose flag it changed; run `fos:elastica:populate` once after deploying the new `has_missing_files` search field.

`catrobat:projects:repair-scene-files [--dry-run]` is a one-off for projects uploaded before the sanitizer knew Catroid's folder names (a scene "Level 1: Start" lives in `Level 1%3A Start`, see `SceneFolderName`): the sanitizer deleted such a scene's images and sounds from the extracted directory. The command extracts the zip again (also one with all files in a single wrapper folder, as `CatrobatFileExtractor` does) and replaces the extracted files and asset mappings, for each project whose zip still has a scene folder that the extracted directory lacks. The project keeps its extracted `code.xml`, because the one in the zip lacks what the upload changed (cleaned texts, licence, remix links). The old directory is deleted only after the new one is in place, and a project whose zip changed meanwhile (a new upload) is skipped. **Run it once after deploying the fix and before the next `catrobat:clean:compressed`**: that deletes the zip, and then the files are gone for good (the owner has to upload the project again).

## Backup and restore

Daily cron:

```bash
rsync -aH --delete /data/resources/ /backup/resources/
mysqldump -u root --single-transaction catroweb | gzip > /backup/db/catroweb_$(date +%Y%m%d).sql.gz
find /backup/db/ -name "catroweb_*.sql.gz" -mtime +14 -delete
```

Restore:

```bash
rsync -aHAX /backup/resources/ /data/resources/
gunzip < /backup/db/catroweb_YYYYMMDD.sql.gz | mysql -u root catroweb
```

Monitoring: `smartctl -H /dev/sdX` (weekly), `cat /proc/mdstat` (`[UU]` healthy, `[U_]` degraded), `df -h /data /backup /`, `/var/log/backup-resources.log`.
