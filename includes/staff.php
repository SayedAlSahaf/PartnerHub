<?php
function staff_owner(PDO $pdo): bool {
    $owner = getenv('PH_OWNER_EMAIL');
    if (!$owner || ($_SESSION['role'] ?? '') !== 'admin') return false;
    $stmt = $pdo->prepare("SELECT id FROM users WHERE id=? AND email=? AND role='admin'");
    $stmt->execute([$_SESSION['user_id'],$owner]);
    return (bool)$stmt->fetchColumn();
}

function staff_email($input): string {
    if (!is_string($input) || strlen($input) > 150 || !filter_var($input,FILTER_VALIDATE_EMAIL)) {
        throw new DomainException('Enter a valid email address.');
    }
    return $input;
}

function staff_issue(PDO $pdo, string $purpose, string $email, ?int $userId = null,
                     ?string $name = null, ?string $role = null): ?string {
    $recent = $pdo->prepare('SELECT 1 FROM staff_links WHERE email=? AND purpose=? AND created_at > CURRENT_TIMESTAMP - INTERVAL 1 MINUTE');
    $recent->execute([$email,$purpose]);
    if ($recent->fetchColumn()) return null;
    $token = bin2hex(random_bytes(32));
    $ttl = $purpose === 'invite' ? 1440 : 30;
    $stmt = $pdo->prepare("INSERT INTO staff_links (token_hash,purpose,email,user_id,staff_name,staff_role,expires_at)
        VALUES (UNHEX(?),?,?,?,?,?, CURRENT_TIMESTAMP + INTERVAL $ttl MINUTE)");
    $stmt->execute([hash('sha256',$token),$purpose,$email,$userId,$name,$role]);
    return $token;
}

function staff_send(string $email, string $token, string $purpose): bool {
    $base = rtrim(getenv('PH_PUBLIC_URL') ?: '', '/');
    $sender = getenv('PH_MAIL_FROM');
    if (parse_url($base, PHP_URL_SCHEME) !== 'https' || !$sender || !filter_var($sender,FILTER_VALIDATE_EMAIL)) return false;
    $subject = $purpose === 'invite' ? 'Your PartnerHub invitation' : 'Reset your PartnerHub password';
    return @mail($email, $subject, "Open this single-use link to set your password:\n\n$base/password.php?set=1#$token\n",
        ['From'=>$sender]);
}

function staff_redeem(PDO $pdo, string $token, string $password): void {
    if (!preg_match('/^[a-f0-9]{64}$/D',$token)) throw new DomainException('This link has expired or already been used.');
    if (strlen($password) < 12 || strlen($password) > 72 || str_contains($password,"\0")) {
        throw new DomainException('Use a password between 12 and 72 bytes.');
    }
    $hash = hash('sha256',$token);
    $stmt = $pdo->prepare('SELECT * FROM staff_links WHERE token_hash=UNHEX(?) AND used_at IS NULL AND expires_at > CURRENT_TIMESTAMP');
    $stmt->execute([$hash]);
    $link = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$link) throw new DomainException('This link has expired or already been used.');
    $passwordHash = password_hash($password,PASSWORD_DEFAULT);
    if ($link['purpose'] === 'reset') {
        $stmt = $pdo->prepare('UPDATE users SET password_hash=? WHERE id=?');
        $stmt->execute([$passwordHash,$link['user_id']]);
    } else {
        $existing = $pdo->prepare('SELECT id FROM users WHERE email=?');
        $existing->execute([$link['email']]);
        if ($existing->fetchColumn()) throw new DomainException('An account already uses this email. Use Forgot password to regain access.');
        $stmt = $pdo->prepare('INSERT INTO users (name,email,password_hash,role) VALUES (?,?,?,?)');
        $stmt->execute([$link['staff_name'],$link['email'],$passwordHash,$link['staff_role']]);
    }
    $stmt = $pdo->prepare('UPDATE staff_links SET used_at=CURRENT_TIMESTAMP WHERE email=? AND used_at IS NULL');
    $stmt->execute([$link['email']]);
}
