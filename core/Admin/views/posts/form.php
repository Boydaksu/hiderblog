<?php

declare(strict_types=1);

/**
 * Admin view (PostController::renderForm). Values are prepared by the controller.
 *
 * @var callable(mixed): string $e
 * @var string $adminBase
 * @var bool $aiEnabled
 * @var ?array{payload: mixed, updated_at: string} $autosaveDraft
 * @var string $baseUrl
 * @var bool $canPublish
 * @var bool $codeEmbedsEnabled
 * @var bool $isAdmin
 * @var string $canonicalVal
 * @var list<array<string, mixed>> $categories
 * @var string $contentVal
 * @var string $csrf
 * @var string $defaultLang
 * @var string $editorialNoteVal
 * @var string $excerptVal
 * @var ?int $expectedVersion
 * @var int $featuredId
 * @var string $formAction
 * @var string $formatVal
 * @var bool $hasLock
 * @var string $heading
 * @var bool $isEdit
 * @var list<string> $locales
 * @var array<string, string> $lockChoices
 * @var string $lockLabel
 * @var string $lockTypeVal
 * @var list<object> $mediaChoices
 * @var string $noindexChecked
 * @var string $featuredChecked ' checked' when the post is an editor's pick
 * @var bool $paywallOn
 * @var int $postId
 * @var string $previewUrl
 * @var string $publishedAtVal
 * @var ?list<array<string, mixed>> $revisions
 * @var string $schemaDataVal
 * @var string $schemaVal
 * @var string $segment
 * @var ?object $selectedMedia
 * @var int $selectedSeriesId
 * @var list<int> $selectedTaxIds
 * @var string $seoDescVal
 * @var string $seoSiteName
 * @var string $seoSiteUrl
 * @var string $seoTitleVal
 * @var array<int, string> $seriesChoices
 * @var int $seriesOrderVal
 * @var bool $showTaxonomies
 * @var string $slugVal
 * @var ?array<string, mixed> $sourcePost
 * @var array<string, string> $statusChoices
 * @var string $statusVal
 * @var list<array<string, mixed>> $tags
 * @var string $titleVal
 * @var string $tldrVal
 * @var array<string, array<string, mixed>> $translations
 * @var object $type
 */
?>
<?php if ($autosaveDraft !== null): ?><div class="alert alert-warn" role="status" data-autosave-restore='<?= $e((string) json_encode($autosaveDraft['payload'], JSON_UNESCAPED_UNICODE)) ?>'><span><strong>Kaydedilmemiş değişiklikler bulundu</strong> (<?= $e($autosaveDraft['updated_at']) ?> UTC). <button type="button" class="btn btn-ghost btn-sm" data-autosave-apply>Geri yükle</button> <button type="button" class="btn btn-ghost btn-sm" data-autosave-discard>Yok say</button></span></div><?php endif ?>
<form method="post" action="<?= $e($formAction) ?>" class="editor-grid" data-editor-form<?php if ($isEdit): ?> data-autosave-url="<?= $e($baseUrl . '/' . $postId . '/autosave') ?>" data-autosave-key="hb-draft-<?= $postId ?>"<?php else: ?> data-autosave-key="hb-draft-new-<?= $e($segment) ?>"<?php endif ?>>
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<?php if ($expectedVersion !== null): ?><input type="hidden" name="expected_version" value="<?= $expectedVersion ?>"><?php endif ?>

<div class="stack-md">
<section class="card stack-md">
<div class="card-header">
<h2 class="card-title"><?= $e($heading) ?></h2>
<a href="<?= $e($baseUrl) ?>" class="btn btn-ghost btn-sm">&larr; Listeye Dön</a>
</div>

<div class="field">
<label for="post-title">Başlık</label>
<input id="post-title" name="title" type="text" value="<?= $e($titleVal) ?>" maxlength="255" required>
</div>

