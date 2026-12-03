import { marked } from 'marked';

export const DIRECTIVE_TYPES = {
  tip: { label: 'İpucu', defaultTitle: 'İpucu', sample: 'Okuyucular için önemli ipucu...' },
  warning: { label: 'Uyarı', defaultTitle: 'Uyarı', sample: 'Dikkat edilmesi gereken nokta...' },
  note: { label: 'Not', defaultTitle: 'Not', sample: 'Kısa bir not ekleyin...' },
  info: { label: 'Bilgi', defaultTitle: 'Bilgi', sample: 'Ek bilgi paylaşın...' },
  important: { label: 'Önemli', defaultTitle: 'Önemli', sample: 'Kritik bir ayrıntıyı vurgulayın...' },
  summary: { label: 'Özet', defaultTitle: 'Özet', sample: '- Ana fikir 1\n- Ana fikir 2' },
  faq: {
    label: 'Sıkça Sorulan Sorular',
    defaultTitle: 'Sıkça Sorulan Sorular',
    sample: '### Birinci soru?\nCevap metni.\n\n### İkinci soru?\nİkinci cevap.',
  },
  steps: {
    label: 'Adım Adım',
    defaultTitle: 'Adım Adım',
    sample: '### Birinci adım\nAçıklama.\n\n### İkinci adım\nAçıklama.',
  },
  pros: { label: 'Artılar', defaultTitle: 'Artılar', sample: '- Avantaj 1\n- Avantaj 2' },
  cons: { label: 'Eksiler', defaultTitle: 'Eksiler', sample: '- Dezavantaj 1\n- Dezavantaj 2' },
};

const VALID_DIRECTIVE_KEYS = new Set(Object.keys(DIRECTIVE_TYPES));

