/**
 * @author    sh1zen
 * @copyright Copyright (C) 2026.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 */

(function () {
    'use strict';

    document.addEventListener('DOMContentLoaded', function () {
        const config = window.wpoptDeactivationFeedback || {};
        const dialog = document.querySelector('[data-wpopt-deactivation-dialog]');
        const pluginRow = Array.prototype.find.call(
            document.querySelectorAll('tr[data-plugin]'),
            function (row) {
                return row.getAttribute('data-plugin') === config.pluginFile;
            }
        );
        const deactivateLink = pluginRow ? pluginRow.querySelector('.deactivate a') : null;

        if (!dialog || !deactivateLink) {
            return;
        }

        const form = dialog.querySelector('[data-wpopt-deactivation-form]');
        const closeButton = dialog.querySelector('[data-wpopt-deactivation-close]');
        const skipButton = dialog.querySelector('[data-wpopt-deactivation-skip]');
        const submitButton = form.querySelector('[type="submit"]');
        const infoButton = form.querySelector('[data-wpopt-deactivation-info]');
        const sharing = form.querySelector('[data-wpopt-deactivation-sharing]');
        const applyButton = sharing.querySelector('[data-wpopt-deactivation-apply]');
        const versionsCheckbox = sharing.querySelector('[data-wpopt-share-versions]');
        const durationCheckbox = sharing.querySelector('[data-wpopt-share-duration]');
        const errorMessage = form.querySelector('[data-wpopt-deactivation-error]');
        const deactivationUrl = deactivateLink.href;
        let shareVersions = versionsCheckbox.defaultChecked;
        let shareDuration = Boolean(durationCheckbox && durationCheckbox.defaultChecked);
        let submitting = false;

        function updateSubmit() {
            submitButton.disabled = submitting || !sharing.hidden || !form.querySelector('[name="reason"]:checked');
        }

        function setSharingOpen(open) {
            sharing.hidden = !open;
            infoButton.setAttribute('aria-expanded', String(open));
            if (open) {
                versionsCheckbox.checked = shareVersions;
                if (durationCheckbox) {
                    durationCheckbox.checked = shareDuration;
                }
                versionsCheckbox.focus();
            } else {
                infoButton.focus();
            }
            updateSubmit();
        }

        function openDialog() {
            dialog.hidden = false;
            document.body.classList.add('wpopt-deactivation-dialog-open');
            closeButton.focus();
        }

        function closeDialog() {
            if (!sharing.hidden) {
                setSharingOpen(false);
            }
            dialog.hidden = true;
            document.body.classList.remove('wpopt-deactivation-dialog-open');
            deactivateLink.focus();
        }

        deactivateLink.addEventListener('click', function (event) {
            event.preventDefault();
            openDialog();
        });

        closeButton.addEventListener('click', closeDialog);
        skipButton.addEventListener('click', function () {
            window.location.assign(deactivationUrl);
        });

        infoButton.addEventListener('click', function () {
            setSharingOpen(sharing.hidden);
        });
        applyButton.addEventListener('click', function () {
            shareVersions = versionsCheckbox.checked;
            shareDuration = Boolean(durationCheckbox && durationCheckbox.checked);
            setSharingOpen(false);
        });

        form.addEventListener('change', function (event) {
            if (event.target.name !== 'reason') {
                return;
            }

            updateSubmit();
        });

        form.addEventListener('submit', function (event) {
            event.preventDefault();

            if (submitButton.disabled || !form.reportValidity()) {
                return;
            }

            submitting = true;
            updateSubmit();
            errorMessage.hidden = true;
            const data = new FormData(form);
            data.append('action', 'wpopt_submit_deactivation_feedback');
            data.append('nonce', config.nonce || '');
            data.append('share_versions', shareVersions ? '1' : '0');
            data.append('share_duration', shareDuration ? '1' : '0');

            fetch(config.ajaxUrl, {
                method: 'POST',
                credentials: 'same-origin',
                body: data
            }).then(function (response) {
                return response.json();
            }).then(function (response) {
                if (!response.success || !response.data || !response.data.token) {
                    throw new Error('Missing feedback confirmation');
                }
                const url = new URL(deactivationUrl);
                url.searchParams.set('wpopt_feedback', response.data.token);
                window.location.assign(url.href);
            }).catch(function () {
                submitting = false;
                errorMessage.hidden = false;
                updateSubmit();
            });
        });

        dialog.addEventListener('click', function (event) {
            if (event.target === dialog) {
                closeDialog();
            }
        });

        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && !dialog.hidden) {
                if (sharing.hidden) {
                    closeDialog();
                } else {
                    setSharingOpen(false);
                }
            }
        });
    });
})();
