# Court Flow — Pickleball Matchmaking System

A Next.js frontend and Laravel API for tenant-based pickleball club and organizer workspaces.

## Stack

- Frontend: Next.js 16 and React 19
- API: Laravel 12, PHP 8.2+
- Database: MySQL 8+
- Authentication: Laravel Sanctum bearer tokens
- Tenant isolation: tenant membership checks and tenant-scoped database relationships

## Run locally

Create a MySQL database named `court_flow`, then configure the API:

```bash
cd backend
cp .env.example .env
composer install
php artisan key:generate
php artisan migrate
php artisan serve --host=127.0.0.1 --port=8000
```

In another terminal, run the Next.js app:

```bash
npm install
npm run dev
```

The API is available at http://127.0.0.1:8000/api/v1 and the frontend at http://localhost:3000. Configure `FRONTEND_URL` in `backend/.env` to the frontend origin. The Next.js server proxies authenticated API requests and keeps the Sanctum token in an HTTP-only cookie; set `LARAVEL_API_URL` to the API host.

For automated API tests, SQLite in-memory is used:

```bash
cd backend
php artisan test
```

## Backend API

- `POST /api/v1/login`, `POST /api/v1/logout`, and `GET /api/v1/me` manage eight-hour Sanctum API tokens.
- `GET /api/v1/tenants` lists workspaces for the signed-in user. Public account registration and self-service workspace creation are disabled.
- Platform administrators use `/admin` to provision club owner accounts, manage PHP-priced daily, weekly, monthly, yearly, or custom subscription plans, grant the default seven-day trial, and confirm manual payments before activating access.
- Club owners can request an available plan from the workspace subscription page. Requests remain pending until an administrator confirms payment; pending, expired, and suspended workspaces cannot access club operations.
- Platform admins can review confirmed payments in transaction history, filter reports by date, club status, plan, or search term, and export the filtered ledger as CSV. Payment confirmations preserve the club, plan, amount, method, reference, and subscription-period details.
- Create the initial platform administrator with `cd backend && php artisan platform:make-admin`; the command prompts for credentials without putting the password in shell history.
- Tenant-scoped routes manage play sessions, players, randomized opening matches, bracket advancement, match start, score correction, and manual completion. Each session selects Tournament or Random Open Play and Singles (1v1) or Doubles (2v2). Tournament doubles teams stay together through winner and loser brackets; random open-play doubles rotates partners within each player's outcome bracket. Singles players advance individually. Both game types end with a grand final and a reset final if the loser-bracket side wins.
- `POST /api/v1/tenants/{tenant}/sessions/{session}/restart` atomically completes an active session and creates the next one.
- `GET /api/v1/public/sessions/{publicToken}` provides a read-only live display without operator controls.
- Score changes are recorded in an audit table. Tenant IDs are checked against membership, and session/match relations include database-level tenant constraints.

Standard pickleball games are typically played to 11 points and must be won by 2; the operator manually ends games in this app. Official rules do not prescribe a fixed number of minutes per game. See the [USA Pickleball rules](https://usapickleball.org/rules/) and [how-to-play guide](https://usapickleball.org/what-is-pickleball/how-to-play/).

## Deployment status

Staging uses Vercel for the Next.js frontend and Railway for the Laravel API and a separate MySQL database.

### Prepare staging

1. Push the repository to GitHub and create a Vercel project using the repository root as the project root. Set the `staging` branch as the staging branch and assign it a stable staging URL.
2. Create a Railway project from the same repository and configure the Laravel service root directory as `/backend`. The service uses [backend/railway.json](./backend/railway.json) for its build, start, and health-check settings.
3. Add a Railway MySQL service for staging only. Map its connection values to the Laravel variables `DB_CONNECTION=mysql`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, and `DB_PASSWORD`.
4. Configure the Laravel service variables:
   - `APP_ENV=production`
   - `APP_DEBUG=false`
   - `APP_KEY` generated for this staging environment with `php artisan key:generate --show`
   - `APP_URL` set to the Railway API's public HTTPS URL
   - `FRONTEND_URL` set to the stable Vercel staging origin
   - `LOG_LEVEL=info`
5. In Vercel's **Preview** environment variables, set `LARAVEL_API_URL` to the Railway API's public origin (scheme and host only, without `/api/v1`). This Next.js route proxies API calls and keeps the Sanctum token in an HTTP-only cookie.
6. Deploy the API, then run `php artisan migrate --force` once against the staging database using the Railway service shell or CLI. Create a staging platform administrator with `php artisan platform:make-admin`; use staging-only credentials.
7. Deploy the `staging` branch to Vercel and verify login, club provisioning, subscription payment recording, match progression, session closing, and the public display.

Keep staging credentials, `APP_KEY`, and database credentials in the providers' environment-variable settings; never commit them. Do not copy production data into staging. The Railway start command uses Laravel's built-in server and is intended for staging; switch to a production web server/runtime before treating this setup as production-ready.

## Product scope

The core dashboard now reads and writes session, player, match, bracket, and score data through the tenant-scoped API. The public display uses a non-guessable session token and refreshes automatically. Tenant invitations and fine-grained role permissions, automated billing/payment collection, real-time WebSocket updates, and production deployment remain future work. Subscription requests and payment confirmation are manual; the platform administrator controls plan pricing and activation.
