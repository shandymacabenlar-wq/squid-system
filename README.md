# Squid System — Isle Catch Eatery

An inventory, stock-movement and eatery order management system built with
PHP + MySQL (XAMPP). It tracks fresh catch and kitchen ingredients, records
stock in/out, manages a menu with automatic recipe deduction, and produces
monthly income reports.

## Features

- **Dashboard** — monthly KPI cards, 6-month cash-flow chart, low-stock alerts,
  top dishes and recent transactions.
- **Inventory** — add, edit, adjust and delete items with category filters,
  live search, reorder levels and stock-value totals.
- **Stock-In / Stock-Out** — transaction-safe movements that update stock and
  are recorded in `stock_movements`, with live line totals.
- **Menu & Orders** — create dishes with descriptions, link inventory
  ingredients, see how many servings are possible, and serve orders with
  automatic ingredient deduction (blocks over-serving).
- **Reports** — monthly summary, item breakdown, movement filter, CSV export and
  print-friendly layout. Includes a **Dish Sales Report** that lists every dish
  (even new ones with no sales yet), highlights the **Best Seller** of the month,
  shows each dish's share of sales, and has an **Add New Dish** button so newly
  invented squid dishes appear in the report immediately. Also includes an
  **Inventory Report** showing each inventory item with **Total Expenses** and
  **Total Income** (with totals/net) and a print-ready report header.
- **Activity Log** — audit trail of every inventory, menu and order action.
- **Accounts** — secure login with CSRF protection, hashed passwords, session
  regeneration and a login throttle. The first registered account becomes the
  Manager; later sign-ups are Staff.

## Requirements

- XAMPP (PHP 8.1+ and MySQL/MariaDB)
- PHP extensions: `mysqli`, `mbstring`, `session`

## Setup

1. Start **Apache** and **MySQL** in the XAMPP Control Panel.
2. Open <http://localhost/squid_system/>.
3. The app connects with these defaults (edit `db.php` to change them):

   | Setting  | Value              |
   |----------|--------------------|
   | Host     | `localhost`        |
   | User     | `root`             |
   | Password | *(empty)*          |
   | Database | `squid_system_db`  |

4. **Existing database:** run the migration once to add the enhanced columns:

   ```bash
   php database/migrate.php
   ```

   **Fresh install:** import `database/schema.sql` into MySQL, then run the
   migration (it is idempotent).

5. Sign in with an existing account, or create the first account — it will be
   registered as the store Manager.

## Project structure

```
squid_system/
├── index.php            # Routes to dashboard or login
├── login.php            # Sign in
├── register.php         # Account creation
├── logout.php
├── db.php               # Database + session bootstrap
├── dashboard.php        # KPIs, chart, alerts
├── inventory.php        # Inventory CRUD + stock adjustment
├── stock_in.php         # Record purchases / catch
├── stock_out.php        # Record sales / dispatch
├── menu.php             # Dishes, recipes, order serving
├── reports.php          # Monthly report + CSV export
├── activity.php         # Audit trail
├── action.php           # Legacy redirect shim
├── includes/
│   ├── auth.php         # Login guard
│   ├── functions.php    # Helpers, CSRF, flash messages
│   ├── header.php       # Shared layout (sidebar + top bar)
│   └── footer.php
├── assets/
│   ├── css/app.css      # Design system
│   ├── js/app.js        # UI interactions
│   └── isle.webp
└── database/
    ├── schema.sql       # Full database schema
    └── migrate.php      # Idempotent migration
```

## Security notes

- All SQL uses prepared statements.
- Every state-changing form is protected by a CSRF token.
- Passwords are hashed with `password_hash()`.
- Protected pages redirect guests to the login page.
- `database/` is blocked from direct web access via `.htaccess`.
