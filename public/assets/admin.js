(() => {
    'use strict';

    const THEME_KEY = 'hb_admin_theme';
    const root = document.documentElement;

    const getPreferredTheme = () => {
        const stored = localStorage.getItem(THEME_KEY);
        return stored === 'light' ? 'light' : 'dark';
    };

    const applyTheme = (theme) => {
        root.setAttribute('data-theme', theme);
        document.querySelectorAll('[data-theme-toggle]').forEach((btn) => {
            btn.setAttribute('aria-pressed', theme === 'dark' ? 'true' : 'false');
            btn.textContent = theme === 'dark' ? 'Aydınlık' : 'Karanlık';
        });
    };

    applyTheme(getPreferredTheme());

    document.querySelectorAll('[data-theme-toggle]').forEach((btn) => {
        btn.addEventListener('click', () => {
            const next = root.getAttribute('data-theme') === 'dark' ? 'light' : 'dark';
            localStorage.setItem(THEME_KEY, next);
            applyTheme(next);
        });
    });

    // Mobile collapsible sidebar drawer
    const sidebar = document.getElementById('admin-sidebar');
    const backdrop = document.getElementById('sidebar-backdrop');
    const menuBtn = document.getElementById('mobile-menu-btn');

    const setSidebarOpen = (open) => {
        if (!sidebar || !backdrop || !menuBtn) {
            return;
        }
        sidebar.classList.toggle('open', open);
        backdrop.classList.toggle('open', open);
        menuBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
    };

    if (menuBtn) {
        menuBtn.addEventListener('click', () => {
            setSidebarOpen(!sidebar.classList.contains('open'));
        });
    }

    if (backdrop) {
        backdrop.addEventListener('click', () => setSidebarOpen(false));
    }

    // Icon strip: each group opens its panel on hover (CSS) or click/tap (here)
    const railGroups = Array.from(document.querySelectorAll('[data-rail-group]'));
    const setRailOpen = (group, open) => {
        group.classList.toggle('open', open);
        const btn = group.querySelector('.rail-btn');
        if (btn) {
            btn.setAttribute('aria-expanded', open ? 'true' : 'false');
        }
    };
    railGroups.forEach((group) => {
        const btn = group.querySelector('.rail-btn');
        if (!btn) {
            return;
        }
        btn.addEventListener('click', () => {
            const open = !group.classList.contains('open');
            railGroups.forEach((other) => setRailOpen(other, other === group && open));
        });
        group.addEventListener('focusin', () => {
            if (!group.classList.contains('open')) {
                btn.setAttribute('aria-expanded', 'true');
            }
        });
        group.addEventListener('focusout', (event) => {
            if (!group.classList.contains('open') && (!event.relatedTarget || !group.contains(event.relatedTarget))) {
                btn.setAttribute('aria-expanded', 'false');
            }
        });
    });
    document.addEventListener('click', (event) => {
        if (!event.target.closest('[data-rail-group]')) {
            railGroups.forEach((group) => setRailOpen(group, false));
        }
    });

    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') {
            setSidebarOpen(false);
            railGroups.forEach((group) => setRailOpen(group, false));
        }
    });

    // Password visibility toggle buttons
    document.querySelectorAll('[data-password-toggle]').forEach((btn) => {
        btn.addEventListener('click', () => {
            const targetId = btn.getAttribute('data-password-toggle');
            const input = targetId ? document.getElementById(targetId) : null;
            if (!input) {
                return;
            }
            const isHidden = input.type === 'password';
            input.type = isHidden ? 'text' : 'password';
            btn.textContent = isHidden ? 'Gizle' : 'Göster';
            btn.setAttribute('aria-pressed', isHidden ? 'true' : 'false');
        });
    });

    // Dismissible flash alerts
    document.querySelectorAll('[data-dismiss-alert]').forEach((btn) => {
        btn.addEventListener('click', () => {
            const alertEl = btn.closest('.alert');
            if (alertEl) {
                alertEl.remove();
            }
        });
    });

    // Global CSRF-aware Vanilla fetch helper for upcoming Admin modules
    const csrfMeta = document.querySelector('meta[name="csrf-token"]');
    window.HiderAdmin = Object.freeze({
        csrfToken: () => (csrfMeta ? csrfMeta.getAttribute('content') || '' : ''),
        async request(url, options = {}) {
            const headers = new Headers(options.headers || {});
            headers.set('Accept', 'application/json');
            headers.set('X-Requested-With', 'XMLHttpRequest');
            const token = this.csrfToken();
            if (token) {
                headers.set('X-CSRF-Token', token);
            }
            return fetch(url, {
                credentials: 'same-origin',
                ...options,
                headers,
            });
        },
    });

    // ========================================================================
    // Background job runner: drives a queued job (e.g. WordPress import) step by step
    // while its page is open. Markup: [data-job-runner][data-step-url] with
    // [data-job-progress], [data-job-text], [data-job-status], [data-job-counts].
    // ========================================================================
    document.querySelectorAll('[data-job-runner]').forEach((box) => {
        const stepUrl = box.getAttribute('data-step-url') || '';
        const bar = box.querySelector('[data-job-progress]');
        const text = box.querySelector('[data-job-text]');
        const statusEl = box.querySelector('[data-job-status]');
        const counts = box.querySelector('[data-job-counts]');
        let failures = 0;

        const tick = async () => {
            try {
                const res = await window.HiderAdmin.request(stepUrl, { method: 'POST' });
                const data = await res.json();
                failures = 0;
                if (bar) { bar.value = data.percent || 0; }
                if (text) { text.textContent = `${data.handled || 0} / ${data.total || 0} öğe işlendi`; }
                const r = data.report || {};
                if (counts) {
                    counts.textContent = `Yazı ${r.posts_imported || 0} • Sayfa ${r.pages_imported || 0} • Görsel ${r.media_migrated || 0} • Yönlendirme ${r.redirects_created || 0} • Yorum ${r.comments_imported || 0} • Atlanan ${r.skipped || 0}`;
                }
                if (data.finished) {
                    if (statusEl) { statusEl.textContent = data.status === 'done' ? 'Tamamlandı' : 'Başarısız'; }
                    if (data.error && text) { text.textContent += ` — ${data.error}`; }
                    return;
                }
                window.setTimeout(tick, 300);
            } catch (err) {
                failures += 1;
                if (failures < 5) {
                    window.setTimeout(tick, 2000 * failures);
                } else if (text) {
                    text.textContent += ' — bağlantı kesildi; sayfayı yenileyin ya da cron ile devam etmesini bekleyin.';
                }
            }
        };
        tick();
    });

    // ========================================================================
    // Ctrl + K / Cmd + K Command Palette
    // ========================================================================
    const dialog = document.getElementById('cmdk-dialog');
    const triggerBtn = document.getElementById('cmdk-trigger');
    const inputEl = document.getElementById('cmdk-input');
    const listEl = document.getElementById('cmdk-list');
    const toastRegion = document.getElementById('cmdk-toast-region');
    const shortcutHint = document.getElementById('cmdk-shortcut-hint');
    const adminBaseMeta = document.querySelector('meta[name="admin-base"]');
    const adminBase = adminBaseMeta ? (adminBaseMeta.getAttribute('content') || '/admin') : '/admin';

    if (shortcutHint && /Mac|iPhone|iPad|iPod/i.test(navigator.platform || '')) {
        shortcutHint.textContent = '⌘K';
    }

    if (dialog && inputEl && listEl) {
        let cachedCommands = null;
        let serverResults = [];
        let renderedItems = [];
        let selectedIndex = 0;
        let debounceTimer = null;
        let activeFetchId = 0;

        const showToast = (message, ok = true) => {
            if (!toastRegion) return;
            const toast = document.createElement('div');
            toast.className = 'cmdk-toast ' + (ok ? 'is-ok' : 'is-err');
            toast.textContent = message;
            toastRegion.appendChild(toast);
            setTimeout(() => toast.remove(), 4200);
        };

        const normalize = (str) => String(str || '').toLocaleLowerCase('tr');

        const filterCommands = (commands, query) => {
            const q = normalize(query.trim());
            if (!q) return commands;
            const tokens = q.split(/\s+/).filter(Boolean);
            return commands.filter((cmd) => {
                const hay = normalize([cmd.title, cmd.subtitle, cmd.keywords, cmd.group, cmd.badge].join(' '));
                return tokens.every((tok) => hay.includes(tok));
            });
        };

        const renderList = () => {
            const q = inputEl.value.trim();
            const matchedCmds = filterCommands(cachedCommands || [], q);
            const combined = [...serverResults, ...matchedCmds];
            renderedItems = combined;
            listEl.innerHTML = '';

            if (combined.length === 0) {
                const empty = document.createElement('div');
                empty.className = 'cmdk-empty';
                empty.textContent = cachedCommands === null ? 'Yükleniyor...' : 'Eşleşen komut veya içerik bulunamadı.';
                listEl.appendChild(empty);
                selectedIndex = 0;
                return;
            }

            if (selectedIndex >= combined.length) {
                selectedIndex = 0;
            }

            let lastGroup = '';
            combined.forEach((item, idx) => {
                const grp = item.group || 'Komutlar';
                if (grp !== lastGroup) {
                    const grpEl = document.createElement('div');
                    grpEl.className = 'cmdk-group';
                    grpEl.textContent = grp;
                    listEl.appendChild(grpEl);
                    lastGroup = grp;
                }

                const btn = document.createElement('button');
                btn.type = 'button';
                btn.id = 'cmdk-opt-' + idx;
                btn.className = 'cmdk-item' + (idx === selectedIndex ? ' is-selected' : '');
                btn.setAttribute('role', 'option');
                btn.setAttribute('aria-selected', idx === selectedIndex ? 'true' : 'false');
                btn.dataset.cmdkIndex = String(idx);

                const main = document.createElement('span');
                main.className = 'cmdk-item-main';

                const title = document.createElement('span');
                title.className = 'cmdk-item-title';
                title.textContent = item.title || '';

                const sub = document.createElement('span');
                sub.className = 'cmdk-item-sub';
                sub.textContent = item.subtitle || '';

                main.appendChild(title);
                if (item.subtitle) {
                    main.appendChild(sub);
                }

                btn.appendChild(main);

                if (item.badge) {
                    const badge = document.createElement('span');
                    badge.className = 'badge badge-neutral';
                    badge.textContent = item.badge;
                    btn.appendChild(badge);
                }

                btn.addEventListener('click', () => executeItem(item));
                btn.addEventListener('mouseenter', () => {
                    selectedIndex = idx;
                    syncSelection();
                });

                listEl.appendChild(btn);
            });
            syncSelection();
        };

        const syncSelection = () => {
            const buttons = listEl.querySelectorAll('.cmdk-item');
            let activeId = '';
            buttons.forEach((btn, idx) => {
                const active = idx === selectedIndex;
                btn.classList.toggle('is-selected', active);
                btn.setAttribute('aria-selected', active ? 'true' : 'false');
                if (active) {
                    activeId = btn.id;
                    btn.scrollIntoView({ block: 'nearest' });
                }
            });
            if (activeId) {
                inputEl.setAttribute('aria-activedescendant', activeId);
            } else {
                inputEl.removeAttribute('aria-activedescendant');
            }
        };

        const fetchPaletteData = async (query) => {
            const fetchId = ++activeFetchId;
            try {
                const res = await window.HiderAdmin.request(
                    adminBase + '/command-palette/items?q=' + encodeURIComponent(query),
                );
                if (!res.ok) return;
                const data = await res.json();
                if (fetchId !== activeFetchId) return;
                if (Array.isArray(data.commands)) {
                    cachedCommands = data.commands;
                }
                serverResults = Array.isArray(data.results) ? data.results : [];
                renderList();
            } catch {
                // Keep locally cached commands responsive if offline
            }
        };

        const executeItem = async (item) => {
            if (!item) return;

            if (item.type === 'client' && item.action === 'toggle-theme') {
                const next = root.getAttribute('data-theme') === 'dark' ? 'light' : 'dark';
                localStorage.setItem(THEME_KEY, next);
                applyTheme(next);
                dialog.close();
                showToast('Tema değiştirildi: ' + (next === 'dark' ? 'Karanlık' : 'Aydınlık'));
                return;
            }

            if (item.type === 'post' && item.href) {
                dialog.close();
                showToast('Çalıştırılıyor: ' + item.title + '...');
                try {
                    const body = new URLSearchParams();
                    if (item.payload && typeof item.payload === 'object') {
                        Object.entries(item.payload).forEach(([k, v]) => body.set(k, String(v)));
                    }
                    const res = await window.HiderAdmin.request(item.href, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
                        body: body.toString(),
                    });
                    const data = await res.json().catch(() => ({}));
                    if (res.ok && data.ok !== false) {
                        showToast('Tamamlandı: ' + item.title);
                    } else {
                        showToast('Hata: ' + (data.error || 'İşlem başarısız'), false);
                    }
                } catch (err) {
                    showToast('İstek hatası: ' + (err instanceof Error ? err.message : String(err)), false);
                }
                return;
            }

            if (item.href) {
                dialog.close();
                if (item.new_tab) {
                    window.open(item.href, '_blank', 'noopener');
                } else {
                    window.location.href = item.href;
                }
            }
        };

        const openPalette = () => {
            if (dialog.open) return;
            inputEl.value = '';
            selectedIndex = 0;
            renderList();
            dialog.showModal();
            inputEl.setAttribute('aria-expanded', 'true');
            inputEl.focus();
            fetchPaletteData('');
        };

        dialog.addEventListener('close', () => {
            inputEl.setAttribute('aria-expanded', 'false');
            inputEl.removeAttribute('aria-activedescendant');
        });

        if (triggerBtn) {
            triggerBtn.addEventListener('click', openPalette);
        }

        document.addEventListener('keydown', (event) => {
            if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'k') {
                event.preventDefault();
                if (dialog.open) {
                    dialog.close();
                } else {
                    openPalette();
                }
            }
        });

        dialog.addEventListener('click', (event) => {
            if (event.target === dialog) {
                dialog.close();
            }
        });

        inputEl.addEventListener('input', () => {
            selectedIndex = 0;
            renderList();
            clearTimeout(debounceTimer);
            debounceTimer = setTimeout(() => {
                fetchPaletteData(inputEl.value.trim());
            }, 150);
        });

        inputEl.addEventListener('keydown', (event) => {
            if (event.key === 'ArrowDown') {
                event.preventDefault();
                if (renderedItems.length > 0) {
                    selectedIndex = (selectedIndex + 1) % renderedItems.length;
                    syncSelection();
                }
            } else if (event.key === 'ArrowUp') {
                event.preventDefault();
                if (renderedItems.length > 0) {
                    selectedIndex = (selectedIndex - 1 + renderedItems.length) % renderedItems.length;
                    syncSelection();
                }
            } else if (event.key === 'Enter') {
                event.preventDefault();
                executeItem(renderedItems[selectedIndex]);
            }
        });
    }

    // ------------------------------------------------------------------------
    // Centralized Confirm Dialogs (`data-confirm`), Tab Groups & Bulk Checkboxes
    // ------------------------------------------------------------------------
    document.addEventListener('submit', (event) => {
        const form = event.target instanceof HTMLFormElement ? event.target : null;
        if (!form) return;
        const msg = form.getAttribute('data-confirm');
        if (msg && !window.confirm(msg)) {
            event.preventDefault();
        }
    });

    document.addEventListener('click', (event) => {
        const target = event.target instanceof Element ? event.target.closest('button[data-confirm], a[data-confirm]') : null;
        if (!target) return;
        const msg = target.getAttribute('data-confirm');
        if (msg && !window.confirm(msg)) {
            event.preventDefault();
        }
    });

    document.querySelectorAll('[data-tab-group]').forEach((group) => {
        const buttons = Array.from(group.querySelectorAll('[data-tab-btn]'));
        const panels = Array.from(group.querySelectorAll('[data-tab-panel]'));
        if (buttons.length === 0 || panels.length === 0) return;

        const activateTab = (tabId, moveFocus = false) => {
            buttons.forEach((btn) => {
                const on = btn.getAttribute('data-tab-btn') === tabId;
                btn.classList.toggle('is-active', on);
                btn.setAttribute('aria-selected', on ? 'true' : 'false');
                btn.setAttribute('tabindex', on ? '0' : '-1');
                if (on && moveFocus) {
                    btn.focus();
                }
            });
            panels.forEach((panel) => {
                const on = panel.getAttribute('data-tab-panel') === tabId;
                panel.hidden = !on;
            });
        };

        buttons.forEach((btn, idx) => {
            btn.addEventListener('click', () => {
                const id = btn.getAttribute('data-tab-btn') || '';
                if (!id) return;
                activateTab(id);
                if (window.history && typeof window.history.replaceState === 'function') {
                    window.history.replaceState(null, '', '#' + id);
                }
            });
            btn.addEventListener('keydown', (event) => {
                let targetIdx = null;
                if (event.key === 'ArrowRight') {
                    targetIdx = (idx + 1) % buttons.length;
                } else if (event.key === 'ArrowLeft') {
                    targetIdx = (idx - 1 + buttons.length) % buttons.length;
                } else if (event.key === 'Home') {
                    targetIdx = 0;
                } else if (event.key === 'End') {
                    targetIdx = buttons.length - 1;
                }
                if (targetIdx !== null) {
                    event.preventDefault();
                    const nextId = buttons[targetIdx].getAttribute('data-tab-btn') || '';
                    if (nextId) {
                        activateTab(nextId, true);
                    }
                }
            });
        });

        const hash = (window.location.hash || '').replace(/^#/, '');
        if (hash && buttons.some((b) => b.getAttribute('data-tab-btn') === hash)) {
            activateTab(hash);
        }
    });

    document.querySelectorAll('[data-bulk-root]').forEach((root) => {
        const selectAll = root.querySelector('[data-bulk-select-all]');
        const boxes = Array.from(root.querySelectorAll('[data-bulk-checkbox]'));
        const countEl = root.querySelector('[data-bulk-count]');
        const submitBtn = root.querySelector('[data-bulk-submit]');

        const sync = () => {
            const checked = boxes.filter((b) => b.checked).length;
            if (countEl) {
                countEl.textContent = `${checked} seçili`;
            }
            if (submitBtn) {
                submitBtn.disabled = checked === 0;
            }
            if (selectAll && boxes.length > 0) {
                selectAll.checked = checked === boxes.length;
                selectAll.indeterminate = checked > 0 && checked < boxes.length;
            }
        };

        if (selectAll) {
            selectAll.addEventListener('change', () => {
                boxes.forEach((b) => {
                    b.checked = selectAll.checked;
                });
                sync();
            });
        }
        boxes.forEach((b) => b.addEventListener('change', sync));
        sync();
    });
})();
