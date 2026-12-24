# busNstay Agents — Complete Operations & App Guide

This guide explains how **Stop Delivery Agents** work end-to-end across the **Admin Portal** (`admin-portal/agent_duty.php`), **Order Approval** (`admin-portal/approve_order.php`), and the **busNstay Agent Android App** (`agent_app/`).

---

## 1. How the Agent System Works (Overview)

busNstay uses a **Stop-Linked Round-Robin Dispatch** system:

- Every delivery agent is assigned to a specific **Bus Stop** (e.g., *Monze*, *Choma*, *Mazabuka*) and given a **Stop Agent Number** (`#1`, `#2`, `#3`, …).
- Each agent has a unique **4–8 digit Personal Key (Employee PIN)** used for two things:
  1. **Signing in** to the busNstay Agent App.
  2. **Approving customer order payments** (if the agent also handles payment approval).
- When a customer's order is approved, the system automatically assigns it to the next **On-Duty** agent at that stop using strict **lowest-number round-robin**:
  - In each cycle ("circle"), every on-duty agent at that stop handles **1 customer checkout** (`0/1 → 1/1`), starting from the lowest agent number (`#1`, then `#2`, then `#3`, …).
  - Once all on-duty agents at that stop have handled 1 checkout, everyone's cycle resets to `0/1` and the circle restarts from the lowest number.
  - Multi-restaurant orders placed in the **same checkout** at the same stop are bundled together and assigned to the **same agent**.
- The assigned agent immediately receives a **Firebase Push Notification (FCM)** on their phone and sees the order under their **Deliveries** tab.

---

## 2. Admin Setup: Onboarding & Managing Agents

All agent management is done in the **Admin Portal → Agents on Duty** (`admin-portal/agent_duty.php`, full Admin login required).

### Step A — Set the Approval Code Email & Agent App APK Link
1. **Approval Code Email (`agent_on_duty_email`)**:
   - Enter the email address that receives customer order approval codes.
   - **Important:** If this email is left blank, customer web checkout is **paused** until an email is set.
2. **Agent App Download URL (`agent_app_download_url`)**:
   - Confirm the APK link (default: `https://boigrify.store/downloads/busnstay-agent.apk`) so 1-tap WhatsApp and Email invites always share the right download link.

### Step B — Create a New Stop Agent
1. Open **Agents on Duty** → **Add New Agent**.
2. Fill in:
   - **Full Name**, **Email**, and **WhatsApp / Phone Number**
   - **Assigned Bus Stop** (required)
   - **Stop Agent Number** (optional — leave blank to auto-assign the lowest free number `#1`, `#2`, …)
   - **Personal Key (4–8 digits)** (optional — leave blank to auto-generate a unique 6-digit PIN)
   - **Start On Duty** checkbox (checked by default)
3. Click **Create Agent**.
4. Immediately use the **1-Tap WhatsApp Share** button (or **Email Invite**) to send the agent:
   - Their assigned stop & stop agent number
   - The Agent App download link
   - Their Personal Key (PIN)

### Step C — Managing Existing Agents
From the Agents list in `agent_duty.php`, an Admin can:
- **Regenerate or Edit Personal Key**: Issues a new unique 4–8 digit PIN and provides a 1-tap WhatsApp share link.
- **Update Phone / WhatsApp Number**: Keeps customer-facing contact details and WhatsApp sharing accurate.
- **Review Off-Duty / Sick Leave Requests**:
  - When an agent requests to go Off Duty from the app, it appears as **Pending** in the Admin Portal with their reason.
  - **Approve** → marks the agent **Off Duty** (they stop receiving new stop orders until Admin puts them back On Duty).
  - **Reject** → keeps the agent **On Duty** and sends back an optional Admin note.
- **Return Agent to On Duty**: Toggle an off-duty agent back to **On Duty** when they are ready to resume deliveries.

---

## 3. Using the busNstay Agent App (For Delivery Agents)

