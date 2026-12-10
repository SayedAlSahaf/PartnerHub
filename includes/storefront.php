<?php
function storefront_enqueue(PDO $pdo, string $topic, array $payload): void {
    if (!getenv('PH_STOREFRONT_WEBHOOK_URL')) return;
    $stmt = $pdo->prepare('INSERT INTO storefront_deliveries (topic,payload) VALUES (?,?)');
    $stmt->execute([$topic,json_encode($payload,JSON_THROW_ON_ERROR)]);
}

function storefront_order_changed(PDO $pdo, int $id, string $status): void {
    storefront_enqueue($pdo,'order.changed',['order_id'=>$id,'status'=>$status]);
}

// Claim first, release the database lock during network I/O, and track the attempt by token.
function storefront_deliver(PDO $pdo, int $id): bool {
    $url = getenv('PH_STOREFRONT_WEBHOOK_URL');
    $secret = getenv('PH_STOREFRONT_WEBHOOK_SECRET');
    if (!$url || parse_url($url,PHP_URL_SCHEME) !== 'https' || !$secret || strlen($secret) < 32) {
        throw new DomainException('Configure the storefront HTTPS webhook and signing secret.');
    }
    $claim = bin2hex(random_bytes(16));
    $stmt = $pdo->prepare('UPDATE storefront_deliveries
      SET attempts=attempts+1,attempt_token=?,attempted_at=CURRENT_TIMESTAMP
      WHERE id=? AND delivered_at IS NULL
        AND (attempt_token IS NULL OR attempted_at < CURRENT_TIMESTAMP - INTERVAL 1 MINUTE)');
    $stmt->execute([$claim,$id]);
    if (!$stmt->rowCount()) throw new DomainException('The delivery is unavailable or already being attempted.');
    $stmt = $pdo->prepare('SELECT topic,payload FROM storefront_deliveries WHERE id=?');
    $stmt->execute([$id]);
    $event = $stmt->fetch(PDO::FETCH_ASSOC);
    $body = json_encode(['id'=>$id,'type'=>$event['topic'],'data'=>json_decode($event['payload'],true,512,JSON_THROW_ON_ERROR)],JSON_THROW_ON_ERROR);
    $time = time();
    $signature = hash_hmac('sha256',$time.'.'.$body,$secret);
    $context = stream_context_create(['http'=>[
        'method'=>'POST', 'content'=>$body, 'timeout'=>10, 'follow_location'=>0, 'ignore_errors'=>true,
        'header'=>"Content-Type: application/json\r\nX-PartnerHub-Timestamp: $time\r\nX-PartnerHub-Signature: $signature",
    ]]);
    @file_get_contents($url,false,$context,0,1);
    preg_match('/^HTTP\/\S+ (\d{3})\b/',$http_response_header[0] ?? '',$response);
    $status = (int)($response[1] ?? 0);
    $ok = $status >= 200 && $status < 300;
    $stmt = $pdo->prepare('UPDATE storefront_deliveries SET attempt_token=NULL, last_error=?,
      delivered_at=CASE WHEN ?=1 THEN CURRENT_TIMESTAMP ELSE NULL END WHERE id=? AND attempt_token=?');
    $stmt->execute([$ok ? null : ($status ? 'HTTP '.$status : 'Connection failed'),$ok ? 1 : 0,$id,$claim]);
    return $ok;
}
