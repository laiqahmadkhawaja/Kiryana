# PHP-to-Offline-Android-APK Template — AI Agent Setup & Migration Guide

> **For AI Agents:** Read this entire document before modifying any files. When the user points you to a project created from `https://github.com/laiqahmadkhawaja/PHP-APP-TEMPLETE.git` and asks you to adapt an existing PHP/MySQL web application into an offline Android APK with automatic OTA updates, follow every step and rule below strictly.

---

## 1. Architecture Overview

This template packages a standard **PHP + MySQL** web application into a **fully offline Android APK** with **Rolling OTA (Over-The-Air) Updates**:

1. **Embedded PHP 8.3 + SQLite3 (`libphp_cli.so`)**: Cross-compiled for Android `arm64-v8a` (Bionic libc) using Android NDK inside GitHub Actions.
2. **Android WebView Shell (`MainActivity.java`)**:
   - Extracts `assets/www/` to internal app storage on first run (or on OTA update).
   - Checks GitHub Releases (`latest` tag) for `version.json` & `www-update.zip` when online (fast timeout if offline).
   - Starts the embedded PHP built-in web server on `http://127.0.0.1:<PORT>/` with SQLite environment variables.
   - Loads the app inside a full-screen `WebView` with print support (`PrintManager`) and camera/permissions support.
3. **GitHub Actions CI/CD (`.github/workflows/build.yml`)**:
   - Compiles & caches `libphp_cli.so` (ARM64 Bionic).
   - Packages PHP files into `android/app/src/main/assets/www/` and `www-update.zip`.
   - Builds the Android APK (`gradle assembleDebug --no-daemon`).
   - Publishes the APK, `www-update.zip`, and `version.json` to the `latest` GitHub Release on every push to `main`.

---

## 2. Critical Pitfalls & Fixed Bugs (DO NOT REINTRODUCE)

These issues were encountered and solved during development. **Never undo or break these configurations:**

1. **Use Android NDK (Bionic) PHP Binary — Never Glibc:**
   - Standard Linux/Termux/glibc PHP binaries crash on Android with `SIGSYS` (signal 159) due to seccomp syscall restrictions.
   - Keep the NDK cross-compilation step in `.github/workflows/build.yml` (targeting `aarch64-linux-android24-clang`, `--host=aarch64-linux-android`, static SQLite3).
   - Keep any Bionic compatibility fixes (`ext/standard/dns.c` / `php_config.h` macro undefs / `getdtablesize` & `mblen` shims if present in `build.yml`).
2. **`useLegacyPackaging = true` in `android/app/build.gradle`:**
   - `libphp_cli.so` is executed as a binary from `getApplicationInfo().nativeLibraryDir`.
   - `packaging { jniLibs { useLegacyPackaging = true } }` **must** remain enabled so Android extracts `.so` files onto disk instead of keeping them compressed inside the APK.
3. **AGP 8.2+ `BuildConfig` Issue:**
   - Do **not** use `BuildConfig.VERSION_CODE` or `BuildConfig.VERSION_NAME` in `MainActivity.java` unless `buildFeatures { buildConfig = true }` is explicitly enabled in `android/app/build.gradle`. Prefer `PackageManager` (`getPackageInfo`) or remove unused `BuildConfig` references.
4. **PHP Session & Temp Directories on Android:**
   - Android has no `/tmp` writable by apps. `MainActivity.java` **must** pass `-d session.save_path=...`, `-d upload_tmp_dir=...`, and `-d sys_temp_dir=...` pointing inside `getFilesDir()` / `getCacheDir()` when launching `libphp_cli.so`.
5. **Android SDK Manager in GitHub Actions:**
   - Do **not** pass deprecated `--tools` flags to `sdkmanager`. Keep `"platform-tools" "platforms;android-34" "build-tools;34.0.0" "ndk;26.3.11579264"`.
6. **Cleartext Localhost Traffic:**
   - Keep `android:usesCleartextTraffic="true"` in `AndroidManifest.xml` so `WebView` can load `http://127.0.0.1:<PORT>/`.

