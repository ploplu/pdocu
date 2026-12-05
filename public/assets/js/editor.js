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

    // set by the image gallery below: reloads it after an upload
    var refreshGallery = function () {};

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
                    refreshGallery();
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
                    refreshGallery();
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

    // --- Settings / images tabs right of the editor (wide screens) -----------------
    var side = form.querySelector('[data-edit-side]');
    if (side) {
        var TKEY = 'pdocu.editSideTab';
        var showTab = function (name) {
            side.setAttribute('data-tab', name);
            side.querySelectorAll('[data-side-tab]').forEach(function (b) {
                b.setAttribute('aria-selected', b.getAttribute('data-side-tab') === name ? 'true' : 'false');
            });
        };
        var stored = 'meta';
        try { stored = localStorage.getItem(TKEY) || 'meta'; } catch (e) { /* storage unavailable */ }
        showTab(location.hash === '#gallery' || stored === 'images' ? 'images' : 'meta');
        side.querySelectorAll('[data-side-tab]').forEach(function (b) {
            b.addEventListener('click', function () {
                var name = b.getAttribute('data-side-tab');
                showTab(name);
                try { localStorage.setItem(TKEY, name); } catch (e) { /* ignore */ }
            });
        });
    }

    // --- Image gallery ---------------------------------------------------------
    // The images of the folder's _media/: which are in the text, which other pages use them;
    // insert, change the alt text, replace, remove from the text, delete unused files, upload.
    var gal = document.getElementById('images');
    if (gal && gal.getAttribute('data-list-url')) {
        (function () {
            var g = gal.dataset;
            var grid = gal.querySelector('[data-gal-grid]');
            var emptyEl = gal.querySelector('[data-gal-empty]');
            var countEl = gal.querySelector('[data-gal-count]');
            var upIn = gal.querySelector('[data-gal-upload]');
            var repIn = gal.querySelector('[data-gal-replace]');
            var FKEY = 'pdocu.galleryFilter';
            var filter = 'all';
            try { filter = localStorage.getItem(FKEY) || 'all'; } catch (e) { /* storage unavailable */ }
            var images = [];
            var replacing = null;

            function reEsc(s) { return s.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'); }
            // any URL form of the file: "/base/media/folder/_media/x.png", "_media/x.png", "./_media/x.png"
            function urlRe(img) { return '[^\\s()<>"\']*_media/' + reEsc(img.file); }
            function imageRe(img) {
                return new RegExp('!\\[([^\\]]*)\\]\\(\\s*<?(' + urlRe(img) + ')>?(\\s+"[^"]*")?\\s*\\)', 'g');
            }
            function inText(img, md) { return md.indexOf('_media/' + img.file) >= 0; }
            function altFor(img) {
                return img.file.replace(/\.[a-z0-9]+$/i, '').replace(/-[0-9a-f]{8}$/, '').replace(/[-_]+/g, ' ').trim() || 'image';
            }
            function fmtSize(b) {
                return b >= 1048576 ? (b / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(b / 1024)) + ' KB';
            }
            function node(tag, cls, text) {
                var n = document.createElement(tag);
                if (cls) { n.className = cls; }
                if (text !== undefined) { n.textContent = text; }
                return n;
            }
            function action(act, label, extra) {
                var b = node('button', 'btn small' + (extra ? ' ' + extra : ''), label);
                b.type = 'button';
                b.setAttribute('data-gal-act', act);
                if (readonly) { b.disabled = true; }
                return b;
            }

            function render() {
                var md = editor.getMarkdown();
                var inCount = 0;
                images.forEach(function (img) { img.inText = inText(img, md); if (img.inText) { inCount++; } });
                countEl.textContent = images.length;
                var tabCount = form.querySelector('[data-gal-tab-count]');
                if (tabCount) { tabCount.textContent = images.length; }
                gal.querySelectorAll('[data-gal-filter]').forEach(function (b) {
                    var f = b.getAttribute('data-gal-filter');
                    b.classList.toggle('primary', f === filter);
                    b.setAttribute('aria-pressed', f === filter ? 'true' : 'false');
                    var c = b.querySelector('.gal-n') || b.appendChild(node('span', 'gal-n'));
                    c.textContent = ' ' + (f === 'text' ? inCount : images.length);
                });
                grid.textContent = '';
                var shown = images.filter(function (img) { return filter === 'all' || img.inText; });
                shown.forEach(function (img, i) {
                    var fig = node('figure', 'gal-item' + (img.inText ? ' in-text' : ''));
                    fig.setAttribute('data-i', String(images.indexOf(img)));
                    var thumb = node('button', 'gal-thumb');
                    thumb.type = 'button';
                    thumb.title = g.msgInsert;
                    thumb.setAttribute('data-gal-act', 'insert');
                    if (readonly) { thumb.disabled = true; }
                    var im = node('img');
                    im.loading = 'lazy';
                    im.alt = '';
                    im.src = img.url;
                    thumb.appendChild(im);
                    fig.appendChild(thumb);
                    var cap = node('figcaption');
                    var name = node('span', 'gal-name', img.file);
                    name.title = img.file;
                    cap.appendChild(name);
                    cap.appendChild(node('span', 'gal-meta', (img.width ? img.width + '×' + img.height + ' · ' : '') + fmtSize(img.size)));
                    var badges = node('span', 'gal-badges');
                    if (img.inText) { badges.appendChild(node('span', 'badge gal-badge-text', g.msgInText)); }
                    if (img.others.length) {
                        var o = node('span', 'badge gal-badge-others', g.msgOthers.replace('{count}', img.others.length));
                        o.title = img.others.map(function (p) { return p.path ? p.title + ' (/' + p.path + ')' : g.msgOthersHidden; }).join('\n');
                        badges.appendChild(o);
                    }
                    if (!img.inText && !img.others.length) { badges.appendChild(node('span', 'badge gal-badge-unused', g.msgUnused)); }
                    cap.appendChild(badges);
                    var acts = node('span', 'gal-actions');
                    acts.appendChild(action('insert', g.msgInsert));
                    if (img.inText) {
                        acts.appendChild(action('alt', g.msgAlt));
                        acts.appendChild(action('replace', g.msgReplace));
                        acts.appendChild(action('remove', g.msgRemove));
                    } else if (!img.others.length) {
                        acts.appendChild(action('delete', g.msgDelete, 'danger'));
                    }
                    cap.appendChild(acts);
                    fig.appendChild(cap);
                    grid.appendChild(fig);
                });
                emptyEl.hidden = shown.length > 0;
                emptyEl.textContent = images.length ? g.msgEmptyText : g.msgEmpty;
            }

            function load() {
                return fetch(g.listUrl, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
                    .then(function (r) { if (!r.ok) { throw new Error(r.statusText); } return r.json(); })
                    .then(function (j) { images = j.images || []; gal.hidden = false; render(); })
                    .catch(function () { /* no gallery (e.g. no folder yet): leave it hidden */ });
            }
            refreshGallery = load;

            var timer = null;
            editor.on('change', function () { clearTimeout(timer); timer = setTimeout(render, 400); });

            gal.querySelectorAll('[data-gal-filter]').forEach(function (b) {
                b.addEventListener('click', function () {
                    filter = b.getAttribute('data-gal-filter');
                    try { localStorage.setItem(FKEY, filter); } catch (e) { /* ignore */ }
                    render();
                });
            });

            function insert(img) {
                editor.focus();
                editor.exec('addImage', { imageUrl: img.url, altText: altFor(img) });
            }
            function rewrite(fn) {
                var md = editor.getMarkdown();
                var out = fn(md);
                if (out !== md) { editor.setMarkdown(out, false); dirty = true; }
                render();
            }

            grid.addEventListener('click', function (e) {
                var b = e.target.closest('[data-gal-act]');
                var fig = b && b.closest('.gal-item');
                if (!b || !fig || readonly) { return; }
                var img = images[+fig.getAttribute('data-i')];
                var act = b.getAttribute('data-gal-act');
                if (act === 'insert') {
                    insert(img);
                } else if (act === 'alt') {
                    var m = imageRe(img).exec(editor.getMarkdown());
                    var alt = window.prompt(g.msgAltPrompt, m ? m[1] : altFor(img));
                    if (alt === null) { return; }
                    alt = alt.replace(/[\[\]\n]/g, ' ').trim();
                    rewrite(function (md) {
                        return md.replace(imageRe(img), function (all, old, url, title) { return '![' + alt + '](' + url + (title || '') + ')'; });
                    });
                } else if (act === 'remove') {
                    rewrite(function (md) {
                        return md.replace(imageRe(img), '')
                            .replace(new RegExp('<img\\b[^>]*src=["\']' + urlRe(img) + '["\'][^>]*>', 'gi'), '')
                            .replace(/\n{3,}/g, '\n\n');
                    });
                } else if (act === 'replace') {
                    replacing = img;
                    repIn.click();
                } else if (act === 'delete') {
                    if (!window.confirm(g.msgDeleteConfirm.replace('{file}', img.file))) { return; }
                    var fd = new FormData();
                    fd.append('page', ds.page);
                    fd.append('file', img.file);
                    fd.append('_csrf', ds.csrf);
                    fetch(g.deleteUrl, { method: 'POST', body: fd, credentials: 'same-origin',
                        headers: { 'X-CSRF-Token': ds.csrf, 'Accept': 'application/json' } })
                        .then(function (r) { return r.json().then(function (j) { if (!r.ok) { throw new Error(j.error || r.statusText); } }); })
                        .then(load)
                        .catch(function (err) { alert(g.msgFailed + ': ' + err.message); });
                }
            });

            // replace: upload the new image, then point every reference in the text to it
            repIn.addEventListener('change', function () {
                var file = repIn.files[0];
                var img = replacing;
                repIn.value = '';
                if (!file || !img) { return; }
                upload(file, file.name).then(function (j) {
                    rewrite(function (md) { return md.replace(new RegExp(urlRe(img), 'g'), j.url); });
                    return load();
                }).catch(function (err) { alert(ds.msgUploadFailed + ': ' + err.message); });
            });

            upIn.addEventListener('change', function () {
                var files = Array.prototype.slice.call(upIn.files);
                upIn.value = '';
                Promise.all(files.map(function (f) {
                    return upload(f, f.name).catch(function (err) { alert(ds.msgUploadFailed + ' (' + f.name + '): ' + err.message); });
                })).then(function () {
                    filter = 'all';
                    return load();
                });
            });
            if (readonly) { upIn.disabled = true; }

            load();
        })();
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
