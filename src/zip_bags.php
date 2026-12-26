<?php

declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/storage.php';
require_once __DIR__ . '/parts.php';
require_once __DIR__ . '/bricklink_prices.php';
require_once __DIR__ . '/sorter_api.php';
require_once __DIR__ . '/stats.php';

/**
 * "Einlagern" for the sorting machine's ZIP bags (see src/sorter_api.php: an
 * emptied bin with a receipt becomes a location <sorter>/ZIP-Storage/ZIPnnnn).
 * A bag is a transit stop, not a home: this lists its parts one per row —
 * with the regular locations where that part is already stored, or the whole
 * location list when it isn't — and moves the rows the user picked a target
 * for into the regular stock, through moveStorageItem() like any other move.
 */

/** Ids of every location the putaway must neither list nor move into. */
function zipBagExcludedLocationIds(PDO $pdo): array
{
    $excluded = [];
    // Everything inside a sorter (its bins and bags) is not "regular" stock.
    $roots = $pdo->query('SELECT DISTINCT root_location_id FROM sorter_api_keys WHERE root_location_id IS NOT NULL')->fetchAll(PDO::FETCH_COLUMN);
    foreach ($roots as $rootId) {
        foreach (getLocationSubtreeIds((int) $rootId) as $id) {
            $excluded[$id] = true;
        }
    }
    // Typed locations are internal ones: boxed sets, pick lists, manuals.
    foreach ($pdo->query('SELECT id FROM storage_locations WHERE location_type IS NOT NULL')->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $excluded[(int) $id] = true;
    }
    return $excluded;
}

/** Whether the location is one of a sorter's ZIP bags (ZIP-Storage child of a sorter root). */
function isSorterZipBag(PDO $pdo, int $locationId): bool
{
    $location = getStorageLocation($locationId);
    if ($location === null || $location['parent_id'] === null) {
        return false;
    }
    $zipStorage = getStorageLocation((int) $location['parent_id']);
    if ($zipStorage === null || $zipStorage['name'] !== SORTER_API_ZIP_STORAGE || $zipStorage['parent_id'] === null) {
        return false;
    }
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM sorter_api_keys WHERE root_location_id = ?');
    $stmt->execute([(int) $zipStorage['parent_id']]);
    return (int) $stmt->fetchColumn() > 0;
}

/**
 * Flat, naturally sorted list of the locations parts may be put away into:
 * [['id' => int, 'path' => 'Büro -> Regal -> Fach 3'], ...].
 */
function zipBagTargetLocations(array $excluded): array
{
    $list = [];
    $walk = function (array $nodes, string $prefix) use (&$walk, &$list, $excluded): void {
        foreach ($nodes as $node) {
            if (isset($excluded[(int) $node['id']])) {
                continue;
            }
            $path = $prefix === '' ? $node['name'] : $prefix . ' -> ' . $node['name'];
            $list[] = ['id' => (int) $node['id'], 'path' => $path];
            $walk($node['children'], $path);
        }
    };
    $walk(getStorageLocationTree(), '');
    return $list;
}

/**
 * Everything the putaway dialog shows: the bag's parts (one row each, with
 * thumbnail, price and the places the part is already stored) and the list of
 * all possible target locations.
 */
