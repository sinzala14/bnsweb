<?php
/**
 * Shared split floating bottom navigation bar (iOS 26 Liquid Glass + Material 3).
 * Layout: [ Home ]  [ Restaurants | Orders ]
 * Expected variable before include:
 *   $activeTab = 'home' | 'restaurants' | 'orders'
 * Optional:
 *   $activeOrdersCount (int)
 */
$activeTab = $activeTab ?? 'home';
$activeOrdersCount = isset($activeOrdersCount) ? (int) $activeOrdersCount : 0;
?>
<nav class="bottom-nav" aria-label="Main navigation">
  <div class="bottom-nav-split">
    <div class="bottom-nav-pill solo">
      <a href="index.php" class="bnav-item <?= $activeTab === 'home' ? 'active' : '' ?>" <?= $activeTab === 'home' ? 'aria-current="page"' : '' ?>>
        <span class="bnav-pill">
          <svg class="ico" viewBox="0 0 24 24"><path d="M3 10.5L12 3l9 7.5"/><path d="M5 9.5V20a1 1 0 0 0 1 1h4.5v-6h3v6H18a1 1 0 0 0 1-1V9.5"/></svg>
        </span>
        <span class="bnav-label">Home</span>
      </a>
    </div>

    <div class="bottom-nav-pill pair">
      <a href="restaurants.php" class="bnav-item <?= $activeTab === 'restaurants' ? 'active' : '' ?>" <?= $activeTab === 'restaurants' ? 'aria-current="page"' : '' ?>>
        <span class="bnav-pill">
          <svg class="ico" viewBox="0 0 24 24"><path d="M3 9l1.5-5h15L21 9"/><path d="M3 9a3 3 0 0 0 6 0 3 3 0 0 0 6 0 3 3 0 0 0 6 0"/><path d="M5 12v8a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1v-8"/></svg>
        </span>
        <span class="bnav-label">Restaurants</span>
      </a>

      <a href="orders.php" class="bnav-item <?= $activeTab === 'orders' ? 'active' : '' ?>" <?= $activeTab === 'orders' ? 'aria-current="page"' : '' ?>>
        <span class="bnav-pill">
          <svg class="ico" viewBox="0 0 24 24"><path d="M6 3h12a1 1 0 0 1 1 1v17l-3-2-2 2-2-2-2 2-2-2-3 2V4a1 1 0 0 1 1-1z"/><path d="M9 8h6M9 12h6M9 16h4"/></svg>
          <?php if ($activeOrdersCount > 0): ?>
            <span class="bnav-badge"><?= $activeOrdersCount > 9 ? '9+' : $activeOrdersCount ?></span>
          <?php endif; ?>
        </span>
        <span class="bnav-label">Orders</span>
      </a>
    </div>
  </div>
</nav>
