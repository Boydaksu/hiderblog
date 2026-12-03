import assert from 'node:assert/strict';
import {
  cleanPastedAiHtml,
  looksLikeMarkdown,
  markdownToEditorHtml,
} from './markdown.js';

const checks = [];
const run = (name, fn) => {
  fn();
  checks.push(name);
};

run('directives_all_converted', () => {
  const md = [
    '## Giriş',
    '',
    ':::tip İpucu Başlığı',
    'Önemli **kalın** not.',
    ':::',
    '',
    ':::warning',
    'Dikkat!',
    ':::',
    '',
    ':::summary',
    '- Madde 1',
    '- Madde 2',
    ':::',
    '',
    ':::faq',
    '### Soru 1?',
    'Cevap 1.',
    ':::',
    '',
    ':::steps',
    '### Adım 1',
    'Açıklama.',
    ':::',
    '',
    ':::pros',
    '- Hızlı',
    ':::',
    '',
    ':::cons',
    '- Eksik yok',
    ':::',
    '',
    ':::embed https://www.youtube.com/watch?v=dQw4w9WgXcQ Tanıtım',
    ':::',
    '',
    ':::contact-form',
    ':::',
    '',
    '[paywall]',
  ].join('\n');

  const html = markdownToEditorHtml(md);
  for (const dir of ['tip', 'warning', 'summary', 'faq', 'steps', 'pros', 'cons']) {
    assert.ok(html.includes(`data-hb-directive="${dir}"`), `Missing directive ${dir}`);
  }
  assert.ok(html.includes('data-hb-title="İpucu Başlığı"'));
  assert.ok(html.includes('data-hb-embed="1"'));
  assert.ok(html.includes('data-url="https://www.youtube.com/watch?v=dQw4w9WgXcQ"'));
  assert.ok(html.includes('data-title="Tanıtım"'));
  assert.ok(html.includes('data-hb-contact-form="1"'));
  assert.ok(html.includes('data-hb-paywall="1"'));
  assert.ok(html.includes('<strong>kalın</strong>'));
});

run('directives_ignored_inside_fenced_code', () => {
  const md = [
    '```markdown',
    ':::tip Örnek',
    'Kod içi metin',
    ':::',
    '[paywall]',
    '```',
  ].join('\n');

  const html = markdownToEditorHtml(md);
  assert.ok(!html.includes('data-hb-directive'), 'Directive should not trigger inside fenced code');
  assert.ok(!html.includes('data-hb-paywall'), 'Paywall should not trigger inside fenced code');
  assert.ok(html.includes('<pre><code'));
});

run('gfm_table_converted', () => {
  const md = '| Özellik | Durum |\n| --- | --- |\n| Hız | İyi |';
  const html = markdownToEditorHtml(md);
  assert.ok(html.includes('<table>'));
  assert.ok(html.includes('<th>Özellik</th>'));
  assert.ok(html.includes('<td>Hız</td>'));
});

run('ai_html_cleanup', () => {
  const dirty =
    '<h1 style="color:red" data-start="1">Ana Başlık</h1>'
    + '<p style="margin:0">Paragraf</p>'
    + '<button>Copy code</button>'
    + '<pre><code class="language-php">&lt;?php echo 1;</code></pre>'
    + '<script>alert(1)</script>';
  const cleaned = cleanPastedAiHtml(dirty);
  assert.ok(cleaned.includes('<h2>Ana Başlık</h2>'));
  assert.ok(!cleaned.includes('<h1'));
  assert.ok(!cleaned.includes('Copy code'));
  assert.ok(!cleaned.includes('<script>'));
  assert.ok(!cleaned.includes('style='));
  assert.ok(!cleaned.includes('data-start='));
});

run('looks_like_markdown_detection', () => {
  assert.equal(looksLikeMarkdown('Düz tek satır cümle.'), false);
  assert.equal(looksLikeMarkdown('## Başlık\n\nMetin burada.'), true);
  assert.equal(looksLikeMarkdown('| A | B |\n| --- | --- |\n| 1 | 2 |'), true);
  assert.equal(looksLikeMarkdown(':::tip\nNot\n:::'), true);
});

console.log(`[EDITOR_TEST] ok=true checks=${checks.length} (${checks.join(', ')})`);
