<?php
declare(strict_types=1);
require dirname(__DIR__) . '/private/bootstrap.php';
require_once dirname(__DIR__) . '/private/public_social_footer.php';
require_public_site_online();
$siteSettings = settings();
$adminPreview = admin_preview_active();
$published = (int)($siteSettings['is_published'] ?? 0) === 1 || $adminPreview;
$showGoodCauses = (int)($siteSettings['show_good_causes'] ?? 0) === 1 || $adminPreview;
header('Cache-Control: no-store');
if (array_key_exists('afbeelding', $_GET)) {
  $filename = match ($_GET['afbeelding']) {
    '2027' => 'goede-doelen-2027.webp',
    'emiliani' => 'goede-doelen-emiliani.webp',
    'matinu' => 'goede-doelen-matinu.webp',
    'emiliani-foto-640' => 'goede-doelen-emiliani-foto-640.webp',
    'emiliani-foto-1200' => 'goede-doelen-emiliani-foto-1200.webp',
    'matinu-foto-640' => 'goede-doelen-matinu-foto-640.webp',
    'matinu-foto-1200' => 'goede-doelen-matinu-foto-1200.webp',
    'slagzin' => 'goede-doelen-slagzin.webp',
    default => null,
  };
  if (!$showGoodCauses || $filename === null) {
    http_response_code(404);
    exit;
  }
  $illustration = dirname(__DIR__) . '/private/' . $filename;
  if (!is_readable($illustration)) {
    http_response_code(404);
    exit;
  }
  header('Content-Type: image/webp');
  readfile($illustration);
  exit;
}
?>
<!doctype html>
<html lang="nl">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <meta name="theme-color" content="#850015">
  <meta name="description" content="<?=e($showGoodCauses
    ? 'De kunstveiling van 41 Lokeren steunt Emiliani en Matinu vzw. Ontdek wat die steun mogelijk maakt.'
    : 'Lees waarom 41 Lokeren een veiling voor het goede doel organiseert en hoe je kunt bijdragen.')?>">
  <title>De goede doelen · 41 Lokeren</title>
  <?php if (!admin_preview_active()): ?><link rel="canonical" href="https://41lokeren.be/goede-doel.php"><?php endif; ?>
  <link rel="icon" type="image/png" sizes="48x48" href="<?=e(url('favicon.png', ['v' => 19]))?>">
  <link rel="stylesheet" href="<?=e(url('assets/catalogus.css'))?>?v=216"><link rel="stylesheet" href="<?=e(url('assets/public-buttons.css'))?>?v=5">
  <link rel="stylesheet" href="<?=e(url('assets/home-v18.css'))?>?v=184">
  <link rel="stylesheet" href="<?=e(url('assets/goede-doel.css'))?>?v=6">
  <link rel="stylesheet" href="<?=e(url('assets/public-footer.css'))?>?v=1">
</head>
<body>
<?php admin_preview_banner(); ?>
<a class="cause-skip" href="#inhoud">Naar de inhoud</a>
<header class="site-header front-header">
  <div class="shell header-inner front-header-inner">
    <a class="brand front-brand" href="<?=e(url('index.php'))?>" aria-label="41 Lokeren - naar startpagina">
      <span class="brand-mark" aria-hidden="true"></span>
      <span class="brand-name">41 LOKEREN <small>KUNSTVEILING</small></span>
    </a>
    <nav class="header-nav front-nav" aria-label="Hoofdnavigatie">
      <a href="<?=e(url('index.php'))?>">Home</a>
      <?php if ($published): ?><a href="<?=e(url('kavels.php'))?>">Bekijk kavels</a><?php endif; ?>
      <a href="<?=e(url('kunstenaars.php'))?>">Kunstenaars</a>
      <a href="<?=e(url('vorige-editie.php'))?>">Vorige editie</a>
    </nav>
    <?php require __DIR__ . '/mobile-menu.php'; ?>
  </div>
