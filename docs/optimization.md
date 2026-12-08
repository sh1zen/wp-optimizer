# PageSpeed and Minify

![PageSpeed settings for image loading and Largest Contentful Paint](images/optimization.webp)

## Load the main image earlier

1. Open **WP Optimizer → Settings → PageSpeed**.
2. Enable **Auto Preload Largest Image** to let WP Optimizer learn the Largest Contentful Paint (LCP) image on public pages. It learns separately for mobile and desktop. Later responses can preload the matching image.
3. Enable lazy loading for eligible images or iframes. If a banner or featured image must load immediately, use the PageSpeed exclusion fields to identify it by image ID, class or URL. Review missing image dimensions if the layout moves as images load.
4. Clear any page cache after the settings are saved. Visit the public page on mobile and desktop. Open **Sampled public-page optimization diagnostics** in PageSpeed for LCP and script information. Use your browser’s performance tools to verify changes to LCP or layout shifts.

## Reduce CSS and JavaScript work

![Minify settings for HTML, CSS and JavaScript](images/minify.webp)

1. In **Settings → Minify**, enable minification for a single type of asset first. HTML minification reduces markup size. CSS and JavaScript minification process eligible local files. Combine compatible files only after testing minification on its own.
2. In **Settings → PageSpeed**, enable **Generate per-page Used CSS in the background** when you need to reduce the stylesheet loaded per page. WordPress Cron generates the new stylesheet. The original stylesheets remain in use while the job runs or if generation fails.
3. Enable JavaScript defer for eligible scripts on WordPress 6.3 or later. To delay a background script, select **Delay selected background scripts until idle** and enter its exact handle or a matching URL fragment. Start with a script that can run after initial rendering. Use the exclusion fields when a script or page must preserve its normal execution order.
4. Clear generated caches and check the page again. Test interactive elements on the same templates you measured, including menus, consent prompts, forms or checkout where applicable.

[Performance diagnostics](diagnostics.md) explains how to compare server results. The [frontend performance reference](frontend-performance.md) describes the learning, exclusion and invalidation rules.
