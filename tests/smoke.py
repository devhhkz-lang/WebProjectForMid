"""Run HTTP integration tests against a fresh, temporary Foodly database.

Usage from the project directory: python3 tests/smoke.py
The demo database used for the actual defense is untouched.
"""
import contextlib
from datetime import datetime
import http.cookiejar
import json
import os
from pathlib import Path
import socket
import sqlite3
import subprocess
import tempfile
import time
import urllib.error
import urllib.request
from zoneinfo import ZoneInfo


class Client:
    def __init__(self, base):
        self.base = base
        self.opener = urllib.request.build_opener(
            urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar())
        )
        self.csrf = None

    def request(self, path, data=None, expected=200, csrf=True):
        headers = {}
        if data is not None:
            headers = {"Content-Type": "application/json"}
            if csrf and self.csrf:
                headers["X-CSRF-Token"] = self.csrf
        request = urllib.request.Request(
            self.base + path,
            data=json.dumps(data).encode() if data is not None else None,
            headers=headers,
        )
        try:
            response = self.opener.open(request, timeout=5)
        except urllib.error.HTTPError as error:
            response = error
        with response:
            body = response.read()
            assert response.code == expected, (path, expected, response.code, body[:300])
            if response.headers.get_content_type() != "application/json":
                return body
        payload = json.loads(body)
        state = payload.get("state", payload)
        self.csrf = state.get("csrf", self.csrf)
        return payload

    def state(self, admin=False):
        return self.request("api/app.php" + ("?page=admin" if admin else ""))

    def change(self, action, expected=200, admin=False, csrf=True, **data):
        return self.request(
            "api/app.php" + ("?page=admin" if admin else ""),
            {"action": action, **data}, expected, csrf,
        )


def check(name, condition):
    assert condition, name
    print(f"PASS  {name}")


