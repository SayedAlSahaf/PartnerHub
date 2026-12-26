<?php
$period=date('Y-m-01');
$goalQuery=$pdo->prepare('SELECT goal FROM parcel_targets WHERE month_start=?');
$goalQuery->execute([$period]);
$goal=(int)$goalQuery->fetchColumn();
$stats=$pdo->prepare("SELECT COUNT(*) parcels,COALESCE(SUM(booked_at>=?),0) today FROM orders WHERE booked_at>=? AND booked_at<DATE_ADD(?,INTERVAL 1 MONTH)");
$stats->execute([date('Y-m-d'),$period,$period]);$pulse=$stats->fetch(PDO::FETCH_ASSOC);
$waiting=(int)$pdo->query("SELECT COUNT(*) FROM orders WHERE status='pending_confirmation'")->fetchColumn();
$low=(int)$pdo->query('SELECT COUNT(*) FROM v_inventory_available WHERE available<=reorder_level')->fetchColumn();
?>
<section class="pulse">
<div><small><?=date('F')?> parcels</small><strong><?=$pulse['parcels']?> <?=$goal?' / '.$goal:''?></strong>
<?php if($goal):?><progress value="<?=$pulse['parcels']?>" max="<?=$goal?>"></progress><?php endif?>
<?php if(staff_owner($pdo)):?><details><summary>Set target</summary><form method="post" action="target.php"><?=csrf_field()?><input aria-label="Parcel target" type="number" min="1" max="1000000" name="goal" value="<?=$goal?:150?>" required><button>Save</button></form></details><?php endif?></div>
<a href="orders.php"><small>Booked today</small><strong><?=$pulse['today']?></strong>Open orders →</a>
<a href="orders.php?status=pending_confirmation"><small>Awaiting confirmation</small><strong><?=$waiting?></strong>Review website orders →</a>
<a href="inventory.php"><small>Low stock</small><strong><?=$low?></strong>Check inventory →</a>
</section>
