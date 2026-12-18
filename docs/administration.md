# Scheduled tasks and recovery

## Inspect scheduled work

![Cron Manager showing scheduled WordPress events and their next run](images/cron.webp)

Open **WP Optimizer → Optimization → Cron Manager** to inspect the WordPress schedule. Review each event’s hook, next run and recurrence. Use the available controls to run or reschedule a known event. WordPress Cron continues background work such as image processing, Used CSS generation and attachment metadata migration.

Enter dates and times in the WordPress site time zone. The dashboard, Cron settings and event list show the next scheduled occurrence in that zone. A nonexistent local time during the spring clock change cannot be saved.

If work stays pending, use **Cron Manager** to check the hook and **System Info** to check the WordPress, PHP and server configuration. Check whether your host triggers WordPress Cron through normal visits or a system scheduler.

## Restore plugin settings

![WP Optimizer configuration backups and restore controls in Settings](images/administration.webp)

1. Open **Settings** in the WP Optimizer workspace and find **Configuration backups**.
2. Check the date of the configuration you need. WP Optimizer creates a backup before configuration changes, with a minimum interval of 15 minutes between backups.
3. Restore the selected entry to apply the saved plugin settings. Review the resulting settings and test the affected public page.

For an incompatible configuration, use the available recovery controls to restore or reset plugin settings. Configuration backups contain plugin options. Use [Database Manager](database.md) to restore an SQL backup.

## Send deactivation feedback

1. On the **Plugins** screen, choose to deactivate WP Optimizer and select a reason.
2. Select the information icon at the bottom right of the feedback form.
   Review the installed WP Optimizer, WordPress and PHP versions and the days
   since activation, when available. Both details are selected by default.
   Clear any details you want to omit, then select **Apply**.
3. Select **Send feedback and deactivate** to email the developer your reason
   and any details you selected. Use **Skip and deactivate** to deactivate
   without sending feedback.

## Find related WordPress controls

| Area | Where to look |
| --- | --- |
| Admin Heartbeat and server optimization | **Wp Optimizer** settings |
| Optional WordPress features and output | **Wp Customizer** settings |
| Update policy | **Wp Updates** settings |
| SMTP and outgoing email | **WP Mail** settings and tool |
| Recorded site activity | **Activity Log** |
| WordPress security settings | **Wp Security** settings |
| Environment details | **System Info** |

Enable the relevant module in **Modules** if its settings or tool do not appear.

In the **WP Mail** log, use the date filter, search and pagination above the
table. They share a row when there is room and wrap on narrower screens.
