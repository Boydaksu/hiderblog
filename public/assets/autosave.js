/**
 * Editor data-loss protection (no dependencies).
 *
 *  - Every change is mirrored to localStorage (survives a crash, a closed tab or going offline).
 *  - For existing posts, unsaved changes are sent to the server every 20 s (autosave endpoint);
 *    this never changes the post itself, only a private draft for this user.
 *  - Leaving the page with unsaved changes asks for confirmation.
 *  - A server or browser draft newer than the saved post can be restored or discarded.
 *
 * Markup: form[data-editor-form][data-autosave-key][data-autosave-url?],
 *         [data-autosave-restore='{json}'] with [data-autosave-apply] / [data-autosave-discard].
 */
(() => {
    'use strict';

    const form = document.querySelector('form[data-editor-form]');
    if (!form) {
        return;
    }

    const FIELDS = ['title', 'excerpt', 'content', 'content_format', 'seo_title', 'seo_description'];
    const key = form.getAttribute('data-autosave-key') || '';
    const url = form.getAttribute('data-autosave-url') || '';
    const versionInput = form.querySelector('input[name="expected_version"]');
    let dirty = false;
    let submitting = false;
    let lastServerSave = 0;
    let storeTimer = 0;

    const field = (name) => form.querySelector(`[name="${name}"]`);

    const snapshot = () => {
        const data = {};
        FIELDS.forEach((name) => {
            const el = field(name);
            if (el) {
                data[name] = el.value;
            }
        });
        return data;
    };

    const apply = (data) => {
        FIELDS.forEach((name) => {
            const el = field(name);
            if (el && typeof data[name] === 'string') {
                el.value = data[name];
                el.dispatchEvent(new Event('input', { bubbles: true }));
                el.dispatchEvent(new Event('change', { bubbles: true }));
            }
        });
        dirty = true;
    };

    const storeLocal = () => {
        if (!key) {
            return;
        }
        try {
            localStorage.setItem(key, JSON.stringify({ at: Date.now(), version: versionInput ? versionInput.value : null, data: snapshot() }));
        } catch (e) {
            /* storage full or disabled: server autosave still works */
        }
    };

    const clearLocal = () => {
        if (key) {
            try { localStorage.removeItem(key); } catch (e) { /* ignore */ }
        }
    };

    const status = document.createElement('div');
    status.className = 'sub-path';
    status.setAttribute('role', 'status');
    status.setAttribute('aria-live', 'polite');
    // Outside the form: the form itself is a CSS grid, an extra child would shift its columns.
    form.before(status);

    const saveToServer = async () => {
        if (!url || !dirty || submitting || !window.HiderAdmin) {
            return;
        }
        const body = new FormData();
        const data = snapshot();
        Object.keys(data).forEach((name) => body.append(name, data[name]));
        if (versionInput) {
            body.append('expected_version', versionInput.value);
        }
        try {
            const res = await window.HiderAdmin.request(url, { method: 'POST', body });
            const json = await res.json();
            if (json.ok) {
                lastServerSave = Date.now();
                status.textContent = `Taslak otomatik kaydedildi (${new Date().toLocaleTimeString()}).`;
                if (json.stale) {
                    status.textContent += ' Uyarı: bu içerik başka biri tarafından güncellendi; kaydederken çakışma bildirilecek.';
                }
            }
        } catch (e) {
            status.textContent = 'Çevrimdışı: değişiklikler bu tarayıcıda saklanıyor.';
        }
    };

    form.addEventListener('input', () => {
        dirty = true;
        window.clearTimeout(storeTimer);
        storeTimer = window.setTimeout(storeLocal, 800);
    });

    form.addEventListener('submit', () => {
        submitting = true;
        clearLocal();
    });

    window.addEventListener('beforeunload', (event) => {
        if (dirty && !submitting) {
            storeLocal();
            event.preventDefault();
            event.returnValue = '';
        }
    });

    window.setInterval(() => {
        if (Date.now() - lastServerSave >= 20000) {
            saveToServer();
        }
    }, 5000);

    // Server-side draft offered by the page
    const banner = document.querySelector('[data-autosave-restore]');
    const bindBanner = (el, data, onDiscard) => {
        const applyBtn = el.querySelector('[data-autosave-apply]');
        const discardBtn = el.querySelector('[data-autosave-discard]');
        if (applyBtn) {
            applyBtn.addEventListener('click', () => {
                apply(data);
                el.remove();
                status.textContent = 'Kaydedilmemiş değişiklikler geri yüklendi. Kalıcı olması için kaydedin.';
            });
        }
        if (discardBtn) {
            discardBtn.addEventListener('click', () => {
                onDiscard();
                el.remove();
            });
        }
    };

    if (banner) {
        let data = {};
        try { data = JSON.parse(banner.getAttribute('data-autosave-restore') || '{}'); } catch (e) { data = {}; }
        bindBanner(banner, data, () => {
            clearLocal();
            if (url && window.HiderAdmin) {
                const body = new FormData();
                body.append('discard', '1');
                window.HiderAdmin.request(url, { method: 'POST', body });
            }
        });
        return;
    }

    // Browser-side draft (e.g. a new post that was never saved, or the tab crashed)
    if (key) {
        let stored = null;
        try { stored = JSON.parse(localStorage.getItem(key) || 'null'); } catch (e) { stored = null; }
        const current = snapshot();
        const differs = stored && stored.data && FIELDS.some((name) => (stored.data[name] || '') !== (current[name] || ''));
        const sameVersion = !versionInput || !stored || stored.version === null || stored.version === versionInput.value;
        if (differs && sameVersion && (stored.data.content || stored.data.title)) {
            const el = document.createElement('div');
            el.className = 'alert alert-warn';
            el.setAttribute('role', 'status');
            el.innerHTML = '<span><strong>Bu tarayıcıda kaydedilmemiş bir taslak var</strong> (' + new Date(stored.at).toLocaleString() + '). '
                + '<button type="button" class="btn btn-ghost btn-sm" data-autosave-apply>Geri yükle</button> '
                + '<button type="button" class="btn btn-ghost btn-sm" data-autosave-discard>Yok say</button></span>';
            form.before(el);
            bindBanner(el, stored.data, clearLocal);
        }
    }
})();
