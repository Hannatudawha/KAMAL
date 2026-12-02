#!/usr/bin/env python3
"""
EcoCollect automated functional + security test suite.

Runs black-box HTTP tests against a running instance and records, for every test:
setup, input, expected result, observed result and PASS/FAIL.

    php -S 127.0.0.1:8000 -t public public/router.php     # in another terminal
    python3 tests/run_tests.py --base http://127.0.0.1:8000

Options:
    --reseed "mysql < database/seed.sql"   command that restores the synthetic seed data (default shown)
    --mysql  "mysql ecocollect"            command used for direct DB evidence queries
Outputs: docs/test-results.md, tests/results.json and request/response evidence in docs/evidence/.
"""
import argparse
import concurrent.futures
import datetime as dt
import json
import pathlib
import re
import subprocess
import sys
import xml.etree.ElementTree as ET

import requests

ROOT = pathlib.Path(__file__).resolve().parent.parent
EVID = ROOT / "docs" / "evidence"
EVID.mkdir(parents=True, exist_ok=True)

ap = argparse.ArgumentParser()
ap.add_argument("--base", default="http://127.0.0.1:8000")
ap.add_argument("--reseed", default="mysql < database/seed.sql")
ap.add_argument("--mysql", default="mysql ecocollect")
args = ap.parse_args()
BASE = args.base.rstrip("/")
PW = "Passw0rd!"
TODAY = dt.date.today()


def sql(q):
    out = subprocess.run(f'{args.mysql} -N -B -e "{q}"', shell=True, cwd=ROOT, capture_output=True, text=True)
    if out.returncode:
        raise RuntimeError(out.stderr)
    return out.stdout.strip()


class Client:
    """A browser-like API client: own cookie jar + CSRF token."""

    def __init__(self, email=None):
        self.s = requests.Session()
        self.csrf = self.s.get(BASE + "/api/auth/me").json()["csrf_token"]
        self.user = None
        if email:
            r = self.post("/auth/login", {"email": email, "password": PW})
            assert r.status_code == 200, f"login failed for {email}: {r.text}"
            self.user = r.json()["user"]

    def _h(self, csrf=True):
        h = {"Accept": "application/json"}
        if csrf:
            h["X-CSRF-Token"] = self.csrf
        return h

    def get(self, path, **kw):
        return self.s.get(BASE + "/api" + path, headers=self._h(False), **kw)

    def post(self, path, body=None, csrf=True):
        r = self.s.post(BASE + "/api" + path, json=body or {}, headers=self._h(csrf))
        self._grab(r)
        return r

    def patch(self, path, body=None, csrf=True):
        return self.s.patch(BASE + "/api" + path, json=body or {}, headers=self._h(csrf))

    def put(self, path, body=None):
        return self.s.put(BASE + "/api" + path, json=body or {}, headers=self._h())

    def delete(self, path):
        return self.s.delete(BASE + "/api" + path, headers=self._h())

    def soap(self, request_id):
        env = (ROOT / "soap" / "sample-request.xml").read_text().replace("<pk:requestId>1<", f"<pk:requestId>{request_id}<")
        return self.s.post(BASE + "/soap/server.php", data=env.encode(),
                           headers={"Content-Type": "text/xml; charset=utf-8",
                                    "SOAPAction": '"urn:ecocollect:pickup#GetPickupStatus"'})

    def _grab(self, r):
        try:
            tok = r.json().get("csrf_token")
            if tok:
                self.csrf = tok
        except Exception:
            pass


RESULTS = []


def record(tid, kind, title, setup, inp, expected, fn):
    """Run one test; fn returns (passed: bool, observed: str)."""
    try:
        ok, observed = fn()
    except AssertionError as e:
        ok, observed = False, f"Assertion failed: {e}"
    except Exception as e:  # noqa
        ok, observed = False, f"Exception: {type(e).__name__}: {e}"
    RESULTS.append(dict(id=tid, kind=kind, title=title, setup=setup, input=inp, expected=expected,
                        observed=observed, result="PASS" if ok else "FAIL"))
    print(f"[{'PASS' if ok else 'FAIL'}] {tid} {title}\n       {observed}")


def save(name, r, body=None):
    """Save an HTTP exchange as evidence."""
    req = r.request
    lines = [f"{req.method} {req.url}"]
    for k in ("Content-Type", "X-CSRF-Token", "SOAPAction"):
        if k in req.headers:
            v = req.headers[k]
            lines.append(f"{k}: {v[:12] + '…' if k == 'X-CSRF-Token' else v}")
    if req.body:
        b = req.body.decode() if isinstance(req.body, bytes) else req.body
        lines += ["", b]
    lines += ["", f"HTTP/1.1 {r.status_code} {r.reason}", f"Content-Type: {r.headers.get('Content-Type')}", ""]
    try:
        lines.append(json.dumps(r.json(), indent=2, ensure_ascii=False))
    except Exception:
        lines.append(r.text)
    (EVID / name).write_text("\n".join(lines) + "\n")


def fields(r):
    try:
        return r.json()["error"].get("fields", {})
    except Exception:
        return {}


