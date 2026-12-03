import { Editor } from '@tiptap/core';
import StarterKit from '@tiptap/starter-kit';
import Link from '@tiptap/extension-link';
import Image from '@tiptap/extension-image';
import { Table } from '@tiptap/extension-table';
import TableRow from '@tiptap/extension-table-row';
import TableHeader from '@tiptap/extension-table-header';
import TableCell from '@tiptap/extension-table-cell';
import Placeholder from '@tiptap/extension-placeholder';

import {
  HiderBlock,
  HiderEmbed,
  HiderContactForm,
  HiderPaywall,
} from './custom-nodes.js';
import {
  cleanPastedAiHtml,
  looksLikeMarkdown,
  markdownToEditorHtml,
  prosemirrorDocToMarkdown,
} from './markdown.js';

function mount({
  element,
  initialMarkdown = '',
  placeholder = '',
  onMarkdownChange = null,
  onSelectionChange = null,
  onImageDropOrPaste = null,
}) {
  if (!element) {
    throw new Error('Mount target element is required.');
  }

  let suppressUpdate = false;

  const editor = new Editor({
    element,
    extensions: [
      StarterKit.configure({
        heading: { levels: [2, 3, 4] },
      }),
      Link.configure({
        openOnClick: false,
        autolink: true,
        HTMLAttributes: {
          rel: 'noopener noreferrer',
        },
      }),
      Image.configure({
        inline: false,
        allowBase64: false,
      }),
      Table.configure({
        resizable: false,
      }),
      TableRow,
      TableHeader,
      TableCell,
      Placeholder.configure({
        placeholder:
          placeholder
          || 'Yazınızı buraya yazın... Başlıklar otomatik İçindekiler (TOC) oluşturur; görsel sürükleyip bırakabilir veya yapay zekadan kopyalayıp yapıştırabilirsiniz.',
      }),
      HiderBlock,
      HiderEmbed,
      HiderContactForm,
      HiderPaywall,
    ],
    content: markdownToEditorHtml(initialMarkdown),
    editorProps: {
      transformPastedHTML: (html) => cleanPastedAiHtml(html),
      handlePaste(_view, event) {
        const items = event.clipboardData && event.clipboardData.items
          ? Array.from(event.clipboardData.items)
          : [];
        const imageFiles = items
          .filter((it) => it.kind === 'file' && String(it.type || '').startsWith('image/'))
          .map((it) => it.getAsFile())
          .filter(Boolean);

        if (imageFiles.length > 0 && typeof onImageDropOrPaste === 'function') {
          event.preventDefault();
          onImageDropOrPaste(imageFiles);
          return true;
        }

        const htmlData = event.clipboardData?.getData('text/html') || '';
        const textData = event.clipboardData?.getData('text/plain') || '';
        if (htmlData.trim() === '' && looksLikeMarkdown(textData)) {
          event.preventDefault();
          editor.commands.insertContent(markdownToEditorHtml(textData));
          return true;
        }
        return false;
      },
      handleDrop(_view, event) {
        const files = event.dataTransfer && event.dataTransfer.files
          ? Array.from(event.dataTransfer.files)
          : [];
        const imageFiles = files.filter((f) => String(f.type || '').startsWith('image/'));
        if (imageFiles.length > 0 && typeof onImageDropOrPaste === 'function') {
          event.preventDefault();
          onImageDropOrPaste(imageFiles);
          return true;
        }
        return false;
      },
    },
    onUpdate({ editor: ed }) {
      if (suppressUpdate) return;
      if (typeof onMarkdownChange === 'function') {
        onMarkdownChange(prosemirrorDocToMarkdown(ed.state.doc));
      }
      if (typeof onSelectionChange === 'function') {
        onSelectionChange(getState());
      }
    },
    onSelectionUpdate() {
      if (typeof onSelectionChange === 'function') {
        onSelectionChange(getState());
      }
    },
  });

  function getState() {
    return {
      h2: editor.isActive('heading', { level: 2 }),
      h3: editor.isActive('heading', { level: 3 }),
      bold: editor.isActive('bold'),
      italic: editor.isActive('italic'),
      strike: editor.isActive('strike'),
      code: editor.isActive('code'),
      codeblock: editor.isActive('codeBlock'),
      ul: editor.isActive('bulletList'),
      ol: editor.isActive('orderedList'),
      quote: editor.isActive('blockquote'),
      link: editor.isActive('link'),
      inTable: editor.isActive('table'),
      canUndo: editor.can().undo(),
      canRedo: editor.can().redo(),
    };
  }

  function insertDirective(type) {
    switch (type) {
      case 'callout':
      case 'tip':
        return editor.chain().focus().insertHiderBlock('tip', '').run();
      case 'warning':
      case 'note':
      case 'info':
      case 'important':
      case 'summary':
      case 'faq':
      case 'steps':
      case 'pros':
      case 'cons':
        return editor.chain().focus().insertHiderBlock(type, '').run();
      case 'proscons':
        return editor
          .chain()
          .focus()
          .insertContent(
            markdownToEditorHtml(':::pros\n- Artı 1\n:::\n\n:::cons\n- Eksi 1\n:::'),
          )
          .run();
      case 'embed':
        return editor
          .chain()
          .focus()
          .insertContent('<div data-hb-embed="1" data-url="https://www.youtube.com/watch?v=" data-title=""></div>')
          .run();
      case 'contact-form':
        return editor.chain().focus().insertContent('<div data-hb-contact-form="1"></div>').run();
      case 'paywall':
        return editor.chain().focus().insertContent('<div data-hb-paywall="1"></div>').run();
      default:
        return false;
    }
  }

  function runCommand(action) {
    switch (action) {
      case 'h2':
        return editor.chain().focus().toggleHeading({ level: 2 }).run();
      case 'h3':
        return editor.chain().focus().toggleHeading({ level: 3 }).run();
      case 'bold':
        return editor.chain().focus().toggleBold().run();
      case 'italic':
        return editor.chain().focus().toggleItalic().run();
      case 'strike':
        return editor.chain().focus().toggleStrike().run();
      case 'code':
        return editor.chain().focus().toggleCode().run();
      case 'codeblock':
        return editor.chain().focus().toggleCodeBlock().run();
      case 'ul':
        return editor.chain().focus().toggleBulletList().run();
      case 'ol':
        return editor.chain().focus().toggleOrderedList().run();
      case 'quote':
        return editor.chain().focus().toggleBlockquote().run();
      case 'hr':
        return editor.chain().focus().setHorizontalRule().run();
      case 'undo':
        return editor.chain().focus().undo().run();
      case 'redo':
        return editor.chain().focus().redo().run();
      case 'link': {
        const previousUrl = editor.getAttributes('link').href || '';
        const url = window.prompt('Bağlantı adresi (URL):', previousUrl || 'https://');
        if (url === null) return false;
        const trimmed = url.trim();
        if (trimmed === '') {
          return editor.chain().focus().extendMarkRange('link').unsetLink().run();
        }
        if (editor.state.selection.empty) {
          return editor
            .chain()
            .focus()
            .insertContent(`<a href="${trimmed.replace(/"/g, '&quot;')}">${trimmed}</a> `)
            .run();
        }
        return editor.chain().focus().extendMarkRange('link').setLink({ href: trimmed }).run();
      }
      case 'table':
        return editor.chain().focus().insertTable({ rows: 3, cols: 3, withHeaderRow: true }).run();
      case 'tableAddRowBefore':
        return editor.chain().focus().addRowBefore().run();
      case 'tableAddRowAfter':
        return editor.chain().focus().addRowAfter().run();
      case 'tableDeleteRow':
        return editor.chain().focus().deleteRow().run();
      case 'tableAddColBefore':
        return editor.chain().focus().addColumnBefore().run();
      case 'tableAddColAfter':
        return editor.chain().focus().addColumnAfter().run();
      case 'tableDeleteCol':
        return editor.chain().focus().deleteColumn().run();
      case 'tableToggleHeader':
        return editor.chain().focus().toggleHeaderRow().run();
      case 'tableDelete':
        return editor.chain().focus().deleteTable().run();
      default:
        return insertDirective(action);
    }
  }

  return {
    editor,
    getMarkdown() {
      return prosemirrorDocToMarkdown(editor.state.doc);
    },
    setMarkdown(md) {
      suppressUpdate = true;
      try {
        editor.commands.setContent(markdownToEditorHtml(md), false);
      } finally {
        suppressUpdate = false;
      }
      if (typeof onSelectionChange === 'function') {
        onSelectionChange(getState());
      }
    },
    insertImage(src, alt = '') {
      if (!src) return false;
      return editor.chain().focus().setImage({ src, alt }).run();
    },
    insertLink(href, text = '') {
      if (!href) return false;
      const safeHref = String(href).replace(/"/g, '&quot;');
      const label = String(text || href).replace(/</g, '&lt;').replace(/>/g, '&gt;');
      if (editor.state.selection.empty) {
        return editor.chain().focus().insertContent(`<a href="${safeHref}">${label}</a> `).run();
      }
      return editor.chain().focus().extendMarkRange('link').setLink({ href }).run();
    },
    insertDirective,
    runCommand,
    getState,
    focus() {
      editor.commands.focus();
    },
    destroy() {
      editor.destroy();
    },
  };
}

if (typeof window !== 'undefined') {
  window.HiderTiptap = {
    mount,
    markdownToEditorHtml,
    cleanPastedAiHtml,
  };
}

export { mount, markdownToEditorHtml, cleanPastedAiHtml, prosemirrorDocToMarkdown, looksLikeMarkdown };