<div class="grid-2">
<div class="field">
<label for="post-slug">Kalıcı Bağlantı (Slug)</label>
<input id="post-slug" name="slug" type="text" value="<?= $e($slugVal) ?>" placeholder="Otomatik üretilir">
</div>
<div class="field">
<label for="post-format">İçerik Formatı</label>
<select id="post-format" name="content_format"><?php foreach (['markdown' => 'Görsel / Markdown', 'html' => 'Saf HTML', 'blocks' => 'Bloklar'] as $val => $label): ?><option value="<?= $e($val) ?>"<?= $formatVal === (string) $val ? ' selected' : '' ?>><?= $e($label) ?></option><?php endforeach ?></select>
</div>
</div>

<div class="field">
<label for="post-content">İçerik</label>
<div id="hybrid-editor-root" class="hybrid-editor" data-preview-url="<?= $e($previewUrl) ?>" data-media-url="<?= $e(($adminBase ?? '') . '/media') ?>" data-media-upload-url="<?= $e(($adminBase ?? '') . '/media/upload') ?>">
<div class="editor-header">
<div class="editor-tabs" role="tablist">
<button type="button" class="editor-tab active" data-editor-tab="write">Düzenle</button>
<button type="button" class="editor-tab" data-editor-tab="split">Bölünmüş</button>
<button type="button" class="editor-tab" data-editor-tab="preview">Önizleme</button>
</div>
<div class="editor-header-right">
<div class="editor-mode-toggle" data-source-toggle-wrap role="group" aria-label="Editör görünümü">
<button type="button" class="editor-mode-btn active" data-source-mode="visual">Görsel</button>
<button type="button" class="editor-mode-btn" data-source-mode="source">Markdown Kaynak</button>
</div>
<span class="sub-path" data-editor-stats>0 kelime &bull; ~1 dk okuma</span>
</div>
</div>

<div data-editor-pane="write">
<div class="editor-toolbar" data-md-toolbar role="toolbar" aria-label="İçerik biçimlendirme">
<button type="button" data-md-action="undo" title="Geri Al (Ctrl+Z)" aria-label="Geri Al">&crarr;</button>
<button type="button" data-md-action="redo" title="Yinele (Ctrl+Y)" aria-label="Yinele">&#8635;</button>
<span class="editor-toolbar-sep" aria-hidden="true"></span>
<button type="button" data-md-action="h2" title="Bölüm Başlığı (TOC'a eklenir)">H2</button>
<button type="button" data-md-action="h3" title="Alt Başlık (TOC'a eklenir)">H3</button>
<button type="button" data-md-action="bold" title="Kalın (Ctrl+B)"><strong>B</strong></button>
<button type="button" data-md-action="italic" title="İtalik (Ctrl+I)"><em>I</em></button>
<button type="button" data-md-action="strike" title="Üstü çizili"><s>S</s></button>
<button type="button" data-md-action="code" title="Satır içi kod">Kod</button>
<button type="button" data-md-action="codeblock" title="Kod bloğu">Kod Bloğu</button>
<span class="editor-toolbar-sep" aria-hidden="true"></span>
<button type="button" data-md-action="ul" title="Madde listesi">Liste</button>
<button type="button" data-md-action="ol" title="Numaralı liste">1. Liste</button>
<button type="button" data-md-action="quote" title="Alıntı">Alıntı</button>
<span class="editor-toolbar-sep" aria-hidden="true"></span>
<button type="button" data-md-action="link" title="Bağlantı (Ctrl+K)">Link</button>
<button type="button" data-open-media-picker="content" title="Bilgisayardan görsel yükle veya medya kütüphanesinden seç">Görsel / Medya</button>
<button type="button" data-md-action="table" title="Tablo ekle (3x3)">Tablo</button>
<button type="button" data-md-action="hr" title="Ayırıcı çizgi">&mdash;</button>
<span class="editor-toolbar-sep" aria-hidden="true"></span>
<div class="editor-dropdown" data-directive-dropdown>
<button type="button" class="editor-dropdown-toggle" data-directive-toggle aria-expanded="false" aria-haspopup="menu">+ Özel Blok &#9662;</button>
<div class="editor-dropdown-menu" data-directive-menu role="menu" hidden>
<button type="button" class="editor-dropdown-item" data-md-action="callout" role="menuitem">İpucu Kutusu (:::tip)</button>
<button type="button" class="editor-dropdown-item" data-md-action="warning" role="menuitem">Uyarı Kutusu (:::warning)</button>
<button type="button" class="editor-dropdown-item" data-md-action="note" role="menuitem">Not Kutusu (:::note)</button>
<button type="button" class="editor-dropdown-item" data-md-action="info" role="menuitem">Bilgi Kutusu (:::info)</button>
<button type="button" class="editor-dropdown-item" data-md-action="important" role="menuitem">Önemli Kutusu (:::important)</button>
<button type="button" class="editor-dropdown-item" data-md-action="summary" role="menuitem">Özet Kutusu (:::summary)</button>
<button type="button" class="editor-dropdown-item" data-md-action="faq" role="menuitem">Sıkça Sorulan Sorular (:::faq)</button>
<button type="button" class="editor-dropdown-item" data-md-action="steps" role="menuitem">Adım Adım Rehber (:::steps)</button>
<button type="button" class="editor-dropdown-item" data-md-action="proscons" role="menuitem">Artılar / Eksiler (:::pros / :::cons)</button>
<?php if ($codeEmbedsEnabled ?? true): ?><button type="button" class="editor-dropdown-item" data-md-action="embed" role="menuitem">Video / Embed (:::embed)</button><?php endif ?>
<button type="button" class="editor-dropdown-item" data-md-action="contact-form" role="menuitem">İletişim Formu (:::contact-form)</button>
<?php if ($paywallOn): ?><button type="button" class="editor-dropdown-item" data-md-action="paywall" role="menuitem">Kilit Kesimi ([paywall])</button><?php endif ?>
</div>
</div>
</div>

