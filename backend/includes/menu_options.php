<?php
/**
 * Shared helpers for Menu Item Sizes (Small/Medium/Large) & Add-ons / Toppings.
 */

function ensure_menu_options_schema(PDO $pdo): void {
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;

    try {
        $hasCols = (int) $pdo->query(
            "SELECT COUNT(*) FROM information_schema.columns
             WHERE table_name = 'menu_items'
               AND column_name IN ('size_options', 'addon_options')"
        )->fetchColumn();
        if ($hasCols < 2) {
            $pdo->exec("ALTER TABLE menu_items ADD COLUMN IF NOT EXISTS size_options JSONB NOT NULL DEFAULT '[]'::jsonb");
            $pdo->exec("ALTER TABLE menu_items ADD COLUMN IF NOT EXISTS addon_options JSONB NOT NULL DEFAULT '[]'::jsonb");
        }
        $hasOrderCol = (bool) $pdo->query(
            "SELECT 1 FROM information_schema.columns
             WHERE table_name = 'order_items' AND column_name = 'selected_options'"
        )->fetchColumn();
        if (!$hasOrderCol) {
            $pdo->exec("ALTER TABLE order_items ADD COLUMN IF NOT EXISTS selected_options JSONB");
        }
    } catch (Throwable $e) {
        error_log('[MENU OPTIONS SCHEMA] ' . $e->getMessage());
    }
}

/**
 * Decodes JSONB or array into normalized [['name' => string, 'price' => float], ...].
 *
 * @param mixed $raw
 * @return array<int, array{name: string, price: float}>
 */
function parse_menu_option_list($raw): array {
    if (is_string($raw)) {
        $decoded = json_decode($raw, true);
    } elseif (is_array($raw)) {
        $decoded = $raw;
    } else {
        $decoded = [];
    }
    if (!is_array($decoded)) {
        return [];
    }
    $out = [];
    foreach ($decoded as $entry) {
        if (!is_array($entry)) {
            continue;
        }
        $name = trim((string) ($entry['name'] ?? ''));
        $price = isset($entry['price']) && is_numeric($entry['price']) ? round((float) $entry['price'], 2) : -1;
        if ($name !== '' && $price >= 0) {
            $out[] = ['name' => $name, 'price' => $price];
        }
    }
    return $out;
}

/**
 * Builds normalized size_options from admin form POST fields.
 *
 * @return array<int, array{name: string, price: float}>
 */
function build_size_options_from_post(array $post): array {
    if (empty($post['enable_sizes'])) {
        return [];
    }
    $sizes = [];
    $presets = [
        'Small'  => 'size_small_price',
        'Medium' => 'size_medium_price',
        'Large'  => 'size_large_price',
    ];
    foreach ($presets as $label => $field) {
        $raw = trim((string) ($post[$field] ?? ''));
        if ($raw !== '' && is_numeric($raw) && (float) $raw >= 0) {
            $sizes[] = ['name' => $label, 'price' => round((float) $raw, 2)];
        }
    }
    return $sizes;
}

/**
 * Builds normalized addon_options from admin form POST arrays (addon_name[], addon_price[]).
 *
 * @return array<int, array{name: string, price: float}>
 */
function build_addon_options_from_post(array $post): array {
    $names  = $post['addon_name'] ?? [];
    $prices = $post['addon_price'] ?? [];
    if (!is_array($names) || !is_array($prices)) {
        return [];
    }
    $addons = [];
    $seen = [];
    $count = count($names);
    for ($i = 0; $i < $count; $i++) {
        $name = trim((string) ($names[$i] ?? ''));
        $priceRaw = trim((string) ($prices[$i] ?? '0'));
        if ($name === '') {
            continue;
        }
        $key = strtolower($name);
        if (isset($seen[$key])) {
            continue;
        }
        $price = ($priceRaw !== '' && is_numeric($priceRaw) && (float) $priceRaw >= 0)
            ? round((float) $priceRaw, 2)
            : 0.0;
        $seen[$key] = true;
        $addons[] = ['name' => $name, 'price' => $price];
    }
    return $addons;
}

