# PartnerHub V1

PartnerHub gives HushMan partners a shared view of account balances, supplier dues, and monthly profit in BDT. This V1 continues the original PHP project and applies the additional SQL objects as a migration.

## Run on Windows

Use PHP 8.1+ with PDO MySQL and MySQL 8.0.16+ with the classic MySQL command-line client. The Bootstrap stylesheet uses a CDN. From the project root, run the following PowerShell commands. Add PHP and MySQL to PATH, or substitute their full executable paths.

```powershell
mysql -u root -p -e "SOURCE sql/setup.sql"
Copy-Item config/db.example.php config/db.php
```

The setup script is for a new database. For an existing PartnerHub database, back it up and test on a copy first, then apply **only** `sql/v1.sql` once using `mysql -u root -p -D partnerhub -e "SOURCE sql/v1.sql"`. Existing invoices retain their previous totals and payment history. Invoice item details are captured on new invoices.

Set a unique password in a private copy of `sql/privileges.sql` and execute that copy as the setup user. Do not commit the private copy. If your local client maps TCP connections to a different host, create the app account for the matching local host.

```powershell
$env:PH_DB_HOST = '127.0.0.1'
$env:PH_DB_PORT = '3306'
$env:PH_DB_NAME = 'partnerhub'
$env:PH_DB_USER = 'partnerhub_app'
$env:PH_DB_PASSWORD = Read-Host 'Database app password' -MaskInput
$env:PH_NEW_PASSWORD = Read-Host 'New admin password (12+ characters)' -MaskInput
php scripts/create-user.php admin@example.test "HushMan Admin" admin
Remove-Item Env:PH_NEW_PASSWORD
php -S 127.0.0.1:8080 -t public
```

Open **http://127.0.0.1:8080/** and sign in as the new admin. The server command exposes only the `public` directory. To use Apache, configure its document root to the same directory.

For demo data, **replace the create-user step** with the following on an empty test database. This creates the demo admin, finance user, three 30% partners, and four accounts. The account passwords are the demo password you supply.

```powershell
$env:PH_DEMO = '1'
php scripts/seed-demo.php
Remove-Item Env:PH_DEMO
```

## Lab demonstration

1. Add BDT 5,000 income and BDT 2,000 expense to the demo Cash account. Transfer BDT 3,000 to Bank. Cash should show BDT 10,000, Bank BDT 3,000, and combined cash BDT 13,000.
2. Add a supplier and create an invoice with 100 pieces at BDT 200. Pay BDT 5,000 from Cash. Check BDT 15,000 outstanding, payment history, and the unchanged monthly operating expense. Try an overpayment and check that it saves no records.
3. In a past month, record sales and COGS totaling BDT 30,000 net profit after any operating expenses for that month. Finalize as admin. Confirm BDT 9,000 for each partner and BDT 3,000 reserve. Record a BDT 2,000 payout and check BDT 7,000 remains unpaid for that partner.
4. Run `mysql -u root -p -D partnerhub -e "SOURCE sql/queries.sql"` to show the query results and the function. Capture genuine screenshots and explain the payment procedure and its rollback.
5. The profit page supports browser printing or Save as PDF. V1 recognizes delivered sales and COGS from manually entered summaries. Cash income represents cash receipts and is displayed separately. Profit distributions use current share settings when closing and save those percentages with the closing. Any undistributed amount, including rounding to two decimal places, goes to the reserve.

## Bring V1 into your GitHub repository

Open your existing local Git clone and run `git switch -c partnerhub-v1`. Extract this package into a separate folder, then copy its files into the clone root while keeping the clone's existing `.git` directory. Check `git status` and review `git diff`, especially if GitHub has commits newer than the supplied ZIP. Run the app locally before committing.

```powershell
git add .
git commit -m "Complete PartnerHub V1 workflows and database"
git push -u origin partnerhub-v1
```

Open a pull request on GitHub to review and merge. Keep `config/db.php`, passwords, and database exports with real financial data outside the commit.

## Database relationships

The base schema has nine tables. The migration adds invoice items, monthly closings, profit allocations, payout links, and a singleton posting lock. The lock serializes application writers while they check balances and post changes. Source and destination account foreign keys model transfers. Supplier payments link invoices to cash transactions. Month and partner foreign keys identify an entitlement, and payouts connect an entitlement to a cash withdrawal. The views derive account balances, supplier dues, and unpaid entitlements from these records.

## Master inventory

For a database already upgraded to V1, apply the stock migration once from the project root.
On the local test MariaDB instance, port 3307 is used.

```powershell
mysql -h 127.0.0.1 -P 3307 -u root -p -D partnerhub_v1_test -e "SOURCE sql/inventory.sql"
```

- Add a unique SKU per product, colour, and size. Use the physical opening count at cutover and align SKU codes with the website.
- Record website, offline, and social sales by SKU and order reference. A matching return records restockable units. One return per original order reference and SKU is supported.
- Enter supplier invoices with one line per SKU. Receive a whole invoice line only after all units arrive. Historical invoices used in opening counts should not be received again.
- Inventory movements track units. Existing cash and sales-summary screens still record financial activity.
- The Next.js storefront currently requires manual sale entry in PartnerHub. Live sync requires its checkout, cancellation/return handlers, and SKU model to be reviewed together so both systems use the same stock authority.

