/**
 * @author    sh1zen
 * @copyright Copyright (C) 2026.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 */

(function ($) {
    'use strict';

    function initPageTest() {
        const config = window.wpoptPageTest || {};
        const labels = config.labels || {};
        const $form = $('[data-wpopt-page-test-form]');

        if (!$form.length) {
            return;
        }

        const $input = $('[data-wpopt-page-test-url]', $form);
        const $button = $('[data-wpopt-page-test-submit]', $form);
        const $buttonText = $('[data-wpopt-page-test-button-text]', $button);
        const $status = $('[data-wpopt-page-test-status]');
        const $results = $('[data-wpopt-page-test-results]');
        const $summary = $('[data-wpopt-page-test-summary]');
        const $resultBody = $('[data-wpopt-page-test-result-body]');
        const $diagnostics = $('[data-wpopt-page-test-diagnostics]');
        const $diagnosticsHooks = $('[data-wpopt-page-test-diagnostics-hooks] .wpopt-page-test-diagnostics-content');
        const $diagnosticsQueries = $('[data-wpopt-page-test-diagnostics-queries] .wpopt-page-test-diagnostics-content');
        const $diagnosticsDuplicates = $('[data-wpopt-page-test-diagnostics-duplicates] .wpopt-page-test-diagnostics-content');
        const defaultButtonText = $buttonText.text();
        let testRunning = false;

        function label(key, fallback) {
            return labels[key] || fallback;
        }

        function setStatus(text, state) {
            $status
                .removeClass('is-running is-success is-error')
                .addClass(state ? 'is-' + state : '')
                .text(text);
        }

        function setStep(step, state) {
            $('[data-wpopt-page-test-steps] [data-step="' + step + '"]')
                .removeClass('is-running is-done is-failed')
                .addClass(state ? 'is-' + state : '');
        }

        function setProgress(percent) {
            const safePercent = Math.max(0, Math.min(100, Number(percent) || 0));

            $button.css('--wpopt-page-test-progress', safePercent + '%');
        }

        function setButtonRunning(running) {
            testRunning = running;
            $button
                .toggleClass('is-running', running)
                .prop('disabled', running);
            $buttonText.text(running ? label('running', 'Running') : defaultButtonText);
            $input.prop('readOnly', running);
        }

        function resetUi() {
            $('[data-wpopt-page-test-steps] [data-step]').removeClass('is-running is-done is-failed');
            $('[data-wpopt-page-test-speed], [data-wpopt-page-test-memory]')
                .removeClass('is-good is-bad')
                .text('--');
            $('[data-summary-card]', $summary)
                .removeClass('is-good is-bad is-neutral')
                .addClass('is-neutral')
                .find('[data-summary-value]')
                .text('--');
            $('[data-summary-card] [data-summary-detail]', $summary).text(label('currentVsBase', 'Current vs baseline'));
            $results.prop('hidden', true);
            $summary.prop('hidden', true);
            $resultBody.empty();
            resetDiagnostics();
            setProgress(0);
        }

        function resetDiagnostics() {
            $diagnostics.prop('hidden', true);
            $diagnosticsHooks.empty();
            $diagnosticsQueries.empty();
            $diagnosticsDuplicates.empty();
        }

        function normalizeUrl(value) {
            try {
                return new URL(value, config.homeUrl || window.location.origin).toString();
            }
            catch (error) {
                return '';
            }
        }

        function prepareTestUrl(url) {
            return $.ajax({
                url: config.ajaxUrl || window.ajaxurl,
                method: 'POST',
                dataType: 'json',
                data: {
                    action: 'wpopt_page_test_prepare',
                    nonce: config.nonce,
                    url: url
                }
            }).then(function (response) {
                if (!response || !response.success || !response.data || !response.data.disabled_url) {
                    throw new Error(response && response.data && response.data.message ? response.data.message : label('sameSiteError', 'Enter a valid URL from this WordPress site.'));
                }

                return response.data;
            }, function (error) {
                const message = error && error.responseJSON && error.responseJSON.data && error.responseJSON.data.message;
                throw new Error(message || label('prepareFailed', 'Could not prepare the test. Reload this admin page and try again.'));
            });
        }

        function now() {
            return window.performance && performance.now ? performance.now() : Date.now();
        }

        function pauseBetweenScans() {
            const delayMs = Number(config.scanPauseMs || 250);

            if (!Number.isFinite(delayMs) || delayMs <= 0) {
                return Promise.resolve();
            }

            return new Promise(function (resolve) {
                window.setTimeout(resolve, delayMs);
            });
        }

        function formatMs(value) {
            return typeof value === 'number' && isFinite(value) ? Math.round(value) + ' ms' : label('notAvailable', 'N/A');
        }

        function formatBytes(value) {
            if (typeof value !== 'number' || !isFinite(value) || value < 0) {
                return label('notAvailable', 'N/A');
            }

            if (value >= 1048576) {
                return (value / 1048576).toFixed(2) + ' MB';
            }

            if (value >= 1024) {
                return Math.round(value / 1024) + ' KB';
            }

            return Math.round(value) + ' B';
        }

        function formatNumber(value) {
            const number = Number(value);

            if (!Number.isFinite(number)) {
                return label('notAvailable', 'N/A');
            }

            return number.toLocaleString();
        }

        function getResponseSize(response, body) {
            const headerSize = parseInt(response.headers.get('content-length') || '', 10);

            if (Number.isFinite(headerSize) && headerSize >= 0) {
                return headerSize;
            }

            if (window.TextEncoder) {
                return new TextEncoder().encode(body || '').length;
            }

            return (body || '').length;
        }

        function getResponseHeaderInt(response, headerName) {
            const value = parseInt(response.headers.get(headerName) || '', 10);

            return Number.isFinite(value) && value >= 0 ? value : null;
        }

        function formatSpeedDelta(baselineMs, activeMs) {
            if (typeof baselineMs !== 'number' || typeof activeMs !== 'number' || baselineMs <= 0) {
                return {text: label('notAvailable', 'N/A'), detail: label('currentVsBase', 'Current vs baseline'), state: ''};
            }

            const percent = ((baselineMs - activeMs) / baselineMs) * 100;
            const rounded = Math.abs(percent) < 0.5 ? 0 : Math.round(Math.abs(percent));

            if (rounded === 0) {
                return {text: '0%', detail: formatMs(activeMs) + ' vs ' + formatMs(baselineMs), state: 'is-neutral'};
            }

            return {
                text: (percent > 0 ? '+' : '-') + rounded + '% ' + (percent > 0 ? 'faster' : 'slower'),
                detail: formatMs(activeMs) + ' vs ' + formatMs(baselineMs),
                state: percent > 0 ? 'is-good' : 'is-bad'
            };
        }

        function formatLowerIsBetterDelta(baselineValue, activeValue, formatter) {
            if (typeof baselineValue !== 'number' || typeof activeValue !== 'number' || baselineValue <= 0) {
                return {text: label('notAvailable', 'N/A'), detail: label('currentVsBase', 'Current vs baseline'), state: ''};
            }

            const percent = ((baselineValue - activeValue) / baselineValue) * 100;
            const rounded = Math.abs(percent) < 0.5 ? 0 : Math.round(Math.abs(percent));

            if (rounded === 0) {
                return {text: '0%', detail: formatter(activeValue) + ' vs ' + formatter(baselineValue), state: 'is-neutral'};
            }

            return {
                text: (percent > 0 ? '-' : '+') + rounded + '%',
                detail: formatter(activeValue) + ' vs ' + formatter(baselineValue),
                state: percent > 0 ? 'is-good' : 'is-bad'
            };
        }

        function formatMemoryDelta(baselineBytes, activeBytes) {
            if (typeof baselineBytes !== 'number' || typeof activeBytes !== 'number') {
                return {text: label('notAvailable', 'N/A'), detail: label('currentVsBase', 'Current vs baseline'), state: ''};
            }

            const delta = activeBytes - baselineBytes;
            const absDelta = Math.abs(delta);

            if (absDelta < 1024) {
                return {text: '0 B', detail: formatBytes(activeBytes) + ' vs ' + formatBytes(baselineBytes), state: 'is-neutral'};
            }

            return {
                text: (delta > 0 ? '+' : '-') + formatBytes(absDelta),
                detail: formatBytes(activeBytes) + ' vs ' + formatBytes(baselineBytes),
                state: delta < 0 ? 'is-good' : 'is-bad'
            };
        }

        function setSummaryMetric(metric, result) {
            const $card = $('[data-summary-card="' + metric + '"]', $summary);

            $card
                .removeClass('is-good is-bad is-neutral')
                .addClass(result.state || 'is-neutral');
            $('[data-summary-value]', $card).text(result.text);
            $('[data-summary-detail]', $card).text(result.detail || label('currentVsBase', 'Current vs baseline'));
        }

        function setStepMetric(step, metric, value, state) {
            $('[data-wpopt-page-test-steps] [data-step="' + step + '"] [data-wpopt-page-test-' + metric + ']')
                .removeClass('is-good is-bad')
                .addClass(state || '')
                .text(value);
        }

        function updateComparisonMetrics(baseline, active) {
            const speedDelta = formatSpeedDelta(baseline.totalMs, active.totalMs);
            const ttfbDelta = formatLowerIsBetterDelta(baseline.ttfb, active.ttfb, formatMs);
            const memoryDelta = formatMemoryDelta(baseline.memoryPeak, active.memoryPeak);
            const sizeDelta = formatLowerIsBetterDelta(baseline.size, active.size, formatBytes);

            setStepMetric('disabled', 'speed', formatMs(baseline.totalMs), '');
            setStepMetric('disabled', 'memory', baseline.memoryPeak !== null ? formatBytes(baseline.memoryPeak) : label('notAvailable', 'N/A'), '');
            setStepMetric('active', 'speed', formatMs(active.totalMs), speedDelta.state);
            setStepMetric('active', 'memory', active.memoryPeak !== null ? formatBytes(active.memoryPeak) : label('notAvailable', 'N/A'), memoryDelta.state);

            setSummaryMetric('speed', speedDelta);
            setSummaryMetric('ttfb', ttfbDelta);
            setSummaryMetric('memory', memoryDelta);
            setSummaryMetric('size', sizeDelta);
            $summary.prop('hidden', false);
        }

        async function scanPage(step, title, url, counted, options) {
            options = options || {};
            setStep(step, 'running');

            if (window.performance && performance.clearResourceTimings) {
                performance.clearResourceTimings();
            }

            const startedAt = now();
            let response;
            let body;
            try {
                response = await fetch(url, {
                    method: 'GET',
                    credentials: options.credentials || 'omit',
                    headers: {
                        Accept: 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8'
                    },
                    cache: options.cache || 'default',
                    redirect: 'follow'
                });
                body = await response.text();
            } catch (error) {
                setStep(step, 'failed');
                throw new Error(label('networkFailed', '%1$s: request failed. Check the connection and try again.')
                    .replace('%1$s', stepTitle(step, title)));
            }
            const elapsedMs = now() - startedAt;
            const timingUrl = response.url || url;
            const entries = window.performance && performance.getEntriesByName ? performance.getEntriesByName(timingUrl) : [];
            const timing = entries.length ? entries[entries.length - 1] : null;
            const totalMs = timing && typeof timing.duration === 'number' && isFinite(timing.duration) && timing.duration > 0
                ? timing.duration
                : elapsedMs;
            const ttfb = timing && timing.responseStart ? timing.responseStart - timing.startTime : null;
            const directCache = response.headers.get('x-wpopt-static-direct') || '';
            const staticCache = response.headers.get('x-wpopt-static-cache') || '';
            const metrics = {
                title: stepTitle(step, title),
                status: response.status,
                ok: response.ok,
                totalMs: counted ? totalMs : null,
                ttfb: counted ? ttfb : null,
                size: counted ? getResponseSize(response, body) : null,
                memoryPeak: counted ? getResponseHeaderInt(response, 'x-wp-optimizer-memory-peak') : null,
                cacheStatus: counted ? formatCacheStatus(directCache, staticCache) : '',
                finalUrl: timingUrl,
                counted: counted
            };

            setStep(step, response.ok ? 'done' : 'failed');

            if (!response.ok) {
                appendResult(metrics);
                throw new Error(label('httpFailed', '%1$s failed (HTTP %2$s). No comparison was produced.')
                    .replace('%1$s', stepTitle(step, title)).replace('%2$s', response.status));
            }

            const expectedMode = step === 'disabled' ? 'disabled' : step === 'warmup' ? 'warmup' : step === 'active' ? 'active' : '';
            if (expectedMode && response.headers.get('x-wp-optimizer-test-mode') !== expectedMode) {
                setStep(step, 'failed');
                throw new Error(label('invalidResponse', '%1$s: the signed test response could not be verified. Check redirects or caching and try again.')
                    .replace('%1$s', stepTitle(step, title)));
            }

            return metrics;
        }

        function stepTitle(step, title) {
            return title || $('[data-wpopt-page-test-steps] [data-step="' + step + '"] > strong').text();
        }

        function formatCacheStatus(directCache, staticCache) {
            if (directCache) {
                return 'Direct ' + directCache;
            }

            if (staticCache) {
                return 'Static ' + staticCache;
            }

            return label('notAvailable', 'N/A');
        }

        function appendResult(result) {
            const statusText = result.ok ? label('done', 'Done') + ' (' + result.status + ')' : label('failedStatus', 'Failed') + ' (' + result.status + ')';
            const $row = $('<article>').addClass('wpopt-page-test-result-row');
            const addCell = function (heading, value, key) {
                const $cell = $('<div>').addClass('wpopt-page-test-result-cell');

                if (key) {
                    $cell.attr('data-result-key', key);
                }

                $('<span>').text(heading).appendTo($cell);
                $('<strong>').text(value).appendTo($cell);
                $cell.appendTo($row);
            };

            addCell(label('pass', 'Pass'), result.title, 'pass');
            addCell(label('status', 'Status'), statusText, 'status');
            addCell(label('total', 'Total'), result.counted ? formatMs(result.totalMs) : label('notAvailable', 'N/A'), 'total');
            addCell(label('ttfb', 'TTFB'), result.counted ? formatMs(result.ttfb) : label('notAvailable', 'N/A'), 'ttfb');
            addCell(label('cache', 'Cache'), result.counted ? result.cacheStatus : label('notAvailable', 'N/A'), 'cache');
            addCell(label('memory', 'Memory'), result.counted && result.memoryPeak !== null ? formatBytes(result.memoryPeak) : label('notAvailable', 'N/A'), 'memory');
            addCell(label('size', 'Size'), result.counted ? formatBytes(result.size) : label('notAvailable', 'N/A'), 'size');

            $resultBody.append($row);
        }

        function fetchDiagnostics(runId, attempt) {
            if (!runId) {
                return $.Deferred().resolve(null).promise();
            }

            return $.ajax({
                url: config.ajaxUrl || window.ajaxurl,
                method: 'POST',
                dataType: 'json',
                data: {
                    action: 'wpopt_page_test_diagnostics',
                    nonce: config.nonce,
                    run_id: runId
                }
            }).then(function (response) {
                if (response && response.success && response.data && response.data.ready) {
                    return response.data.diagnostics || null;
                }

                if ((attempt || 0) < 4) {
                    return new Promise(function (resolve) {
                        window.setTimeout(resolve, 300);
                    }).then(function () {
                        return fetchDiagnostics(runId, (attempt || 0) + 1);
                    });
                }

                return null;
            }, function () {
                return null;
            });
        }

        function appendEmpty($target) {
            $('<p>')
                .addClass('wpopt-page-test-diagnostics-empty')
                .text(label('diagnosticsEmpty', 'No actionable warmup diagnostics were captured for this run.'))
                .appendTo($target);
        }

        function renderHookRows(items) {
            $diagnosticsHooks.empty();

            if (!items || !items.length) {
                appendEmpty($diagnosticsHooks);
                return;
            }

            items.forEach(function (item) {
                const $item = $('<article>').addClass('wpopt-page-test-diagnostic-row');
                const callbacks = Array.isArray(item.callbacks) ? item.callbacks.join(' | ') : '';
                const $meta = $('<div>').addClass('wpopt-page-test-diagnostic-meta');

                $('<strong>').text(item.hook || '').appendTo($item);
                $('<span>').text(label('time', 'Time') + ': ' + formatMs(Number(item.duration_ms || 0))).appendTo($meta);
                $('<span>').text(label('callbacks', 'Callbacks') + ': ' + formatNumber(item.callback_count || 0)).appendTo($meta);
                $meta.appendTo($item);

                if (callbacks) {
                    $('<small>').text(label('callbackSamples', 'Callback samples')).appendTo($item);
                    $('<code>').text(callbacks).appendTo($item);
                }

                $diagnosticsHooks.append($item);
            });
        }

        function renderSlowQueries(items) {
            $diagnosticsQueries.empty();

            if (!items || !items.length) {
                appendEmpty($diagnosticsQueries);
                return;
            }

            items.forEach(function (item) {
                const $item = $('<article>').addClass('wpopt-page-test-diagnostic-row');
                const $meta = $('<div>').addClass('wpopt-page-test-diagnostic-meta');

                $('<strong>').text(formatMs(Number(item.time_ms || 0))).appendTo($item);
                $('<small>').text(label('caller', 'Caller')).appendTo($item);
                $('<span>').text(item.caller || label('notAvailable', 'N/A')).appendTo($meta);
                $meta.appendTo($item);
                $('<small>').text(label('query', 'Query')).appendTo($item);
                $('<code>').text(item.sql || '').appendTo($item);
                $diagnosticsQueries.append($item);
            });
        }

        function renderDuplicateQueries(items) {
            $diagnosticsDuplicates.empty();

            if (!items || !items.length) {
                appendEmpty($diagnosticsDuplicates);
                return;
            }

            items.forEach(function (item) {
                const $item = $('<article>').addClass('wpopt-page-test-diagnostic-row');
                const $meta = $('<div>').addClass('wpopt-page-test-diagnostic-meta');

                $('<strong>').text(label('repeatedQueries', 'Repeated queries')).appendTo($item);
                $('<span>').text(label('count', 'Count') + ': ' + formatNumber(item.count || 0)).appendTo($meta);
                $('<span>').text(label('time', 'Time') + ': ' + formatMs(Number(item.time_ms || 0))).appendTo($meta);
                $meta.appendTo($item);
                $('<small>').text(label('query', 'Query')).appendTo($item);
                $('<code>').text(item.query || '').appendTo($item);
                $diagnosticsDuplicates.append($item);
            });
        }

        async function renderWarmupDiagnostics(runId) {
            $diagnostics.prop('hidden', false);
            $diagnosticsHooks.empty();
            $diagnosticsQueries.empty();
            $diagnosticsDuplicates.empty();

            const report = await fetchDiagnostics(runId, 0);

            if (!report) {
                renderHookRows([]);
                renderSlowQueries([]);
                renderDuplicateQueries([]);
                return;
            }

            renderHookRows(report.hooks || []);
            renderSlowQueries(report.slow_queries || []);
            renderDuplicateQueries(report.duplicate_queries || []);
        }

        $form.on('submit', async function (event) {
            event.preventDefault();

            if (testRunning) return;

            const url = normalizeUrl($input.val());

            if (!url) {
                setStatus(label('sameSiteError', 'Enter a valid URL from this WordPress site.'), 'error');
                return;
            }

            resetUi();
            setButtonRunning(true);

            try {
                setProgress(8);
                setStatus(label('preparing', 'Preparing signed test URL...'), 'running');
                const prepared = await prepareTestUrl(url);

                $results.prop('hidden', false);

                setProgress(28);
                setStatus(label('baseline', 'Measuring without WP Optimizer configuration...'), 'running');
                const baselineResult = await scanPage('disabled', $('.wpopt-page-test-step[data-step="disabled"] strong').text(), prepared.disabled_url, true, {cache: 'no-store'});
                appendResult(baselineResult);
                await pauseBetweenScans();

                setProgress(45);
                setStatus(label('activeEmpty', 'Scanning current WP Optimizer configuration without diagnostics...'), 'running');
                await scanPage('active_empty', '', prepared.url, false, {cache: 'no-store'});
                await pauseBetweenScans();

                setProgress(60);
                setStatus(label('warmup', 'Warming up current WP Optimizer configuration...'), 'running');
                await scanPage('warmup', '', prepared.warmup_url || prepared.url, false, {cache: 'no-store'});
                await pauseBetweenScans();
                setProgress(72);
                await renderWarmupDiagnostics(prepared.run_id);

                setProgress(84);
                setStatus(label('active', 'Measuring with current WP Optimizer configuration...'), 'running');
                const activeResult = await scanPage('active', $('.wpopt-page-test-step[data-step="active"] strong').text(), prepared.active_url || prepared.url, true, {cache: 'no-store'});
                appendResult(activeResult);
                updateComparisonMetrics(baselineResult, activeResult);

                setProgress(100);
                setStatus(label('complete', 'Test complete.'), 'success');
            }
            catch (error) {
                setStatus(error && error.message ? error.message : label('failed', 'The test could not be completed.'), 'error');
            }
            finally {
                setButtonRunning(false);
                window.setTimeout(function () {
                    if (!$button.hasClass('is-running')) {
                        setProgress(0);
                    }
                }, 700);
            }
        });
    }

    $(initPageTest);
})(jQuery);
