<a href="accounts.php">Financial Accounts</a> |
<?php
session_start();
session_destroy();
header('Location: login.php');