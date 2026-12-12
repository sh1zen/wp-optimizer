# Maintain the WordPress database

![Database Manager showing the Database Sweeper categories and review controls](images/database.webp)

## Back up and review cleanup targets

1. Open **WP Optimizer → Optimization → Database Manager → Backup Manager**. Create a SQL backup and keep a copy before cleanup.
2. Open **Database sweeper**. Review the available categories, including revisions, auto-drafts, spam, expired transients and orphaned data. Open **Details** for a row with items. Use **Sweep** on that row after reviewing the items.
3. Use **Tables** to review table sizes and run supported maintenance on selected tables.
4. Use **Options** to review autoloaded data. Sort or filter the list to find large options. Identify which plugin or theme owns an option before changing autoload or deleting it. WordPress can depend on options you rarely edit.

Restore an SQL backup from **Backup Manager** when you need to recover data. The restore replaces the tables included in the backup. If a database statement fails, the restore stops and reports the error. Changes already applied by MySQL can remain in effect.

To omit a table from future backups, open **Database Manager** settings and
find **Backups → Excluded Tables**. Click **Add row** and enter one table name
per row. Click the trash icon beside a row to remove that exclusion.

## Move attachment metadata

The **Database Manager** settings offer an optional storage optimization for attachment metadata. Enabling or disabling it queues a WordPress Cron migration. The Media Library remains editable and the worker resumes from committed batches after an interruption. Check the migration status in the settings before changing the option again.

See the [media metadata reference](media-metadata.md) for storage, resumability and integration behavior. Use [Media Optimizer](media.md) to compress or scan the image files themselves.