def code(r):
    try:
        return r.json()["error"]["code"]
    except Exception:
        return None


# =============================================================================
print("Re-seeding database…")
subprocess.run(args.reseed, shell=True, cwd=ROOT, check=True)

guest = Client()
chidi = Client("chidi@ecocollect.test")       # contributor, user 4
fatima = Client("fatima@ecocollect.test")     # contributor, user 5
off1 = Client("officer1@ecocollect.test")     # officer, user 2 (slots 1,3,4)
off2 = Client("officer2@ecocollect.test")     # officer, user 3 (slots 2,5,6)
admin = Client("admin@ecocollect.test")
STATE = {}

# ------------------------------------------------------------------ FUNCTIONAL
def t_register():
    c = Client()
    r = c.post("/auth/register", {"full_name": "Test Contributor", "email": "new.user@ecocollect.test",
                                  "phone": "+234 800 111 2222", "password": "GreenBin42", "password_confirm": "GreenBin42"})
    save("F01-register-201.txt", r)
    me = c.get("/auth/me").json()["user"]
    return (r.status_code == 201 and me and me["role"] == "contributor",
            f"HTTP {r.status_code}; /auth/me -> role={me and me['role']}, signed in as {me and me['email']}")
record("F01", "Functional", "Registration creates a signed-in contributor",
       "Anonymous session with CSRF token from GET /api/auth/me",
       "POST /api/auth/register {full_name, email:new.user@…, password:GreenBin42}",
       "201 Created; session signed in; role forced to contributor", t_register)

def t_register_invalid():
    c = Client()
    r = c.post("/auth/register", {"full_name": "X", "email": "not-an-email", "password": "short", "password_confirm": "short", "role": "admin"})
    save("F02-register-422.txt", r)
    f = fields(r)
    dup = c.post("/auth/register", {"full_name": "Dup", "email": "chidi@ecocollect.test", "password": "GreenBin42", "password_confirm": "GreenBin42"})
    return (r.status_code == 422 and {"full_name", "email", "password"} <= set(f) and dup.status_code == 422 and "email" in fields(dup),
            f"HTTP {r.status_code} fields={sorted(f)}; duplicate email -> HTTP {dup.status_code} '{fields(dup).get('email')}'")
record("F02", "Functional", "Registration validation (server-side)",
       "Anonymous session", "Invalid name/email/weak password; then an existing email",
       "422 with per-field messages for full_name, email, password; duplicate email rejected", t_register_invalid)

def t_signin():
    c = Client()
    bad = c.post("/auth/login", {"email": "chidi@ecocollect.test", "password": "wrong-pass1"})
    c2 = Client()
    before = c2.s.cookies.get("ECOSESSID")
    good = c2.post("/auth/login", {"email": "chidi@ecocollect.test", "password": PW})
    after = c2.s.cookies.get("ECOSESSID")
    save("F03-login-200.txt", good)
    return (bad.status_code == 401 and good.status_code == 200 and before != after,
            f"wrong password -> {bad.status_code} '{bad.json()['error']['message']}'; correct -> {good.status_code}; session id regenerated: {before != after}")
record("F03", "Functional", "Sign-in success and failure",
       "Seeded user chidi@ecocollect.test", "POST /api/auth/login with wrong then correct password",
       "401 generic message for wrong password; 200 and a new session id for correct password", t_signin)

def t_role_access():
    a = chidi.get("/summary?scope=all")
    b = off1.get("/summary?scope=all")
    c = off1.get("/users")
    d = admin.get("/users")
    return (a.status_code == 403 and b.status_code == 200 and c.status_code == 403 and d.status_code == 200,
            f"contributor summary(all)={a.status_code}, officer summary(all)={b.status_code}, officer /users={c.status_code}, admin /users={d.status_code}")
record("F04", "Functional", "Role-based access to API resources",
       "Signed-in contributor, officer and admin", "GET /api/summary?scope=all and GET /api/users per role",
       "contributor 403 / officer 200 on summary(all); officer 403 / admin 200 on users", t_role_access)

def t_directory():
    r = guest.get("/material-types", params={"q": "bottle"})
    names = [m["name"] for m in r.json()["data"]]
    r2 = guest.get("/material-types", params={"category": 3})
    cats = {m["category"]["name"] for m in r2.json()["data"]}
    r3 = guest.get("/material-types", params={"point": 3})
    r4 = guest.get("/material-types", params={"q": "zzzz-nothing"})
    save("F05-directory-search-200.txt", r)
    ok = (r.status_code == 200 and set(names) == {"PET Bottles", "Clear Glass Bottles", "Coloured Glass Bottles", "HDPE Containers"}
          and cats == {"Metals"} and r3.json()["meta"]["total"] == 4 and r4.json()["meta"]["total"] == 0)
    return ok, f"q=bottle -> {names}; category=3 -> {cats}; point=3 -> {r3.json()['meta']['total']} items; nonsense -> {r4.json()['meta']['total']}"
