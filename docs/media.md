# Optimize and review media

![Media Optimizer with the Images optimizer, Media cleaner and Stats tabs](images/media.webp)

## Compress existing images

1. In **WP Optimizer → Settings → Media Optimizer**, review the quality and resize options. Enable automatic optimization to process new uploads.
2. If the server supports it, choose WebP or AVIF conversion. A successful conversion replaces the processed image files. If you enable both formats, AVIF takes priority. Try the settings on a staging site with a small library first.
3. Open **Optimization → Media Optimizer → Images optimizer**. Under **Optimize media library**, select **Start** to queue the library job. Use **Pause** to stop scheduling more batches. WordPress Cron processes queued batches.
4. Check a processed image on the page where it is used. Open **Stats** to review processed images and estimated space saved.

Compression and resizing use the server’s Imagick or GD library. The installed library determines which formats are available.

## Review potentially unused files

1. Open **Media cleaner** in the same tool. Scan the Media Library or a selected uploads directory.
2. Review the results before taking action. Check theme assets, page-builder layouts and references outside the post editor. Keep or ignore files that are still needed.
3. Delete only the files you have verified and can recover from a backup if necessary.

Use [PageSpeed](optimization.md) to control when images load and [Database maintenance](database.md#move-attachment-metadata) to manage where WordPress stores attachment metadata.