---

## 3. Step-by-Step Customization Checklist for Every New App

When setting up a new app from this template, gather or confirm the following values (ask the user only if ambiguous, otherwise derive cleanly from the repo/app name):
- **App Name** (e.g. `Clinic POS`)
- **Application ID / Namespace** (e.g. `com.yourcompany.clinicpos` — MUST be unique per app so multiple apps can be installed on the same Android device)
- **GitHub Owner & Repo Name** (e.g. `laiqahmadkhawaja/ClinicPOS`)
- **Local PHP Server Port** (e.g. `18081` — use a unique port if multiple apps may run on the same device)
- **SQLite Database Filename** (e.g. `clinic.db`)

### Step A: Update App Icon
1. Replace the launcher icons in `android/app/src/main/res/mipmap-mdpi/`, `mipmap-hdpi/`, `mipmap-xhdpi/`, `mipmap-xxhdpi/`, `mipmap-xxxhdpi/` (and `mipmap-anydpi-v26/` if adaptive icons are used) with the new app's icon (`ic_launcher.png` / `ic_launcher_round.png`).
2. If the user provided a logo image in the PHP project (e.g. `assets/logo.png`), generate/resize the mipmap icons from it (or keep a clean default if none exists and note it).

### Step B: Update `android/app/build.gradle`
1. Update `namespace` and `defaultConfig.applicationId` to the new unique ID (e.g. `com.yourcompany.clinicpos`).
2. Set `versionCode 1` and `versionName "1.0.0"` (or increment as needed).
3. Verify `compileSdk 34`, `minSdk 24`, `targetSdk 34`, `abiFilters "arm64-v8a"`, Java 17, and `useLegacyPackaging = true` are intact.

### Step C: Update `android/app/src/main/res/values/strings.xml` & `AndroidManifest.xml`
1. Set `<string name="app_name">NEW APP NAME</string>` in `strings.xml`.
2. In `AndroidManifest.xml`:
   - Ensure permissions match the app's needs (`INTERNET`, `ACCESS_NETWORK_STATE`, and `CAMERA` if the app uses a webcam/barcode scanner).
   - Ensure `android:usesCleartextTraffic="true"` is set.
   - Check any `FileProvider` authorities if present and update them to `${applicationId}.fileprovider`.

### Step D: Update `MainActivity.java` & Java Package Directory
1. Move `MainActivity.java` from the old package folder (e.g. `android/app/src/main/java/com/kiryana/pos/MainActivity.java`) to match the new `applicationId` (e.g. `android/app/src/main/java/com/yourcompany/clinicpos/MainActivity.java`) and delete the empty old package folders.
2. Update `package ...;` on line 1 of `MainActivity.java`.
3. Update these constants/references in `MainActivity.java`:
   - `PORT` (unique port, e.g. `18081`)
   - `OTA_VERSION_URL` -> `https://github.com/<OWNER>/<REPO>/releases/download/latest/version.json`
   - `OTA_ZIP_URL` -> `https://github.com/<OWNER>/<REPO>/releases/download/latest/www-update.zip`
   - `dbFile` -> `new File(getFilesDir(), "<app_name>.db")`
   - `SharedPreferences` -> `getSharedPreferences("<app_name>_prefs", MODE_PRIVATE)`
   - Environment variables passed to PHP `ProcessBuilder`:
     - `env.put("APP_DB_DRIVER", "sqlite");`
     - `env.put("APP_SQLITE_PATH", dbFile.getAbsolutePath());`
     *(Also keep compatibility if your PHP `db.php` checks `APP_DB_DRIVER` / `APP_SQLITE_PATH`.)*
   - Loading/status UI text (`loadingText.setText(...)` and `setStatus(...)`) with the new app name.
   - Print job name in `createPrintDocumentAdapter("<NewApp>-Receipt")`.

---

## 4. Converting the Existing PHP/MySQL App to Support SQLite3 Offline

Your PHP app must run **both** on standard MySQL (PC/WAMP/Online server) **and** on SQLite3 (inside the Android APK) without breaking existing functionality.

