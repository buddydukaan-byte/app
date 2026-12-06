<?php

session_start();
$destination = empty($_SESSION['user_id']) ? 'login.php' : 'Dashboard.php';
header('Location: ' . $destination);
exit;
