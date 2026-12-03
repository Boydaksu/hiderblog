(() => {
    'use strict';

    const root = document.getElementById('hybrid-editor-root');
    const textarea = document.getElementById('post-content');
    const formatSelect = document.getElementById('post-format');
    const titleInput = document.getElementById('post-title');
    const slugInput = document.getElementById('post-slug');

    if (!root || !textarea || !formatSelect) {
        return;
    }

    const previewUrl = root.getAttribute('data-preview-url') || '';
    const langSelect = document.getElementById('post-lang');

    const tabWriteBtn = root.querySelector('[data-editor-tab="write"]');
    const tabSplitBtn = root.querySelector('[data-editor-tab="split"]');
    const tabPreviewBtn = root.querySelector('[data-editor-tab="preview"]');
    const writePane = root.querySelector('[data-editor-pane="write"]');
    const previewPane = root.querySelector('[data-editor-pane="preview"]');
    const mdToolbar = root.querySelector('[data-md-toolbar]');
    const tableToolbar = root.querySelector('[data-table-toolbar]');
    const tiptapMount = root.querySelector('[data-tiptap-mount]');
    const sourceToggleWrap = root.querySelector('[data-source-toggle-wrap]');
    const sourceModeBtns = root.querySelectorAll('[data-source-mode]');
    const directiveDropdown = root.querySelector('[data-directive-dropdown]');
    const directiveToggle = root.querySelector('[data-directive-toggle]');
    const directiveMenu = root.querySelector('[data-directive-menu]');
    const blockCanvas = root.querySelector('[data-block-canvas]');
    const blockListEl = root.querySelector('[data-block-list]');
    const previewTocEl = root.querySelector('[data-preview-toc]');
    const previewBodyEl = root.querySelector('[data-preview-body]');
    const statsEl = root.querySelector('[data-editor-stats]');
    const editorForm = root.closest('form');

    const hasTiptap = Boolean(window.HiderTiptap && tiptapMount);
    let tiptap = null;
    let sourceMode = 'visual';
    let syncingFromTiptap = false;
    let uploadAndInsertImage = null;
    let activeTabMode = 'write';
    let splitPreviewTimer = null;
    let scheduleSplitPreview = () => {};

    const isVisualActive = () => Boolean(tiptap && formatSelect.value === 'markdown' && sourceMode === 'visual');

    /** @type {Array<{type: string, data: Record<string, any>}>} */
    let blocks = [];

    // ------------------------------------------------------------------------
    // Turkish-aware Auto Slug Preview (only while slug is untouched)
    // ------------------------------------------------------------------------
    const TR_MAP = {
        'Ç': 'c', 'ç': 'c', 'Ğ': 'g', 'ğ': 'g', 'İ': 'i', 'I': 'i', 'ı': 'i',
        'Ö': 'o', 'ö': 'o', 'Ş': 's', 'ş': 's', 'Ü': 'u', 'ü': 'u',
    };

    const slugify = (str) => str
        .trim()
        .replace(/[ÇçĞğİIıÖöŞşÜü]/g, (ch) => TR_MAP[ch] || ch)
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, '-')
        .replace(/^-+|-+$/g, '')
        .slice(0, 180);

    if (titleInput && slugInput) {
        let slugManual = slugInput.value.trim() !== '';
        slugInput.addEventListener('input', () => {
            slugManual = slugInput.value.trim() !== '';
        });
        titleInput.addEventListener('input', () => {
            if (!slugManual) {
                slugInput.value = slugify(titleInput.value);
            }
        });
    }

    // ------------------------------------------------------------------------
    // Word Count & Reading Time Status Bar
    // ------------------------------------------------------------------------
    const updateStats = () => {
        if (!statsEl) {
            return;
        }
        let text = textarea.value;
        if (formatSelect.value === 'blocks') {
            text = blocks.map((b) => Object.values(b.data || {}).join(' ')).join(' ');
        }
        const cleaned = text.replace(/<[^>]*>/g, ' ').replace(/[#*`>_~|-]/g, ' ').trim();
        const words = cleaned === '' ? 0 : cleaned.split(/\s+/).filter(Boolean).length;
        const mins = Math.max(1, Math.ceil(words / 200));
        statsEl.textContent = `${words} kelime • ~${mins} dk okuma`;
    };

    // ------------------------------------------------------------------------
    // Markdown Toolbar Actions & Shortcuts
    // ------------------------------------------------------------------------
    const wrapSelection = (before, after = '', placeholder = '') => {
        const start = textarea.selectionStart;
        const end = textarea.selectionEnd;
        const selected = textarea.value.slice(start, end) || placeholder;
        const replacement = before + selected + after;
        textarea.setRangeText(replacement, start, end, 'select');
        textarea.focus();
        updateStats();
    };

    const insertLinePrefix = (prefix, placeholder = '') => {
        const start = textarea.selectionStart;
        const end = textarea.selectionEnd;
        const selected = textarea.value.slice(start, end) || placeholder;
        const lines = selected.split('\n').map((line) => prefix + line).join('\n');
        textarea.setRangeText(lines, start, end, 'end');
        textarea.focus();
        updateStats();
    };

    const mdActions = {
        h2: () => insertLinePrefix('## ', 'Bölüm Başlığı'),
        h3: () => insertLinePrefix('### ', 'Alt Başlık'),
        bold: () => wrapSelection('**', '**', 'kalın metin'),
        italic: () => wrapSelection('*', '*', 'italik metin'),
        strike: () => wrapSelection('~~', '~~', 'üstü çizili'),
        code: () => wrapSelection('`', '`', 'kod'),
        codeblock: () => wrapSelection('\n```php\n', '\n```\n', 'echo "Merhaba";'),
        ul: () => insertLinePrefix('- ', 'Liste öğesi'),
        ol: () => insertLinePrefix('1. ', 'Numaralı öğe'),
        quote: () => insertLinePrefix('> ', 'Alıntı metni'),
        callout: () => wrapSelection('\n:::tip\n', '\n:::\n', 'Okuyucular için önemli ipucu...'),
        warning: () => wrapSelection('\n:::warning\n', '\n:::\n', 'Dikkat edilmesi gereken nokta...'),
        note: () => wrapSelection('\n:::note\n', '\n:::\n', 'Kısa bir not ekleyin...'),
        info: () => wrapSelection('\n:::info\n', '\n:::\n', 'Ek bilgi paylaşın...'),
        important: () => wrapSelection('\n:::important\n', '\n:::\n', 'Önemli ayrıntı...'),
        summary: () => wrapSelection('\n:::summary\n', '\n:::\n', '- Ana fikir 1\n- Ana fikir 2'),
        faq: () => wrapSelection('\n:::faq\n### ', '\n:::\n', 'Soru?\nCevap metni.\n\n### İkinci soru?\nİkinci cevap.'),
        steps: () => wrapSelection('\n:::steps\n### ', '\n:::\n', 'Birinci adım\nAçıklama.\n\n### İkinci adım\nAçıklama.'),
        proscons: () => wrapSelection('\n:::pros\n', '\n:::\n\n:::cons\n- Eksi 1\n:::\n', '- Artı 1'),
        link: () => wrapSelection('[', '](https://)', 'bağlantı metni'),
        image: () => wrapSelection('![', '](/uploads/gorsel.webp)', 'görsel açıklaması'),
        embed: () => wrapSelection('\n:::embed ', '\n:::\n', 'https://www.youtube.com/watch?v=VIDEO_ID Video açıklaması'),
        'contact-form': () => wrapSelection('\n:::contact-form\n:::\n', '', ''),
        table: () => wrapSelection('\n| Başlık 1 | Başlık 2 |\n| --- | --- |\n| Değer 1 | Değer 2 |\n', '', ''),
        hr: () => wrapSelection('\n---\n', '', ''),
        paywall: () => wrapSelection('\n[paywall]\n', '', ''),
        undo: () => {
            textarea.focus();
            document.execCommand('undo');
        },
        redo: () => {
            textarea.focus();
            document.execCommand('redo');
        },
    };

    const closeDirectiveMenu = () => {
        if (directiveMenu) directiveMenu.hidden = true;
        if (directiveToggle) directiveToggle.setAttribute('aria-expanded', 'false');
    };

    if (directiveToggle && directiveMenu && directiveDropdown) {
        directiveToggle.addEventListener('click', (event) => {
            event.stopPropagation();
            const open = directiveMenu.hidden;
            directiveMenu.hidden = !open;
            directiveToggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        });
        document.addEventListener('click', (event) => {
            if (!directiveMenu.hidden && event.target instanceof Element && !directiveDropdown.contains(event.target)) {
                closeDirectiveMenu();
            }
        });
        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && !directiveMenu.hidden) {
                closeDirectiveMenu();
                directiveToggle.focus();
            }
        });
    }

    const syncToolbarState = (state) => {
        const visual = isVisualActive();
        if (tableToolbar) {
            tableToolbar.hidden = !(visual && Boolean(state && state.inTable));
        }
        if (!mdToolbar) return;
        const toggleActions = ['h2', 'h3', 'bold', 'italic', 'strike', 'code', 'codeblock', 'ul', 'ol', 'quote', 'link'];
        mdToolbar.querySelectorAll('[data-md-action]').forEach((btn) => {
            const act = btn.getAttribute('data-md-action') || '';
            if (toggleActions.includes(act)) {
                btn.classList.toggle('is-active', Boolean(visual && state && state[act]));
            } else if (act === 'undo') {
                btn.disabled = visual && state ? !state.canUndo : false;
            } else if (act === 'redo') {
                btn.disabled = visual && state ? !state.canRedo : false;
            }
        });
    };

    const runEditorAction = (action) => {
        closeDirectiveMenu();
        if (isVisualActive()) {
            tiptap.runCommand(action);
            syncToolbarState(tiptap.getState());
            return;
        }
        if (mdActions[action]) {
            mdActions[action]();
        }
    };

    if (mdToolbar) {
        mdToolbar.addEventListener('click', (event) => {
            const btn = event.target.closest('[data-md-action]');
            if (!btn) {
                return;
            }
            const action = btn.getAttribute('data-md-action');
            if (action) {
                runEditorAction(action);
            }
        });
    }

    if (tableToolbar) {
        tableToolbar.addEventListener('click', (event) => {
            const btn = event.target.closest('[data-table-action]');
            if (!btn || !isVisualActive()) {
                return;
            }
            const action = btn.getAttribute('data-table-action');
            if (action) {
                tiptap.runCommand(action);
                syncToolbarState(tiptap.getState());
            }
        });
    }

    textarea.addEventListener('keydown', (event) => {
        if (formatSelect.value !== 'markdown') {
            return;
        }
        const mod = event.ctrlKey || event.metaKey;
        if (mod && event.key.toLowerCase() === 'b') {
            event.preventDefault();
            mdActions.bold();
        } else if (mod && event.key.toLowerCase() === 'i') {
            event.preventDefault();
            mdActions.italic();
        } else if (mod && event.key.toLowerCase() === 'k') {
            event.preventDefault();
            event.stopPropagation();
            mdActions.link();
        } else if (event.key === 'Tab') {
            event.preventDefault();
            wrapSelection('  ', '', '');
        }
    });

    textarea.addEventListener('input', updateStats);

    // ------------------------------------------------------------------------
    // Lightweight Block Editor (Zero-Dependency JSON Block Builder)
    // ------------------------------------------------------------------------
    const BLOCK_LABELS = {
        heading: 'Başlık (H2/H3)',
        paragraph: 'Paragraf',
        callout: 'Bilgi / Uyarı Kutusu',
        list: 'Liste',
        code: 'Kod Bloğu',
        quote: 'Alıntı',
        image: 'Görsel',
        faq: 'SSS (FAQ)',
        divider: 'Ayırıcı Çizgi',
    };

    const defaultBlockData = (type) => {
        switch (type) {
            case 'heading': return { level: 2, text: '' };
            case 'paragraph': return { text: '' };
            case 'callout': return { tone: 'tip', title: 'İpucu', text: '' };
            case 'list': return { style: 'unordered', items: [''] };
            case 'code': return { language: 'php', code: '' };
            case 'quote': return { text: '', citation: '' };
            case 'image': return { url: '', alt: '', caption: '' };
            case 'faq': return { question: '', answer: '' };
            case 'divider': return {};
            default: return { text: '' };
        }
    };

    const parseMarkdownToBlocks = (md) => {
        const chunks = md.replace(/\r\n/g, '\n').split(/\n{2,}/).map((c) => c.trim()).filter(Boolean);
        if (chunks.length === 0) {
            return [{ type: 'paragraph', data: { text: '' } }];
        }
        return chunks.map((chunk) => {
            const hMatch = chunk.match(/^(#{2,4})\s+(.+)$/);
            if (hMatch) {
                return { type: 'heading', data: { level: hMatch[1].length, text: hMatch[2].trim() } };
            }
            const codeMatch = chunk.match(/^```([a-zA-Z0-9_+-]*)\n([\s\S]*?)\n```$/);
            if (codeMatch) {
                return { type: 'code', data: { language: codeMatch[1] || '', code: codeMatch[2] } };
            }
            if (/^---+$/.test(chunk)) {
                return { type: 'divider', data: {} };
            }
            if (chunk.split('\n').every((l) => /^[-*+]\s+/.test(l))) {
                return {
                    type: 'list',
                    data: { style: 'unordered', items: chunk.split('\n').map((l) => l.replace(/^[-*+]\s+/, '').trim()) },
                };
            }
            return { type: 'paragraph', data: { text: chunk } };
        });
    };

    const loadBlocksFromTextarea = () => {
        const raw = textarea.value.trim();
        if (raw === '') {
            blocks = [{ type: 'paragraph', data: { text: '' } }];
            return;
        }
        try {
            const parsed = JSON.parse(raw);
            if (Array.isArray(parsed)) {
                blocks = parsed.filter((b) => b && typeof b === 'object' && typeof b.type === 'string');
                if (blocks.length === 0) {
                    blocks = [{ type: 'paragraph', data: { text: '' } }];
                }
                return;
            }
        } catch {
            // Convert existing Markdown text cleanly into initial blocks
        }
        blocks = parseMarkdownToBlocks(raw);
    };

    const syncBlocksToTextarea = () => {
        textarea.value = JSON.stringify(blocks, null, 2);
        updateStats();
    };

    const blocksToMarkdown = (list) => {
        if (!Array.isArray(list) || list.length === 0) {
            return '';
        }

        const out = [];
        list.forEach((block) => {
            if (!block || typeof block !== 'object') {
                return;
            }
            const d = block.data || {};
            switch (block.type) {
                case 'heading': {
                    const lvl = Math.min(4, Math.max(2, Number(d.level || 2)));
                    const txt = String(d.text || '').trim();
                    if (txt !== '') out.push('#'.repeat(lvl) + ' ' + txt);
                    break;
                }
                case 'paragraph': {
                    const txt = String(d.text || '').trim();
                    if (txt !== '') out.push(txt);
                    break;
                }
                case 'callout': {
                    const tone = ['note', 'tip', 'important', 'warning', 'info'].includes(d.tone) ? d.tone : 'tip';
                    const title = String(d.title || '').trim();
                    const body = String(d.text || '').trim();
                    out.push(`:::${tone}${title !== '' ? ' ' + title : ''}\n${body}\n:::`);
                    break;
                }
                case 'list': {
                    const items = Array.isArray(d.items) ? d.items : [];
                    if (items.length > 0) {
                        const ordered = d.style === 'ordered';
                        out.push(items.map((item, idx) => (ordered ? `${idx + 1}. ` : '- ') + String(item)).join('\n'));
                    }
                    break;
                }
                case 'code': {
                    const lang = String(d.language || '').trim();
                    const code = String(d.code || '');
                    out.push('```' + lang + '\n' + code + '\n```');
                    break;
                }
                case 'quote': {
                    const lines = String(d.text || '').split('\n').map((l) => '> ' + l).join('\n');
                    const cite = String(d.citation || '').trim();
                    out.push(cite !== '' ? `${lines}\n> — ${cite}` : lines);
                    break;
                }
                case 'image': {
                    const url = String(d.url || '').trim();
                    const alt = String(d.alt || '').trim();
                    if (url !== '') out.push(`![${alt}](${url})`);
                    break;
                }
                case 'faq': {
                    const q = String(d.question || '').trim();
                    const a = String(d.answer || '').trim();
                    if (q !== '' || a !== '') out.push(`:::faq\n### ${q}\n${a}\n:::`);
                    break;
                }
                case 'divider':
                    out.push('---');
                    break;
                case 'paywall':
                    out.push('[paywall]');
                    break;
            }
        });

        return out.join('\n\n');
    };

    const createEl = (tag, attrs = {}, text = '') => {
        const el = document.createElement(tag);
        for (const [k, v] of Object.entries(attrs)) {
            if (k === 'class') {
                el.className = v;
            } else {
                el.setAttribute(k, String(v));
            }
        }
        if (text !== '') {
            el.textContent = text;
        }
        return el;
    };

    const renderBlockFields = (block, index) => {
        const wrap = createEl('div', { class: 'stack-sm' });
        const d = block.data || (block.data = {});

        const bindInput = (input, key, transform = (v) => v) => {
            input.addEventListener('input', () => {
                d[key] = transform(input.value);
                syncBlocksToTextarea();
            });
            return input;
        };

        if (block.type === 'heading') {
            const row = createEl('div', { class: 'block-row' });
            const sel = createEl('select', { 'aria-label': 'Başlık seviyesi' });
            [2, 3, 4].forEach((lvl) => {
                const opt = createEl('option', { value: String(lvl) }, `H${lvl}`);
                if (Number(d.level || 2) === lvl) opt.selected = true;
                sel.appendChild(opt);
            });
            bindInput(sel, 'level', (v) => Number(v));

            const inp = createEl('input', { type: 'text', placeholder: 'Başlık metni...', value: d.text || '' });
            bindInput(inp, 'text');
            row.append(sel, inp);
            wrap.appendChild(row);
        } else if (block.type === 'paragraph') {
            const ta = createEl('textarea', { rows: '3', placeholder: 'Paragraf metni (inline **kalın**, *italik*, [link](url) destekler)...' });
            ta.value = d.text || '';
            bindInput(ta, 'text');
            wrap.appendChild(ta);
        } else if (block.type === 'callout') {
            const row = createEl('div', { class: 'block-row' });
            const sel = createEl('select');
            [['note', 'Not'], ['tip', 'İpucu'], ['important', 'Önemli'], ['warning', 'Uyarı']].forEach(([val, lbl]) => {
                const opt = createEl('option', { value: val }, lbl);
                if ((d.tone || 'tip') === val) opt.selected = true;
                sel.appendChild(opt);
            });
            bindInput(sel, 'tone');

            const titleInp = createEl('input', { type: 'text', placeholder: 'Kutu başlığı', value: d.title || '' });
            bindInput(titleInp, 'title');
            row.append(sel, titleInp);

            const bodyTa = createEl('textarea', { rows: '2', placeholder: 'Kutu içeriği...' });
            bodyTa.value = d.text || '';
            bindInput(bodyTa, 'text');
            wrap.append(row, bodyTa);
        } else if (block.type === 'list') {
            const sel = createEl('select');
            [['unordered', 'Madde İşaretli Liste'], ['ordered', 'Numaralı Liste']].forEach(([val, lbl]) => {
                const opt = createEl('option', { value: val }, lbl);
                if ((d.style || 'unordered') === val) opt.selected = true;
                sel.appendChild(opt);
            });
            bindInput(sel, 'style');

            const ta = createEl('textarea', { rows: '4', placeholder: 'Her satıra bir liste öğesi yazın...' });
            ta.value = Array.isArray(d.items) ? d.items.join('\n') : String(d.items || '');
            bindInput(ta, 'items', (v) => v.split('\n').map((s) => s.trim()).filter(Boolean));
            wrap.append(sel, ta);
        } else if (block.type === 'code') {
            const langInp = createEl('input', { type: 'text', placeholder: 'Dil (örn. php, js, css, sql)', value: d.language || '' });
            bindInput(langInp, 'language');
            const codeTa = createEl('textarea', { rows: '5', class: 'mono-input', placeholder: 'Kod...' });
            codeTa.value = d.code || '';
            bindInput(codeTa, 'code');
            wrap.append(langInp, codeTa);
        } else if (block.type === 'quote') {
            const ta = createEl('textarea', { rows: '2', placeholder: 'Alıntı metni...' });
            ta.value = d.text || '';
            bindInput(ta, 'text');
            const citeInp = createEl('input', { type: 'text', placeholder: 'Kaynak / Yazar (opsiyonel)', value: d.citation || '' });
            bindInput(citeInp, 'citation');
            wrap.append(ta, citeInp);
        } else if (block.type === 'image') {
            const urlInp = createEl('input', { type: 'text', placeholder: 'Görsel URL (örn. /uploads/kapak.webp)', value: d.url || '' });
            bindInput(urlInp, 'url');
            const row = createEl('div', { class: 'grid-2' });
            const altInp = createEl('input', { type: 'text', placeholder: 'Alt metni (SEO)', value: d.alt || '' });
            bindInput(altInp, 'alt');
            const capInp = createEl('input', { type: 'text', placeholder: 'Alt yazı (opsiyonel)', value: d.caption || '' });
            bindInput(capInp, 'caption');
            row.append(altInp, capInp);
            wrap.append(urlInp, row);
        } else if (block.type === 'faq') {
            const qInp = createEl('input', { type: 'text', placeholder: 'Soru...', value: d.question || '' });
            bindInput(qInp, 'question');
            const aTa = createEl('textarea', { rows: '2', placeholder: 'Cevap...' });
            aTa.value = d.answer || '';
            bindInput(aTa, 'answer');
            wrap.append(qInp, aTa);
        } else if (block.type === 'divider') {
            wrap.appendChild(createEl('hr', { style: 'width:100%;border:0;border-top:1px solid var(--border)' }));
        }

        return wrap;
    };

    const renderBlockList = () => {
        if (!blockListEl) {
            return;
        }
        blockListEl.innerHTML = '';

        blocks.forEach((block, idx) => {
            const card = createEl('div', { class: 'block-card' });
            const head = createEl('div', { class: 'block-head' });
            head.appendChild(createEl('strong', { class: 'block-type-label' }, BLOCK_LABELS[block.type] || block.type));

            const controls = createEl('div', { class: 'row-actions' });
            const mkBtn = (label, title, onClick, disabled = false, danger = false) => {
                const b = createEl('button', {
                    type: 'button',
                    class: danger ? 'btn btn-danger-ghost btn-sm' : 'btn btn-ghost btn-sm',
                    title,
                }, label);
                b.disabled = disabled;
                b.addEventListener('click', onClick);
                return b;
            };

            controls.append(
                mkBtn('↑', 'Yukarı taşı', () => {
                    if (idx > 0) {
                        [blocks[idx - 1], blocks[idx]] = [blocks[idx], blocks[idx - 1]];
                        syncBlocksToTextarea();
                        renderBlockList();
                    }
                }, idx === 0),
                mkBtn('↓', 'Aşağı taşı', () => {
                    if (idx < blocks.length - 1) {
                        [blocks[idx + 1], blocks[idx]] = [blocks[idx], blocks[idx + 1]];
                        syncBlocksToTextarea();
                        renderBlockList();
                    }
                }, idx === blocks.length - 1),
                mkBtn('Sil', 'Bloğu sil', () => {
                    blocks.splice(idx, 1);
                    if (blocks.length === 0) {
                        blocks.push({ type: 'paragraph', data: { text: '' } });
                    }
                    syncBlocksToTextarea();
                    renderBlockList();
                }, false, true),
            );

            head.appendChild(controls);
            card.append(head, renderBlockFields(block, idx));
            blockListEl.appendChild(card);
        });
    };

    if (blockCanvas) {
        blockCanvas.addEventListener('click', (event) => {
            const addBtn = event.target.closest('[data-add-block]');
            if (!addBtn) {
                return;
            }
            const type = addBtn.getAttribute('data-add-block');
            if (!type) {
                return;
            }
            blocks.push({ type, data: defaultBlockData(type) });
            syncBlocksToTextarea();
            renderBlockList();
        });
    }

    // ------------------------------------------------------------------------
    // Sync Format Mode (Visual Tiptap / Markdown Source / Blocks / HTML)
    // ------------------------------------------------------------------------
    const ensureTiptap = () => {
        if (!hasTiptap) return null;
        if (!tiptap) {
            tiptap = window.HiderTiptap.mount({
                element: tiptapMount,
                initialMarkdown: textarea.value,
                onMarkdownChange: (md) => {
                    syncingFromTiptap = true;
                    try {
                        if (textarea.value !== md) {
                            textarea.value = md;
                            textarea.dispatchEvent(new Event('input', { bubbles: true }));
                        }
                    } finally {
                        syncingFromTiptap = false;
                    }
                    updateStats();
                    scheduleSplitPreview();
                },
                onSelectionChange: (state) => {
                    syncToolbarState(state);
                },
                onImageDropOrPaste: (files) => {
                    if (!uploadAndInsertImage) return;
                    (async () => {
                        for (const file of files) {
                            await uploadAndInsertImage(file);
                        }
                    })();
                },
            });
        }
        return tiptap;
    };

    const updateModeButtons = () => {
        sourceModeBtns.forEach((btn) => {
            btn.classList.toggle('active', btn.getAttribute('data-source-mode') === sourceMode);
        });
    };

    let prevMode = formatSelect.value;
    const syncMode = () => {
        const mode = formatSelect.value;
        const isBlocks = mode === 'blocks';
        const isMarkdown = mode === 'markdown';

        if (prevMode === 'blocks' && isMarkdown) {
            try {
                const parsed = JSON.parse(textarea.value.trim());
                if (Array.isArray(parsed)) {
                    textarea.value = blocksToMarkdown(parsed);
                }
            } catch {
                // Keep textarea content if it wasn't valid JSON
            }
        }

        if (mdToolbar) {
            mdToolbar.hidden = !isMarkdown;
        }
        if (sourceToggleWrap) {
            sourceToggleWrap.hidden = !isMarkdown || !hasTiptap;
        }
        if (blockCanvas) {
            blockCanvas.hidden = !isBlocks;
        }

        const useVisual = isMarkdown && hasTiptap && sourceMode === 'visual';
        if (tiptapMount) {
            tiptapMount.hidden = !useVisual;
        }
        textarea.hidden = isBlocks || useVisual;

        if (useVisual) {
            const ed = ensureTiptap();
            if (ed) {
                ed.setMarkdown(textarea.value);
                syncToolbarState(ed.getState());
            }
        } else {
            syncToolbarState(null);
        }

        if (isBlocks) {
            loadBlocksFromTextarea();
            syncBlocksToTextarea();
            renderBlockList();
        }
        updateModeButtons();
        prevMode = mode;
        updateStats();
    };

    sourceModeBtns.forEach((btn) => {
        btn.addEventListener('click', () => {
            const next = btn.getAttribute('data-source-mode') === 'source' ? 'source' : 'visual';
            if (next === sourceMode || !hasTiptap || formatSelect.value !== 'markdown') {
                return;
            }
            if (sourceMode === 'visual' && tiptap) {
                textarea.value = tiptap.getMarkdown();
            }
            sourceMode = next;
            syncMode();
            if (sourceMode === 'source') {
                textarea.focus();
            } else if (tiptap) {
                tiptap.focus();
            }
        });
    });

    if (editorForm) {
        editorForm.addEventListener('submit', () => {
            if (isVisualActive()) {
                textarea.value = tiptap.getMarkdown();
            } else if (formatSelect.value === 'blocks') {
                syncBlocksToTextarea();
            }
        });
    }

    formatSelect.addEventListener('change', syncMode);
    syncMode();

    // ------------------------------------------------------------------------
    // Server-Side Live Preview + Zero-JS TOC Tab
    // ------------------------------------------------------------------------
    const cleanPreviewHtml = (html) => {
        if (!html || typeof html !== 'string') return '';
        try {
            const parser = new DOMParser();
            const doc = parser.parseFromString(html, 'text/html');

            // 1. Remove dangerous and executable elements completely
            const dropTags = [
                'script', 'style', 'link', 'meta', 'base', 'object',
                'embed', 'form', 'svg', 'math', 'template', 'noscript',
                'applet', 'frame', 'frameset',
            ];
            dropTags.forEach((tag) => {
                doc.querySelectorAll(tag).forEach((el) => el.remove());
            });

            // 2. Validate iframes: allow only trusted YouTube / Vimeo embeds with enforced sandbox
            doc.querySelectorAll('iframe').forEach((iframe) => {
                const src = (iframe.getAttribute('src') || '').trim();
                const isYt = /^https:\/\/(?:www\.)?(?:youtube\.com|youtube-nocookie\.com)\/embed\/[a-zA-Z0-9_\-\?&=]+$/i.test(src);
                const isVimeo = /^https:\/\/player\.vimeo\.com\/video\/[0-9]+(?:\?[a-zA-Z0-9_\-&=]+)?$/i.test(src);
                if (!isYt && !isVimeo) {
                    iframe.remove();
                    return;
                }
                iframe.innerHTML = '';
                iframe.removeAttribute('srcdoc');
                iframe.setAttribute('loading', 'lazy');
                iframe.setAttribute('sandbox', 'allow-scripts allow-same-origin allow-presentation');
                iframe.setAttribute('referrerpolicy', 'strict-origin-when-cross-origin');
            });

            // 3. Inspect every remaining element and attribute
            doc.querySelectorAll('*').forEach((el) => {
                Array.from(el.attributes).forEach((attr) => {
                    const name = attr.name.toLowerCase();
                    const valClean = attr.value.replace(/[\s\x00-\x1f]+/g, '').toLowerCase();

                    // Strip any inline event handler
                    if (name.startsWith('on')) {
                        el.removeAttribute(attr.name);
                        return;
                    }

                    // Strip formaction, xlink:href, or srcdoc
                    if (name === 'formaction' || name.startsWith('xlink:') || name === 'srcdoc') {
                        el.removeAttribute(attr.name);
                        return;
                    }

                    // Strict URL protocol validation
                    if (['href', 'src', 'cite', 'action', 'data', 'poster'].includes(name)) {
                        const isSafeProtocol = /^(?:https?:\/\/|\/|#|\?|mailto:|tel:)/i.test(valClean);
                        const isDangerous = /^(?:javascript|vbscript|data|file|blob|about):/i.test(valClean);
                        if (!isSafeProtocol || isDangerous) {
                            el.removeAttribute(attr.name);
                        }
                    }
                });
            });

            return doc.body.innerHTML;
        } catch {
            return '';
        }
    };

    const loadPreviewContent = async () => {
        if (!previewUrl || !window.HiderAdmin) {
            return;
        }

        if (isVisualActive()) {
            textarea.value = tiptap.getMarkdown();
        } else if (formatSelect.value === 'blocks') {
            syncBlocksToTextarea();
        }

        if (previewBodyEl && activeTabMode !== 'split') {
            previewBodyEl.innerHTML = '<div class="empty-state">Sunucu önizlemesi ve TOC oluşturuluyor...</div>';
        }
        if (previewTocEl && activeTabMode !== 'split') {
            previewTocEl.innerHTML = '';
        }

        try {
            const res = await window.HiderAdmin.request(previewUrl, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    content: textarea.value,
                    content_format: formatSelect.value,
                    lang: langSelect ? langSelect.value : 'tr',
                }),
            });
            const data = await res.json();
            if (!res.ok) {
                throw new Error(data.error || 'Önizleme alınamadı.');
            }
            if (previewTocEl) {
                previewTocEl.innerHTML = cleanPreviewHtml(data.toc_html || '') || '<div class="sub-path">Otomatik İçindekiler Tablosu (TOC) en az 2 adet H2/H3 başlık eklendiğinde oluşur.</div>';
            }
            if (previewBodyEl) {
                const safeHtml = cleanPreviewHtml(data.html || '');
                previewBodyEl.innerHTML = safeHtml || '<div class="empty-state">Önizlenecek içerik yok.</div>';
            }
            if (statsEl && typeof data.word_count === 'number') {
                statsEl.textContent = `${data.word_count} kelime • ~${data.reading_time} dk okuma • ${(data.toc_items || []).length} TOC başlığı`;
            }
        } catch (err) {
            if (previewBodyEl) {
                previewBodyEl.textContent = 'Önizleme hatası: ' + (err instanceof Error ? err.message : String(err));
            }
        }
    };

    const showTab = async (tab) => {
        activeTabMode = tab === 'preview' || tab === 'split' ? tab : 'write';
        const showWrite = activeTabMode === 'write' || activeTabMode === 'split';
        const showPreview = activeTabMode === 'preview' || activeTabMode === 'split';

        if (tabWriteBtn) tabWriteBtn.classList.toggle('active', activeTabMode === 'write');
        if (tabSplitBtn) tabSplitBtn.classList.toggle('active', activeTabMode === 'split');
        if (tabPreviewBtn) tabPreviewBtn.classList.toggle('active', activeTabMode === 'preview');
        if (writePane) writePane.hidden = !showWrite;
        if (previewPane) previewPane.hidden = !showPreview;
        root.classList.toggle('editor-split', activeTabMode === 'split');

        if (!showPreview) {
            return;
        }
        await loadPreviewContent();
    };

    if (tabWriteBtn) tabWriteBtn.addEventListener('click', () => showTab('write'));
    if (tabSplitBtn) tabSplitBtn.addEventListener('click', () => showTab('split'));
    if (tabPreviewBtn) tabPreviewBtn.addEventListener('click', () => showTab('preview'));

    scheduleSplitPreview = () => {
        if (activeTabMode !== 'split') {
            return;
        }
        clearTimeout(splitPreviewTimer);
        splitPreviewTimer = setTimeout(() => {
            loadPreviewContent();
        }, 450);
    };

    textarea.addEventListener('input', () => {
        if (!syncingFromTiptap && isVisualActive()) {
            tiptap.setMarkdown(textarea.value);
        }
        scheduleSplitPreview();
    });

    // ------------------------------------------------------------------------
    // Smart Internal Linking Assistant (1-click insert at cursor)
    // ------------------------------------------------------------------------
    const linkWidget = document.getElementById('internal-links-widget');
    const fetchLinksBtn = document.getElementById('fetch-internal-links');
    const linksListEl = document.getElementById('internal-links-list');

    if (linkWidget && fetchLinksBtn && linksListEl && window.HiderAdmin) {
        const linksUrl = linkWidget.getAttribute('data-links-url') || '';
        const postId = Number(linkWidget.getAttribute('data-post-id') || '0');

        fetchLinksBtn.addEventListener('click', async () => {
            if (!linksUrl) return;
            fetchLinksBtn.disabled = true;
            linksListEl.innerHTML = '<span class="sub-path">İlgili yazılar analiz ediliyor...</span>';

            try {
                const res = await window.HiderAdmin.request(linksUrl, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        title: titleInput ? titleInput.value : '',
                        content: textarea.value,
                        lang: langSelect ? langSelect.value : 'tr',
                        post_id: postId,
                    }),
                });
                const data = await res.json();
                const items = Array.isArray(data.suggestions) ? data.suggestions : [];

                linksListEl.innerHTML = '';
                if (items.length === 0) {
                    linksListEl.innerHTML = '<span class="sub-path">Henüz eşleşen yayınlanmış yazı bulunamadı.</span>';
                    return;
                }

                items.forEach((item) => {
                    const row = createEl('div', { class: 'rev-item' });
                    const meta = createEl('div');
                    meta.appendChild(createEl('strong', {}, item.title));
                    meta.appendChild(createEl('div', { class: 'sub-path' }, item.url));

                    const addBtn = createEl('button', { type: 'button', class: 'btn btn-ghost btn-sm' }, '+ Ekle');
                    addBtn.addEventListener('click', () => {
                        if (isVisualActive()) {
                            tiptap.insertLink(item.url, item.title);
                        } else if (formatSelect.value === 'blocks') {
                            blocks.push({ type: 'paragraph', data: { text: item.markdown_link } });
                            syncBlocksToTextarea();
                            renderBlockList();
                        } else {
                            wrapSelection(item.markdown_link, '', '');
                        }
                    });

                    row.append(meta, addBtn);
                    linksListEl.appendChild(row);
                });
            } catch {
                linksListEl.innerHTML = '<span class="sub-path">Link önerileri alınamadı.</span>';
            } finally {
                fetchLinksBtn.disabled = false;
            }
        });
    }

    // ------------------------------------------------------------------------
    // BYOK AI Assistant (1-click SEO Meta, 30s TL;DR, FAQ JSON-LD & Translate)
    // ------------------------------------------------------------------------
    const aiWidget = document.getElementById('ai-assistant-widget');
    const aiStatusEl = document.getElementById('ai-assistant-status');
    const aiTargetLangEl = document.getElementById('ai-target-lang');

    if (aiWidget && aiStatusEl && window.HiderAdmin) {
        const aiUrl = aiWidget.getAttribute('data-ai-url') || '';
        const aiPostId = Number(aiWidget.getAttribute('data-post-id') || '0');
        const aiPostType = aiWidget.getAttribute('data-post-type') || 'post';

        const seoTitleEl = document.getElementById('seo-title');
        const seoDescEl = document.getElementById('seo-desc');
        const tldrEl = document.getElementById('post-tldr');
        const excerptEl = document.getElementById('post-excerpt');
        const schemaTypeEl = document.getElementById('schema-type');
        const schemaDataEl = document.getElementById('schema-data');

        aiWidget.querySelectorAll('[data-ai-action]').forEach((btn) => {
            btn.addEventListener('click', async () => {
                const action = btn.getAttribute('data-ai-action') || '';
                if (!aiUrl || !action) return;

                btn.disabled = true;
                aiStatusEl.textContent = 'AI yanıtı üretiliyor...';

                try {
                    const res = await window.HiderAdmin.request(aiUrl, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({
                            action,
                            post_id: aiPostId,
                            type: aiPostType,
                            title: titleInput ? titleInput.value : '',
                            content: textarea.value,
                            content_format: formatSelect ? formatSelect.value : 'markdown',
                            lang: langSelect ? langSelect.value : 'tr',
                            target_lang: aiTargetLangEl ? aiTargetLangEl.value : 'en',
                            excerpt: excerptEl ? excerptEl.value : '',
                            tldr_summary: tldrEl ? tldrEl.value : '',
                            seo_title: seoTitleEl ? seoTitleEl.value : '',
                            seo_description: seoDescEl ? seoDescEl.value : '',
                        }),
                    });

                    const data = await res.json();
                    if (!res.ok || !data.ok) {
                        aiStatusEl.textContent = 'Hata: ' + (data.error || 'AI isteği başarısız.');
                        return;
                    }

                    const setField = (el, nextVal, eventType = 'input') => {
                        if (!el) return;
                        el.value = nextVal;
                        el.dispatchEvent(new Event(eventType, { bubbles: true }));
                    };

                    if (action === 'seo') {
                        if (data.seo_title) setField(seoTitleEl, data.seo_title);
                        if (data.seo_description) setField(seoDescEl, data.seo_description);
                        aiStatusEl.textContent = 'SEO başlığı ve meta açıklama alanlara uygulandı.';
                    } else if (action === 'tldr') {
                        if (data.tldr_summary) setField(tldrEl, data.tldr_summary);
                        if (excerptEl && !excerptEl.value.trim() && data.excerpt) setField(excerptEl, data.excerpt);
                        aiStatusEl.textContent = '30 saniyelik TL;DR özeti uygulandı.';
                    } else if (action === 'faq') {
                        setField(schemaTypeEl, 'FAQPage', 'change');
                        if (data.schema_data_json) setField(schemaDataEl, data.schema_data_json);
                        aiStatusEl.textContent = `${(data.faq || []).length} adet SSS (FAQPage JSON-LD) eklendi.`;
                    } else if (action === 'translate_create' && data.edit_url) {
                        aiStatusEl.innerHTML = '';
                        const link = createEl('a', { href: data.edit_url, class: 'btn btn-primary btn-sm' }, `${String(data.target_lang || '').toUpperCase()} Taslağı Aç →`);
                        aiStatusEl.append(createEl('span', {}, 'Çeviri taslağı oluşturuldu: '), link);
                    }
                } catch {
                    aiStatusEl.textContent = 'AI sunucusuna bağlanırken hata oluştu.';
                } finally {
                    btn.disabled = false;
                }
            });
        });
    }

    // ------------------------------------------------------------------------
    // Media Picker Modal + Drag/Drop & Clipboard Paste Upload
    // ------------------------------------------------------------------------
    const mediaApiUrl = root.getAttribute('data-media-url') || '';
    const mediaUploadUrl = root.getAttribute('data-media-upload-url') || '';
    const pickerDialog = document.getElementById('media-picker-dialog');
    const pickerGrid = document.getElementById('media-picker-grid');
    const pickerStatus = document.getElementById('media-picker-status');
    const pickerSearch = document.getElementById('media-picker-search');
    const pickerUpload = document.getElementById('media-picker-upload');
    const pickerPager = document.getElementById('media-picker-pagination');
    const featuredSelect = document.getElementById('featured-image-select');
    const featuredPreview = document.getElementById('featured-preview');
    let pickerTarget = 'content';
    let pickerSearchTimer = null;

    const updateFeaturedPreview = (path, alt) => {
        if (!featuredPreview) return;
        featuredPreview.innerHTML = '';
        if (path) {
            featuredPreview.appendChild(createEl('img', { src: path, alt: alt || 'Öne çıkan görsel' }));
        } else {
            featuredPreview.appendChild(createEl('span', { class: 'sub-path' }, 'Öne çıkan görsel seçilmedi'));
        }
    };

    if (featuredSelect) {
        featuredSelect.addEventListener('change', () => {
            const opt = featuredSelect.options[featuredSelect.selectedIndex];
            const path = opt ? (opt.getAttribute('data-path') || '') : '';
            updateFeaturedPreview(path, opt ? opt.textContent : '');
        });
    }

    const insertMediaIntoContent = (item) => {
        const alt = (item.alt_text || item.filename || 'görsel').replace(/[\[\]]/g, '');
        const path = String(item.path || '');
        if (!path) return;
        const isImg = String(item.mime_type || '').startsWith('image/');
        if (isVisualActive()) {
            if (isImg) {
                tiptap.insertImage(path, alt);
            } else {
                tiptap.insertLink(path, alt);
            }
        } else if (formatSelect && formatSelect.value === 'blocks') {
            blocks.push({ type: 'image', data: { url: path, alt } });
            syncBlocksToTextarea();
            renderBlockList();
        } else {
            const md = isImg ? `![${alt}](${path})` : `[${alt}](${path})`;
            wrapSelection(md, '', '');
        }
    };

    const selectMediaItem = (item) => {
        if (pickerTarget === 'featured' && featuredSelect) {
            const idStr = String(item.id || '');
            if (idStr) {
                let opt = Array.from(featuredSelect.options).find((o) => o.value === idStr);
                if (!opt) {
                    opt = createEl('option', { value: idStr, 'data-path': item.path || '' }, item.filename || ('Medya #' + idStr));
                    featuredSelect.appendChild(opt);
                }
                featuredSelect.value = idStr;
                updateFeaturedPreview(item.path || '', item.alt_text || item.filename || '');
            }
        } else {
            insertMediaIntoContent(item);
        }
        if (pickerDialog && typeof pickerDialog.close === 'function') {
            pickerDialog.close();
        }
    };

    const loadMediaPicker = async (page = 1, q = '') => {
        if (!pickerGrid || !mediaApiUrl || !window.HiderAdmin) return;
        if (pickerStatus) pickerStatus.textContent = 'Medya yükleniyor...';
        pickerGrid.innerHTML = '';
        if (pickerPager) pickerPager.innerHTML = '';

        try {
            const url = new URL(mediaApiUrl, window.location.origin);
            url.searchParams.set('json', '1');
            url.searchParams.set('page', String(page));
            if (q) url.searchParams.set('q', q);

            const res = await window.HiderAdmin.request(url.toString());
            const data = await res.json();
            const items = Array.isArray(data.items) ? data.items : [];
            if (pickerStatus) {
                pickerStatus.textContent = items.length ? `Toplam ${data.total || items.length} öğe` : 'Eşleşen medya bulunamadı.';
            }

            items.forEach((item) => {
                const card = createEl('button', { type: 'button', class: 'media-picker-item' });
                if (String(item.mime_type || '').startsWith('image/') && item.path) {
                    card.appendChild(createEl('img', { src: item.path, alt: item.alt_text || item.filename || '', loading: 'lazy' }));
                } else {
                    card.appendChild(createEl('div', { class: 'media-picker-doc' }, 'PDF / Dosya'));
                }
                card.appendChild(createEl('span', { class: 'media-picker-name' }, item.filename || ('#' + item.id)));
                card.addEventListener('click', () => selectMediaItem(item));
                pickerGrid.appendChild(card);
            });

            if (pickerPager && data.last_page > 1) {
                const cur = Number(data.current_page || 1);
                if (cur > 1) {
                    const prevBtn = createEl('button', { type: 'button', class: 'btn btn-ghost btn-sm' }, '← Önceki');
                    prevBtn.addEventListener('click', () => loadMediaPicker(cur - 1, q));
                    pickerPager.appendChild(prevBtn);
                }
                if (cur < Number(data.last_page)) {
                    const nextBtn = createEl('button', { type: 'button', class: 'btn btn-ghost btn-sm' }, 'Sonraki →');
                    nextBtn.addEventListener('click', () => loadMediaPicker(cur + 1, q));
                    pickerPager.appendChild(nextBtn);
                }
            }
        } catch {
            if (pickerStatus) pickerStatus.textContent = 'Medya listesi yüklenemedi.';
        }
    };

    const uploadMediaFile = async (file) => {
        if (!mediaUploadUrl || !window.HiderAdmin || !file) return null;
        const fd = new FormData();
        fd.append('file', file);
        const res = await window.HiderAdmin.request(mediaUploadUrl, {
            method: 'POST',
            body: fd,
        });
        const data = await res.json();
        if (!res.ok || !data.ok || !data.media) {
            throw new Error(data.error || 'Yükleme başarısız.');
        }
        return data.media;
    };

    if (pickerDialog) {
        document.querySelectorAll('[data-open-media-picker]').forEach((btn) => {
            btn.addEventListener('click', () => {
                pickerTarget = btn.getAttribute('data-open-media-picker') || 'content';
                if (typeof pickerDialog.showModal === 'function') {
                    pickerDialog.showModal();
                } else {
                    pickerDialog.setAttribute('open', 'open');
                }
                loadMediaPicker(1, pickerSearch ? pickerSearch.value.trim() : '');
            });
        });

        const closeBtn = pickerDialog.querySelector('[data-media-picker-close]');
        if (closeBtn) {
            closeBtn.addEventListener('click', () => {
                if (typeof pickerDialog.close === 'function') {
                    pickerDialog.close();
                } else {
                    pickerDialog.removeAttribute('open');
                }
            });
        }

        if (pickerSearch) {
            pickerSearch.addEventListener('input', () => {
                clearTimeout(pickerSearchTimer);
                pickerSearchTimer = setTimeout(() => {
                    loadMediaPicker(1, pickerSearch.value.trim());
                }, 250);
            });
        }

        if (pickerUpload) {
            pickerUpload.addEventListener('change', async () => {
                const file = pickerUpload.files && pickerUpload.files[0];
                if (!file) return;
                if (pickerStatus) pickerStatus.textContent = 'Görsel yükleniyor ve optimize ediliyor...';
                try {
                    const media = await uploadMediaFile(file);
                    if (media) {
                        selectMediaItem(media);
                    }
                } catch (err) {
                    if (pickerStatus) pickerStatus.textContent = 'Hata: ' + (err.message || 'Yüklenemedi.');
                } finally {
                    pickerUpload.value = '';
                }
            });
        }
    }

    if (textarea && mediaUploadUrl) {
        const handleEditorFileUpload = async (file) => {
            if (!file || !String(file.type || '').startsWith('image/')) return;
            try {
                const media = await uploadMediaFile(file);
                if (media) {
                    insertMediaIntoContent(media);
                }
            } catch {
                // Silent fallback if upload fails
            }
        };
        uploadAndInsertImage = handleEditorFileUpload;

        textarea.addEventListener('dragover', (event) => {
            if (event.dataTransfer && Array.from(event.dataTransfer.types || []).includes('Files')) {
                event.preventDefault();
                textarea.classList.add('drop-active');
            }
        });
        textarea.addEventListener('dragleave', () => textarea.classList.remove('drop-active'));
        textarea.addEventListener('drop', async (event) => {
            textarea.classList.remove('drop-active');
            const files = event.dataTransfer && event.dataTransfer.files ? Array.from(event.dataTransfer.files) : [];
            const imageFiles = files.filter((f) => String(f.type || '').startsWith('image/'));
            if (imageFiles.length === 0) return;
            event.preventDefault();
            for (const file of imageFiles) {
                await handleEditorFileUpload(file);
            }
        });
        textarea.addEventListener('paste', async (event) => {
            const items = event.clipboardData && event.clipboardData.items ? Array.from(event.clipboardData.items) : [];
            const imageItems = items.filter((it) => it.kind === 'file' && String(it.type || '').startsWith('image/'));
            if (imageItems.length === 0) return;
            event.preventDefault();
            for (const item of imageItems) {
                const file = item.getAsFile();
                if (file) {
                    await handleEditorFileUpload(file);
                }
            }
        });
    }

    // ------------------------------------------------------------------------
    // Revision Diff Viewer Dialog
    // ------------------------------------------------------------------------
    const diffDialog = document.getElementById('revision-diff-dialog');
    const diffMeta = document.getElementById('revision-diff-meta');
    const diffLinesEl = document.getElementById('revision-diff-lines');

    if (diffDialog && diffLinesEl && window.HiderAdmin) {
        const diffClose = diffDialog.querySelector('[data-rev-diff-close]');
        if (diffClose) {
            diffClose.addEventListener('click', () => {
                if (typeof diffDialog.close === 'function') {
                    diffDialog.close();
                } else {
                    diffDialog.removeAttribute('open');
                }
            });
        }

        document.addEventListener('click', async (event) => {
            const btn = event.target instanceof Element ? event.target.closest('[data-rev-diff-url]') : null;
            if (!btn) return;
            const url = btn.getAttribute('data-rev-diff-url') || '';
            if (!url) return;

            diffLinesEl.innerHTML = '';
            if (diffMeta) diffMeta.textContent = 'Revizyon farkı yükleniyor...';
            if (typeof diffDialog.showModal === 'function') {
                diffDialog.showModal();
            } else {
                diffDialog.setAttribute('open', 'open');
            }

            try {
                const res = await window.HiderAdmin.request(url);
                const data = await res.json();
                if (!res.ok || !data.ok) {
                    throw new Error(data.error || 'Fark alınamadı.');
                }
                if (diffMeta) {
                    diffMeta.textContent = data.title_changed
                        ? `Başlık değişti: "${data.revision_title}" → "${data.current_title}"`
                        : `Başlık aynı: ${data.current_title}`;
                }
                const lines = Array.isArray(data.lines) ? data.lines : [];
                lines.forEach((line) => {
                    const prefix = line.type === 'add' ? '+ ' : (line.type === 'del' ? '- ' : '  ');
                    const cls = line.type === 'add' ? 'diff-line diff-line-add' : (line.type === 'del' ? 'diff-line diff-line-del' : 'diff-line diff-line-ctx');
                    diffLinesEl.appendChild(createEl('div', { class: cls }, prefix + String(line.text ?? '')));
                });
            } catch (err) {
                if (diffMeta) {
                    diffMeta.textContent = 'Hata: ' + (err instanceof Error ? err.message : String(err));
                }
            }
        });
    }
})();
