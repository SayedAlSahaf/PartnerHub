# PartnerHub rebuild

## Launch a local preview

Use PHP 8.1 or later with PDO MySQL and MySQL 8.0.16 or later. Run the commands from the repository root against a local MySQL instance. Change `3306` if your local server listens on another port.

```powershell
mysql -h 127.0.0.1 -P 3306 -u root -p -e "SELECT VERSION()"
mysql -h 127.0.0.1 -P 3306 -u root -p -e "SOURCE sql/setup.sql"
if (!(Test-Path config/db.php)) { Copy-Item config/db.example.php config/db.php }
$env:PH_DB_HOST = '127.0.0.1'
$env:PH_DB_PORT = '3306'
$env:PH_DB_NAME = 'partnerhub'
$env:PH_DB_USER = 'partnerhub_app'
$env:PH_DB_PASSWORD = Read-Host 'Database app password' -MaskInput
$env:PH_OWNER_EMAIL = 'owner@example.test'
$env:PH_NEW_PASSWORD = Read-Host 'New owner password' -MaskInput
php scripts/create-user.php owner@example.test "HushMan Owner" admin
Remove-Item Env:PH_NEW_PASSWORD
$partnerHubSessions = Join-Path ([IO.Path]::GetTempPath()) 'partnerhub-local-sessions'
New-Item -ItemType Directory -Path $partnerHubSessions -Force | Out-Null
php -d "session.save_path=$partnerHubSessions" -S 127.0.0.1:8080 -t public
```

