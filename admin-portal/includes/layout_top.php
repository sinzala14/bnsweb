<?php /** Shared header/nav for all admin-portal pages. Include after setting $pageTitle. */ ?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= htmlspecialchars($pageTitle ?? 'BusNstay Admin') ?></title>
<link rel="stylesheet" href="assets/css/style.css">
</head>
<body>
<div class="app-shell">
  <aside class="sidebar">
    <div class="brand">
      <span class="brand-mark">BN</span>
      <span class="brand-name">BusNstay<em><?= admin_is_agent() ? 'Agent' : 'Admin' ?></em></span>
    </div>
    <nav>
      <?php if (admin_is_agent()): ?>
        <a href="approve_order.php" class="<?= ($active ?? '') === 'approve_order' ? 'active' : '' ?>">Active Approvals</a>
      <?php else: ?>
        <a href="dashboard.php" class="<?= ($active ?? '') === 'dashboard' ? 'active' : '' ?>">Overview</a>
        <a href="vendors.php" class="<?= ($active ?? '') === 'vendors' ? 'active' : '' ?>">Vendors</a>
        <a href="pending_restaurants.php" class="<?= ($active ?? '') === 'pending' ? 'active' : '' ?>">Pending Restaurants</a>
        <a href="menu_items.php" class="<?= ($active ?? '') === 'menu_items' ? 'active' : '' ?>">Menu Items</a>
        <a href="pending_menu.php" class="<?= ($active ?? '') === 'pending_menu' ? 'active' : '' ?>">Pending Menu Items</a>
        <a href="routes.php" class="<?= ($active ?? '') === 'routes' ? 'active' : '' ?>">Routes &amp; Stops</a>
        <a href="agent_duty.php" class="<?= ($active ?? '') === 'agent_duty' ? 'active' : '' ?>">Agent on Duty</a>
        <a href="approve_order.php" class="<?= ($active ?? '') === 'approve_order' ? 'active' : '' ?>">Approve Payments</a>
        <a href="orders.php" class="<?= ($active ?? '') === 'orders' ? 'active' : '' ?>">Orders</a>
        <a href="users.php" class="<?= ($active ?? '') === 'users' ? 'active' : '' ?>">Users</a>
        <a href="reports.php" class="<?= ($active ?? '') === 'reports' ? 'active' : '' ?>">Reports</a>
      <?php endif; ?>
    </nav>
    <a href="logout.php" class="logout-link">Log out</a>
  </aside>
  <main class="content">
