<?php
if (PHP_SAPI !== 'cli') exit(1);
require __DIR__ . '/../config/db.php';

[$script, $email, $name, $role] = array_pad($argv, 4, null);
$password = getenv('PH_NEW_PASSWORD');
if (!filter_var($email, FILTER_VALIDATE_EMAIL) || !$name || !in_array($role, ['admin','finance','partner'], true) || strlen($password ?: '') < 12) {
    fwrite(STDERR, "Usage: set PH_NEW_PASSWORD (12+ characters), then php scripts/create-user.php EMAIL NAME ROLE\n");
    exit(1);
}
if ($role === 'partner') {
    fwrite(STDERR, "Create partners from the Partners screen so their share and user record are saved together.\n");
    exit(1);
}
$stmt = $pdo->prepare('INSERT INTO users (name,email,password_hash,role) VALUES (?,?,?,?)');
$stmt->execute([$name,$email,password_hash($password,PASSWORD_DEFAULT),$role]);
echo "User created.\n";