Before creating the owner, execute a private copy of `sql/privileges.sql` with the app database password. For local PHP in XAMPP, use the full executable path if PHP is absent from PATH. Open [PartnerHub on localhost](http://127.0.0.1:8080/). On an existing installation, set `PH_OWNER_EMAIL` to the email of the existing owner’s admin login.

## Upgrade an existing database

1. Take a database backup including routines, restore it to a separate database, and test the upgrade on that copy. Use a staging PHP configuration pointed at the copy.
2. If the database predates V1, apply `sql/v1.sql` once. If inventory and orders are missing, apply `sql/inventory.sql` and then `sql/orders.sql` as needed. Orders tables predating notes need `ALTER TABLE orders ADD COLUMN note VARCHAR(500) NOT NULL DEFAULT ''`.
3. Apply each file in `sql/migrations/` in numeric order. These migrations add tables and columns and refresh derived views. They leave the original order, invoice, account and inventory movement rows intact.
4. Apply the new column-level grants from `sql/privileges.sql` to the existing application account. Review the deployment’s schema and account names. Deploy PHP and the database changes together. Set owner and integration configuration in the server environment.
5. Compare order counts and parcel IDs, per-SKU balances, supplier dues and account balances before and after migration. If rollback is needed, pause writes and restore the tested backup alongside the matching application version. Apply each numbered migration once and record which files ran.

```powershell
Get-ChildItem sql/migrations/*.sql | Sort-Object Name | ForEach-Object {
  mysql -h 127.0.0.1 -P 3306 -u root -p -D partnerhub_copy -e "SOURCE sql/migrations/$($_.Name)"
  if ($LASTEXITCODE -ne 0) { throw "Migration failed: $($_.Name)" }
}
```

The test fixture starts with a booked website order and historical inventory, supplier and cash figures. The migration preserves those figures. Website orders already in the ready or booking state from the original release may still lack a deduction. They retain their original booking-time deduction so the upgrade does not silently change historical availability or create a negative inventory balance.

## Integration setup

| Integration | Configuration |
| --- | --- |
| Staff email | Set `PH_PUBLIC_URL` to the public HTTPS base URL and `PH_MAIL_FROM` to an approved sender. Configure the PHP mail transport. Invitations expire after 24 hours and resets after 30 minutes. A password link uses a URL fragment, which the browser submits with the new password. |
| Steadfast | Update the existing Apps Script deployment with `scripts/steadfast-bridge.gs` and retain its booking properties. Set `PH_PARCEL_BRIDGE_URL` and `PH_PARCEL_BRIDGE_TOKEN` for PHP. Owner settings test and replace courier credentials through the bridge without reading saved keys back. |
| Storefront intake | Set `PH_WEBSITE_ORDER_TOKEN` to a random secret with at least 32 characters. The storefront server sends authenticated POSTs to `/api/website-orders.php`. Use a stable order reference and unchanged payload for retries. The owner can review validation failures without storing submitted customer details in failure history. |
| Storefront delivery | Set `PH_STOREFRONT_WEBHOOK_URL` and `PH_STOREFRONT_WEBHOOK_SECRET` when the storefront consumer is available. Schedule `php scripts/deliver-storefront.php` on the host to drain the outbox. The integrations screen also supports manual send and retry. |
| Telegram | The existing handler and its deployment configuration were absent from the checked workspaces. The new receiver stays inactive until `PH_TELEGRAM_WEBHOOK_SECRET` is set. Locate and retain the legacy webhook, then arrange server-side forwarding of the finance commands if it already owns the bot webhook. Approve a Telegram sender and map aliases in Integrations. The receiver expects private chat commands such as `income 500 cash` or `expense 120 bkash`. |

Steadfast exposes status lookup by consignment or invoice and a balance endpoint for read-only connection checks. The status lookup confirms delivery state. If Apps Script did not save the consignment ID after a timeout, the operator must reconcile the matching invoice in Steadfast and record the verified parcel ID. The bridge keeps the booking key in its uncertainty state until it is reconciled. [Steadfast’s PHP package documentation](https://github.com/steadfast-it/SteadFast-Laravel-Package#endpoint-coverage)

Outbound webhook requests include `id`, `type`, and `data` in JSON. Verify `X-PartnerHub-Signature` using HMAC-SHA256 over the timestamp from `X-PartnerHub-Timestamp`, a period, and the exact request body. Reject stale timestamps and deduplicate by event ID. For a given SKU or order, apply only newer event IDs so a delayed retry cannot undo a newer snapshot. Inventory events report physical on-hand stock, while order events report the channel-independent order status.

The Telegram receiver validates `X-Telegram-Bot-Api-Secret-Token`, authorizes the current PartnerHub role of the mapped user, and returns a Telegram webhook reply after the transaction commits. Duplicate update IDs return the prior reply without a second transaction. [Telegram Bot API](https://core.telegram.org/bots/api#setwebhook)

## Demo schema

```mermaid
erDiagram
    USERS o|--o{ STAFF_LINKS : resets
    USERS ||--o{ PARTNERS : profiles
    USERS ||--o{ TRANSACTIONS : records
    USERS ||--o{ TELEGRAM_STAFF : authorizes
    TELEGRAM_STAFF ||--o{ TELEGRAM_UPDATES : sends
    TRANSACTIONS o|--o| TELEGRAM_UPDATES : posts
    FINANCIAL_ACCOUNTS ||--o{ TELEGRAM_ALIASES : resolves
    FINANCIAL_ACCOUNTS ||--o{ TRANSACTIONS : contains
    SUPPLIERS ||--o{ PURCHASE_INVOICES : invoices
    PURCHASE_INVOICES ||--o{ PURCHASE_INVOICE_ITEMS : contains
    PURCHASE_INVOICES ||--o{ SUPPLIER_PAYMENTS : receives
    ORDERS ||--|{ ORDER_ITEMS : contains
    INVENTORY_VARIANTS ||--o{ ORDER_ITEMS : matches
    INVENTORY_VARIANTS ||--o{ INVENTORY_MOVEMENTS : tracks
    ORDER_ITEMS ||--o{ ORDER_RETURNS : receives
    ORDERS ||--o| PARCEL_TRACKING : checks
    ORDERS ||--o| COD_SETTLEMENTS : reconciles
```

Orders and supplier invoices record operational activity. Their effects are recorded as inventory movements or as financial transactions. The availability view subtracts unresolved booking holds from physical stock. Finance views derive cash balances and supplier dues from transaction history. COD reconciliation compares the courier statement against the order amount and expected net payout. Finance records the corresponding bank receipt through its existing transactions screen.

InnoDB foreign keys protect relationships. The posting lock serializes stock and finance changes at their normal write entry points. The order channel/reference, movement variant/kind/channel/reference, return request key and Telegram update ID provide database uniqueness. Original SKUs and references keep their existing database collation. Opaque return keys and Telegram aliases use explicit binary comparison.

## Local verification

Run the parser and simulated Apps Script checks with `node --test tests/order-paste.test.js tests/steadfast-bridge.test.js`. The database regression script uses a disposable local schema named `partnerhub_rebuild_*`. Run `php tests/rebuild.php seed` once against the old empty schema, migrate a restored copy, then run `php tests/rebuild.php` against the copy. The verification rolls back its new workflow writes.

The HTTP fixture needs a local PHP server pointed to the migrated fixture, a writable session directory, SMTP at `127.0.0.1:12525`, and matching `PH_TEST_URL`, `PH_TEST_WEBSITE_TOKEN` and `PH_TEST_TELEGRAM_TOKEN` values. Run `node --test tests/rebuild-http.test.js`. The browser script also needs `PH_TEST_BROWSER_DEBUG` pointing to the local CDP address of a dedicated Edge or Chrome test profile. Run `node tests/rebuild-browser.cjs`.

For the HTTP courier and outbound retry test, supply `PH_TEST_TLS_DIR` with a loopback certificate and key named `cert.pem` and `key.pem`. Trust the test certificate through the local PHP `openssl.cafile` setting and point the app at `https://127.0.0.1:18443/bridge` and `https://127.0.0.1:18443/storefront`. Set the test runner’s `PH_TEST_COURIER_TOKEN` and `PH_TEST_OUTBOUND_TOKEN` to match the app’s test credentials. The test server simulates recovery, tracking, a failed delivery and retry.