function getZipBagPutawayData(PDO $pdo, int $bagId, string $locale): array
{
    $stmt = $pdo->prepare(
        "SELECT si.part_id, p.part_num, p.name AS part_name,
                c.id AS color_id, c.color_id AS rebrickable_color_id, c.name AS color_name, c.rgb AS color_rgb,
                si.condition_type, si.quantity, pci.local_image_path AS ldraw_thumbnail
         FROM storage_items si
         INNER JOIN parts p ON p.id = si.part_id
         INNER JOIN colors c ON c.id = si.color_id
         LEFT JOIN part_color_images pci ON pci.part_id = si.part_id AND pci.color_id = c.color_id AND pci.angle = 'home'
         WHERE si.location_id = ? AND si.quantity > 0
         ORDER BY p.part_num, c.name"
    );
    $stmt->execute([$bagId]);
    $rows = $stmt->fetchAll();

    $partIds = array_values(array_unique(array_map(fn (array $r): int => (int) $r['part_id'], $rows)));
    $excluded = zipBagExcludedLocationIds($pdo);
    $translations = $locale !== 'en' ? getPartTranslations($pdo, $partIds, $locale) : [];
    $genericThumbnails = getPartThumbnails($pdo, $partIds);
    $prices = getPartBricklinkPrices($pdo, array_map(
        fn (array $r): array => ['part_id' => (int) $r['part_id'], 'color_id' => (int) $r['color_id']],
        $rows
    ));

    // Where each part already lives in the regular stock (any color — parts
    // are normally kept together by part number), with the quantity of the
    // very same color kept apart so it can be listed first.
    $existing = [];
    if (!empty($partIds)) {
        $placeholders = implode(',', array_fill(0, count($partIds), '?'));
        $existingStmt = $pdo->prepare(
            "SELECT part_id, color_id, location_id, SUM(quantity) AS quantity
             FROM storage_items
             WHERE part_id IN ($placeholders) AND location_id <> ? AND quantity > 0
             GROUP BY part_id, color_id, location_id"
        );
        $existingStmt->execute([...$partIds, $bagId]);
        foreach ($existingStmt->fetchAll() as $e) {
            if (isset($excluded[(int) $e['location_id']])) {
                continue;
            }
            $existing[(int) $e['part_id']][] = [
                'location_id' => (int) $e['location_id'],
                'color_id' => (int) $e['color_id'],
                'quantity' => (int) $e['quantity'],
            ];
        }
    }
    $pathCache = [];

    $items = [];
    foreach ($rows as $r) {
        $partId = (int) $r['part_id'];
        $colorId = (int) $r['color_id'];

        // location_id => ['quantity' => all colors, 'same' => this color]
        $perLocation = [];
        foreach ($existing[$partId] ?? [] as $e) {
            $perLocation[$e['location_id']]['quantity'] = ($perLocation[$e['location_id']]['quantity'] ?? 0) + $e['quantity'];
            $perLocation[$e['location_id']]['same'] = ($perLocation[$e['location_id']]['same'] ?? 0) + ($e['color_id'] === $colorId ? $e['quantity'] : 0);
        }
        uasort($perLocation, fn (array $a, array $b): int => [$b['same'], $b['quantity']] <=> [$a['same'], $a['quantity']]);
        $locations = [];
        foreach (array_slice($perLocation, 0, 8, true) as $locationId => $info) {
            $pathCache[$locationId] ??= getStorageLocationPath($locationId);
            $locations[] = [
                'id' => $locationId,
                'path' => $pathCache[$locationId],
                'label' => getShortLocationLabel($pdo, $locationId)['label'],
                'quantity' => $info['quantity'],
                'sameColor' => $info['same'] > 0,
            ];
        }

        $priceEntry = $prices[$partId . ':' . $colorId] ?? null;
        $unitPrice = $priceEntry !== null ? ($r['condition_type'] === 'new' ? $priceEntry['new'] : $priceEntry['used']) : null;
        $quantity = (int) $r['quantity'];

        $items[] = [
            'part_id' => $partId,
            'color_id' => $colorId,
            'condition_type' => $r['condition_type'],
            'part_num' => $r['part_num'],
            'part_name' => $translations[$partId] ?? $r['part_name'],
            'color_name' => $r['color_name'],
            'color_rgb' => $r['color_rgb'],
            'thumbnail' => $r['ldraw_thumbnail'] ?? $genericThumbnails[$partId] ?? null,
            'quantity' => $quantity,
            'unit_price' => $unitPrice !== null ? formatNumber($unitPrice, 2) . ' ' . bricklinkCurrencySymbol($priceEntry['currency']) : null,
            'total_value' => $unitPrice !== null ? $unitPrice * $quantity : null,
            'currency' => $unitPrice !== null ? bricklinkCurrencySymbol($priceEntry['currency']) : null,
            'locations' => $locations,
        ];
    }

    $bag = getStorageLocation($bagId);
    return [
        'bagName' => $bag['name'] ?? '',
        'items' => $items,
        'locations' => zipBagTargetLocations($excluded),
    ];
}

/**
 * Moves the picked rows out of the bag. Each assignment names the row
 * (part_id, color_id, condition_type), its target location and optionally the
 * counted quantity (default: what the bag says; the bag's stock is corrected
 * to it and the whole row leaves the bag); a row that no
 * longer exists in the bag, or a target that isn't a regular location, is
 * skipped rather than failing the whole batch.
 *
 * @param array<int, array{part_id:int, color_id:int, condition_type:string, location_id:int}> $assignments
 * @return array{moved:int, skipped:int, bagRemoved:bool}
 */
