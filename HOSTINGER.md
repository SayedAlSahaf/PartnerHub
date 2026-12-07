# Deploy PartnerHub and HushMan on Hostinger Web Hosting

## 1. Push the release branch

From the PartnerHub checkout containing the Telegram commits:

```powershell
git push -u origin telegram-accounting
```

Complete GitHub authentication in your browser if Git Credential Manager prompts. Confirm the branch is visible in GitHub before opening hPanel.

## 2. Deploy to a separate website

In Hostinger, set up a separate PHP website at a subdomain such as `accounts.example.com`. Enable HTTPS. From that site's **Manage → Git** screen, connect GitHub, select **SayedAlSahaf/PartnerHub**, choose **telegram-accounting**, and deploy the entire repository into the new site's document root. Hostinger's **Root directory** selects a destination, so keep the repository's internal `public/` directory intact. Use PHP 8.2 or newer with PDO MySQL, cURL and mbstring enabled.

Check that `https://accounts.example.com/config/db.example.php`, `https://accounts.example.com/sql/schema.sql`, and `https://accounts.example.com/.git/config` return 403 or 404 before continuing. The repository's root .htaccess restricts HTTP requests to the public directory. The app login is at `/public/login.php`.

## 3. Create a fresh hosted database

In the new site's hPanel, create a MySQL database and database user. Note the full prefixed names and the MySQL host hPanel shows. Import these files into the **new database**, one at a time and in order, via phpMyAdmin.

1. `sql/schema.sql`
2. `sql/v1.sql`
3. `sql/inventory.sql`
4. `sql/orders.sql`
5. `sql/telegram.sql`

Stop if any import fails. `sql/setup.sql` and `sql/privileges.sql` are for server-admin installs. The database user assigned in hPanel already gets access to the selected hosted database.

Create `config/db.php` using `config/db.example.php`. Replace the host, database name, username and password with the hPanel values. For example, create private PHP files in your hosting home directory, outside each site's document root, and load them from the ignored `config/db.php` and `config/telegram.php` files:

```php
<?php
require '/home/YOUR_HOSTINGER_USER/partnerhub-db.php';
```

Keep the PDO initialization in the private database file. Keep passwords, tokens and database exports out of GitHub.

Use Hostinger SSH, from the deployed checkout, to create the first admin. Use an email you control and a unique password:

```bash
read -r -s -p 'New PartnerHub admin password: ' PH_NEW_PASSWORD
echo
export PH_NEW_PASSWORD
php scripts/create-user.php you@example.com 'Sayed' admin
unset PH_NEW_PASSWORD
```

Sign in at `/public/login.php`, confirm that the dashboard and transactions pages load, and add the accounts needed for a test. This is a fresh database. The XAMPP database used with the existing HushMan group has a different transaction-category schema, so migrate its records with a mapping and balance reconciliation before switching business data to the hosted database. Do not import the older schema on top of this one.

## 4. Connect Telegram over HTTPS

Start with a separate Telegram test bot and group. In the private Telegram configuration file use `config/telegram.example.php` as the template. Use the test bot's token, bot username, group ID, Telegram sender IDs and the new PartnerHub admin's actual ID. Generate a random webhook secret on the host using `php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'`. Set `PH_TELEGRAM_WEBHOOK_SECRET` to that value.

Run this from the deployed checkout over SSH:

```bash
php scripts/register-telegram-webhook.php https://accounts.example.com/public/api/telegram.php
```

Send a group message such as `/entry@YourTestBot 1 taka received in Cash for a new sale` after adding the account. Check the draft, approve it in the test database, and confirm exactly one transaction appears. Repeat with a funded expense or transfer and compare account balances. To cut over the real bot, first migrate and reconcile data, then stop its Windows scheduled task and register the live webhook with the real bot's configuration. One Telegram bot can use either polling or a webhook at a time.
