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

## Deploy on Render

Create a **Web Service**, choose **Docker** as the runtime, and deploy this repository. Render will build the root `Dockerfile`. Add the application's environment variables in the Render dashboard, especially `DATABASE_URL` and `APP_URL`. The container listens on Render's `PORT` value (default `10000`); no start command is needed.

Render's container filesystem is ephemeral. Uploaded files stored in the app's `images/` directory may not survive redeploys or restarts; use persistent/object storage if those files need to be retained.
