<?php
/**
 * BusNstay Ordering Web — Storefront Foods & Drinks Menu (store.php?id=...).
 */
require_once __DIR__ . '/includes/bootstrap.php';

$pdo = order_db();
ensure_menu_options_schema($pdo);
$restaurantId = trim($_GET['id'] ?? '');
$restaurant = null;
$items = [];

if ($restaurantId !== '' && preg_match('/^[0-9a-f-]{36}$/i', $restaurantId)) {
    $rStmt = $pdo->prepare(
        "SELECT r.id, r.name, r.description, r.logo_url, r.avg_prep_minutes,
                r.is_open, r.stop_id, s.name AS stop_name
         FROM restaurants r
         JOIN stops s ON s.id = r.stop_id
         WHERE r.id = ? AND r.approval_status = 'approved'
         LIMIT 1"
    );
    $rStmt->execute([$restaurantId]);
    $restaurant = $rStmt->fetch();

    if ($restaurant) {
        $mStmt = $pdo->prepare(
            "SELECT id, name, description, price, category, is_featured, image_url, size_options, addon_options
             FROM menu_items
             WHERE restaurant_id = ?
               AND approval_status = 'approved'
               AND is_available = true
             ORDER BY is_featured DESC,
                      CASE category WHEN 'food' THEN 1 WHEN 'drink' THEN 2 ELSE 3 END,
                      name ASC"
        );
        $mStmt->execute([$restaurant['id']]);
        $items = $mStmt->fetchAll();
    }
}

$menuItemsMap = [];
foreach ($items as $it) {
    $menuItemsMap[$it['id']] = [
        'id'          => $it['id'],
        'name'        => $it['name'],
        'description' => $it['description'] ?? '',
        'price'       => (float) $it['price'],
        'sizes'       => parse_menu_option_list($it['size_options'] ?? []),
        'addons'      => parse_menu_option_list($it['addon_options'] ?? []),
    ];
}

$counts = ['all' => count($items), 'food' => 0, 'drink' => 0, 'extra' => 0];
foreach ($items as $it) {
    $cat = $it['category'] ?? 'food';
    if (isset($counts[$cat])) {
        $counts[$cat]++;
    }
}

$cart = cart_summary();
$user = customer_user();
$activeOrdersCount = active_orders_count($pdo, $user);
$activeTab = 'restaurants';
$media = $restaurant ? storefront_media($restaurant['logo_url'] ?? null, $restaurant['name']) : null;
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
  <title>BusNstay | <?= $restaurant ? h($restaurant['name']) : 'Storefront' ?></title>
  <link rel="icon" type="image/jpeg" href="assets/img/busnstay-logo.jpg">
  <link rel="stylesheet" href="assets/css/style.css?v=16">
