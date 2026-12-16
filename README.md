# busNstay Web & Backend (`bnsweb`)

Clean deployment repository containing the shared **Backend API**, **Admin Console**, **Restaurant Portal**, **Customer Ordering Web**, and **PostgreSQL SQL Schema & Migrations**.

All components connect to the **same PostgreSQL database** so menu items added from the `restaurant_app` or `restaurant-portal` immediately appear on `order-web`, and web orders approved by the admin immediately appear in `restaurant_app`.

## Folder Structure

```
bnsweb/
├── backend/            # PHP REST API for Flutter apps (/api/...)
├── admin-portal/       # Admin Console + Payment Approval (/approve_order.php)
├── order-web/          # Mobile-first Customer Ordering Web (WhatsApp + Mobile Money)
├── restaurant-portal/  # Restaurant Web Registration & Menu Management
├── database/           # schema.sql + migrations (002 through 009)
└── uploads/menu/       # Shared menu item photo uploads
```

## Quick Setup (Imbra / Server / Localhost)

### 1. Database (PostgreSQL)
```bash
createdb busnstay
psql busnstay -f database/schema.sql
```
If upgrading an existing database, run:
```bash
psql busnstay -f database/migrations/009_web_ordering_approval_codes.sql
```

### 2. Environment Configuration
```bash
cp backend/.env.example backend/.env
```
Edit `backend/.env` with your PostgreSQL credentials and live URLs:
- `ADMIN_PORTAL_URL` — your live Admin Portal URL (used in the WhatsApp Admin Approval Link)
- `ORDER_WEB_URL` — your live Ordering Web URL
- `WHATSAPP_ORDER_NUMBER=+260761540501`
- `ADMIN_MOMO_NUMBER=+260761540501`

### 3. Serving the Services
Each folder can be served as its own site/subdomain or port pointing to the same `backend/.env` and `uploads/` directory:
- **Backend API (for Flutter apps):** document root `backend/` (e.g. `php -S 0.0.0.0:8080 -t backend`)
- **Admin Portal:** document root `admin-portal/` (e.g. `php -S 0.0.0.0:8081 -t admin-portal`)
- **Customer Ordering Web:** document root `order-web/` (e.g. `php -S 0.0.0.0:8083 -t order-web`)
- **Restaurant Portal:** document root project root (open `/restaurant-portal/login.php`)

### 4. Connecting the Flutter Apps
Point `traveler_app` and `restaurant_app` `BUSNSTAY_API_URL` to your deployed `backend/` URL (e.g. `https://api.yourdomain.com/api`).

## Order & Admin Approval Flow
1. Customer orders on `order-web` using **WhatsApp** (`+260761540501`) or **Mobile Money**.
2. Order is created in `placed` status with an **admin-only Approval Code** (hidden from customers).
3. The WhatsApp message sends the order details and the Admin Quick Link (`ADMIN_PORTAL_URL/approve_order.php?order_id=<ORDER_ID>`).
4. Admin opens the link, verifies payment in their account, enters the Approval Code shown in the Admin Console, and clicks **Approve & Send Order to Restaurant**.
5. Payment gateway is bypassed (`payments.status = 'held_escrow'`), order flips to `confirmed`, and the order immediately appears in the restaurant's app queue.
