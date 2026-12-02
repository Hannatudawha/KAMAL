# EcoCollect REST API

Base path: `/api` (HTTPS in production). All bodies are JSON (`Content-Type: application/json`).
Recorded request/response pairs for every example below are in [`docs/evidence/`](evidence/).

## Conventions

| Topic | Rule |
|---|---|
| Authentication | Session cookie `ECOSESSID` (HttpOnly, SameSite=Strict, Secure over HTTPS) set by `POST /api/auth/login`. |
| CSRF | Every non-GET request must send `X-CSRF-Token: <token>`. The token is in the page's `<meta name="csrf-token">`, and is also returned by `GET /api/auth/me`, login and register. Missing/invalid → `403 csrf_invalid`. |
| Authorization | Role check (contributor / officer / admin) + record-level check. Records you may not see return **404**, not 403, so their existence is not disclosed. |
| Errors | `{"error": {"code": "...", "message": "...", "fields": {"field": "message"}}}` – `fields` only on 422. |
| Status codes | 200 OK · 201 Created · 400 bad JSON · 401 not signed in · 403 wrong role/CSRF · 404 not found · 405 wrong method (+`Allow`) · 409 illegal state transition · 422 validation · 429 throttled · 500 server error (details logged, never returned). |

## Route summary

| # | Method | Route | Who | Purpose |
|---|---|---|---|---|
| 1 | GET | `/api/material-types?q=&category=&point=&page=&per_page=` | anyone | **Search/filter the material directory** |
| 2 | GET | `/api/material-types/{id}` | anyone (active) / admin (any) | **Details permitted for the current user** |
| 3 | POST | `/api/pickup-requests` | contributor | **Create a pickup request** |
| 4 | GET | `/api/pickup-requests?mine=1&status=&q=` | signed in | **Current user's authorized workflow records** |
| 5 | PATCH | `/api/pickup-requests/{id}` | owner / officer / admin | **Change status through an authorized action** |
| 6 | GET | `/api/pickup-requests/{id}` | owner / officer / admin | Request detail + status history |
| 7 | POST | `/api/collections` | assigned officer / admin | Confirm collection (atomic transaction) |
| 8 | PATCH | `/api/collections/{id}` | recording officer / admin | Correct a recorded quantity |
| 9 | GET / POST | `/api/collection-slots` | officer / admin | List / create collection slots |
| 10 | GET | `/api/summary?scope=mine\|all` | signed in (all: staff) | Contribution summary – confirmed quantities only |
| 11 | POST / PUT / DELETE | `/api/material-types[/{id}]` | admin | Directory CRUD |
| 12 | GET / PATCH | `/api/users[/{id}]` | admin | User list, change role / deactivate |
| 13 | GET | `/api/categories`, `/api/collection-points`, `/api/officers` | anyone / staff | Reference data |
| 14 | POST / GET | `/api/auth/register`, `/login`, `/logout`, `/me` | anyone | Account and session |

---

## 1. GET /api/material-types

Query parameters: `q` (≤80 chars, matches name, description, category), `category` (id), `point` (collection point id), `page`, `per_page` (≤50), `include_inactive=1` (admins only).

**Valid**
```http
GET /api/material-types?q=bottle
```
```json
200 OK
{"data":[{"id":10,"name":"Clear Glass Bottles","unit":"kg","description":"Flint glass jars and bottles.",
          "category":{"id":4,"name":"Glass","slug":"glass"},"is_active":true,"point_count":2}, …],
 "meta":{"total":4,"page":1,"per_page":20}}
```
Signed-in users additionally receive `handling_notes` and `min_pickup_qty`.

**Invalid**
```http
GET /api/material-types?category=1%20OR%201=1
```
```json
422 {"error":{"code":"validation_failed","message":"Please correct the highlighted fields.","fields":{"category":"Category must be a whole number."}}}
```

## 2. GET /api/material-types/{id}

| Viewer | Fields |
|---|---|
| Guest | id, name, unit, description, category, `accepted_at` (collection points) |
| Signed in | + `handling_notes`, `min_pickup_qty` |
| Admin | + `stats` {total_requests, pending, scheduled, collected, confirmed_qty}; can see inactive materials |

Invalid: `GET /api/material-types/999` → `404 not_found`. Evidence: `F06-material-detail-admin.txt`.

## 3. POST /api/pickup-requests

Contributors only. Body:

| Field | Rule |
|---|---|
| `material_type_id` | required, active material |
| `estimated_qty` | required, number > 0, ≤ 10000, ≥ material's `min_pickup_qty`, whole number for `item` units |
| `pickup_address` | required, 5–200 chars, no HTML |
| `preferred_date` | required, `YYYY-MM-DD`, today … +60 days |
| `notes` | optional, ≤ 500 chars (stored as text, output-escaped) |

