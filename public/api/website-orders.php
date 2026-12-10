<?php
require __DIR__ . '/../../includes/write.php';
require __DIR__ . '/../../includes/inventory.php';
require __DIR__ . '/../../includes/orders.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');
function order_response(int $status, array $payload): never {
    http_response_code($status);
    echo json_encode($payload, JSON_THROW_ON_ERROR);
    exit;
}
function website_import_failure(PDO $pdo, string $reason): array {
    try {
        $stmt = $pdo->prepare('INSERT INTO website_import_failures (reason) VALUES (?)');
        $stmt->execute([$reason]);
        return ['attempt_id'=>(int)$pdo->lastInsertId()];
    } catch (PDOException $e) {
        error_log('PartnerHub could not record website import failure.');
        return [];
    }
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') order_response(405,['error'=>'POST required']);
$token = getenv('PH_WEBSITE_ORDER_TOKEN');
if (!$token || strlen($token) < 32 || !hash_equals('Bearer '.$token,$_SERVER['HTTP_AUTHORIZATION'] ?? '')) {
    order_response(401,['error'=>'Unauthorized']);
}
try {
    require __DIR__ . '/../../config/db.php';
    $body = file_get_contents('php://input',false,null,0,65537);
    if (!$body || strlen($body) > 65536) {
        order_response(413,['error'=>'Invalid payload size'] + website_import_failure($pdo,'invalid_payload'));
    }
    $input = json_decode($body,true,16,JSON_THROW_ON_ERROR);
    if (!is_array($input)) {
        order_response(400,['error'=>'Order object required'] + website_import_failure($pdo,'invalid_payload'));
    }
    begin_posting($pdo);
    $id = order_create($pdo,'website',$input);
    $order = order_get($pdo,$id);
    $pdo->commit();
    order_response(200,['order_id'=>$id,'status'=>$order['status']]);
} catch (JsonException $e) {
    order_response(400,['error'=>'Invalid JSON'] + website_import_failure($pdo,'invalid_payload'));
} catch (DomainException $e) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    $reason = str_starts_with($e->getMessage(),'Unknown SKU: ') ? 'unmatched_sku' : 'rejected_order';
    order_response(422,['error'=>$e->getMessage()] + website_import_failure($pdo,$reason));
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    if (isset($pdo)) website_import_failure($pdo,'storage_error');
    error_log('PartnerHub website import failed.');
    order_response(500,['error'=>'Unable to save order']);
}