function escapeAttr(value) {
  return String(value ?? '')
    .replace(/&/g, '&amp;')
    .replace(/"/g, '&quot;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;');
}

/**
 * Converts HiderBlog Markdown (including :::directives, :::embed, :::contact-form, [paywall])
 * into clean HTML that Tiptap parses without losing custom blocks.
 */
export function markdownToEditorHtml(markdown) {
  const normalized = String(markdown ?? '').replace(/\r\n?/g, '\n');
  if (normalized.trim() === '') {
    return '<p></p>';
  }

  const lines = normalized.split('\n');
  const tokens = [];
  const outLines = [];

  let inFence = false;
  let fenceChar = '';
  let fenceLen = 0;

  for (let i = 0; i < lines.length; i++) {
    const line = lines[i];
    const trimmed = line.trim();

    // Never interpret directives or [paywall] inside fenced code blocks.
    const fenceMatch = trimmed.match(/^(`{3,}|~{3,})(.*)$/);
    if (!inFence && fenceMatch) {
      inFence = true;
      fenceChar = fenceMatch[1][0];
      fenceLen = fenceMatch[1].length;
      outLines.push(line);
      continue;
    }
    if (inFence) {
      const closeRe = new RegExp(`^${fenceChar}{${fenceLen},}\\s*$`);
      if (closeRe.test(trimmed)) {
        inFence = false;
        fenceChar = '';
        fenceLen = 0;
      }
      outLines.push(line);
      continue;
    }

    // 1. Contact form directive
    if (/^:::\s*contact-form\b.*$/i.test(trimmed)) {
      if (i + 1 < lines.length && lines[i + 1].trim() === ':::') {
        i++;
      }
      const key = `%%HB_BLOCK_${tokens.length}%%`;
      tokens.push({ key, html: '<div data-hb-contact-form="1"></div>' });
      outLines.push('', key, '');
      continue;
    }

    // 2. Embed directive (:::embed <url> <title> with optional closing :::)
    const embedMatch = trimmed.match(/^:::\s*embed(?:\s+(.*))?$/i);
    if (embedMatch) {
      let argStr = (embedMatch[1] || '').trim();
      if (i + 1 < lines.length && lines[i + 1].trim() === ':::') {
        i++;
      } else if (argStr === '' && i + 1 < lines.length) {
        const innerLines = [];
        let j = i + 1;
        while (j < lines.length && lines[j].trim() !== ':::') {
          innerLines.push(lines[j].trim());
          j++;
        }
        if (j < lines.length) {
          i = j;
          argStr = innerLines.join(' ').trim();
        }
      }
      const spaceIdx = argStr.search(/\s/);
      const url = spaceIdx === -1 ? argStr : argStr.slice(0, spaceIdx);
      const title = spaceIdx === -1 ? '' : argStr.slice(spaceIdx + 1).trim();
      const key = `%%HB_BLOCK_${tokens.length}%%`;
      tokens.push({
        key,
        html: `<div data-hb-embed="1" data-url="${escapeAttr(url)}" data-title="${escapeAttr(title)}"></div>`,
      });
      outLines.push('', key, '');
      continue;
    }

    // 3. Container directive (:::type [Optional Title] ... :::)
    const dirMatch = trimmed.match(/^:::\s*([a-z]+)\s*(.*)$/i);
    if (dirMatch && VALID_DIRECTIVE_KEYS.has(dirMatch[1].toLowerCase())) {
      const directive = dirMatch[1].toLowerCase();
      const title = (dirMatch[2] || '').trim();
      const bodyLines = [];
      let depth = 1;
      let innerFence = false;
      let innerFenceChar = '';
      let innerFenceLen = 0;
      let j = i + 1;

      while (j < lines.length) {
        const cur = lines[j];
        const curTrim = cur.trim();
        const innerFenceMatch = curTrim.match(/^(`{3,}|~{3,})/);
        if (!innerFence && innerFenceMatch) {
          innerFence = true;
          innerFenceChar = innerFenceMatch[1][0];
          innerFenceLen = innerFenceMatch[1].length;
        } else if (innerFence) {
          const closeInnerRe = new RegExp(`^${innerFenceChar}{${innerFenceLen},}\\s*$`);
          if (closeInnerRe.test(curTrim)) {
            innerFence = false;
          }
        } else if (/^:::\s*[a-z]+/i.test(curTrim)) {
          depth++;
        } else if (curTrim === ':::') {
          depth--;
          if (depth === 0) {
            break;
          }
        }
        bodyLines.push(cur);
        j++;
      }

      i = j < lines.length ? j : lines.length - 1;
      const innerHtml = markdownToEditorHtml(bodyLines.join('\n'));
      const key = `%%HB_BLOCK_${tokens.length}%%`;
      tokens.push({
        key,
        html: `<div data-hb-directive="${escapeAttr(directive)}" data-hb-title="${escapeAttr(title)}">${innerHtml}</div>`,
      });
      outLines.push('', key, '');
      continue;
    }

    // 4. Explicit paywall break marker
    if (/^(?:\[paywall\]|<!--\s*(?:paywall|more)\s*-->)$/i.test(trimmed)) {
      const key = `%%HB_BLOCK_${tokens.length}%%`;
      tokens.push({ key, html: '<div data-hb-paywall="1"></div>' });
      outLines.push('', key, '');
      continue;
    }

    outLines.push(line);
  }

  let html = marked.parse(outLines.join('\n'), { gfm: true, breaks: false, async: false });
  for (const { key, html: blockHtml } of tokens) {
    html = html.replace(`<p>${key}</p>`, blockHtml).replace(key, blockHtml);
  }
  return html;
}

/**
 * Wraps inline formatted text cleanly, keeping leading/trailing whitespace outside markers
 * so Markdown emphasis parsing stays unambiguous.
 */
function wrapMarkKeepingSpaces(text, prefix, suffix) {
  if (!text) return '';
  const leadMatch = text.match(/^(\s*)/);
  const tailMatch = text.match(/(\s*)$/);
  const lead = leadMatch ? leadMatch[1] : '';
  const tail = tailMatch ? tailMatch[1] : '';
  const core = text.slice(lead.length, text.length - tail.length);
  if (core === '') {
    return text;
  }
  return `${lead}${prefix}${core}${suffix}${tail}`;
}