### 3.1 Signing In
1. Install and open the **busNstay Agent App** on Android.
2. Allow **Notifications** when prompted so you receive instant alerts when orders are assigned to you.
3. Enter your **4–8 digit Personal Key** (provided by Admin via WhatsApp or Email) and tap **Sign In**.
   - Your session stays saved on your phone so you don't have to re-enter your PIN every time you open the app.
   - *(If your key ever conflicts with another account, the app will prompt for your email address as a hint.)*

### 3.2 App Navigation (3 Bottom Tabs)
1. **Deliveries** — Active orders currently assigned to you at your bus stop.
2. **History** — Completed (`Delivered`) and `Failed` past deliveries.
3. **Duty & Leave** — Your agent badge (`#1`, `#2`, …), assigned stop, circle status (`0/1 Ready` or `1/1 Handled`), duty status (`ON DUTY` / `OFF DUTY`), off-duty/sick leave requests, and Sign Out.

---

## 4. Handling an Order Step-by-Step (Deliveries Tab)

When a new order is assigned to you, tap it in **Deliveries** to open the **Order Detail Screen**:

### Step 1 — Check Traveler & Bus Details
At the top of the order screen you will see:
- **Customer Name** and **Phone Number** (tap the phone pill to copy the number and call/WhatsApp the traveler if needed).
- **Bus Name & Number Plate** and **Estimated Arrival (ETA)** at your bus stop.
- **Restaurant Name** and any **Special Instructions** from the customer.

### Step 2 — Update Meal Tracking (On Behalf of the Restaurant)
You can update the live progress so the customer sees real-time updates on their tracking page:
1. Tap **`1. Cooking`** when the kitchen starts preparing the order (`preparing`).
2. Tap **`2. Meal Ready`** when the food/drinks are packed and ready for pickup (`ready`).
3. Tap **`3. Out for Delivery`** once you have collected the meal from the restaurant and are heading to the bus (`out_for_delivery`).

### Step 3 — Manage Individual Meals & Availability
Under **Meals in Order**, each item is listed with its quantity and price:
- You can mark individual items as **Cooking** or **Ready**.
- If a specific item is sold out or unavailable at the restaurant, toggle it **Unavailable** so it is struck through and logged accurately for the customer and Admin.

### Step 4 — Complete or Report Delivery Outcome
When the bus arrives at your stop:
- **Delivered Successfully**:
  1. Hand the order to the customer on the bus.
  2. Tap **Mark Delivered**.
  3. Optionally record any customer note/complaint if applicable and confirm.
  4. The order moves to your **History** tab and the customer's tracker shows **Delivered**.
- **Delivery Failed** (e.g., bus didn't stop, customer unreachable, passenger missed pickup):
  1. Tap **Delivery Failed**.
  2. Enter a clear **Failure Reason** (required — shown to Admin and the customer).
  3. Confirm so Admin can follow up or process a refund.

---

## 5. Going Off Duty / Sick Leave (Duty & Leave Tab)

Agents cannot silently switch themselves off duty without Admin visibility:
1. Open the **Duty & Leave** tab.
2. Tap **Choose Off Duty & Give Reason**.
3. Enter your reason (e.g., sick, family emergency, shift ended) and submit.
4. Your status shows **Off-Duty Request Pending Admin Approval** (you can tap **Update Reason** if needed).
5. Once Admin approves, your badge changes to **OFF DUTY** and you will not receive new stop orders.
6. When you are ready to work again, contact Admin to switch you back **ON DUTY**.

---

## 6. Quick Troubleshooting

| Issue | What to Do |
| --- | --- |
| **Not receiving order alerts** | Check Android notification permissions for the busNstay Agent App and confirm your status is **ON DUTY** in the *Duty & Leave* tab. |
| **Invalid Personal Key on login** | Confirm your 4–8 digit PIN with Admin in `admin-portal/agent_duty.php`. Ensure your account is not frozen. |
| **Customers can't check out on web** | Admin must set a valid **Approval Code Email** (`agent_on_duty_email`) in `admin-portal/agent_duty.php`. |
| **No agent assigned to an order** | Make sure at least one agent at that bus stop is marked **ON DUTY** and has `agent_stop_id` set to that stop. |
| **Need to report an app/order problem** | Use the **Report** button in the app to log an issue directly to the Admin Portal. |
