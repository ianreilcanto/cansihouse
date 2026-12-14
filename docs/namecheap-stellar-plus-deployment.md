# Namecheap Stellar Plus deployment

This guide is for a new installation of Cansi House 3 on Namecheap Stellar
Plus:

- Customer and staff frontend: `https://www.cansihouse.com`
- Laravel backend: `https://api.cansihouse.com`

First deploy and test using a separate staging site and database. Do not
process real orders or payments until the checks below pass and the restaurant
has approved its operational settings. Substitute your staging domains in
every DNS, environment, build and verification step; use the production
domains shown here only for the production deployment.

## 1. Confirm the hosting plan can run the application

Contact Namecheap support before uploading the application. Ask them:

1. Can the account use PHP 8.3 or later for both the website and SSH/CLI, with
   the Laravel-required extensions, including `pdo_mysql`? Is Composer
   available or installable?
2. Can the document root of `api.cansihouse.com` point directly to the
   Laravel project's `public` directory, while the rest of the project and
   `.env` stay outside all public document roots?
3. Can the frontend and API domains both use HTTPS so the browser can call
   `api.cansihouse.com` directly from `cansihouse.com` / `www.cansihouse.com`?
   The Laravel CORS policy must allow only the exact frontend origins and
   credentials, and the session cookie must be scoped to `.cansihouse.com`.
4. Is MySQL 8.0.16 or later available? If not, what MariaDB version is supplied,
   and can a separate database be used to test all migrations and application
   workflows?

The frontend is configured to call the API subdomain directly in production
using credentialed cross-origin requests. CORS must return the exact allowed
origin and credentials headers; wildcard origins are not valid for credentialed
requests. The API subdomain must serve Laravel's `public` directory, while the
frontend's React fallback remains confined to `public_html`.

Namecheap's published shared-server information lists MariaDB, rather than
the MySQL specified in this project's requirements. MariaDB compatibility has
not been established by the project's SQLite tests. Use the specified MySQL
version, or explicitly validate the actual MariaDB version, constraints,
transactions and complete workflows on staging before considering production.
Do not treat a successful migration alone as proof of compatibility.

