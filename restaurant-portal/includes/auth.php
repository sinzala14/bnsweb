<?php
require_once __DIR__ . '/../../admin-portal/includes/db.php';
if (session_status() !== PHP_SESSION_ACTIVE) session_start();
function vendor_page_login(): void {
    if (empty($_SESSION['vendor_id'])) { header('Location: /restaurant-portal/login.php'); exit; }
}
function vendor_page_shell(string $title, string $content): void {
    ?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?= htmlspecialchars($title) ?> — BusNstay+</title><link rel="stylesheet" href="/admin-portal/assets/css/style.css"><style>.vendor-wrap{max-width:760px;margin:40px auto;padding:0 18px}.vendor-card{background:#fff;border:1px solid #EFE6D3;border-radius:14px;padding:24px;margin:18px 0}.vendor-nav{display:flex;gap:16px;align-items:center}.vendor-nav a{color:#0B2545}</style></head><body><main class="vendor-wrap"><nav class="vendor-nav"><strong>BusNstay+</strong><a href="/restaurant-portal/dashboard.php">Dashboard</a><a href="/restaurant-portal/menu.php">Menu</a><a href="/restaurant-portal/logout.php">Log out</a></nav><?= $content ?></main></body></html><?php
}
