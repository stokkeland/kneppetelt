/*
 * Theme selection. Loaded in <head> (not deferred) so the chosen theme is
 * applied before the page is drawn, without a flash of the wrong colors.
 *
 * - Signed-in users: the choice is saved on the server (data-theme-user) and
 *   follows them to other browsers.
 * - Visitors: the choice is kept in localStorage.
 * "auto" (no data-theme attribute) follows the browser's light/dark preference.
 */
(function () {
    'use strict';

    var root = document.documentElement;
    var storageKey = 'kneppetelt.theme';
    var allowed = (root.getAttribute('data-themes') || '').split(' ').filter(Boolean);
    var userTheme = root.getAttribute('data-theme-user');
    var saveUrl = root.getAttribute('data-theme-save');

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
        if (userTheme !== null) {
            return allowed.indexOf(userTheme) !== -1 ? userTheme : 'auto';
        }
        var choice = stored();
        return allowed.indexOf(choice) !== -1 ? choice : (root.getAttribute('data-theme-default') || 'auto');
    }

    function saveOnServer(id) {
        var meta = document.querySelector('meta[name="csrf-token"]');
        if (!saveUrl || !meta || !window.fetch) {
            return;
        }
        var body = new URLSearchParams();
        body.append('theme', id === 'auto' ? '' : id);
        body.append('_csrf', meta.getAttribute('content') || '');
        window.fetch(saveUrl, { method: 'POST', body: body, credentials: 'same-origin' });
    }

    apply(current());

    document.addEventListener('DOMContentLoaded', function () {
        var select = document.getElementById('theme-select');
        if (!select) {
            return;
        }
        select.value = current();
        select.addEventListener('change', function () {
            if (userTheme !== null) {
                userTheme = select.value;
                saveOnServer(select.value);
            } else {
                remember(select.value);
            }
            apply(select.value);
        });
    });
}());
