<?php
require __DIR__ . '/../../includes/write.php';
require __DIR__ . '/../../includes/telegram.php';
header('Content-Type: application/json');
header('Cache-Control: no-store');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); exit('{}'); }
$secret = getenv('PH_TELEGRAM_WEBHOOK_SECRET');
if (!$secret || strlen($secret) < 32 || !hash_equals($secret,$_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? '')) {
    http_response_code(401);
    exit('{}');
}
try {
    $body = file_get_contents('php://input',false,null,0,65537);
    if (!$body || strlen($body) > 65536) { http_response_code(413); exit('{}'); }
    $update = json_decode($body,true,16,JSON_THROW_ON_ERROR);
    if (!is_array($update)) { http_response_code(400); exit('{}'); }
    require __DIR__ . '/../../config/db.php';
    begin_posting($pdo);
    $reply = telegram_finance($pdo,$update);
    $pdo->commit();
    echo $reply ? json_encode($reply,JSON_THROW_ON_ERROR) : '{}';
} catch (JsonException $e) {
    http_response_code(400);
    echo '{}';
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    error_log('PartnerHub Telegram update failed.');
    http_response_code(500);
    echo '{}';
}
