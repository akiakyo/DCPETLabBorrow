# DCPET LabBorrow — Lab Equipment Borrowing & Inventory System

A database-driven web app for the DCPET laboratories. Students and faculty request lab equipment online. Lab staff approve, release and receive the items. The Super Admin manages accounts and reviews the activity log. Every screen reads from and writes to a MySQL database.

**Stack:** PHP 8 (PDO) · MySQL/MariaDB via XAMPP · HTML, CSS, a little vanilla JavaScript

## Setup (XAMPP)

1. Copy this folder into `C:\xampp\htdocs\` and name it `labborrow`.
2. In the XAMPP Control Panel, start **Apache** and **MySQL**.
3. Open http://localhost/phpmyadmin, go to **Import**, choose `database/labborrow_db.sql` and click **Import**. This creates the `labborrow_db` database with demo records.
4. Open http://localhost/labborrow.

If your MySQL root account has a password, set it in `includes/config.php`.

Already imported an older copy? Import `database/labborrow_db.sql` again. It drops and recreates `labborrow_db` with the new tables and demo records.

## Demo accounts

All demo accounts use the password `password123`.

| Role | Sign in with |
|---|---|
| Super Admin | `superadmin@school.edu.ph` |
| Admin (Lab Staff) | `admin@school.edu.ph` |
| User (Student) | `asantos@school.edu.ph` or ID `2023-00142` |
| User (Faculty) | `lramos@school.edu.ph` or ID `F-0031` |

## Roles and permissions

| Feature | Super Admin | Admin (Lab Staff) | User (Student/Faculty) |
|---|---|---|---|
| Dashboard | All records | All records | Own requests only |
| View and search equipment | ✓ | ✓ | ✓ |
| Add and edit equipment | ✓ | ✓ | — |
| Delete equipment | ✓ | — | — |
| View and search borrow requests | All | All | Own only |
| Create a borrow request | For any borrower | For any borrower | For themselves |
| Edit a borrow request | Any open request | Any open request | Own, while Pending |
| Approve, reject, release, return | ✓ | ✓ | — |
| Delete a borrow request | ✓ | ✓ | Own, while Pending (cancel) |
| Manage accounts and roles | ✓ | — | — |
| Activity log | ✓ | — | — |

All the rules live in one place, the `PERMISSIONS` map in `includes/auth.php`. Every page and action checks them on the server, so hiding a menu item is never the only protection. Opening a blocked page by URL shows **Access denied** (HTTP 403) and writes the attempt to the activity log.

## CRUD by module

| Module | Create | Read / Search | Update | Delete |
|---|---|---|---|---|
| Borrow requests (`requests.php`) | New Request form | List with search, filters, sort, pages; details page | Edit form; status changes (approve → release → return, or reject) | Delete / Cancel |
| Equipment (`equipment.php`) | Add Equipment | List with search, category and availability filters | Edit form | Delete (blocked if the item has request history) |
| Accounts (`users.php`, `register.php`, `account.php`) | Sign-up page; New Account (Super Admin) | List with search, role and status filters | Edit account, change role, deactivate, reset password; My Account | Delete (blocked if the user has request history) |
| Activity log (`activity.php`) | Written on every change | Search and filter | — | — |

## Finals: the 10 selected requirements

The group picked 10 of the 30 additional requirements in Sections A and B (aky, 2026-12-11). Each one was built for how the labs actually lend equipment.

| # | Requirement | Where | How to check it |
|---|---|---|---|
| 1 | Dashboard with Data Analytics | `dashboard.php`, `includes/analytics.php` | Requests per month, most-borrowed items and units in use by category, all read from MySQL. Approve a request, reload, and the numbers move. **Show as table** lists the chart values. |
| 3 | User Profile Management | `account.php`, `includes/uploads.php` | Upload a JPG, PNG or WebP photo (up to 2 MB, checked by content, not by file name). Change your name, email or password, then reopen the page. |
| 6 | Notification System | `notifications.php`, `includes/notifications.php` | A new request notifies every staff account. Approve, reject, release and return each notify the borrower. Borrowers also get due-soon and overdue reminders, each sent only once. The bell shows the unread count. |
| 7 | Report Generation | `reports.php` | Borrowing report by borrow-date range, status and category. The totals are counted from the same rows shown. |
| 8 | PDF Export and Printing | `reports.php?format=print`, `css/app/report-print.css` | **Print or Save as PDF** opens a print layout with title, selection, summary, rows, totals and units by item. |
| 9 | Excel/CSV Export | `reports.php?format=csv`, `equipment.php?action=export` | Downloads exactly the rows in the current selection. Excel opens it directly. |
| 10 | Excel/CSV Import | `equipment.php?action=import` | Bulk-add equipment. Valid rows are saved; rejected rows are listed by line number with the reason (missing name, bad units, duplicate). A sample file is on the page. |
| 14 | Audit Trail | `audit_changes` table, `includes/audit.php` | Edit a request, item, account or setting. Its **History** shows who changed which field, when, and the old and new values. The Activity Log shows the same. |
| 15 | Archive and Restore | `equipment.php`, `users.php` | The Super Admin archives an item or account. It leaves the active list (archived accounts can't sign in), shows under **Archived**, and **Restore** brings it back unchanged. Records with open requests can't be archived. |
| 19 | System Settings and Configuration | `settings.php`, `settings` table | The Super Admin sets the longest loan, the due-soon reminder days and the most units per request. Example: set the most units to 1, try to request 2, then set it back to 10. |

The other requirements the system already meets (for example password hashing, prepared statements, access control, duplicate prevention and transaction integrity) are described under "How the app uses the database" below.

## Search

Search runs on the server as SQL `LIKE` queries with bound parameters.

- **Borrow requests:** searches request ID, borrower name, borrower ID number, item name, item code, purpose and remarks. You can filter by status (including Overdue), category and borrower type, then sort and page through the results.
- **Equipment:** searches code, name, category, laboratory and description. You can filter by category and availability.
- **Accounts:** searches name, email and ID number. You can filter by role and status.
- **Activity log:** searches the summary text and the person's name.

## How the app uses the database

Tables: `users`, `equipment`, `borrow_requests`, `activity_log`, `audit_changes`, `notifications`, `settings`. Foreign keys link each request to its borrower and its equipment, each field change to its activity entry, and each notification to its user and request.

- **Prepared statements everywhere.** All queries go through PDO prepared statements, in `includes/db.php`.
- **Hashed passwords.** Passwords are stored with `password_hash()`. Sign-in checks them with `password_verify()`.
- **Live sessions.** The signed-in user is reloaded from the database on every request, so a role change or deactivation takes effect immediately.
- **Derived values, not stored ones.**
  - Free units = total units − units on Approved or Borrowed requests. This is computed in SQL.
  - Overdue = Borrowed and past the due date. It is computed from `CURDATE()`, so it is always current.
- **Data protection.**
  - Foreign keys stop anyone from deleting equipment or accounts that have request history. The app suggests marking them Retired or deactivating them instead.
  - Approval is refused when not enough units are free.
- **Request IDs.** Each request ID (`BR-YYYY-NNNN`) is built from the auto-increment key, so an ID is never reused.
- **Form security.** Every form carries a CSRF token, and all output is HTML-escaped.

## Suggested demo order

1. **Sign in as User** (`asantos@…`).
   - The dashboard shows only Andrea's own requests.
   - Create a request (Create).
   - Edit it while it is Pending (Update).
   - Search for another student's name: no results.
   - Open `users.php` in the address bar: Access denied.
2. **Sign in as Admin** (`admin@…`).
   - Find the new request with Search.
   - Approve it, mark it Released, then mark it Returned. Watch the free units change on the Equipment page.
   - Add an item and edit it.
   - Note that there is no Delete button on equipment and no Users page.
3. **Sign in as Super Admin** (`superadmin@…`).
   - Create an account, change its role and deactivate it.
   - Try to delete an item that has history: it is blocked by the foreign key.
   - Delete a request.
   - Show the Activity Log.
4. **Show the database.** In phpMyAdmin, show the same rows changing in `borrow_requests`, `equipment`, `users` and `activity_log`.

## Files

| Path | Purpose |
|---|---|
| `index.php`, `login.php`, `register.php`, `logout.php` | Entry point and authentication |
| `dashboard.php`, `requests.php`, `equipment.php`, `users.php`, `account.php`, `activity.php`, `reports.php`, `notifications.php`, `settings.php` | One file per feature |
| `includes/analytics.php`, `audit.php`, `notifications.php`, `app-settings.php`, `uploads.php`, `csv.php`, `reports/print-view.php` | Shared logic for the finals features |
| `uploads/avatars/` | Profile photos. Apache must be able to write here; `uploads/.htaccess` stops anything in it from running as PHP |
| `includes/` | Config, database helpers, auth and permissions, shared logic, page layout |
| `css/app/` | Styles for the system: `tokens.css` (colors, spacing, motion, dark mode), `shell.css` (top bar, menu, footer), `components.css` (buttons, forms, tables), `pages.css` (sign-in, dashboard, activity) |
| `includes/icons.php`, `img/logo.svg` | Solar line icons and the LabBorrow logo (a flask inside a return arrow) |
| `js/site.js` | Mobile menu, in-app confirm dialog, filters that apply on change, form helpers |
| `database/labborrow_db.sql` | Full structure and demo records |
| `index.html`, `css/styles.css`, `js/*.js` (except `site.js`), `docs/UNITS-*.md`, `docs/screenshots/` | Earlier front-end prototype (Units 1–10, browser storage only). Open `index.html` directly to see it. |

## Screenshots

Every screen, for each role, in light and dark mode at desktop (1280px) and phone (390px) widths, is in [`docs/screenshots/system/`](docs/screenshots/system/).

| Sign in | Admin dashboard | Borrow requests |
|---|---|---|
| ![Sign in](docs/screenshots/system/01-login-light-1280.png) | ![Admin dashboard](docs/screenshots/system/04-dashboard-admin-light-1280.png) | ![Borrow requests](docs/screenshots/system/06-requests-admin-light-1280.png) |

| Equipment (Super Admin) | Access denied (User) | Phone, dark mode |
|---|---|---|
| ![Equipment](docs/screenshots/system/15-equipment-super-admin-light-1280.png) | ![Access denied](docs/screenshots/system/26-access-denied-user-on-users-light-1280.png) | ![Phone dashboard](docs/screenshots/system/05-dashboard-user-dark-390.png) |

## Design

The interface is a minimal single column. Sections are separated by spacing and 1px lines rather than boxes and shadows. It follows the system light or dark setting.

- **Motion:** short one-time entrance animations that only move or fade elements. They turn off when the device asks for reduced motion.
- **Touch:** every control is at least 44px tall.
- **Confirmations:** deleting anything opens an in-app confirm dialog instead of the browser's pop-up.
- **Icons:** [Solar](https://icon-sets.iconify.design/solar/) by 480 Design, licensed CC BY 4.0. They are bundled in the project, so the system works offline.