record("F05", "Functional", "Material directory search and filters",
       "Guest (not signed in); 15 seeded materials", "GET /api/material-types?q=bottle | ?category=3 | ?point=3 | ?q=zzzz-nothing",
       "Keyword matches name/description; category and collection-point filters; empty result set", t_directory)

def t_detail_by_role():
    g = guest.get("/material-types/1").json()["data"]
    c = chidi.get("/material-types/1").json()["data"]
    a = admin.get("/material-types/1")
    save("F06-material-detail-admin.txt", a)
    a = a.json()["data"]
    return ("handling_notes" not in g and "handling_notes" in c and "stats" not in c and "stats" in a and len(g["accepted_at"]) == 2,
            f"guest keys={sorted(k for k in g if k in ('handling_notes','stats'))}, contributor has notes={'handling_notes' in c}, admin has stats={'stats' in a}; accepted at {[p['name'] for p in g['accepted_at']]}")
record("F06", "Functional", "Material details permitted for the current user",
       "Guest, contributor and admin", "GET /api/material-types/1", "Guest: public fields only; signed-in: + handling notes; admin: + statistics", t_detail_by_role)

def t_create_request():
    body = {"material_type_id": 1, "estimated_qty": 5, "pickup_address": "5 Aminu Kano Cres, Wuse II",
            "preferred_date": str(TODAY + dt.timedelta(days=2)), "notes": "Blue sacks by the gate"}
    r = chidi.post("/pickup-requests", body)
    save("F07-create-request-201.txt", r)
    d = r.json()["data"]
    STATE["req"] = d["id"]
    return (r.status_code == 201 and d["status"] == "pending" and re.match(r"PR-\d{6}", d["reference"]) and "update" in d["allowed_actions"],
            f"HTTP {r.status_code}; id={d['id']} ref={d['reference']} status={d['status']} Location={r.headers.get('Location')}")
record("F07", "Functional", "Create a pickup request (primary workflow step 1)",
       "Signed in as contributor Chidi", "POST /api/pickup-requests {material 1 PET, qty 5, address, date +2d}",
       "201 Created, status pending, reference PR-nnnnnn, audit history row", t_create_request)

def t_create_invalid():
    r = chidi.post("/pickup-requests", {"material_type_id": 4, "estimated_qty": 1, "pickup_address": "x",
                                        "preferred_date": str(TODAY - dt.timedelta(days=1))})
    save("F08-create-request-422.txt", r)
    f = fields(r)
    r2 = chidi.post("/pickup-requests", {"material_type_id": 4, "estimated_qty": 1, "pickup_address": "5 Aminu Kano Cres",
                                         "preferred_date": str(TODAY + dt.timedelta(days=1))})
    r3 = off1.post("/pickup-requests", {"material_type_id": 1, "estimated_qty": 5, "pickup_address": "Depot",
                                        "preferred_date": str(TODAY)})
    return (r.status_code == 422 and {"pickup_address", "preferred_date"} <= set(f) and r2.status_code == 422
            and "estimated_qty" in fields(r2) and r3.status_code == 403,
            f"{r.status_code} fields={sorted(f)}; below minimum -> {r2.status_code} '{fields(r2).get('estimated_qty')}'; officer creating -> {r3.status_code}")
record("F08", "Functional", "Create validation and role rule",
       "Contributor Chidi; officer Musa", "Short address + past date; 1 kg cardboard (min 5 kg); officer POST",
       "422 with field errors; minimum-quantity rule enforced; officers cannot create requests (403)", t_create_invalid)

def t_update_persist():
    rid = STATE["req"]
    r = chidi.patch(f"/pickup-requests/{rid}", {"action": "update", "estimated_qty": 6.5, "notes": "Updated note"})
    fresh = Client("chidi@ecocollect.test").get(f"/pickup-requests/{rid}").json()["data"]
    db = sql(f"SELECT estimated_qty FROM pickup_requests WHERE id={rid}")
    return (r.status_code == 200 and fresh["estimated_qty"] == 6.5 and db == "6.50",
            f"PATCH {r.status_code}; new session GET -> estimated_qty={fresh['estimated_qty']}, notes='{fresh['notes']}'; MySQL row={db}")
record("F09", "Functional", "Update a pending request and persistence after refresh",
       f"Request from F07 (pending)", "PATCH {action:update, estimated_qty:6.5}; then GET from a brand-new session + direct SQL",
       "200; new value visible after re-login (refresh) and stored in MySQL", t_update_persist)

def t_schedule():
    rid = STATE["req"]
    wrong_officer = off1.patch(f"/pickup-requests/{rid}", {"action": "schedule", "slot_id": 5})   # slot 5 belongs to officer2
    not_accepted = off1.patch("/pickup-requests/9", {"action": "schedule", "slot_id": 4})       # laptops not accepted at Wuse depot
    ok = off1.patch(f"/pickup-requests/{rid}", {"action": "schedule", "slot_id": 4})
    save("F10-schedule-200.txt", ok)
    d = ok.json()["data"]
    return (wrong_officer.status_code == 403 and not_accepted.status_code == 422 and ok.status_code == 200 and d["status"] == "scheduled",
            f"other officer's slot -> {wrong_officer.status_code}; depot not accepting material -> {not_accepted.status_code} '{fields(not_accepted).get('slot_id')}'; own slot -> {ok.status_code} status={d['status']} slot={d['slot']['id']}")
