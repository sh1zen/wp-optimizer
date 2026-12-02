# Measure and diagnose performance

![Page test comparing baseline and optimized responses in a demo WordPress installation](images/diagnostics.webp)

## Compare one page

1. Open **WP Optimizer → Page test** and choose a public URL on your site.
2. Run the test. The baseline request bypasses WP Optimizer. The comparison request uses your current configuration after a warm-up.
3. Compare **Time to First Byte (TTFB)**, total response time, response size and peak memory. Review query and hook details when the warm-up collects them.
4. Change one setting and test the same URL again. Use browser performance tools for LCP, layout stability and interaction responsiveness. Page test reports server and response metrics.

## Find recurring slow requests

![Performance Monitor Overview showing hourly response times and per-type averages for 24 hours of simulated traffic](images/performance-monitor.webp)

The Performance Monitor example uses simulated requests. The Page test example above shows a measurement from the demo site.

1. Enable **Performance Monitor** in **Modules** if needed.
2. Open **Settings → Performance Monitor**. Set the request sample rate and slow-request thresholds for the traffic you want to inspect.
3. Generate representative traffic. Open **Optimization → Performance Monitor** and start with **Overview**. Inspect the available views for slow SQL, cache hits and misses, and plugin or theme activity.
4. Use the request or query details to choose the next change. Compare the same public URL again with **Page test**.

Use [Caching](caching.md) and [PageSpeed and Minify](optimization.md) for the controls that affect the results.
