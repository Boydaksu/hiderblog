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

        var progressBar = document.querySelector('[data-reading-progress]');
        if (progressBar) {
            var updateProgress = function () {
                var doc = document.documentElement;
                var total = doc.scrollHeight - window.innerHeight;
                var pct = total > 0 ? Math.min(100, Math.max(0, (window.scrollY / total) * 100)) : 0;
                progressBar.style.width = pct.toFixed(1) + '%';
            };
            window.addEventListener('scroll', updateProgress, { passive: true });
            updateProgress();
        }

        var reactionBtns = document.querySelectorAll('[data-reaction-btn]');
        var reactedKeyPrefix = 'hb-react-';
        for (var r = 0; r < reactionBtns.length; r++) {
            (function (btn) {
                var postId = btn.getAttribute('data-post-id') || '';
                var reaction = btn.getAttribute('data-reaction') || '';
                var endpoint = btn.getAttribute('data-endpoint') || '/_hb/react';
                var storeKey = reactedKeyPrefix + postId + '-' + reaction;
                try {
                    if (localStorage.getItem(storeKey) === '1') {
                        btn.classList.add('is-active');
                        btn.setAttribute('aria-pressed', 'true');
                    }
                } catch (e) { /* ignore storage restrictions */ }

                btn.addEventListener('click', function () {
                    btn.disabled = true;
                    fetch(endpoint, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                        body: JSON.stringify({ post_id: Number(postId), reaction: reaction })
                    }).then(function (res) {
                        return res.json();
                    }).then(function (data) {
                        if (data && data.counts) {
                            var scope = btn.closest('[data-post-reactions]') || document;
                            Object.keys(data.counts).forEach(function (k) {
                                var countEl = scope.querySelector('[data-reaction-count="' + k + '"]');
                                if (countEl) {
                                    countEl.textContent = String(data.counts[k]);
                                }
                            });
                        }
                        if (data && data.ok) {
                            btn.classList.add('is-active');
                            btn.setAttribute('aria-pressed', 'true');
                            try { localStorage.setItem(storeKey, '1'); } catch (e) { /* ignore */ }
                        }
                    }).catch(function () {
                        /* non-blocking */
                    }).finally(function () {
                        btn.disabled = false;
                    });
                });
            })(reactionBtns[r]);
        }

        var copyBtns = document.querySelectorAll('[data-copy-url]');
        for (var c = 0; c < copyBtns.length; c++) {
            (function (btn) {
                btn.addEventListener('click', function () {
                    var url = btn.getAttribute('data-copy-url') || window.location.href;
                    var labelEl = btn.querySelector('[data-copy-label]');
                    var originalText = labelEl ? labelEl.textContent : '';
                    var copiedText = btn.getAttribute('data-copied-label') || 'Copied!';
                    var done = function () {
                        btn.classList.add('is-active');
                        if (labelEl) {
                            labelEl.textContent = copiedText;
                            setTimeout(function () {
                                labelEl.textContent = originalText;
                                btn.classList.remove('is-active');
                            }, 2000);
                        }
                    };
                    if (navigator.clipboard && navigator.clipboard.writeText) {
                        navigator.clipboard.writeText(url).then(done).catch(done);
                    } else {
                        done();
                    }
                });
            })(copyBtns[c]);
        }
    });
})();