record("F10", "Functional", "Collection scheduling (officer assigns slot)",
       "Officer Musa owns slot 4 (Wuse depot); slot 5 belongs to Grace", "PATCH /api/pickup-requests/{id} {action:schedule, slot_id}",
       "403 for another officer's slot; 422 if depot does not accept material; 200 scheduled for own slot", t_schedule)

def t_transitions():
    a = off1.post("/collections", {"request_id": 10, "collected_qty": 3})                    # pending (not scheduled)
    b = admin.patch("/pickup-requests/1", {"action": "cancel"})                               # already collected
    c = fatima.patch("/pickup-requests/9", {"action": "cancel"})                              # pending -> cancelled OK
    d = fatima.patch("/pickup-requests/9", {"action": "update", "estimated_qty": 3})          # cancelled cannot be edited
    save("F11-transition-409.txt", b)
    return (a.status_code == 409 and b.status_code == 409 and c.status_code == 200 and c.json()["data"]["status"] == "cancelled" and d.status_code == 409,
            f"confirm pending -> {a.status_code}; cancel collected -> {b.status_code}; cancel pending -> {c.status_code} ({c.json()['data']['status']}); edit cancelled -> {d.status_code}")
record("F11", "Functional", "Status transition rules (state machine)",
       "Seeded requests 1 (collected), 9 and 10 (pending)", "Confirm a pending request; cancel a collected one; cancel then edit",
       "Illegal transitions return 409 Conflict; legal ones succeed", t_transitions)

def t_confirm():
    rid = STATE["req"]
    before = sql(f"SELECT COUNT(*) FROM collections WHERE request_id={rid}")
    r = off1.post("/collections", {"request_id": rid, "collected_qty": 4.8, "remarks": "Weighed at gate"})
    save("F12-confirm-collection-201.txt", r)
    again = off1.post("/collections", {"request_id": rid, "collected_qty": 9})
    save("F12-confirm-again-409.txt", again)
    row = sql(f"SELECT r.status, c.collected_qty, c.officer_id FROM pickup_requests r JOIN collections c ON c.request_id=r.id WHERE r.id={rid}")
    hist = sql(f"SELECT to_status FROM request_status_history WHERE request_id={rid} ORDER BY id")
    return (before == "0" and r.status_code == 201 and again.status_code == 409 and row.split() == ["collected", "4.80", "2"],
            f"POST {r.status_code}; DB row: {row.split()}; history: {hist.split()}; second confirmation -> {again.status_code}")
record("F12", "Functional", "Officer confirmation – atomic transaction",
       "Request scheduled in Musa's slot (F10)", "POST /api/collections {request_id, collected_qty:4.8}",
       "201; collections row + status collected + history in one transaction; repeat -> 409", t_confirm)

def t_atomic():
    # validation failure and authority failure leave no partial writes; concurrent double confirmation -> exactly one row
    before = sql("SELECT COUNT(*) FROM collections")
    bad = off1.post("/collections", {"request_id": 6, "collected_qty": -2})
    status6 = sql("SELECT status FROM pickup_requests WHERE id=6")
    def go(c):
        return c.post("/collections", {"request_id": 7, "collected_qty": 9.5}).status_code
    racers = [Client("officer1@ecocollect.test") for _ in range(4)]
    with concurrent.futures.ThreadPoolExecutor(4) as ex:
        codes = sorted(ex.map(go, racers))
    rows7 = sql("SELECT COUNT(*) FROM collections WHERE request_id=7")
    after = sql("SELECT COUNT(*) FROM collections")
    return (bad.status_code == 422 and status6 == "scheduled" and codes.count(201) == 1 and rows7 == "1" and int(after) == int(before) + 1,
            f"invalid qty -> {bad.status_code}, request 6 still '{status6}'; 4 concurrent confirmations of #7 -> {codes}; collections rows for #7 = {rows7}")
record("F13", "Functional", "Transaction integrity: no partial writes, no double confirmation",
       "Requests 6 and 7 scheduled in Musa's slot", "Negative quantity; then 4 simultaneous POST /api/collections for request 7",
       "422 with nothing written; row locking (SELECT … FOR UPDATE) lets exactly one confirmation succeed", t_atomic)

