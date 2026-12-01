/*
 * Visitor colour mode switch. The only front-end script of the theme.
 * Loaded in <head> (small, cached) so a saved choice applies before the first paint.
 * Without JavaScript the button stays hidden and the admin's default mode is used.
 */
(function () {
    'use strict';

    var KEY = 'hb-theme';
    var root = document.documentElement;

    try {
        var saved = localStorage.getItem(KEY);
        if (saved === 'light' || saved === 'dark') {
            root.setAttribute('data-theme', saved);
        }
    } catch (e) { /* storage blocked: keep the site default */ }

    function current() {
        var mode = root.getAttribute('data-theme');
        if (mode === 'auto') {
            return window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
        }
        return mode === 'dark' ? 'dark' : 'light';
    }

    document.addEventListener('DOMContentLoaded', function () {
        var buttons = document.querySelectorAll('[data-theme-toggle]');
        var sync = function () {
            var dark = current() === 'dark';
            for (var i = 0; i < buttons.length; i++) {
                buttons[i].setAttribute('aria-pressed', dark ? 'true' : 'false');
            }
        };

        for (var i = 0; i < buttons.length; i++) {
            buttons[i].hidden = false;
            buttons[i].addEventListener('click', function () {
                var next = current() === 'dark' ? 'light' : 'dark';
                root.setAttribute('data-theme', next);
                var meta = document.querySelector('meta[name="color-scheme"]');
                if (meta) {
                    meta.setAttribute('content', next);
                }
                try {
                    localStorage.setItem(KEY, next);
                } catch (e) { /* not saved: applies to this page only */ }
                sync();
            });
        }
        sync();
    });
})();
