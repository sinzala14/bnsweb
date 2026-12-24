<?php
/**
 * busNstay Ordering Web — Restaurants Directory by Bus Stop.
 */
require_once __DIR__ . '/includes/bootstrap.php';

$pdo = order_db();
$stopFilter = trim($_GET['stop_id'] ?? '');
$search = trim($_GET['q'] ?? '');

$stops = $pdo->query(
    'SELECT s.id, s.name, s.sequence_no
     FROM stops s
     ORDER BY s.sequence_no ASC, s.name ASC'
)->fetchAll();

$sql = "SELECT r.id, r.name, r.description, r.logo_url, r.avg_prep_minutes,
               r.stop_id, s.name AS stop_name, s.sequence_no,
               COUNT(m.id) FILTER (WHERE m.approval_status = 'approved' AND m.is_available = true) AS total_items,
               COUNT(m.id) FILTER (WHERE m.approval_status = 'approved' AND m.is_available = true AND m.category = 'food') AS food_count,
               COUNT(m.id) FILTER (WHERE m.approval_status = 'approved' AND m.is_available = true AND m.category = 'drink') AS drink_count
        FROM restaurants r
        JOIN stops s ON s.id = r.stop_id
        LEFT JOIN menu_items m ON m.restaurant_id = r.id
        WHERE r.approval_status = 'approved' AND r.is_open = true";
$params = [];
if ($stopFilter !== '') {
    $sql .= ' AND r.stop_id = ?';
    $params[] = $stopFilter;
}
if ($search !== '') {
    $sql .= ' AND (r.name ILIKE ? OR s.name ILIKE ? OR COALESCE(r.description, \'\') ILIKE ?)';
    $like = '%' . $search . '%';
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
}
$sql .= ' GROUP BY r.id, s.name, s.sequence_no ORDER BY s.sequence_no ASC, r.name ASC';
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$restaurants = $stmt->fetchAll();

$byStop = [];
foreach ($restaurants as $r) {
    $byStop[$r['stop_name']][] = $r;
}

$cart = cart_summary();
$user = customer_user();
$activeOrdersCount = active_orders_count($pdo, $user);
$activeTab = 'restaurants';
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
  <title>busNstay | Restaurants</title>
  <link rel="icon" type="image/jpeg" href="assets/img/busnstay-logo.jpg">
  <link rel="stylesheet" href="assets/css/style.css?v=13">
