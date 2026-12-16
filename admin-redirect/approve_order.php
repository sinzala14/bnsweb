<?php
$qs = !empty($_SERVER['QUERY_STRING']) ? '?' . $_SERVER['QUERY_STRING'] : '';
header('Location: https://boigrify.store/admin-portal/approve_order.php' . $qs, true, 302);
exit;