function wrapInlineCode(text) {
  let maxRun = 0;
  const matches = text.match(/`+/g) || [];
  for (const m of matches) {
    if (m.length > maxRun) maxRun = m.length;
  }
  const fence = '`'.repeat(maxRun + 1);
  const pad = text.startsWith('`') || text.endsWith('`') ? ' ' : '';
  return `${fence}${pad}${text}${pad}${fence}`;
}

function serializeInline(parentNode, inTableCell = false) {
  let out = '';
  parentNode.forEach((child) => {
    if (child.type.name === 'hardBreak') {
      out += inTableCell ? '<br>' : '  \n';
      return;
    }
    if (child.type.name === 'image') {
      const alt = String(child.attrs?.alt || '').replace(/\]/g, '\\]');
      const src = String(child.attrs?.src || '');
      const title = child.attrs?.title ? ` "${String(child.attrs.title).replace(/"/g, '\\"')}"` : '';
      out += `![${alt}](${src}${title})`;
      return;
    }
    if (!child.isText) {
      return;
    }

    let chunk = String(child.text || '');
    const marks = child.marks || [];
    const hasCode = marks.some((m) => m.type.name === 'code');

    if (hasCode) {
      chunk = wrapInlineCode(chunk);
    } else if (inTableCell) {
      chunk = chunk.replace(/\|/g, '\\|');
    }

    // Apply formatting marks consistently
    const linkMark = marks.find((m) => m.type.name === 'link');
    const boldMark = marks.find((m) => m.type.name === 'bold');
    const italicMark = marks.find((m) => m.type.name === 'italic');
    const strikeMark = marks.find((m) => m.type.name === 'strike');

    if (italicMark) {
      chunk = wrapMarkKeepingSpaces(chunk, '*', '*');
    }
    if (boldMark) {
      chunk = wrapMarkKeepingSpaces(chunk, '**', '**');
    }
    if (strikeMark) {
      chunk = wrapMarkKeepingSpaces(chunk, '~~', '~~');
    }
    if (linkMark && linkMark.attrs?.href) {
      const href = String(linkMark.attrs.href).trim();
      chunk = wrapMarkKeepingSpaces(chunk, '[', `](${href})`);
    }

    out += chunk;
  });
  return out;
}

function serializeListItem(itemNode, prefix, indent) {
  const parts = [];
  let childIdx = 0;

  itemNode.forEach((child) => {
    const typeName = child.type.name;
    if (typeName === 'bulletList' || typeName === 'orderedList') {
      const nested = serializeList(child, indent + 1);
      if (nested !== '') {
        parts.push(nested);
      }
    } else if (typeName === 'paragraph') {
      const lineText = serializeInline(child);
      if (childIdx === 0) {
        parts.push(`${'  '.repeat(indent)}${prefix}${lineText}`);
      } else {
        parts.push(`${'  '.repeat(indent + 1)}${lineText}`);
      }
    } else {
      const rendered = serializeNode(child, indent + 1);
      if (rendered !== '') {
        if (childIdx === 0) {
          parts.push(`${'  '.repeat(indent)}${prefix}\n${rendered}`);
        } else {
          parts.push(rendered.split('\n').map((l) => `${'  '.repeat(indent + 1)}${l}`).join('\n'));
        }
      }
    }
    childIdx++;
  });

  if (childIdx === 0) {
    return `${'  '.repeat(indent)}${prefix}`;
  }
  return parts.join('\n');
}

function serializeList(listNode, indent = 0) {
  const isOrdered = listNode.type.name === 'orderedList';
  let index = Number(listNode.attrs?.start || 1);
  const lines = [];

  listNode.forEach((item) => {
    const prefix = isOrdered ? `${index++}. ` : '- ';
    lines.push(serializeListItem(item, prefix, indent));
  });

  return lines.join('\n');
}

