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
            var progressTicking = false;
            var updateProgress = function () {
                progressTicking = false;
                var doc = document.documentElement;
                var total = doc.scrollHeight - window.innerHeight;
                var ratio = total > 0 ? Math.min(1, Math.max(0, window.scrollY / total)) : 0;
                progressBar.style.transform = 'scaleX(' + ratio.toFixed(4) + ')';
            };
            window.addEventListener('scroll', function () {
                if (!progressTicking) {
                    progressTicking = true;
                    window.requestAnimationFrame(updateProgress);
                }
            }, { passive: true });
            updateProgress();
        }

        // Article rail: highlight the section being read and show how much of the text is read.
        var prose = document.querySelector('.article-body .prose');
        var railBar = document.querySelector('[data-rail-progress]');
        var railValue = document.querySelector('[data-rail-progress-value]');
        var tocLinks = Array.prototype.slice.call(document.querySelectorAll('.article-rail .toc a[href^="#"]'));
        var sections = [];
        for (var s = 0; s < tocLinks.length; s++) {
            var target = document.getElementById(decodeURIComponent(tocLinks[s].getAttribute('href').slice(1)));
            if (target) {
                sections.push({ link: tocLinks[s], el: target });
            }
        }
        if (prose && (railBar || sections.length)) {
            var ticking = false;
            var updateRail = function () {
                ticking = false;
                var rect = prose.getBoundingClientRect();
                var span = rect.height - window.innerHeight * 0.6;
                var ratio = span > 0 ? (window.innerHeight * 0.4 - rect.top) / span : (rect.top < window.innerHeight ? 1 : 0);
                var clamped = Math.min(1, Math.max(0, ratio));
                var pct = Math.round(clamped * 100);
                if (railBar) {
                    railBar.style.transform = 'scaleX(' + clamped.toFixed(4) + ')';
                }
                if (railValue) {
                    railValue.textContent = pct + '%';
                }
                var current = null;
                for (var k = 0; k < sections.length; k++) {
                    if (sections[k].el.getBoundingClientRect().top <= 160) {
                        current = sections[k];
                    }
                }
                for (var m = 0; m < sections.length; m++) {
                    var on = sections[m] === current;
                    sections[m].link.classList.toggle('is-active', on);
                    if (on) {
                        sections[m].link.setAttribute('aria-current', 'location');
                    } else {
                        sections[m].link.removeAttribute('aria-current');
                    }
                }
            };
            window.addEventListener('scroll', function () {
                if (!ticking) {
                    ticking = true;
                    window.requestAnimationFrame(updateRail);
                }
            }, { passive: true });
            window.addEventListener('resize', updateRail);
            updateRail();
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

        // Code block clipboard copy (modules/code_embeds)
        var codeCopyBtns = document.querySelectorAll('[data-code-copy]');
        for (var cc = 0; cc < codeCopyBtns.length; cc++) {
            (function (btn) {
                var originalLabel = btn.textContent || 'Kopyala';
                var copiedLabel = btn.getAttribute('data-copied-label') || 'Kopyalandı!';
                var timer = null;
                btn.addEventListener('click', function () {
                    var wrapper = btn.closest('[data-code-block]');
                    var codeEl = wrapper ? wrapper.querySelector('pre code') : null;
                    if (!codeEl) {
                        return;
                    }
                    var codeText = codeEl.textContent || '';
                    var markCopied = function () {
                        btn.classList.add('is-copied');
                        btn.textContent = copiedLabel;
                        if (timer) {
                            clearTimeout(timer);
                        }
                        timer = setTimeout(function () {
                            btn.classList.remove('is-copied');
                            btn.textContent = originalLabel;
                        }, 2000);
                    };
                    var fallbackCopy = function () {
                        try {
                            var ta = document.createElement('textarea');
                            ta.value = codeText;
                            ta.setAttribute('readonly', '');
                            ta.style.position = 'fixed';
                            ta.style.left = '-9999px';
                            document.body.appendChild(ta);
                            ta.select();
                            document.execCommand('copy');
                            document.body.removeChild(ta);
                            markCopied();
                        } catch (e) { /* clipboard blocked */ }
                    };
                    if (navigator.clipboard && navigator.clipboard.writeText) {
                        navigator.clipboard.writeText(codeText).then(markCopied).catch(fallbackCopy);
                    } else {
                        fallbackCopy();
                    }
                });
            })(codeCopyBtns[cc]);
        }

        // Accessible <dialog> image lightbox (modules/code_embeds)
        var lightbox = document.getElementById('hb-lightbox');
        if (lightbox && typeof lightbox.showModal === 'function') {
            var lbImg = lightbox.querySelector('[data-lightbox-img]');
            var lbCaption = lightbox.querySelector('[data-lightbox-caption]');
            var zoomLabel = lightbox.getAttribute('data-zoom-label') || 'Görseli büyüt';

            if (!('closedBy' in HTMLDialogElement.prototype)) {
                lightbox.addEventListener('click', function (event) {
                    if (event.target !== lightbox) {
                        return;
                    }
                    var rect = lightbox.getBoundingClientRect();
                    var isDialogContent = (
                        rect.top <= event.clientY &&
                        event.clientY <= rect.top + rect.height &&
                        rect.left <= event.clientX &&
                        event.clientX <= rect.left + rect.width
                    );
                    if (isDialogContent) {
                        return;
                    }
                    lightbox.close();
                });
            }

            lightbox.addEventListener('close', function () {
                if (lbImg) {
                    lbImg.removeAttribute('src');
                }
            });

            var openLightbox = function (img) {
                if (!lbImg) {
                    return;
                }
                var src = img.currentSrc || img.getAttribute('src') || '';
                if (src === '') {
                    return;
                }
                lbImg.src = src;
                lbImg.alt = img.alt || '';
                if (lbCaption) {
                    var fig = img.closest('figure');
                    var figCap = fig ? fig.querySelector('figcaption') : null;
                    var captionText = figCap ? (figCap.textContent || '').trim() : (img.alt || '').trim();
                    lbCaption.textContent = captionText;
                    lbCaption.hidden = captionText === '';
                }
                lightbox.showModal();
            };

            var proseImages = document.querySelectorAll('.prose img');
            for (var pi = 0; pi < proseImages.length; pi++) {
                (function (img) {
                    if (img.closest('a')) {
                        return;
                    }
                    img.classList.add('hb-zoomable');
                    if (!img.hasAttribute('tabindex')) {
                        img.setAttribute('tabindex', '0');
                    }
                    if (!img.hasAttribute('role')) {
                        img.setAttribute('role', 'button');
                    }
                    if (!img.hasAttribute('aria-label')) {
                        var altText = (img.alt || '').trim();
                        img.setAttribute('aria-label', altText !== '' ? zoomLabel + ': ' + altText : zoomLabel);
                    }
                    img.addEventListener('click', function () {
                        openLightbox(img);
                    });
                    img.addEventListener('keydown', function (ev) {
                        if (ev.key === 'Enter' || ev.key === ' ') {
                            ev.preventDefault();
                            openLightbox(img);
                        }
                    });
                })(proseImages[pi]);
            }
        }
    });
})();