function putawayZipBagItems(PDO $pdo, int $bagId, array $assignments, ?int $userId): array
{
    if (!isSorterZipBag($pdo, $bagId)) {
        throw new RuntimeException('Not a ZIP bag.');
    }
    $excluded = zipBagExcludedLocationIds($pdo);
    $bag = getStorageLocation($bagId);
    $note = 'Einlagern aus ' . ($bag['name'] ?? '');
    $moved = 0;
    $skipped = 0;
    $rowStmt = $pdo->prepare(
        'SELECT quantity, damaged_quantity, spare_quantity, spare_damaged_quantity
         FROM storage_items WHERE location_id = ? AND part_id = ? AND color_id = ? AND condition_type = ?'
    );
    foreach ($assignments as $a) {
        $target = (int) ($a['location_id'] ?? 0);
        if ($target <= 0 || isset($excluded[$target]) || getStorageLocation($target) === null) {
            $skipped++;
            continue;
        }
        $condition = ($a['condition_type'] ?? '') === 'new' ? 'new' : 'used';
        $partId = (int) ($a['part_id'] ?? 0);
        $colorId = (int) ($a['color_id'] ?? 0);
        $rowStmt->execute([$bagId, $partId, $colorId, $condition]);
        $row = $rowStmt->fetch();
        if ($row === false) {
            $skipped++;
            continue;
        }
        // The quantity is what the user actually counted: the whole row leaves
        // the bag either way. A different count first corrects the bag's own
        // stock (logged as a correction), so a shortfall or surplus doesn't
        // stay behind; the corrected row then moves as one.
        $quantity = max(0, (int) ($a['quantity'] ?? $row['quantity']));
        if ($quantity !== (int) $row['quantity']) {
            setStorageItemQuantity($bagId, $partId, $colorId, $condition, $quantity, $userId, null, null, $note . ': Zählkorrektur');
        }
        if ($quantity === 0 && (int) $row['damaged_quantity'] === 0 && (int) $row['spare_quantity'] === 0 && (int) $row['spare_damaged_quantity'] === 0) {
            // Nothing there after all: the row just goes away.
            $pdo->prepare('DELETE FROM storage_items WHERE location_id = ? AND part_id = ? AND color_id = ? AND condition_type = ?')
                ->execute([$bagId, $partId, $colorId, $condition]);
        } else {
            moveStorageItem($bagId, $target, $partId, $colorId, $condition, $userId, $note);
        }
        $moved++;
    }
    if ($moved > 0) {
        refreshAppStatsCache($pdo);
    }
    $bagRemoved = removeEmptyZipBags($pdo, $bagId) > 0;
    return ['moved' => $moved, 'skipped' => $skipped, 'bagRemoved' => $bagRemoved];
}

/**
 * Deletes ZIP bags that hold nothing any more (no stock rows of any kind, no
 * minifigs, no sub-locations), so an emptied bag disappears from the
 * explorer, whatever emptied it (put away, deleted as unusable, ...). Called
 * whenever the explorer loads (every bag) or shows a bag (just that one).
 * With $onlyBagId just that bag is checked, otherwise every ZIP bag of every
 * sorter. Returns how many locations were deleted.
 */
function removeEmptyZipBags(PDO $pdo, ?int $onlyBagId = null): int
{
    $stmt = $pdo->query(
        'SELECT bag.id FROM storage_locations bag
         JOIN storage_locations zip ON zip.id = bag.parent_id AND zip.name = ' . $pdo->quote(SORTER_API_ZIP_STORAGE) . '
         JOIN sorter_api_keys k ON k.root_location_id = zip.parent_id
         WHERE bag.location_type IS NULL'
        // The sweep spares bags younger than two minutes: the sorter creates
        // a bag a moment before it moves the bin's parts in.
        . ($onlyBagId === null ? ' AND bag.created_at < NOW() - INTERVAL 2 MINUTE' : '')
    );
    $removed = 0;
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $id = (int) $id;
        if ($onlyBagId !== null && $id !== $onlyBagId) {
            continue;
        }
        // Rows left at 0 (a part counted away to nothing) are no content.
        $pdo->prepare(
            'DELETE FROM storage_items WHERE location_id = ? AND quantity = 0
             AND damaged_quantity = 0 AND spare_quantity = 0 AND spare_damaged_quantity = 0'
        )->execute([$id]);
        if (locationHasStock($id) || locationHasChildren($id)) {
            continue;
        }
        $minifigs = $pdo->prepare('SELECT COUNT(*) FROM minifig_storage_items WHERE location_id = ?');
        $minifigs->execute([$id]);
        if ((int) $minifigs->fetchColumn() > 0) {
            continue;
        }
        try {
            deleteStorageLocation($id);
            $removed++;
        } catch (Throwable $e) {
            // Still referenced somewhere (RESTRICT): the bag just stays.
        }
    }
    return $removed;
}
