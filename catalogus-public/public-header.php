<?php
declare(strict_types=1);

if (!function_exists('settings')) {
    http_response_code(404);
    exit;
}

$headerPage = basename($_SERVER['SCRIPT_NAME'] ?? '');
$headerSettings = settings();
$headerPreview = admin_preview_active();
$headerPublished = (int)($headerSettings['is_published'] ?? 0) === 1 || $headerPreview;
$headerCauses = (int)($headerSettings['show_good_causes'] ?? 0) === 1 || $headerPreview;
$headerLinks = [
    'index.php' => 'Home',
    'kavels.php' => 'Bekijk kavels',
    'kunstenaars.php' => 'Kunstenaars',
    'goede-doel.php' => 'De goede doelen',
    'vorige-editie.php' => 'Vorige editie',
];
unset($headerLinks[$headerPage]);
if (!$headerPublished) unset($headerLinks['kavels.php']);
if (!$headerCauses && in_array($headerPage, ['index.php', 'kavels.php'], true)) {
    unset($headerLinks['goede-doel.php']);
}
$headerContact = ($headerSettings['contact_email'] ?? '') ?: 'veiling@41lokeren.be';
$headerCatalog = $headerPage === 'kavels.php';
$headerFavoritesActive = $headerCatalog && $onlyFavorites;
$headerFavoritesUrl = $headerCatalog
    ? $resultsLink($headerFavoritesActive ? $filters : $filters + ['favorieten' => 1])
    : url('kavels.php', ['favorieten' => 1]) . '#kavelresultaten';
?>
<header class="site-header public-site-header" id="top">
  <div class="header-inner">
    <a class="brand" href="<?=e(url('index.php'))?>" aria-label="41 Lokeren - naar startpagina">
      <span class="brand-mark" aria-hidden="true"></span>
      <span class="brand-name">41 LOKEREN</span>
    </a>
    <?php foreach ([false, true] as $headerMobile): ?>
      <?php if ($headerMobile): ?><details class="public-mobile-menu"><summary>Menu</summary><?php endif; ?>
      <nav <?= $headerMobile ? '' : 'class="header-nav"' ?> aria-label="Hoofdnavigatie">
        <?php foreach ($headerLinks as $headerRoute => $headerLabel): ?>
          <a href="<?=e(url($headerRoute))?>"><?=e($headerLabel)?></a>
        <?php endforeach; ?>
        <a href="mailto:<?=e($headerContact)?>">Contact</a>
        <?php if ($headerPublished): ?>
          <a <?= $headerMobile ? '' : 'id="favoriteLink"' ?> class="header-favorites" data-header-favorites
            <?= $headerCatalog ? 'data-catalog-favorites-toggle' : '' ?>
            <?= $headerFavoritesActive ? 'aria-current="true"' : '' ?>
            href="<?=e($headerFavoritesUrl)?>" hidden aria-label="<?= $headerFavoritesActive ? 'Toon alle kavels' : 'Mijn favorieten' ?>">
            <span aria-hidden="true"><?= $headerFavoritesActive ? '♥' : '♡' ?></span>
            <?php if ($headerMobile): ?><?= $headerFavoritesActive ? 'Toon alle kavels' : 'Mijn favorieten' ?><?php endif; ?>
            <span data-favorite-count<?= $headerMobile ? '' : ' id="favoriteCount"' ?>>0</span>
          </a>
        <?php endif; ?>
        <a class="public-header-offer" href="<?=e(url('kunstwerk-interesse.php'))?>">Werk aanbieden <span aria-hidden="true">→</span></a>
      </nav>
      <?php if ($headerMobile): ?></details><?php endif; ?>
    <?php endforeach; ?>
  </div>
</header>
<script src="<?=e(url('assets/catalogus.js', ['v' => 13]))?>"
  <?php if (!admin_preview_active()): ?>data-favorite-check-url="<?=e(url('kavels.php', ['favorieten-controle' => 1]))?>"<?php endif; ?> defer></script>
