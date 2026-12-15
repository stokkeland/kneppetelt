/*
 * Suggests email addresses while typing. Any address can still be typed, and the
 * fields work as usual without JavaScript.
 *
 *   <input data-suggest="/app/suggest?for=staff">            one address
 *   <textarea data-suggest="/app/suggest?for=emails">        several: completes the one at the caret
 *
 * Arrow keys and Enter, or the mouse, choose; Escape closes.
 */
(function () {
    'use strict';

    var MIN_LENGTH = 2;
    var counter = 0;

    function attach(field) {
        var multiple = field.tagName === 'TEXTAREA';
        var list = document.createElement('ul');
        var active = -1;
        var latest = 0;
        var timer = null;

        counter++;
        list.id = 'suggest-' + counter;
        list.className = 'suggest-list';
        list.setAttribute('role', 'listbox');
        list.hidden = true;
        // On the page itself, so no card or table can clip it.
        document.body.appendChild(list);
        field.setAttribute('autocomplete', 'off');
        field.setAttribute('aria-autocomplete', 'list');
        field.setAttribute('aria-controls', list.id);

        // The text being typed, and where it is in the field.
        function current() {
            if (!multiple) {
                return { text: field.value.trim(), start: 0, end: field.value.length };
            }
            var caret = field.selectionStart;
            var before = field.value.slice(0, caret);
            var start = Math.max(before.lastIndexOf(','), before.lastIndexOf(';'), before.lastIndexOf('\n')) + 1;
            // Addresses may also be separated by spaces, but a name may contain one.
            var done = /^(?:\s*\S+@\S+\s+)*\s*/.exec(before.slice(start));
            start += done ? done[0].length : 0;
            var rest = /^[^\s,;]*/.exec(field.value.slice(caret));
            return { text: before.slice(start), start: start, end: caret + (rest ? rest[0].length : 0) };
        }

        function close() {
            latest++; // Answers still on their way are too late.
            window.clearTimeout(timer);
            list.hidden = true;
            active = -1;
            field.removeAttribute('aria-activedescendant');
        }

        function highlight(index) {
            active = index;
            for (var i = 0; i < list.children.length; i++) {
                list.children[i].setAttribute('aria-selected', i === index ? 'true' : 'false');
            }
            field.setAttribute('aria-activedescendant', list.children[index].id);
            list.children[index].scrollIntoView({ block: 'nearest' });
        }

        function choose(email) {
            var at = current();
            if (multiple) {
                var after = field.value.slice(at.end).replace(/^[\s,;]+/, '');
                var head = field.value.slice(0, at.start) + email + ', ';
                field.value = head + after;
                field.setSelectionRange(head.length, head.length);
            } else {
                field.value = email;
            }
            close();
            field.focus();
        }

        function show(matches) {
            list.textContent = '';
            matches.forEach(function (match, i) {
                var option = document.createElement('li');
                option.id = list.id + '-' + i;
                option.setAttribute('role', 'option');
                option.setAttribute('aria-selected', 'false');
                option.setAttribute('data-email', match.email);
                if (match.name) {
                    var name = document.createElement('strong');
                    name.textContent = match.name;
                    option.appendChild(name);
                    option.appendChild(document.createTextNode(' '));
                }
                var address = document.createElement('span');
                address.textContent = match.email;
                option.appendChild(address);
                list.appendChild(option);
            });
            var box = field.getBoundingClientRect();
            list.style.left = (box.left + window.scrollX) + 'px';
            list.style.top = (box.bottom + window.scrollY) + 'px';
            list.style.minWidth = Math.min(box.width, 480) + 'px';
            active = -1;
            list.hidden = false;
        }

        function look() {
            var text = current().text;
            if (text.length < MIN_LENGTH) {
                close();
                return;
            }
            var request = ++latest;
            fetch(field.getAttribute('data-suggest') + '&q=' + encodeURIComponent(text), { credentials: 'same-origin' })
                .then(function (response) { return response.ok ? response.json() : { matches: [] }; })
                .then(function (data) {
                    if (request !== latest) {
                        return;
                    }
                    var matches = (data.matches || []).filter(function (m) { return m.email !== text.toLowerCase(); });
                    if (matches.length === 0 || document.activeElement !== field) {
                        close();
                    } else {
                        show(matches);
                    }
                })
                .catch(close);
        }

        field.addEventListener('input', function () {
            window.clearTimeout(timer);
            timer = window.setTimeout(look, 150);
        });
        field.addEventListener('keydown', function (event) {
            if (list.hidden) {
                return;
            }
            var count = list.children.length;
            if (event.key === 'ArrowDown') {
                highlight((active + 1) % count);
            } else if (event.key === 'ArrowUp') {
                highlight(active <= 0 ? count - 1 : active - 1);
            } else if (event.key === 'Enter' && active >= 0) {
                choose(list.children[active].getAttribute('data-email'));
            } else if (event.key === 'Escape') {
                close();
            } else {
                return;
            }
            event.preventDefault();
        });
        field.addEventListener('blur', close);
        // mousedown, not click: the field would lose focus first and close the list.
        list.addEventListener('mousedown', function (event) {
            var option = event.target.closest('li');
            event.preventDefault();
            if (option) {
                choose(option.getAttribute('data-email'));
            }
        });
        window.addEventListener('resize', close);
    }

    document.addEventListener('DOMContentLoaded', function () {
        var fields = document.querySelectorAll('[data-suggest]');
        for (var i = 0; i < fields.length; i++) {
            attach(fields[i]);
        }
    });
}());
