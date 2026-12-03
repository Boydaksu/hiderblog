import { Node, mergeAttributes } from '@tiptap/core';
import { DIRECTIVE_TYPES, markdownToEditorHtml } from './markdown.js';

function createDom(tag, attrs = {}, text = '') {
  const el = document.createElement(tag);
  for (const [k, v] of Object.entries(attrs)) {
    if (v === null || v === undefined || v === false) continue;
    if (k === 'class') el.className = v;
    else el.setAttribute(k, String(v));
  }
  if (text !== '') el.textContent = text;
  return el;
}

/**
 * Custom Block Container matching HiderBlog `:::type [Title] ... :::` directives.
 */
export const HiderBlock = Node.create({
  name: 'hiderBlock',
  group: 'block',
  content: 'block+',
  defining: true,

  addAttributes() {
    return {
      directive: {
        default: 'tip',
        parseHTML: (el) => (el.getAttribute('data-hb-directive') || 'tip').toLowerCase(),
        renderHTML: (attrs) => ({ 'data-hb-directive': attrs.directive }),
      },
      title: {
        default: '',
        parseHTML: (el) => el.getAttribute('data-hb-title') || '',
        renderHTML: (attrs) => ({ 'data-hb-title': attrs.title }),
      },
    };
  },

  parseHTML() {
    return [{ tag: 'div[data-hb-directive]' }];
  },

  renderHTML({ node, HTMLAttributes }) {
    const dir = String(node.attrs.directive || 'tip').toLowerCase();
    return [
      'div',
      mergeAttributes(HTMLAttributes, {
        class: `hb-node-directive hb-node-directive-${dir}`,
      }),
      0,
    ];
  },

  addNodeView() {
    return ({ node, editor, getPos }) => {
      let currentNode = node;

      const wrapper = createDom('div', {
        class: `hb-node-directive hb-node-directive-${currentNode.attrs.directive}`,
        'data-hb-directive': currentNode.attrs.directive,
      });

      const header = createDom('div', { class: 'hb-node-head', contenteditable: 'false' });

      const select = createDom('select', {
        class: 'hb-node-select',
        'aria-label': 'Blok tipi',
      });
      for (const [key, info] of Object.entries(DIRECTIVE_TYPES)) {
        const opt = createDom('option', { value: key }, `${info.label} (:::${key})`);
        if (key === currentNode.attrs.directive) opt.selected = true;
        select.appendChild(opt);
      }

      const titleInput = createDom('input', {
        type: 'text',
        class: 'hb-node-title-input',
        value: currentNode.attrs.title || '',
        placeholder: (DIRECTIVE_TYPES[currentNode.attrs.directive]?.defaultTitle || 'Başlık') + ' (opsiyonel başlık)',
        'aria-label': 'Blok başlığı',
      });

      const unwrapBtn = createDom(
        'button',
        { type: 'button', class: 'hb-node-remove', title: 'Blok çerçevesini kaldır' },
        'Çıkar',
      );
      const deleteBtn = createDom(
        'button',
        { type: 'button', class: 'hb-node-remove', title: 'Bloğu tamamen sil' },
        'Sil',
      );

      const updateAttrs = (patch) => {
        if (typeof getPos !== 'function') return;
        const pos = getPos();
        if (typeof pos !== 'number') return;
        const tr = editor.state.tr.setNodeMarkup(pos, undefined, {
          ...currentNode.attrs,
          ...patch,
        });
        editor.view.dispatch(tr);
      };

      select.addEventListener('change', () => {
        updateAttrs({ directive: select.value });
      });

      titleInput.addEventListener('input', () => {
        updateAttrs({ title: titleInput.value });
      });

      unwrapBtn.addEventListener('click', () => {
        if (typeof getPos !== 'function') return;
        const pos = getPos();
        if (typeof pos !== 'number') return;
        const { tr } = editor.state;
        const resolvedNode = editor.state.doc.nodeAt(pos);
        if (!resolvedNode) return;
        tr.replaceWith(pos, pos + resolvedNode.nodeSize, resolvedNode.content);
        editor.view.dispatch(tr);
        editor.view.focus();
      });

      deleteBtn.addEventListener('click', () => {
        if (typeof getPos !== 'function') return;
        const pos = getPos();
        if (typeof pos !== 'number') return;
        const resolvedNode = editor.state.doc.nodeAt(pos);
        if (!resolvedNode) return;
        const tr = editor.state.tr.delete(pos, pos + resolvedNode.nodeSize);
        editor.view.dispatch(tr);
        editor.view.focus();
      });

      header.append(select, titleInput, unwrapBtn, deleteBtn);

      const contentDom = createDom('div', { class: 'hb-node-body' });
      wrapper.append(header, contentDom);

      return {
        dom: wrapper,
        contentDOM: contentDom,
        ignoreMutation(mutation) {
          return header.contains(mutation.target);
        },
        update(updatedNode) {
          if (updatedNode.type !== currentNode.type) return false;
          currentNode = updatedNode;
          const dir = String(updatedNode.attrs.directive || 'tip').toLowerCase();
          wrapper.className = `hb-node-directive hb-node-directive-${dir}`;
          wrapper.setAttribute('data-hb-directive', dir);
          if (select.value !== dir) select.value = dir;
          if (document.activeElement !== titleInput && titleInput.value !== (updatedNode.attrs.title || '')) {
            titleInput.value = updatedNode.attrs.title || '';
          }
          titleInput.placeholder =
            (DIRECTIVE_TYPES[dir]?.defaultTitle || 'Başlık') + ' (opsiyonel başlık)';
          return true;
        },
      };
    };
  },

  addCommands() {
    return {
      insertHiderBlock:
        (directive = 'tip', title = '', initialMarkdown = '') =>
        ({ commands }) => {
          const info = DIRECTIVE_TYPES[directive] || DIRECTIVE_TYPES.tip;
          const innerHtml = markdownToEditorHtml(initialMarkdown || info.sample);
          const safeTitle = title ? title.replace(/"/g, '&quot;') : '';
          return commands.insertContent(
            `<div data-hb-directive="${directive}" data-hb-title="${safeTitle}">${innerHtml}</div>`,
          );
        },
    };
  },
});

/**
 * Custom Atom Block matching `:::embed <url> <title> :::`
 */
export const HiderEmbed = Node.create({
  name: 'hiderEmbed',
  group: 'block',
  atom: true,
  draggable: true,

  addAttributes() {
    return {
      url: {
        default: '',
        parseHTML: (el) => el.getAttribute('data-url') || '',
        renderHTML: (attrs) => ({ 'data-url': attrs.url }),
      },
      title: {
        default: '',
        parseHTML: (el) => el.getAttribute('data-title') || '',
        renderHTML: (attrs) => ({ 'data-title': attrs.title }),
      },
    };
  },

  parseHTML() {
    return [{ tag: 'div[data-hb-embed]' }];
  },

  renderHTML({ HTMLAttributes }) {
    return ['div', mergeAttributes(HTMLAttributes, { class: 'hb-node-embed' })];
  },

  addNodeView() {
    return ({ node, editor, getPos }) => {
      let currentNode = node;
      const box = createDom('div', { class: 'hb-node-embed', contenteditable: 'false' });
      const head = createDom('div', { class: 'hb-node-head' });
      const badge = createDom('span', { class: 'hb-node-badge' }, 'Video / Embed (:::embed)');
      const delBtn = createDom('button', { type: 'button', class: 'hb-node-remove' }, 'Sil');
      head.append(badge, delBtn);

      const fields = createDom('div', { class: 'hb-node-embed-fields' });
      const urlInput = createDom('input', {
        type: 'url',
        class: 'hb-node-title-input',
        value: currentNode.attrs.url || '',
        placeholder: 'https://www.youtube.com/watch?v=... veya Vimeo / CodePen adresi',
        'aria-label': 'Embed adresi',
      });
      const titleInput = createDom('input', {
        type: 'text',
        class: 'hb-node-title-input',
        value: currentNode.attrs.title || '',
        placeholder: 'Opsiyonel başlık / açıklama',
        'aria-label': 'Embed başlığı',
      });
      fields.append(urlInput, titleInput);
      box.append(head, fields);

      const updateAttrs = (patch) => {
        if (typeof getPos !== 'function') return;
        const pos = getPos();
        if (typeof pos !== 'number') return;
        const tr = editor.state.tr.setNodeMarkup(pos, undefined, { ...currentNode.attrs, ...patch });
        editor.view.dispatch(tr);
      };

      urlInput.addEventListener('input', () => updateAttrs({ url: urlInput.value }));
      titleInput.addEventListener('input', () => updateAttrs({ title: titleInput.value }));
      delBtn.addEventListener('click', () => {
        if (typeof getPos !== 'function') return;
        const pos = getPos();
        if (typeof pos !== 'number') return;
        const resolved = editor.state.doc.nodeAt(pos);
        if (!resolved) return;
        editor.view.dispatch(editor.state.tr.delete(pos, pos + resolved.nodeSize));
        editor.view.focus();
      });

      return {
        dom: box,
        stopEvent: (event) => box.contains(event.target) && (event.target === urlInput || event.target === titleInput || event.target === delBtn),
        ignoreMutation: () => true,
        update(updatedNode) {
          if (updatedNode.type !== currentNode.type) return false;
          currentNode = updatedNode;
          if (document.activeElement !== urlInput) urlInput.value = updatedNode.attrs.url || '';
          if (document.activeElement !== titleInput) titleInput.value = updatedNode.attrs.title || '';
          return true;
        },
      };
    };
  },
});

/**
 * Custom Atom Block matching `:::contact-form :::`
 */
export const HiderContactForm = Node.create({
  name: 'hiderContactForm',
  group: 'block',
  atom: true,
  draggable: true,

  parseHTML() {
    return [{ tag: 'div[data-hb-contact-form]' }];
  },

  renderHTML({ HTMLAttributes }) {
    return ['div', mergeAttributes(HTMLAttributes, { class: 'hb-node-contact', 'data-hb-contact-form': '1' })];
  },

  addNodeView() {
    return ({ editor, getPos }) => {
      const box = createDom('div', { class: 'hb-node-contact', contenteditable: 'false' });
      const label = createDom('span', { class: 'hb-node-badge' }, 'İletişim Formu (:::contact-form)');
      const delBtn = createDom('button', { type: 'button', class: 'hb-node-remove' }, 'Sil');
      delBtn.addEventListener('click', () => {
        if (typeof getPos !== 'function') return;
        const pos = getPos();
        if (typeof pos !== 'number') return;
        const resolved = editor.state.doc.nodeAt(pos);
        if (!resolved) return;
        editor.view.dispatch(editor.state.tr.delete(pos, pos + resolved.nodeSize));
        editor.view.focus();
      });
      box.append(label, delBtn);
      return { dom: box, ignoreMutation: () => true };
    };
  },
});

/**
 * Custom Atom Block matching `[paywall]`
 */
export const HiderPaywall = Node.create({
  name: 'hiderPaywall',
  group: 'block',
  atom: true,
  draggable: true,

  parseHTML() {
    return [{ tag: 'div[data-hb-paywall]' }];
  },

  renderHTML({ HTMLAttributes }) {
    return ['div', mergeAttributes(HTMLAttributes, { class: 'hb-node-paywall', 'data-hb-paywall': '1' })];
  },

  addNodeView() {
    return ({ editor, getPos }) => {
      const box = createDom('div', { class: 'hb-node-paywall', contenteditable: 'false' });
      const label = createDom('span', { class: 'hb-node-badge' }, 'İçerik Kilidi Kesim Noktası ([paywall])');
      const delBtn = createDom('button', { type: 'button', class: 'hb-node-remove' }, 'Sil');
      delBtn.addEventListener('click', () => {
        if (typeof getPos !== 'function') return;
        const pos = getPos();
        if (typeof pos !== 'number') return;
        const resolved = editor.state.doc.nodeAt(pos);
        if (!resolved) return;
        editor.view.dispatch(editor.state.tr.delete(pos, pos + resolved.nodeSize));
        editor.view.focus();
      });
      box.append(label, delBtn);
      return { dom: box, ignoreMutation: () => true };
    };
  },
});
