<?php
$host = getenv('PH_DB_HOST') ?: '127.0.0.1';
$port = getenv('PH_DB_PORT') ?: '3306';
$name = getenv('PH_DB_NAME') ?: 'taskmate';
$user = getenv('PH_DB_USER') ?: 'taskmate_app';
$password = getenv('PH_DB_PASSWORD');
$pdo = new PDO("mysql:host=$host;port=$port;dbname=$name;charset=utf8mb4", $user, $password === false ? '' : $password, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_EMULATE_PREPARES => false,
]);
$pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
$pdo->exec("SET time_zone = '+06:00'");
date_default_timezone_set('Asia/Dhaka');