### Step E1: Dual-Mode Database Layer
1. **If the app uses `mysqli`:**
   - Include a lightweight `mysqli`-over-`PDO('sqlite:...')` wrapper (like `config/sqlite_mysqli.php` with `SqliteMysqliConn` and `SqliteMysqliResult`) so existing `$conn->query()`, `$conn->real_escape_string()`, `$conn->insert_id`, `$conn->affected_rows`, `$res->fetch_assoc()`, `$res->num_rows`, and transactions work seamlessly on SQLite.
   - In the DB config file (e.g. `config/db.php`), detect the driver via environment variables:
     ```php
     $db_driver = getenv('APP_DB_DRIVER') ?: (getenv('APP_SQLITE_PATH') ? 'sqlite' : (extension_loaded('mysqli') ? 'mysql' : 'sqlite'));
     ```
   - When `$db_driver === 'sqlite'`:
     - Read `$sqlite_path = getenv('APP_SQLITE_PATH') ?: (__DIR__ . '/../database/app.db');`
     - Enable `PRAGMA journal_mode = WAL;` and `PRAGMA synchronous = NORMAL;`.
     - If `!file_exists($sqlite_path) || filesize($sqlite_path) === 0`, automatically run the schema/seed script (`setup.php` or `install.php`) once so the app works out-of-the-box on first APK launch.
2. **If the app uses `PDO`:**
   - Switch DSN cleanly between `mysql:host=...;dbname=...` and `sqlite:$sqlite_path` based on `APP_DB_DRIVER` / `APP_SQLITE_PATH`.

### Step E2: MySQL → SQLite3 SQL Dialect Audit
Scan **all** `.php` and `.sql` files in the project (especially `setup.php`, migrations, reports, AJAX handlers) and fix MySQL-only SQL syntax so queries work on both MySQL and SQLite (or branch cleanly where needed):

| MySQL Syntax | SQLite3 Equivalent / Dual-Safe Fix |
|---|---|
| `INT AUTO_INCREMENT PRIMARY KEY` | `INTEGER PRIMARY KEY AUTOINCREMENT` |
| `ENGINE=InnoDB DEFAULT CHARSET=utf8mb4` | Remove table options in SQLite `CREATE TABLE` |
| `ENUM('a','b')` | `TEXT` |
| `TINYINT(1)` / `DECIMAL(10,2)` | `INTEGER` / `REAL` (or `NUMERIC`) |
| `ON UPDATE CURRENT_TIMESTAMP` | Remove in SQLite DDL; update `updated_at` in PHP `UPDATE` queries |
| `NOW()` | `CURRENT_TIMESTAMP` (in DDL/INSERT) or `date('Y-m-d H:i:s')` bound from PHP |
| `CURDATE()` | `date('now', 'localtime')` (SQLite) or `date('Y-m-d')` bound from PHP |
| `INSERT IGNORE INTO ...` | `INSERT OR IGNORE INTO ...` (SQLite) or handle in `SqliteMysqliConn` |
| `ON DUPLICATE KEY UPDATE ...` | `ON CONFLICT(...) DO UPDATE SET ...` (SQLite 3.24+) |
| `CONCAT(a, b)` | `(a || b)` in SQLite, or concatenate in PHP |
| `DATE_FORMAT(col, '%Y-%m')` | `strftime('%Y-%m', col)` in SQLite |
| `SHOW TABLES LIKE '...'` | `SELECT name FROM sqlite_master WHERE type='table' AND name='...'` |
| `TRUNCATE TABLE x` | `DELETE FROM x` |
| `LOCK TABLES` / `SET FOREIGN_KEY_CHECKS` | Skip/no-op in SQLite (`PRAGMA foreign_keys = OFF;` if needed) |