</head>
<body>
  <header class="topbar">
    <div class="container topbar-inner">
      <a href="index.php" class="icon-btn" aria-label="Back to Storefronts">
        <svg class="ico" viewBox="0 0 24 24"><path d="M19 12H5M11 18l-6-6 6-6"/></svg>
        <span>Stores</span>
      </a>
      <div class="nav-actions">
        <a href="checkout.php" class="cart-pill" id="topCartBtn" title="Cart">
          <svg class="ico" viewBox="0 0 24 24"><circle cx="9" cy="20" r="1.5"/><circle cx="18" cy="20" r="1.5"/><path d="M2 3h3l2.4 11.2a2 2 0 0 0 2 1.6h8.8a2 2 0 0 0 2-1.6L22 7H6"/></svg>
          <span class="cart-badge" id="topCartCount"><?= (int) $cart['count'] ?></span>
        </a>
      </div>
    </div>
  </header>

  <?php if (!$restaurant): ?>
    <main class="container" style="margin-top:24px;">
      <div class="card" style="text-align:center;padding:38px 20px;">
        <h2 style="color:var(--blue-dark);margin-bottom:8px;">Storefront not found</h2>
        <p class="subtle" style="margin:0 0 18px;">This restaurant may be closed or no longer available.</p>
        <a href="index.php" class="btn">Back to Home</a>
      </div>
    </main>
  <?php else: ?>
    <section class="store-hero">
      <div class="container">
        <div class="store-hero-row">
          <div class="store-hero-logo mode-<?= h($media['mode']) ?>" style="background:<?= h($media['bg']) ?>;">
            <?php if ($media['url']): ?>
              <img src="<?= h($media['url']) ?>" alt="<?= h($restaurant['name']) ?>">
            <?php else: ?>
              <span style="font-family:'Plus Jakarta Sans',sans-serif;font-weight:800;font-size:22px;color:#fff;"><?= h(restaurant_initials($restaurant['name'])) ?></span>
            <?php endif; ?>
          </div>
          <div class="store-hero-info">
            <h1><?= h($restaurant['name']) ?></h1>
            <?php if (!empty($restaurant['description'])): ?>
              <p style="margin:4px 0 0;font-size:13px;color:rgba(219,234,254,0.88);"><?= h($restaurant['description']) ?></p>
            <?php endif; ?>
            <div class="store-hero-meta">
              <span class="store-meta-pill">
                <span class="dot-open" style="<?= empty($restaurant['is_open']) ? 'background:var(--red);box-shadow:none;' : '' ?>"></span>
                <?= !empty($restaurant['is_open']) ? 'Open now' : 'Closed' ?>
              </span>
              <span class="store-meta-pill">
                <svg class="ico ico-sm" viewBox="0 0 24 24"><path d="M12 21s-6-5.3-6-10a6 6 0 1 1 12 0c0 4.7-6 10-6 10z"/><circle cx="12" cy="11" r="2"/></svg>
                <?= h($restaurant['stop_name']) ?>
              </span>
              <span class="store-meta-pill">
                <svg class="ico ico-sm" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>
                <?= (int) $restaurant['avg_prep_minutes'] ?>m prep
              </span>
            </div>
          </div>
        </div>
      </div>
    </section>

    <main class="container">
      <?php if (empty($restaurant['is_open'])): ?>
        <div class="error-box" style="margin-top:16px;">This storefront is currently closed for new orders.</div>
      <?php endif; ?>

      <div class="segmented-bar" role="tablist" aria-label="Menu categories">
        <button type="button" class="seg-btn active" data-cat="all" onclick="filterMenu('all', this)">
          All <span class="seg-count"><?= $counts['all'] ?></span>
        </button>
        <button type="button" class="seg-btn" data-cat="food" onclick="filterMenu('food', this)">
          Foods <span class="seg-count"><?= $counts['food'] ?></span>
        </button>
        <button type="button" class="seg-btn" data-cat="drink" onclick="filterMenu('drink', this)">
          Drinks <span class="seg-count"><?= $counts['drink'] ?></span>
        </button>
        <?php if ($counts['extra'] > 0): ?>
          <button type="button" class="seg-btn" data-cat="extra" onclick="filterMenu('extra', this)">
            Extras <span class="seg-count"><?= $counts['extra'] ?></span>
          </button>
        <?php endif; ?>
      </div>

      <?php if ($items): ?>
        <div class="search-wrap" style="margin-bottom:14px;">
          <svg class="ico" viewBox="0 0 24 24"><circle cx="11" cy="11" r="7"/><path d="M21 21l-4.3-4.3"/></svg>
          <input type="search" id="storeSearch" placeholder="Search <?= h($restaurant['name']) ?> menu..." oninput="applyFilters()" style="border:1px solid var(--line);box-shadow:var(--shadow-sm);">
        </div>

        <div class="menu-grid" id="storeMenuGrid">
          <?php foreach ($items as $item):
            $img = menu_image_url($item['image_url']);
            $itSizes  = $menuItemsMap[$item['id']]['sizes'] ?? [];
            $itAddons = $menuItemsMap[$item['id']]['addons'] ?? [];
            $hasOpts  = !empty($itSizes) || !empty($itAddons);
            $startPrice = menu_item_starting_price($item);
          ?>
            <article class="menu-card" data-category="<?= h($item['category']) ?>" data-name="<?= h(strtolower($item['name'] . ' ' . ($item['description'] ?? ''))) ?>">
              <div class="menu-thumb">
                <?php if ($img): ?>
                  <img src="<?= h($img) ?>" alt="<?= h($item['name']) ?>" loading="lazy">
                <?php else: ?>
                  <div class="menu-placeholder">
                    <div class="menu-placeholder-icon">
                      <svg class="ico" viewBox="0 0 24 24"><path d="M3 2v7c0 1.7 1.3 3 3 3h1v10M7 2v7M17 2v20M17 2c2.2 0 4 1.8 4 4v5h-4"/></svg>
                    </div>
                    <span class="menu-placeholder-label"><?= $item['category'] === 'drink' ? 'Cold Drink' : ($item['category'] === 'extra' ? 'Extra' : 'Fresh Meal') ?></span>
                  </div>
                <?php endif; ?>
                <?php if (!empty($item['is_featured'])): ?>
                  <span class="cat-chip special">Special</span>
                <?php else: ?>
                  <span class="cat-chip"><?= h($item['category']) ?></span>
                <?php endif; ?>
              </div>
              <div class="menu-body">
                <h3><?= h($item['name']) ?></h3>
                <?php if (!empty($item['description'])): ?>
                  <div class="subtle" style="margin-bottom:6px;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden;"><?= h($item['description']) ?></div>
                <?php endif; ?>
                <?php if ($hasOpts): ?>
                  <div style="font-size:11px;font-weight:700;color:var(--blue);margin-bottom:8px;">
                    <?= $itSizes && $itAddons ? 'Sizes &amp; Toppings' : ($itSizes ? 'Choose Size' : '+ Toppings / Add-ons') ?>
                  </div>
                <?php endif; ?>
                <div class="menu-footer">
                  <span class="price"><?= $itSizes ? '<span style="font-size:11px;font-weight:600;color:var(--muted);">From </span>' : '' ?>K<?= number_format($startPrice, 2) ?></span>
                  <?php if (!empty($restaurant['is_open'])): ?>
                    <button type="button" class="btn-add" aria-label="Add <?= h($item['name']) ?>" onclick="handleAddClick('<?= h($item['id']) ?>', '<?= h($item['name']) ?>')">
                      <svg class="ico" viewBox="0 0 24 24"><path d="M12 5v14M5 12h14"/></svg>
                    </button>
                  <?php endif; ?>
                </div>
              </div>
            </article>
          <?php endforeach; ?>
        </div>

        <div class="card" id="emptyFilterCard" style="display:none;text-align:center;padding:30px 16px;margin-top:12px;">
          <h3 style="color:var(--blue-dark);margin-bottom:6px;">No matching items</h3>
          <p class="subtle" style="margin:0;">Try another category or search term.</p>
        </div>
      <?php else: ?>
        <div class="card" style="text-align:center;padding:36px 18px;">
          <h3 style="color:var(--blue-dark);margin-bottom:6px;">Menu coming soon</h3>
          <p class="subtle" style="margin:0 0 16px;">This storefront has no available items right now.</p>
          <a href="index.php" class="btn btn-outline">Browse Other Stores</a>
        </div>
      <?php endif; ?>
    </main>
  <?php endif; ?>

  <div class="sticky-cart <?= $cart['count'] > 0 ? 'visible' : '' ?>" id="stickyCart">
    <div class="sticky-cart-inner">
      <div>
        <div style="font-weight:700;font-size:14px;">
          <span id="barCount"><?= (int) $cart['count'] ?></span> &middot;
          <span id="barRestaurant" style="text-transform:capitalize;"><?= h($cart['restaurant_name'] ?: '') ?></span>
        </div>
        <div style="font-size:13px;color:rgba(255,255,255,0.92);">
          Total <strong style="color:#FFFFFF;">K<span id="barTotal"><?= number_format((float) $cart['grand_total'], 2) ?></span></strong>
        </div>
      </div>
      <div style="display:flex;gap:8px;align-items:center;">
        <button type="button" class="icon-btn" onclick="clearCart()" aria-label="Clear cart" title="Clear">
          <svg class="ico" viewBox="0 0 24 24"><path d="M3 6h18M8 6V4h8v2M6 6l1 14h10l1-14"/></svg>
        </button>
        <a href="checkout.php" class="btn">
          <span>Checkout</span>
          <svg class="ico" viewBox="0 0 24 24"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
        </a>
      </div>
    </div>
  </div>

  <?php require __DIR__ . '/includes/bottom_nav.php'; ?>

  <div class="toast" id="toast"></div>
  <?php require __DIR__ . '/includes/customize_modal.php'; ?>

  <script>
    let activeCategory = 'all';

    function filterMenu(cat, btn) {
      activeCategory = cat;
      document.querySelectorAll('.seg-btn').forEach(b => b.classList.remove('active'));
      if (btn) btn.classList.add('active');
      applyFilters();
    }

    function applyFilters() {
      const q = (document.getElementById('storeSearch')?.value || '').trim().toLowerCase();
      const cards = document.querySelectorAll('#storeMenuGrid .menu-card');
      let visible = 0;
      cards.forEach(card => {
        const cat = card.getAttribute('data-category') || '';
        const name = card.getAttribute('data-name') || '';
        const matchCat = (activeCategory === 'all' || cat === activeCategory);
        const matchQ = (q === '' || name.includes(q));
        const show = matchCat && matchQ;
        card.style.display = show ? '' : 'none';
        if (show) visible++;
      });
      const emptyCard = document.getElementById('emptyFilterCard');
      if (emptyCard) emptyCard.style.display = visible === 0 ? 'block' : 'none';
    }

    function showToast(msg) {
      const el = document.getElementById('toast');
      el.textContent = msg;
      el.style.display = 'block';
      clearTimeout(window._toastTimer);
      window._toastTimer = setTimeout(() => { el.style.display = 'none'; }, 2000);
    }

    function renderCartBar(cart) {
      document.getElementById('topCartCount').textContent = cart.count;
      const bar = document.getElementById('stickyCart');
      if (cart.count > 0) {
        bar.classList.add('visible');
        document.getElementById('barCount').textContent = cart.count;
        document.getElementById('barRestaurant').textContent = cart.restaurant_name || '';
        document.getElementById('barTotal').textContent = Number(cart.grand_total).toFixed(2);
      } else {
        bar.classList.remove('visible');
      }
    }

    window.MENU_ITEMS_MAP = <?= json_encode($menuItemsMap) ?>;

    async function addToCart(menuItemId, itemName, forceSwitch = false, opts = {}) {
      const payload = {
        action: 'add',
        menu_item_id: menuItemId,
        qty: opts.qty || 1,
        force_switch: forceSwitch,
      };
      if (opts.selected_size) payload.selected_size = opts.selected_size;
      if (opts.selected_addons && opts.selected_addons.length) payload.selected_addons = opts.selected_addons;

      const res = await fetch('api/cart.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload)
      });
      const data = await res.json();
      if (data.conflict) {
        if (confirm(data.error)) {
          return addToCart(menuItemId, itemName, true, opts);
        }
        return;
      }
      if (data.success) {
        renderCartBar(data.cart);
        showToast('+ ' + itemName);
      } else {
        if (data.cart) renderCartBar(data.cart);
        showToast(data.error || 'Unavailable');
      }
    }

    async function clearCart() {
      const res = await fetch('api/cart.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'clear' })
      });
      const data = await res.json();
      if (data.success) {
        renderCartBar(data.cart);
        showToast('Cart cleared');
      }
    }
  </script>
</body>
</html>