## Orders and parcel booking

Apply sql/orders.sql after sql/inventory.sql for existing installations. Grant the application database account UPDATE on the four orders columns listed in sql/privileges.sql.

- Social or offline: save the order, then book the parcel or record its existing Steadfast parcel ID.
- Website: import the order, confirm it in PartnerHub, then book the parcel.
- While booking is in progress, units are held against available stock. On verified booking, the parcel ID and stock movements are saved in one database transaction.
- For an uncertain courier response, reconcile the existing parcel before releasing the hold or rebooking. Use the PartnerHub order number when searching the courier.
- PHP expects an HTTPS bridge URL in PH_PARCEL_BRIDGE_URL and a shared secret of at least 32 characters in PH_PARCEL_BRIDGE_TOKEN. The bridge must validate the JSON token and deduplicate by booking_key, including after a timeout. Request fields are token, booking_key, invoice, recipient_name, recipient_phone, recipient_address and cod_amount. Return JSON with ok=true, the same booking_key and a string parcel_id after Steadfast confirms it. Keep the secret and courier keys in server-side configuration.
- Website intake is POST /api/website-orders.php with Authorization: Bearer set to PH_WEBSITE_ORDER_TOKEN (at least 32 characters). Send JSON with reference, customer_name, phone, address, cod_amount (decimal string), and items (an array of sku and quantity objects). Reposting the same reference and payload returns the existing order. Storefront calls belong on the Next.js server. Use HTTPS when deployed.

### Steadfast Apps Script bridge

Deploy scripts/steadfast-bridge.gs as a separate Apps Script web app. In its Script Properties set PH_PARCEL_BRIDGE_TOKEN, STEADFAST_API_KEY, STEADFAST_SECRET_KEY and STEADFAST_API_URL (the create-order endpoint already used by the existing app). Use a fresh random token of at least 32 characters. The PartnerHub PHP process uses the deployment's /exec URL as PH_PARCEL_BRIDGE_URL and the same PH_PARCEL_BRIDGE_TOKEN. Never put secrets in source control. Use a separate deployment and token for each PartnerHub environment.

The bridge sends name, phone, address and COD to Steadfast. The courier invoice follows PH-ORDER-<id>. A confirmed consignment ID is saved by PartnerHub with the stock deduction. The bridge does not post to Sales Entry, Sales Line Items, Offline Sales, or ledger sheets. Orders booked in PartnerHub should not be booked again through the legacy UI.

If PHP times out, use Recover booked parcel. That action looks up a previously stored consignment without sending another booking. If the result is still uncertain, look up the invoice in Steadfast and record its parcel ID in PartnerHub. Only after confirming no parcel was created and no booking is still running can an administrator clear that invoice's partnerhub:booking:<invoice> script property and release the hold before rebooking.

Existing installs that already have the orders table need the order notes column once:
ALTER TABLE orders ADD COLUMN note VARCHAR(500) NOT NULL DEFAULT '';

On Orders, paste the customer message, choose Parse order, and review the populated fields. The form suggests a SKU only when it finds one matching inventory variant. Add or remove item rows as needed before saving. Invoice number is optional.

## Telegram group accounting

For Hostinger Web Hosting, follow [the Hostinger deployment guide](HOSTINGER.md).

Import sql/telegram.sql in the demo PartnerHub database. For a restricted application user, apply the Telegram grant in sql/privileges.sql with your database and user names. Copy config/db.example.php to config/db.php if needed and use your existing database settings.

Create a bot with @BotFather and add it to your private group as a regular member with Privacy Mode enabled. Send /setup@YourBotUsername from each group member, then run the ID command from the checkout in PowerShell 7.

```powershell
$env:PH_TELEGRAM_TOKEN = Read-Host 'Bot token' -MaskInput
& C:/xampp/php/php.exe scripts/telegram-worker.php --ids
```

Set the actual IDs below. The values on the right of the approver map are PartnerHub user IDs from the users table.

```powershell
$env:PH_TELEGRAM_USERNAME = 'YourBotUsername'
$env:PH_TELEGRAM_CHAT_ID = '-1001234567890'
$env:PH_TELEGRAM_SUBMITTERS = '111111111,222222222'
$env:PH_TELEGRAM_APPROVERS = '{"333333333":1,"444444444":2}'
& C:/xampp/php/php.exe scripts/telegram-worker.php
```

The worker uses long polling and requires outbound HTTPS, cURL, mbstring, and PDO MySQL. It stays online while the process runs. Use a dedicated bot with no active webhook.

- `/expense@YourBotUsername 2k bKash | shop rent`
- `/sale@YourBotUsername ৩ হাজার Cash | counter sale`
- `/transfer@YourBotUsername 5k bKash | Bank`

Use the exact account name if a type matches several accounts. Commands use today's date in Dhaka. Use /sale for new sales income. To fix a draft, cancel it and send a new one. Approving twice returns the existing transaction reference. Separate messages for the same payment require manual review.
