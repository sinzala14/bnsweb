<?php
/**
 * busNstay Ordering Web ÃƒÆ’Ã†â€™Ãƒâ€šÃ‚Â¢ÃƒÆ’Ã‚Â¢ÃƒÂ¢Ã¢â€šÂ¬Ã…Â¡Ãƒâ€šÃ‚Â¬ÃƒÆ’Ã‚Â¢ÃƒÂ¢Ã¢â‚¬Å¡Ã‚Â¬Ãƒâ€šÃ‚Â Mobile-First Storefront.
 */
require_once __DIR__ . '/includes/bootstrap.php';

$pdo = order_db();
$stopFilter = $_GET['stop_id'] ?? '';
$categoryFilter = $_GET['category'] ?? '';
$search = trim($_GET['q'] ?? '');

$stops = $pdo->query(
    'SELECT s.id, s.name, s.sequence_no, rd.distance_km
     FROM stops s
     LEFT JOIN route_distances rd ON rd.stop_id = s.id
     ORDER BY s.sequence_no ASC, s.name ASC'
)->fetchAll();

$restSql = "SELECT r.id, r.name, r.avg_prep_minutes, r.stop_id, s.name AS stop_name
            FROM restaurants r
            JOIN stops s ON s.id = r.stop_id
            WHERE r.approval_status = 'approved' AND r.is_open = true";
$restParams = [];
if ($stopFilter !== '') {
    $restSql .= ' AND r.stop_id = ?';
    $restParams[] = $stopFilter;
}
$restSql .= ' ORDER BY s.sequence_no ASC, r.name ASC';
$restStmt = $pdo->prepare($restSql);
$restStmt->execute($restParams);
$restaurants = $restStmt->fetchAll();

$menuSql = "SELECT m.id, m.restaurant_id, m.name, m.price, m.category,
                   m.is_featured, m.image_url, r.name AS restaurant_name, s.name AS stop_name
            FROM menu_items m
            JOIN restaurants r ON r.id = m.restaurant_id
            JOIN stops s ON s.id = r.stop_id
            WHERE m.approval_status = 'approved'
              AND m.is_available = true
              AND r.approval_status = 'approved'
              AND r.is_open = true";
$menuParams = [];
if ($stopFilter !== '') {
    $menuSql .= ' AND r.stop_id = ?';
    $menuParams[] = $stopFilter;
}
if (in_array($categoryFilter, ['food', 'drink'], true)) {
    $menuSql .= ' AND m.category = ?';
    $menuParams[] = $categoryFilter;
}
if ($search !== '') {
    $menuSql .= ' AND (m.name ILIKE ? OR r.name ILIKE ?)';
    $like = '%' . $search . '%';
    $menuParams[] = $like;
    $menuParams[] = $like;
}
$menuSql .= ' ORDER BY m.is_featured DESC, m.name ASC';
$menuStmt = $pdo->prepare($menuSql);
$menuStmt->execute($menuParams);
$allItems = $menuStmt->fetchAll();

$itemsByRestaurant = [];
$featuredItems = [];
foreach ($allItems as $item) {
    $itemsByRestaurant[$item['restaurant_id']][] = $item;
    if (!empty($item['is_featured'])) {
        $featuredItems[] = $item;
    }
}

$cart = cart_summary();
$user = customer_user();
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
  <title>busNstay ÃƒÆ’Ã†â€™Ãƒâ€šÃ‚Â¢ÃƒÆ’Ã‚Â¢ÃƒÂ¢Ã¢â€šÂ¬Ã…Â¡Ãƒâ€šÃ‚Â¬ÃƒÆ’Ã‚Â¢ÃƒÂ¢Ã¢â‚¬Å¡Ã‚Â¬Ãƒâ€šÃ‚Â Orders</title>
  <link rel="icon" type="image/jpeg" href="assets/img/busnstay-logo.jpg">
  <link rel="stylesheet" href="assets/css/style.css?v=8">
