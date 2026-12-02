# EcoCollect – Recyclable Materials Pickup Tracker

A three-tier web application (HTML5/CSS/JavaScript → PHP 8 → MySQL) that records recyclable materials offered by
contributors, the pickup requests they make, officer-run collection scheduling, officer-confirmed pickup quantities
and contribution summaries. It also includes a REST API, a SOAP/XML service and an RDF/SPARQL demonstration.

**Roles:** contributor · collection officer · administrator
**Workflow:** material directory → pickup request → collection scheduling → officer confirmation → contribution summary

## Quick start (local)

Requirements: PHP 8.1+ with `pdo_mysql` and `soap`, MySQL 8.0.16+ or MariaDB 10.6+, Python 3 with `rdflib` and `requests` (only for the SPARQL runner and the tests), Node + Playwright (only for the browser tests).

```bash
mysql -u root -p < database/schema.sql
```
```bash
mysql -u root -p < database/seed.sql
```
```bash
mysql -u root -p -e "CREATE USER 'ecocollect_app'@'localhost' IDENTIFIED BY 'devpass'; GRANT SELECT,INSERT,UPDATE,DELETE ON ecocollect.* TO 'ecocollect_app'@'localhost';"
```
```bash
cp app/config.example.php app/config.php
```
```bash
php -S 127.0.0.1:8000 -t public public/router.php
```
Open <http://127.0.0.1:8000>. All seeded accounts use the password `Passw0rd!` (synthetic data only):

| Email | Role |
|---|---|
| admin@ecocollect.test | administrator |
| officer1@ecocollect.test, officer2@ecocollect.test | collection officers |
| chidi@, fatima@, tunde@, ngozi@ecocollect.test | contributors |

Database settings can also come from environment variables `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASS`, `APP_ENV`, `APP_BASE_URL`.

## Deployment (Apache + HTTPS)

1. Upload the project; point the virtual host's **document root at `public/`** (`app/`, `database/`, `tests/` must not be web-accessible). If the host only lets you upload into an existing web root, put `public/*` there, put `app/` one level above it, and adjust the two `require dirname(...)` paths.
2. Create the database. On shared hosting where `CREATE DATABASE` is not allowed, create the database in the control panel and delete the first three statements of `schema.sql` (`DROP DATABASE`, `CREATE DATABASE`, `USE`) before importing `schema.sql` and `seed.sql` with phpMyAdmin.
3. Create `app/config.php` with the production credentials and `'env' => 'production'`.
4. Enable HTTPS (e.g. `certbot --apache -d your-domain`). `public/.htaccess` redirects HTTP → HTTPS and routes `/api/*` to the REST front controller; `mod_rewrite` must be enabled.
5. Make sure the PHP `soap` and `pdo_mysql` extensions are enabled.
6. Check: `https://your-domain/api/material-types` returns JSON and `https://your-domain/soap/server.php?wsdl` returns the WSDL.

With `env = production` (or any HTTPS request) the session cookie gets the `Secure` flag and responses carry `Strict-Transport-Security`.

## Project structure

```
app/                     application tier (not web-accessible)
  bootstrap.php          config, autoloader, secure session, security headers
  core/                  Auth, Csrf, Validator, Router, Http, Database (PDO), HttpException
  repositories/          data-access layer – all SQL (prepared statements, JOINs)
  services/              business rules: RequestService (state machine), CollectionService (transaction), AuthService
  controllers/           REST handlers
  soap/                  WSDL contract + SOAP handler
  views/layout.php       page shell + server-side page guard
public/                  web root (presentation tier)
  *.php                  page shells: index, login, register, requests, officer, summary, admin, soap-demo
  api/index.php          REST front controller
  soap/server.php        SOAP endpoint (?wsdl for the contract)
  assets/css, assets/js  responsive UI, fetch/AJAX modules
database/                schema.sql (9 tables + view), seed.sql (synthetic data)
semantic/                ecocollect.ttl, export_rdf.php, queries/*.rq, run_sparql.py, outputs/
soap/                    sample XML request/response/faults, PHP SoapClient consumer and its output
tests/                   run_tests.py (30 HTTP tests), ui_workflow.js (browser E2E + screenshots)
docs/                    api.md, report, test-results.md, diagrams/, screenshots/, evidence/
```

## Tests

```bash
python3 tests/run_tests.py --base http://127.0.0.1:8000
```
```bash
node tests/ui_workflow.js http://127.0.0.1:8000
```
```bash
python3 semantic/run_sparql.py
```
The HTTP suite re-seeds the database before and after running and writes `docs/test-results.md`, `tests/results.json` and request/response evidence in `docs/evidence/`. The browser suite writes `docs/screenshots/` and `docs/evidence/network-capture.json`.

## Documentation

* [REST API reference](docs/api.md)
* [Final report](docs/report.md) (also `docs/EcoCollect_Report.docx`)
* [Recorded test results](docs/test-results.md)
* Diagrams: [architecture](docs/diagrams/architecture.png), [ER model](docs/diagrams/er-diagram.png)
