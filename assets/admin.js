/**
 * @author    sh1zen
 * @copyright Copyright (C) 2026.
 * @license   http://www.gnu.org/licenses/gpl.html GNU/GPL
 */

(function ($) {
    'use strict';

    function confirmAction(message, options) {
        if (!message) {
            return Promise.resolve(true);
        }

        if (window.wps && window.wps.ui && window.wps.ui.popup && typeof window.wps.ui.popup.confirm === 'function') {
            return window.wps.ui.popup.confirm(message, options || {});
        }

        return Promise.resolve(false);
    }

    function initDashboardKpiPopups() {
        document.addEventListener('click', function (event) {
            const card = event.target.closest('[data-wpopt-kpi-popup]');

            if (!card) {
                return;
            }

            event.preventDefault();

            if (!window.wps || !window.wps.ui || !window.wps.ui.popup || typeof window.wps.ui.popup.alert !== 'function') {
                return;
            }

            window.wps.ui.popup.alert(
                card.getAttribute('data-detail') || '',
                {
                    title: card.getAttribute('data-title') || ''
                }
            );
        });
    }

    function closeFaq($item) {
        const $question = $item.find('> .wps-faq-question-wrapper > .wpopt-faq-toggle');
        const $answer = $question.next('.wps-faq-answer');
        const answer = $answer.get(0);

        if (!answer || !$item.hasClass('is-open')) {
            return;
        }

        $item.removeClass('is-open');
        $question.attr('aria-expanded', 'false');
        $question.children('.wps-collapse-icon').removeClass('wps-collapse-icon-close');

        answer.style.height = answer.scrollHeight + 'px';
        answer.style.opacity = '1';

        requestAnimationFrame(function () {
            answer.style.height = '0px';
            answer.style.opacity = '0';
        });
    }

    function openFaq($item) {
        const $question = $item.find('> .wps-faq-question-wrapper > .wpopt-faq-toggle');
        const $answer = $question.next('.wps-faq-answer');
        const answer = $answer.get(0);

        if (!answer || $item.hasClass('is-open')) {
            return;
        }

        $item.addClass('is-open');
        $question.attr('aria-expanded', 'true');
        $question.children('.wps-collapse-icon').addClass('wps-collapse-icon-close');

        answer.style.display = 'block';
        answer.style.height = '0px';
        answer.style.opacity = '0';

        requestAnimationFrame(function () {
            answer.style.height = answer.scrollHeight + 'px';
            answer.style.opacity = '1';
        });
    }

    function initFaq() {
        $('.wpopt-faq-shell .wps-faq-item').each(function (index) {
            const $item = $(this);
            const $question = $item.find('> .wps-faq-question-wrapper > .wpopt-faq-toggle');
            const $answer = $question.next('.wps-faq-answer');
            const answerId = 'wpopt-faq-answer-' + index;

            $question.attr({
                role: 'button',
                tabindex: '0',
                'aria-expanded': 'false',
                'aria-controls': answerId
            });

            $answer.attr('id', answerId).css({
                display: 'none',
                height: '0px',
                opacity: 0
            });
        });
    }

    function initStaticCacheRules() {
        const selector = '[data-wpopt-static-rules-section]';

        if (!$(selector).length) {
            return;
        }

        function showToast(state, text) {
            if (window.wps && typeof window.wps.showToast === 'function') {
                window.wps.showToast(state, text);
            }
        }

        function runAction($section, action, formData, $trigger) {
            if (!action || $section.data('wpoptBusy')) {
                return;
            }

            confirmAction($trigger ? $trigger.data('confirm') : '', {danger: $trigger && $trigger.hasClass('button-link-delete')}).then(function (confirmed) {
                if (!confirmed) {
                    return;
                }

                $section.data('wpoptBusy', true).addClass('wps-loader');
                if ($trigger && $trigger.length) {
                    $trigger.prop('disabled', true).addClass('is-busy');
                }

                wps.ajaxHandler({
                    mod: 'cache',
                    modaction: action,
                    modnonce: wps.locale.get('wpopt_ajax_nonce', ''),
                    modform: formData || '',
                    callback: function (data, state) {
                        const success = state === 'success';
                        const text = data && data.text ? data.text : wps.locale.get(success ? 'success' : 'error', 'Request processed.');

                        if (data && data.html) {
                            $section.replaceWith(data.html);
                        }
                        else {
                            $section.removeClass('wps-loader').data('wpoptBusy', false);
                            if ($trigger && $trigger.length) {
                                $trigger.prop('disabled', false).removeClass('is-busy');
                            }
                        }

                        showToast(success ? 'success' : 'warning', text);
                    }
                });
            });
        }

        $(document)
            .on('submit', '[data-wpopt-static-rule-form]', function (event) {
                event.preventDefault();

                const $form = $(this);
                const $section = $form.closest(selector);
                const $submitter = $(event.originalEvent && event.originalEvent.submitter ? event.originalEvent.submitter : $form.find('[data-wpopt-static-action="add_static_rule"]').get(0));

                runAction($section, 'add_static_rule', $form.serialize(), $submitter);
            })
            .on('click', selector + ' [data-wpopt-static-action]', function (event) {
                const $trigger = $(this);
                const action = $trigger.data('wpoptStaticAction');

                if (action === 'add_static_rule') {
                    return;
                }

                event.preventDefault();
                runAction($trigger.closest(selector), action, '', $trigger);
            });
    }

    function initStaticConditionalTextareas() {
        syncStaticConditionalTextarea(
            '[data-wpopt-user-agent-exclusions-toggle]',
            '[data-wpopt-user-agent-patterns]'
        );
        syncStaticConditionalTextarea(
            '[data-wpopt-no-cache-cookies-toggle]',
            '[data-wpopt-no-cache-cookies-patterns]'
        );
    }

    function syncStaticConditionalTextarea(toggleSelector, patternsSelector) {
        const $toggle = $(toggleSelector);
        const $patterns = $(patternsSelector);

        if (!$toggle.length || !$patterns.length) {
            return;
        }

        function syncPatternsVisibility() {
            $patterns.toggleClass('is-hidden', !$toggle.is(':checked'));
        }

        syncPatternsVisibility();
        $(document).on('change', toggleSelector, syncPatternsVisibility);
    }

    function initCacheMultiselects() {
        const selector = '[data-wpopt-cache-multiselect]';

        if (!$(selector).length) {
            return;
        }

        function closeDropdowns(except) {
            $(selector).not(except || null).each(function () {
                const $dropdown = $(this);
                $dropdown.removeClass('is-open');
                $dropdown.find('.wps-multiselect__wrapper').slideUp(120);
            });
        }

        function syncDropdown(dropdown) {
            const $dropdown = $(dropdown);
            const inputName = $dropdown.data('inputName');
            const emptyLabel = $dropdown.data('emptyLabel') || 'No items selected';
            const selected = [];
            const selectedLabels = [];

            $dropdown.find('.wps-multiselect__element.is-selected').each(function () {
                const $item = $(this);
                selected.push(String($item.data('value')));
                selectedLabels.push(String($item.data('label') || $item.text()).trim());
            });

            $dropdown.find('[data-wpopt-cache-label]').text(selected.length ? selectedLabels.slice(0, 4).join(', ') : emptyLabel);
            $dropdown.find('> .wps-input__wrapper > input[type="hidden"]').first().val(selected.join(','));

            const $inputs = $dropdown.find('[data-wpopt-cache-inputs]').empty();
            if (!selected.length) {
                $('<input>', {
                    type: 'hidden',
                    name: inputName,
                    value: ''
                }).appendTo($inputs);
                return;
            }

            selected.forEach(function (value) {
                $('<input>', {
                    type: 'hidden',
                    name: inputName + '[]',
                    value: value
                }).appendTo($inputs);
            });
        }

        document.addEventListener('click', function (event) {
            const dropdown = event.target.closest(selector);

            if (!dropdown) {
                closeDropdowns();
                return;
            }

            event.preventDefault();
            event.stopPropagation();

            const $dropdown = $(dropdown);
            const item = event.target.closest('.wps-multiselect__element');

            if (item && dropdown.contains(item)) {
                $(item).toggleClass('is-selected');
                syncDropdown(dropdown);
                return;
            }

            if (event.target.closest('.wps-input__wrapper')) {
                const open = !$dropdown.hasClass('is-open');
                closeDropdowns(dropdown);
                $dropdown.toggleClass('is-open', open);
                $dropdown.find('.wps-multiselect__wrapper')[open ? 'slideDown' : 'slideUp'](120);
            }
        }, true);

        $(selector).each(function () {
            syncDropdown(this);
        });
    }

    $(function () {
        initDashboardKpiPopups();
        initFaq();
        initStaticCacheRules();
        initStaticConditionalTextareas();
        initCacheMultiselects();

        $('body')
            .on('click', '.wpopt-faq-shell .wpopt-faq-toggle', function (event) {
                event.preventDefault();
                event.stopPropagation();

                const $item = $(this).closest('.wps-faq-item');

                if ($item.hasClass('is-open')) {
                    closeFaq($item);
                }
                else {
                    openFaq($item);
                }
            })
            .on('keydown', '.wpopt-faq-shell .wpopt-faq-toggle', function (event) {
                if (event.key !== 'Enter' && event.key !== ' ') {
                    return;
                }

                event.preventDefault();
                $(this).trigger('click');
            })
            .on('transitionend', '.wpopt-faq-shell .wps-faq-answer', function (event) {
                if (event.originalEvent.propertyName !== 'height') {
                    return;
                }

                const $answer = $(this);
                const $item = $answer.closest('.wps-faq-item');

                if ($item.hasClass('is-open')) {
                    this.style.height = 'auto';
                }
                else {
                    this.style.display = 'none';
                }
            });
    });
})(jQuery);
