# Test Kanıtı — R01.01: Güvenilir İçerik Temizleme ve Çıktı Güvenliği (SEC-01)

- **Tarih UTC:** 2026-11-29T09:35:00Z
- **Baseline Release Hash (SHA-256):** `88c78ac85eed7966d01479c0e141041f12e9caa3a8f8c8f724ae125bc2e52b31` (`dist/hiderblog-release-clean.zip`)
- **Çalışma Ortamı:** Windows, PHP 8.4.24 CLI + `php -S` (`memory_limit=128M`, `opcache=no`, `apcu=no`), SQLite 3.53.2 (WAL), Node `v23.11.1`
- **İzole Çalışma Alanı:** `C:\Users\alici\AppData\Local\Temp\hb_scan_*` (geçici açılan temiz paket + sentetik zero-PII SQLite DB; canlı `config.php` ve `storage/database.sqlite` asla açığa çıkarılmaz)
- **Komutlar ve Çıkış Kodları:**
  - `php tests/r01_01_acceptance_test.php` -> Exit `0`, `69/69` PASS
  - `php tools/test_runner.php --json` -> Exit `0`, Tüm adımlar PASS
  - `php tools/verify_release_zip.php --json` -> Exit `0`, `163` dosya, `0` hata
  - `php tools/secret_scan.php --target=dist/hiderblog-release-clean.zip --mode=release --json` -> Exit `0`, `163` dosya, `0` bulgu

---

## Birim & Entegrasyon Test Senaryoları Matrisi (69/69 PASS)