<div class="editor-table-bar" data-table-toolbar role="toolbar" aria-label="Tablo düzenleme" hidden>
<button type="button" data-table-action="tableAddRowBefore" title="Üste satır ekle">+ Satır Üst</button>
<button type="button" data-table-action="tableAddRowAfter" title="Alta satır ekle">+ Satır Alt</button>
<button type="button" data-table-action="tableDeleteRow" title="Geçerli satırı sil">Satır Sil</button>
<span class="editor-toolbar-sep" aria-hidden="true"></span>
<button type="button" data-table-action="tableAddColBefore" title="Sola sütun ekle">+ Sütun Sol</button>
<button type="button" data-table-action="tableAddColAfter" title="Sağa sütun ekle">+ Sütun Sağ</button>
<button type="button" data-table-action="tableDeleteCol" title="Geçerli sütunu sil">Sütun Sil</button>
<span class="editor-toolbar-sep" aria-hidden="true"></span>
<button type="button" data-table-action="tableToggleHeader" title="Başlık satırını aç/kapat">Başlık Satırı</button>
<button type="button" data-table-action="tableDelete" title="Tabloyu sil">Tabloyu Sil</button>
</div>

<div class="tiptap-surface" data-tiptap-mount hidden></div>
<textarea id="post-content" name="content" rows="16" placeholder="Markdown veya HTML içeriğinizi yazın... H2 ve H3 başlıkları otomatik TOC oluşturur."><?= $e($contentVal) ?></textarea>

<div class="block-canvas" data-block-canvas hidden>
<div class="block-list" data-block-list></div>
<div class="block-palette">
<button type="button" class="btn btn-ghost btn-sm" data-add-block="heading">+ Başlık</button>
<button type="button" class="btn btn-ghost btn-sm" data-add-block="paragraph">+ Paragraf</button>
<button type="button" class="btn btn-ghost btn-sm" data-add-block="callout">+ Bilgi Kutusu</button>
<button type="button" class="btn btn-ghost btn-sm" data-add-block="list">+ Liste</button>
<button type="button" class="btn btn-ghost btn-sm" data-add-block="code">+ Kod</button>
<button type="button" class="btn btn-ghost btn-sm" data-add-block="quote">+ Alıntı</button>
<button type="button" class="btn btn-ghost btn-sm" data-add-block="image">+ Görsel</button>
<button type="button" class="btn btn-ghost btn-sm" data-add-block="faq">+ SSS (FAQ)</button>
<button type="button" class="btn btn-ghost btn-sm" data-add-block="divider">+ Ayırıcı</button>
</div>
</div>
</div>