/**
 * Authoritative server-side price & display-name resolver for a menu item + chosen options.
 *
 * @param array<string, mixed> $menuItem Row from menu_items (must include id, name, price, size_options, addon_options)
 * @param string|null $requestedSize Chosen size name (e.g. "Large")
 * @param array<int, string> $requestedAddons Chosen add-on names
 * @return array{
 *   cart_key: string,
 *   unit_price: float,
 *   display_name: string,
 *   selected_size: ?array{name: string, price: float},
 *   selected_addons: array<int, array{name: string, price: float}>,
 *   options_label: string
 * }
 */
function resolve_item_customization(array $menuItem, ?string $requestedSize = null, array $requestedAddons = []): array {
    $sizes  = parse_menu_option_list($menuItem['size_options'] ?? []);
    $addons = parse_menu_option_list($menuItem['addon_options'] ?? []);

    $chosenSize = null;
    $unitPrice  = round((float) $menuItem['price'], 2);

    if (!empty($sizes)) {
        $reqLower = strtolower(trim((string) ($requestedSize ?? '')));
        foreach ($sizes as $s) {
            if ($reqLower !== '' && strtolower($s['name']) === $reqLower) {
                $chosenSize = $s;
                break;
            }
        }
        if ($chosenSize === null) {
            // Default to first configured size (e.g. Small / Medium) if none specified
            $chosenSize = $sizes[0];
        }
        $unitPrice = $chosenSize['price'];
    }

    $addonIndex = [];
    foreach ($addons as $a) {
        $addonIndex[strtolower($a['name'])] = $a;
    }

    $chosenAddons = [];
    $seenAddons = [];
    foreach ($requestedAddons as $ra) {
        $name = is_array($ra) ? trim((string) ($ra['name'] ?? '')) : trim((string) $ra);
        $key  = strtolower($name);
        if ($key !== '' && isset($addonIndex[$key]) && !isset($seenAddons[$key])) {
            $seenAddons[$key] = true;
            $chosenAddons[] = $addonIndex[$key];
            $unitPrice = round($unitPrice + $addonIndex[$key]['price'], 2);
        }
    }

    usort($chosenAddons, static fn($a, $b) => strcasecmp($a['name'], $b['name']));

    $baseName = (string) $menuItem['name'];
    $displayName = $baseName;
    $labelParts = [];
    if ($chosenSize !== null) {
        $displayName .= ' (' . $chosenSize['name'] . ')';
        $labelParts[] = 'Size: ' . $chosenSize['name'];
    }
    if (!empty($chosenAddons)) {
        $addonNames = array_map(static fn($a) => $a['name'], $chosenAddons);
        $displayName .= ' + ' . implode(', ', $addonNames);
        $labelParts[] = 'Add-ons: ' . implode(', ', $addonNames);
    }

    $keyParts = [
        (string) $menuItem['id'],
        $chosenSize ? strtolower($chosenSize['name']) : '',
        implode('|', array_map(static fn($a) => strtolower($a['name']), $chosenAddons)),
    ];
    $cartKey = ($chosenSize === null && empty($chosenAddons))
        ? (string) $menuItem['id']
        : ((string) $menuItem['id'] . '__' . substr(sha1(implode('::', $keyParts)), 0, 10));

    return [
        'cart_key'        => $cartKey,
        'unit_price'      => $unitPrice,
        'display_name'    => $displayName,
        'selected_size'   => $chosenSize,
        'selected_addons' => $chosenAddons,
        'options_label'   => implode(' · ', $labelParts),
    ];
}

/**
 * Lowest display price for a menu item card (lowest size price if sizes exist, else base price).
 */
function menu_item_starting_price(array $menuItem): float {
    $sizes = parse_menu_option_list($menuItem['size_options'] ?? []);
    if (!empty($sizes)) {
        $prices = array_column($sizes, 'price');
        return (float) min($prices);
    }
    return (float) $menuItem['price'];
}