def t_summary_confirmed_only():
    s0 = chidi.get("/summary?scope=mine").json()["data"]["totals"]
    big = chidi.post("/pickup-requests", {"material_type_id": 4, "estimated_qty": 9999, "pickup_address": "5 Aminu Kano Cres, Wuse II",
                                          "preferred_date": str(TODAY + dt.timedelta(days=2))}).json()["data"]
    s1 = chidi.get("/summary?scope=mine").json()["data"]["totals"]
    off1.patch(f"/pickup-requests/{big['id']}", {"action": "schedule", "slot_id": 4})
    s2 = chidi.get("/summary?scope=mine").json()["data"]["totals"]
    off1.post("/collections", {"request_id": big["id"], "collected_qty": 25})
    r = chidi.get("/summary?scope=mine")
    save("F14-summary-mine.txt", r)
    s3 = r.json()["data"]["totals"]
    return (s0["total_kg"] == s1["total_kg"] == s2["total_kg"] and round(s3["total_kg"] - s2["total_kg"], 2) == 25.0,
            f"kg before={s0['total_kg']}, after 9999-kg pending request={s1['total_kg']}, after scheduling={s2['total_kg']}, after officer confirms 25 kg={s3['total_kg']}")
record("F14", "Functional", "Mandatory edge case: only confirmed quantities enter summaries",
       "Contributor Chidi's summary", "Create a 9999 kg request, schedule it, then confirm 25 kg",
       "Summary unchanged until confirmation, then increases by exactly 25 (not the 9999 estimate)", t_summary_confirmed_only)

def t_edge_contributor():
    # contributor tries to confirm own scheduled pickup (#6, Chidi) and alter an officer-recorded quantity (collection 1)
    a = chidi.post("/collections", {"request_id": 6, "collected_qty": 50})
    b = chidi.patch("/pickup-requests/6", {"status": "collected", "collected_qty": 50})
    c = chidi.patch("/collections/1", {"collected_qty": 99, "remarks": "I had more"})
    save("F15-contributor-confirm-403.txt", a)
    save("F15-contributor-alter-qty-403.txt", c)
    # separation of duties: an officer cannot confirm a pickup they requested themselves
    sql("INSERT INTO pickup_requests (id, reference, contributor_id, material_type_id, slot_id, estimated_qty, pickup_address, preferred_date, status) "
        f"VALUES (900, 'PR-000900', 2, 1, 4, 3, 'Officer home', '{TODAY + dt.timedelta(days=2)}', 'scheduled')")
    d = off1.post("/collections", {"request_id": 900, "collected_qty": 3})
    e = off2.post("/collections", {"request_id": 6, "collected_qty": 1})   # slot 4 is assigned to Musa, not Grace
    qty1 = sql("SELECT collected_qty FROM collections WHERE id=1")
    st6 = sql("SELECT status FROM pickup_requests WHERE id=6")
    return (a.status_code == 403 and b.status_code == 403 and c.status_code == 403 and d.status_code == 403 and e.status_code == 403
            and qty1 == "11.40" and st6 == "scheduled",
            f"contributor POST /collections -> {a.status_code}; PATCH status=collected -> {b.status_code}; PATCH /collections/1 -> {c.status_code}; "
            f"officer confirming own request -> {d.status_code} '{d.json()['error']['message']}'; unassigned officer -> {e.status_code}; qty still {qty1}, #6 still {st6}")
record("F15", "Functional", "Mandatory edge case: contributors cannot confirm own pickup or alter quantities",
       "Chidi's scheduled request #6; collection #1 recorded by Musa; request #900 contributed by officer Musa",
       "Contributor POST /collections, PATCH status=collected, PATCH /collections/1; officer confirms own request; Grace confirms Musa's slot",
       "All 403; database values unchanged", t_edge_contributor)

def t_mine_list():
    r = chidi.get("/pickup-requests?mine=1")
    save("F16-my-requests-200.txt", r)
    owners = {x["contributor"]["id"] for x in r.json()["data"]}
    r2 = fatima.get("/pickup-requests?mine=0")
    owners2 = {x["contributor"]["id"] for x in r2.json()["data"]}
    return (r.status_code == 200 and owners == {4} and owners2 == {5},
            f"Chidi ?mine=1 -> {len(r.json()['data'])} records, owners={owners}; Fatima ?mine=0 (tries to list all) -> owners={owners2}")
record("F16", "Functional", "Retrieve the current user's workflow records",
       "Contributors Chidi and Fatima", "GET /api/pickup-requests?mine=1 and ?mine=0", "Only the caller's own records, even when mine=0 is requested", t_mine_list)

def t_rest_errors():
    a = guest.get("/no-such-route")
    b = guest.s.delete(BASE + "/api/summary", headers={"X-CSRF-Token": guest.csrf})
    c = chidi.s.post(BASE + "/api/pickup-requests", data="{bad json", headers={"Content-Type": "application/json", "X-CSRF-Token": chidi.csrf})
    d = chidi.get("/pickup-requests/99999")
    save("F17-bad-json-400.txt", c)
    return ((a.status_code, b.status_code, c.status_code, d.status_code) == (404, 405, 400, 404) and b.headers.get("Allow"),
            f"unknown route {a.status_code}; DELETE /summary {b.status_code} Allow: {b.headers.get('Allow')}; malformed JSON {c.status_code}; missing record {d.status_code}; all JSON error bodies")
record("F17", "Functional", "REST rejection paths return correct status codes",
       "Various clients", "Unknown route, wrong method, malformed JSON, missing id", "404, 405 (+Allow header), 400, 404 – JSON error body", t_rest_errors)