<div class="editor-preview" data-editor-pane="preview" hidden>
<div data-preview-toc></div>
<article class="prose" data-preview-body></article>
</div>

<div class="editor-statusbar">
<span>Kısayollar: Ctrl+B Kalın &bull; Ctrl+I İtalik &bull; Görsel sürükle-bırak / yapıştır &bull; AI kopyala-yapıştır</span>
<span>Sıfır JS TOC sunucuda H2/H3 başlıklardan üretilir</span>
</div>
</div>
</div>

<div class="field">
<label for="post-excerpt">Kısa Özet (Excerpt)</label>
<textarea id="post-excerpt" name="excerpt" rows="3"><?= $e($excerptVal) ?></textarea>
</div>

<div class="field">
<label for="post-tldr">AI / GEO TL;DR Özeti</label>
<textarea id="post-tldr" name="tldr_summary" rows="2" placeholder="Arama motorları ve LLM özetleri için 1-2 cümlelik özet..."><?= $e($tldrVal) ?></textarea>
</div>
</section>

<section class="card stack-md">
<h3 class="card-title">SEO</h3>
<div class="seo-panel" data-seo-panel data-site-url="<?= $e((string) $seoSiteUrl) ?>" data-site-name="<?= $e((string) $seoSiteName) ?>" hidden>
<p class="field-count">Google'da böyle görünür:</p>
<div class="serp-preview" aria-live="polite">
<div class="serp-url" data-serp-url></div>
<div class="serp-title" data-serp-title></div>
<div class="serp-desc" data-serp-desc></div>
</div>
<ul class="seo-checks" data-seo-checks aria-live="polite"></ul>
</div>
<div class="grid-2">
<div class="field">
<label for="seo-title">SEO Başlığı <span class="label-hint">(boşsa yazı başlığı kullanılır)</span></label>
<input id="seo-title" name="seo_title" type="text" value="<?= $e($seoTitleVal) ?>" maxlength="255">
<span class="field-count" data-count-for="seo-title" data-count-range="30-60"></span>
</div>
<div class="field">
<label for="schema-type">Schema.org Tipi</label>
<select id="schema-type" name="schema_type"><?php foreach (['Article' => 'Article', 'HowTo' => 'HowTo', 'FAQPage' => 'FAQPage', 'NewsArticle' => 'NewsArticle'] as $val => $label): ?><option value="<?= $e($val) ?>"<?= $schemaVal === (string) $val ? ' selected' : '' ?>><?= $e($label) ?></option><?php endforeach ?></select>
</div>
</div>
<div class="field">
<label for="seo-desc">Meta Açıklama <span class="label-hint">(boşsa TL;DR, özet ya da ilk paragraf)</span></label>
<textarea id="seo-desc" name="seo_description" rows="2" maxlength="320"><?= $e($seoDescVal) ?></textarea>
<span class="field-count" data-count-for="seo-desc" data-count-range="70-160"></span>
</div>
<div class="field">
<label for="canonical-url">Canonical URL (Opsiyonel)</label>
<input id="canonical-url" name="canonical_url" type="url" value="<?= $e($canonicalVal) ?>">
</div>
<input type="hidden" name="robots_noindex" value="0">
<label class="checkbox-item"><input type="checkbox" name="robots_noindex" value="1"<?= $noindexChecked ?>><span>Arama motorlarından gizle (noindex; site haritasına da girmez)</span></label>
<div class="field">
<label for="schema-data">Yapısal Veri JSON (FAQ / HowTo <code>schema_data</code>)</label>
<textarea id="schema-data" name="schema_data" rows="3" style="font-family:var(--font-mono);font-size:.8rem" placeholder='{"faq":[{"question":"...","answer":"..."}]}'><?= $e($schemaDataVal) ?></textarea>
</div>
</section>
</div>

