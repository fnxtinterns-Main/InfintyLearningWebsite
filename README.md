# Infinity Learning Platform

Unified PHP & MySQL web platform powering **Infinity Learning**, **QuizWiz**, **FutureNxt**, **MathAI**, **AIverse**, and **BPSC** portals from a single codebase.

## Portals & Subdomains

- **Main Platform** (`infintylearning.net`): School management, student/teacher/admin dashboards, lessons, chess, activities, fees, and counseling.
- **QuizWiz** (`quizwiz.infintylearning.net`): Competition storefront, Razorpay checkout, 6:00 AM – 11:00 PM hourly time-slot batching (50 students/batch), proctored auto-submit on tab switch/minimize, daily quizzes, brain puzzles, next-day leaderboard reveal, and automated Participant + Top-3 PDF certificates.
- **FutureNxt** (`futurenxt.infintylearning.net`): Internal team directory, onboarding, Aadhaar/PAN document management, task operations (10/page pagination), daily updates, leaves, WFA, and notices.
- **BPSC** (`/BPSC`): BPSC TRE 4.0 test prep and proctored CBT portal.

## Tech Stack

- **Backend:** PHP 8.2+ (strict types, custom front controller in `public_html/index.php`)
- **Database:** MySQL (`PDO`) + optional Redis session/object caching
- **Dependencies** (`infinitylearning/composer.json`): `setasign/fpdf`, `setasign/fpdi`, `phpmailer/phpmailer`, `phpunit/phpunit` (dev)
- **Payments & Auth:** Razorpay Checkout + webhooks, Argon2id/bcrypt password hashing, OTP verification, CSRF protection, and 1-year HMAC-SHA256 "Remember Me" cookies

## Project Structure

```text
├── public_html/                 # Web root (index.php router, handlers, assets, BPSC/)
├── infinitylearning/
│   ├── config/                  # config.php, constants.php, database.php
│   ├── database/migrations/     # SQL schema & seed migrations
│   ├── src/                     # Core classes (Auth, Aiverse, Certificate, Razorpay, FutureNxt/, Chess/)
│   ├── views/                   # Portal views (quizwiz/, futurenxt/, school/, student/, teacher/, admin/)
│   ├── tests/                   # Smoke test suite (run.php)
│   └── composer.json
├── .github/workflows/ci-cd.yml  # CI lint, composer audit, smoke tests, and Docker build
└── Dockerfile                   # php:8.2-apache image with pdo_mysql, mbstring, gd, composer
```

## Local Setup & Testing

1. Copy `.env.example` to `.env` (or `infinitylearning/.env`) and configure `DB_*`, `APP_KEY`, `SMTP_*`, and `RAZORPAY_*`.
2. Install PHP dependencies:
   ```bash
   cd infinitylearning
   composer install --no-interaction --prefer-dist
   ```
3. Run the smoke test suite:
   ```bash
   php infinitylearning/tests/run.php
   ```
4. Lint PHP files:
   ```bash
   php -l public_html/index.php
   ```

## CI/CD & Production Deployment

- **CI Pipeline (`.github/workflows/ci-cd.yml`):** Runs PHP syntax lint (`php -l`), `composer audit`, `php tests/run.php`, and builds the Docker image tagged with the Git commit SHA.
- **EC2 Production (`Nginx` + `PHP-FPM`):** Live root is `/var/www/infintylearning/public_html` (synced from `~/infintylearning.net` via `rsync`, excluding `.env`, `uploads/`, `logs/`, `storage/`, and `vendor/`).
