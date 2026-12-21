<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/private/bootstrap.php';
require_auth();
require_no_index();
if (!in_array($_SERVER['REQUEST_METHOD'], ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD');
    http_response_code(405);
    exit;
}
require_once dirname(__DIR__, 2) . '/private/visitor_stats_weekly.php';
require_once dirname(__DIR__, 2) . '/private/catalog_popularity_refresh.php';
require_once dirname(__DIR__, 2) . '/private/lot_audit.php';
require_once dirname(__DIR__, 2) . '/private/photo_overview.php';

$weeklyChartWeeks = filter_input(INPUT_GET, 'weken', FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 4, 'max_range' => 30, 'default' => 8],
]) ?: 8;
$todayUtc = visitor_stats_today_utc();
$currentMonday = $todayUtc->modify('monday this week');
$weeklyChartStart = $currentMonday->modify('-' . $weeklyChartWeeks . ' weeks');
$dailyChartDays = 14;
$dailyStart = $todayUtc->modify('-' . ($dailyChartDays - 1) . ' days');
$dailyChart = [];
for ($day = $todayUtc; $day >= $dailyStart; $day = $day->modify('-1 day')) {
    $dailyChart[$day->format('Y-m-d')] = ['label' => $day->format('d/m/Y'), 'visitors' => 0, 'views' => 0];
}
$weeklyChart = [];
$top = [];
$popularGroups = [];
$lotCovers = [];
$popularDays = null;
$popularSplitActive = false;
$popularLastSuccess = null;
$available = true;
try {
    $pdo = db();
    $top = $pdo->query("SELECT l.id AS lot_id, l.lot_number, l.title, SUM(v.views) views
      FROM (
        SELECT lot_id, views FROM visitor_stats_week_lot_totals
        UNION ALL
        SELECT lot_id, views FROM visitor_stats_lot_totals
        UNION ALL
        SELECT lot_id, views FROM visitor_stats_daily WHERE page_kind='lot'
      ) v INNER JOIN lots l ON l.id=v.lot_id
      GROUP BY l.id, l.lot_number, l.title ORDER BY views DESC, l.lot_number LIMIT 10")->fetchAll();
    try {
        [$popularGroups, $popularSplitActive, $popularDays, $popularLastSuccess] = catalog_popularity_report($pdo);
    } catch (PDOException $error) {
        if ((string)$error->getCode() !== '42S02') throw $error;
    }
    $rankedLots = array_merge($top, ...array_values($popularGroups));
    $lotIds = array_values(array_unique(array_column($rankedLots, 'lot_id')));
    if ($lotIds) {
        $placeholders = implode(',', array_fill(0, count($lotIds), '?'));
        $covers = $pdo->prepare("SELECT l.id,
            (SELECT li.path FROM lot_images li WHERE li.lot_id=l.id ORDER BY li.sort_order, li.id LIMIT 1)
            FROM lots l WHERE l.id IN ($placeholders)");
        $covers->execute($lotIds);
        $lotCovers = $covers->fetchAll(PDO::FETCH_KEY_PAIR);
    }
    // A single statement reads all tiers consistently while the cron compacts days.
    $periods = $pdo->query("SELECT week_start period_start, 1 weekly, visitor_days visitors, views
        FROM visitor_stats_week_totals
        UNION ALL
        SELECT visit_date period_start, 0 weekly, visitor_days, views
        FROM visitor_stats_day_totals
        UNION ALL
        SELECT visit_date period_start, 0 weekly, COUNT(DISTINCT visitor_id), SUM(views)
        FROM visitor_stats_daily GROUP BY visit_date");
    $visitorsByWeek = [];
    $currentMondayKey = $currentMonday->format('Y-m-d');
    $weeklyChartStartKey = $weeklyChartStart->format('Y-m-d');
    foreach ($periods as $row) {
        $date = $row['period_start'];
        $isWeek = (bool)$row['weekly'];
        if (!$isWeek && isset($dailyChart[$date])) {
            $dailyChart[$date]['visitors'] = (int)$row['visitors'];
            $dailyChart[$date]['views'] = (int)$row['views'];
        }
        if ($date >= $weeklyChartStartKey && $date < $currentMondayKey) {
            $monday = $isWeek ? $date : (new DateTimeImmutable($date, $todayUtc->getTimezone()))
                ->modify('monday this week')->format('Y-m-d');
            $visitorsByWeek[$monday] ??= ['visitors' => 0, 'views' => 0];
            $visitorsByWeek[$monday]['visitors'] += (int)$row['visitors'];
            $visitorsByWeek[$monday]['views'] += (int)$row['views'];
        }
    }
    for ($monday = $currentMonday->modify('-1 week'); $monday >= $weeklyChartStart; $monday = $monday->modify('-1 week')) {
        $week = $monday->format('Y-m-d');
        $weeklyChart[$week] = [
            'label' => $monday->format('d/m/Y') . ' – ' . $monday->modify('+6 days')->format('d/m/Y'),
        ] + ($visitorsByWeek[$week] ?? ['visitors' => 0, 'views' => 0]);
    }
} catch (PDOException $exception) {
    $available = false;
}

$visitorCharts = [
    'daily' => ['Bezoekers per dag — laatste ' . $dailyChartDays . ' dagen', 'Inclusief vandaag (UTC).', $dailyChart],
    'weekly' => ['Bezoekers per week', 'Maandag tot en met zondag (UTC). De huidige week verschijnt zodra die is afgelopen. Bezoekersdagen zijn de optelsom van de dagelijkse unieke bezoekers.', $weeklyChart],
];

$renderCover = static function (?string $cover): void {
    if ($cover !== null && $cover !== ''): ?>
      <img class="dashboard-cover" src="<?=e(url(catalog_overview_photo_path($cover, dirname(__DIR__))))?>" alt="" loading="lazy" width="52" height="52">
    <?php else: ?>
      <span class="dashboard-cover-empty" role="img" aria-label="Geen foto">▧</span>
    <?php endif;
};

admin_top('Statistieken');
?>
<style>
  :root{--visitor-chart-views-color:#b74862}
  .visitor-week-filter{display:flex;align-items:center;flex-wrap:wrap;gap:.6rem;margin-bottom:1rem}
  .visitor-week-filter input{width:7ch}
  .visitor-chart{display:block;width:100%;height:auto;font:13px system-ui,sans-serif;font-size:calc(13px * var(--visitor-chart-text-scale,1))}
  .visitor-chart-area{fill:var(--canvas)}
  .visitor-chart-grid{stroke:#d9cec6;stroke-width:1;vector-effect:non-scaling-stroke}
  .visitor-chart-label{fill:#4c5853}
  .visitor-chart-visitors{color:var(--wine)}
  .visitor-chart-axis-views{fill:var(--visitor-chart-views-color)}
  .visitor-chart-axis-visitors{fill:var(--wine)}
  .visitor-chart-views .visitor-chart-point{fill:none}
  .visitor-chart-views{color:var(--visitor-chart-views-color)}
  .visitor-chart-line{fill:none;stroke:currentColor;stroke-width:2;stroke-linecap:round;stroke-linejoin:round;vector-effect:non-scaling-stroke}
  .visitor-chart-visitors .visitor-chart-line{stroke-width:3}
  .visitor-chart-views .visitor-chart-line{stroke-dasharray:6 4}
  .visitor-chart-point{fill:#fff;stroke:currentColor;stroke-width:2;vector-effect:non-scaling-stroke}
  .visitor-chart-legend{display:flex;flex-wrap:wrap;gap:.4rem 1.25rem}
  .visitor-chart-key{display:inline-block;width:1.4rem;margin-right:.35rem;vertical-align:middle;border-top:3px solid currentColor}
  .visitor-chart-key.visitor-chart-views{border-top-style:dashed}
  .visitor-chart-hit{fill:transparent;cursor:crosshair}
  .visitor-chart-tooltip{visibility:hidden;pointer-events:none}
  .visitor-chart-period:hover .visitor-chart-tooltip,.visitor-chart-period:focus .visitor-chart-tooltip{visibility:visible}
  .visitor-chart-tooltip rect{fill:#fff;stroke:#d9cec6}
  .visitor-chart-tooltip text{fill:#23322c}
  .visitor-chart-tooltip-date{font-weight:700}
</style>
<div class="dashboard-modern">
  <?php if (!$available): ?>
    <div class="alert error">Statistieken zijn nog niet beschikbaar. Controleer de database-installatie.</div>
  <?php else: ?>
    <?php foreach ($visitorCharts as $chart => [$title, $description, $rows]): ?>
      <section class="dashboard-panel" aria-labelledby="visitor-chart-<?=e($chart)?>">
        <h2 id="visitor-chart-<?=e($chart)?>"><?=e($title)?></h2>
        <p><?=e($description)?></p>
        <?php if ($chart === 'weekly'): ?>
          <form class="visitor-week-filter" method="get" action="<?=e(url('admin/statistieken-overzicht.php#visitor-chart-weekly'))?>">
            <label for="visitor-chart-weeks">Aantal weken</label>
            <input id="visitor-chart-weeks" name="weken" type="number" min="4" max="30" step="1" value="<?= $weeklyChartWeeks ?>" required>
            <button type="submit">Toon weken</button>
          </form>
        <?php endif; ?>
        <?php if ($rows): ?>
          <?php
            $visitorLabel = $chart === 'daily' ? 'Unieke bezoekers' : 'Bezoekersdagen';
            $series = ['visitors' => $visitorLabel, 'views' => 'Paginaweergaven per bezoeker'];
            $rows = array_reverse($rows, true);
            $ratios = array_map(static fn(array $row): ?float =>
                $row['visitors'] > 0 ? $row['views'] / $row['visitors'] : null, $rows);
            $tickSteps = [
                'views' => ceil(max(1, max($ratios)) / 2) / 2,
                'visitors' => (int)ceil(max(1, max(array_column($rows, 'visitors'))) / 4),
            ];
            $xLabels = [];
            $points = ['visitors' => [], 'views' => []];
            $hoverPeriods = [];
            $lastIndex = count($rows) - 1;
            $tickIntervals = min($lastIndex, $chart === 'daily' ? 6 : 3);
            $labelIndices = [0];
            for ($tick = 1; $tick <= $tickIntervals; ++$tick) {
                $labelIndices[] = (int)round($tick * $lastIndex / $tickIntervals);
            }
            $index = 0;
            $spacing = 556 / max(1, $lastIndex);
            foreach ($rows as $start => $values) {
                $x = $lastIndex === 0 ? 342 : 64 + $spacing * $index;
                if (in_array($index, $labelIndices, true)) {
                    $date = new DateTimeImmutable($start, $todayUtc->getTimezone());
                    $xLabels[(int)round($x)] = $date->format($chart === 'daily' ? 'd/m' : 'd/m/y');
                }
                $tooltipY = 214;
                foreach ($series as $metric => $label) {
                    $value = $metric === 'views' ? $ratios[$start] : $values['visitors'];
                    if ($value === null) {
                        $points[$metric][] = null;
                        continue;
                    }
                    $y = (int)round(214 - 192 * $value / (4 * $tickSteps[$metric]));
                    $tooltipY = min($tooltipY, $y);
                    $points[$metric][] = [round($x, 2), $y];
                }
                $hitLeft = max(64, $x - $spacing / 2);
                $hitRight = min(620, $x + $spacing / 2);
                $hoverPeriods[] = [
                    'date' => $values['label'],
                    'visitorText' => $visitorLabel . ': ' . $values['visitors'],
                    'ratioText' => 'Paginaweergaven per bezoeker: ' . ($ratios[$start] === null
                        ? '—' : number_format($ratios[$start], 2, ',', '')),
                    'left' => round($hitLeft, 2),
                    'width' => round($hitRight - $hitLeft, 2),
                    'tooltipX' => (int)($x < 342 ? $x + 12 : $x - 312),
                    'tooltipY' => $tooltipY >= 104 ? $tooltipY - 80 : $tooltipY + 10,
                ];
                ++$index;
            }
            $paths = [];
            foreach ($points as $metric => $seriesPoints) {
              $commands = [];
              $previous = null;
              foreach ($seriesPoints as $point) {
                  if ($point === null) {
                      $previous = null;
                      continue;
                  }
                  [$x, $y] = $point;
                  if ($previous === null) {
                      $commands[] = 'M' . $x . ',' . $y;
                  } else {
                      [$previousX, $previousY] = $previous;
                      $handle = ($x - $previousX) / 3;
                      // Horizontal handles keep the curve within the two measured values.
                      $commands[] = 'C' . round($previousX + $handle, 2) . ',' . $previousY
                          . ' ' . round($x - $handle, 2) . ',' . $y . ' ' . $x . ',' . $y;
                  }
                  $previous = $point;
              }
                $paths[$metric] = implode(' ', $commands);
            }
            $visitorArea = '';
            if ($lastIndex > 0) {
                $firstX = $points['visitors'][0][0];
                $lastX = $points['visitors'][$lastIndex][0];
                $visitorArea = $paths['visitors'] . ' L' . $lastX . ',214 L' . $firstX . ',214 Z';
            }
          ?>
          <p class="visitor-chart-legend">
            <?php foreach ($series as $metric => $label): ?>
              <span><span class="visitor-chart-key visitor-chart-<?=e($metric)?>" aria-hidden="true"></span><?=e($label)?> (<?= $metric === 'visitors' ? 'linkeras' : 'rechteras' ?>)</span>
            <?php endforeach; ?>
          </p>
          <svg class="visitor-chart" viewBox="0 0 684 256" role="group" aria-labelledby="visitor-chart-<?=e($chart)?> visitor-chart-description-<?=e($chart)?>">
            <desc id="visitor-chart-description-<?=e($chart)?>">Van oud naar nieuw. Links staat het aantal bezoekers of bezoekersdagen, rechts paginaweergaven per bezoeker. Wijs een periode aan om de waarden te zien.</desc>
            <?php if ($visitorArea !== ''): ?>
              <path class="visitor-chart-area" d="<?=e($visitorArea)?>" aria-hidden="true"/>
            <?php endif; ?>
            <?php for ($tick = 0; $tick <= 4; ++$tick): $y = 214 - 48 * $tick; ?>
              <line class="visitor-chart-grid" x1="64" x2="620" y1="<?= $y ?>" y2="<?= $y ?>"/>
              <text class="visitor-chart-label visitor-chart-axis-visitors" x="55" y="<?= $y ?>" dy=".35em" text-anchor="end"><?= $tick * $tickSteps['visitors'] ?></text>
              <text class="visitor-chart-label visitor-chart-axis-views" x="629" y="<?= $y ?>" dy=".35em"><?=e(rtrim(rtrim(number_format($tick * $tickSteps['views'], 1, ',', ''), '0'), ','))?></text>
            <?php endfor; ?>
            <?php foreach ($xLabels as $x => $label): ?>
              <text class="visitor-chart-label" x="<?= $x ?>" y="242" text-anchor="middle"><?=e($label)?></text>
            <?php endforeach; ?>
            <?php foreach ($points as $metric => $seriesPoints): ?>
              <g class="visitor-chart-<?=e($metric)?>">
                <?php if ($paths[$metric] !== ''): ?><path class="visitor-chart-line" d="<?=e($paths[$metric])?>"/><?php endif; ?>
                <?php foreach (array_filter($seriesPoints) as [$x, $y]): ?>
                  <circle class="visitor-chart-point" cx="<?= $x ?>" cy="<?= $y ?>" r="3"/>
                <?php endforeach; ?>
              </g>
            <?php endforeach; ?>
            <?php foreach ($hoverPeriods as $period): ?>
              <g class="visitor-chart-period" role="img" tabindex="0"
                aria-label="<?=e($period['date'] . ' · ' . $period['visitorText'] . ' · ' . $period['ratioText'])?>">
                <rect class="visitor-chart-hit" x="<?= $period['left'] ?>" y="22" width="<?= $period['width'] ?>" height="192"/>
                <g class="visitor-chart-tooltip" aria-hidden="true" transform="translate(<?= $period['tooltipX'] ?> <?= $period['tooltipY'] ?>)">
                  <rect width="300" height="72" rx="6"/>
                  <text class="visitor-chart-tooltip-date" x="12" y="21"><?=e($period['date'])?></text>
                  <text x="12" y="41"><?=e($period['visitorText'])?></text>
                  <text x="12" y="61"><?=e($period['ratioText'])?></text>
                </g>
              </g>
            <?php endforeach; ?>
          </svg>
        <?php else: ?>
          <p>Nog geen gegevens voor een afgeronde week.</p>
        <?php endif; ?>
      </section>
    <?php endforeach; ?>
    <section class="dashboard-panel" aria-labelledby="popular-lots-title">
      <h2 id="popular-lots-title">Populaire kavels<?= $popularDays === null ? '' : ' over de laatste ' . $popularDays . ' dagen' ?></h2>
      <div id="popular-lots-results">
        <?php if ($popularLastSuccess !== null): ?>
          <p>Laatste geslaagde berekening: <?=e(lot_audit_label($popularLastSuccess))?> (Brussel).</p>
        <?php else: ?><p>Er is nog geen geslaagde berekening.</p><?php endif; ?>
        <p>Deze kavels krijgen het label <strong>Populair</strong> op de website. Maximaal één op de drie gepubliceerde kavels krijgt het label. Vandaag telt mee (UTC).</p>
        <?php foreach ($popularGroups as $group => $popularLots): ?>
          <?php if ($popularSplitActive): ?><h3><?=e($group === 'veiling' ? 'Veiling' : 'Marktplaats')?></h3><?php endif; ?>
          <div class="dashboard-table-scroll"><table class="dashboard-table">
            <thead><tr><th>Positie</th><th>Kavelnr.</th><th>Foto</th><th>Kavel</th><th>Weergaven</th></tr></thead>
            <tbody>
            <?php foreach ($popularLots as $rank => $popularLot): ?>
              <tr>
                <td><?= (int)$rank + 1 ?></td>
                <td><?=e((string)$popularLot['lot_number'])?></td>
                <td class="dashboard-cover-cell"><?php $renderCover($lotCovers[$popularLot['lot_id']] ?? null); ?></td>
                <td><?=e((string)$popularLot['title'])?></td>
                <td><?=e((string)$popularLot['total_views'])?></td>
              </tr>
            <?php endforeach; ?>
            <?php if (!$popularLots): ?><tr><td colspan="5">Geen kavels met het label Populair in deze groep.</td></tr><?php endif; ?>
            </tbody>
          </table></div>
        <?php endforeach; ?>
      </div>
    </section>
    <section class="dashboard-panel"><h2>Top 10 meest bekeken kavels aller tijden</h2>
      <div class="dashboard-table-scroll"><table class="dashboard-table"><thead><tr><th>Positie</th><th>Nr.</th><th>Foto</th><th>Titel</th><th>Weergaven</th></tr></thead><tbody>
      <?php foreach ($top as $rank => $lot): ?>
        <tr>
          <td><?= $rank + 1 ?></td>
          <td><?=e((string)$lot['lot_number'])?></td>
          <td class="dashboard-cover-cell"><?php $renderCover($lotCovers[$lot['lot_id']] ?? null); ?></td>
          <td><?=e($lot['title'])?></td>
          <td><?=e((string)$lot['views'])?></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$top): ?><tr><td colspan="5">Nog geen kavelweergaven.</td></tr><?php endif; ?>
      </tbody></table></div>
    </section>
  <?php endif; ?>
</div>
<script>
  (() => {
    const charts = document.querySelectorAll('.visitor-chart');
    const capTextSize = (chart, width) => {
      // The SVG viewBox scales text along with the plot. Compensate only when it grows.
      const textScale = Math.min(1, chart.viewBox.baseVal.width / width);
      chart.style.setProperty('--visitor-chart-text-scale', textScale);
    };
    const resizeObserver = new ResizeObserver(entries => {
      for (const {target, contentRect} of entries) capTextSize(target, contentRect.width);
    });
    for (const chart of charts) {
      capTextSize(chart, chart.getBoundingClientRect().width);
      resizeObserver.observe(chart);
    }
  })();
</script>
<?php admin_bottom(); ?>
