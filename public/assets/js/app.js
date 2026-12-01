/* pdocu — UI helpers (no dependencies, CSP friendly: no inline handlers) */
(function () {
    'use strict';

    // Confirmation for dangerous forms: <form data-confirm="Really?">
    document.addEventListener('submit', function (e) {
        var form = e.target;
        var msg = form && form.getAttribute && form.getAttribute('data-confirm');
        if (msg && !window.confirm(msg)) {
            e.preventDefault();
            e.stopImmediatePropagation();
        }
    }, true);

    // Long running forms: <form data-busy="Installing …"> disables its button after submitting
    document.addEventListener('submit', function (e) {
        var form = e.target;
        var text = form && form.getAttribute && form.getAttribute('data-busy');
        if (!text || e.defaultPrevented) {
            return;
        }
        form.querySelectorAll('button').forEach(function (b) {
            b.disabled = true;
            b.textContent = text;
        });
        document.body.classList.add('is-busy');
    });

    // Copy buttons: <button data-copy="#input-id" data-copied="Copied">
    document.querySelectorAll('[data-copy]').forEach(function (b) {
        b.addEventListener('click', function () {
            var field = document.querySelector(b.getAttribute('data-copy'));
            if (!field) { return; }
            var done = function () {
                var old = b.getAttribute('title');
                b.setAttribute('title', b.getAttribute('data-copied') || 'Copied');
                b.classList.add('copied');
                setTimeout(function () { b.classList.remove('copied'); if (old) { b.setAttribute('title', old); } }, 1500);
            };
            if (navigator.clipboard && window.isSecureContext) {
                navigator.clipboard.writeText(field.value).then(done, function () { field.select(); });
            } else {
                field.select();
                try { document.execCommand('copy'); done(); } catch (e) { /* the text stays selected */ }
            }
        });
    });

    // Guest link to a page: <input data-link-builder="#target" data-base="https://…/access/TOKEN">
    document.querySelectorAll('[data-link-builder]').forEach(function (inp) {
        var out = document.querySelector(inp.getAttribute('data-link-builder'));
        var base = inp.getAttribute('data-base');
        if (!out || !base) { return; }
        inp.addEventListener('input', function () {
            var p = inp.value.trim().replace(/^\/+/, '').replace(/^p\//, '');
            out.value = p === '' ? base : base + '?to=' + p.split('/').map(encodeURIComponent).join('/');
        });
    });

    // Mobile navigation toggle
    document.querySelectorAll('[data-toggle-nav]').forEach(function (b) {
        b.addEventListener('click', function () { document.body.classList.toggle('nav-open'); });
    });

    // Tag chips: hidden input "tags" holds a comma separated list.
    document.querySelectorAll('[data-chips]').forEach(function (box) {
        var hidden = box.querySelector('input[type=hidden]');
        var input = box.querySelector('.chip-input');
        var tags = hidden.value.split(',').map(function (t) { return t.trim(); }).filter(Boolean);

        function render() {
            box.querySelectorAll('.chip').forEach(function (c) { c.remove(); });
            tags.forEach(function (t, i) {
                var chip = document.createElement('span');
                chip.className = 'chip';
                chip.appendChild(document.createTextNode(t));
                var x = document.createElement('button');
                x.type = 'button';
                x.textContent = '×';
                x.setAttribute('aria-label', 'remove ' + t);
                x.addEventListener('click', function () { tags.splice(i, 1); render(); });
                chip.appendChild(x);
                box.insertBefore(chip, input);
            });
            hidden.value = tags.join(', ');
        }
        function add(v) {
            v.split(/[,;]/).forEach(function (t) {
                t = t.trim().toLowerCase().replace(/\s+/g, '-').slice(0, 50);
                if (t && tags.indexOf(t) < 0) { tags.push(t); }
            });
            input.value = '';
            render();
        }
        input.addEventListener('keydown', function (e) {
            if (e.key === 'Enter' || e.key === ',' || e.key === ';') {
                e.preventDefault();
                add(input.value);
            } else if (e.key === 'Backspace' && input.value === '' && tags.length) {
                tags.pop();
                render();
            }
        });
        input.addEventListener('blur', function () { if (input.value.trim()) { add(input.value); } });
        var form = box.closest('form');
        if (form) { form.addEventListener('submit', function () { if (input.value.trim()) { add(input.value); } }); }
        box.addEventListener('click', function (e) { if (e.target === box) { input.focus(); } });
        render();
    });

    // Repeatable table rows (role mappings)
    document.addEventListener('click', function (e) {
        var add = e.target.closest('[data-add-row]');
        if (add) {
            var prev = add.previousElementSibling;
            var table = null;
            while (prev && !table) {
                table = prev.matches('table[data-repeat]') ? prev : prev.querySelector('table[data-repeat]');
                prev = prev.previousElementSibling;
            }
            if (table) {
                var rows = table.tBodies[0].rows;
                var clone = rows[rows.length - 1].cloneNode(true);
                clone.querySelectorAll('input').forEach(function (i) { i.value = ''; });
                table.tBodies[0].appendChild(clone);
                var first = clone.querySelector('input');
                if (first) { first.focus(); }
            }
            return;
        }
        var rm = e.target.closest('[data-remove-row]');
        if (rm) {
            var tr = rm.closest('tr');
            var body = tr.parentNode;
            if (body.rows.length > 1) { tr.remove(); } else { tr.querySelectorAll('input').forEach(function (i) { i.value = ''; }); }
        }
    });

    // Close dropdown menus when clicking elsewhere or pressing Escape.
    function closeMenus(except) {
        document.querySelectorAll('details.menu[open]').forEach(function (d) {
            if (d !== except) { d.removeAttribute('open'); }
        });
    }
    document.addEventListener('click', function (e) {
        closeMenus(e.target.closest('details.menu'));
    });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') { closeMenus(null); document.body.classList.remove('nav-open'); }
    });

    // Appearance: auto / light / dark, remembered in a cookie (read by the server for the next page)
    // and, for signed-in users, saved in their account so it follows them to every site.
    function setScheme(pref) {
        document.cookie = 'pdocu_scheme=' + pref + '; path=/; max-age=' + (pref === 'auto' ? 0 : 31536000) + '; SameSite=Lax'
            + (location.protocol === 'https:' ? '; Secure' : '');
        document.documentElement.setAttribute('data-scheme-pref', pref);
        if (window.pdocuApplyScheme) { window.pdocuApplyScheme(); }
        document.querySelectorAll('[data-scheme-set]').forEach(function (o) {
            o.classList.toggle('active', o.getAttribute('data-scheme-set') === pref);
        });
        document.dispatchEvent(new CustomEvent('pdocu:scheme'));
    }
    document.querySelectorAll('[data-scheme-set]').forEach(function (b) {
        b.addEventListener('click', function () {
            var pref = b.getAttribute('data-scheme-set');
            setScheme(pref);
            closeMenus(null);
            var menu = b.closest('[data-prefs-url]');
            if (menu && window.fetch) {
                var fd = new FormData();
                fd.append('scheme', pref);
                fetch(menu.getAttribute('data-prefs-url'), {
                    method: 'POST', body: fd, credentials: 'same-origin',
                    headers: { 'X-CSRF-Token': menu.getAttribute('data-csrf'), 'Accept': 'application/json' }
                }).catch(function () { /* the cookie still applies on this browser */ });
            }
        });
    });
    // Account page: preview the light/dark choice right away (saved with the form).
    document.querySelectorAll('input[name=scheme][type=radio]').forEach(function (r) {
        r.addEventListener('change', function () { if (r.checked) { setScheme(r.value); } });
    });

    // Theme / appearance pickers: highlight the chosen card (per picker).
    document.querySelectorAll('.theme-picker input[type=radio]').forEach(function (r) {
        r.addEventListener('change', function () {
            r.closest('.theme-picker').querySelectorAll('.theme-card').forEach(function (c) {
                c.classList.toggle('selected', c.contains(r) && r.checked);
            });
        });
    });
    // Accent colour only applies when "custom accent" is ticked.
    document.querySelectorAll('[data-accent-toggle]').forEach(function (cb) {
        var input = document.getElementById(cb.getAttribute('data-accent-toggle'));
        function sync() { if (input) { input.disabled = !cb.checked; } }
        cb.addEventListener('change', sync);
        sync();
    });

    // --- Copy to clipboard (helper) ----------------------------------------------------
    function copyText(text, el) {
        var done = function () {
            if (!el) { return; }
            el.classList.add('copied');
            var label = el.getAttribute('data-copied');
            var old = el.getAttribute('title');
            if (label) { el.setAttribute('title', label); }
            setTimeout(function () { el.classList.remove('copied'); if (old !== null) { el.setAttribute('title', old); } }, 1500);
        };
        if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(text).then(done, function () { window.prompt('', text); });
        } else {
            window.prompt('', text);
        }
    }

    // "Copy link" in the page menu: address of the page (without #anchor)
    document.querySelectorAll('[data-copy-url]').forEach(function (b) {
        b.addEventListener('click', function () {
            copyText(location.href.split('#')[0], b);
            var label = b.getAttribute('data-copied');
            if (label) { var t = b.lastChild; var old = t.textContent; t.textContent = ' ' + label; setTimeout(function () { t.textContent = old; }, 1500); }
        });
    });
    document.querySelectorAll('[data-print]').forEach(function (b) {
        b.addEventListener('click', function () { closeMenus(null); window.print(); });
    });

    // Permalinks: the "#" next to a heading copies the address of that section
    document.addEventListener('click', function (e) {
        var a = e.target.closest && e.target.closest('a.heading-anchor');
        if (!a) { return; }
        e.preventDefault();
        var url = location.href.split('#')[0] + a.getAttribute('href');
        history.replaceState(null, '', a.getAttribute('href'));
        copyText(url, a);
    });

    // Tabs inside a page: <div data-tabs><button data-tab="x"> … <div data-tab-panel="x">
    document.querySelectorAll('[data-tabs]').forEach(function (bar) {
        bar.addEventListener('click', function (e) {
            var b = e.target.closest('[data-tab]');
            if (!b) { return; }
            bar.querySelectorAll('[data-tab]').forEach(function (x) { x.classList.toggle('active', x === b); });
            document.querySelectorAll('[data-tab-panel]').forEach(function (p) {
                p.hidden = p.getAttribute('data-tab-panel') !== b.getAttribute('data-tab');
            });
        });
    });

    // Confirmation for one submit button: <button data-confirm-click="Really?">
    document.addEventListener('click', function (e) {
        var b = e.target.closest && e.target.closest('[data-confirm-click]');
        if (b && !window.confirm(b.getAttribute('data-confirm-click'))) {
            e.preventDefault();
            e.stopImmediatePropagation();
        }
    }, true);

    // "Select all" checkboxes: <input type="checkbox" data-check-all="pages[]">
    document.querySelectorAll('[data-check-all]').forEach(function (all) {
        var form = all.closest('form') || document;
        all.addEventListener('change', function () {
            form.querySelectorAll('input[type=checkbox][name="' + all.getAttribute('data-check-all') + '"]').forEach(function (c) { c.checked = all.checked; });
        });
    });

    // Mermaid diagrams (script loaded only on pages that contain one)
    if (window.mermaid && document.querySelector('pre.mermaid')) {
        var dark = document.documentElement.getAttribute('data-scheme') === 'dark';
        try {
            window.mermaid.initialize({ startOnLoad: false, securityLevel: 'strict', theme: dark ? 'dark' : 'default' });
            window.mermaid.run({ querySelector: 'pre.mermaid' });
        } catch (err) { /* the diagram source stays visible */ }
    }

    // Math formulas (KaTeX loaded only on pages that contain one; katex.render builds DOM nodes, CSP friendly)
    if (window.katex) {
        document.querySelectorAll('.math-inline, .math-display').forEach(function (el) {
            try {
                window.katex.render(el.textContent, el, { displayMode: el.classList.contains('math-display'), throwOnError: false });
            } catch (err) { /* the TeX source stays visible */ }
        });
    }

    // Translate form: the page name follows the chosen language ("install-de")
    var langSelect = document.querySelector('[data-lang-select]');
    var langName = document.querySelector('[data-translate-name]');
    if (langSelect && langName) {
        var touched = false;
        langName.addEventListener('input', function () { touched = true; });
        var other = document.querySelector('input[name="lang_other"]');
        var follow = function () {
            if (touched) { return; }
            var code = (other && other.value.trim()) || langSelect.value;
            langName.value = langName.getAttribute('data-base') + '-' + code.toLowerCase();
        };
        langSelect.addEventListener('change', follow);
        if (other) { other.addEventListener('input', follow); }
        var firstFree = langSelect.querySelector('option:not([disabled])');
        if (firstFree) { langSelect.value = firstFree.value; follow(); }
    }

    // --- Reorder the navigation by drag and drop (editors) --------------------------------
    var sortBtn = document.querySelector('[data-tree-sort]');
    var sidebar = document.getElementById('sidebar');
    if (sortBtn && sidebar) {
        var sorting = false, dragged = null, before = null;
        var items = function () { return sidebar.querySelectorAll('ul[data-sort-folder] > li[data-name]'); };
        sortBtn.addEventListener('click', function () {
            sorting = !sorting;
            sidebar.classList.toggle('sorting', sorting);
            sortBtn.classList.toggle('active', sorting);
            sortBtn.querySelector('[data-off]').hidden = sorting;
            sortBtn.querySelector('[data-on]').hidden = !sorting;
            items().forEach(function (li) { li.draggable = sorting; });
        });
        sidebar.addEventListener('click', function (e) {
            if (sorting && e.target.closest('ul[data-sort-folder] a')) { e.preventDefault(); }
        }, true);
        sidebar.addEventListener('dragstart', function (e) {
            var li = e.target.closest && e.target.closest('li[data-name]');
            if (!sorting || !li || !li.parentNode.hasAttribute('data-sort-folder')) { return; }
            dragged = li;
            before = Array.prototype.map.call(li.parentNode.children, function (x) { return x.getAttribute('data-name'); }).join('/');
            li.classList.add('dragging');
            e.dataTransfer.effectAllowed = 'move';
            try { e.dataTransfer.setData('text/plain', li.getAttribute('data-name')); } catch (err) { /* IE */ }
        });
        sidebar.addEventListener('dragover', function (e) {
            if (!dragged) { return; }
            var li = e.target.closest && e.target.closest('li[data-name]');
            // only among the items of the same folder
            while (li && li.parentNode !== dragged.parentNode) { li = li.parentNode.closest('li[data-name]'); }
            if (!li || li === dragged) { e.preventDefault(); return; }
            e.preventDefault();
            var r = li.getBoundingClientRect();
            li.parentNode.insertBefore(dragged, e.clientY > r.top + r.height / 2 ? li.nextSibling : li);
        });
        sidebar.addEventListener('drop', function (e) { if (dragged) { e.preventDefault(); } });
        sidebar.addEventListener('dragend', function () {
            if (!dragged) { return; }
            var ul = dragged.parentNode;
            dragged.classList.remove('dragging');
            dragged = null;
            var names = Array.prototype.map.call(ul.children, function (x) { return x.getAttribute('data-name'); });
            if (names.join('/') === before) { return; }
            fetch(sortBtn.getAttribute('data-url'), {
                method: 'POST', credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-Token': sortBtn.getAttribute('data-csrf') },
                body: JSON.stringify({ folder: ul.getAttribute('data-sort-folder'), names: names })
            }).then(function (r) { if (!r.ok) { throw new Error(r.statusText); } })
                .catch(function () { alert(sortBtn.getAttribute('data-msg-failed')); location.reload(); });
        });
    }

    // --- Keyboard shortcuts --------------------------------------------------------------
    //  /  search · e edit · h history · [ ] previous / next page · g h home · ? help · Ctrl+S save
    function typing(el) {
        return el && (el.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(el.tagName));
    }
    var pendingG = false;
    function showHelp() {
        var tpl = document.getElementById('kbd-help');
        if (!tpl || document.querySelector('.kbd-help')) { return; }
        var box = document.createElement('div');
        box.className = 'kbd-help';
        box.innerHTML = tpl.innerHTML;
        box.addEventListener('click', function (e) { if (e.target === box || e.target.closest('[data-close]')) { box.remove(); } });
        document.body.appendChild(box);
        var btn = box.querySelector('[data-close]');
        if (btn) { btn.focus(); }
    }
    document.addEventListener('keydown', function (e) {
        // Ctrl/Cmd + S saves forms that offer it (editor, templates)
        if ((e.ctrlKey || e.metaKey) && !e.altKey && (e.key === 's' || e.key === 'S')) {
            var save = document.querySelector('[data-shortcut-save]');
            if (save) {
                e.preventDefault();
                if (!save.disabled) { save.click(); }
            }
            return;
        }
        if (e.key === 'Escape') {
            var help = document.querySelector('.kbd-help');
            if (help) { help.remove(); }
            return;
        }
        if (e.ctrlKey || e.metaKey || e.altKey || typing(e.target)) { return; }
        if (pendingG) {
            pendingG = false;
            if (e.key === 'h') {
                var home = document.querySelector('.brand');
                if (home) { location.href = home.getAttribute('href'); }
                e.preventDefault();
            }
            return;
        }
        if (e.key === '/' || e.key === 's') {
            var q = document.querySelector('.search input[type=search]');
            if (q) { e.preventDefault(); q.focus(); q.select(); }
        } else if (e.key === '?') {
            e.preventDefault();
            showHelp();
        } else if (e.key === 'g') {
            pendingG = true;
            setTimeout(function () { pendingG = false; }, 1200);
        } else {
            var target = document.querySelector('[data-shortcut="' + (e.key === '"' ? '' : e.key) + '"]');
            if (target) {
                e.preventDefault();
                target.click();
            }
        }
    }, true);
})();
