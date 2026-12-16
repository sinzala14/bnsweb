<?php
session_start(); unset($_SESSION['vendor_id'],$_SESSION['vendor_name'],$_SESSION['restaurant_id']); header('Location: /restaurant-portal/login.php'); exit;