**Valid**
```http
POST /api/pickup-requests
X-CSRF-Token: 3f9c…
{"material_type_id":1,"estimated_qty":5,"pickup_address":"5 Aminu Kano Cres, Wuse II","preferred_date":"2026-12-04","notes":"Blue sacks by the gate"}
```
```json
201 Created
Location: /api/pickup-requests/13
{"data":{"id":13,"reference":"PR-000013","status":"pending", …, "allowed_actions":["update","cancel"]}}
```

**Invalid** (`F08-create-request-422.txt`)
```json
422 {"error":{"code":"validation_failed","message":"Please correct the highlighted fields.",
     "fields":{"pickup_address":"Pickup address must be at least 5 characters.","preferred_date":"Preferred date cannot be in the past."}}}
```
Other rejections: no session → 401; officer/admin → 403; no CSRF header → 403 `csrf_invalid`.

## 4. GET /api/pickup-requests?mine=1

Returns requests with material, slot, collection and `allowed_actions` for the caller, plus `meta.status_counts`.
Contributors **always** get only their own records (even with `mine=0`). Officers/admins get every record unless `mine=1`; officers may add `assigned=1` (only their slots). Optional `status`, `q`.
Contributor phone numbers are returned to staff only.

Invalid: no session → `401 unauthenticated` (`S01-unauthenticated-401.txt`); `status=done` → 422.

## 5. PATCH /api/pickup-requests/{id}

Body `{"action": "...", ...}` (or `{"status": "..."}` which is mapped to the matching action).

| Action | Who | From → To | Extra fields |
|---|---|---|---|
| `update` | owning contributor | pending (details only) | estimated_qty, pickup_address, preferred_date, notes |
| `cancel` | owning contributor, admin | pending/scheduled → cancelled | note |
| `schedule` | officer (own slot), admin | pending/scheduled → scheduled | `slot_id` (upcoming, not full, depot accepts the material) |
| `reject` | officer, admin | pending/scheduled → rejected | `reason` (5–255) |
| `confirm` | assigned officer, admin | scheduled → collected | `collected_qty`, `remarks` (same transaction as `POST /api/collections`) |

**Valid**
```http
PATCH /api/pickup-requests/13
{"action":"schedule","slot_id":4}
```
```json
200 {"data":{"id":13,"status":"scheduled","slot":{"id":4,"date":"2026-12-04","start":"09:00","end":"12:00","officer":"Musa Officer","point":"Wuse Green Depot"}, …}}
```

**Invalid**
| Request | Response |
|---|---|
| Officer schedules into another officer's slot | `403 forbidden` |
| Slot's depot does not accept the material | `422` `fields.slot_id` |
| `{"action":"cancel"}` on a collected request | `409 conflict` "A collected request cannot be changed to cancelled." |
| Contributor `{"status":"collected"}` on own request | `403` |
| Another contributor's id | `404` (`S03-other-users-record-404.txt`) |

## 7. POST /api/collections – protected transaction

```http
POST /api/collections
{"request_id":13,"collected_qty":4.8,"remarks":"Weighed at gate"}
```
Inside one InnoDB transaction (`CollectionService::confirm`):
1. re-read the actor's role and `is_active` from `users` (shared lock) – must be an active officer/admin;
2. `SELECT … FOR UPDATE` the request (serialises concurrent confirmations);
3. reject if the actor is the request's contributor (separation of duties);
4. require status `scheduled`;
5. require the actor to be the slot's assigned officer (or admin);
6. `INSERT collections`, `UPDATE pickup_requests SET status='collected'`, `INSERT request_status_history`; `COMMIT` (any failure → `ROLLBACK`).

Responses: `201` with the updated request · `403` contributor / unassigned officer / own request · `409` already collected or not scheduled · `422` invalid quantity. `collections.request_id` is also `UNIQUE`, so a second row is impossible even outside the application.

## 8. PATCH /api/collections/{id}
Body `{"collected_qty": 12.0, "remarks": "reason ≥ 5 chars"}`. Only the officer who recorded it or an admin; contributors always `403` (`F15-contributor-alter-qty-403.txt`). The change is written to the history table.

## 10. GET /api/summary
`scope=mine` (default for contributors) or `scope=all` (officers/admins; contributors → 403).
Built exclusively from the `v_confirmed_contributions` view (collections ⨝ requests ⨝ materials ⨝ categories ⨝ users, `status='collected'`). Returns `totals`, `by_category`, `by_material`, `recent`, and for `all` `top_contributors`.

## SOAP equivalent
`GetPickupStatus(requestId)` at `/soap/server.php` (contract `?wsdl`) applies the same access rules as `GET /api/pickup-requests/{id}`. See [`soap/`](../soap/).
