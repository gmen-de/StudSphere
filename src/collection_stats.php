<?php

declare(strict_types=1);

require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/bricklink_prices.php';

/**
 * Collection analysis page (?page=collection_stats): what the loose stock
 * looks like in numbers, and what that means for a BrickLink shop.
 *
 * "Loose" is the same notion as the stats bar's "einzelne Bausteine": stock
 * that is not built into an owned set (location_type 'owned_set'). A "lot" is
 * one part+color, summed over all locations — which is also what a BrickLink
 * lot is, and what a lot would be if every part shape had its own location.
 * Prices are the cached BrickLink prices (part_bricklink_prices), used for
 * everything because loose stock is tracked as used.
 */

/** Upper bounds (exclusive) of the price bands, per piece. */
const COLLECTION_STATS_PRICE_BANDS = [0.05, 0.20, 1.0, 5.0];

/** Lots from this used price on count as worth listing individually. */
const COLLECTION_STATS_SHOP_MIN_PRICE = 0.20;

/**
 * @return array<string, mixed>
 */
function getCollectionAnalysis(PDO $pdo): array
{
    $lots = "(SELECT si.part_id, si.color_id, SUM(si.quantity) AS q
              FROM storage_items si
              JOIN storage_locations sl ON sl.id = si.location_id
              WHERE (sl.location_type IS NULL OR sl.location_type <> 'owned_set') AND si.quantity > 0
              GROUP BY si.part_id, si.color_id) l";

    $totals = $pdo->query(
        "SELECT COUNT(*) AS lots, COALESCE(SUM(l.q), 0) AS pieces, COUNT(DISTINCT l.part_id) AS parts,
                COUNT(DISTINCT l.color_id) AS colors,
                COALESCE(SUM(l.q * p.bricklink_price_used), 0) AS value,
                COALESCE(SUM(p.bricklink_price_used IS NULL), 0) AS unpriced_lots,
                MAX(p.bricklink_price_currency) AS currency
         FROM $lots LEFT JOIN part_bricklink_prices p ON p.part_id = l.part_id AND p.color_id = l.color_id"
    )->fetch();

    $bands = [];
    $bandSql = 'CASE WHEN p.bricklink_price_used IS NULL THEN 0';
    $bounds = COLLECTION_STATS_PRICE_BANDS;
    foreach ($bounds as $i => $bound) {
        $bandSql .= ' WHEN p.bricklink_price_used < ' . $bound . ' THEN ' . ($i + 1);
    }
    $bandSql .= ' ELSE ' . (count($bounds) + 1) . ' END';
    $bandRows = $pdo->query(
        "SELECT $bandSql AS band, COUNT(*) AS lots, SUM(l.q) AS pieces, SUM(l.q * COALESCE(p.bricklink_price_used, 0)) AS value
         FROM $lots LEFT JOIN part_bricklink_prices p ON p.part_id = l.part_id AND p.color_id = l.color_id
         GROUP BY band"
    )->fetchAll();
    foreach ($bandRows as $row) {
        $bands[(int) $row['band']] = ['lots' => (int) $row['lots'], 'pieces' => (int) $row['pieces'], 'value' => (float) $row['value']];
    }

    $shopRow = $pdo->query(
        "SELECT COUNT(*) AS lots, COALESCE(SUM(l.q), 0) AS pieces, COALESCE(SUM(l.q * p.bricklink_price_used), 0) AS value
         FROM $lots JOIN part_bricklink_prices p ON p.part_id = l.part_id AND p.color_id = l.color_id
         WHERE p.bricklink_price_used >= " . COLLECTION_STATS_SHOP_MIN_PRICE
    )->fetch();

    $sizes = [];
    $sizeRows = $pdo->query(
        "SELECT CASE WHEN q = 1 THEN 0 WHEN q < 5 THEN 1 WHEN q < 20 THEN 2 WHEN q < 100 THEN 3 ELSE 4 END AS band,
                COUNT(*) AS lots, SUM(q) AS pieces
         FROM (SELECT q FROM $lots) s GROUP BY band"
    )->fetchAll();
    foreach ($sizeRows as $row) {
        $sizes[(int) $row['band']] = ['lots' => (int) $row['lots'], 'pieces' => (int) $row['pieces']];
    }

    $colors = $pdo->query(
        "SELECT c.name, SUM(l.q) AS pieces FROM $lots JOIN colors c ON c.id = l.color_id
         GROUP BY l.color_id, c.name ORDER BY pieces DESC LIMIT 8"
    )->fetchAll();

    $owned = $pdo->query(
        "SELECT COUNT(*) AS sets, COALESCE(SUM(si.pieces), 0) AS pieces
         FROM owned_sets o
         LEFT JOIN (SELECT location_id, SUM(quantity) AS pieces FROM storage_items GROUP BY location_id) si ON si.location_id = o.location_id"
    )->fetch();
    $minifigsLoose = (int) $pdo->query('SELECT COUNT(*) FROM minifig_storage_items')->fetchColumn();
    $minifigsInSets = (int) $pdo->query('SELECT COALESCE(SUM(quantity), 0) FROM owned_set_minifigs')->fetchColumn();
    $locations = (int) $pdo->query('SELECT COUNT(*) FROM storage_locations')->fetchColumn();

    return [
        'lots' => (int) $totals['lots'],
        'pieces' => (int) $totals['pieces'],
        'parts' => (int) $totals['parts'],
        'colors' => (int) $totals['colors'],
        'value' => (float) $totals['value'],
        'unpricedLots' => (int) $totals['unpriced_lots'],
        'currency' => $totals['currency'] ?? 'EUR',
        'bands' => $bands,
        'shop' => ['lots' => (int) $shopRow['lots'], 'pieces' => (int) $shopRow['pieces'], 'value' => (float) $shopRow['value']],
        'sizes' => $sizes,
        'colorsTop' => $colors,
        'sets' => (int) $owned['sets'],
        'setPieces' => (int) $owned['pieces'],
        'minifigsLoose' => $minifigsLoose,
        'minifigsInSets' => $minifigsInSets,
        'locations' => $locations,
    ];
}

