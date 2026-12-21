<?php
require_once __DIR__ . '/includes/auth.php'; vendor_page_login(); $pdo=admin_db(); $error=''; $message='';
$uploadsDir=realpath(__DIR__.'/..').'/uploads/menu'; if(!is_dir($uploadsDir)) mkdir($uploadsDir,0755,true);
if($_SERVER['REQUEST_METHOD']==='POST') {
    $name=trim($_POST['name']??''); $price=$_POST['price']??''; $image=$_FILES['image']??null;
    if(!$name || !is_numeric($price) || (float)$price<=0) $error='Enter a name and a valid positive price.';
    elseif(!$image || $image['error']!==UPLOAD_ERR_OK) $error='Choose a menu photo to submit.';
    else {
        $mime=(new finfo(FILEINFO_MIME_TYPE))->file($image['tmp_name']); $types=['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp','image/gif'=>'gif'];
        if(!isset($types[$mime])) $error='Photo must be JPG, PNG, WEBP, or GIF.';
        else { $file=bin2hex(random_bytes(12)).'.'.$types[$mime]; if(!move_uploaded_file($image['tmp_name'],$uploadsDir.'/'.$file)) $error='Photo upload failed.'; else {
            $stmt=$pdo->prepare("INSERT INTO menu_items(restaurant_id,name,description,price,category,image_url,approval_status) VALUES(?,?,?,?,?,?, 'pending')");
            $stmt->execute([$_SESSION['restaurant_id'],$name,trim($_POST['description']??'')?:null,$price,in_array($_POST['category']??'',['food','drink','extra'],true)?$_POST['category']:'food','/uploads/menu/'.$file]); $message='Menu item submitted for admin review.';
        } }
    }
}
$stmt=$pdo->prepare('SELECT name,price,category,image_url,approval_status,rejection_reason FROM menu_items WHERE restaurant_id=? ORDER BY created_at DESC'); $stmt->execute([$_SESSION['restaurant_id']]); $items=$stmt->fetchAll();
ob_start(); ?><div class="vendor-card"><h1>Submit a menu item</h1><?php if($error): ?><p style="color:#a33"><?= htmlspecialchars($error) ?></p><?php endif; ?><?php if($message): ?><p><?= htmlspecialchars($message) ?></p><?php endif; ?><form method="post" enctype="multipart/form-data"><div class="form-row"><label>Name *</label><input name="name" required></div><div class="form-row"><label>Description</label><textarea name="description"></textarea></div><div class="form-row"><label>Price (ZMW) *</label><input type="number" name="price" step="0.01" min="0.01" required></div><div class="form-row"><label>Category</label><select name="category"><option value="food">Food</option><option value="drink">Drink</option><option value="extra">Extra (e.g. extra chips)</option></select></div><div class="form-row"><label>Menu photo *</label><input type="file" name="image" accept="image/jpeg,image/png,image/webp,image/gif" required></div><button class="btn">Send for review</button></form></div>
<div class="vendor-card"><h2>Your submissions</h2><?php foreach($items as $i): ?><p><strong><?= htmlspecialchars($i['name']) ?></strong> · K<?= number_format((float)$i['price'],2) ?> · <?= htmlspecialchars(ucfirst($i['approval_status'])) ?><?php if($i['rejection_reason']): ?> — <?= htmlspecialchars($i['rejection_reason']) ?><?php endif; ?></p><?php endforeach; ?><?php if(!$items): ?><p>No menu items submitted yet.</p><?php endif; ?></div><?php vendor_page_shell('Menu',ob_get_clean());