Namecheap references: [shared hosting software](https://www.namecheap.com/support/knowledgebase/article.aspx/129/22/what-version-of-the-software-is-used-on-your-servers/),
[domain management](https://www.namecheap.com/support/knowledgebase/article.aspx/10125/29/how-to-manage-domains-in-cpanel/),
[shared hosting setup](https://www.namecheap.com/support/knowledgebase/article.aspx/177/27/shared-hosting-getting-started/),
[SSH access](https://www.namecheap.com/support/knowledgebase/article.aspx/10040/2210/how-to-enable-ssh-shell-in-cpanel/),
and [Composer](https://www.namecheap.com/support/knowledgebase/article.aspx/9977/29/how-to-install-composer-on-shared-servers/).

## 2. DNS, domains and HTTPS

1. In the DNS provider for `cansihouse.com`, point `www` and `api` to the
   hosting account using the records Namecheap supplies. Avoid conflicting
   records and do not change unrelated website or email records.
2. In cPanel **Domains**, configure the frontend domain and the API subdomain.
   The frontend document root holds only the built React files. Set the API
   document root to the backend's `public` directory. If `www` is an alias of
   the main domain, inspect the existing document root first; do not overwrite
   an existing site unintentionally.
3. Use cPanel's Namecheap SSL tools to issue and install certificates covering
   both names. Verify both use HTTPS without certificate errors. Enable HTTPS
   redirects as appropriate without redirecting proxied API requests to a
   different browser origin.
4. Ask support to configure the routing described in step 1. The browser
   should remain on `www.cansihouse.com` for API requests. Do not expose a
   public forward proxy.

The backend currently does not configure trusted proxy addresses explicitly.
If TLS is terminated by a proxy, configure Laravel to trust only the actual
trusted proxy addresses and forwarded headers, after confirming them with
Namecheap. Do not trust arbitrary forwarded headers from the internet. This
matters for HTTPS detection and secure customer cookies.

## 3. Create the database

In cPanel **MySQL Databases** or **Database Wizard**, create a database and a
dedicated database user with a strong password. Assign the user the necessary
database privileges. cPanel may prefix the database and username; record the
full names and the database host shown by Namecheap.

Use a fresh, separate staging database first. For an existing installation,
back up the database and verify the backup before migrations. MySQL-family
schema changes may not roll back automatically after a failed migration;
stop and investigate before retrying.

## 4. Upload and configure Laravel

1. Enable SSH in cPanel if needed. Connect using Namecheap's supplied server,
   username and port. Select PHP 8.3 or later in **Select PHP Version**, and
   verify `php -v` over SSH as well. If the CLI uses a different version, ask
   support for its correct PHP executable.
2. Upload the contents of the project's `backend` directory to a private
   directory in the account, for example `~/ros-pos-backend`. Do not upload
   the local `.env`, local `vendor`, test data or local credentials. Include
   `composer.lock`, `artisan`, and the `public/.htaccess` file. Show hidden
   files in cPanel File Manager where needed.
3. Confirm that the API document root is exactly that backend's `public`
   directory. Never expose the backend root, `.env`, `storage`, `vendor` or
   database files through a website document root.
4. In SSH, change into the uploaded backend directory and install production
   dependencies:

   ```sh
   cd ~/ros-pos-backend
   php -v
   composer install --no-dev --optimize-autoloader
   ```

   Use Namecheap's Composer instructions if the command is not available.
   Resolve missing PHP extensions or dependency errors before continuing.
5. For a **new installation only**, copy `.env.example` to `.env` in the
   backend directory and edit it privately. Set at least:

   ```dotenv
   APP_NAME="Cansi House 3"
   APP_ENV=production
   APP_DEBUG=false
   APP_URL=https://api.cansihouse.com
   ORDERING_ENABLED=false

   DB_CONNECTION=mysql
   DB_HOST=localhost
   DB_PORT=3306
   DB_DATABASE=replace_with_full_cpanel_database_name
   DB_USERNAME=replace_with_full_cpanel_database_user
   DB_PASSWORD=replace_with_private_password

   SESSION_DRIVER=database
   SESSION_DOMAIN=.cansihouse.com
   SESSION_SECURE_COOKIE=true
   SESSION_SAME_SITE=lax
   SANCTUM_STATEFUL_DOMAINS=cansihouse.com,www.cansihouse.com
   CORS_ALLOWED_ORIGINS=https://cansihouse.com,https://www.cansihouse.com
   ```

   Use the host and port supplied by Namecheap if different. Use dotenv
   quoting when necessary for the password; never publish or share the file.
   Keep the other appropriate values from `.env.example`. The database-backed
   session and cache tables are created by the migrations.
6. For a **new installation only**, generate the key and initialize the empty
   database:

   ```sh
   php artisan key:generate
   php artisan migrate --force
   php artisan db:seed --force
   php artisan app:create-admin
   php artisan config:cache
   ```

   Create the admin interactively with a unique email and a strong password.
   Keep a secure backup of `APP_KEY`: never regenerate it on an existing
   installation, because existing encrypted data and sessions depend on it.
   Preserve the production `.env` when uploading updates.
7. Ensure the hosting account's PHP process can write to Laravel's `storage`
   and `bootstrap/cache` directories. Use the least permissions necessary;
   do not make directories world-writable as a troubleshooting shortcut.

The normal seeder sets the restaurant timezone to `Asia/Manila` for a new
database and creates roles, permissions and Cash. It does not create staff,
tables, printers or menu items. The optional sample-menu import requires owner
approval and an empty catalog; see the [project setup guide](../README.md).

## 5. Build and upload React

On the Windows development computer, open PowerShell:

```powershell
Set-Location 'D:\Projects\ros-pos\frontend'
$env:VITE_CUSTOMER_ORIGIN = 'https://www.cansihouse.com'
$env:VITE_API_BASE_URL = 'https://api.cansihouse.com'
npm.cmd ci
npm.cmd run build
```

Use a Node version supported by the installed Vite release. The generated
`dist` directory contains the production build. Upload its **contents**, not
the containing directory, to the frontend document root. This is a static
site; do not run the Vite development server in production. Vite environment
variables are baked in at build time and must never contain secrets.

For browser refreshes on React routes such as `/server`, configure a fallback
to `index.html` for paths that do not match an existing file or directory.
The fallback applies only to the frontend domain. API and Sanctum requests go
directly to `api.cansihouse.com` and never pass through the React fallback.

## 6. Verify staging before going live

1. Confirm both HTTPS certificates and open
   `https://api.cansihouse.com/up`. This health check confirms Laravel boots,
   not that its database works.
2. Open `https://www.cansihouse.com` and refresh a frontend route. In browser
   developer tools, confirm `/sanctum/csrf-cookie` and `/api/...` requests go
   directly to `api.cansihouse.com`, return credentialed CORS headers for the
   exact frontend origin, and set cookies for `.cansihouse.com`.
3. Sign in, refresh, sign out and sign in again. Confirm protected API requests
   reject unauthenticated users. Check for 419/CSRF errors, cookie or
   `Set-Cookie` domain problems, redirects and mixed-content errors. Verify
   session and customer cookies are secure under HTTPS.
4. On staging only, set `ORDERING_ENABLED=true` and run
   `php artisan config:cache`. Create a table and issue its QR. Scan it on a phone, place an
   order, verify and route it, advance each relevant station, serve it, request
   bill-out and record a test cash payment. Confirm totals, completed
   transactions and table reset. Use test data and no real money.
5. Confirm the database constraints and transactions behave correctly,
   including duplicate submissions, concurrent updates and the complete cash
   workflow. Restore and test a backup. Review HTTPS, error logs, permissions,
   admin access and sensitive-file protection with the hosting provider.
6. Review restaurant settings, menu, pricing, staff permissions and station
   coverage. After approval, set `ORDERING_ENABLED=true` and run
   `php artisan config:cache` on the server. Re-test access and ordering.

Previously issued QR codes retain their original frontend address. Reissuing a
QR invalidates the old code and its customer access. Coordinate replacement
with staff only after the new site is tested.

## 7. Later updates and limitations

For each release, back up and verify the database, private configuration and
application files; test the update on staging; then deploy the backend and
frontend. Preserve `.env` and `APP_KEY`. Install locked backend dependencies,
apply reviewed migrations with `php artisan migrate --force`, run
`php artisan db:seed --force` when the release requires new permissions, and
rebuild the configuration cache. Rebuild and upload the frontend when its
code or `VITE_CUSTOMER_ORIGIN` changes. Verify the workflows again. Plan
rollback and downtime in advance; restoring code alone does not undo a database
migration.

Physical printing, printer retries, GCash and refunds are not implemented.
Print records do not mean a receipt or ticket physically printed. Arrange
manual operational procedures and confirm outstanding business rules before
production. Do not assume a queue worker or browser print dialog supplies the
missing printer integration.

For troubleshooting, inspect private Laravel logs and cPanel logs without
exposing them publicly or sharing credentials, QR tokens or customer data.
Keep `APP_DEBUG=false` in production.
