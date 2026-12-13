/*
 * Chunked, resumable uploads for the file browser (templates/files/browse.php).
 *
 * Each file: POST /api/uploads -> PUT chunks (8 MB, in order) -> POST .../complete.
 * A failed chunk is retried with back-off; the server says how much it has,
 * so a retry never sends bytes twice. Plain JavaScript: no build step.
 */
(function () {
    'use strict';

    var panel = document.getElementById('upload-panel');
    if (!panel || !window.fetch || !window.Blob) {
        return;
    }

    var api = panel.getAttribute('data-api');
    var max = parseInt(panel.getAttribute('data-max'), 10);
    var csrfMeta = document.querySelector('meta[name="csrf-token"]');
    var csrf = csrfMeta ? csrfMeta.getAttribute('content') : '';
    var list = document.getElementById('upload-list');
    var input = document.getElementById('upload-input');
    var dropzone = document.getElementById('dropzone');
    var queue = [];
    var busy = false;
    var uploadedAny = false;

    function call(method, url, body, contentType) {
        var headers = { 'X-CSRF-Token': csrf, 'Accept': 'application/json' };
        if (contentType) {
            headers['Content-Type'] = contentType;
        }
        return fetch(url, { method: method, body: body, headers: headers, credentials: 'same-origin' })
            .then(function (response) {
                return response.json().catch(function () { return {}; }).then(function (data) {
                    return { ok: response.ok, status: response.status, data: data };
                });
            });
    }

    function wait(ms) {
        return new Promise(function (resolve) { window.setTimeout(resolve, ms); });
    }

    function row(file) {
        var li = document.createElement('li');
        var name = document.createElement('span');
        var bar = document.createElement('progress');
        var status = document.createElement('span');
        name.textContent = file.name;
        bar.max = Math.max(file.size, 1);
        bar.value = 0;
        status.className = 'muted small';
        li.appendChild(name);
        li.appendChild(bar);
        li.appendChild(status);
        list.appendChild(li);
        return { bar: bar, status: status, li: li };
    }

    function sendChunks(file, id, chunk, offset, ui, attempt) {
        if (offset >= file.size) {
            return Promise.resolve();
        }
        var url = api + '/' + encodeURIComponent(id) + '?offset=' + offset;
        return call('PUT', url, file.slice(offset, offset + chunk), 'application/octet-stream')
            .then(function (result) {
                if (result.ok || (result.status === 409 && typeof result.data.received === 'number')) {
                    ui.bar.value = result.data.received;
                    return sendChunks(file, id, chunk, result.data.received, ui, 0);
                }
                throw new Error(result.data.error || panel.getAttribute('data-msg-failed'));
            }, function () {
                // Network trouble: retry the same chunk, waiting longer each time.
                if (attempt >= 5) {
                    throw new Error(panel.getAttribute('data-msg-failed'));
                }
                ui.status.textContent = '…';
                return wait(1000 * Math.pow(2, attempt)).then(function () {
                    return call('GET', api + '/' + encodeURIComponent(id)).then(function (result) {
                        var resume = result.ok ? result.data.received : offset;
                        return sendChunks(file, id, chunk, resume, ui, attempt + 1);
                    }, function () {
                        return sendChunks(file, id, chunk, offset, ui, attempt + 1);
                    });
                });
            });
    }

    function upload(file) {
        var ui = row(file);
        if (file.size > max) {
            ui.status.textContent = panel.getAttribute('data-msg-too-large');
            ui.li.className = 'upload--failed';
            return Promise.resolve();
        }
        var payload = JSON.stringify({
            space: panel.getAttribute('data-space'),
            parent: panel.getAttribute('data-parent'),
            name: file.name,
            size: file.size
        });
        return call('POST', api, payload, 'application/json')
            .then(function (start) {
                if (!start.ok) {
                    throw new Error(start.data.error || panel.getAttribute('data-msg-failed'));
                }
                var id = start.data.upload;
                return sendChunks(file, id, start.data.chunkBytes, start.data.received, ui, 0).then(function () {
                    return call('POST', api + '/' + encodeURIComponent(id) + '/complete');
                });
            })
            .then(function (done) {
                if (!done.ok) {
                    throw new Error(done.data.error || panel.getAttribute('data-msg-failed'));
                }
                ui.bar.value = ui.bar.max;
                ui.status.textContent = panel.getAttribute('data-msg-done');
                ui.li.className = 'upload--done';
                uploadedAny = true;
            })
            .catch(function (error) {
                ui.status.textContent = error.message;
                ui.li.className = 'upload--failed';
            });
    }

    function next() {
        if (busy) {
            return;
        }
        var file = queue.shift();
        if (!file) {
            if (uploadedAny && !list.querySelector('.upload--failed')) {
                window.location.reload();
            }
            return;
        }
        busy = true;
        upload(file).then(function () {
            busy = false;
            next();
        });
    }

    function add(files) {
        for (var i = 0; i < files.length; i++) {
            queue.push(files[i]);
        }
        next();
    }

    input.addEventListener('change', function () {
        add(input.files);
        input.value = '';
    });
    dropzone.addEventListener('dragover', function (event) {
        event.preventDefault();
        dropzone.classList.add('dropzone--over');
    });
    dropzone.addEventListener('dragleave', function () {
        dropzone.classList.remove('dropzone--over');
    });
    dropzone.addEventListener('drop', function (event) {
        event.preventDefault();
        dropzone.classList.remove('dropzone--over');
        add(event.dataTransfer.files);
    });
    window.addEventListener('beforeunload', function (event) {
        if (busy || queue.length > 0) {
            event.preventDefault();
            event.returnValue = '';
        }
    });
}());