function serializeTable(tableNode) {
  const rows = [];
  let maxCols = 0;

  tableNode.forEach((rowNode) => {
    const cells = [];
    rowNode.forEach((cellNode) => {
      const cellParagraphs = [];
      cellNode.forEach((block) => {
        if (block.type.name === 'paragraph') {
          cellParagraphs.push(serializeInline(block, true).trim());
        } else if (block.isTextblock) {
          cellParagraphs.push(serializeInline(block, true).trim());
        } else {
          cellParagraphs.push(serializeNode(block).replace(/\n+/g, '<br>').replace(/\|/g, '\\|').trim());
        }
      });
      cells.push(cellParagraphs.filter((p) => p !== '').join('<br>'));
    });
    if (cells.length > maxCols) {
      maxCols = cells.length;
    }
    rows.push(cells);
  });

  if (rows.length === 0 || maxCols === 0) {
    return '';
  }

  const normalizeRow = (cells) => {
    const padded = [...cells];
    while (padded.length < maxCols) {
      padded.push('');
    }
    return `| ${padded.map((c) => (c === '' ? ' ' : c)).join(' | ')} |`;
  };

  const out = [normalizeRow(rows[0])];
  out.push(`| ${Array(maxCols).fill('---').join(' | ')} |`);
  for (let i = 1; i < rows.length; i++) {
    out.push(normalizeRow(rows[i]));
  }
  return out.join('\n');
}

function serializeNode(node) {
  const name = node.type.name;

  switch (name) {
    case 'paragraph': {
      return serializeInline(node);
    }

    case 'heading': {
      const level = Math.min(6, Math.max(1, Number(node.attrs?.level || 2)));
      return `${'#'.repeat(level)} ${serializeInline(node)}`;
    }

    case 'bulletList':
    case 'orderedList':
      return serializeList(node, 0);

    case 'blockquote': {
      const inner = serializeBlockContainer(node);
      if (inner === '') return '>';
      return inner
        .split('\n')
        .map((line) => (line === '' ? '>' : `> ${line}`))
        .join('\n');
    }

    case 'codeBlock': {
      const lang = String(node.attrs?.language || '').trim();
      const code = node.textContent || '';
      const fence = code.includes('```') ? '~~~~' : '```';
      return `${fence}${lang}\n${code}\n${fence}`;
    }

    case 'horizontalRule':
      return '---';

    case 'image': {
      const alt = String(node.attrs?.alt || '').replace(/\]/g, '\\]');
      const src = String(node.attrs?.src || '');
      const title = node.attrs?.title ? ` "${String(node.attrs.title).replace(/"/g, '\\"')}"` : '';
      return src ? `![${alt}](${src}${title})` : '';
    }

    case 'table':
      return serializeTable(node);

    case 'hiderBlock': {
      const directive = String(node.attrs?.directive || 'tip').toLowerCase();
      const title = String(node.attrs?.title || '').trim();
      const inner = serializeBlockContainer(node);
      const header = title !== '' ? `:::${directive} ${title}` : `:::${directive}`;
      return `${header}\n${inner}\n:::`;
    }

    case 'hiderEmbed': {
      const url = String(node.attrs?.url || '').trim();
      const title = String(node.attrs?.title || '').trim();
      const args = [url, title].filter((v) => v !== '').join(' ');
      return args !== '' ? `:::embed ${args}\n:::` : ':::embed https://\n:::';
    }

    case 'hiderContactForm':
      return ':::contact-form\n:::';

    case 'hiderPaywall':
      return '[paywall]';

    default:
      if (node.isTextblock) {
        return serializeInline(node);
      }
      return serializeBlockContainer(node);
  }
}

function serializeBlockContainer(containerNode) {
  const parts = [];
  containerNode.forEach((child) => {
    const serialized = serializeNode(child);
    if (serialized !== '' || child.type.name === 'paragraph') {
      parts.push(serialized);
    }
  });

  // Trim trailing blank paragraphs produced at end of doc, while keeping intentional ones intact
  while (parts.length > 0 && parts[parts.length - 1] === '') {
    parts.pop();
  }
  return parts.join('\n\n');
}

export function prosemirrorDocToMarkdown(doc) {
  if (!doc) return '';
  return serializeBlockContainer(doc).trim();
}

/**
 * Strips ChatGPT / Claude / Gemini / Word clipboard clutter before ProseMirror parses pasted HTML:
 *  - removes UI buttons ("Copy code"), inline SVGs, <script>, <style>, <colgroup>
 *  - extracts language labels from AI code block wrappers into <code class="language-...">
 *  - maps <h1> -> <h2> so article body maintains single-H1 SEO hierarchy
 *  - strips arbitrary class/style/data-* attributes while keeping semantic tags & data-hb-* blocks
 */
