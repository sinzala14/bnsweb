<?php
require_once __DIR__ . '/includes/auth.php'; $pdo=admin_db(); $error='';
if ($_SERVER['REQUEST_METHOD']==='POST') {
    $stmt=$pdo->prepare("SELECT id,full_name,password_hash,is_frozen FROM users WHERE lower(email)=lower(?) AND role='vendor'"); $stmt->execute([trim($_POST['email'] ?? '')]); $u=$stmt->fetch();
    if (!$u || !password_verify($_POST['password'] ?? '',$u['password_hash'])) $error='Email or password is incorrect.';
    elseif ($u['is_frozen']) $error='This account is frozen. Contact BusNstay support.';
    else { $stmt=$pdo->prepare('SELECT id FROM restaurants WHERE owner_user_id=? LIMIT 1'); $stmt->execute([$u['id']]); $rid=$stmt->fetchColumn(); if(!$rid) $error='No restaurant is linked to this account.'; else { session_regenerate_id(true); $_SESSION['vendor_id']=$u['id']; $_SESSION['vendor_name']=$u['full_name']; $_SESSION['restaurant_id']=$rid; header('Location: /restaurant-portal/dashboard.php'); exit; } }
}
ob_start(); ?><div class="vendor-card"><h1>Restaurant portal sign in</h1><?php if($error): ?><p style="color:#a33"><?= htmlspecialchars($error) ?></p><?php endif; ?><form method="post"><div class="form-row"><label>Email</label><input type="email" name="email" required></div><div class="form-row"><label>Password</label><input type="password" name="password" required></div><button class="btn">Log in</button></form><p><a href="/restaurant-portal/register.php">Register your restaurant</a></p></div><?php vendor_page_shell('Sign in',ob_get_clean());
