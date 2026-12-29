<?php
declare(strict_types=1);
require dirname(__DIR__) . '/private/bootstrap.php';
require_once dirname(__DIR__) . '/private/public_photo_cache.php';
require_once dirname(__DIR__) . '/private/public_social_footer.php';
if (is_post() && array_key_exists('admin_preview_action', $_POST)) {
  require_auth();
  check_csrf();
  $action = $_POST['admin_preview_action'];
  if (!is_string($action) || !in_array($action, ['start', 'stop', 'split_on', 'split_off'], true)) {
    http_response_code(400); exit('Ongeldige voorbeeldactie.');
  }
  if ($action === 'start') {
    $_SESSION['admin_catalog_preview'] = $_SESSION['admin_id'];
    unset($_SESSION['catalog_split_preview']);
  } elseif ($action === 'stop') {
    unset($_SESSION['admin_catalog_preview'], $_SESSION['catalog_split_preview']);
  } else {
    if (!admin_preview_active()) { http_response_code(403); exit('Geen actieve adminvoorbeeldsessie.'); }
    $_SESSION['catalog_split_preview'] = $action === 'split_on';
  }
  redirect(in_array($action, ['split_on', 'split_off'], true) ? 'kavels.php' : 'index.php');
}
require_public_site_online();
$legacyFilters = [];
foreach (['deel', 'favorieten', 'nummers', 'pagina'] as $key) {
  if (is_string($_GET[$key] ?? null) && $_GET[$key] !== '') $legacyFilters[$key] = $_GET[$key];
}
if ($legacyFilters) {
  header('Location: ' . url('kavels.php', $legacyFilters) . '#kavelresultaten', true, 302);
  exit;
}
$artistPageUnavailable = ($_GET['kunstenaar'] ?? null) === 'niet-beschikbaar';
if ($artistPageUnavailable) header('Cache-Control: no-store');
require_once dirname(__DIR__) . '/private/visitor_stats.php';
track_catalog_view();
$s = settings();
$published = (int)($s['is_published'] ?? 0) === 1 || admin_preview_active();
$showGoodCauses = (int)($s['show_good_causes'] ?? 0) === 1 || admin_preview_active();
$date = !empty($s['event_date']) ? date_nl($s['event_date']) : 'Verwacht in oktober 2027';
$title = (string)($s['title'] ?? 'Veilingcatalogus');
$subtitle = (string)($s['subtitle'] ?? 'Een bijzondere selectie');
?><!doctype html>
<html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="theme-color" content="#850015"><meta name="description" content="<?=e($published ? "Bekijk de kavels, foto's en beschrijvingen van " . $title . ". Bieden gebeurt uitsluitend op locatie." : $title . ". Een veiling voor het goede doel, georganiseerd door 41 Lokeren.")?>"><title><?=e($title)?> | 41 Lokeren</title><?php if (!admin_preview_active()): ?><link rel="canonical" href="https://41lokeren.be/"><?php endif; ?><link rel="icon" type="image/png" sizes="48x48" href="<?=e(url('favicon.png', ['v' => 19]))?>"><link rel="stylesheet" href="<?=e(url('assets/catalogus.css'))?>?v=216">
<link rel="stylesheet" href="<?=e(url('assets/homepage-bundle.css'))?>?v=15">
</head>
<body data-legacy-catalog-url="<?=e(url('kavels.php'))?>">
  <?php admin_preview_banner(); ?>
  <header class="site-header front-header" id="top">
    <div class="shell header-inner front-header-inner">
      <a class="brand front-brand" href="<?=e(url('index.php'))?>" aria-label="41 Lokeren - naar startpagina">
        <span class="brand-mark" aria-hidden="true"></span>
        <span class="brand-name">41 LOKEREN</span>
      </a>
      <nav class="header-nav front-nav" aria-label="Hoofdnavigatie">
        <?php if ($published): ?><a href="<?=e(url('kavels.php'))?>">Bekijk kavels</a><?php endif; ?>
        <a href="<?=e(url('kunstenaars.php'))?>">Kunstenaars</a>
        <a href="<?=e(url('goede-doel.php'))?>">Het goede doel</a>
        <a href="<?=e(url('vorige-editie.php'))?>">Vorige editie</a>
        <?php if ((int)($s['show_report_issue_link'] ?? 0) === 1): ?><a href="https://github.com/pecharko/Veiling/issues/new/choose" rel="noreferrer">Probleem melden</a><?php endif; ?>
        <?php if(!empty($s['contact_email'])): ?><a class="front-contact-link" href="mailto:<?=e($s['contact_email'])?>">Contact</a><?php endif; ?>
        <?php if ($published): ?><a id="favoriteLink" class="header-favorites" href="<?=e(url('kavels.php',['favorieten'=>1]))?>#kavelresultaten" aria-label="Mijn favorieten"><span aria-hidden="true">♡</span> <span id="favoriteCount">0</span></a><?php endif; ?>
      </nav>
      <?php require __DIR__ . '/mobile-menu.php'; ?>
    </div>
  </header>
  <main>
    <?php if ($artistPageUnavailable): ?>
      <p class="shell artists-overview-empty" role="status"><strong>Kunstenaarspagina niet beschikbaar</strong></p>
    <?php endif; ?>
    <section class="front-hero" aria-labelledby="front-title">
      <div class="shell front-hero-inner">
        <div class="front-hero-copy">
          <div class="front-hero-heading">
            <img class="front-hero-art" src="<?=e(public_photo_url('assets/poster-41-transparent.webp'))?>"
                 srcset="<?=e(public_photo_url('assets/poster-41-transparent-88.webp'))?> 88w,
                   <?=e(public_photo_url('assets/poster-41-transparent-176.webp'))?> 176w,
                   <?=e(public_photo_url('assets/poster-41-transparent.webp'))?> 390w"
                 sizes="(max-width: 650px) 46px, (max-width: 1000px) 7vw, 78px" alt="" width="390" height="575">
            <h1 id="front-title">2<sup>e</sup> Kunstveiling <span>voor het goede doel</span></h1>
            <p class="front-hero-intro">Kunst, lifestyle, antiek en vintage voor een warm verhaal</p>
          </div>
          <section class="front-facts" aria-label="Veiling in het kort">
            <div class="front-facts-grid">
              <div class="front-fact">
                <span class="front-fact-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M7 3v4M17 3v4M3 10h18"/><path d="M7 14h3v3H7z"/></svg></span>
                <span><strong>Veilingsdag</strong><small><?=e($date)?></small><small><?=e($s['event_time'] ?: 'Tijdstip wordt aangekondigd')?></small></span>
              </div>
              <div class="front-fact">
                <span class="front-fact-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M20 10c0 5-8 12-8 12S4 15 4 10a8 8 0 1116 0Z"/><circle cx="12" cy="10" r="2.7"/></svg></span>
                <span><strong>Locatie</strong><small><?=e($s['location'] ?: 'Wordt aangekondigd')?></small><?php if(!empty($s['address'])): ?><small><?=e($s['address'])?></small><?php endif; ?></span>
              </div>
            </div>
          </section>
        </div>
        <div class="front-hero-photo">
          <img class="front-hero-gallery" src="<?=e(public_photo_url('assets/vorige-editie-zaal-560.webp'))?>"
               srcset="<?=e(public_photo_url('assets/vorige-editie-zaal-560.webp'))?> 560w,
                 <?=e(public_photo_url('assets/vorige-editie-zaal-800.webp'))?> 800w,
                 <?=e(public_photo_url('assets/vorige-editie-zaal-1600.webp'))?> 1600w"
               sizes="(max-width: 650px) 100vw, (max-width: 1500px) 34vw, 510px"
               alt="Podium en publiek in de theaterzaal tijdens de vorige kunstveiling"
               width="800" height="600" fetchpriority="high" decoding="async">
        </div>
      </div>
    </section>

    <div class="shell front-feature-grid">
      <a class="front-feature-card front-feature-artists" aria-label="Deelnemende kunstenaars" href="<?=e(url('kunstenaars.php'))?>">
        <span class="front-feature-artists-banner">
          <img src="<?=e(public_photo_url('assets/deelnemende-kunstenaars-v4.webp'))?>"
               alt="" width="1366" height="750" loading="lazy" decoding="async">
          <span class="front-feature-artists-title" aria-hidden="true">Ontdek onze deelnemende kunstenaars</span>
        </span>
        <span class="front-btn front-btn-primary" aria-hidden="true">Deelnemende kunstenaars</span>
      </a>
    </div>

    <?php if ($showGoodCauses): ?>
    <section class="front-good-causes" aria-labelledby="front-good-causes-title">
      <div class="shell">
        <header class="front-good-causes-heading">
          <img src="<?=e(url('goede-doel.php', ['afbeelding' => 'slagzin']))?>"
               alt="Van de hand met een hart" width="440" height="244" loading="lazy" decoding="async">
          <p>Onze goede doelen</p>
          <h2 id="front-good-causes-title">Samen het verschil maken</h2>
        </header>
        <div class="front-good-causes-grid">
          <article class="front-good-cause">
            <img src="<?=e(url('goede-doel.php', ['afbeelding' => 'emiliani']))?>"
                 alt="" width="440" height="349" loading="lazy" decoding="async">
            <div class="front-good-cause-copy">
              <h3>1. Emiliani</h3>
              <p>Aankoop van een elektrische bakfiets voor klusjes in de buurt. Emiliani ondersteunt volwassenen met een verstandelijke beperking.</p>
              <a href="<?=e(url('goede-doel.php'))?>#emiliani-title">Meer over Emiliani <span aria-hidden="true">→</span></a>
            </div>
          </article>
          <article class="front-good-cause">
            <img src="<?=e(url('goede-doel.php', ['afbeelding' => 'matinu']))?>"
                 alt="" width="440" height="424" loading="lazy" decoding="async">
            <div class="front-good-cause-copy">
              <h3>2. Matinu vzw</h3>
              <p>Mentale coaching met en door paarden voor kinderen en jongeren.</p>
              <a href="<?=e(url('goede-doel.php'))?>#matinu-title">Meer over Matinu <span aria-hidden="true">→</span></a>
            </div>
          </article>
        </div>
      </div>
    </section>
    <?php endif; ?>

    <?php if ((int)($s['show_artist_recruitment'] ?? 1) === 1): ?>
    <section class="front-recruit front-recruit-artist" aria-labelledby="front-recruit-artist-title">
      <div class="shell front-recruit-artist-grid">
        <div class="front-recruit-photo front-recruit-illustration">
          <img src="<?=e(public_photo_url('assets/schilderspenselen-illustratie.webp'))?>" alt="Geïllustreerde schilderspenselen in een pot met verfspatten" width="640" height="640" loading="lazy" decoding="async">
        </div>
        <div class="front-recruit-copy">
          <p class="front-recruit-eyebrow">41 LOKEREN ZOEKT CREATIEF TALENT</p>
          <h2 id="front-recruit-artist-title">Ben jij <em>kunstenaar?</em></h2>
          <p class="front-recruit-lead">Stel jouw werk tentoon in de kunstveiling van 41 Lokeren.</p>
          <p>We zijn op zoek naar kunstenaars die hun werk willen voorstellen en tegelijk een goed doel willen steunen.</p>
        </div>
        <div class="front-recruit-benefits">
          <ul>
            <li>Zichtbaarheid op onze website en sociale media</li>
            <li>Jij bepaalt zelf welk deel van de verkoopprijs naar het goede doel gaat</li>
            <li>Persoonlijke begeleiding door ons veilingteam</li>
          </ul>
          <a class="front-recruit-button" href="<?=e(url('kunstenaar-interesse.php'))?>">Ik wil graag deelnemen <span aria-hidden="true">→</span></a>
        </div>
      </div>
    </section>

    <?php endif; ?>

    <?php if ((int)($s['show_artwork_recruitment'] ?? 1) === 1): ?>
    <section class="front-recruit front-recruit-lot" aria-labelledby="front-recruit-lot-title">
      <div class="shell front-recruit-artist-grid">
        <div class="front-recruit-photo front-recruit-illustration">
          <img src="<?=e(public_photo_url('assets/kunstwerk-op-schildersezel-illustratie.webp'))?>"
               alt="Illustratie van een abstract schilderij op een houten schildersezel"
               width="640" height="640" loading="lazy" decoding="async">
        </div>
        <div class="front-recruit-copy">
          <p class="front-recruit-eyebrow">OOK JOUW KUNSTWERK KAN HET VERSCHIL MAKEN</p>
          <h2 id="front-recruit-lot-title">Heb jij een <em>kunstwerk?</em></h2>
          <p class="front-recruit-lead">Ook jouw kunstwerk verdient een bijzonder verhaal.</p>
          <p>Heb je een bijzonder kunstwerk dat je graag ter beschikking stelt? We leggen je persoonlijk uit hoe deelname aan onze veiling verloopt.</p>
        </div>
        <div class="front-recruit-benefits">
          <ul>
            <li>Jij kiest welk deel van de verkoopprijs naar het goede doel gaat</li>
            <li>We geven jouw werk extra zichtbaarheid via onze website en sociale media</li>
          </ul>
          <a class="front-recruit-button front-recruit-button-outline" href="<?=e(url('kunstwerk-interesse.php'))?>">Ik heb een kunstwerk <span aria-hidden="true">→</span></a>
        </div>
      </div>
    </section>
    <?php endif; ?>

  </main><footer class="footer"><div class="shell footer-inner public-footer-inner"><span class="footer-brand"><strong>41 LOKEREN · VEILING 2027</strong></span><p class="footer-secondary-note">Geen online biedingen. Geen registratie vereist.</p><a href="<?=e(url('privacy.php'))?>">Privacy</a><a href="https://pecharko-website.pages.dev/">Designed by Pecharko</a><?php public_social_footer(); ?></div></footer><script src="<?=e(url('assets/catalogus.js'))?>?v=4" defer></script>
</body></html>
