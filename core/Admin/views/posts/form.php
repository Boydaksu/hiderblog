<?php

declare(strict_types=1);

/**
 * Post / page editor. Pieces such as option lists and side cards are prepared by
 * PostController::renderForm(); this file owns the page structure.
 *
 * @var callable(mixed): string $e
 * @var mixed $aiCardHtml
 * @var mixed $autosaveAttrs
 * @var mixed $autosaveBanner
 * @var mixed $baseUrl
 * @var mixed $canonicalVal
 * @var mixed $contentVal
 * @var mixed $csrf
 * @var mixed $excerptVal
 * @var mixed $featuredCardHtml
 * @var mixed $formAction
 * @var mixed $formatOptions
 * @var mixed $heading
 * @var mixed $i18nCardHtml
 * @var mixed $internalLinkCardHtml
 * @var mixed $isEdit
 * @var mixed $langOptions
 * @var mixed $lockCardHtml
 * @var mixed $noindexChecked
 * @var mixed $paywallToolbarBtn
 * @var mixed $previewUrl
 * @var mixed $publishedAtVal
 * @var mixed $revisionsHtml
 * @var mixed $schemaDataVal
 * @var mixed $schemaOptions
 * @var mixed $seoDescVal
 * @var mixed $seoTitleVal
 * @var mixed $slugVal
 * @var mixed $statusOptions
 * @var mixed $taxonomyCards
 * @var mixed $titleVal
 * @var mixed $tldrVal
 * @var string $seoSiteUrl
 * @var string $seoSiteName
 * @var mixed $type
 * @var mixed $versionField
 */
?>
<?= $autosaveBanner ?>
<form method="post" action="<?= $e($formAction) ?>" class="editor-grid" data-editor-form<?= $autosaveAttrs ?>>
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<?= $versionField ?>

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
<select id="post-format" name="content_format"><?= $formatOptions ?></select>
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
<span class="sub-path" data-editor-stats>0 kelime &bull; ~1 dk okuma</span>
</div>

<div data-editor-pane="write">
<div class="editor-toolbar" data-md-toolbar role="toolbar" aria-label="Markdown biçimlendirme">
<button type="button" data-md-action="h2" title="Bölüm Başlığı (TOC'a eklenir)">H2</button>
<button type="button" data-md-action="h3" title="Alt Başlık (TOC'a eklenir)">H3</button>
<button type="button" data-md-action="bold" title="Kalın (Ctrl+B)"><strong>B</strong></button>
<button type="button" data-md-action="italic" title="İtalik (Ctrl+I)"><em>I</em></button>
<button type="button" data-md-action="code" title="Satır içi kod">Kod</button>
<button type="button" data-md-action="codeblock" title="Kod bloğu">Kod Bloğu</button>
<button type="button" data-md-action="ul" title="Madde listesi">Liste</button>
<button type="button" data-md-action="ol" title="Numaralı liste">1. Liste</button>
<button type="button" data-md-action="quote" title="Alıntı">Alıntı</button>
<button type="button" data-md-action="callout" title="İpucu kutusu (:::tip)">İpucu</button>
<button type="button" data-md-action="warning" title="Uyarı kutusu (:::warning)">Uyarı</button>
<button type="button" data-md-action="summary" title="Özet kutusu (:::summary)">Özet</button>
<button type="button" data-md-action="faq" title="Sıkça sorulan sorular (:::faq)">SSS</button>
<button type="button" data-md-action="steps" title="Adım adım (:::steps)">Adımlar</button>
<button type="button" data-md-action="proscons" title="Artılar / eksiler (:::pros / :::cons)">Artı/Eksi</button>
<button type="button" data-md-action="link" title="Bağlantı (Ctrl+K)">Link</button>
<button type="button" data-md-action="image" title="Görsel bağlantısı ekle">Görsel</button>
<button type="button" data-open-media-picker="content" title="Medya kütüphanesinden seç veya dosya yükle">Medya Ekle</button>
<button type="button" data-md-action="embed" title="Video / CodePen göm (:::embed)">Embed</button>
<button type="button" data-md-action="table" title="Tablo">Tablo</button>
<button type="button" data-md-action="hr" title="Ayırıcı çizgi">&mdash;</button>
<?= $paywallToolbarBtn ?>
</div>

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
<span>Kısayollar: Ctrl+B Kalın &bull; Ctrl+I İtalik &bull; Ctrl+K Link</span>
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
<select id="schema-type" name="schema_type"><?= $schemaOptions ?></select>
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
<select id="post-status" name="status"><?= $statusOptions ?></select>
</div>
<div class="field">
<label for="post-lang">Dil</label>
<select id="post-lang" name="lang"><?= $langOptions ?></select>
</div>
<div class="field">
<label for="published-at">Yayın Tarihi (UTC)</label>
<input id="published-at" name="published_at" type="datetime-local" value="<?= $e($publishedAtVal) ?>">
</div>
<div class="field">
<label for="post-editorial-note">Dahili Editoryal Not <span class="label-hint">(herkese açık yayınlanmaz)</span></label>
<textarea id="post-editorial-note" name="editorial_note" rows="3" maxlength="2000" placeholder="Yazar / editör inceleme notları..."><?= $e((string) ($editorialNoteVal ?? '')) ?></textarea>
</div>
<button type="submit" class="btn btn-primary" style="width:100%"><?= $e($isEdit ? 'Değişiklikleri Kaydet' : $type->label() . ' Oluştur') ?></button>
</div>

<?= $lockCardHtml ?>

<?= $aiCardHtml ?>
<?= $i18nCardHtml ?>
<?= $internalLinkCardHtml ?>
<?= $featuredCardHtml ?>
<?= $taxonomyCards ?>
</aside>
</form>

<?= $revisionsHtml ?>

<dialog id="media-picker-dialog" class="media-picker-dialog" aria-labelledby="media-picker-title">
<div class="media-picker-head">
<h3 id="media-picker-title" class="card-title">Medya Seçici</h3>
<button type="button" class="btn btn-ghost btn-sm" data-media-picker-close aria-label="Kapat">&times; Kapat</button>
</div>
<div class="media-picker-bar">
<input type="search" id="media-picker-search" placeholder="Dosya adı veya alt metin ara..." aria-label="Medya ara" style="flex:1">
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