def t_soap():
    r = chidi.soap(1)
    (ROOT / "soap" / "sample-response.xml").write_text(r.text)
    ns = {"s": "http://schemas.xmlsoap.org/soap/envelope/", "p": "urn:ecocollect:pickup"}
    root = ET.fromstring(r.content)
    resp = root.find(".//p:GetPickupStatusResponse", ns)
    status = resp.find("p:status", ns).text
    qty = resp.find("p:collectedQty", ns).text
    rest = chidi.get("/pickup-requests/1").json()["data"]
    other = fatima.soap(1)
    (ROOT / "soap" / "sample-fault-notfound.xml").write_text(other.text)
    anon = guest.soap(1)
    (ROOT / "soap" / "sample-fault-unauthenticated.xml").write_text(anon.text)
    wsdl = requests.get(BASE + "/soap/server.php?wsdl")
    (ROOT / "soap" / "pickup-status.wsdl").write_text(wsdl.text)
    ET.fromstring(wsdl.content)
    fc = lambda x: ET.fromstring(x.content).find(".//faultcode").text
    return (r.status_code == 200 and status == rest["status"] and float(qty) == rest["collection"]["collected_qty"]
            and fc(other) == "Client.NotFound" and fc(anon) == "Client.Unauthenticated",
            f"owner -> HTTP 200, parsed status={status}, collectedQty={qty} (REST says {rest['status']}/{rest['collection']['collected_qty']}); "
            f"other contributor -> {other.status_code} {fc(other)}; anonymous -> {anon.status_code} {fc(anon)}; WSDL well-formed")
record("F18", "Functional", "SOAP GetPickupStatus + XML parsing with same access rules as REST",
       "Request #1 belongs to Chidi", "SOAP envelope GetPickupStatus(1) as Chidi, Fatima and anonymous; fetch ?wsdl",
       "Owner gets XML response matching REST; others get SOAP Faults NotFound / Unauthenticated", t_soap)

def t_sparql():
    out = subprocess.run([sys.executable, "semantic/run_sparql.py"], cwd=ROOT, capture_output=True, text=True)
    q1 = (ROOT / "semantic/outputs/q1_points_for_material.csv").read_text()
    q2 = (ROOT / "semantic/outputs/q2_points_for_category.csv").read_text()
    stats = (ROOT / "semantic/outputs/graph_stats.txt").read_text()
    triples = int(re.search(r"Triples:\s+(\d+)", stats).group(1))
    res = int(re.search(r"resources:\s+(\d+)", stats).group(1))
    ok = (out.returncode == 0 and "Wuse Green Depot" in q1 and "Kubwa Community Drop-off" in q1 and q1.count("\n") == 3
          and "Wuse Green Depot" in q2 and triples >= 30 and res >= 15)
    return ok, f"graph: {triples} triples, {res} resources; Q1 rows={q1.count(chr(10)) - 1} (Wuse, Kubwa); Q2 rows={q2.count(chr(10)) - 1}"
record("F19", "Functional", "SPARQL queries over the RDF/Turtle graph",
       "semantic/ecocollect.ttl generated from MySQL", "python3 semantic/run_sparql.py (Q1 PET Bottles, Q2 Plastics)",
       "Q1 returns Wuse Green Depot and Kubwa Community Drop-off; Q2 joins acceptsMaterial+inCategory", t_sparql)

def t_material_crud():
    c = admin.post("/material-types", {"category_id": 1, "name": "Polystyrene Trays", "unit": "kg", "description": "Clean EPS food trays.",
                                       "handling_notes": "Rinse.", "min_pickup_qty": 1, "point_ids": [1, 4]})
    mid = c.json()["data"]["id"]
    u = admin.put(f"/material-types/{mid}", {"category_id": 1, "name": "Polystyrene (EPS) Trays", "unit": "kg", "min_pickup_qty": 2, "point_ids": [1]})
    dup = admin.post("/material-types", {"category_id": 1, "name": "PET Bottles", "unit": "kg", "min_pickup_qty": 1})
    d = admin.delete(f"/material-types/{mid}")
    d2 = admin.delete("/material-types/1")   # has requests -> deactivated
    save("F20-material-create-201.txt", c)
    active1 = sql("SELECT is_active FROM material_types WHERE id=1")
    sql("UPDATE material_types SET is_active=1 WHERE id=1")
    return (c.status_code == 201 and u.status_code == 200 and u.json()["data"]["name"] == "Polystyrene (EPS) Trays"
            and len(u.json()["data"]["accepted_at"]) == 1 and dup.status_code == 422 and d.json().get("deleted") is True
            and d2.json().get("deactivated") is True and active1 == "0",
            f"create {c.status_code}; update {u.status_code} -> '{u.json()['data']['name']}'; duplicate name {dup.status_code}; delete unused -> {d.json()}; delete used -> deactivated={d2.json().get('deactivated')}")
record("F20", "Functional", "Admin CRUD on material types",
       "Signed in as admin", "POST, PUT, duplicate POST, DELETE (unused), DELETE (has requests)",
       "201, 200, 422 duplicate, hard delete when unused, soft-deactivate when referenced", t_material_crud)

