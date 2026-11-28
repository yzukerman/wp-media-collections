# Building & Packaging WP Media Collections

This guide explains how to build the frontend assets, run the test suites, and generate the installable WordPress plugin archive (`dist/wp-media-collections.zip`).

## Prerequisites

* **Node.js & npm** (for `@wordpress/scripts` build, Jest unit tests, and Playwright E2E)
* **Python 3** (used by `scripts/build-zip.py` to create the `.zip` archive)
* **PHP 8.1+** (for PHP syntax checks and unit tests)

## 1. Install Dependencies

From the repository root:

```bash
npm install
```

## 2. Build the Production Bundle

Compiles `src/` into `build/` (`index.js`, `index.asset.php`, `style-index.css`, `style-index-rtl.css`):

```bash
npm run build
```

For active development with file watching:

```bash
npm start
```

## 3. Run Tests

* **PHP Unit Tests (36 assertions):**
  ```bash
  php tests/phpunit/run-tests.php
  ```
* **JavaScript Unit Tests (Jest):**
  ```bash
  npm run test:unit
  ```
* **Playwright End-to-End Tests** (against a running WordPress site, e.g. `http://vibe-photo.local`):
  ```bash
  WP_ADMIN_USER=<username> WP_ADMIN_PASS=<password> npm run test:e2e
  ```

## 4. Create the Distribution ZIP

Builds the production JS/CSS bundle and packages only the required WordPress plugin files (`wp-media-collections.php`, `includes/`, `build/`, `README.md`, `LICENSE`) into `dist/wp-media-collections.zip`:

```bash
npm run plugin-zip
```

## 5. Install in WordPress

1. Open WordPress Admin → **Plugins → Add New → Upload Plugin**.
2. Select `dist/wp-media-collections.zip` and click **Install Now**.
3. Click **Activate Plugin**.
