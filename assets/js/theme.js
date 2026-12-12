/*
 * Theme selection. Loaded in <head> (not deferred) so the chosen theme is
 * applied before the page is drawn, without a flash of the wrong colors.
 *
 * The choice is kept in localStorage. "auto" (no data-theme attribute) follows
 * the browser's light/dark preference through CSS media queries.
 * Server-side, per-user theme preferences arrive with user accounts (phase 1).
 */
(function () {
    'use strict';

    var root = document.documentElement;
    var storageKey = 'kneppetelt.theme';
    var allowed = (root.getAttribute('data-themes') || '').split(' ').filter(Boolean);

    function stored() {
        try {
            return window.localStorage.getItem(storageKey) || '';
        } catch (e) {
            return '';
        }
    }

    function remember(id) {
        try {
            if (id === 'auto') {
                window.localStorage.removeItem(storageKey);
            } else {
                window.localStorage.setItem(storageKey, id);
            }
        } catch (e) {
            // Storage blocked: the choice lasts for this page only.
        }
    }

    function apply(id) {
        if (id && id !== 'auto' && allowed.indexOf(id) !== -1) {
            root.setAttribute('data-theme', id);
        } else {
            root.removeAttribute('data-theme');
        }
    }

    function current() {
        var choice = stored();
        return allowed.indexOf(choice) !== -1 ? choice : (root.getAttribute('data-theme-default') || 'auto');
    }

    apply(current());

    document.addEventListener('DOMContentLoaded', function () {
        var select = document.getElementById('theme-select');
        if (!select) {
            return;
        }
        select.value = current();
        select.addEventListener('change', function () {
            remember(select.value);
            apply(select.value);
        });
    });
}());