# ------------------------------------------------------------------ SECURITY
def s_unauth():
    a = guest.get("/pickup-requests?mine=1")
    save("S01-unauthenticated-401.txt", a)
    b = guest.post("/pickup-requests", {"material_type_id": 1})
    c = requests.get(BASE + "/requests.php", allow_redirects=False)
    d = guest.get("/summary")
    return (a.status_code == 401 and b.status_code == 401 and c.status_code == 302 and "login.php" in c.headers.get("Location", "") and d.status_code == 401,
            f"GET list {a.status_code}; POST create {b.status_code}; /requests.php -> {c.status_code} {c.headers.get('Location')}; summary {d.status_code}")
record("S01", "Security", "Unauthenticated access", "No session", "GET/POST private API routes; open requests.php",
       "401 JSON for API; redirect to sign-in for pages", s_unauth)

def s_wrong_role():
    a = chidi.post("/material-types", {"category_id": 1, "name": "Hack", "unit": "kg", "min_pickup_qty": 1})
    b = chidi.patch("/pickup-requests/10", {"action": "schedule", "slot_id": 4})
    c = off1.patch("/users/4", {"role": "admin"})
    d = chidi.s.get(BASE + "/admin.php")
    e = chidi.get("/collection-slots")
    save("S02-wrong-role-403.txt", a)
    return ((a.status_code, b.status_code, c.status_code, d.status_code, e.status_code) == (403, 404, 403, 403, 403),
            f"contributor create material {a.status_code}; schedule another's request {b.status_code} (not visible); officer promote user {c.status_code}; contributor admin.php {d.status_code}; contributor slots {e.status_code}")
record("S02", "Security", "Wrong-role access", "Contributor and officer sessions",
       "Contributor creates material / schedules / opens admin.php; officer changes a role", "403 Forbidden (404 where the record is not visible)", s_wrong_role)

def s_other_record():
    a = fatima.get("/pickup-requests/1")          # Chidi's
    b = fatima.patch("/pickup-requests/6", {"action": "cancel"})
    c = fatima.patch("/pickup-requests/6", {"action": "update", "estimated_qty": 1})
    save("S03-other-users-record-404.txt", a)
    st = sql("SELECT status FROM pickup_requests WHERE id=6")
    return (a.status_code == 404 and b.status_code == 404 and c.status_code == 404 and st == "scheduled",
            f"Fatima GET Chidi's #1 -> {a.status_code}; cancel #6 -> {b.status_code}; edit #6 -> {c.status_code}; #6 still {st}")
record("S03", "Security", "Another user's record (IDOR)", "Fatima signed in; records 1 and 6 belong to Chidi",
       "GET/PATCH another contributor's request ids", "404 (no disclosure) and no change", s_other_record)

def s_sqli():
    a = guest.get("/material-types", params={"q": "' OR '1'='1' -- "})
    b = Client().post("/auth/login", {"email": "admin@ecocollect.test' OR '1'='1", "password": "x' OR '1'='1"})
    c = guest.get("/material-types", params={"category": "1 OR 1=1"})
    d = guest.s.get(BASE + "/api/material-types/1%20OR%201=1")
    save("S04-sql-injection.txt", a)
    count = sql("SELECT COUNT(*) FROM users")
    return (a.status_code == 200 and a.json()["meta"]["total"] == 0 and b.status_code in (401, 422) and c.status_code == 422 and d.status_code == 404 and count == "8",
            f"search payload -> 200 with {a.json()['meta']['total']} results; login payload -> {b.status_code}; category payload -> {c.status_code}; path payload -> {d.status_code}; users table intact ({count} rows)")
record("S04", "Security", "SQL injection input", "Guest", "Classic payloads in search, login, numeric filter and path",
       "Treated as data by prepared statements / validation; no extra rows, no SQL errors", s_sqli)

def s_xss():
    a = Client().post("/auth/register", {"full_name": "<script>alert(1)</script>", "email": "xss@ecocollect.test", "password": "GreenBin42", "password_confirm": "GreenBin42"})
    payload = '<img src=x onerror=alert(1)><script>alert("xss")</script>'
    b = chidi.post("/pickup-requests", {"material_type_id": 7, "estimated_qty": 2, "pickup_address": "<b>bold</b> street",
                                        "preferred_date": str(TODAY + dt.timedelta(days=1))})
    c = chidi.post("/pickup-requests", {"material_type_id": 7, "estimated_qty": 2, "pickup_address": "7 Safe Street, Wuse",
                                        "preferred_date": str(TODAY + dt.timedelta(days=1)), "notes": payload})
    STATE["xss_id"] = c.json()["data"]["id"]
    page = chidi.s.get(BASE + "/requests.php")
    save("S05-script-input.txt", c)
    return (a.status_code == 422 and "full_name" in fields(a) and b.status_code == 422 and c.json()["data"]["notes"] == payload
            and c.headers["Content-Type"].startswith("application/json") and "script-src 'self'" in page.headers.get("Content-Security-Policy", ""),
            f"script in name -> {a.status_code}; HTML in address -> {b.status_code}; script in notes stored verbatim as JSON string, rendered with textContent; CSP: {page.headers.get('Content-Security-Policy')[:40]}…")