def run(base, database_path):
    guest, demo, admin = (Client(base) for _ in range(3))
    catalog = guest.request("api/catalog.php")
    check("01 Catalog and pagination", catalog["total"] > 8 and len(catalog["dishes"]) == 8
          and guest.request("api/catalog.php?page=2")["page"] == 2)
    pizza = guest.request("api/catalog.php?q=PEPPERONI&cat=Pizza")
    check("02 Case-insensitive search, category and empty results", pizza["total"] == 1
          and guest.request("api/catalog.php?q=no-dish-by-this-name")["total"] == 0)
    cheap = guest.request("api/catalog.php?price=low&sort=price-asc")["dishes"]
    prices = [dish["price"] for dish in cheap]
    check("03 Price filter and sort", prices == sorted(prices) and 0 < max(prices) < 2500)
    guest.request("api/catalog.php?page=0", expected=400)
    guest.request("api/catalog.php?q%5B%5D=x", expected=400)
    check("04 Invalid filters rejected", True)

    guest.state()
    guest.change("cart", expected=403, csrf=False, mode="add", id=1, qty=1)
    guest.change("status", expected=401, id=10450, status="Cancelled")
    check("05 CSRF and guest permissions", True)
    guest.change("cart", expected=422, mode="add", id=1, qty=100)
    added = guest.change("cart", mode="add", id=1, qty=1)
    check("06 Session cart and quantity boundary", added["state"]["cart"] == [{"dishId": 1, "qty": 1}])

    account = dict(firstName="Test", lastName="Customer", email="test@foodly.invalid",
                   phone="+7 777 100 00 01", dob="", password="TestPass123")
    guest.change("register", expected=422, **{**account, "email": "invalid"})
    old_token = guest.csrf
    registered = guest.change("register", role="admin", **account)
    user = registered["state"]["user"]
    check("07 Registration, no privilege escalation and session rotation",
          user["role"] == "user" and "password" not in user and guest.csrf != old_token
          and len(registered["state"]["cart"]) == 1)
    guest.change("register", expected=409, **account)
    guest.change("profile", firstName="Updated", lastName="Customer", phone=account["phone"], role="admin")
    check("08 Profile update and duplicate registration", guest.state()["user"]["firstName"] == "Updated")
    guest.change("dish-delete", expected=403, id=1)
    check("09 Customer denied admin data and mutations",
          guest.state(admin=True)["reports"] == [] and len(guest.state(admin=True)["users"]) == 1)

    guest.change("promo", expected=422, code="WRONG")
    guest.change("promo", code="WELCOME10")
    today = datetime.now(ZoneInfo("Asia/Almaty")).date().isoformat()
    checkout = dict(name="Updated Customer", phone=account["phone"], address="100 Demo Avenue, Almaty",
                    deliveryDate=today, deliveryTime="ASAP", payment="cash", comment="")
    guest.change("order", expected=422, **{**checkout, "address": ""})
    check("10 Invalid order does not clear the cart", len(guest.state()["cart"]) == 1)
    created = guest.change("order", **checkout, subtotal=1, total=1)
    order_id = created["result"]["id"]
    order = created["state"]["orders"][0]
    check("11 Transaction, server price, discount and cart clearing",
          order["id"] == order_id and order["subtotal"] == 2490 and order["discount"] == 249
          and order["total"] == 2831 and len(order["items"]) == 1 and created["state"]["cart"] == [])
    guest.change("order", expected=422, **checkout)
    check("12 Empty cart cannot create a second order", len(guest.state()["orders"]) == 1)

    demo.state()
    demo.change("login", expected=401, email="demo@foodly.kz", password="WrongPass123")
    demo.change("login", email="demo@foodly.kz", password="Demo1234")
    demo.change("status", expected=404, id=order_id, status="Cancelled")
    check("13 Login and order ownership", all(row["id"] != order_id for row in demo.state()["orders"]))
    guest.change("status", id=order_id, status="Cancelled")
    check("14 Customer cancels their pending order", guest.state()["orders"][0]["status"] == "Cancelled")

    admin.state()
    admin.change("login", email="admin@foodly.kz", password="Admin123")
    dashboard = admin.state(admin=True)
    check("15 Admin sees all orders and eight SQL reports",
          len(dashboard["reports"]) == 8 and any(row["id"] == order_id for row in dashboard["orders"]))
    dish = dict(name="Defense Test Salad", category="Salads", price=1800, rating=4.5, time=12,
                description="A temporary dish to verify the defense demo.", ingredients=["Tomato", "Cucumber"])
    dish_id = admin.change("dish-save", admin=True, **dish)["result"]["id"]
    check("16 Admin creation appears on the public catalog",
          guest.request("api/catalog.php?q=Defense+Test+Salad")["dishes"][0]["id"] == dish_id)
    admin.change("dish-save", admin=True, **{**dish, "id": dish_id, "price": 1900})
    check("17 Admin edit updates the public price",
          guest.request("api/catalog.php?q=Defense+Test+Salad")["dishes"][0]["price"] == 1900)
    admin.change("dish-delete", admin=True, id=dish_id)
    check("18 Admin deletion removes the public dish", guest.request("api/catalog.php?q=Defense+Test+Salad")["total"] == 0)
    admin.change("status", id=order_id, status="Delivered")
    check("19 Admin update is visible to the customer", guest.state()["orders"][0]["status"] == "Delivered")

    guest.change("message", name="Test Customer", email=account["email"], message="Hello from the test suite.")
    with contextlib.closing(sqlite3.connect(database_path)) as db:
        row = db.execute("SELECT password FROM users WHERE email = ?", (account["email"],)).fetchone()
        has_message = db.execute("SELECT COUNT(*) FROM messages WHERE email = ?", (account["email"],)).fetchone()[0]
        check("20 Password hash and contact message persistence", row[0] != account["password"] and has_message == 1)
    guest.change("logout")
    check("21 Logout clears authenticated data", guest.state()["user"] is None and guest.state()["orders"] == [])

    for filename in ("", "menu.html", "dish.html", "cart.html", "checkout.html", "success.html",
                     "profile.html", "login.html", "register.html", "forgot.html", "admin.html", "about.html"):
        assert b"js/boot.js" in guest.request(filename)
    guest.request("api/schema.sql", expected=404)
    guest.request(".git/config", expected=404)
    check("22 All page entry points and private files blocked", True)


if __name__ == "__main__":
    root = Path(__file__).resolve().parents[1]
    with tempfile.TemporaryDirectory(prefix="foodly-test-") as temp:
        database_path = str(Path(temp) / "test.sqlite")
        with socket.socket() as listener:
            listener.bind(("127.0.0.1", 0))
            port = listener.getsockname()[1]
        base = f"http://127.0.0.1:{port}/"
        log_path = Path(temp) / "php.log"
        with log_path.open("w+") as log:
            server = subprocess.Popen(
                ["php", "-S", f"127.0.0.1:{port}", "router.php"],
                cwd=root, env={**os.environ, "FOODLY_DEMO": "1", "FOODLY_DB": database_path},
                stdout=log, stderr=log,
            )
            try:
                for attempt in range(40):
                    try:
                        with urllib.request.urlopen(base, timeout=1):
                            break
                    except OSError:
                        time.sleep(0.05)
                else:
                    raise RuntimeError("PHP server did not start")
                run(base, database_path)
            except Exception:
                log.seek(0)
                print(log.read())
                raise
            finally:
                server.terminate()
                server.wait(timeout=5)
