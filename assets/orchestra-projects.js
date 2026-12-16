/*
 * The project form: the end date cannot be before the start date, and while it is empty (or
 * earlier) it takes the start date, so that its date picker opens in the month of the project
 * instead of today's. Everything also works without this script; the server checks the dates.
 *
 * The project list (`data-orchestra-projects-equal`): every card is as high as the tallest one with
 * its sections closed, so an opened section only makes its own card grow. Without this script, the
 * cards of a row are equally high.
 */
(function () {
    'use strict';

    function follow(start, end) {
        end.min = start.value;
        if (start.value !== '' && (end.value === '' || end.value < start.value)) {
            end.value = start.value;
            // Counts as a change for orchestra-core's question about unsaved changes.
            end.dispatchEvent(new Event('orchestra:change', { bubbles: true }));
        }
    }

    document.querySelectorAll('[data-orchestra-projects-date="start"]').forEach(function (start) {
        var end = start.form && start.form.querySelector('[data-orchestra-projects-date="end"]');
        if (end) {
            start.addEventListener('change', function () {
                follow(start, end);
            });
        }
    });

    function equalize(list) {
        // The sections opened by the user are closed while measuring and opened again before the
        // browser paints, so nothing flickers.
        var open = Array.prototype.slice.call(list.querySelectorAll('details[open]'));
        open.forEach(function (details) {
            details.open = false;
        });
        list.style.setProperty('--orchestra-projects-card-height', '0px');
        var height = 0;
        Array.prototype.forEach.call(list.children, function (card) {
            height = Math.max(height, card.getBoundingClientRect().height);
        });
        list.style.setProperty('--orchestra-projects-card-height', Math.ceil(height) + 'px');
        open.forEach(function (details) {
            details.open = true;
        });
    }

    document.querySelectorAll('[data-orchestra-projects-equal]').forEach(function (list) {
        list.classList.add('orchestra-projects-cards--equal');
        equalize(list);
        if (document.fonts) {
            document.fonts.ready.then(function () {
                equalize(list);
            });
        }
        // A new width wraps the text differently. Only the width counts: the heights set here
        // change the height of the list, which must not start the next measurement.
        if (window.ResizeObserver) {
            var width = list.getBoundingClientRect().width;
            new ResizeObserver(function () {
                var current = list.getBoundingClientRect().width;
                if (current !== width) {
                    width = current;
                    equalize(list);
                }
            }).observe(list);
        }
    });
})();