### Step E3: PHP Extensions Compatibility
Remember that the embedded Android PHP 8.3 CLI is compiled with:
- `--enable-cli`, `--enable-session`, `--enable-ctype`, `--enable-filter`, `--enable-mbstring` (without mbregex), `--enable-pdo`, `--with-pdo-sqlite`, `--with-sqlite3`.
- **Check the PHP codebase** for dependencies on missing extensions (e.g. `gd`, `curl`, `zip`, `intl`, `mysqli` without wrapper, `mb_ereg_*`). Replace or guard any calls to unavailable extensions so the app never fatal-errors on Android.

---

## 5. Urdu & RTL Offline Support (For Urdu-Enabled Apps)

If the app supports **Urdu** (or bilingual English/Urdu), **never** load Google Fonts from a CDN — the APK must work 100% offline. Use the bundled local font & RTL assets included in this template:

1. **Bundled Offline Fonts (`assets/vendor/fonts/`):**
   - `assets/vendor/fonts/fonts.css` + `font_0.woff2` … `font_9.woff2` bundle **Gulzar** (Nastaliq Urdu/Arabic) and **Inter** (Latin/digits) locally.
   - Always include `<link rel="stylesheet" href="assets/vendor/fonts/fonts.css">` in your `<head>`.
2. **Urdu RTL Stylesheet (`assets/css/rtl.css`):**
   - Set `<body dir="rtl">` when Urdu is active and load `assets/css/rtl.css`.
   - **Nastaliq Line-Height & Clipping Fix:** Nastaliq fonts (`Gulzar`) have tall ascenders/descenders and get clipped if default Bootstrap line-heights or `overflow: hidden` are used. `rtl.css` applies:
     - `body[dir="rtl"]`: `font-family: 'Gulzar', 'Alvi Nastaleeq', 'UrduNastaliq', 'Jameel Noori Nastaleeq', 'Urdu Typesetting', Tahoma, Arial, sans-serif; line-height: 1.25;`
     - Proper `line-height` and vertical padding on headings (`1.15`), table headers (`1.45`), table cells (`1.35`), buttons (`1.3`), and form inputs (`1.2`).
   - **Keep Numeric, Phone, Amount & Date Inputs LTR in Urdu Mode:**
     - `rtl.css` forces `direction: ltr !important; text-align: left !important; unicode-bidi: plaintext;` on `input[type="number"]`, `tel`, `date`, `time`, `datetime-local`, `input[inputmode="decimal"]`, `input[inputmode="numeric"]`, `.ltr-input`, and `.amount-input` so cursor movement, decimals, and backspace work naturally.
   - **HTML/UTF-8:** Ensure `<meta charset="UTF-8">` is in `<head>`, PHP files are saved as UTF-8, and SQLite/MySQL strings use UTF-8 (`utf8mb4` on MySQL; SQLite is UTF-8 by default).

---

## 6. Update `.github/workflows/build.yml`

1. Verify `rsync` excludes in the packaging step:
   - Exclude `.git`, `.github`, `android`, `backups`, `database/*.db*`, `*.log`, and any large dev-only folders (`node_modules`, `tests`, etc.).
2. Update the artifact upload `name` (e.g. `ClinicPOS-Offline-APK`).
3. Ensure `permissions: contents: write` is present so `softprops/action-gh-release@v2` can publish the `latest` rolling OTA release.

---

## 7. Verification & Push Procedure

Before pushing to GitHub:
1. **PHP Syntax Check:** Run `php -l` on all modified `.php` files to ensure zero syntax errors.
2. **SQLite Smoke Test (if PHP CLI is available locally):** Point `APP_DB_DRIVER=sqlite` and `APP_SQLITE_PATH` to a temp `.db` file and verify `setup.php` + `index.php` / `login.php` execute without SQLite errors.
3. **Git Check:** Ensure no local `.db`, `.log`, or `android/app/src/main/assets/www/` build artifacts are committed to git (`.gitignore` should exclude them).
4. **Push to `main`:**
   ```bash
   git add -A
   git commit -m "Configure Android offline APK & SQLite support for <AppName>"
   git push origin main
   ```
5. Monitor GitHub Actions (`build-apk` job) until it passes and confirm the `latest` Release contains `app-debug.apk`, `www-update.zip`, and `version.json`.
