<?php
require __DIR__.'/../includes/auth.php';
require __DIR__.'/../includes/staff.php';
require __DIR__.'/../config/db.php';
if(getenv('PH_LAB')!=='1'||!in_array($_SERVER['REMOTE_ADDR'],['127.0.0.1','::1'],true)||!staff_owner($pdo)){
 http_response_code(403);exit('Local lab owner only.');
}
header('Cache-Control: no-store');
function esc($s){return htmlspecialchars((string)$s);}
?>
<!DOCTYPE html><meta charset="utf-8"><title>PartnerHub • SQL Lab</title>
<style>body{background:#eef4f3;color:#132f39;font:17px Arial;margin:24px}section{padding:22px;background:white;border-radius:15px;margin:18px auto;max-width:960px}pre{background:#12343b;color:#cdfbeb;padding:18px;white-space:pre-wrap;border-radius:9px;font:17px/1.4 monospace}table{width:100%;border-collapse:collapse}td,th{text-align:left;padding:10px;border-bottom:1px solid #ccc}th{color:teal}h2{margin:2px 0}a{color:teal}</style>
<a href="dashboard.php">Overview</a> · <a href="lab.php">Refresh results</a>
<?php foreach(explode(';',file_get_contents(__DIR__.'/../sql/showcase.sql')) as $i=>$part):
 if(!trim($part)) continue;
 [$heading,$sql]=explode("\n",trim($part),2);
 $rows=$pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC); ?>
<section id="q<?=$i+1?>"><h2><?=esc(substr($heading,3))?></h2><pre><?=esc($sql)?>;</pre>
<?php if($rows): ?><table><tr><?php foreach(array_keys($rows[0]) as $field): ?><th><?=esc($field)?></th><?php endforeach ?></tr>
<?php foreach($rows as $row): ?><tr><?php foreach($row as $v): ?><td><?=esc($v)?></td><?php endforeach ?></tr><?php endforeach ?></table>
<?php else: ?>No matching rows.<?php endif ?></section>
<?php endforeach ?>
