/* pdocu — resolves the colour scheme before the first paint (loaded synchronously in <head>). */
(function () {
    'use strict';
    var root = document.documentElement;
    if (root.hasAttribute('data-scheme-fixed')) {
        return;                                   // the theme decides (light-only / dark-only theme)
    }
    var mq = window.matchMedia ? window.matchMedia('(prefers-color-scheme: dark)') : null;
    function apply() {
        var pref = root.getAttribute('data-scheme-pref') || 'auto';
        root.setAttribute('data-scheme', pref === 'auto' ? (mq && mq.matches ? 'dark' : 'light') : pref);
    }
    apply();
    if (mq && mq.addEventListener) {
        mq.addEventListener('change', apply);
    }
    window.pdocuApplyScheme = apply;
})();
