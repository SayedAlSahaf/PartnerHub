<?php
if (PHP_SAPI !== 'cli' || getenv('PH_DEMO') !== '1') exit("Run only on a new demo database with PH_DEMO=1.\n");
require __DIR__ . '/../config/db.php';
$password = getenv('PH_NEW_PASSWORD');
if (strlen($password ?: '') < 12) throw new RuntimeException('Choose a longer demo password');
$pdo->beginTransaction();
try {
    $pdo->query('SELECT id FROM posting_lock WHERE id=1 FOR UPDATE')->fetchColumn();
    if ($pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() || $pdo->query('SELECT COUNT(*) FROM financial_accounts')->fetchColumn()) {
        throw new RuntimeException('Demo database must be empty.');
    }
    $user = $pdo->prepare('INSERT INTO users (name,email,password_hash,role) VALUES (?,?,?,?)');
    $partner = $pdo->prepare('INSERT INTO partners (user_id,name,share_percent) VALUES (?,?,30)');
    $hash = password_hash($password,PASSWORD_DEFAULT);
    foreach (['Admin','Finance','Partner A','Partner B','Partner C'] as $index=>$name) {
        $role = ['admin','finance'][$index] ?? 'partner';
        $email = strtolower(str_replace(' ','-',$name)) . '@example.test';
        $user->execute([$name,$email,$hash,$role]);
        if ($role === 'partner') $partner->execute([$pdo->lastInsertId(),$name]);
    }
    $pdo->exec("INSERT INTO financial_accounts (name,type,opening_balance)
      VALUES ('Cash','cash',10000.00),('Bank','bank',0.00),('bKash','bkash',0.00),('Nagad','nagad',0.00)");
    foreach(explode(";",file_get_contents(__DIR__."/../sql/demo.sql")) as $line) if(trim($line)!=="" && !in_array(trim($line),["START TRANSACTION","COMMIT"])) $pdo->exec($line);
    $pdo->commit();
    echo "Demo seeded. Sign in as admin@example.test using the password you supplied.\n";
} catch (Throwable $e) {
    $pdo->rollBack();
    fwrite(STDERR,$e->getMessage() . PHP_EOL);
    exit(1);
}