<aside class="stack-md">
<div class="card stack-md">
<h3 class="card-title">Yayın Ayarları</h3>
<div class="field">
<label for="post-status">Durum</label>
<select id="post-status" name="status"><?php foreach ($statusChoices as $val => $label): ?><option value="<?= $e($val) ?>"<?= $statusVal === (string) $val ? ' selected' : '' ?>><?= $e($label) ?></option><?php endforeach ?></select>
</div>
<div class="field">
<label for="post-lang">Dil</label>
<select id="post-lang" name="lang"><?php foreach ($locales as $loc): ?><option value="<?= $e($loc) ?>"<?= $defaultLang === $loc ? ' selected' : '' ?>><?= $e(strtoupper($loc)) ?></option><?php endforeach ?></select>
</div>
<div class="field">
<label for="published-at">Yayın Tarihi (UTC)</label>
<input id="published-at" name="published_at" type="datetime-local" value="<?= $e($publishedAtVal) ?>">
</div>
<?php if ($showTaxonomies): ?>
<input type="hidden" name="is_featured" value="0">
<label class="checkbox-item"><input type="checkbox" name="is_featured" value="1"<?= $featuredChecked ?>><span>Editörün seçimi <small class="text-muted">(ana sayfanın yan sütununda)</small></span></label>
<?php endif ?>
<div class="field">
<label for="post-editorial-note">Dahili Editoryal Not <span class="label-hint">(herkese açık yayınlanmaz)</span></label>
<textarea id="post-editorial-note" name="editorial_note" rows="3" maxlength="2000" placeholder="Yazar / editör inceleme notları..."><?= $e((string) ($editorialNoteVal ?? '')) ?></textarea>
</div>
<button type="submit" class="btn btn-primary w-full"><?= $e($isEdit ? 'Değişiklikleri Kaydet' : $type->label() . ' Oluştur') ?></button>
</div>

<?php if ($paywallOn): ?>
<div class="card stack-md"><h3 class="card-title">İçerik Kilidi (Lead &amp; Paywall)</h3><div class="field"><label for="post-lock-type">Erişim Kuralı</label><select id="post-lock-type" name="lock_type"><?php foreach ($lockChoices as $val => $label): ?><option value="<?= $e($val) ?>"<?= $lockTypeVal === (string) $val ? ' selected' : '' ?>><?= $e($label) ?></option><?php endforeach ?></select></div><p class="hint hint-sm">İçerikte <code>[paywall]</code> satırı kullanarak kilidin başlayacağı noktayı belirleyebilir veya boş bırakarak otomatik paragraf kesimini kullanabilirsiniz.</p></div>
<?php elseif ($hasLock): ?>
<div class="card stack-sm"><h3 class="card-title">İçerik Kilidi</h3><p class="hint hint-sm">Bu içerikte bir erişim kilidi tanımlı (<?= $e($lockLabel) ?>). İçerik Kilidi modülü kapalı olduğu için buradan değiştirilemez; kilit korunmaya devam eder.</p></div>
<?php endif ?>

