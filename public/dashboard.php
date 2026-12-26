<?php
require __DIR__.'/../includes/auth.php';
require __DIR__.'/../config/db.php';
if(is_file(__DIR__.'/../includes/finance.php'))require_once __DIR__.'/../includes/finance.php';
function phDashIcon($icon){return function_exists('ui_icon')?ui_icon($icon):'';}
function phDashWarn($section,$ex){
 $GLOBALS['phWarnings'][]=$section;
 error_log('PartnerHub dashboard '.$section.' '.get_class($ex).' code '.$ex->getCode().' line '.$ex->getLine());
}
$phWarnings=[];
$edit=function_exists('finance_post') && function_exists('csrf_field') && function_exists('require_write_access') && in_array($_SESSION['role'],['admin','finance'],true);
$today=date('Y-m-d');
$error='';
if($_SERVER['REQUEST_METHOD']==='POST'){
 if(!$edit){http_response_code(403);exit;} require_write_access($edit);
 try{
  $category=trim($_POST['category']??'');
  if(!$category||strlen($category)>100) throw new DomainException('Enter a category of up to 100 bytes.');
  begin_posting($pdo);
  finance_post($pdo,$_POST['type']??'',input_amount($_POST['amount']??''),input_date($_POST['txn_date']??''),(int)($_POST['account_id']??0),$category,'',(int)$_SESSION['user_id']);
  $pdo->commit();$_SESSION['posted']=true;
  header('Location: dashboard.php',true,303);exit;
 }catch(Throwable $e){$error=db_error($pdo,$e);}
}
function phDashEscape($v){return htmlspecialchars((string)$v,ENT_QUOTES);}
function phDashMoney($n){if($n===null)return "—";return '৳'.number_format((float)$n,round((float)$n,2)==floor((float)$n)?0:2);}
try {
$accounts=$pdo->query('SELECT * FROM v_account_balances ORDER BY balance DESC,id')->fetchAll(PDO::FETCH_ASSOC);
$balance=array_sum(array_column($accounts,'balance'));
} catch(Throwable $ex){phDashWarn('balances',$ex);$accounts=[];$balance=null;}
try {
$due=$pdo->query('SELECT COALESCE(SUM(outstanding),0) FROM v_invoice_dues')->fetchColumn();
} catch(Throwable $ex){phDashWarn('supplier dues',$ex);$due=null;}
try {
$rows=$pdo->query("SELECT t.*,a.name account_name FROM transactions t JOIN financial_accounts a ON a.id=t.account_id WHERE t.status='active' ORDER BY txn_date DESC,t.id DESC LIMIT 5")->fetchAll(PDO::FETCH_ASSOC);
} catch(Throwable $ex){phDashWarn('recent activity',$ex);$rows=[];}
try {
$flows=$pdo->prepare("SELECT txn_date,SUM(IF(type IN ('income','capital'),amount,0)) incoming,SUM(IF(type IN ('income','capital'),0,amount)) outgoing FROM transactions WHERE status='active' AND type<>'transfer' AND txn_date BETWEEN ? AND ? GROUP BY txn_date");
$flows->execute([date('Y-m-d',strtotime('-30 days')),$today]);
$map=$flows->fetchAll(PDO::FETCH_UNIQUE|PDO::FETCH_ASSOC);
} catch(Throwable $ex){phDashWarn('cash flow',$ex);$map=[];}
$days=[];$net=0;
for($i=30;$i>=0;$i--){
 $d=date('Y-m-d',strtotime("-$i days"));
 $in=(float)($map[$d]['incoming']??0);$out=(float)($map[$d]['outgoing']??0);
 if($d>=date('Y-m-01')) $net+=$in-$out;
 $days[]=[date('j M',strtotime($d)),$in,$out];
}
if(in_array('cash flow',$phWarnings,true)){$in=$out=$net=null;}
$palette=['#147d68','#efa464','#848ad7','#62b3c6','#dbc856','#c07ca1'];
$parts=[];$sum=0;
foreach($accounts as $i=>$a){
 if($balance<=0||$a['balance']<0){$parts=[];break;}
 $sum+=100*$a['balance']/$balance;$parts[]=$palette[$i%6].' 0 '.$sum.'%';
}
if(is_file(__DIR__.'/../includes/staff.php')) require_once __DIR__.'/../includes/staff.php';
try {
$orderWork = $pdo->query("SELECT status,COUNT(*) AS total FROM orders WHERE status IN ('pending_confirmation','booking')
    GROUP BY status")->fetchAll(PDO::FETCH_KEY_PAIR);
} catch(Throwable $ex){phDashWarn('order alerts',$ex);$orderWork=[];}
try {
$codMismatches = $pdo->query('SELECT order_id FROM v_cod_reconciliation
    WHERE collection_difference<>0 OR settlement_difference<>0 ORDER BY settled_on DESC,order_id DESC LIMIT 5')->fetchAll(PDO::FETCH_COLUMN);
} catch(Throwable $ex){phDashWarn('COD alerts',$ex);$codMismatches=[];}
try {
$owner = function_exists('staff_owner') && staff_owner($pdo);
$importCount = $owner ? (int)$pdo->query('SELECT COUNT(*) FROM website_import_failures WHERE reviewed_at IS NULL')->fetchColumn() : 0;
$telegramCount = $owner ? (int)$pdo->query("SELECT COUNT(*) FROM telegram_updates WHERE reviewed_at IS NULL AND outcome='clarify'")->fetchColumn() : 0;
} catch(Throwable $ex){phDashWarn('staff alerts',$ex);$owner=false;}
try {
$month = date('Y-m');
$stmt = $pdo->prepare(
  "SELECT
     COALESCE(SUM(CASE WHEN type='income' THEN amount END),0) AS income,
     COALESCE(SUM(CASE WHEN type='expense' THEN amount END),0) AS expense
   FROM transactions
   WHERE status='active' AND DATE_FORMAT(txn_date, '%Y-%m') = ?"
);
$stmt->execute([$month]);
$m = $stmt->fetch(PDO::FETCH_ASSOC);

} catch(Throwable $ex){phDashWarn('monthly totals',$ex);$m=['income'=>null,'expense'=>null];}
try {
$partners = $pdo->query(
  "SELECT p.name, p.share_percent,
     COALESCE(SUM(CASE WHEN t.type='capital' THEN t.amount END),0) AS capital,
     COALESCE(SUM(CASE WHEN t.type='withdrawal' THEN t.amount END),0) AS withdrawn
   FROM partners p
   LEFT JOIN transactions t ON t.partner_id = p.id AND t.status = 'active'
   WHERE p.status = 'active'
   GROUP BY p.id, p.name, p.share_percent ORDER BY p.id"
)->fetchAll(PDO::FETCH_ASSOC);
} catch(Throwable $ex){phDashWarn('partner summary',$ex);$partners=[];}
?>
<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Dashboard · PartnerHub</title><link rel="stylesheet" href="bootstrap.min.css"><link rel="stylesheet" href="app.css">
<style>.deskhead,.tools,.line,.kpi span,.legend,.entry,.types{display:flex;align-items:center;gap:10px}
.deskhead,.line{justify-content:space-between}
.deskhead{margin-bottom:21px;flex-wrap:wrap}
.eyebrow{color:#607a74;font-size:13px;font-weight:500}
.solid,.soft,.flow select{border-radius:10px;text-decoration:none;padding:11px 15px;font-size:13px;font-weight:600;white-space:nowrap;transition:.15s;border:1px solid var(--line)}
.solid{background:#106653;color:white;border-color:#106653}
.soft,.flow select{background:white;color:#25423c}
.soft:hover{background:#e8f3ed}.solid:hover{background:#093d34}
.soft svg{width:16px;height:16px;margin-right:5px}
.kpis,.split{display:grid;gap:16px;margin-bottom:17px}
.kpis{grid-template-columns:repeat(4,minmax(0,1fr))}
.split{grid-template-columns:minmax(0,1.85fr) minmax(0,1fr);align-items:stretch}
.tile{background:#fff;border:1px solid var(--line);border-radius:18px;padding:21px;box-shadow:0 3px 8px #163f3704;min-width:0}
.kpi{display:grid;align-content:start;gap:6px;color:var(--ink);text-decoration:none;padding:18px;overflow-wrap:anywhere;transition:.18s}
.kpi:hover{transform:translateY(-2px);box-shadow:0 6px 18px #18493811}
.kpi span{font-size:13px;font-weight:560;letter-spacing:-.15px}
.kpi i,.entry i{display:grid;place-items:center;font:20px Arial;width:32px;height:32px;border-radius:11px;background:#efedfc;color:#6558b3;flex-shrink:0}
.kpi i svg{width:17px}
.kpi strong{font-size:clamp(21px,2.15vw,35px);letter-spacing:-1px;line-height:1.28;font-weight:670}
.desk small{display:block;color:var(--muted);font-size:12px}
.kpi.k0{background:repeating-radial-gradient(ellipse at 123% 143%,#abffae21 0 1px,transparent 2px 12px),linear-gradient(110deg,#073d35,#146b54);color:#fff;border:0}
.k0 i{background:#ffffff21;color:#c5f999}.k0 small{color:#d6eae0}
.k1 i,.entry .up{background:#e1f5ec;color:#078061}.k2 i,.entry .down{background:#fff0e8;color:#cb592f}
.desk h2,dialog h2{font-size:18px;margin:0;letter-spacing:-.55px}
.line a,.desk a.line{font-size:13px;font-weight:600;text-decoration:none}
.flow select{font:12px Arial;padding:8px}
.legend{gap:22px;flex-wrap:wrap;font-size:12px;color:var(--muted);margin-top:12px}
.legend b{margin-left:4px;color:var(--ink)}
.legend i,.account i{display:inline-block;width:9px;height:9px;border-radius:50%;background:#147d68;margin-right:7px}
.legend span+span i,.pair i+i{background:#efa464}
#chart{position:relative;display:flex;height:176px;margin:32px 0 42px 38px}
.guide{position:absolute;left:0;right:0;border-top:1px dashed #dce7e5}
.guide span,.pair span{position:absolute;font-size:11px;color:#65817c;white-space:nowrap}
.guide span{right:102%;top:-9px}
.pair{flex:1;min-width:0;display:flex;align-items:end;justify-content:center;gap:5%;position:relative}
.pair i{width:31%;max-width:19px;background:#147d68;border-radius:5px 5px 1px 1px}
.pair:hover,.pair:focus{background:#1353450a}
.pair span{top:105%}
.pair:hover:after,.pair:focus:after{content:attr(data-tip);position:fixed;left:50%;transform:translateX(-50%);bottom:18px;background:#112f2c;color:white;font-size:13px;border-radius:10px;padding:10px 15px;z-index:8;width:max-content;max-width:95vw}
.noactivity{position:absolute;inset:38% 0 auto;text-align:center;background:white;padding:12px;color:var(--muted)}
.ring{width:146px;aspect-ratio:1;margin:18px auto;border-radius:50%;display:grid;place-items:center}
.ring>div{background:white;width:76%;height:76%;border-radius:50%;display:grid;place-content:center;text-align:center}
.ring strong{font-size:26px;line-height:1.2}
.account{font-size:13px;padding:7px 0;overflow-wrap:anywhere}
.entry,.actions a.line{padding:12px 0;border-bottom:1px solid #eef2f1;font-size:13px;overflow-wrap:anywhere}
.entry strong{margin-left:auto}.entry:last-child,.actions a.line:last-child{border:0}
.actions .tools{margin:18px 0 6px}.actions button{flex:1;padding-inline:5px}
.actions .soft:first-child{background:#eaf7f1;color:#087055;border-color:transparent}
.actions .soft:last-child{background:#fff3ea;color:#ac502f;border-color:transparent}
.empty{margin:28px 0;color:var(--muted)}
dialog{width:min(430px,94vw);padding:24px;border:0;border-radius:20px;color:var(--ink)}
dialog::backdrop{background:#08252085;backdrop-filter:blur(4px)}
dialog .line button{background:#eef4f1;border:0;border-radius:20px;font-size:20px;width:32px}
#quick label{display:block;width:100%;font-weight:600;font-size:13px;margin:14px 0}
#quick input,#quick select{margin-top:5px;accent-color:var(--accent)}
.types label{background:#f1f6f4;border-radius:9px;padding:10px;margin-bottom:0!important}
@media(max-width:1090px){.kpis{grid-template-columns:repeat(2,minmax(0,1fr))}.split{grid-template-columns:minmax(0,1.5fr) minmax(0,1fr)}}
@media(max-width:920px){.split{grid-template-columns:100%}}
@media(max-width:720px){

.navigation[open] nav{top:100%}.deskhead{margin-bottom:16px}.deskhead .tools{flex-wrap:wrap}
.workspace>.container{padding:18px 14px}.tile{padding:15px}.kpi{padding:13px}.kpis,.split{gap:10px;margin-bottom:10px}.kpi span{font-size:12px;gap:6px}.kpi i{width:25px;height:25px;font-size:17px}
.soft,.solid{padding:11px;font-size:12px}.legend{gap:9px}#chart{margin-right:6px}.desk small{font-size:11px}
}

.desk{padding-block:24px}.desk .data-panel{margin-bottom:16px}.desk .monthly{flex-wrap:wrap;margin-bottom:16px}.desk .kpis{margin-bottom:14px}</style>
<body class="workspace">
<?php ob_start();try{require __DIR__.'/../includes/sidebar.php';ob_end_flush();}catch(Throwable $ex){ob_end_clean();phDashWarn('navigation',$ex);echo '<aside class="sidebar"><a class="brand" href="dashboard.php">PartnerHub</a><a class="nav-item" href="transactions.php">Transactions</a><a class="nav-item" href="partners.php">Partners</a><a class="nav-item" href="suppliers.php">Suppliers</a></aside>';} ?>
<main class="container desk">
<?php if($phWarnings): ?><div role="alert" class="alert alert-warning">Unavailable sections: <?=phDashEscape(implode(', ',$phWarnings))?>. Check the server error log before relying on these figures.</div><?php endif ?>
<header class="deskhead"><div><div class="eyebrow"><?=date('l, d F Y')?>  · Welcome, <?=phDashEscape($_SESSION['name'])?></div><h1>Business overview</h1></div>
<div class="tools"><?php if($owner): ?><a class="soft" href="partners.php"><?=phDashIcon('users')?> Partners</a><?php endif ?>
<?php if($edit): ?><button class="solid" onclick="openEntry('income')">＋ New transaction</button><?php endif ?></div></header>
<?php if(isset($_SESSION['posted'])): unset($_SESSION['posted']); ?><div class="alert alert-success py-2" role="status">Transaction saved. Balances updated.</div><?php endif ?>
<?php require __DIR__."/../includes/pulse.php"; ?>
<div class="kpis">
<?php foreach([['Total balance',$balance,'wallet','accounts.php',count($accounts).' accounts'],['Money in today',$in,'in','transactions.php','Cash received'],['Money out today',$out,'out','transactions.php','Cash paid'],['Net cash flow',$net,'activity','transactions.php',date('F').' to date']] as $i=>[$label,$value,$icon,$href,$small]): ?>
<a class="tile kpi k<?=$i?>" href="<?=$href?>"><span><i><?=$icon==='in'||$icon==='out'?'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="'.($icon==='in'?'M19 5 5 19M5 7v12h12':'M5 19 19 5M7 5h12v12').'"></path></svg>':phDashIcon($icon)?></i><?=$label?></span><strong><?=phDashMoney($value)?></strong><small><?=$small?></small></a>
<?php endforeach ?></div>
<div class="line tile monthly"><span>Monthly income <b><?=phDashMoney($m['income'])?></b></span><span>Monthly expenses <b><?=phDashMoney($m['expense'])?></b></span><a href="orders.php">Orders (<?=(int)($orderWork['pending_confirmation']??0)?> pending)</a><a href="inventory.php">Master inventory</a></div>
<div class="split">
<section class="tile flow" <?=in_array("cash flow",$phWarnings,true)?"hidden":""?>>
<div class="line"><h2>Cash flow</h2><select id="range" aria-label="Chart period"><option value="7">Last 7 days</option><option value="14">Last 14 days</option><option value="30">Last 30 days</option></select></div>
<div class="legend"><span><i></i>Money in <b id="incoming"></b></span><span><i></i>Money out <b id="outgoing"></b></span></div>
<div id="chart" aria-label="Daily cash flow"></div>
<small>Includes capital, withdrawals and supplier payments. Transfers are excluded.</small>
</section>
<section class="tile"><div class="line"><h2>Accounts</h2><a href="accounts.php">Manage ↗</a></div>
<div class="ring" style="background:<?=$parts?'conic-gradient('.implode(',',$parts).')':'#e3eae8'?>"><div><strong><?=count($accounts)?></strong><small>Accounts</small></div></div>
<?php foreach($accounts as $i=>$a): ?><div class="line account"><span><i style="background:<?=$palette[$i%6]?>"></i><?=phDashEscape($a['name'])?></span><b><?=phDashMoney($a['balance'])?></b></div><?php endforeach ?>
</section></div>
<div class="split">
<section class="tile"><div class="line"><h2>Recent transactions</h2><a href="transactions.php">View all →</a></div>
<?php if(!$rows): ?><p class="empty">Your ledger is ready. Record a transaction to start the chart.</p><?php endif ?>
<?php foreach($rows as $r): $plus=in_array($r['type'],['income','capital']);$transfer=$r['type']==='transfer';?>
<div class="entry"><i class="<?=$transfer?'neutral':($plus?'up':'down')?>"><?=phDashIcon($transfer?'transfer':($plus?'wallet':'receipt'))?></i><div><b><?=phDashEscape($r['category']?:ucfirst($r['type']))?></b><small><?=phDashEscape($r['account_name'])?> · <?=date('d M',strtotime($r['txn_date']))?></small></div><strong style="color:<?=$plus?'#08755e':'inherit'?>"><?=$transfer?'':($plus?'+':'−')?><?=phDashMoney($r['amount'])?></strong></div>
<?php endforeach ?></section>
<section class="tile actions"><h2>Quick actions</h2>
<?php if($edit): ?><div class="tools"><button class="soft" onclick="openEntry('income')">↙ Income</button><button class="soft" onclick="openEntry('expense')">↗ Expense</button></div>
<a class="line" href="transfers.php">Transfer money <?=phDashIcon('transfer')?></a><?php endif ?>
<a class="line" href="suppliers.php">Supplier dues <b><?=phDashMoney($due)?> ↗</b></a>
<a class="line" href="profit.php">Monthly profit <?=phDashIcon('chart')?></a>
<a class="line" href="partner_money.php">Partner capital <?=phDashIcon('users')?></a></section></div>
  <section class="data-panel mt-3" aria-labelledby="attention-heading">
    <header><h2 id="attention-heading">Needs attention</h2></header>
    <div class="d-flex flex-wrap gap-2 px-3 pb-3">
      <a class="btn btn-outline-secondary" href="orders.php?status=pending_confirmation">Website confirmations (<?= (int)($orderWork['pending_confirmation'] ?? 0) ?>)</a>
      <a class="btn btn-outline-secondary" href="orders.php?status=booking">Bookings to verify (<?= (int)($orderWork['booking'] ?? 0) ?>)</a>
      <?php if ($owner): ?>
        <a class="btn btn-outline-secondary" href="integrations.php#website-imports">Website import failures (<?= $importCount ?>)</a>
        <a class="btn btn-outline-secondary" href="integrations.php#telegram-clarifications">Telegram clarifications (<?= $telegramCount ?>)</a>
      <?php endif; ?>
    </div>
    <?php if ($codMismatches): ?>
      <ul class="mb-0 pb-3"><?php foreach ($codMismatches as $orderId): ?>
        <li><a href="orders.php?order=<?= (int)$orderId ?>#cod-reconciliation">COD mismatch for order #<?= (int)$orderId ?></a></li>
      <?php endforeach; ?></ul>
    <?php endif; ?>
  </section>

    <section class="data-panel">
      <header><h2>Partner positions</h2><a href="partners.php">View partners <?= phDashIcon('arrow') ?></a></header>
      <div class="table-scroll"><table class="table">
        <thead><tr><th scope="col">Partner</th><th scope="col">Share</th><th scope="col">Capital (BDT)</th><th scope="col">Withdrawn (BDT)</th><th scope="col">Net (BDT)</th></tr></thead>
        <tbody>
        <?php if (!$partners): ?><tr><td colspan="5">No active partners yet.</td></tr><?php endif; ?>
        <?php foreach ($partners as $partner): ?>
          <tr>
            <td><?= htmlspecialchars($partner['name']) ?></td>
            <td><?= number_format($partner['share_percent'], 2) ?>%</td>
            <td><?= number_format($partner['capital'], 2) ?></td>
            <td><?= number_format($partner['withdrawn'], 2) ?></td>
            <td><?= number_format($partner['capital'] - $partner['withdrawn'], 2) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
    </section>
</main>
<?php if($edit): ?>
<dialog id="entryModal"><div class="line"><h2>New transaction</h2><button aria-label="Close" onclick="this.closest('dialog').close()">×</button></div>
<?php if($error): ?><div role="alert" class="alert alert-danger"><?=phDashEscape($error)?></div><?php endif ?>
<form method="post" id="quick"><?=csrf_field()?>
<div class="types"><?php foreach(['income','expense'] as $type): ?><label><input type="radio" name="type" value="<?=$type?>" <?=($_POST['type']??'income')===$type?'checked':''?>> <?=ucfirst($type)?></label><?php endforeach ?></div>
<label>Amount (BDT)<input class="form-control" name="amount" min="0.01" step=".01" type="number" required value="<?=phDashEscape($_POST['amount']??'')?>" autofocus></label>
<label>Category<input class="form-control" name="category" list="cats" maxlength="100" value="<?=phDashEscape($_POST['category']??'')?>" placeholder="Sales, advertising, delivery…" required></label>
<datalist id="cats"><?php foreach(['Sales','Retail','Advertising','Delivery','Rent','Packaging','Printing'] as $c): ?><option><?=$c?></option><?php endforeach ?></datalist>
<label>Account<select class="form-select" name="account_id" required><?php foreach($accounts as $a): ?><option value="<?=$a['id']?>" <?=($a['id']==($_POST['account_id']??0))?'selected':''?>><?=phDashEscape($a['name']).' · '.phDashMoney($a['balance'])?></option><?php endforeach ?></select></label>
<label>Date<input class="form-control" name="txn_date" type="date" max="<?=$today?>" value="<?=phDashEscape($_POST['txn_date']??$today)?>" required></label>
<button class="solid w-100" <?=$accounts?'':'disabled'?>>Save transaction</button>
<?php if(!$accounts): ?><a href="accounts.php">Create your first account</a><?php endif ?></form></dialog>
<script>
const modal=document.getElementById('entryModal');
function openEntry(type){document.querySelector('#quick input[value="'+type+'"]').checked=true;modal.showModal()}
document.querySelector('#quick').onsubmit=e=>e.target.querySelector('button').disabled=true;
<?=$error?'modal.showModal();':''?>
</script><?php endif ?>
<script type="application/json" id="days"><?=json_encode($days)?></script><script>
const days=JSON.parse(document.querySelector('#days').textContent);
const range=document.querySelector('#range'), chart=document.querySelector('#chart');
function cashChart(){
 const rows=days.slice(-Number(range.value)),fmt=v=>'৳'+v.toLocaleString('en-IN',{maximumFractionDigits:2});
 ['incoming','outgoing'].forEach((id,i)=>document.getElementById(id).textContent=fmt(rows.reduce((a,r)=>a+r[i+1],0)));
 const max=Math.max(...rows.flatMap(r=>r.slice(1))), unit=10**Math.floor(Math.log10((max||4)/4)),step=Math.ceil((max||4)/4/unit)*unit;
 chart.innerHTML='';
 for(let y=0;y<=4;y++){
 const l=document.createElement('div');l.className='guide';l.style.bottom=y*25+'%';
 l.innerHTML='<span>'+new Intl.NumberFormat('en',{notation:'compact',maximumFractionDigits:1}).format(y*step)+'</span>';chart.append(l)
 }
 rows.forEach(([day,a,b],i)=>{
 const g=document.createElement('div');g.className='pair';g.tabIndex=0;
 g.dataset.tip=day+' · In '+fmt(a)+' / Out '+fmt(b);g.setAttribute('aria-label',g.dataset.tip);
 g.innerHTML='<i style="height:'+a*25/step+'%"></i><i style="height:'+b*25/step+'%"></i><span>'+(i%Math.ceil(rows.length/(chart.clientWidth<360?4:7))===0?day:'')+'</span>';
 chart.append(g)
 })
 if(!max)chart.insertAdjacentHTML('beforeend','<div class="noactivity">No cash activity in this period</div>')
}
range.onchange=cashChart;window.addEventListener('resize',cashChart);cashChart();
</script></body></html>
