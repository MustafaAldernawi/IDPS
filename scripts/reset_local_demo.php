<?php
/** Recreates only the disposable local idps_demo database and its grants. idps_dev is never touched. */
declare(strict_types=1);

$pdo = new PDO('mysql:host=127.0.0.1;port=3306;charset=utf8mb4', getenv('IDPS_SETUP_USER') ?: 'root', getenv('IDPS_SETUP_PASSWORD') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('DROP DATABASE IF EXISTS idps_demo');
$pdo->exec('CREATE DATABASE idps_demo CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$pdo->exec("GRANT ALL PRIVILEGES ON idps_demo.* TO 'idps_migrator'@'127.0.0.1'");
echo "Empty idps_demo database ready.\n";
