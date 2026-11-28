# Pixelia

Pixelia is a Laravel, Inertia, and Vue app for generating images through Pixelforge. It estimates generation costs, tracks asynchronous results, bills successful generations at exact provider cost plus 25%, and records credits in an auditable ledger.

## Requirements

- PHP 8.4
- Composer
- Node.js and npm
- PostgreSQL
- A Pixelforge API key for image generation and provider usage reconciliation

Laravel Herd can provide PHP and serve the project locally. If you use another local environment, configure it to use PHP 8.4 and PostgreSQL.

## Setup

1. Install PHP dependencies:

   ```sh
   composer install
   ```

2. Create the local environment file. In PowerShell:

   ```powershell
   Copy-Item .env.example .env
   ```

   On macOS or Linux, use `cp .env.example .env`.

3. Update `.env` with your local database connection. The example uses PostgreSQL; create the database named by `DB_DATABASE` before migrating. Set `APP_URL` to the URL used by your local environment (for example, `https://pixelia.test` with Herd).

4. Generate the application key and migrate the database:

   ```sh
   php artisan key:generate
   php artisan migrate
   ```

5. Install frontend dependencies:

   ```sh
   npm ci
   ```

6. Configure Pixelforge credentials in `.env`:

   ```dotenv
   PIXELFORGE_BASE_URL=https://pixelforge.promptedit.dev/v1
   PIXELFORGE_API_KEY=your-api-key
   PIXELFORGE_WEBHOOK_SECRET=your-webhook-secret
   ```

   Keep API keys and webhook secrets out of source control. The webhook secret is required to accept signed Pixelforge webhooks.

## Local development

With Herd, Herd serves the PHP application. Start Vite and the reconciliation scheduler in separate terminals:

```sh
npm run dev
php artisan schedule:work
```

The scheduler retries and reconciles generations that are still pending. Keep it running while developing and testing asynchronous generation flows.

Without Herd, start the application, queue listener, and Vite with:

```sh
composer run dev
```

Run `php artisan schedule:work` in a separate terminal in this setup as well. To build frontend assets without the Vite development server, run `npm run build`.

For local webhook delivery, configure Pixelforge to send events to a publicly reachable URL ending in `/webhooks/pixelia` (for example, a development tunnel pointing at the local app).

## Admin report access

Register and sign in to the account that should access the report, then grant access by email:

```sh
php artisan users:admin you@example.com grant
```

Revoke access with `php artisan users:admin you@example.com revoke`.

## Checks

```sh
composer test
npm run check
npm run types:check
```
