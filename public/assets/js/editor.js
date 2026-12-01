/* pdocu — Toast UI Editor integration
 *  - Markdown / WYSIWYG toggle (remembered per browser)
 *  - paste / drop images  → uploaded to <folder>/_media via /api/media
 *  - paste rich HTML in Markdown mode → converted to Markdown
 *  - embedded data: images (e.g. pasted from Word/web) uploaded on save
 *  - edit lock renewal + release, unsaved-changes warning
 */
(function () {
    'use strict';
    var el = document.getElementById('editor');
    if (!el || !window.toastui) { return; }

    var form = document.getElementById('edit-form');
    var textarea = document.getElementById('content');
    var ds = el.dataset;
    var readonly = ds.readonly === '1';
    var langMap = { de: 'de-DE', fr: 'fr-FR', en: 'en-US' };
    var MODE_KEY = 'pdocu.editMode';
    var mode = 'markdown';
    try { mode = localStorage.getItem(MODE_KEY) || 'markdown'; } catch (e) { /* storage unavailable */ }
    // follows the page's resolved scheme (theme / reader choice / OS)
    var dark = document.documentElement.getAttribute('data-scheme') === 'dark';

    function upload(blob, name, kind) {
        var fd = new FormData();
        fd.append('file', blob, name || blob.name || 'image.png');
        fd.append('page', ds.page);
        fd.append('_csrf', ds.csrf);
        if (kind) { fd.append('kind', kind); }
        return fetch(ds.uploadUrl, {
            method: 'POST', body: fd, credentials: 'same-origin',
            headers: { 'X-CSRF-Token': ds.csrf, 'Accept': 'application/json' }
        }).then(function (r) {
            return r.json().then(function (j) {
                if (!r.ok) { throw new Error(j.error || r.statusText); }
                return j;
            });
        });
    }

    var editor = new toastui.Editor({
        el: el,
        height: 'calc(100vh - 330px)',
        minHeight: '400px',
        initialEditType: mode === 'wysiwyg' ? 'wysiwyg' : 'markdown',
        previewStyle: window.innerWidth > 1100 ? 'vertical' : 'tab',
        initialValue: textarea.value,
        language: langMap[ds.lang] || 'en-US',
        usageStatistics: false,
        theme: dark ? 'dark' : 'light',
        autofocus: false,
        hooks: {
            addImageBlobHook: function (blob, callback) {
                var name = blob.name && blob.name !== 'image.png' ? blob.name : 'pasted-' + Date.now() + '.png';
                upload(blob, name).then(function (j) {
                    callback(j.url, (blob.name || 'image').replace(/\.[a-z0-9]+$/i, ''));
                }).catch(function (err) {
                    alert(ds.msgUploadFailed + ': ' + err.message);
                });
                return false;
            }
        }
    });

    // --- draw.io diagrams ------------------------------------------------------------------
    // Saved as PNG with the diagram embedded (draw.io "xmlpng"): shown like any image, and
    // opened again for editing from the toolbar button (diagrams of this page are listed).
    var DRAWIO_RE = /\(([^()\s]*drawio-[0-9a-f]{8}\.png)\)/g;
    function blobToDataUrl(blob) {
        return new Promise(function (resolve, reject) {
            var r = new FileReader();
            r.onload = function () { resolve(r.result); };
            r.onerror = reject;
            r.readAsDataURL(blob);
        });
    }
    function openDrawio(existing) {
        var base = ds.drawio.replace(/\/+$/, '');
        var origin;
        try { origin = new URL(base).origin; } catch (e) { return; }
        var overlay = document.createElement('div');
        overlay.className = 'drawio-overlay';
        var frame = document.createElement('iframe');
        frame.className = 'drawio-frame';
        frame.title = ds.msgDiagram;
        frame.src = base + '/?embed=1&proto=json&spin=1&saveAndExit=1&noSaveBtn=1&libraries=1&lang=' + encodeURIComponent(ds.lang || 'en')
            + (dark ? '&ui=dark' : '');
        overlay.appendChild(frame);
        document.body.appendChild(overlay);
        var exitAfterSave = false;
        function post(msg) { frame.contentWindow.postMessage(JSON.stringify(msg), origin); }
        function close() {
            window.removeEventListener('message', onMessage);
            overlay.remove();
            editor.focus();
        }
        function onMessage(e) {
            if (e.origin !== origin || e.source !== frame.contentWindow || typeof e.data !== 'string') { return; }
            var msg;
            try { msg = JSON.parse(e.data); } catch (err) { return; }
            if (msg.event === 'init') {
                if (!existing) { post({ action: 'load', xml: '', autosave: 0 }); return; }
                fetch(existing, { credentials: 'same-origin' })
                    .then(function (r) { if (!r.ok) { throw new Error(r.statusText); } return r.blob(); })
                    .then(blobToDataUrl)
                    .then(function (d) { post({ action: 'load', xmlpng: d, autosave: 0 }); })
                    .catch(function () { post({ action: 'load', xml: '', autosave: 0 }); });
            } else if (msg.event === 'save') {
                exitAfterSave = !!msg.exit;
                post({ action: 'export', format: 'xmlpng', spinKey: 'saving' });
            } else if (msg.event === 'export') {
                var blob = dataUriToBlob(msg.data);
                if (!blob) { return; }
                upload(blob, 'diagram.drawio.png').then(function (j) {
                    var md = editor.getMarkdown();
                    if (existing && md.indexOf(existing) >= 0) {
                        editor.setMarkdown(md.split(existing).join(j.url), false);
                    } else {
                        editor.insertText('![' + ds.msgDiagram + '](' + j.url + ')');
                    }
                    existing = j.url;
                    dirty = true;
                    if (exitAfterSave) { close(); } else { post({ action: 'status', modified: false }); }
                }).catch(function (err) { alert(ds.msgUploadFailed + ': ' + err.message); });
            } else if (msg.event === 'exit') {
                close();
            }
        }
        window.addEventListener('message', onMessage);
    }
    function diagramMenu(button) {
        var found = [];
        var md = editor.getMarkdown(), m;
        DRAWIO_RE.lastIndex = 0;
        while ((m = DRAWIO_RE.exec(md)) !== null) {
            if (found.indexOf(m[1]) < 0) { found.push(m[1]); }
        }
        if (!found.length) { openDrawio(null); return; }
        var old = document.querySelector('.drawio-menu');
        if (old) { old.remove(); return; }
        var menu = document.createElement('div');
        menu.className = 'drawio-menu';
        var add = function (label, url, img) {
            var b = document.createElement('button');
            b.type = 'button';
            if (img) {
                var i = document.createElement('img');
                i.src = url;
                i.alt = '';
                b.appendChild(i);
            }
            b.appendChild(document.createTextNode(label));
            b.addEventListener('click', function () { menu.remove(); openDrawio(url); });
            menu.appendChild(b);
        };
        add('+ ' + ds.msgDiagramNew, null, false);
        found.forEach(function (u, i) { add(ds.msgDiagramEdit + ' ' + (i + 1), u, true); });
        var r = button.getBoundingClientRect();
        menu.style.top = (r.bottom + window.scrollY + 4) + 'px';
        menu.style.left = Math.max(8, r.left + window.scrollX - 120) + 'px';
        document.body.appendChild(menu);
        setTimeout(function () {
            document.addEventListener('click', function off(e) {
                if (!menu.contains(e.target)) { menu.remove(); document.removeEventListener('click', off); }
            });
        }, 0);
    }
    if (ds.drawio && !readonly) {
        var dbtn = document.createElement('button');
        dbtn.type = 'button';
        dbtn.className = 'toastui-editor-toolbar-icons pdocu-drawio-btn';
        dbtn.setAttribute('aria-label', ds.msgDiagram);
        dbtn.title = ds.msgDiagram;
        dbtn.textContent = '◇';
        dbtn.addEventListener('click', function (e) { e.preventDefault(); diagramMenu(dbtn); });
        try {
            editor.insertToolbarItem({ groupIndex: 3, itemIndex: 3 }, { name: 'drawio', tooltip: ds.msgDiagram, el: dbtn });
        } catch (err) { /* older editor: no toolbar API */ }
    }

    editor.on('changeMode', function (m) {
        try { localStorage.setItem(MODE_KEY, m); } catch (e) { /* ignore */ }
    });

    var dirty = false;
    editor.on('change', function () { dirty = true; });
    form.querySelectorAll('input, select').forEach(function (i) {
        i.addEventListener('change', function () { dirty = true; });
    });

    // --- Attachments -------------------------------------------------------------
    var att = document.getElementById('attachments');
    if (att) {
        var adt = att.dataset;
        var list = att.querySelector('[data-att-list]');
        var input = att.querySelector('[data-att-input]');
        var drop = att.querySelector('[data-att-drop]');
        var types = (adt.types || '').split(',').filter(Boolean);
        var max = parseInt(adt.max, 10) || 0;

        var countEl = att.querySelector('[data-att-count]');
        function updateCount() {
            var n = list.querySelectorAll('li[data-att-row]:not(.att-removed)').length;
            countEl.textContent = n;
            list.hidden = list.children.length === 0;
        }
        function fmtSize(b) {
            var u = ['B', 'KB', 'MB', 'GB'], i = 0;
            while (b >= 1024 && i < 3) { b /= 1024; i++; }
            return (i === 0 ? b : b.toFixed(b < 10 ? 1 : 0)) + ' ' + u[i];
        }
        function el(tag, cls, text) {
            var e = document.createElement(tag);
            if (cls) { e.className = cls; }
            if (text !== undefined) { e.textContent = text; }
            return e;
        }
        function button(attr, title, iconFrom) {
            var b = el('button', 'btn small');
            b.type = 'button';
            b.setAttribute(attr, '');
            b.title = title;
            // icon markup rendered by the server (<template data-icon=…>)
            var tpl = att.querySelector('template[data-icon="' + attr + '"]');
            b.innerHTML = tpl ? tpl.innerHTML : iconFrom;
            return b;
        }
        function extOf(name) { var m = /\.([a-z0-9]+)$/i.exec(name); return m ? m[1].toLowerCase() : ''; }

        function addRow(file) {
            var ext = extOf(file.name);
            var li = el('li', 'att-row-pending');
            li.setAttribute('data-att-row', '');
            li.appendChild(el('span', 'att-type att-' + ext, ext.toUpperCase().slice(0, 4))).setAttribute('aria-hidden', 'true');
            var main = el('span', 'att-main');
            var nameInput = el('input');
            nameInput.type = 'text';
            nameInput.maxLength = 200;
            nameInput.value = file.name;
            nameInput.disabled = true;               // not submitted until the upload succeeded
            var meta = el('span', 'att-meta', fmtSize(file.size) + ' · ' + ds.msgUploading);
            main.appendChild(nameInput);
            main.appendChild(meta);
            li.appendChild(main);
            list.appendChild(li);
            updateCount();
            return { li: li, name: nameInput, meta: meta };
        }

        function uploadFiles(files) {
            Array.prototype.forEach.call(files, function (file) {
                var row = addRow(file);
                var ext = extOf(file.name);
                var fail = function (msg) {
                    row.li.className = 'att-row-error';
                    row.meta.textContent = file.name + ': ' + msg;
                    var x = button('data-att-remove', adt.msgRemove, '×');
                    var actions = el('span', 'att-row-actions');
                    actions.appendChild(x);
                    row.li.appendChild(actions);
                };
                if (types.length && types.indexOf(ext) < 0) { fail(adt.msgType + ' (.' + (ext || '?') + ')'); return; }
                if (max && file.size > max) { fail(adt.msgTooLarge); return; }
                upload(file, file.name, 'attachment').then(function (j) {
                    row.li.className = '';
                    row.li.setAttribute('data-url', j.url);
                    var hidden = el('input');
                    hidden.type = 'hidden';
                    hidden.name = 'att_file[]';
                    hidden.value = j.file;
                    row.li.insertBefore(hidden, row.li.children[1]);
                    row.name.name = 'att_name[]';
                    row.name.disabled = false;
                    row.meta.textContent = j.file + ' · ' + fmtSize(j.size);
                    var actions = el('span', 'att-row-actions');
                    actions.appendChild(button('data-att-insert', adt.msgInsert, '↗'));
                    actions.appendChild(button('data-att-remove', adt.msgRemove, '×'));
                    row.li.appendChild(actions);
                    dirty = true;
                    updateCount();
                }).catch(function (err) { fail(err.message); });
            });
        }

        if (input) {
            input.addEventListener('change', function () { uploadFiles(input.files); input.value = ''; });
        }
        if (drop) {
            ['dragenter', 'dragover'].forEach(function (t) {
                drop.addEventListener(t, function (e) { e.preventDefault(); drop.classList.add('over'); });
            });
            ['dragleave', 'drop'].forEach(function (t) {
                drop.addEventListener(t, function () { drop.classList.remove('over'); });
            });
            drop.addEventListener('drop', function (e) {
                e.preventDefault();
                if (e.dataTransfer && e.dataTransfer.files.length) { uploadFiles(e.dataTransfer.files); }
            });
        }

        list.addEventListener('click', function (e) {
            var b = e.target.closest('button');
            if (!b) { return; }
            var li = b.closest('li');
            if (b.hasAttribute('data-att-insert')) {
                var label = li.querySelector('input[type=text]').value || 'file';
                editor.insertText('[' + label.replace(/[\[\]]/g, '') + '](' + li.getAttribute('data-url') + ')');
                editor.focus();
            } else if (b.hasAttribute('data-att-remove')) {
                if (!li.querySelector('input[name="att_file[]"]')) { li.remove(); updateCount(); return; }
                // removed rows are not submitted; the file itself stays (older revisions may use it)
                var removed = li.classList.toggle('att-removed');
                li.querySelectorAll('input').forEach(function (i) { i.disabled = removed; });
                b.title = removed ? adt.msgUndo : adt.msgRemove;
                dirty = true;
                updateCount();
            }
        });
        list.addEventListener('input', function () { dirty = true; });
        if (readonly) { att.querySelectorAll('input, button').forEach(function (i) { i.disabled = true; }); }
    }

    // --- Rich HTML paste while in Markdown mode -------------------------------
    var helper = null;
    function htmlToMarkdown(html) {
        if (!helper) {
            var div = document.createElement('div');
            div.style.display = 'none';
            document.body.appendChild(div);
            helper = new toastui.Editor({ el: div, initialEditType: 'wysiwyg', usageStatistics: false, height: '100px' });
        }
        helper.setHTML(html, false);
        return helper.getMarkdown();
    }
    el.addEventListener('paste', function (e) {
        if (!editor.isMarkdownMode() || !e.clipboardData) { return; }
        var cd = e.clipboardData;
        var hasFile = Array.prototype.some.call(cd.items || [], function (it) { return it.kind === 'file'; });
        if (hasFile) { return; } // images are handled by addImageBlobHook
        var html = cd.getData('text/html');
        if (!html || !/<(b|strong|i|em|a|h[1-6]|ul|ol|li|table|img|pre|code|blockquote|p|br)[\s>]/i.test(html)) { return; }
        e.preventDefault();
        e.stopPropagation();
        var md = htmlToMarkdown(html).trim();
        editor.insertText(md);
    }, true);

    // --- Upload embedded data: images on save --------------------------------
    function dataUriToBlob(uri) {
        var m = /^data:([^;,]+);base64,(.*)$/.exec(uri);
        if (!m) { return null; }
        var bin = atob(m[2]);
        var arr = new Uint8Array(bin.length);
        for (var i = 0; i < bin.length; i++) { arr[i] = bin.charCodeAt(i); }
        return new Blob([arr], { type: m[1] });
    }
    function uploadDataImages(md) {
        var re = /data:image\/(png|jpe?g|gif|webp);base64,[A-Za-z0-9+/=]+/g;
        var found = md.match(re);
        if (!found) { return Promise.resolve(md); }
        var unique = Array.from(new Set(found));
        return Promise.all(unique.map(function (uri, i) {
            var blob = dataUriToBlob(uri);
            var ext = blob.type.split('/')[1].replace('jpeg', 'jpg');
            return upload(blob, 'embedded-' + Date.now() + '-' + i + '.' + ext).then(function (j) {
                md = md.split(uri).join(j.url);
            });
        })).then(function () { return md; });
    }

    var submitting = false;
    form.addEventListener('submit', function (e) {
        if (submitting) { return; }
        e.preventDefault();
        var btn = form.querySelector('button[type=submit]');
        btn.disabled = true;
        var orig = btn.textContent;
        btn.textContent = ds.msgUploading;
        uploadDataImages(editor.getMarkdown()).then(function (md) {
            textarea.value = md;
            submitting = true;
            dirty = false;
            form.submit();
        }).catch(function (err) {
            alert(ds.msgUploadFailed + ': ' + err.message);
            btn.disabled = false;
            btn.textContent = orig;
        });
    });

    // --- Edit lock -----------------------------------------------------------
    var lockBanner = document.getElementById('lock-lost');
    function renew() {
        fetch(ds.lockUrl, {
            method: 'POST', credentials: 'same-origin',
            headers: { 'X-CSRF-Token': ds.csrf, 'Accept': 'application/json' }
        }).then(function (r) {
            return r.json().then(function (j) {
                if (!r.ok || !j.ok) {
                    lockBanner.hidden = false;
                    lockBanner.textContent = '🔒 ' + ds.msgLockLost.replace('{user}', (j.lock && j.lock.user) || '?');
                } else {
                    lockBanner.hidden = true;
                }
            });
        }).catch(function () { /* offline: retry next tick */ });
    }
    if (!readonly) {
        setInterval(renew, Math.max(30, parseInt(ds.renew, 10) || 120) * 1000);
    }

    function releaseLock() {
        if (readonly || submitting || !navigator.sendBeacon) { return; }
        var fd = new FormData();
        fd.append('_csrf', ds.csrf);
        navigator.sendBeacon(ds.unlockUrl, fd);
    }
    window.addEventListener('beforeunload', function (e) {
        if (dirty && !submitting) {
            e.preventDefault();
            e.returnValue = ds.msgUnsaved;
            return ds.msgUnsaved;
        }
    });
    window.addEventListener('pagehide', releaseLock);

    if (readonly) {
        form.querySelectorAll('input, select, textarea, button[type=submit]').forEach(function (i) { i.disabled = true; });
    }
})();
