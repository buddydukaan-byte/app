# BuddyDukaan

## Run with Docker Compose

Requirements: Docker Desktop (or Docker Engine with the Compose plugin) and a PostgreSQL database.

1. Copy `.env.example` to `.env`.
2. Set `DATABASE_URL` to a reachable PostgreSQL connection URL. Set the SMTP, Maps, CAPTCHA, and MSG91 values needed for the features you want to test.
3. Build and start the web app:

   ```sh
   docker compose up --build
   ```

4. Open <http://localhost:8080>. Stop the app with `Ctrl+C`; run `docker compose down` to remove its container.

The app connects to PostgreSQL using `DATABASE_URL`; Compose does not create or migrate a database. Keep `.env` private and do not commit it.

## Order delivery optimization

Apply the SQL files to the same PostgreSQL database in dependency order after the core application schema and customer, shop, and delivery-partner tables exist:

1. `database/admin_portal.sql`
2. `database/delivery_tracking.sql`
3. `database/customer_orders.sql`
4. `database/store_selection_criteria.sql`
5. `database/order_optimization.sql`
6. `database/delivery_optimization.sql`

The final migration adds checkout fee and payout snapshots, per-shop delivery-fee and contribution records, and editable delivery-policy defaults. After applying it, review the delivery-allocation controls in Admin; the seeded values are editable starting assumptions, including the ₹199 free-delivery minimum, ₹15 handling fee, ₹35 below-minimum delivery fee, ₹50 minimum driver payout, and ₹8 per road kilometre. The Admin store-selection weights now score product prices, store delivery fees/free-delivery thresholds, estimated pickup travel cost, and store consolidation during live cart optimization. Cart estimates still start and end at the customer; after assignment, a fresh driver location from an active tracking session seeds the route, and subsequent location updates refresh it. Store fees are shown per shop and revalidated at checkout. Product stock is checked while selecting offers and reserved again at checkout; recorded purchase prices cap shopkeeper delivery contributions, with missing costs treated as zero contribution rather than assumed profit.

Use separate Google Maps keys: `GOOGLE_MAPS_API_KEY` is for server-side Routes API calls (enable Routes API and apply server-appropriate restrictions), while `GOOGLE_MAPS_JS_API_KEY` is for browser maps (enable Maps JavaScript API and restrict by authorized HTTP referrers). Browser pages temporarily fall back to `GOOGLE_MAPS_API_KEY` if the JS key is unset; configure the separate browser key in production so the server key is never exposed. Configure a Google Maps JavaScript map ID as `GOOGLE_MAPS_MAP_ID` to enable the cart's Advanced Markers; without it, the cart retains legacy markers. If the server key is absent or the Routes API request fails, the cart explicitly warns and uses a straight-line pickup estimate; the provider failure reason is written to the PHP error log.

## Deploy on Render

Create a **Web Service**, choose **Docker** as the runtime, and deploy this repository. Render will build the root `Dockerfile`. Add the application's environment variables in the Render dashboard, especially `DATABASE_URL` and `APP_URL`. The container listens on Render's `PORT` value (default `10000`); no start command is needed.

Render's container filesystem is ephemeral. Uploaded files stored in the app's `images/` directory may not survive redeploys or restarts; use persistent/object storage if those files need to be retained.
