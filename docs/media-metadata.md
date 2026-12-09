# Media metadata storage

`MediaMetadata` owns routing for `_wp_attached_file` and `_wp_attachment_metadata`. The plugin entry point bootstraps it independently of the Database module so these values remain accessible in every request context. `wpopt_media_metadata_enabled` records the requested mode. An absent option means unconfigured. `1` selects optimized storage and `0` selects WordPress postmeta storage managed by the plugin.

## Storage and migration

The blog-prefixed `wpopt_media_postmeta` table preserves metadata IDs, duplicate keys and raw values. The blog-prefixed `wpopt_media_metadata` projection contains `meta_id`, unique `object_id`, `_wp_attached_file` and `_wp_attachment_metadata`. Filenames have a 255-character limit.

The [3.0.1 update](../admin/upgrades/3.0.1.php) renames the old blog-prefixed `media_metadata` table to `wpopt_media_metadata` in one database operation. The rename preserves the schema, rows and any active data migration checkpoint. If both tables exist, the update stops and preserves both tables. Stop older PHP workers before replacing the plugin files because they still use the old table name.

The update also adopts media values stored before the journal existed. It preserves compatible native metadata IDs and gives projection-only values IDs from WordPress's postmeta sequence. The update commits batches of up to 128 attachments and can retry committed work without duplicating journal entries. If projected and native values conflict, correct the affected rows and retry the upgrade. A pending job resumes in the saved storage mode. When native mode is selected, the regular worker returns the adopted rows to postmeta.

Changing the setting queues a migration in WordPress Cron. Enabling moves the media keys into the journal and builds the projection. Disabling copies current journal rows back to postmeta, preserving their metadata IDs, then clears the returned rows from optimized storage. InnoDB commits each batch independently. A failed batch keeps its source rows and the pending job. The worker logs errors through the plugin's Cron logger. Plugin deactivation finishes pending restoration before WordPress unloads the metadata filters.

During migration, reads can find metadata in both stores. Writes share the mode lock with the worker. During enable, an edited attachment can move to the journal in its own write transaction. During restore, an attachment uses the journal until its batch commits and then uses postmeta. Changing the setting again switches the pending direction for the next batch. Bulk deletion takes the exclusive mode lock and applies to both stores during migration. When optimized storage is settled, WordPress's metadata cache priming also loads both projected values and caches omissions for up to 128 attachment IDs at a time.

Permanent attachment deletion removes both optimized records after WordPress reads the file and thumbnail paths it needs for disk cleanup.

## Integration ownership

The plugin publishes `wpopt_media_metadata_state_changed(bool $enabled)` after saving the requested mode and `wpopt_media_metadata_invalidated(int $attachment_id)` after invalidating its caches. Consumers own their adapters, competing handlers and derived cache groups. Invalidation may also occur during failure cleanup. See [the external API](../EXTERNAL-API.md#media-metadata-lifecycle) for the hook contracts.

Integrations can supply a file lookup key through `wpopt_media_attachment_lookup_key`. The plugin uses that key in postmeta, the optimized projection, or both stores during migration. The lookup treats the key as a filename, including when it contains SQL wildcard characters. Get the site's current projection name from `MediaMetadata::projection_table()` when an integration must inspect the storage directly.

## Integration check

From the CMS root, run `php tests/wp-optimizer-media-migration.php` with `WPOPT_MEDIA_TEST_PORT` set to the port of a disposable loopback MySQL instance initialized with an empty test root password. The check creates and drops its own schema. It exercises the versioned table rename and journal adoption, conflicts and retries, interrupted moves, edits in both stores, rescheduling and the disable request for a synthetic 50,000-attachment library.