/** Rough size class of a BrickLink store, by piece count (forum rule of thumb, not an official scale). */
function collectionShopSizeLabelKey(int $pieces): string
{
    if ($pieces < 2000) {
        return 'collection_stats_shop_size_small';
    }
    if ($pieces < 50000) {
        return 'collection_stats_shop_size_small_medium';
    }
    if ($pieces < 500000) {
        return 'collection_stats_shop_size_medium';
    }
    return 'collection_stats_shop_size_large';
}

function renderCollectionStatsPage(PDO $pdo): string
{
    $a = getCollectionAnalysis($pdo);
    $symbol = bricklinkCurrencySymbol($a['currency']);
    $money = fn (float $v): string => formatNumber($v, 2) . ' ' . $symbol;
    $share = fn (float $part, float $whole): string => $whole > 0 ? formatNumber($part / $whole * 100, 1) . ' %' : '–';
    $e = fn (string $s): string => htmlspecialchars($s);

    $html = '<h1>' . $e(t('collection_stats_title')) . '</h1>';
    $html .= '<p class="hint">' . $e(t('collection_stats_intro')) . '</p>';
    if ($a['pieces'] === 0) {
        return $html . '<section class="card"><p>' . $e(t('collection_stats_empty')) . '</p></section>';
    }

    $table = function (array $head, array $rows, string $foot = ''): string {
        $out = '<div class="set-detail-table-wrap"><table class="set-detail-table collection-stats-table"><thead><tr>';
        foreach ($head as $h) {
            $out .= '<th>' . htmlspecialchars($h) . '</th>';
        }
        $out .= '</tr></thead><tbody>';
        foreach ($rows as $row) {
            $out .= '<tr>';
            foreach ($row as $cell) {
                $out .= '<td>' . $cell . '</td>';
            }
            $out .= '</tr>';
        }
        return $out . '</tbody>' . $foot . '</table></div>';
    };
    $kv = fn (array $pairs): string => $table([t('collection_stats_col_figure'), t('collection_stats_col_value')], array_map(
        fn (array $p): array => [htmlspecialchars($p[0]), $p[1]],
        $pairs
    ));

    // Overview
    $html .= '<section class="card"><h2>' . $e(t('collection_stats_overview')) . '</h2>';
    $html .= $kv([
        [t('collection_stats_loose_pieces'), formatNumber($a['pieces'])],
        [t('collection_stats_lots'), formatNumber($a['lots'])],
        [t('collection_stats_parts'), formatNumber($a['parts'])],
        [t('collection_stats_colors'), formatNumber($a['colors'])],
        [t('collection_stats_locations'), formatNumber($a['locations'])],
        [t('collection_stats_sets'), formatNumber($a['sets']) . ' (' . formatNumber($a['setPieces']) . ' ' . t('collection_stats_pieces_unit') . ')'],
        [t('collection_stats_minifigs'), formatNumber($a['minifigsInSets'] + $a['minifigsLoose']) . ' (' . formatNumber($a['minifigsInSets']) . ' ' . t('collection_stats_in_sets') . ', ' . formatNumber($a['minifigsLoose']) . ' ' . t('collection_stats_loose') . ')'],
        [t('collection_stats_value'), $money($a['value'])],
        [t('collection_stats_unpriced'), formatNumber($a['unpricedLots'])],
    ]);
    $html .= '<p class="hint">' . $e(t('collection_stats_parts_hint', ['parts' => formatNumber($a['parts']), 'lots' => formatNumber($a['lots'])])) . '</p></section>';

    // Price bands
    $bounds = COLLECTION_STATS_PRICE_BANDS;
    $labels = [0 => t('collection_stats_band_none')];
    $prev = null;
    foreach ($bounds as $i => $bound) {
        $labels[$i + 1] = $prev === null
            ? t('collection_stats_band_below', ['max' => formatNumber($bound, 2) . ' ' . $symbol])
            : formatNumber($prev, 2) . ' – ' . formatNumber($bound, 2) . ' ' . $symbol;
        $prev = $bound;
    }
    $labels[count($bounds) + 1] = t('collection_stats_band_from', ['min' => formatNumber((float) $prev, 2) . ' ' . $symbol]);
    ksort($labels);
    $bandRows = [];
    foreach ($labels as $key => $label) {
        $b = $a['bands'][$key] ?? ['lots' => 0, 'pieces' => 0, 'value' => 0.0];
        $bandRows[] = [$e($label), formatNumber($b['lots']), formatNumber($b['pieces']), $money($b['value']), $share($b['value'], $a['value'])];
    }
    $html .= '<section class="card"><h2>' . $e(t('collection_stats_bands_title')) . '</h2>';
    $html .= $table([t('collection_stats_col_price'), t('collection_stats_lots'), t('collection_stats_col_pieces'), t('collection_stats_col_value_sum'), t('collection_stats_col_share')], $bandRows);
    $html .= '</section>';

    // Lot sizes
    $sizeLabels = [0 => '1', 1 => '2 – 4', 2 => '5 – 19', 3 => '20 – 99', 4 => '100+'];
    $sizeRows = [];
    foreach ($sizeLabels as $key => $label) {
        $s = $a['sizes'][$key] ?? ['lots' => 0, 'pieces' => 0];
        $sizeRows[] = [$e($label), formatNumber($s['lots']), formatNumber($s['pieces']), $share((float) $s['lots'], (float) $a['lots'])];
    }
    $html .= '<section class="card"><h2>' . $e(t('collection_stats_sizes_title')) . '</h2>';
    $html .= $table([t('collection_stats_col_per_lot'), t('collection_stats_lots'), t('collection_stats_col_pieces'), t('collection_stats_col_share_lots')], $sizeRows);
    $html .= '</section>';

    // Colors
    $colorRows = [];
    foreach ($a['colorsTop'] as $c) {
        $colorRows[] = [$e((string) $c['name']), formatNumber((int) $c['pieces']), $share((float) $c['pieces'], (float) $a['pieces'])];
    }
    $html .= '<section class="card"><h2>' . $e(t('collection_stats_colors_title')) . '</h2>';
    $html .= $table([t('collection_stats_col_color'), t('collection_stats_col_pieces'), t('collection_stats_col_share')], $colorRows);
    $html .= '</section>';

    // Shop assessment
    $shop = $a['shop'];
    $html .= '<section class="card"><h2>' . $e(t('collection_stats_shop_title')) . '</h2>';
    $html .= $kv([
        [t('collection_stats_shop_class'), t(collectionShopSizeLabelKey($a['pieces']))],
        [t('collection_stats_shop_lots', ['min' => formatNumber(COLLECTION_STATS_SHOP_MIN_PRICE, 2) . ' ' . $symbol]), formatNumber($shop['lots']) . ' (' . $share((float) $shop['lots'], (float) $a['lots']) . ')'],
        [t('collection_stats_shop_value'), $money($shop['value']) . ' (' . $share($shop['value'], $a['value']) . ')'],
        [t('collection_stats_shop_rest'), formatNumber($a['lots'] - $shop['lots']) . ' / ' . formatNumber($a['pieces'] - $shop['pieces']) . ' ' . t('collection_stats_pieces_unit')],
    ]);
    $html .= '<p class="hint">' . $e(t('collection_stats_shop_hint')) . '</p></section>';

    return $html;
}