<?php if ($aiEnabled): ?>
<div class="card stack-sm" id="ai-assistant-widget" data-ai-url="<?= $e($adminBase . '/ai/generate') ?>" data-post-id="<?= $postId ?>" data-post-type="<?= $e($type->value) ?>"><div class="card-header"><h3 class="card-title">BYOK AI Asistanı</h3><?php if ($isAdmin ?? false): ?><a href="<?= $e($adminBase . '/ai') ?>" class="btn btn-ghost btn-sm">Ayarlar</a><?php endif ?></div><div class="stack-sm"><button type="button" class="btn btn-ghost btn-sm w-full" data-ai-action="seo">SEO Başlık &amp; Meta Üret</button><button type="button" class="btn btn-ghost btn-sm w-full" data-ai-action="tldr">30 sn Özet (TL;DR) Üret</button><button type="button" class="btn btn-ghost btn-sm w-full" data-ai-action="faq">SSS (FAQ) JSON-LD Üret</button><div class="row-actions"><select class="input-sm" id="ai-target-lang" aria-label="Çeviri dili"><?php foreach ($locales as $loc): ?><option value="<?= $e($loc) ?>"<?= $loc !== $defaultLang ? ' selected' : '' ?>><?= $e(strtoupper($loc)) ?></option><?php endforeach ?></select><button type="button" class="btn btn-primary btn-sm grow" data-ai-action="translate_create">Çevir &amp; Taslak Aç</button></div></div><div id="ai-assistant-status" class="help">Gemini, OpenAI veya Claude API anahtarınızla tek tıkla üretin.</div></div>
<?php endif ?>
<?php if ($sourcePost !== null): ?>
<div class="card"><div class="card-header"><h3 class="card-title">Çoklu Dil Çeviri Bağlantısı</h3></div><p class="hint">Bu <?= $e(mb_strtolower($type->label())) ?>, <strong><?= $e($sourcePost['title']) ?></strong> (<code><?= $e(strtoupper((string) $sourcePost['lang'])) ?></code>) içeriğinin çevirisi olarak eşleştirilecek.</p><input type="hidden" name="translate_from" value="<?= (int) $sourcePost['id'] ?>"></div>
<?php elseif ($isEdit): ?>
<div class="card"><div class="card-header"><h3 class="card-title">Çeviriler (i18n)</h3></div><div class="stack-sm"><?php foreach ($locales as $loc): ?><?php if (isset($translations[$loc])): $t = $translations[$loc]; $tId = (int) $t['id']; ?><div class="rev-item"><span><strong><?= $e(strtoupper($loc)) ?></strong> &mdash; <?= $e($t['title']) ?><?= $tId === $postId ? ' (Mevcut)' : '' ?></span><a href="<?= $e($baseUrl . '/' . $tId . '/edit') ?>" class="btn btn-ghost btn-sm">Aç</a></div><?php else: ?><div class="rev-item"><span><strong><?= $e(strtoupper($loc)) ?></strong> &mdash; Çeviri yok</span><a href="<?= $e($baseUrl . '/create?translate_from=' . $postId . '&lang=' . rawurlencode($loc)) ?>" class="btn btn-primary btn-sm">+ Ekle</a></div><?php endif ?><?php endforeach ?></div></div>
<?php endif ?>
<div class="card stack-sm" id="internal-links-widget" data-links-url="<?= $e($adminBase . '/editor/internal-links') ?>" data-post-id="<?= $postId ?>"><div class="card-header"><h3 class="card-title">Akıllı İç Link Asistanı</h3><button type="button" class="btn btn-ghost btn-sm" id="fetch-internal-links">Öneri Getir</button></div><div id="internal-links-list" class="stack-sm"><span class="help">Yazınızdaki anahtar kelimelere göre ilgili eski yazılar önerilir.</span></div></div>
<div class="card stack-sm"><div class="card-header"><h3 class="card-title">Öne Çıkan Görsel</h3><div class="chip-row"><button type="button" class="btn btn-ghost btn-sm" data-open-media-picker="featured">Medya Seç</button><a href="<?= $e($adminBase . '/media') ?>" class="btn btn-ghost btn-sm">Kütüphane</a></div></div><div id="featured-preview" class="featured-preview"><?php if ($selectedMedia !== null): ?><img src="<?= $e($selectedMedia->path) ?>" alt="<?= $e($selectedMedia->altText ?? $selectedMedia->filename) ?>"><?php else: ?><span class="sub-path">Öne çıkan görsel seçilmedi</span><?php endif ?></div><div class="field"><select id="featured-image-select" name="featured_image_id" aria-label="Öne çıkan görsel"><option value="" data-path="">Öne Çıkan Görsel Yok</option><?php foreach ($mediaChoices as $m): ?><option value="<?= (int) $m->id ?>" data-path="<?= $e($m->path) ?>"<?= $featuredId === $m->id ? ' selected' : '' ?>><?= $e($m->filename) ?></option><?php endforeach ?></select></div></div>
<?php if ($showTaxonomies): ?>
<div class="card stack-sm"><div class="card-header"><h3 class="card-title">Yazı Serisi (Kılavuz)</h3><?php if ($canPublish ?? false): ?><a href="<?= $e($adminBase . '/series') ?>" class="btn btn-ghost btn-sm">Yönet</a><?php endif ?></div><div class="field"><label for="post-series">Seri Seçimi</label><select id="post-series" name="series_id"><option value="">Seriye Dahil Değil</option><?php foreach ($seriesChoices as $sid => $stitle): ?><option value="<?= (int) $sid ?>"<?= $selectedSeriesId === $sid ? ' selected' : '' ?>><?= $e($stitle) ?></option><?php endforeach ?></select></div><div class="field"><label for="post-series-order">Bölüm Sırası (1, 2, 3...)</label><input id="post-series-order" name="series_order" type="number" min="0" value="<?= $seriesOrderVal ?>"></div></div>
<?php foreach ([['Kategoriler', $categories, 'Henüz kategori yok.'], ['Etiketler', $tags, 'Henüz etiket yok.']] as [$taxTitle, $taxItems, $taxEmpty]): ?>
<div class="card"><div class="card-header"><h3 class="card-title"><?= $taxTitle ?></h3></div><?php if ($taxItems === []): ?><div class="empty-state" style="padding:.75rem"><?= $e($taxEmpty) ?></div><?php else: ?><div class="checkbox-list"><?php foreach ($taxItems as $tax): $taxId = (int) $tax['id']; ?><label class="checkbox-item"><input type="checkbox" name="taxonomy_ids[]" value="<?= $taxId ?>"<?= in_array($taxId, $selectedTaxIds, true) ? ' checked' : '' ?>><span><?= $e($tax['name']) ?> <small class="text-muted">(<?= $e(strtoupper((string) $tax['lang'])) ?>)</small></span></label><?php endforeach ?></div><?php endif ?></div>
<?php endforeach ?>
<?php endif ?>
</aside>
</form>