</head>
<body>
  <header class="topbar">
    <div class="container topbar-inner">
      <a href="index.php" class="brand-stack">
        <span class="brand-wordmark">bus<span class="brand-n">N</span>stay</span>
        <span class="brand-sub">Orders</span>
      </a>
      <div class="nav-actions">
        <a href="track.php" class="icon-btn" title="Track Order">
          <svg class="ico" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>
          <span>Track</span>
        </a>
        <?php if ($user): ?>
          <a href="track.php" class="icon-btn" title="<?= h($user['full_name']) ?>">
            <svg class="ico" viewBox="0 0 24 24"><circle cx="12" cy="8" r="4"/><path d="M4 20a8 8 0 0 1 16 0"/></svg>
          </a>
        <?php else: ?>
          <a href="auth.php?mode=login&amp;next=index.php" class="icon-btn" title="Sign In">
            <svg class="ico" viewBox="0 0 24 24"><circle cx="12" cy="8" r="4"/><path d="M4 20a8 8 0 0 1 16 0"/></svg>
          </a>
        <?php endif; ?>
        <a href="checkout.php" class="cart-pill" id="topCartBtn" title="Cart">
          <svg class="ico" viewBox="0 0 24 24"><circle cx="9" cy="20" r="1.5"/><circle cx="18" cy="20" r="1.5"/><path d="M2 3h3l2.4 11.2a2 2 0 0 0 2 1.6h8.8a2 2 0 0 0 2-1.6L22 7H6"/></svg>
          <span class="cart-badge" id="topCartCount"><?= (int) $cart['count'] ?></span>
        </a>
      </div>
    </div>
  </header>

  <section class="hero">
    <div class="container">
      <div class="hero-top">
        <span class="route-badge">
          <svg class="ico ico-sm" viewBox="0 0 24 24"><rect x="3" y="4" width="18" height="14" rx="3"/><path d="M3 10h18M7 18v2M17 18v2"/></svg>
          Livingstone &harr; Lusaka
        </span>
        <div class="hero-right">
          <span class="fee-badge">
            <svg class="ico ico-sm" viewBox="0 0 24 24"><path d="M5 17h14M5 17a2 2 0 0 1-2-2V7a2 2 0 0 1 2-2h9l5 5v5a2 2 0 0 1-2 2"/><circle cx="7.5" cy="17.5" r="1.5"/><circle cx="16.5" cy="17.5" r="1.5"/></svg>
            K<?= number_format(FeeCalculator::DELIVERY_FEE, 0) ?> delivery
          </span>
          <button type="button" class="search-toggle-btn <?= $search !== '' ? 'active' : '' ?>" id="searchToggleBtn" onclick="toggleSearch()" aria-label="Toggle search" aria-expanded="<?= $search !== '' ? 'true' : 'false' ?>">
            <svg class="ico ico-sm" viewBox="0 0 24 24"><circle cx="11" cy="11" r="7"/><path d="M21 21l-4.3-4.3"/></svg>
          </button>
        </div>
      </div>
      <div class="search-drop <?= $search !== '' ? 'open' : '' ?>" id="searchDrop">
        <form class="search-bar" method="get" action="index.php">
          <?php if ($stopFilter): ?><input type="hidden" name="stop_id" value="<?= h($stopFilter) ?>"><?php endif; ?>
          <?php if ($categoryFilter): ?><input type="hidden" name="category" value="<?= h($categoryFilter) ?>"><?php endif; ?>
          <div class="search-wrap">
            <svg class="ico" viewBox="0 0 24 24"><circle cx="11" cy="11" r="7"/><path d="M21 21l-4.3-4.3"/></svg>
            <input type="search" id="searchInput" name="q" value="<?= h($search) ?>" placeholder="Search meals or restaurants...">
          </div>
          <button type="submit" class="btn" aria-label="Search">
            <svg class="ico" viewBox="0 0 24 24"><circle cx="11" cy="11" r="7"/><path d="M21 21l-4.3-4.3"/></svg>
          </button>
        </form>
      </div>
    </div>
  </section>

  <main class="container">
    <div class="chips-section">
      <div class="chip-scroll">
        <a href="index.php<?= $categoryFilter ? '?category=' . h($categoryFilter) : '' ?>" class="chip <?= $stopFilter === '' ? 'active' : '' ?>">
          <svg class="ico ico-sm" viewBox="0 0 24 24"><path d="M12 21s-6-5.3-6-10a6 6 0 1 1 12 0c0 4.7-6 10-6 10z"/><circle cx="12" cy="11" r="2"/></svg>
          All Stops
        </a>
        <?php foreach ($stops as $s): ?>
          <?php
            $qs = http_build_query(array_filter([
                'stop_id' => $s['id'],
                'category' => $categoryFilter,
                'q' => $search,
            ]));
          ?>
          <a href="index.php?<?= h($qs) ?>" class="chip <?= $stopFilter === $s['id'] ? 'active' : '' ?>"><?= h($s['name']) ?></a>
        <?php endforeach; ?>
      </div>

      <div class="chip-scroll" style="margin-top:4px;">
        <?php
          $cats = [
            ''      => 'All',
            'food'  => 'Food',
            'drink' => 'Drinks',
          ];
          foreach ($cats as $catVal => $catLabel):
            $qs = http_build_query(array_filter([
                'stop_id' => $stopFilter,
                'category' => $catVal,
                'q' => $search,
            ]));
        ?>
          <a href="index.php<?= $qs ? '?' . h($qs) : '' ?>" class="chip <?= $categoryFilter === $catVal ? 'active-orange' : '' ?>"><?= h($catLabel) ?></a>
        <?php endforeach; ?>
      </div>
    </div>

    <?php if ($featuredItems && $search === ''): ?>
      <div class="section-head">
        <h2>
          <svg class="ico" style="color:var(--orange);" viewBox="0 0 24 24"><polygon points="12 2 15.1 8.3 22 9.3 17 14.1 18.2 21 12 17.8 5.8 21 7 14.1 2 9.3 8.9 8.3 12 2"/></svg>
          Specials
        </h2>
      </div>
      <div class="menu-grid" style="margin-bottom:18px;">
        <?php foreach ($featuredItems as $item): ?>
          <?php $img = menu_image_url($item['image_url']); ?>
          <article class="menu-card">
            <div class="menu-thumb">
              <?php if ($img): ?>
                <img src="<?= h($img) ?>" alt="<?= h($item['name']) ?>" loading="lazy">
              <?php else: ?>
                <div class="menu-placeholder">
                  <div class="menu-placeholder-icon">
                    <svg class="ico" viewBox="0 0 24 24"><path d="M3 2v7c0 1.7 1.3 3 3 3h1v10M7 2v7M17 2v20M17 2c2.2 0 4 1.8 4 4v5h-4"/></svg>
                  </div>
                  <span class="menu-placeholder-label"><?= $item['category'] === 'drink' ? 'Cold Drink' : 'Fresh Meal' ?></span>
                </div>
              <?php endif; ?>
              <span class="cat-chip special">Special</span>
            </div>
            <div class="menu-body">
              <h3><?= h($item['name']) ?></h3>
              <div class="subtle" style="margin-bottom:6px;"><?= h($item['restaurant_name']) ?></div>
              <div class="menu-footer">
                <span class="price">K<?= number_format((float) $item['price'], 2) ?></span>
                <button type="button" class="btn-add" aria-label="Add <?= h($item['name']) ?>" onclick="addToCart('<?= h($item['id']) ?>', '<?= h($item['name']) ?>')">
                  <svg class="ico" viewBox="0 0 24 24"><path d="M12 5v14M5 12h14"/></svg>
                </button>
              </div>
            </div>
          </article>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>

    <?php
      $shownRestaurants = 0;
      foreach ($restaurants as $r):
        $rItems = $itemsByRestaurant[$r['id']] ?? [];
        if (!$rItems) continue;
        $shownRestaurants++;
    ?>
      <section class="restaurant-block">
        <div class="restaurant-header">
          <div>
            <h3 class="restaurant-title"><?= h($r['name']) ?></h3>
            <div class="restaurant-meta">
              <span class="meta-item"><span class="dot-open"></span> Open</span>
              <span class="meta-item">
                <svg class="ico ico-sm" viewBox="0 0 24 24"><path d="M12 21s-6-5.3-6-10a6 6 0 1 1 12 0c0 4.7-6 10-6 10z"/><circle cx="12" cy="11" r="2"/></svg>
                <?= h($r['stop_name']) ?>
              </span>
              <span class="meta-item">
                <svg class="ico ico-sm" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>
                <?= (int) $r['avg_prep_minutes'] ?>m
              </span>
            </div>
          </div>
        </div>

        <div class="menu-grid">
          <?php foreach ($rItems as $item): ?>
            <?php $img = menu_image_url($item['image_url']); ?>
            <article class="menu-card">
              <div class="menu-thumb">
                <?php if ($img): ?>
                  <img src="<?= h($img) ?>" alt="<?= h($item['name']) ?>" loading="lazy">
                <?php else: ?>
                  <div class="menu-placeholder">
                    <div class="menu-placeholder-icon">
                      <svg class="ico" viewBox="0 0 24 24"><path d="M3 2v7c0 1.7 1.3 3 3 3h1v10M7 2v7M17 2v20M17 2c2.2 0 4 1.8 4 4v5h-4"/></svg>
                    </div>
                    <span class="menu-placeholder-label"><?= $item['category'] === 'drink' ? 'Cold Drink' : 'Fresh Meal' ?></span>
                  </div>
                <?php endif; ?>
                <span class="cat-chip"><?= h($item['category']) ?></span>
              </div>
              <div class="menu-body">
                <h3><?= h($item['name']) ?></h3>
                <div class="menu-footer">
                  <span class="price">K<?= number_format((float) $item['price'], 2) ?></span>
                  <button type="button" class="btn-add" aria-label="Add <?= h($item['name']) ?>" onclick="addToCart('<?= h($item['id']) ?>', '<?= h($item['name']) ?>')">
                    <svg class="ico" viewBox="0 0 24 24"><path d="M12 5v14M5 12h14"/></svg>
                  </button>
                </div>
              </div>
            </article>
          <?php endforeach; ?>
        </div>
      </section>
    <?php endforeach; ?>

    <?php if ($shownRestaurants === 0): ?>
      <div class="card" style="text-align:center;padding:36px 16px;">
        <h3 style="margin-bottom:10px;">No meals found</h3>
        <a href="index.php" class="btn">Reset Filters</a>
      </div>
    <?php endif; ?>

    <div class="card" style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px;margin-top:20px;background:linear-gradient(135deg,#0B2545 0%,#153B6E 100%);color:#fff;border:none;">
      <div>
        <div style="font-weight:800;font-size:15px;">Own a restaurant?</div>
        <div style="font-size:12px;color:#BFDBFE;">Register your kitchen &amp; receive live bus orders.</div>
      </div>
      <a href="register_restaurant.php" class="btn btn-sm">Register Restaurant &rarr;</a>
    </div>
  </main>

  <div class="sticky-cart <?= $cart['count'] > 0 ? 'visible' : '' ?>" id="stickyCart">
    <div class="sticky-cart-inner">
      <div>
        <div style="font-weight:700;font-size:14px;">
          <span id="barCount"><?= (int) $cart['count'] ?></span> &middot;
          <span id="barRestaurant" style="text-transform:capitalize;"><?= h($cart['restaurant_name'] ?: '') ?></span>
        </div>
        <div style="font-size:13px;color:#BFDBFE;">
          Total <strong style="color:var(--orange);">K<span id="barTotal"><?= number_format((float) $cart['grand_total'], 2) ?></span></strong>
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

  <div class="toast" id="toast"></div>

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

    async function addToCart(menuItemId, itemName, forceSwitch = false) {
      const res = await fetch('api/cart.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'add', menu_item_id: menuItemId, qty: 1, force_switch: forceSwitch })
      });
      const data = await res.json();
      if (data.conflict) {
        if (confirm(data.error)) {
          return addToCart(menuItemId, itemName, true);
        }
        return;
      }
      if (data.success) {
        renderCartBar(data.cart);
        showToast('+ ' + itemName);
      } else {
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