export function cleanPastedAiHtml(html) {
  const raw = String(html ?? '');
  if (raw.trim() === '') return '';

  // Browser environment with DOMParser
  if (typeof DOMParser !== 'undefined') {
    try {
      const doc = new DOMParser().parseFromString(raw, 'text/html');

      doc.querySelectorAll('script, style, svg, button, meta, link, noscript, template, colgroup').forEach((el) => {
        el.remove();
      });

      // ChatGPT/Claude code wrappers often contain a header div with language name just before <div><code> or <pre>
      doc.querySelectorAll('pre').forEach((pre) => {
        const code = pre.querySelector('code');
        const langClass = code
          ? Array.from(code.classList).find((c) => c.startsWith('language-'))
          : null;
        if (!langClass && pre.previousElementSibling) {
          const hint = (pre.previousElementSibling.textContent || '').trim().toLowerCase();
          if (/^[a-z0-9+#-]{1,20}$/.test(hint) && !['kopyala', 'copy', 'copy code'].includes(hint)) {
            if (code) {
              code.className = `language-${hint}`;
            }
            pre.previousElementSibling.remove();
          }
        }
      });

      // Downgrade pasted <h1> to <h2>
      doc.querySelectorAll('h1').forEach((h1) => {
        const h2 = doc.createElement('h2');
        while (h1.firstChild) h2.appendChild(h1.firstChild);
        h1.replaceWith(h2);
      });

      // Clean attributes on every element
      doc.querySelectorAll('*').forEach((el) => {
        const tag = el.tagName.toLowerCase();
        const isCode = tag === 'code';
        const isHb = el.hasAttribute('data-hb-directive')
          || el.hasAttribute('data-hb-embed')
          || el.hasAttribute('data-hb-contact-form')
          || el.hasAttribute('data-hb-paywall');

        Array.from(el.attributes).forEach((attr) => {
          const name = attr.name.toLowerCase();
          if (name === 'href' && tag === 'a') return;
          if ((name === 'src' || name === 'alt' || name === 'title') && tag === 'img') return;
          if ((name === 'colspan' || name === 'rowspan') && (tag === 'td' || tag === 'th')) return;
          if (name === 'start' && tag === 'ol') return;
          if (name === 'class' && isCode) {
            const langCls = Array.from(el.classList).find((c) => c.startsWith('language-'));
            if (langCls) {
              el.setAttribute('class', langCls);
              return;
            }
          }
          if (isHb && name.startsWith('data-')) return;
          el.removeAttribute(attr.name);
        });
      });

      return doc.body.innerHTML;
    } catch {
      // Fall through to lightweight cleaner
    }
  }

  // Fallback for non-DOM environments (Node unit tests)
  return raw
    .replace(/<(script|style|svg|button|colgroup)\b[^>]*>[\s\S]*?<\/\1>/gi, '')
    .replace(/<h1(\b[^>]*)>/gi, '<h2$1>')
    .replace(/<\/h1>/gi, '</h2>')
    .replace(/\s+(?:style|id|data-(?!hb-)[a-z0-9_-]+)=("[^"]*"|'[^']*')/gi, '');
}

/**
 * Detects whether pasted plain text is Markdown (e.g. from ChatGPT/Claude "Copy Markdown" button).
 */
export function looksLikeMarkdown(text) {
  const s = String(text ?? '').replace(/\r\n?/g, '\n').trim();
  if (s === '') return false;

  const patterns = [
    /^#{1,4}\s+\S/m,
    /^:::\s*[a-z-]+/im,
    /^\[paywall\]$/im,
    /^```[\w-]*\n[\s\S]*?\n```$/m,
    /^\|.+\|\s*\n\|[\s:|-]+\|/m,
    /^\s*[-*+]\s+\S.*\n\s*[-*+]\s+\S/m,
    /^\s*1\.\s+\S.*\n\s*2\.\s+\S/m,
    /^>\s+\S/m,
    /\*\*[^*\n]+\*\*/,
    /\[[^\]\n]+\]\(https?:\/\/[^)\s]+\)/,
  ];
  return patterns.some((re) => re.test(s));
}
