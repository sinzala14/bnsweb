<?php
/**
 * BusNstay Ordering Web — Home (Storefronts Discovery).
 * Inspired by iOS Liquid Glass + Android Material 3 Expressive.
 */
require_once __DIR__ . '/includes/bootstrap.php';

$pdo = order_db();
$stopFilter = trim($_GET['stop_id'] ?? '');
$search = trim($_GET['q'] ?? '');

$stops = $pdo->query(
    'SELECT s.id, s.name, s.sequence_no, rd.distance_km
     FROM stops s
     LEFT JOIN route_distances rd ON rd.stop_id = s.id
     ORDER BY s.sequence_no ASC, s.name ASC'
)->fetchAll();

$restSql = "SELECT r.id, r.name, r.description, r.logo_url, r.avg_prep_minutes,
                   r.stop_id, s.name AS stop_name,
                   COUNT(m.id) FILTER (WHERE m.approval_status = 'approved' AND m.is_available = true) AS total_items,
                   COUNT(m.id) FILTER (WHERE m.approval_status = 'approved' AND m.is_available = true AND m.category = 'food') AS food_count,
                   COUNT(m.id) FILTER (WHERE m.approval_status = 'approved' AND m.is_available = true AND m.category = 'drink') AS drink_count
            FROM restaurants r
            JOIN stops s ON s.id = r.stop_id
            LEFT JOIN menu_items m ON m.restaurant_id = r.id
            WHERE r.approval_status = 'approved' AND r.is_open = true";
$restParams = [];
if ($stopFilter !== '') {
    $restSql .= ' AND r.stop_id = ?';
    $restParams[] = $stopFilter;
}
if ($search !== '') {
    $restSql .= ' AND (r.name ILIKE ? OR s.name ILIKE ? OR COALESCE(r.description, \'\') ILIKE ?)';
    $like = '%' . $search . '%';
    $restParams[] = $like;
    $restParams[] = $like;
    $restParams[] = $like;
}
$restSql .= ' GROUP BY r.id, s.name, s.sequence_no ORDER BY s.sequence_no ASC, r.name ASC';
$restStmt = $pdo->prepare($restSql);
$restStmt->execute($restParams);
$restaurants = $restStmt->fetchAll();

// When searching, also surface matching meals/drinks for instant ordering
$searchItems = [];
$searchItemsMap = [];
if ($search !== '') {
    ensure_menu_options_schema($pdo);
    $mSql = "SELECT m.id, m.restaurant_id, m.name, m.description, m.price, m.category, m.image_url,
                    m.size_options, m.addon_options,
                    r.name AS restaurant_name, s.name AS stop_name
             FROM menu_items m
             JOIN restaurants r ON r.id = m.restaurant_id
             JOIN stops s ON s.id = r.stop_id
             WHERE m.approval_status = 'approved'
               AND m.is_available = true
               AND r.approval_status = 'approved'
               AND r.is_open = true
               AND (m.name ILIKE ? OR r.name ILIKE ?)";
    $mParams = ['%' . $search . '%', '%' . $search . '%'];
    if ($stopFilter !== '') {
        $mSql .= ' AND r.stop_id = ?';
        $mParams[] = $stopFilter;
    }
    $mSql .= ' ORDER BY m.is_featured DESC, m.name ASC LIMIT 24';
    $mStmt = $pdo->prepare($mSql);
    $mStmt->execute($mParams);
    $searchItems = $mStmt->fetchAll();
    foreach ($searchItems as $si) {
        $searchItemsMap[$si['id']] = [
            'id'          => $si['id'],
            'name'        => $si['name'],
            'description' => $si['description'] ?? '',
            'price'       => (float) $si['price'],
            'sizes'       => parse_menu_option_list($si['size_options'] ?? []),
            'addons'      => parse_menu_option_list($si['addon_options'] ?? []),
        ];
    }
}

$cart = cart_summary();
$user = customer_user();
$activeOrdersCount = active_orders_count($pdo, $user);
$firstName = $user ? explode(' ', trim($user['full_name']))[0] : '';
$activeTab = 'home';
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
  <title>BusNstay | Orders</title>
  <link rel="icon" type="image/jpeg" href="assets/img/busnstay-logo.jpg">
  <link rel="stylesheet" href="assets/css/style.css?v=16">
