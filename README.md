# PRI Pantau Tumbuh

PRI Pantau Tumbuh is a smart satellite-based monitoring system for accurately detecting plant health and stress. This project provides a comprehensive solution for monitoring growth patterns and developmental milestones. PRI Pantau Tumbuh combines Sentinel-2 satellite data, AI-assisted processing, and a credit-based business model to help growers and analysts monitor plant stress with Photochemical Reflectance Index (PRI) maps.

## Table of Contents

-   [Overview](#overview)
-   [Key Features](#key-features)
-   [Tech Stack](#tech-stack)
-   [Project Layout](#project-layout)
-   [Getting Started](#getting-started)
    -   [Prerequisites](#prerequisites)
    -   [Installation](#installation)
    -   [Database & Seed Data](#database--seed-data)
    -   [Frontend Assets](#frontend-assets)
-   [Background Jobs & Scheduling](#background-jobs--scheduling)
-   [Python Imagery Pipeline](#python-imagery-pipeline)
-   [Environment Reference](#environment-reference)
    -   [Copernicus Data Space Credentials](#copernicus-data-space-credentials)
-   [API & Documentation](#api--documentation)
-   [Testing & Quality](#testing--quality)
-   [Troubleshooting](#troubleshooting)
-   [Contributing](#contributing)
-   [Support and Donations](#support-and-donations)
-   [License](#license)

## Overview

The application ships with a full dashboard for managing users, plans, payments, field areas, and imagery workflows. A public-facing map experience lets authenticated users search Sentinel-2 collections via Copernicus STAC v1, clip scenes to registered field polygons, stream product downloads through an authenticated backend proxy, and view or download processed PRI rasters with GeoServer prediction symbology once background jobs finish. The system tracks credit balances, refreshes currency exchange rates, integrates with PayPal, and exposes a Sanctum-secured API for user management.

## Key Features

-   **Role-based dashboard** with `superadmin`, `admin`, and `user` access, social login (Google, GitHub, Facebook), and Sanctum API tokens.
-   **Credit marketplace** covering plan management, PayPal checkout, manual proof uploads, and audit trails through `user_credits` and `user_credit_histories`.
-   **Imagery lifecycle** including chunked uploads, retryable merging/processing, Sentinel-2 full-scene and polygon-clipped orchestration, DN-to-reflectance radiometric calibration, GeoServer publishing with fixed SLD prediction symbology (`pri_model_score`), and deferred background cleanup (`SoftDeletes` + `DeleteImageryJob`) for locked raster files.
-   **Sentinel map client** (`/app/imagery`) powered by OpenLayers with Copernicus STAC v1 search, backend-proxied OData downloads (`/dashboard/sentinel/download/{product}`), WMS previews with model score legends, reusable/deletable field area polygons, interactive Driver.js onboarding tour, and credit balance hints.
-   **Exchange rate service** that caches remote currency pairs, falls back to configurable rates, and drives multi-currency pricing.
-   **Scheduled maintenance** commands to expire overdue payments and refresh exchange tables.
-   **Observability hooks** for Laravel Telescope, Sentry, IPInfo geolocation, and optional Gemini integrations.
-   **Python tooling** in `scripts/` for Sentinel-2 downloads, multispectral/clipped raster generation, radiometric calibration, and TensorFlow-based PRI estimation.

## Tech Stack

-   **Backend:** PHP 8.2+, Laravel 12, Laravel Sanctum, Yajra DataTables, Socialite, Srmklive PayPal SDK.
-   **Frontend:** Vite 7, Tailwind CSS v4, Preline UI, Alpine.js, OpenLayers, Driver.js, Remix Icons (`resources/js/map.js`, `resources/css/map.css`).
-   **Storage & Queue:** MySQL (default), database-backed queues, Laravel Filesystem (`storage/app/public`) with `php artisan storage:link`.
-   **External Services:** Copernicus Data Space (STAC v1, OData, Sentinel Hub), GeoServer REST/WMS API, Mapbox (optional basemap), PayPal, optional Stripe placeholders, Sentry.
-   **Data Processing:** Laravel queues (`processing`, `default`) and Python scripts (TensorFlow/Keras, Rasterio, Sentinel Hub SDK) under `scripts/`.

## Project Layout

```text
.
|-- app/
|   |-- Console/Commands/        # Scheduled artisan commands (exchange:update, payments:expire-overdue)
|   |-- Http/Controllers/        # Web, API, dashboard, Socialite, payments, imagery, field areas, map
|   |-- Jobs/                    # Imagery inference, Sentinel scene/clip processing, chunk merging, deferred cleanup
|   |-- Models/                  # Core entities (User, Plan, Payment, ImageryData, FieldArea, ExchangeRate, Credits)
|   `-- Services/                # Copernicus tokens, GeoServer, Imagery cleanup, Python runner, Credits, Payments, Exchange rates
|-- resources/
|   |-- views/pages/front/       # Public pages, map client, marketing content
|   |-- views/pages/dashboard/   # Admin & user dashboards
|   |-- js/                      # app.js, app-dashboard.js, map.js, preline-helpers.js, navigation.js
|   `-- css/                     # Tailwind entrypoints, map styles
|-- routes/
|   |-- web.php                  # Web routes, dashboards, imagery, Sentinel proxy, payments, map
|   |-- api.php                  # /api/v1 endpoints with Sanctum auth
|   `-- api/auth.php             # Authentication endpoints (login, register, password reset)
|-- database/
|   |-- migrations/              # Plans, payments, imagery, field areas, credits, exchange rates, Telescope, etc.
|   `-- seeders/                 # Default users, plans, credit balances
|-- scripts/                     # Python imagery pipeline (downloads, radiometry, multispectral, PRI inference, tests)
|-- tests/                       # Pest PHP feature & unit test suites
|-- docs/                        # Postman/OpenAPI definitions
|-- public/                      # Compiled assets and public uploads
`-- config/                      # Service configuration (app-constants, exchange, geoserver, queue, telescope, services)
```

## Getting Started

### Prerequisites

-   PHP **8.2+** with required extensions (`pdo_mysql`, `mbstring`, `openssl`, `curl`, `intl`, `bcmath`, `exif`, `fileinfo`).
-   Composer **2.x**.
-   Node.js **18+** (recommended 20.x) and npm **10+** for Vite.
-   MySQL/MariaDB instance.
-   GeoServer instance (required to publish and preview source/processed imagery layers).
-   Optional: Redis or another queue backend if you switch from the default database queue.
-   Python **3.11+** for Sentinel-2 and PRI imagery processing scripts (virtual environment in `scripts/venv` recommended).

### Installation

1. **Clone the repository**

    ```bash
    git clone https://github.com/zakialawi02/PRI-pantau-tumbuh.git
    cd PRI-pantau-tumbuh
    ```

2. **Install PHP dependencies**

    ```bash
    composer install
    ```

3. **Install JavaScript dependencies**

    ```bash
    npm install
    ```

4. **Prepare environment configuration**

    ```bash
    cp .env.example .env
    php artisan key:generate
    php artisan storage:link
    ```

5. **Configure your `.env`** (see [Environment Reference](#environment-reference)).

### Database & Seed Data

Run the migrations and seeders to bootstrap plans, credit balances (`100` default credits for seeded accounts), and default accounts:

```bash
php artisan migrate --seed
```

Seeders provision three users you can use to explore the app:

| Role       | Email                 | Password     | Default Credits |
| ---------- | --------------------- | ------------ | --------------- |
| Superadmin | `superadmin@mail.com` | `superadmin` | `100`           |
| Admin      | `admin@mail.com`      | `admin`      | `100`           |
| User       | `user@mail.com`       | `user`       | `100`           |

### Frontend Assets

-   Development build with hot reload:
    ```bash
    npm run dev
    ```
-   Production build:
    ```bash
    npm run build
    ```
-   Combined local stack (artisan serve + default queue listener + Vite):
    ```bash
    composer run dev
    ```
    > **Note:** `composer run dev` runs `php artisan queue:listen --tries=1` on the `default` queue only. To execute imagery processing and deferred cleanup jobs, also run a worker listening to the `processing` queue (see below).

Serve the application locally with:

```bash
php artisan serve
```

## Background Jobs & Scheduling

-   **Queue workers:** Imagery inference, Sentinel scene/clip pipelines, credit refunds, and deferred file cleanup (`DeleteImageryJob`) run on the `processing` and `default` queues. Start at least one worker that listens to all relevant queues:

    ```bash
    php artisan queue:work --queue=default,emails,download,processing
    ```

    For long-running production workers, manage this process with `supervisor` or `pm2`.

-   **Scheduled tasks:** Add an entry to your system cron (or run `php artisan schedule:work` / `php artisan schedule:run`) to execute:

    -   `exchange:update` weekly (refresh remote currency rates).
    -   `payments:expire-overdue` every five minutes (mark unpaid invoices as expired).

-   **Telescope:** Enable with `TELESCOPE_ENABLED=true`. By default `.env.example` sets `TELESCOPE_PATH=log/telescope`, so Telescope is accessible at `/log/telescope` (or `/telescope` if `TELESCOPE_PATH` is unset), guarded by authentication.

## Python Imagery Pipeline

Sentinel-2 download, radiometric calibration, multispectral preparation, and PRI prediction live in the `scripts/` directory. See [`scripts/README.md`](scripts/README.md) for full details.

### Setup

Create a virtual environment inside `scripts/venv` (ignored by Git; `App\Services\PythonService` detects both `scripts/venv` and `scripts/.venv`):

```bash
cd scripts
python -m venv venv
.\venv\Scripts\activate      # Windows
source venv/bin/activate     # Linux/macOS
pip install -r requirements.txt
```

### Required Model Artifacts

`ProcessImageryJob` expects the trained TensorFlow/Keras model and scaler files inside `scripts/Data Model/` (ignored by Git):

-   `scripts/Data Model/Best_Model2.h5`
-   `scripts/Data Model/Best_Scaler2.pkl`

### Key Scripts

-   `download_imagery.py`: streams Sentinel-2 SAFE archives for `ProcessSentinelSceneJob`, sending `Authorization: Bearer` headers using `COPERNICUS_DOWNLOAD_TOKEN` for `download.dataspace.copernicus.eu`.
-   `process_to_multispectral_auto.py`: converts Sentinel-2 SAFE products into 12-band 10 m GeoTIFFs with GDAL `scales`, `offsets`, `nodata=0`, and `RADIOMETRY=SENTINEL_DN` metadata.
-   `process_clipped_multispectral_auto.py`: fetches and mosaics polygon-clipped 12-band Sentinel-2 rasters via Sentinel Hub with calibration metadata.
-   `sentinel_radiometry.py`: shared calibration module for reading SAFE XML quantification/offsets and resolving DN-to-reflectance conversion.
-   `process_imagery.py`: runs tiled TensorFlow/Keras PRI prediction on 12-band rasters with DN-to-reflectance conversion and nodata/DN=0 masking.
-   `get_metadata_raster.py`: utility to inspect GeoTIFF/COG metadata, bands, and statistics.

## Environment Reference

Group related settings in `.env`:

-   **App basics:** `APP_NAME`, `APP_URL`, `APP_TIMEZONE`, `APP_LOCALE`.
-   **Database & cache:** `DB_*`, `CACHE_STORE=database`, `SESSION_DRIVER=database`, `QUEUE_CONNECTION=database`.
-   **Mail & observability:** `MAIL_*` (log driver by default), `SENTRY_LARAVEL_DSN`, `TELESCOPE_ENABLED`, `TELESCOPE_PATH`.
-   **Auth & social login:** `SANCTUM_STATEFUL_DOMAINS`, `GOOGLE_*`, `GITHUB_*`, `FACEBOOK_*`.
-   **Frontend map:** `VITE_APP_NAME`, `VITE_MAPBOX_ACCESS_TOKEN` (optional — required only if using the Mapbox basemap).
-   **Copernicus access:**
    -   OAuth client credentials (Sentinel Hub clipping/API): `COPERNICUS_CLIENT_ID`, `COPERNICUS_CLIENT_SECRET`.
    -   Account credentials (OData product downloads): `COPERNICUS_USERNAME`, `COPERNICUS_PASSWORD`.
    -   Optional token settings: `COPERNICUS_TOKEN_ENDPOINT`, `COPERNICUS_TOKEN_CACHE_SECONDS`.
-   **GeoServer integration:** `GEOSERVER_URL`, `GEOSERVER_USER`, `GEOSERVER_PASS`, `GEOSERVER_WORKSPACE`, plus optional `GEOSERVER_WMS_URL` and `GEOSERVER_DEFAULT_SRS` (`EPSG:4326` by default).
-   **Python inference tuning (optional):** `IMAGERY_TILE_SIZE` (default `2048`), `IMAGERY_BATCH_SIZE` (default `1024`).
-   **Payments & credits:** `STRIPE_*` (placeholder), `PAYPAL_MODE`, `PAYPAL_{SANDBOX|LIVE}_CLIENT_ID`, `PAYPAL_{SANDBOX|LIVE}_CLIENT_SECRET`, `PAYPAL_CURRENCY`, `PAYPAL_VALIDATE_SSL`.
-   **Exchange rates:** `EXCHANGE_API_BASE_URL`, `EXCHANGE_CACHE_TTL`, `FALLBACK_RATE_USD_IDR`, `FALLBACK_RATE_IDR_USD`.
-   **Utilities:** `IPINFO_TOKEN`, `GEMINI_API_KEY`, `CONTACT_FORM_APP_SCRIPT`.

### Copernicus Data Space Credentials

Two sets of Copernicus Data Space credentials are used for different workflows:

1. **Sentinel Hub OAuth Client (`COPERNICUS_CLIENT_ID` / `COPERNICUS_CLIENT_SECRET`)** — used for polygon-clipped Sentinel-2 requests (`ProcessSentinelClipJob`):
    1. Sign in at https://dataspace.copernicus.eu/ or https://shapps.dataspace.copernicus.eu/ (create a Copernicus Data Space account if you do not already have one).
    2. Open **User Settings** -> **OAuth clients**, create an OAuth client, and copy the client ID and client secret.
2. **Copernicus Account Login (`COPERNICUS_USERNAME` / `COPERNICUS_PASSWORD`)** — used for OData full-product downloads (`GET /dashboard/sentinel/download/{product}` and `ProcessSentinelSceneJob`) via the `cdse-public` password grant.
3. Add both sets to `.env`:
    ```env
    COPERNICUS_CLIENT_ID=your-client-id
    COPERNICUS_CLIENT_SECRET=your-client-secret
    COPERNICUS_USERNAME=your-copernicus-email
    COPERNICUS_PASSWORD=your-copernicus-password
    # COPERNICUS_TOKEN_CACHE_SECONDS=3300
    ```
4. Restart your Laravel queue workers so fresh tokens are requested on the next Sentinel-2 job or download.

## API & Documentation

-   REST endpoints are scoped under `/api/v1` and protected with Laravel Sanctum. See `routes/api.php` for current resources.
-   Authentication endpoints live in `routes/api/auth.php` and cover login, register, password reset, email verification, and logout.
-   Machine-readable documentation is bundled in `docs/` (`laravel-restfull-api.postman_collection.json`, `laravel-restfull-api.yaml`, `laravel-restfull-api.json`).

## Testing & Quality

-   PHP test suite (Pest):
    ```bash
    php artisan test
    # or
    composer test
    ```
-   Python radiometry unit tests (from project root, using `scripts/venv`):
    ```bash
    .\scripts\venv\Scripts\python.exe -m unittest discover -s scripts/tests   # Windows
    ./scripts/venv/bin/python -m unittest discover -s scripts/tests          # Linux/macOS
    ```
-   PHP code formatting (Laravel Pint):
    ```bash
    ./vendor/bin/pint
    ```
-   Optional helpers:
    -   `php artisan telescope:install` to (re)publish Telescope assets.
    -   `npm run dev-all` in `package.json` for `php artisan serve` + `npm run dev`.

## Troubleshooting

-   **Imagery stuck in “waiting” status:** ensure a queue worker is listening to the `processing` queue (`php artisan queue:work --queue=default,emails,download,processing`), that `scripts/venv` is installed, and that `scripts/Data Model/Best_Model2.h5` and `Best_Scaler2.pkl` exist. Check `storage/logs/laravel.log` for exceptions.
-   **Copernicus download fails (HTTP 401/502/503):** verify `COPERNICUS_USERNAME` and `COPERNICUS_PASSWORD` for OData scene downloads, and `COPERNICUS_CLIENT_ID` / `COPERNICUS_CLIENT_SECRET` for Sentinel Hub clipping jobs.
-   **GeoServer errors or missing prediction legend:** validate `GEOSERVER_URL`, `GEOSERVER_USER`, `GEOSERVER_PASS`, and ensure `GEOSERVER_WORKSPACE` exists in GeoServer. Prediction layers automatically create/assign the shared `pri_model_score` SLD style inside the configured workspace.
-   **Imagery deletion shows pending background cleanup:** on Windows, GeoServer can briefly hold file handles on raster files. Ensure the `processing` queue worker is running so `DeleteImageryJob` completes file removal and final database deletion.
-   **Currency conversions stale:** run `php artisan exchange:update` manually or verify the scheduler is active. Fallback rates can be tuned with `FALLBACK_RATE_*`.
-   **PayPal webhooks / callbacks:** confirm `APP_URL` matches the public URL reachable by PayPal and that `PAYPAL_MODE` aligns with the configured credentials.

## Contributing

1. Fork the repository.
2. Create a branch (`git checkout -b amazing-feature`).
3. Commit (`git commit -m "Describe feature"`).
4. Push and open a Pull Request.

Guidelines: follow PSR-12 (format with `./vendor/bin/pint`), add/adjust PHP and Python tests, keep documentation up to date, and ensure queued and scheduled jobs remain green.

## Support and Donations

For additional support, please:

1. Check the troubleshooting section
2. Review existing issues in the repository
3. Create a new issue with detailed information
4. Contact the development team

-   **Documentation**: [Wiki](https://github.com/zakialawi02/PRI-pantau-tumbuh/wiki)
-   **Issues**: [GitHub Issues](https://github.com/zakialawi02/PRI-pantau-tumbuh/issues)
-   **Discussions**: [GitHub Discussions](https://github.com/zakialawi02/PRI-pantau-tumbuh/discussions)

If you find this project useful and would like to support its further development, you can make a donation via the following platforms:

https://ko-fi.com/zakialawi

Every contribution you make is greatly appreciated. Thank you!

## License

This project is distributed under the **PRI Pantau Tumbuh Limited Use License**. See [`LICENSE`](LICENSE) for details and contact `hallo@zakialawi.my.id` for commercial access.
