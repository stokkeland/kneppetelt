/*
 * Small page behaviours. The Content-Security-Policy forbids inline scripts,
 * so behaviour is attached here through data- attributes:
 *
 *   <form data-confirm="Really disable this user?">  asks before submitting
 *   <button type="submit" data-confirm="...">        same, for one button of a form
 *   <button data-copy="#recovery-codes">              copies an element's text
 *   <button data-print>                                opens the print dialog
 *   .nav-toggle                                        opens the header menu on small screens
 */
(function () {
    'use strict';

    document.addEventListener('submit', function (event) {
        // A confirm on the clicked button wins over one on the form.
        var source = event.submitter && event.submitter.hasAttribute('data-confirm') ? event.submitter : event.target;
        var message = source && source.getAttribute ? source.getAttribute('data-confirm') : null;
        if (message && !window.confirm(message)) {
            event.preventDefault();
        }
    });

    // Show <time data-local> (rendered in UTC) in the browser's time zone.
    document.addEventListener('DOMContentLoaded', function () {
        if (!window.Intl || !Intl.DateTimeFormat) {
            return;
        }
        var format = new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeStyle: 'short' });
        var times = document.querySelectorAll('time[data-local]');
        for (var i = 0; i < times.length; i++) {
            var date = new Date(times[i].getAttribute('datetime'));
            if (!isNaN(date.getTime())) {
                times[i].title = times[i].textContent;
                times[i].textContent = format.format(date);
            }
        }
    });

    // Share form: show only the fields for the chosen mode (all fields show without JavaScript).
    document.addEventListener('DOMContentLoaded', function () {
        var form = document.querySelector('[data-mode-form]');
        if (!form) {
            return;
        }
        function update() {
            var checked = form.querySelector('input[name="mode"]:checked');
            var sections = form.querySelectorAll('[data-mode-section]');
            for (var i = 0; i < sections.length; i++) {
                sections[i].hidden = !checked || sections[i].getAttribute('data-mode-section') !== checked.value;
            }
        }
        form.addEventListener('change', update);
        update();
    });

    // Header menu on small screens. Without JavaScript the toggle stays hidden and the
    // menu simply wraps below the product name.
    document.addEventListener('DOMContentLoaded', function () {
        var toggle = document.querySelector('.nav-toggle');
        var header = document.querySelector('.site-header');
        if (!toggle || !header) {
            return;
        }
        toggle.hidden = false;
        header.classList.add('has-nav-toggle');
        toggle.addEventListener('click', function () {
            var open = toggle.getAttribute('aria-expanded') !== 'true';
            toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
            header.classList.toggle('is-open', open);
        });
        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && header.classList.contains('is-open')) {
                toggle.setAttribute('aria-expanded', 'false');
                header.classList.remove('is-open');
                toggle.focus();
            }
        });
    });

    document.addEventListener('click', function (event) {
        var button = event.target.closest ? event.target.closest('[data-copy], [data-print]') : null;
        if (!button) {
            return;
        }
        if (button.hasAttribute('data-print')) {
            window.print();
            return;
        }
        var source = document.querySelector(button.getAttribute('data-copy'));
        if (source && navigator.clipboard) {
            navigator.clipboard.writeText(source.innerText.trim()).then(function () {
                var original = button.textContent;
                button.textContent = button.getAttribute('data-copied') || original;
                window.setTimeout(function () { button.textContent = original; }, 2000);
            });
        }
    });
}());