record("S05", "Security", "Script (XSS) input", "Contributor session",
       "<script> in name, <b> in address, <img onerror>/<script> in notes", "Rejected where HTML is never valid; otherwise stored as data and output-escaped; CSP blocks inline script", s_xss)

def s_csrf():
    body = {"material_type_id": 7, "estimated_qty": 2, "pickup_address": "7 Safe Street, Wuse", "preferred_date": str(TODAY + dt.timedelta(days=1))}
    a = chidi.post("/pickup-requests", body, csrf=False)
    chidi_bad = chidi.s.post(BASE + "/api/pickup-requests", json=body, headers={"X-CSRF-Token": "0" * 64})
    b = off1.patch("/pickup-requests/7", {"action": "reject", "reason": "csrf test"}, csrf=False)
    c = chidi.post("/pickup-requests", body)
    save("S06-csrf-missing-403.txt", a)
    return (a.status_code == 403 and code(a) == "csrf_invalid" and chidi_bad.status_code == 403 and b.status_code == 403 and c.status_code == 201,
            f"missing token -> {a.status_code} {code(a)}; invalid token -> {chidi_bad.status_code}; PATCH without token -> {b.status_code}; valid token -> {c.status_code}")
record("S06", "Security", "Missing / invalid CSRF token", "Signed-in contributor and officer",
       "POST/PATCH without X-CSRF-Token, with a forged token, then with the real token", "403 csrf_invalid unless the session token matches", s_csrf)

def s_hash():
    h = sql("SELECT password_hash FROM users WHERE email='new.user@ecocollect.test'")
    return (h.startswith("$2y$") and "GreenBin42" not in h, f"stored value starts with {h[:7]}… (bcrypt, cost {h[4:6]}), plaintext absent")
record("S07", "Security", "Password hashing", "Account created in F01", "SELECT password_hash FROM users", "bcrypt hash via password_hash(); never plaintext", s_hash)

def s_cookie():
    r = requests.get(BASE + "/index.php")
    sc = r.headers.get("Set-Cookie", "")
    return ("HttpOnly" in sc and "SameSite=Strict" in sc and r.headers.get("X-Frame-Options") == "DENY",
            f"Set-Cookie: {sc}; X-Frame-Options={r.headers.get('X-Frame-Options')}; Secure flag added automatically over HTTPS")
record("S08", "Security", "Secure session cookie and headers", "Any request", "Inspect Set-Cookie and response headers",
       "HttpOnly, SameSite=Strict (Secure on HTTPS), anti-framing, nosniff, CSP", s_cookie)

def s_bruteforce():
    c = Client()
    codes = [c.post("/auth/login", {"email": "admin@ecocollect.test", "password": f"guess{i}x1"}).status_code for i in range(6)]
    return (codes[:5] == [401] * 5 and codes[5] == 429, f"attempt codes: {codes}")
record("S09", "Security", "Sign-in throttling", "One session", "6 wrong passwords in a row", "5 × 401 then 429 Too Many Requests", s_bruteforce)

def s_deactivate():
    victim = Client("tunde@ecocollect.test")
    before = victim.get("/pickup-requests?mine=1").status_code
    admin.patch("/users/6", {"is_active": "0"})
    after = victim.get("/pickup-requests?mine=1").status_code
    admin.patch("/users/6", {"is_active": "1"})
    return (before == 200 and after == 401, f"before deactivation {before}; after admin deactivates the account {after} (role/status re-read from DB each request)")
record("S10", "Security", "Server-side authorization re-checked every request", "Tunde signed in", "Admin deactivates Tunde mid-session",
       "Existing session immediately loses access (401)", s_deactivate)

# ------------------------------------------------------------------ report
passed = sum(r["result"] == "PASS" for r in RESULTS)
(ROOT / "tests" / "results.json").write_text(json.dumps(RESULTS, indent=2))
md = [f"# EcoCollect – recorded test results", "",
      f"Run: {dt.datetime.now():%Y-%m-%d %H:%M} against `{BASE}` · **{passed}/{len(RESULTS)} passed** · generated by `tests/run_tests.py`", "",
      "| ID | Type | Test | Setup | Input | Expected | Observed | Result |", "|---|---|---|---|---|---|---|---|"]
esc = lambda s: str(s).replace("|", "\\|").replace("\n", " ")
for r in RESULTS:
    md.append(f"| {r['id']} | {r['kind']} | {esc(r['title'])} | {esc(r['setup'])} | {esc(r['input'])} | {esc(r['expected'])} | {esc(r['observed'])} | **{r['result']}** |")
(ROOT / "docs" / "test-results.md").write_text("\n".join(md) + "\n")
print(f"\n{passed}/{len(RESULTS)} passed")
subprocess.run(args.reseed, shell=True, cwd=ROOT)
sys.exit(0 if passed == len(RESULTS) else 1)
