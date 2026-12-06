<?php
session_start();
session_destroy();
header('Location: /cust/sign_in.php');
exit;