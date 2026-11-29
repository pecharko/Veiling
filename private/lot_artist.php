<?php
declare(strict_types=1);

function artist_submission_photo_path(string $path): bool {
  return preg_match('~^kunstenaarsfoto\.php\?ref=[a-f0-9]{32}$~D',$path) === 1;
}

/** Validate optional artist metadata before storing it on a lot. */
function lot_artist_validate(string $name, string $link): array {
  $name = trim($name);
  $link = trim($link);
  if (mb_strlen($name, 'UTF-8') > 250) {
    throw new InvalidArgumentException('De naam van de kunstenaar is te lang (maximaal 250 tekens).');
  }
  if ($link === '') return [$name, ''];
  // A familiar www-address is completed to an HTTPS hyperlink on save.
  // Never prepend a scheme to arbitrary or explicitly unsupported input.
  if (preg_match('~^www\\.[a-z0-9-]+(?:\\.[a-z0-9-]+)+(?::[0-9]{1,5})?(?:[/?\\#][^\\x00-\\x20\\x7f]*)?$~iD', $link)) {
    $link = 'https://' . $link;
  }
  if ($name === '') {
    throw new InvalidArgumentException('Vul eerst de naam van de kunstenaar in voordat je een hyperlink toevoegt.');
  }
  if (strlen($link) > 2048 || preg_match('/[\x00-\x20\x7f]/', $link)) {
    throw new InvalidArgumentException('De hyperlink van de kunstenaar is ongeldig of te lang.');
  }
  $parts = parse_url($link);
  if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])
      || !in_array(strtolower($parts['scheme']), ['https', 'http'], true)
      || $parts['host'] === ''
      || isset($parts['user']) || isset($parts['pass'])
      || filter_var($link, FILTER_VALIDATE_URL) === false) {
    throw new InvalidArgumentException('Gebruik een volledige http- of https-link voor de kunstenaar.');
  }
  return [$name, $link];
}

/**
 * The name, not an icon or the entire kavel, is the clickable link.
 * Untrusted legacy rows fail closed to plain escaped text.
 */
function lot_artist_markup(array $lot): string {
  $name = trim((string)($lot['artist_name'] ?? ''));
  if ($name === '') return '';
  $safeName = htmlspecialchars($name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
  $publishedId = (int)($lot['published_artist_id'] ?? 0);
  // An unpublished or unlinked seller must never produce an artist hyperlink.
  if ($publishedId < 1) return $safeName;
  $href = htmlspecialchars(url('kunstenaar.php', ['id'=>$publishedId]), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
  return '<a href="' . $href . '">' . $safeName . '</a>';
}

/** Optional Instagram handle or strict HTTPS profile URL; rejects impersonating domains. */
function artist_instagram_validate(string $raw): string {
  $raw = trim($raw);
  if ($raw === '') return '';
  if (strlen($raw) > 2048 || preg_match('/[\\x00-\\x20\\x7f]/', $raw)) {
    throw new InvalidArgumentException('Ongeldig Instagram-profiel. Gebruik @gebruikersnaam of een volledige Instagram-profiel-URL.');
  }
  if (str_starts_with($raw, '@')) $username = substr($raw, 1);
  elseif (preg_match('~\\Ahttps://(?:www\\.)?instagram\\.com/([A-Za-z0-9._]{1,30})/?\\z~iD', $raw, $match)) $username = $match[1];
  else throw new InvalidArgumentException('Gebruik een veilig https://instagram.com/gebruikersnaam/ profieladres.');
  if (!preg_match('/\\A[A-Za-z0-9._]{1,30}\\z/D', $username)
      || str_contains($username, '..') || str_starts_with($username, '.') || str_ends_with($username, '.')) {
    throw new InvalidArgumentException('Ongeldige Instagram-gebruikersnaam.');
  }
  return 'https://www.instagram.com/' . $username . '/';
}
