<?php
require_once __DIR__ . '/includes/bootstrap.php';
customer_logout();
header('Location: index.php');
exit;
