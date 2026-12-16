<?php
require_once __DIR__ . '/includes/auth.php';
$pdo = admin_db(); $error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $name = trim($_POST['name'] ?? ''); $owner = trim($_POST['owner'] ?? ''); $email = strtolower(trim($_POST['email'] ?? ''));
    $phone = trim($_POST['phone'] ?? ''); $password = $_POST['password'] ?? ''; $stop = $_POST['stop_id'] ?? '';
    if (!$name || !$owner || !filter_var($email, FILTER_VALIDATE_EMAIL) || !$phone || strlen($password) < 6 || !$stop) $error = 'Complete all required fields. Password must be at least 6 characters.';
    else try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare("INSERT INTO users(full_name,phone,email,password_hash,role) VALUES(?,?,?,?,'vendor') RETURNING id");
        $stmt->execute([$owner,$phone,$email,password_hash($password,PASSWORD_BCRYPT)]); $userId = $stmt->fetchColumn();
        $stmt = $pdo->prepare("INSERT INTO restaurants(owner_user_id,name,description,stop_id,approval_status) VALUES(?,?,?,?, 'pending') RETURNING id");
        $stmt->execute([$userId,$name,trim($_POST['description'] ?? '') ?: null,$stop]); $restaurantId = $stmt->fetchColumn();
        $pdo->commit(); session_regenerate_id(true); $_SESSION['vendor_id']=$userId; $_SESSION['restaurant_id']=$restaurantId;
        header('Location: /restaurant-portal/dashboard.php'); exit;
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); $error = 'Could not register. Check that your email and phone are not already in use.'; }
}
$stops = $pdo->query('SELECT id,name FROM stops ORDER BY sequence_no')->fetchAll();
ob_start(); ?>
<div class="vendor-card"><h1>Register your restaurant</h1><p>Submit your restaurant details. BusNstay will review it before it appears to travelers.</p><?php if($error): ?><p style="color:#a33"><?= htmlspecialchars($error) ?></p><?php endif; ?><form method="post">
<div class="form-row"><label>Restaurant name *</label><input name="name" required></div><div class="form-row"><label>Description</label><textarea name="description"></textarea></div><div class="form-row"><label>Stop served *</label><select name="stop_id" required><option value="">Choose a stop</option><?php foreach($stops as $s): ?><option value="<?= htmlspecialchars($s['id']) ?>"><?= htmlspecialchars($s['name']) ?></option><?php endforeach; ?></select></div>
<h2>Owner account</h2><div class="form-row"><label>Full name *</label><input name="owner" required></div><div class="form-row"><label>Email *</label><input type="email" name="email" required></div><div class="form-row"><label>Phone *</label><input type="tel" name="phone" required></div><div class="form-row"><label>Password (6+ characters) *</label><input type="password" name="password" minlength="6" required></div><button class="btn">Submit registration</button> <a href="/restaurant-portal/login.php">Already registered? Log in</a></form></div>
<?php vendor_page_shell('Register',ob_get_clean());