| No | Test / Assertion ID | Test Senaryosu & Vektör | Beklenen Davranış | Gerçekleşen Sonuç | Durum |
| :--- | :--- | :--- | :--- | :--- | :--- |
| 1 | `sec01_unquoted_js_neutralized` | `<a href=javascript:alert(1)>unquoted</a>` | `javascript:` URL'i silinmeli | `<a>unquoted</a>` | **PASS** |
| 2 | `sec01_unquoted_js_text_preserved` | `<a href=javascript:alert(1)>unquoted</a>` | Metin içeriği korunmalı | `unquoted` korundu | **PASS** |
| 3 | `sec01_quoted_js_neutralized` | `<a href="javascript:alert(2)">quoted</a>` | `javascript:` URL'i silinmeli | `<a>quoted</a>` | **PASS** |
| 4 | `sec01_spaced_js_neutralized` | `<a href="  javascript:alert(3)  ">spaced</a>` | Boşluklu `javascript:` silinmeli | `<a>spaced</a>` | **PASS** |
| 5 | `sec01_tab_entity_js_neutralized` | `<a href="jav&#x09;ascript:alert(4)">tab entity</a>` | Tab entitesi obfuscation'ı silinmeli | `<a>tab entity</a>` | **PASS** |
| 6 | `sec01_cr_entity_js_neutralized` | `<a href="jav&#x0D;ascript:alert(5)">cr entity</a>` | CR entitesi obfuscation'ı silinmeli | `<a>cr entity</a>` | **PASS** |
| 7 | `sec01_uppercase_js_neutralized` | `<a href="JAVASCRIPT:alert(6)">upper</a>` | Büyük harfli şema silinmeli | `<a>upper</a>` | **PASS** |
| 8 | `sec01_data_scheme_neutralized` | `<a href="data:text/html;base64,...">data</a>` | `data:` şeması silinmeli | `<a>data</a>` | **PASS** |
| 9 | `sec01_vbscript_scheme_neutralized` | `<a href="vbscript:msgbox(1)">vbscript</a>` | `vbscript:` şeması silinmeli | `<a>vbscript</a>` | **PASS** |
| 10 | `sec01_file_scheme_neutralized` | `<a href="file:///etc/passwd">file</a>` | `file:` şeması silinmeli | `<a>file</a>` | **PASS** |
| 11 | `sec01_proto_relative_neutralized` | `<a href="//evil.com/phish">proto relative</a>` | `//` protokol-göreceli link silinmeli | `<a>proto relative</a>` | **PASS** |
| 12 | `sec01_safe_url_preserved` | `<a href="https://example.com/blog?q=test#sec1" target="_blank">` | Güvenli URL ve parametreler korunmalı | URL aynen korundu | **PASS** |
| 13 | `sec01_blank_target_forces_noopener_noreferrer` | `<a target="_blank">` | Otomatik `rel="noopener noreferrer"` eklenmeli | `rel="noopener noreferrer"` eklendi | **PASS** |
| 14 | `sec01_safe_relative_url_preserved` | `<a href="/uploads/2026/11/guide.pdf">` | Güvenli yerel göreceli yol korunmalı | `/uploads/2026/11/guide.pdf` korundu | **PASS** |
| 15 | `sec01_img_onerror_stripped` | `<img src="https://example.com/valid.jpg" onerror="alert(1)">` | `onerror` özniteliği silinmeli | `<img src="...">` korundu, `onerror` silindi | **PASS** |
| 16 | `sec01_slash_separated_onerror_stripped` | `<img/src="https://example.com/x.png"/onerror=alert(2)>` | Boşluksuz ters slash event handler silinmeli | `onerror` silindi | **PASS** |
| 17 | `sec01_details_ontoggle_stripped` | `<details open ontoggle=alert(3)><summary>Click</summary>` | `ontoggle` silinmeli, semantic details/summary korunmalı | `<details open=""><summary>Click</summary>` | **PASS** |
| 18 | `sec01_img_with_js_src_completely_removed` | `<img src=javascript:alert(4)>` | Geçersiz `src`'li img etiketi tamamen kaldırılmalı | Boş çıktı (etiket kaldırıldı) | **PASS** |
| 19 | `sec01_script_tag_and_contents_dropped` | `<script>alert(1); document.cookie = "stolen";</script><p>Text</p>` | Script etiketi ve içeriği tamamen silinmeli | Yalnızca `<p>Text</p>` | **PASS** |
| 20 | `sec01_style_tag_and_contents_dropped` | `<style>body{...}</style><p>Styled</p>` | Style etiketi ve içeriği tamamen silinmeli | Yalnızca `<p>Styled</p>` | **PASS** |
| 21 | `sec01_svg_namespace_dropped` | `<svg onload="alert(1)"><script>...</script></svg>` | SVG ad alanı tamamen silinmeli | Boş çıktı (SVG kaldırıldı) | **PASS** |
| 22 | `sec01_mathml_namespace_dropped` | `<math><mtext><script>alert(1)</script></mtext></math>` | MathML ad alanı tamamen silinmeli | Boş çıktı (MathML kaldırıldı) | **PASS** |
| 23 | `sec01_form_and_inputs_dropped` | `<form action="https://evil.com"><input name="pw"><button>` | Form ve girdi öğeleri tamamen silinmeli | Boş çıktı | **PASS** |
| 24 | `sec01_youtube_embed_allowed_with_sandbox` | `<iframe src="https://www.youtube.com/embed/dQw4w9WgXcQ">` | Güvenli YouTube iframe'i korunmalı, sandbox/referrerpolicy eklenmeli | Korundu + sandbox + referrerpolicy | **PASS** |
| 25 | `sec01_vimeo_embed_allowed_with_sandbox` | `<iframe src="https://player.vimeo.com/video/76979871">` | Güvenli Vimeo iframe'i korunmalı | Korundu + sandbox + referrerpolicy | **PASS** |
| 26 | `sec01_untrusted_iframe_dropped` | `<iframe src="https://attacker.com/malware"></iframe>` | Güvensiz alan adındaki iframe silinmeli | Boş çıktı (iframe silindi) | **PASS** |
| 27 | `sec01_safe_inline_css_preserved` | `<p style="color: #222222; text-align: center; font-size: 1.1rem">` | İzinli CSS özellikleri korunmalı | Güvenli CSS korundu | **PASS** |
| 28 | `sec01_evil_style_url_stripped` | `<p style="color: red; background-image: url(javascript:alert(1));">` | `url()` ve `javascript:` içeren CSS silinmeli | CSS kaldırıldı, `<p>...</p>` kaldı | **PASS** |
| 29 | `sec01_evil_style_expression_stripped` | `<div style="width: expression(alert(1));">` | IE CSS `expression()` silinmeli | Expression silindi | **PASS** |
| 30 | `sec01_rich_article_elements_preserved` | H2, P, Strong, Em, Code, Blockquote, Table, Figcaption, UL, LI | Zengin yayıncı içeriğinde sıfır veri kaybı | Tüm etiketler eksiksiz korundu | **PASS** |
| 31 | `sec01_turkish_utf8_preserved_without_scrambling` | `Şemsi Paşa Pasajı: ç, ğ, ı, ö, ş, ü, Ç, Ğ, İ, Ö, Ş, Ü` | Türkçe UTF-8 entite bozulması olmadan korunmalı | Birebir UTF-8 eşitliği doğrulandı | **PASS** |
| 32 | `sec01_malformed_unclosed_tags_parsed_cleanly` | `<p>Paragraf <b>kalın <i>italik ve kapalı olmayan taglar` | HTML5 DOM ayrıştırıcı çökmeksizin etiketleri kapatmalı | Temiz kapatılmış HTML üretildi | **PASS** |
| 33 | `sec01_content_renderer_sanitizes_html_format` | `ContentRenderer::render(..., 'html')` | `html` formatı otomatik sanitizasyondan geçmeli | XSS temizlendi, safe HTML korundu | **PASS** |
| 34 | `sec01_content_renderer_sanitizes_markdown_links` | `ContentRenderer::render("[link](javascript:...)", 'markdown')` | Markdown linkleri `cleanUrl()` ile temizlenmeli | `href="javascript:` engellendi | **PASS** |
| 35 | `sec01_post_repository_sanitizes_html_on_save` | `PostRepository::create(..., 'content_format' => 'html')` | HTML formatında kayıt sırasında sunucu tarafı temizlik | Veritabanına temiz içerik yazıldı | **PASS** |
| 36 | `sec01_unwrap_script_tag_dropped` | `<section><script>alert(1)</script><p>Safe text</p></section>` | Bilinmeyen etiket unwrap edilirken iç script silinmeli | Script silindi, `<p>Safe text</p>` kaldı | **PASS** |
| 37 | `sec01_unwrap_img_onerror_stripped` | `<article><img src=x onerror=alert(2)></article>` | Unwrap sırasında iç resmin onerror dinleyicisi silinmeli | `onerror` silindi | **PASS** |
| 38 | `sec01_unwrap_svg_onload_stripped` | `<header><svg onload=alert(3)></svg></header>` | Unwrap sırasında iç SVG kaldırılmalı | SVG tamamen silindi | **PASS** |
| 39 | `sec01_unwrap_font_js_href_neutralized` | `<font><a href=javascript:alert(4)>xss</a></font>` | Unwrap sırasında iç linkin javascript URL'i silinmeli | `javascript:` silindi, `<a>xss</a>` kaldı | **PASS** |
| 40 | `sec01_unwrap_nested_evil_iframe_dropped` | `<div><article><iframe src="https://evil.example/phish">...` | İçiçe unwrap sırasında güvensiz iframe silinmeli | İframe tamamen silindi | **PASS** |
| 41 | `sec01_unwrap_event_handler_stripped` | `<section><p onclick="alert(5)">hi</p></section>` | Unwrap sırasında iç etiketin onclick'i silinmeli | `onclick` silindi, `<p>hi</p>` kaldı | **PASS** |
| 42 | `sec01_legacy_dom_unwrap_hoisting_safe` | `cleanUsingLegacyDom('<section><script>alert(99)</script>...')` | Legacy DOM'da unwrap hoisting güvenliği | Script silindi, safe metin kaldı | **PASS** |
| 43 | `sec01_srcset_js_dropped_and_safe_preserved` | `<source srcset="javascript:alert(1) 1x, https://example.com/pic.webp 2x" sizes="...">` | `source[srcset]` içindeki JS silinmeli, safe URL ve `sizes` korunmalı | Güvenli srcset ve sizes korundu | **PASS** |
| 44 | `sec01_clean_url_rejects_backslash_slash` | `cleanUrl('/\evil.com/phish')` | Ters bölü / açık yönlendirme reddedilmeli | Boş dize döndürüldü | **PASS** |
| 45 | `sec01_clean_url_rejects_double_backslash` | `cleanUrl('\\evil.com/phish')` | Çift ters bölü reddedilmeli | Boş dize döndürüldü | **PASS** |
| 46 | `sec01_clean_url_rejects_html5_colon_entity` | `cleanUrl('javascript&colon;alert(1)')` | HTML5 named entity `&colon;` çözülüp engellenmeli | Boş dize döndürüldü | **PASS** |
| 47 | `sec01_clean_url_rejects_numeric_colon_entity` | `cleanUrl('javascript&#58;alert(1)')` | Sayısal entity `&#58;` URL fragment sanılmadan çözülüp engellenmeli | Boş dize döndürüldü | **PASS** |
| 48 | `sec01_clean_url_rejects_numeric_tab_entity` | `cleanUrl('jav&#x09;ascript:alert(1)')` | Hex tab entity `&#x09;` çözülüp engellenmeli | Boş dize döndürüldü | **PASS** |
| 49 | `sec01_clean_url_rejects_hex_j_entity` | `cleanUrl('&#x6a;avascript:alert(1)')` | Hex entity `&#x6a;` çözülüp engellenmeli | Boş dize döndürüldü | **PASS** |
| 50 | `sec01_clean_url_rejects_numeric_proto_relative` | `cleanUrl('&#47;&#47;evil.com')` | Sayısal entity protokol-göreceli link engellenmeli | Boş dize döndürüldü | **PASS** |
| 51 | `sec01_clean_url_rejects_numeric_backslash_slash` | `cleanUrl('/&#92;evil.com')` | Sayısal entity ters bölü link engellenmeli | Boş dize döndürüldü | **PASS** |
| 52 | `sec01_clean_url_preserves_query_entities` | `cleanUrl('https://example.com/search?a=1&copy=2&reg=3#sec')` | Sorgu parametresi entiteleri bozulmadan korunmalı | Sorgu parametreleri aynen korundu | **PASS** |
| 53 | `sec01_clean_srcset_rejects_tag_fragments` | `cleanSrcset('data:text/html,<script>alert(1)</script> 1x...')` | srcset içinde HTML etiket parçaları silinmeli | Güvensiz srcset tamamen temizlendi | **PASS** |
| 54 | `sec01_iframe_dangerous_allow_directives_stripped` | `<iframe src="..." allow="camera; microphone; geolocation; autoplay; fullscreen">` | İframe'deki tehlikeli izin direktifleri ayıklanmalı | Sadece `autoplay; fullscreen` kaldı | **PASS** |
| 55 | `sec01_iframe_inner_markup_purged` | `<iframe src="..."><p>Inner phish</p><img src=x onerror=alert(1)></iframe>` | İframe içindeki tüm HTML çocukları temizlenmeli | İframe içi tamamen boşaltıldı | **PASS** |
| 56 | `sec01_markdown_balanced_parens_in_url` | `[PHP Wiki](https://en.wikipedia.org/wiki/PHP_(disambiguation))` | URL içindeki dengeli parantezler linki kesmemeli | Tam URL link üretildi | **PASS** |
| 57 | `sec01_markdown_url_underscores_not_converted_to_strong` | `[Underscore Link](https://example.com/a__b__c)` | URL içindeki alt çizgiler `<strong>` etiketine dönüşmemeli | `href="https://example.com/a__b__c"` korundu | **PASS** |
| 58 | `sec01_markdown_nested_image_inside_link_rendered` | `[![Build](https://img.shields.io/a.png)](https://example.com)` | İç içe görsel linki (`[![alt](img)](url)`) eksiksiz açılmalı | `<a href="..."><img ...></a>` üretildi | **PASS** |
| 59 | `sec01_revision_fixture_inserted` | `post_revisions` sentetik zerk | Test için kirli revizyon zerki | Başarıyla eklendi | **PASS** |
| 60 | `sec01_restore_revision_sanitizes_html` | `PostRepository::restoreRevision()` | Revizyon geri yüklenirken HTML sanitizasyonu uygulanmalı | Geri yüklenen içerik XSS'ten arındırıldı | **PASS** |
| 61 | `sec01_wp_wxr_importer_preserves_responsive_picture_sizes` | `WpWxrImporter::cleanContent()` + `sanitizeHtml()` | WordPress göçünde `<picture>` ve responsive `sizes`/`srcset` korunmalı | Responsive resim yapısı korundu | **PASS** |
| 62 | `sec01_newsletter_enqueue_sanitizes_html_body` | `NewsletterManager::enqueueCampaign()` | E-bülten HTML kampanyası kuyruğa atılırken sunucuda temizlenmeli | Kuyruktaki e-postadan XSS arındırıldı | **PASS** |
| 63 | `author_login_acquired_csrf` | `/yonetim-test/login` (Yazar girişi) | HTTP login + oturum CSRF token alımı | CSRF token alındı (HTTP 200/302) | **PASS** |
| 64 | `sec01_preview_html_allowed_when_flag_enabled` | `POST /yonetim-test/editor/preview` (`allow_raw_html_preview=true`) | Temizlenmiş HTML önizlemesi sunulmalı | HTTP `200 OK` | **PASS** |
| 65 | `sec01_preview_html_returns_no_store` | `POST /yonetim-test/editor/preview` | Önizleme asla önbelleklenmemeli | `Cache-Control: no-store, no-cache` | **PASS** |
| 66 | `sec01_preview_html_body_is_sanitized` | `POST /yonetim-test/editor/preview` (XSS payload ile) | Önizleme yanıtı içindeki XSS temizlenmeli | `<script>` ve `javascript:` arındırıldı | **PASS** |
| 67 | `sec01_markdown_preview_200_and_safe` | `POST /yonetim-test/editor/preview` (Markdown) | Markdown önizlemesi çalışmalı | HTTP `200 OK` + `no-store` | **PASS** |
| 68 | `sec01_raw_html_preview_blocked_403_when_flag_false` | `POST /yonetim-test/editor/preview` (`allow_raw_html_preview=false`) | Bayrak kapalıyken 403 Forbidden dönmeli | HTTP `403 Forbidden` | **PASS** |
| 69 | `sec01_blocked_preview_returns_no_store` | `POST /yonetim-test/editor/preview` (403 yanıtı) | Engellenen önizleme önbelleklenmemeli | `Cache-Control: no-store, no-cache` | **PASS** |

---

## Birleşik Test Koşucusu Sonucu (`tools/test_runner.php --json`)

- `php_lint`: `156/156` dosya kontrol edildi, `0` hata (`duration_ms=44564.4`)
- `js_syntax`: `2/2` dosya (`public/assets/admin.js`, `public/assets/editor.js`), `0` hata
- `sbom_and_assets`: PASS (`4` varlık doğrulandı, dış paket `0`)
- `r00_01_acceptance`: `38/38` PASS
- `r00_02_baseline`: `14/14` rota smoke PASS, `home_cold_ttfb_ms=48.876`, `home_warm_p95_ttfb_ms=41.204`, `4/4` ekran görüntüsü
- `r00_03_safety_gates`: `63/63` PASS
- `r01_01_content_sanitization`: `69/69` PASS
- **Sonuç:** `ok: true`, Çıkış kodu `0`.
