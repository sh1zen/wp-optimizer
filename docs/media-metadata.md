# Media metadata storage

`MediaMetadata` owns routing for `_wp_attached_file` and `_wp_attachment_metadata`. The plugin entry point bootstraps it independently of the Database module so these values remain accessible in every request context. `wpopt_media_metadata_enabled` records the selected mode: absent means unconfigured, `1` means optimized storage, and `0` means WordPress postmeta storage managed by the plugin.

## Storage and migration

The blog-prefixed `wpopt_media_postmeta` table preserves metadata IDs, duplicate keys and raw values. The blog-prefixed `media_metadata` projection contains `meta_id`, unique `object_id`, `_wp_attached_file` and `_wp_attachment_metadata`; filenames have a 255-character limit. Existing compatible projections are merged without overwriting conflicting values or replacing their schema.

Mode changes run under a migration lock and take an exclusive lock on the mode's option row in an InnoDB transaction. Enabling copies media keys to the journal, validates conflicts and filename limits, updates the projection and removes only copied postmeta rows. Disabling restores the journal to postmeta and clears optimized storage. Errors roll back the transaction. Object and option caches are invalidated during cleanup.

Ordinary metadata writes share the mode lock and serialize on the affected object's projection row. Bulk deletion takes the exclusive mode lock. WordPress's post metadata cache priming also loads both projected values for uncached attachment IDs in batches of up to 128. It caches omissions so attachments with no projection can fall through to WordPress's regular metadata.

Permanent attachment deletion removes both optimized records after WordPress reads the file and thumbnail paths it needs for disk cleanup.

## Integration ownership

The plugin publishes `wpopt_media_metadata_state_changed(bool $enabled)` after saving a mode successfully, and `wpopt_media_metadata_invalidated(int $attachment_id)` after invalidating its caches. Consumers own their adapters, competing handlers and derived cache groups. Invalidation may also occur during failed-write cleanup. See [the external API](../EXTERNAL-API.md#media-metadata-lifecycle) for the hook contracts.
