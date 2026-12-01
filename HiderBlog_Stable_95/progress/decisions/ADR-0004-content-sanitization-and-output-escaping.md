# ADR-0004: Güvenilir İçerik Temizleme ve Çıktı Güvenliği (SEC-01)

- **Durum:** Accepted
- **Tarih:** 2026-11-29
- **İlişkili Alt Faz:** `R01.01`
- **İlişkili Gereksinimler:** `SEC-01`
- **Karar Sahibi / Onay:** ST95 Güvenlik ve Mimari Programı / Bağımsız Kod İncelemesi

## Bağlam ve Problem

28 Kasım 2026 tarihli ilk denetimde (`ST95_SOURCE_AUDIT_REFERENCE.md`) ve `tests/r00_02_baseline_suite.php` baseline testinde tespit edildiği üzere:
1. `core/Content/ContentRenderer.php:338–357` HTML temizleme işlemini yetersiz düzenli ifadelerle (`preg_replace`) yürütüyordu. Yalnızca tırnaklı `href="..."` ve `src="..."` özniteliklerini kontrol ettiği için tırnaksız `javascript:` URL'leri (`<a href=javascript:alert(1)>`) temizleyiciden geçiyordu.
2. Ters slash ve boşluksuz event handler'lar (`<img/src=x/onerror=alert(1)>`, `<details open ontoggle=alert(1)>`), entite obfuscation'ları (`jav&#x09;ascript:`, `jav&#x0D;ascript:`), tehlikeli şemalar (`data:text/html`, `vbscript:`, `file:`, `//evil.com`) ve yabancı ad alanları (`<svg>`, `<math>`, vb.) düzenli ifadelerin kaçırdığı zafiyet yüzeyleriydi.
3. Ham HTML önizlemesi (`PostController::preview()`) ve `public/assets/editor.js` istemci tarafında `innerHTML` ile sunucu yanıtını doğrudan DOM'a ekliyordu; bu nedenle R00.03'te `safety.allow_raw_html_preview` geçici olarak kapatılmıştı.
4. Sıfır üretim kurulum bağımlılığı ilkesini korurken, modern standartlara tam uyumlu bir HTML5 ayrıştırıcı ve izinli etiket/öznitelik temizleyicisi gerekiyordu.

## Karar

1. **WHATWG HTML5 Uyumlu `Core\Security\HtmlSanitizer`:**
   - PHP 8.4'ün yerleşik WHATWG HTML5 ayrıştırıcısı `\Dom\HTMLDocument::createFromString()` (ve `\DOMDocument` yedek modu) kullanılarak sıfır dış bağımlılıkla çalışan tam izinli liste (allowlist) temizleyicisi [HtmlSanitizer.php](file:///c:/Users/alici/OneDrive/Desktop/hiderblog2/core/Security/HtmlSanitizer.php) oluşturuldu.
   - **İzinli Etiketler:** Yalnızca zengin yayıncılık için gerekli semantik HTML5 etiketleri (`h1`–`h6`, `p`, `br`, `hr`, `div`, `span`, `strong`, `b`, `em`, `i`, `u`, `s`, `strike`, `del`, `ins`, `mark`, `small`, `sub`, `sup`, `code`, `pre`, `kbd`, `samp`, `var`, `blockquote`, `q`, `cite`, `aside`, `ul`, `ol`, `li`, `dl`, `dt`, `dd`, `table`, `thead`, `tbody`, `tfoot`, `tr`, `th`, `td`, `caption`, `colgroup`, `col`, `a`, `img`, `figure`, `figcaption`, `picture`, `source`, `details`, `summary`).
   - **Yok Edilen Etiketler (Çocuklarıyla Birlikte):** Yürütülebilir veya saldırı yüzeyi oluşturan tüm etiketler (`script`, `style`, `frame`, `frameset`, `object`, `embed`, `applet`, `form`, `input`, `button`, `textarea`, `select`, `option`, `optgroup`, `meta`, `link`, `base`, `svg`, `math`, `template`, `noscript`, `canvas`, `video`, `audio`, `portal`, `dialog`, `marquee`, `blink`, `body`, `html`, `head`, `title`, `isindex`) ve HTML yorumları (`<!-- ... -->`) tamamen silinir.
   - **Bilinmeyen Etiketler (Unwrap):** İzinli listede olmayan ancak tehlikeli konteyner da sayılmayan etiketlerin çocuk metinleri korunarak etiket kabuğu kaldırılır (veri kaybı önlenir).
