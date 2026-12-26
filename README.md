# PartnerHub × HushMan Office V3
CSE 384.9 | TASKMATE | Local demonstration build

## Windows
Use a fresh folder. Install MySQL Community 8.0.16+ on 127.0.0.1 port 3306, PHP 8.1+ with PDO MySQL on PATH or C:\xampp\php\php.exe, and Windows PowerShell with local scripts permitted. Leave XAMPP's bundled database stopped. Run START.cmd in the project root. Enter the local MySQL root password once, then choose a demo password of at least 12 characters. Open http://127.0.0.1:8091/login.php and sign in as admin@example.test. Keep the window open. Relaunch with START.cmd. The new database is taskmate. The installer refuses an existing database or taskmate_app account. DDL is not atomic. If interrupted, inspect any partially created objects before attempting a fresh installation.

If local scripts are restricted, run these lines in PowerShell from the extracted folder with PHP on PATH. The environment variables last for this window.
```
$env:PH_OWNER_EMAIL='admin@example.test'
$env:PH_BASE_URL='http://127.0.0.1:8091'
$env:PH_DB_NAME='taskmate'
$env:PH_DB_USER='taskmate_app'
if (!(Test-Path config/local.key)) {
 $env:PH_INSTALL_PASSWORD=[System.Net.NetworkCredential]::new('local',(Read-Host 'MySQL root password' -AsSecureString)).Password
 $env:PH_NEW_PASSWORD=[System.Net.NetworkCredential]::new('local',(Read-Host 'New demo password 12+ characters' -AsSecureString)).Password
 php scripts/local.php install
 $status=$LASTEXITCODE
 Remove-Item Env:PH_INSTALL_PASSWORD,Env:PH_NEW_PASSWORD
 if ($status -ne 0) { throw 'Installation stopped' }
}
$env:PH_DB_PASSWORD=(Get-Content config/local.key -Raw).Trim()
php -S 127.0.0.1:8091 -t public
```
Never publish config/local.key or upload a seeded demo. Demo accounts share the chosen password. Only public/ belongs under the web root. sql/install.sql is the equivalent schema for inspection in MySQL Workbench. Do not import it before the launcher. No live data is migrated. The legacy documents describe the earlier source only.

## Presentation in five parts
Run sql/Showcase.sql in Workbench between steps. Each member should implement or verify their own module and record their actual work.
1. Finance. Show opening Cash BDT 10,000, dashboard and cash flow. Set a monthly parcel goal as owner.
2. Orders. Open WEB-101. Confirm the website order and record an existing parcel ID DEMO-101 locally. Do not request a real booking.
3. Inventory. Compare SAGA-C-XL before and after confirmation, 10 to 9. Recording the parcel must not deduct a second unit. Open Inventory then Suppliers & dues to show purchasing.
4. Customers. Create a second social order with the sample below. Review all details and select SKU if necessary. Save without booking it. Search 01700000000 in Customers, open the profile and export Excel. Two orders share one mobile. An invalid mobile gets a separate record. People sharing a mobile can be grouped together.
5. Partners. Return to WEB-101. Record statement DEMO-S1 with today's date, collected 1200, fees 80, settled 1120. Choose Cash and Post to Finance once. Cash becomes 11,120. Avoid posting manually as well. Partner positions are under Partners then Sales & profit. Sales summaries and monthly closing are separate steps. For an illustrative 1,200 sale with 800 cost and 80 fee, profit is 320. Three 30% shares give 96 each, retaining 32. The sample query does not close the month.

Sample message
```
Name: Sample Buyer
Phone: 01700000000
Address: Demo Road, Dhaka
Sagaland Coffee XL
Total: 1200
```

## External services
Disabled until configured. Use separate test credentials, HTTPS and unique random secrets. PH_BASE_URL and PH_PUBLIC_URL must point at the served public directory. PH_OWNER_EMAIL controls Staff access. Use private invitation links or configure PH_SMTP_USER and PH_SMTP_PASSWORD. Website intake uses public/api/website-orders.php with PH_WEBSITE_ORDER_TOKEN. An actual website must send the order payload. See docs/legacy-partnerhub.md for the original API contract.
Steadfast booking uses scripts/steadfast-bridge.gs with PH_PARCEL_BRIDGE_URL and PH_PARCEL_BRIDGE_TOKEN. Use a separate bridge and courier test space to avoid old invoice collisions. Optional callback /api/office.php checks Authorization Bearer PH_HOOK_TOKEN (32+ characters) and expects matching consignment_id and, when supplied, invoice PH-ORDER-ID. It updates tracking only. For Google Sheets, bind scripts/office-sync.gs to a private sheet. Set script properties PH_BASE_URL and PH_SHEET_TOKEN matching the server's separate 32+ character token. Run syncOffice to refresh PartnerHub orders columns A–H. This is a snapshot, not a full database backup.
The PHP app uses PartnerHub roles, invites and financial records. Office V3's separate login store, moderator dashboard, archives and recovery codes are not imported. The demo does not use live credentials or replace either production app.
