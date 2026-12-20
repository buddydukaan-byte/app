# BuddyDukaan

## Run with Docker Compose

Requirements: Docker Desktop (or Docker Engine with the Compose plugin) and a PostgreSQL database.

1. Copy `.env.example` to `.env`.
2. Set `DATABASE_URL` to a reachable PostgreSQL connection URL. Set the SMTP, Maps, CAPTCHA, and MSG91 values needed for the features you want to test. Add VAPID keys to enable shopkeeper push notifications.
3. Build and start the web app:

   ```sh
   docker compose up --build
   ```

4. Open <http://localhost:8080>. Stop the app with `Ctrl+C`; run `docker compose down` to remove its container.

The app connects to PostgreSQL using `DATABASE_URL`; Compose does not create or migrate a database. Keep `.env` private and do not commit it.

For local development with PHP's built-in server, run this from the repository root so clean store URLs such as `http://localhost:8000/theobroma` are routed correctly:

```sh
php -S localhost:8000 -t . router.php
```

Apache deployments use the rewrite rules in `.htaccess`.

## Order delivery optimization

Apply the SQL files to the same PostgreSQL database in dependency order after the core application schema and customer, shop, and delivery-partner tables exist:

1. `database/admin_portal.sql`
2. `database/delivery_tracking.sql`
3. `database/customer_orders.sql`
4. `database/customer_invoices.sql`
5. `database/store_selection_criteria.sql`
6. `database/order_optimization.sql`
7. `database/delivery_optimization.sql`
8. `database/shop_order_acceptance.sql`
9. `database/shop_order_policy.sql`
10. `database/shopkeeper_store_presence.sql`
11. `database/shop_push_subscriptions.sql`
12. `database/return_replacement.sql`

The return/replacement migration adds product eligibility windows, order-time policy snapshots, and request tracking tables. Shopkeepers can allow returns, replacements, both, or neither; customers choose return or replacement for each eligible item. Existing listings default to no return or replacement. Legacy orders without a captured policy snapshot use the product's current policy, so existing delivered orders can become eligible when the shopkeeper configures the product; new orders keep a checkout-time snapshot. Apply this migration before using the updated product editor or placing orders that need policy snapshots. Customer requests are only available after delivery; the shopkeeper approves/rejects them, chooses the handoff method, and records the handoff. The customer confirms completion. Refunds are not yet integrated with a payment provider; the customer tracking page displays the refund-processing message after a completed return.

The customer invoice migration adds HSN/GST snapshots, GST registration status, and seller-wise invoice numbering and document records. Shopkeepers can select HSN suggestions from the GST Portal while editing products, and the product Excel template includes HSN and GST fields. Delivered orders show one invoice download button on the customer order summary; the PDF contains a separate seller document for each store. Tax invoices show intra-state CGST and SGST breakdowns. The delivery migrations add checkout fee and payout snapshots, per-shop delivery-fee and contribution records, and editable delivery-policy defaults. The shop order acceptance migration adds per-store acceptance state. The shop order policy migration adds global acceptance/preparation deadlines and per-order deadline snapshots; defaults are 5 minutes to accept and 30 minutes to prepare. Orders that miss a deadline remain flagged for Admin follow-up until that specific follow-up is marked reviewed. Shopkeepers can open **Get the Orders** from their dashboard, accept an order by its configured deadline, and mark it ready for delivery by its preparation deadline. New orders inherit the current acceptance deadline, and accepting an order starts its preparation timer. The inbox checks for new orders every 10 seconds, shows a notification count, and loops the order ringtone while any order remains pending. The in-page MP3 is subject to browser autoplay restrictions; use Web Push alerts for reliable background notifications.

Shopkeepers can enable Web Push alerts once from **Get the Orders** or **Orders History**. Set `VAPID_PUBLIC_KEY`, `VAPID_PRIVATE_KEY`, and `VAPID_SUBJECT` in the deployment environment, then generate a keypair with:

```sh
php -r "require 'vendor/autoload.php'; var_export(\Minishlink\WebPush\VAPID::createVapidKeys());"
```

Keep the private key secret and stable; rotating the VAPID keys requires shopkeepers to subscribe again. Browsers require a one-time user gesture to request notification permission. Push notifications use the device's default notification sound, not the custom MP3 ringtone. On iPhone/iPad, Web Push requires iOS/iPadOS 16.4 or newer and the site added to the Home Screen. The browser and OS must allow notifications for the app.

The shopkeeper store presence migration adds Admin store enable/disable permissions and a live inbox heartbeat. Customers see a shop's products only while the Admin has enabled the shop, the shopkeeper has marked it Open, and its **Get the Orders** page has sent a heartbeat within the last 45 seconds. Keep the inbox open while accepting and preparing orders; an Admin-disabled shop displays a support message to its owner.

Review the delivery-allocation controls in Admin; the seeded values are editable starting assumptions, including the ₹199 free-delivery minimum, ₹15 handling fee, ₹35 below-minimum delivery fee, ₹50 minimum driver payout, and ₹8 per road kilometre. The Admin store-selection weights now score product prices, store delivery fees/free-delivery thresholds, estimated pickup travel cost, and store consolidation during live cart optimization. Cart estimates still start and end at the customer; after assignment, a fresh driver location from an active tracking session seeds the route, and subsequent location updates refresh it. Store fees are shown per shop and revalidated at checkout. Product stock is checked while selecting offers and reserved again at checkout; recorded purchase prices cap shopkeeper delivery contributions, with missing costs treated as zero contribution rather than assumed profit.

Use separate Google Maps keys: `GOOGLE_MAPS_API_KEY` is for server-side Routes API calls (enable Routes API and apply server-appropriate restrictions), while `GOOGLE_MAPS_JS_API_KEY` is for browser maps (enable Maps JavaScript API and restrict by authorized HTTP referrers). Browser pages temporarily fall back to `GOOGLE_MAPS_API_KEY` if the JS key is unset; configure the separate browser key in production so the server key is never exposed. Configure a Google Maps JavaScript map ID as `GOOGLE_MAPS_MAP_ID` to enable the cart's Advanced Markers; without it, the cart retains legacy markers. If the server key is absent or the Routes API request fails, the cart explicitly warns and uses a straight-line pickup estimate; the provider failure reason is written to the PHP error log.

## Deploy on Render

Create a **Web Service**, choose **Docker** as the runtime, and deploy this repository. Render will build the root `Dockerfile`. Add the application's environment variables in the Render dashboard, especially `DATABASE_URL` and `APP_URL`. The container listens on Render's `PORT` value (default `10000`); no start command is needed.

Render's container filesystem is ephemeral. Uploaded files stored in the app's `images/` directory may not survive redeploys or restarts; use persistent/object storage if those files need to be retained.