</head>
<body>
  <header class="topbar">
    <div class="container topbar-inner">
      <a href="index.php" class="brand-stack">
        <span class="brand-wordmark">Bus<span class="brand-n">N</span>stay</span>
        <span class="brand-sub">Orders</span>
      </a>
      <div class="nav-actions">
        <a href="orders.php" class="icon-btn" title="Track Orders">
          <svg class="ico ico-sm" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>
          <span>Track</span>
        </a>
        <?php if ($user): ?>
          <a href="orders.php" class="icon-btn round" title="<?= h($user['full_name']) ?>">
            <svg class="ico ico-sm" viewBox="0 0 24 24"><circle cx="12" cy="8" r="4"/><path d="M4 20a8 8 0 0 1 16 0"/></svg>
          </a>
        <?php else: ?>
          <a href="auth.php?mode=login&amp;next=index.php" class="icon-btn round" title="Sign In">
            <svg class="ico ico-sm" viewBox="0 0 24 24"><circle cx="12" cy="8" r="4"/><path d="M4 20a8 8 0 0 1 16 0"/></svg>
          </a>
        <?php endif; ?>
        <a href="checkout.php" class="cart-pill" id="topCartBtn" title="Cart">
          <svg class="ico ico-sm" viewBox="0 0 24 24"><circle cx="9" cy="20" r="1.5"/><circle cx="18" cy="20" r="1.5"/><path d="M2 3h3l2.4 11.2a2 2 0 0 0 2 1.6h8.8a2 2 0 0 0 2-1.6L22 7H6"/></svg>
          <span class="cart-badge" id="topCartCount"><?= (int) $cart['count'] ?></span>
        </a>
      </div>
    </div>
  </header>

  <section class="compact-header">
    <div class="container">
      <div class="route-strip">
        <div class="route-strip-left">
          <span class="route-strip-ico">
            <svg class="ico ico-sm" viewBox="0 0 24 24"><rect x="3" y="4" width="18" height="14" rx="3"/><path d="M3 10h18M7 18v2M17 18v2"/></svg>
          </span>
          <div class="route-strip-text">
            <span class="route-strip-kicker">Route</span>
            <span class="route-strip-main">Livingstone &harr; Lusaka</span>
          </div>
        </div>
        <svg class="ico ico-sm" style="color:rgba(255,255,255,0.65);" viewBox="0 0 24 24"><path d="M9 6l6 6-6 6"/></svg>
      </div>

      <form class="compact-search" method="get" action="index.php">
        <?php if ($stopFilter !== ''): ?><input type="hidden" name="stop_id" value="<?= h($stopFilter) ?>"><?php endif; ?>
        <div class="search-wrap">
          <svg class="ico" viewBox="0 0 24 24"><circle cx="11" cy="11" r="7"/><path d="M21 21l-4.3-4.3"/></svg>
          <input type="search" id="searchInput" name="q" value="<?= h($search) ?>" placeholder="Search stores, meals, drinks...">
        </div>
      </form>
    </div>
  </section>

  <main class="container">
    <div class="chips-section">
      <div class="chip-scroll">
        <a href="index.php<?= $search !== '' ? '?q=' . urlencode($search) : '' ?>" class="chip <?= $stopFilter === '' ? 'active' : '' ?>">
          <svg class="ico ico-sm" viewBox="0 0 24 24"><path d="M12 21s-6-5.3-6-10a6 6 0 1 1 12 0c0 4.7-6 10-6 10z"/><circle cx="12" cy="11" r="2"/></svg>
          All Stops
        </a>
        <?php foreach ($stops as $s): ?>
          <?php
            $qs = http_build_query(array_filter([
                'stop_id' => $s['id'],
                'q'       => $search,
            ]));
          ?>
          <a href="index.php?<?= h($qs) ?>" class="chip <?= $stopFilter === $s['id'] ? 'active' : '' ?>"><?= h($s['name']) ?></a>
        <?php endforeach; ?>
      </div>
    </div>

    <div class="section-head">
      <h2>
        <svg class="ico" style="color:var(--orange);" viewBox="0 0 24 24"><path d="M3 9l1.5-5h15L21 9"/><path d="M3 9a3 3 0 0 0 6 0 3 3 0 0 0 6 0 3 3 0 0 0 6 0"/><path d="M5 12v8a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1v-8"/></svg>
        Storefronts
      </h2>
      <span class="subtle"><?= count($restaurants) ?> open</span>
    </div>

    <?php if ($restaurants): ?>
      <div class="storefront-grid">
        <?php foreach ($restaurants as $r): ?>
          <?php
            $media = storefront_media($r['logo_url'] ?? null, $r['name']);
            $foodCount = (int) ($r['food_count'] ?? 0);
            $drinkCount = (int) ($r['drink_count'] ?? 0);
            $totalItems = (int) ($r['total_items'] ?? 0);
          ?>
          <a href="store.php?id=<?= h($r['id']) ?>" class="storefront-card">
            <div class="storefront-media mode-<?= h($media['mode']) ?>" style="background:<?= h($media['bg']) ?>;">
              <?php if ($media['url']): ?>
                <img src="<?= h($media['url']) ?>" alt="<?= h($r['name']) ?>" loading="lazy">
              <?php else: ?>
                <div class="storefront-fallback">
                  <div class="storefront-initials"><?= h(restaurant_initials($r['name'])) ?></div>
                  <span style="font-size:11px;font-weight:700;letter-spacing:0.08em;text-transform:uppercase;color:#BFDBFE;"><?= h($r['stop_name']) ?></span>
                </div>
              <?php endif; ?>
              <div class="sf-badge-row">
                <span class="sf-glass-pill open">
                  <span style="width:6px;height:6px;border-radius:50%;background:#FFFFFF;display:inline-block;"></span>
                  Open
                </span>
                <span class="sf-glass-pill">
                  <svg class="ico ico-sm" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>
                  <?= (int) $r['avg_prep_minutes'] ?>m
                </span>
              </div>
            </div>

            <div class="storefront-body">
              <div class="storefront-top">
                <h3 class="storefront-name"><?= h($r['name']) ?></h3>
                <span class="storefront-stop-chip">
                  <svg class="ico ico-sm" viewBox="0 0 24 24"><path d="M12 21s-6-5.3-6-10a6 6 0 1 1 12 0c0 4.7-6 10-6 10z"/><circle cx="12" cy="11" r="2"/></svg>
                  <?= h($r['stop_name']) ?>
                </span>
              </div>

              <?php if (!empty($r['description'])): ?>
                <p class="storefront-desc"><?= h($r['description']) ?></p>
              <?php endif; ?>

              <div class="storefront-footer">
                <div class="storefront-counts">
                  <?php if ($totalItems > 0): ?>
                    <span><?= $foodCount ?> food<?= $foodCount === 1 ? '' : 's' ?></span>
                    <span>&middot;</span>
                    <span><?= $drinkCount ?> drink<?= $drinkCount === 1 ? '' : 's' ?></span>
                  <?php else: ?>
                    <span>Menu updating</span>
                  <?php endif; ?>
                </div>
                <span class="storefront-cta">
                  Menu
                  <svg class="ico ico-sm" viewBox="0 0 24 24"><path d="M9 6l6 6-6 6"/></svg>
                </span>
              </div>
            </div>
          </a>
        <?php endforeach; ?>
      </div>
    <?php else: ?>
      <div class="card" style="text-align:center;padding:36px 18px;">
        <h3 style="color:var(--blue-dark);margin-bottom:6px;">No storefronts found</h3>
        <p class="subtle" style="margin:0 0 16px;">Try switching to All Stops or clearing your search.</p>
        <a href="index.php" class="btn">Show All Storefronts</a>
      </div>
    <?php endif; ?>

    <?php if ($search !== '' && $searchItems): ?>
      <div class="section-head" style="margin-top:26px;">
        <h2>
          <svg class="ico" style="color:var(--blue);" viewBox="0 0 24 24"><circle cx="11" cy="11" r="7"/><path d="M21 21l-4.3-4.3"/></svg>
          Matching Meals &amp; Drinks
        </h2>
        <span class="subtle"><?= count($searchItems) ?> found</span>
      </div>
      <div class="menu-grid">
        <?php foreach ($searchItems as $item): ?>
          <?php $img = menu_image_url($item['image_url']); ?>
          <article class="menu-card">
            <a href="store.php?id=<?= h($item['restaurant_id']) ?>" class="menu-thumb">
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
              <span class="cat-chip"><?= h($item['category']) ?></span>
            </a>
            <div class="menu-body">
              <h3><?= h($item['name']) ?></h3>
              <div class="subtle" style="margin-bottom:8px;text-transform:capitalize;"><?= h($item['restaurant_name']) ?> &middot; <?= h($item['stop_name']) ?></div>
              <div class="menu-footer">
                <?php $siSizes = $searchItemsMap[$item['id']]['sizes'] ?? []; ?>
                <span class="price"><?= $siSizes ? '<span style="font-size:11px;font-weight:600;color:var(--muted);">From </span>' : '' ?>K<?= number_format(menu_item_starting_price($item), 2) ?></span>
                <button type="button" class="btn-add" aria-label="Add <?= h($item['name']) ?>" onclick="handleAddClick('<?= h($item['id']) ?>', '<?= h($item['name']) ?>')">
                  <svg class="ico" viewBox="0 0 24 24"><path d="M12 5v14M5 12h14"/></svg>
                </button>
              </div>
            </div>
          </article>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </main>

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
    function toggleSearch() {
      const drop = document.getElementById('searchDrop');
      const btn = document.getElementById('searchToggleBtn');
      const isOpen = drop.classList.toggle('open');
      btn.classList.toggle('active', isOpen);
      btn.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
      if (isOpen) {
        setTimeout(() => document.getElementById('searchInput')?.focus(), 120);
      }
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

    window.MENU_ITEMS_MAP = <?= json_encode($searchItemsMap) ?>;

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
