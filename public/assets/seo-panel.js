/*
 * Editor SEO panel: Google result preview, length counters and a live checklist.
 * Reads the form fields only; nothing is sent to the server.
 */
(function () {
    'use strict';

    var panel = document.querySelector('[data-seo-panel]');
    if (!panel) {
        return;
    }
    var form = panel.closest('form') || document;
    var siteUrl = (panel.getAttribute('data-site-url') || '').replace(/\/+$/, '');
    var siteName = panel.getAttribute('data-site-name') || '';

    var $ = function (sel) { return form.querySelector(sel); };
    var val = function (sel) { var el = $(sel); return el ? String(el.value || '') : ''; };

    var TR = { 'ç': 'c', 'ğ': 'g', 'ı': 'i', 'İ': 'i', 'ö': 'o', 'ş': 's', 'ü': 'u', 'Ç': 'c', 'Ğ': 'g', 'Ö': 'o', 'Ş': 's', 'Ü': 'u' };
    function slugify(text) {
        return text.replace(/[çğıİöşüÇĞÖŞÜ]/g, function (c) { return TR[c]; })
            .toLowerCase().normalize('NFKD').replace(/[̀-ͯ]/g, '')
            .replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '');
    }

    function plain(content) {
        return content
            .replace(/```[\s\S]*?```/g, ' ')
            .replace(/<[^>]+>/g, ' ')
            .replace(/^:::\s*\w+.*$|^:::\s*$/gm, ' ')
            .replace(/!\[[^\]]*\]\([^)]*\)/g, ' ')
            .replace(/\[([^\]]*)\]\([^)]*\)/g, '$1')
            .replace(/[#>*_`|~-]+/g, ' ')
            .replace(/\s+/g, ' ')
            .trim();
    }

    function cut(text, max) {
        if (text.length <= max) {
            return text;
        }
        var part = text.slice(0, max);
        var space = part.lastIndexOf(' ');
        return (space > max * 0.6 ? part.slice(0, space) : part).replace(/[\s,.;:–-]+$/, '') + '…';
    }

    function counter(id, length) {
        var el = form.querySelector('[data-count-for="' + id + '"]');
        if (!el) {
            return;
        }
        var range = (el.getAttribute('data-count-range') || '0-9999').split('-').map(Number);
        el.textContent = length + ' karakter · önerilen ' + range[0] + '–' + range[1];
        el.classList.toggle('is-warn', length > 0 && (length < range[0] || length > range[1]));
    }

    function analyzeBlocks(raw, host) {
        var blocks;
        try {
            blocks = JSON.parse(raw);
        } catch (err) {
            return null;
        }
        if (!Array.isArray(blocks)) {
            return null;
        }

        var parts = [];
        var h2 = 0;
        var noAlt = 0;
        var internal = 0;

        var countInternal = function (str) {
            if (!str) return;
            internal += (str.match(/\]\(\/[^)]*\)/g) || []).length;
            internal += (str.match(/href="\/[^"]*"/g) || []).length;
            if (host) internal += Math.max(0, str.split(host).length - 1);
        };

        blocks.forEach(function (b) {
            if (!b || typeof b !== 'object') return;
            var d = b.data || {};
            if (b.type === 'heading') {
                if (Number(d.level || 2) === 2 && String(d.text || '').trim() !== '') h2++;
                parts.push(String(d.text || ''));
            } else if (b.type === 'paragraph' || b.type === 'quote') {
                parts.push(String(d.text || ''));
                countInternal(String(d.text || ''));
            } else if (b.type === 'callout') {
                parts.push(String(d.title || ''), String(d.text || ''));
                countInternal(String(d.text || ''));
            } else if (b.type === 'list' && Array.isArray(d.items)) {
                d.items.forEach(function (item) {
                    var s = String(item || '');
                    parts.push(s);
                    countInternal(s);
                });
            } else if (b.type === 'faq') {
                parts.push(String(d.question || ''), String(d.answer || ''));
                countInternal(String(d.answer || ''));
            } else if (b.type === 'image') {
                if (String(d.url || '').trim() !== '' && String(d.alt || '').trim() === '') {
                    noAlt++;
                }
            }
        });

        var text = plain(parts.join(' '));
        return { text: text, h2: h2, noAlt: noAlt, internal: internal };
    }

    var lastState = '';

    function update() {
        var title = val('#post-title').trim();
        var seoTitle = val('#seo-title').trim();
        var seoDesc = val('#seo-desc').trim();
        var content = val('#post-content');
        var format = val('#post-format') || 'markdown';
        var lang = val('#post-lang') || 'tr';
        var slug = val('#post-slug').trim() || slugify(title);
        var host = siteUrl.replace(/^https?:\/\//, '');
        var blockMetrics = format === 'blocks' ? analyzeBlocks(content, host) : null;
        var text = blockMetrics ? blockMetrics.text : plain(content);
        var featured = val('select[name="featured_image_id"]');
        var noindexBox = $('input[type="checkbox"][name="robots_noindex"]');
        var noindex = !!(noindexBox && noindexBox.checked);

        var state = [title, seoTitle, seoDesc, content, format, lang, slug, featured, noindex, val('#post-tldr'), val('#post-excerpt')].join('\u0001');
        if (state === lastState) {
            return;
        }
        lastState = state;

        var effTitle = seoTitle || (title ? title + ' | ' + siteName : '');
        var autoDesc = val('#post-tldr').trim() || val('#post-excerpt').trim() || cut(text, 155);
        var effDesc = seoDesc || autoDesc;

        panel.querySelector('[data-serp-url]').textContent = (siteUrl.replace(/^https?:\/\//, '') + ' › ' + lang + ' › ' + (slug || '…'));
        panel.querySelector('[data-serp-title]').textContent = cut(effTitle || 'Başlık yok', 60);
        panel.querySelector('[data-serp-desc]').textContent = cut(effDesc || 'Açıklama yok.', 160);
        counter('seo-title', seoTitle.length);
        counter('seo-desc', seoDesc.length);

        var words = text ? text.split(' ').length : 0;
        var h2 = blockMetrics ? blockMetrics.h2 : ((content.match(/^##\s+\S/gm) || []).length + (content.match(/<h2[\s>]/gi) || []).length);
        var noAlt = blockMetrics ? blockMetrics.noAlt : ((content.match(/!\[\s*\]\(/g) || []).length + (content.match(/<img(?![^>]*\balt="[^"]+")[^>]*>/gi) || []).length);
        var internal = blockMetrics
            ? blockMetrics.internal
            : ((content.match(/\]\(\/[^)]*\)/g) || []).length
                + (content.match(/href="\/[^"]*"/g) || []).length
                + (host ? content.split(host).length - 1 : 0));

        var checks = [
            [effTitle.length >= 30 && effTitle.length <= 60, 'Başlık uzunluğu: ' + effTitle.length + ' karakter (30–60 iyi; uzunsa Google keser)'],
            [effDesc.length >= 70 && effDesc.length <= 160, seoDesc ? 'Meta açıklama: ' + seoDesc.length + ' karakter (70–160 iyi)' : 'Meta açıklama yazılmamış; ' + (autoDesc ? 'otomatik üretilen kullanılacak (' + autoDesc.length + ' karakter)' : 'gösterilecek metin yok')],
            [words >= 300, 'İçerik: ' + words + ' kelime' + (words < 300 ? ' (300+ önerilir)' : '')],
            [h2 >= 2, h2 >= 2 ? h2 + ' ara başlık (H2) var, içindekiler oluşur' : 'En az 2 ara başlık (H2) ekleyin; içindekiler ve okunabilirlik için'],
            [noAlt === 0, noAlt === 0 ? 'Görsellerin alt metni var' : noAlt + ' görselde alt metin eksik'],
            [internal > 0, internal > 0 ? internal + ' iç bağlantı var' : 'Sitedeki başka bir yazıya bağlantı verin (iç bağlantı önerileri yan panelde)'],
            [featured !== '' && featured !== '0', featured !== '' && featured !== '0' ? 'Öne çıkan görsel seçili (paylaşım kartında görünür)' : 'Öne çıkan görsel seçin; paylaşımlarda büyük kart çıkar'],
            [slug.length > 0 && slug.length <= 75, 'Kalıcı bağlantı: ' + (slug.length > 75 ? 'çok uzun (' + slug.length + ')' : slug.length ? 'uygun' : 'boş')],
        ];
        if (noindex) {
            checks.unshift([false, 'Bu yazı arama motorlarından gizli (noindex)']);
        }

        var list = panel.querySelector('[data-seo-checks]');
        list.textContent = '';
        var passed = 0;
        checks.forEach(function (c) {
            var li = document.createElement('li');
            li.className = c[0] ? 'is-ok' : 'is-warn';
            li.textContent = c[1];
            list.appendChild(li);
            if (c[0]) {
                passed++;
            }
        });
        panel.setAttribute('data-score', passed + '/' + checks.length);
    }

    panel.hidden = false;
    form.addEventListener('input', update);
    form.addEventListener('change', update);
    // The block editor writes the textarea from script (no input event): poll cheaply.
    window.setInterval(update, 1500);
    update();
})();