</head>
<body>
  <header class="topbar">
    <div class="container topbar-inner">
      <a href="index.php" class="brand-stack">
        <span class="brand-wordmark">bus<span class="brand-n">N</span>stay</span>
        <span class="brand-sub">Restaurants</span>
      </a>
      <div class="nav-actions">
        <a href="orders.php" class="icon-btn" title="Track Orders">
          <svg class="ico ico-sm" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>
          <span>Track</span>
        </a>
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
            <svg class="ico ico-sm" viewBox="0 0 24 24"><path d="M3 9l1.5-5h15L21 9"/><path d="M3 9a3 3 0 0 0 6 0 3 3 0 0 0 6 0 3 3 0 0 0 6 0"/><path d="M5 12v8a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1v-8"/></svg>
          </span>
          <div class="route-strip-text">
            <span class="route-strip-kicker">Stops</span>
            <span class="route-strip-main">All Partner Restaurants</span>
          </div>
        </div>
        <span style="font-size:12px;font-weight:700;color:#BFDBFE;flex-shrink:0;"><?= count($restaurants) ?> open</span>
      </div>
      <form class="compact-search" method="get" action="restaurants.php">
        <?php if ($stopFilter !== ''): ?><input type="hidden" name="stop_id" value="<?= h($stopFilter) ?>"><?php endif; ?>
        <div class="search-wrap">
          <svg class="ico" viewBox="0 0 24 24"><circle cx="11" cy="11" r="7"/><path d="M21 21l-4.3-4.3"/></svg>
          <input type="search" name="q" value="<?= h($search) ?>" placeholder="Search restaurant or stop...">
        </div>
      </form>
    </div>
  </section>

  <main class="container">
    <div class="chips-section">
      <div class="chip-scroll">
        <a href="restaurants.php<?= $search !== '' ? '?q=' . urlencode($search) : '' ?>" class="chip <?= $stopFilter === '' ? 'active' : '' ?>">All Stops</a>
        <?php foreach ($stops as $s): ?>
          <?php
            $qs = http_build_query(array_filter([
                'stop_id' => $s['id'],
                'q'       => $search,
            ]));
          ?>
          <a href="restaurants.php?<?= h($qs) ?>" class="chip <?= $stopFilter === $s['id'] ? 'active' : '' ?>"><?= h($s['name']) ?></a>
        <?php endforeach; ?>
      </div>
    </div>

    <?php if ($byStop): ?>
      <?php foreach ($byStop as $stopName => $stopRestaurants): ?>
        <div class="section-head">
          <h2>
            <svg class="ico" style="color:var(--blue);" viewBox="0 0 24 24"><path d="M12 21s-6-5.3-6-10a6 6 0 1 1 12 0c0 4.7-6 10-6 10z"/><circle cx="12" cy="11" r="2"/></svg>
            <?= h($stopName) ?>
          </h2>
          <span class="subtle"><?= count($stopRestaurants) ?> store<?= count($stopRestaurants) === 1 ? '' : 's' ?></span>
        </div>

        <div class="storefront-grid" style="margin-bottom:20px;">
          <?php foreach ($stopRestaurants as $r): ?>
            <?php
              $media = storefront_media($r['logo_url'] ?? null, $r['name']);
              $foodCount = (int) ($r['food_count'] ?? 0);
              $drinkCount = (int) ($r['drink_count'] ?? 0);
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
                  <span class="storefront-stop-chip"><?= h($r['stop_name']) ?></span>
                </div>
                <?php if (!empty($r['description'])): ?>
                  <p class="storefront-desc"><?= h($r['description']) ?></p>
                <?php endif; ?>
                <div class="storefront-footer">
                  <div class="storefront-counts">
                    <span><?= $foodCount ?> food<?= $foodCount === 1 ? '' : 's' ?></span>
                    <span>&middot;</span>
                    <span><?= $drinkCount ?> drink<?= $drinkCount === 1 ? '' : 's' ?></span>
                  </div>
                  <span class="storefront-cta">
                    View Menu
                    <svg class="ico ico-sm" viewBox="0 0 24 24"><path d="M9 6l6 6-6 6"/></svg>
                  </span>
                </div>
              </div>
            </a>
          <?php endforeach; ?>
        </div>
      <?php endforeach; ?>
    <?php else: ?>
      <div class="card" style="text-align:center;padding:36px 18px;">
        <h3 style="color:var(--blue-dark);margin-bottom:6px;">No restaurants found</h3>
        <p class="subtle" style="margin:0 0 16px;">Try another bus stop or clear your search.</p>
        <a href="restaurants.php" class="btn">Reset Filters</a>
      </div>
    <?php endif; ?>

    <section class="partner-banner">
      <div>
        <h3>Own a restaurant at a bus stop?</h3>
        <p>Register your kitchen and upload your storefront logo to reach bus travelers.</p>
      </div>
      <a href="register_restaurant.php" class="btn">
        Register Restaurant
        <svg class="ico ico-sm" viewBox="0 0 24 24"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
      </a>
    </section>
  </main>

  <?php if ($cart['count'] > 0): ?>
    <div class="sticky-cart visible" id="stickyCart">
      <div class="sticky-cart-inner">
        <div>
          <div style="font-weight:700;font-size:14px;">
            <span><?= (int) $cart['count'] ?></span> &middot;
            <span style="text-transform:capitalize;"><?= h($cart['restaurant_name'] ?: '') ?></span>
          </div>
          <div style="font-size:13px;color:rgba(255,255,255,0.92);">
            Total <strong style="color:#FFFFFF;">K<?= number_format((float) $cart['grand_total'], 2) ?></strong>
          </div>
        </div>
        <a href="checkout.php" class="btn">
          <span>Checkout</span>
          <svg class="ico" viewBox="0 0 24 24"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
        </a>
      </div>
    </div>
  <?php endif; ?>

  <?php require __DIR__ . '/includes/bottom_nav.php'; ?>
</body>
</html>
