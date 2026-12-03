#!/usr/bin/env python3
"""Zrzuty ekranu README z danych demo (nigdy z prawdziwej bazy).

Kroki:
  1. Tworzy od nowa data/demo.db (init.php + import data/demo/*.jsonl).
  2. Dopisuje do data/demo.db fikcyjne sesje bieżącego miesiąca do dziś włącznie,
     żeby strona główna i saldo nie były puste (pliki data/demo/ się nie zmieniają).
  3. Uruchamia demo: WORKTIME_DB=data/demo.db php -S localhost:7531.
  4. Robi zrzuty index.php, manual.php i reports.php (miesiąc DEMO_MONTH).

Wymaga: pip install playwright && playwright install chromium
Użycie: python3 tools/make_screenshots.py [katalog_wyjściowy]   (domyślnie screenshots/)

Created: 2026.12.03
Updated: 2026.12.03
"""

import datetime as dt
import os
import random
import socket
import sqlite3
import subprocess
import sys
import time
from pathlib import Path

from playwright.sync_api import sync_playwright

ROOT = Path(__file__).resolve().parent.parent
DEMO_DB_RELATIVE = "data/demo.db"
DEMO_DB = ROOT / DEMO_DB_RELATIVE
DEMO_PORT = 7531  # rejestr portów huba: 7531 = worktime-tracker demo
DEMO_MONTH = "2026-02"
VIEWPORT = {"width": 1280, "height": 900}


def run_php(*args: str) -> None:
    env = {**os.environ, "WORKTIME_DB": DEMO_DB_RELATIVE}
    subprocess.run(["php", *args], cwd=ROOT, env=env, check=True, stdout=subprocess.DEVNULL)


# Świeża baza demo z plików data/demo/*.jsonl.
def build_demo_db() -> None:
    DEMO_DB.unlink(missing_ok=True)
    run_php("init.php")
    for path in sorted((ROOT / "data/demo").glob("demo-*.jsonl")):
        run_php("import_jsonl.php", str(path))


# Fikcyjne sesje dni roboczych bieżącego miesiąca do dziś (losowe, ale stałe dla danej daty).
def add_current_month_sessions() -> None:
    today = dt.date.today()
    rows = []
    for day in range(1, today.day + 1):
        date = today.replace(day=day)
        if date.weekday() > 4:
            continue
        rng = random.Random(date.toordinal())
        start = rng.randrange(450, 571, 5)
        duration = rng.randrange(420, 541, 5)
        if date == today:
            duration = min(duration, 300)  # dziś jeszcze trwa dzień pracy
        rows.append((date.isoformat(), "office", hhmm(start), hhmm(start + duration), duration))

    with sqlite3.connect(DEMO_DB) as db:
        db.executemany(
            "INSERT INTO sessions (date, type, start_time, end_time, duration, source) "
            "VALUES (?, ?, ?, ?, ?, 'demo')",
            rows,
        )


def hhmm(minutes: int) -> str:
    return f"{minutes // 60:02d}:{minutes % 60:02d}"


# "localhost" może być 127.0.0.1 albo ::1 (php -S wybiera jeden z nich) — sprawdź oba.
def port_in_use(port: int) -> bool:
    for family, _, _, _, addr in socket.getaddrinfo("localhost", port, type=socket.SOCK_STREAM):
        with socket.socket(family, socket.SOCK_STREAM) as s:
            if s.connect_ex(addr) == 0:
                return True
    return False


def start_demo_server() -> subprocess.Popen:
    if port_in_use(DEMO_PORT):
        sys.exit(f"Port {DEMO_PORT} jest zajęty — zatrzymaj działające demo i spróbuj ponownie.")
    env = {**os.environ, "WORKTIME_DB": DEMO_DB_RELATIVE}
    server = subprocess.Popen(
        ["php", "-S", f"localhost:{DEMO_PORT}"],
        cwd=ROOT, env=env, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
    )
    for _ in range(50):
        if port_in_use(DEMO_PORT):
            return server
        time.sleep(0.1)
    server.terminate()
    sys.exit("Serwer demo nie wystartował.")


# Wybiera miesiąc w polu #month-input i czeka, aż strona dociągnie dane.
def select_month(page, month: str) -> None:
    page.eval_on_selector(
        "#month-input",
        "(el, m) => { el.value = m; el.dispatchEvent(new Event('change')); }",
        month,
    )
    page.wait_for_load_state("networkidle")
    page.wait_for_timeout(800)  # animacja wykresu Chart.js


def take_screenshots(out_dir: Path) -> None:
    base = f"http://localhost:{DEMO_PORT}"
    with sync_playwright() as p:
        browser = p.chromium.launch()
        page = browser.new_page(viewport=VIEWPORT)

        page.goto(f"{base}/index.php", wait_until="networkidle")
        page.screenshot(path=out_dir / "index.png", full_page=True)

        page.goto(f"{base}/manual.php", wait_until="networkidle")
        select_month(page, DEMO_MONTH)
        page.screenshot(path=out_dir / "manual.png", full_page=True)

        page.goto(f"{base}/reports.php", wait_until="networkidle")
        select_month(page, DEMO_MONTH)
        page.screenshot(path=out_dir / "reports.png", full_page=True)

        browser.close()


def main() -> None:
    out_dir = Path(sys.argv[1]) if len(sys.argv) > 1 else ROOT / "screenshots"
    out_dir.mkdir(parents=True, exist_ok=True)

    build_demo_db()
    add_current_month_sessions()
    server = start_demo_server()
    try:
        take_screenshots(out_dir)
    finally:
        server.terminate()

    for name in ("index.png", "manual.png", "reports.png"):
        print(out_dir / name)


if __name__ == "__main__":
    main()
