<?php
if (PHP_SAPI !== 'cli') exit;
require __DIR__ . '/../includes/storefront.php';
require __DIR__ . '/../config/db.php';

$pending = $pdo->query("SELECT id FROM storefront_deliveries
  WHERE delivered_at IS NULL
    AND (attempted_at IS NULL OR attempted_at < CURRENT_TIMESTAMP - INTERVAL 5 MINUTE)
  ORDER BY id LIMIT 20")->fetchAll(PDO::FETCH_COLUMN);
$failed = false;
foreach ($pending as $id) {
    try {
        if (!storefront_deliver($pdo,(int)$id)) $failed = true;
    } catch (DomainException $e) {
        fwrite(STDERR,'Delivery #'.$id.' '.$e->getMessage().PHP_EOL);
        $failed = true;
    }
}
exit($failed ? 1 : 0);
