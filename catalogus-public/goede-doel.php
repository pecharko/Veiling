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
  <link rel="stylesheet" href="<?=e(url('assets/goede-doel.css'))?>?v=5">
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
      <?php if ($showGoodCauses): ?>
        <h1 id="cause-announcement-title">Twee goede doelen voor de kunstveiling</h1>
        <img class="cause-illustration" src="<?=e(url('goede-doel.php', ['afbeelding' => '2027']))?>"
             alt="Van de hand met een hart. Een bakfiets voor Emiliani en begeleiding met paarden bij Matinu vzw."
             width="1366" height="750">
      <?php else: ?>
        <p class="front-eyebrow">HET GOEDE DOEL VAN DE KOMENDE EDITIE</p>
        <h1 id="cause-announcement-title">Binnenkort stellen we het goede doel voor.</h1>
        <p>Welke organisatie of welk project door deze editie wordt ondersteund, maken we bekend zodra de keuze officieel is aangekondigd. Op deze pagina lees je dan meer over het initiatief en wat de steun mogelijk maakt.</p>
      <?php endif; ?>
    </div>
  </section>
  <?php if ($showGoodCauses): ?>
    <div class="shell cause-projects">
      <article class="cause-project" aria-labelledby="emiliani-title">
        <h2 id="emiliani-title">Emiliani</h2>
        <h3>Een elektrische bakfiets voor buurtklusjes</h3>
        <p>Emiliani ondersteunt in Lokeren volwassenen met een verstandelijke beperking. Met hulp bij wonen, dagbesteding en individuele begeleiding krijgen zij de ruimte om zo zelfstandig mogelijk te leven en deel te nemen aan het buurtleven.</p>
        <p>Met een elektrische bakfiets kan Emiliani gereedschap en materiaal meenemen voor klusjes in de buurt.</p>
        <p><a href="https://www.emiliani.be/">Bezoek de website van Emiliani</a></p>
      </article>
      <article class="cause-project" aria-labelledby="matinu-title">
        <h2 id="matinu-title">Matinu vzw</h2>
        <h3>Coaching met en door paarden</h3>
        <p>Matinu vzw begeleidt kinderen, jongeren en volwassenen die dreigen vast te lopen, bijvoorbeeld op school of in het dagelijks leven. De vereniging biedt betaalbare begeleiding op maat, met aandacht voor zelfvertrouwen en het ontdekken van talenten.</p>
        <p>De veiling steunt de begeleiding van kinderen en jongeren. Contact met de paarden biedt hun in een rustige omgeving ruimte om vertrouwen op te bouwen en opnieuw stappen te zetten.</p>
        <p><a href="https://www.matinu.be/">Bezoek de website van Matinu vzw</a></p>
      </article>
    </div>
  <?php endif; ?>
  <section class="shell cause-story" aria-labelledby="cause-story-title">
    <div>
      <p class="front-eyebrow">WAAROM WE DIT ORGANISEREN</p>
      <h2 id="cause-story-title">Bijzondere stukken.<br><em>Een betekenisvol gebaar.</em></h2>
    </div>
    <div class="cause-story-copy">
      <p>41 Lokeren organiseert een veiling voor het goede doel. Kunstenaars, schenkers, bezoekers en vrijwilligers dragen elk op hun manier bij aan <?= $showGoodCauses ? 'twee projecten die mensen ondersteunen.' : 'een initiatief dat mensen samenbrengt.' ?></p>
      <p>Op de website kun je de kavels ontdekken en je favorieten bewaren. Bieden gebeurt uitsluitend tijdens de fysieke veiling, niet online.</p>
    </div>
  </section>
  <section class="shell cause-last" aria-labelledby="cause-last-title">
    <h2 id="cause-last-title">Ook jouw aanwezigheid maakt het verschil.</h2>
    <p>Kom de bijzondere stukken bekijken, ontdek de verhalen achter de kavels en beleef de veiling mee.</p>
    <div class="cause-actions"><a class="back-link" href="<?=e(url('kavels.php'))?>">← Terug naar de catalogus</a></div>
  </section>
</main>
<footer class="footer"><div class="shell footer-inner public-footer-inner"><span class="footer-brand"><strong>41 LOKEREN · VEILING 2027</strong></span><p class="footer-secondary-note">Geen online biedingen. Geen registratie vereist.</p><a href="<?=e(url('privacy.php'))?>">Privacy</a><a href="https://pecharko-website.pages.dev/">Designed by Pecharko</a><?php public_social_footer(); ?></div></footer>
</body>
</html>
