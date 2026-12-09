/**
 * @author    sh1zen
 * @copyright Copyright (C) 2026.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 */

(function () {
    'use strict';
    if (window.wpsUsedCssFallback) return;
    window.wpsUsedCssFallback = true;
    document.addEventListener('error', function (event) {
        var link = event.target;
        if (!link || link.tagName !== 'LINK' || !link.dataset.wpsOriginalHref) return;
        var original = link.dataset.wpsOriginalHref;
        delete link.dataset.wpsOriginalHref;
        delete link.dataset.wpsUsedCss;
        link.href = original;
    }, true);
})();