<?php if ($revisions !== null): ?>
<section class="card"><div class="card-header"><h2 class="card-title">Revizyon Geçmişi</h2><span class="badge badge-neutral"><?= count($revisions) ?></span></div><?php if ($revisions === []): ?><div class="empty-state">Henüz revizyon yok. Her kayıtta önceki sürüm burada saklanır.</div><?php else: ?><div class="stack-sm"><?php foreach ($revisions as $rev): $revBase = $baseUrl . '/' . $postId . '/revisions/' . (int) $rev['id']; ?><div class="rev-item"><div><strong><?= $e($rev['title']) ?></strong><div class="sub-path"><?= $e($rev['author_name'] ?? 'Sistem') ?> &bull; <?= $e($rev['created_at'] ?? '') ?><?= ($rev['reason'] ?? '') === 'before_restore' ? ' &bull; geri yüklemeden önceki hal' : '' ?></div></div><div class="row-actions"><button type="button" class="btn btn-ghost btn-sm" data-rev-diff-url="<?= $e($revBase . '/diff') ?>">Farkı Gör</button><form method="post" action="<?= $e($revBase . '/restore') ?>" data-confirm="Bu revizyonu geri yüklemek istediğinize emin misiniz?"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><button type="submit" class="btn btn-ghost btn-sm">Geri Yükle</button></form></div></div><?php endforeach ?></div><?php endif ?></section>
<?php endif ?>

<dialog id="media-picker-dialog" class="media-picker-dialog" aria-labelledby="media-picker-title">
<div class="media-picker-head">
<h3 id="media-picker-title" class="card-title">Medya Seçici</h3>
<button type="button" class="btn btn-ghost btn-sm" data-media-picker-close aria-label="Kapat">&times; Kapat</button>
</div>
<div class="media-picker-bar">
<input class="grow" type="search" id="media-picker-search" placeholder="Dosya adı veya alt metin ara..." aria-label="Medya ara">
<label class="btn btn-primary btn-sm" style="cursor:pointer">
+ Yeni Yükle
<input type="file" id="media-picker-upload" accept="image/jpeg,image/png,image/webp,image/avif,image/gif,application/pdf" hidden>
</label>
</div>
<div id="media-picker-status" class="sub-path" aria-live="polite"></div>
<div id="media-picker-grid" class="media-picker-grid"></div>
<div id="media-picker-pagination" class="chip-row" style="justify-content:flex-end"></div>
</dialog>

<dialog id="revision-diff-dialog" class="media-picker-dialog" aria-labelledby="revision-diff-title">
<div class="media-picker-head">
<h3 id="revision-diff-title" class="card-title">Revizyon Farkı</h3>
<button type="button" class="btn btn-ghost btn-sm" data-rev-diff-close aria-label="Kapat">&times; Kapat</button>
</div>
<div id="revision-diff-meta" class="sub-path"></div>
<div id="revision-diff-lines" class="diff-lines"></div>
</dialog>