</header>
<main id="inhoud">
  <section class="cause-announcement" aria-labelledby="cause-announcement-title">
    <div class="shell cause-announcement-inner">
      <a class="back-link" href="<?=e(url('index.php'))?>">← Terug naar de startpagina</a>
      <nav class="cause-breadcrumb" aria-label="Broodkruimelpad">
        <a href="<?=e(url('index.php'))?>">Home</a>
        <span aria-hidden="true">/</span>
        <span aria-current="page">De goede doelen</span>
      </nav>
      <?php if ($showGoodCauses): ?>
        <h1 id="cause-announcement-title">Twee goede doelen voor de kunstveiling</h1>
        <p class="cause-intro">De netto-opbrengst van de veiling wordt 50/50 verdeeld tussen twee bijzondere Lokerse projecten die kwetsbare mensen ondersteunen.</p>
        <div class="cause-projects">
          <article class="cause-project" aria-labelledby="emiliani-title">
            <img class="cause-project-photo"
                 src="<?=e(url('goede-doel.php', ['afbeelding' => 'emiliani-foto-640']))?>"
                 srcset="<?=e(url('goede-doel.php', ['afbeelding' => 'emiliani-foto-640']))?> 640w,
                         <?=e(url('goede-doel.php', ['afbeelding' => 'emiliani-foto-1200']))?> 1200w"
                 sizes="(max-width: 650px) calc(100vw - 32px), (max-width: 1240px) 48vw, 600px"
                 width="1200" height="715" alt="Mensen bij een elektrische bakfiets voor een buurthuis" decoding="async">
            <div class="cause-project-copy">
              <h2 id="emiliani-title">1. Emiliani</h2>
              <p class="cause-project-subtitle">Een elektrische bakfiets voor buurtklusjes</p>
              <p>Emiliani ondersteunt in Lokeren volwassenen met een verstandelijke beperking. Met hulp bij wonen, dagbesteding en individuele begeleiding krijgen zij de ruimte om zo zelfstandig mogelijk te leven en deel te nemen aan het buurtleven.</p>
              <p>Met een elektrische bakfiets kan Emiliani gereedschap en materiaal meenemen voor klusjes in de buurt.</p>
              <a class="cause-button cause-button-partner" href="https://www.emiliani.be/" target="_blank" rel="noopener">Bezoek de website van Emiliani <span aria-hidden="true">↗</span></a>
            </div>
          </article>
          <article class="cause-project" aria-labelledby="matinu-title">
            <img class="cause-project-photo"
                 src="<?=e(url('goede-doel.php', ['afbeelding' => 'matinu-foto-640']))?>"
                 srcset="<?=e(url('goede-doel.php', ['afbeelding' => 'matinu-foto-640']))?> 640w,
                         <?=e(url('goede-doel.php', ['afbeelding' => 'matinu-foto-1200']))?> 1200w"
                 sizes="(max-width: 650px) calc(100vw - 32px), (max-width: 1240px) 48vw, 600px"
                 width="1200" height="708" alt="Een kind houdt een paard vast in de wei" decoding="async">
            <div class="cause-project-copy">
              <h2 id="matinu-title">2. Matinu vzw</h2>
              <p class="cause-project-subtitle">Coaching met en door paarden</p>
              <p>Matinu vzw begeleidt kinderen, jongeren en volwassenen die dreigen vast te lopen, bijvoorbeeld op school of in het dagelijks leven. De vereniging biedt betaalbare begeleiding op maat, met aandacht voor zelfvertrouwen en het ontdekken van talenten.</p>
              <p>De veiling steunt de begeleiding van kinderen en jongeren.</p>
              <a class="cause-button cause-button-partner" href="https://www.matinu.be/" target="_blank" rel="noopener">Bezoek de website van Matinu vzw <span aria-hidden="true">↗</span></a>
            </div>
          </article>
        </div>
      <?php else: ?>
        <h1 id="cause-announcement-title">Binnenkort stellen we het goede doel voor.</h1>
        <p class="cause-intro">Welk project we met deze editie steunen, maken we bekend zodra de keuze officieel is aangekondigd.</p>
      <?php endif; ?>
    </div>
  </section>
  <section class="cause-story" aria-labelledby="cause-story-title">
    <div class="shell cause-story-inner">
      <div>
        <p class="cause-eyebrow">Waarom we dit organiseren</p>
        <h2 id="cause-story-title">Bijzondere stukken.<br><span>Een betekenisvol gebaar.</span></h2>
        <p class="cause-proceeds">
          <svg viewBox="0 0 24 30" width="24" height="30" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true">
            <circle cx="12" cy="10" r="8"/><path d="M7 16v12l5-4 5 4V16"/>
          </svg>
          100% van de netto-opbrengst gaat naar het goede doel
        </p>
      </div>
      <div class="cause-story-copy">
        <p>41 Lokeren organiseert een veiling voor het goede doel. Kunstenaars, schenkers, bezoekers en vrijwilligers dragen elk op hun manier bij aan <?= $showGoodCauses ? 'twee projecten die mensen ondersteunen.' : 'een initiatief dat mensen samenbrengt.' ?></p>
        <p>Samen zorgen we voor een tastbaar verschil.</p>
      </div>
    </div>
  </section>
  <section class="cause-last" aria-labelledby="cause-last-title">
    <div class="shell">
      <h2 id="cause-last-title">Ook jouw aanwezigheid maakt het verschil.</h2>
      <ul class="cause-event-info" aria-label="Praktische informatie">
        <li><?=e(!empty($siteSettings['event_date']) ? date_nl($siteSettings['event_date']) : 'Verwacht in oktober 2027')?></li>
        <li><?=e(($siteSettings['location'] ?? '') ?: 'Locatie wordt aangekondigd')?></li>
        <li>Vrije toegang, iedereen is welkom</li>
      </ul>
      <div class="cause-actions">
        <a class="cause-button cause-button-primary" href="<?=e(url('kunstwerk-interesse.php'))?>">Werk aanbieden <span aria-hidden="true">→</span></a>
        <?php if ($published): ?>
          <a class="cause-button cause-button-outline" href="<?=e(url('kavels.php'))?>">Bekijk de kavels <span aria-hidden="true">→</span></a>
        <?php endif; ?>
      </div>
    </div>
  </section>
</main>
<footer class="footer"><div class="shell footer-inner public-footer-inner"><span class="footer-brand"><strong>41 LOKEREN · VEILING 2027</strong></span><p class="footer-secondary-note">Geen online biedingen. Geen registratie vereist.</p><a href="<?=e(url('privacy.php'))?>">Privacy</a><a href="https://pecharko-website.pages.dev/">Designed by Pecharko</a><?php public_social_footer(); ?></div></footer>
</body>
</html>