2. **Güvenli Embed ve Medya Sözleşmesi:**
   - `iframe` etiketi yalnızca doğrulanmış güvenli video sağlayıcıları (`youtube.com/embed/`, `youtube-nocookie.com/embed/`, `player.vimeo.com/video/`) için izinlidir. İzinli iframe'lere otomatik olarak `loading="lazy"`, `sandbox="allow-scripts allow-same-origin allow-presentation"` ve `referrerpolicy="strict-origin-when-cross-origin"` zorunlu kılınır; diğer tüm iframe'ler koşulsuz silinir.
   - `img` etiketleri güvenli `src` taşımıyorsa DOM'dan tamamen temizlenir.
3. **Öznitelik ve URL Güvenliği:**
   - `on*` ile başlayan tüm JavaScript olay dinleyicileri (`onclick`, `onerror`, `onload`, `ontoggle`, vb.) koşulsuz temizlenir.
   - `a[target="_blank"]` durumunda `rel="noopener noreferrer"` otomatik olarak eklenir.
   - URL temizleyici (`cleanUrl`): ASCII kontrol karakterleri, sıfır genişlikli karakterler ve whitespace temizlenir; HTML entiteleri (`jav&#x09;ascript:`) normalize edilerek çözülür; `//` (protokol-göreceli), `javascript:`, `vbscript:`, `data:`, `file:`, `blob:`, `about:` kesinlikle reddedilir; yalnızca güvenli göreceli yollar (`/`, `#`, `?`) ile `http`, `https`, `mailto`, `tel` şemalarına izin verilir.
   - `style` özniteliği: `url()`, `expression()`, `@import`, `-moz-binding`, `javascript:` içeren veya tehlikeli karakter barındıran bildirimler ayıklanır; yalnızca güvenli CSS özellikleri (`color`, `background-color`, `text-align`, `font-size`, `margin`, `padding`, `border`, `width`, `height`, vb.) muhafaza edilir.
4. **Çok Katmanlı Entegrasyon:**
   - `ContentRenderer::sanitizeHtml()` ve `ContentRenderer::sanitizeUrl()` doğrudan `HtmlSanitizer`'a bağlanmıştır.
   - `PostRepository::validateAndPrepare()` HTML formatındaki içerikleri kaydederken sunucu tarafında temizler.
   - `WpWxrImporter` ve `NewsletterManager` aynı `HtmlSanitizer` motorundan geçer.
   - `public/assets/editor.js` istemci tarafında savunma derinliği olarak önizleme içeriğine DOMParser allowlist filtresi uygulayarak yürütülebilir etiketleri (`<script>`, `<iframe>` dışı / `srcdoc`, `<svg>`, `<math>`), inline `on*` ve güvensiz URL protokollerini ayıklar.
5. **Önizleme Güvenlik Bayrağı (`safety.allow_raw_html_preview`):**
   - Varsayılan fail-closed (`false`) durumunda `PostController::preview()` ham HTML için `403 Forbidden` + `Cache-Control: no-store` döndürmeye devam eder.
   - `safety.allow_raw_html_preview = true` olarak yapılandırıldığında, ham HTML önizleme güvenli şekilde `HtmlSanitizer` üzerinden geçirilerek `200 OK` + `Cache-Control: no-store` ile servis edilir (XSS çalıştırılamaz).
   - Markdown önizlemesi her zaman güvenli şekilde `200 OK` + `no-store` ile sunulur.

## Alternatifler ve Neden Reddedildi

- **Düzenli ifadeleri (regex) genişletmek:** HTML grameri ve tarayıcı parser farklılıkları regex ile güvenli kılınamaz; mXSS ve entite hilelerine karşı kırılgandır; reddedildi.
- **Harici ağır Composer paketi (HTMLPurifier) eklemek:** 15MB+ dosya boyutu, yüzlerce sınıf ve sıfır üretim kurulum bağımlılığı kuralına aykırılık teşkil eder; reddedildi.
- **PHP 8.4 WHATWG HTML5 parser'ı temel almak:** Yerleşik, C düzeyinde hızlı, tarayıcı uyumlu ve sıfır bağımlılıklı en sağlam çözümdür; seçildi.

## Doğrulama ve Geri Alma (Rollback)

- **Doğrulama:** `php tests/r01_01_acceptance_test.php` (69/69 PASS), `php tools/test_runner.php --json` (tüm alt fazlar + lint + sbom PASS), `php tools/verify_release_zip.php --json` (0 hata), `php tools/secret_scan.php` (0 bulgu); bağımsız code review (`PASS`).
- **Geri alma:** `core/Content/ContentRenderer.php` ve `core/Security/HtmlSanitizer.php` değişiklikleri bağımsızdır; geri alma durumunda önceki regex motoruna dönülebilir ancak güvenlik açığı yeniden ortaya çıkar.
