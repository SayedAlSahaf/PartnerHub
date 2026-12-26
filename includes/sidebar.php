<?php
require_once __DIR__ . '/staff.php';
$navigation = [
 'Workspace'=>[['dashboard.php','Dashboard','grid'],['transactions.php','Finance','wallet'],['orders.php','Orders','receipt'],['inventory.php','Inventory','grid'],['customers.php','Customers','users'],['partners.php','Partners','users']],
];
$sections = [
 'Finance'=>['transactions.php','accounts.php','transfers.php'],
 'Inventory'=>['inventory.php','suppliers.php'],
 'Partners'=>['partners.php','partner_money.php','profit.php']
];
foreach ($sections as $section=>$pages) if(in_array(basename($_SERVER['SCRIPT_NAME']),$pages,true)){
 $names=['accounts.php'=>'Accounts','transfers.php'=>'Transfers','suppliers.php'=>'Suppliers & dues','partner_money.php'=>'Capital','profit.php'=>'Sales & profit'];
 foreach(array_slice($pages,1) as $page)$navigation[$section][]=[$page,$names[$page],'arrow'];
}
if (staff_owner($pdo)) $navigation['Administration'] = [['staff.php', 'Staff access', 'users'], ['integrations.php', 'Integrations', 'transfer']];
if (!in_array($_SESSION['role'],['admin','finance'],true)) unset($navigation['Workspace'][4]);
$currentPage = basename($_SERVER['SCRIPT_NAME']);
function ui_icon(string $name): string {
    $paths = [
        'grid' => 'M3 3h7v7H3z M14 3h7v7h-7z M3 14h7v7H3z M14 14h7v7h-7z',
        'wallet' => 'M20 8V5H5a2 2 0 0 0 0 4h16v11H5a2 2 0 0 1-2-2V7 M21 12h-6v4h6 M17 14h.01',
        'activity' => 'M3 12h4l3-7 4 14 3-7h4',
        'transfer' => 'M4 8h16m-4-4 4 4-4 4 M20 16H4m4-4-4 4 4 4',
        'receipt' => 'M6 3l3 2 3-2 3 2 3-2v18l-3-2-3 2-3-2-3 2z M9 9h6 M9 13h6',
        'users' => 'M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2 M22 21v-2a4 4 0 0 0-3-4 M13 7a4 4 0 1 1-8 0 4 4 0 0 1 8 0 M16 3a4 4 0 0 1 0 8',
        'chart' => 'M3 3v18h18 M8 16v-4 M13 16V8 M18 16V5',
        'arrow' => 'M4 12h15m-6-6 6 6-6 6',
        'menu' => 'M4 6h16M4 12h16M4 18h16',
    ];
    return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.65" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="' . $paths[$name] . '"/></svg>';
}
?>
<a class="skip-link" href="#workspace-content">Skip to content</a>
<aside class="sidebar">
  <a class="brand" href="dashboard.php"><span class="brand-mark" aria-hidden="true">P</span><span>PartnerHub<small>HushMan workspace</small></span></a>
  <details class="navigation" open>
    <summary><?= ui_icon('menu') ?> Menu</summary>
    <nav aria-label="Workspace">
      <?php foreach ($navigation as $group => $links): ?>
        <p class="nav-group"><?= $group ?></p>
        <?php foreach ($links as [$url, $label, $icon]): ?>
          <a class="nav-item" href="<?= $url ?>" <?= $currentPage === $url ? 'aria-current="page"' : '' ?>><?= ui_icon($icon) ?><?= $label ?></a>
        <?php endforeach; ?>
      <?php endforeach; ?>
    </nav>
  </details>
  <div class="sidebar-footer">
    <div><strong><?= htmlspecialchars($_SESSION['name']) ?></strong><small><?= htmlspecialchars(ucfirst($_SESSION['role'])) ?></small></div>
    <form method="post" action="logout.php"><?= csrf_field() ?><button type="submit">Log out</button></form>
  </div>
</aside>
<script>
  const mobileNav = window.matchMedia('(max-width: 720px)');
  const navigation = document.querySelector('.navigation');
  const setNavigation = () => { navigation.open = !mobileNav.matches; };
  setNavigation();
  mobileNav.addEventListener('change', setNavigation);
  navigation.addEventListener('keydown', event => {
    if (event.key === 'Escape' && mobileNav.matches && navigation.open) {
      navigation.open = false;
      navigation.querySelector('summary').focus();
    }
  });
</script>
<div id="workspace-content" tabindex="-1"></div>

