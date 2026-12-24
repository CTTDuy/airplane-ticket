#!/usr/bin/env python3
"""Kiểm tra trang đặt vé máy bay qua HTTP, như nhiều khách thật cùng lúc. Chỉ dùng thư viện chuẩn.

Chạy:   python3 tests/test_app.py
Đổi địa chỉ:   BASE_URL=http://127.0.0.1:9000 python3 tests/test_app.py

Mã thoát: 0 mọi mục đạt; 1 có mục hỏng; 2 không hỏng nhưng có mục không kiểm được.

Bài thử tự tạo chuyến bay mã ZT..., đặt vé trên đó rồi hủy. Trang không cho xóa chuyến đã
từng có lượt đặt, nên mỗi lần chạy để lại vài chuyến đã đóng và các lượt đặt đã hủy.
"""
import http.client
import os
import re
import secrets
import sys
import threading
import time
import traceback
from datetime import datetime, timedelta, timezone
from html.parser import HTMLParser
from urllib.parse import parse_qs, quote, urlencode, urljoin, urlsplit

BASE = os.environ.get("BASE_URL", "http://127.0.0.1:8440").rstrip("/")
ADMIN = (os.environ.get("ADMIN_USER", "admin"), os.environ.get("ADMIN_PASS", "demo-admin-2019"))
RUN = "z" + secrets.token_hex(4)
VN = timezone(timedelta(hours=7))
PHONE = "0900000099"
ECO, BIZ = 1111000, 3333000


# ---------- Ghi kết quả ----------

class Skip(Exception):
    """Thiếu điều kiện đầu vào, nên mục này không kiểm được."""


passed, failed, skipped = [], [], []


def check(name, ok, detail=""):
    (passed if ok else failed).append(name)
    print(f"  {'đạt ' if ok else 'HỎNG'}  {name}" + (f"\n          -> {detail}" if detail and not ok else ""))
    return bool(ok)


def need(value, what):
    if not value:
        raise Skip(what)
    return value


# ---------- Đọc HTML ----------

VOID = {"area", "base", "br", "col", "embed", "hr", "img", "input", "link", "meta", "source", "track", "wbr"}


class Node:
    def __init__(self, tag, attrs=(), parent=None):
        self.tag, self.parent, self.kids = tag, parent, []
        self.attrs = {k: v or "" for k, v in attrs}

    def walk(self):
        yield self
        for kid in self.kids:
            if isinstance(kid, Node):
                yield from kid.walk()

    def all(self, tag=None, cls=None, **attrs):
        return [n for n in self.walk()
                if (tag is None or n.tag == tag)
                and (cls is None or cls in n.attrs.get("class", "").split())
                and all(n.attrs.get(k) == v for k, v in attrs.items())]

    def text(self, values=False):
        """Chữ nhìn thấy; values=True thì tính cả chữ nằm trong ô nhập."""
        if self.tag in ("script", "style"):
            return ""
        parts = [self.attrs.get("value", "")] if values and self.tag == "input" else []
        parts += [k.text(values) if isinstance(k, Node) else k for k in self.kids]
        return " ".join(parts)

    def up(self, *tags):
        node = self
        while node and node.tag not in tags:
            node = node.parent
        return node


class Tree(HTMLParser):
    def __init__(self, html):
        super().__init__(convert_charrefs=True)
        self.root = self.here = Node("root")
        self.feed(html)
        self.close()

    def handle_starttag(self, tag, attrs):
        node = Node(tag, attrs, self.here)
        self.here.kids.append(node)
        if tag not in VOID:
            self.here = node

    def handle_startendtag(self, tag, attrs):
        self.here.kids.append(Node(tag, attrs, self.here))

    def handle_endtag(self, tag):
        node = self.here.up(tag)
        if node and node.parent:
            self.here = node.parent

    def handle_data(self, data):
        self.here.kids.append(data)


def amounts(text):
    """Mọi con số trong chữ, hiểu 1.234.567 là một số."""
    return [int(n.replace(".", "")) for n in re.findall(r"\d{1,3}(?:\.\d{3})+|\d+", text)]


def fields(form):
    """Các ô mà trình duyệt sẽ gửi khi bấm nút của form."""
    out = {}
    for n in form.walk():
        name, kind = n.attrs.get("name"), n.attrs.get("type", "text")
        if not name or "disabled" in n.attrs:
            continue
        if n.tag == "input" and kind not in ("submit", "file", "image", "button"):
            if kind not in ("checkbox", "radio") or "checked" in n.attrs:
                if name.endswith("[]"):
                    out.setdefault(name, []).append(n.attrs.get("value", ""))
                else:
                    out[name] = n.attrs.get("value", "")
        elif n.tag == "textarea":
            out[name] = n.text()
        elif n.tag == "select":
            options = n.all("option")
            chosen = [o for o in options if "selected" in o.attrs] or options[:1]
            if chosen:
                out[name] = chosen[0].attrs.get("value", chosen[0].text().strip())
    return out


# ---------- Gọi HTTP ----------

class Page:
    def __init__(self, status, headers, body, path):
        self.status, self.headers, self.body, self.path = status, headers, body, path
        self.html = body.decode("utf-8", "replace")
        self.dom = Tree(self.html).root

    @property
    def location(self):
        return self.headers.get("Location", "")

    @property
    def error(self):
        """Lời báo lỗi trên trang, rỗng nếu không có."""
        return " ".join(n.text().strip() for n in self.dom.all(cls="alert") if "error" in n.attrs["class"].split())

    def __str__(self):
        return f"{self.status} {self.path}" + (f" -> {self.location}" if self.location else "") + \
            (f" [{self.error}]" if self.error else "")


server_errors = {}


class Browser:
    """Một người dùng: có cookie riêng, không tự đi theo chuyển hướng."""

    def __init__(self):
        self.cookies, self.raw_cookies = {}, []

    def send(self, method, path, body=None, ctype=None):
        url = urlsplit(BASE)
        conn_type = http.client.HTTPSConnection if url.scheme == "https" else http.client.HTTPConnection
        conn = conn_type(url.netloc, timeout=20)
        headers = {}
        if self.cookies:
            headers["Cookie"] = "; ".join(f"{k}={v}" for k, v in self.cookies.items())
        if ctype:
            headers["Content-Type"] = ctype
        try:
            conn.request(method, url.path + path, body, headers)
            res = conn.getresponse()
            data = res.read()
        finally:
            conn.close()
        for line in res.headers.get_all("Set-Cookie") or []:
            self.raw_cookies.append(line)
            name, _, value = line.split(";")[0].partition("=")
            self.cookies[name.strip()] = value.strip()
        page = Page(res.status, res.headers, data, path)
        if res.status >= 500:
            sample = body.decode("utf-8", "replace")[:160] if isinstance(body, bytes) and method == "POST" else ""
            server_errors.setdefault(f"{method} {path.split('?')[0]}", f"{res.status} {path[:120]} {sample}")
        return page

    def get(self, path):
        return self.send("GET", path)

    def follow(self, page):
        for _ in range(5):
            if not (300 <= page.status < 400 and page.location):
                break
            target = urlsplit(urljoin(BASE + page.path, page.location))
            page = self.get(target.path + ("?" + target.query if target.query else ""))
        return page

    def token(self, path="/ticket.php"):
        found = self.get(path).dom.all("input", name="csrf")
        return found[0].attrs.get("value", "") if found else ""

    def post(self, path, data=None, csrf=True, form_page=None):
        """csrf=True: lấy mã đúng của phiên này. Chuỗi: gửi đúng chuỗi đó. None: không gửi."""
        data = dict(data or {})
        if csrf is True:
            for page in filter(None, (form_page, "/ticket.php")):
                token = self.token(page)
                if token:
                    break
            data["csrf"] = token
        elif csrf is not None:
            data["csrf"] = csrf
        return self.send("POST", path, urlencode(data, doseq=True).encode(), "application/x-www-form-urlencoded")

    def submit(self, path, data=None, **kw):
        """Gửi rồi đi theo chuyển hướng tới trang cuối, như trình duyệt."""
        return self.follow(self.post(path, data, **kw))


# ---------- Việc hay làm ----------

_admin = None


def admin():
    global _admin
    if _admin is None:
        b = Browser()
        b.submit("/admin/login.php", {"username": ADMIN[0], "password": ADMIN[1]}, form_page="/admin/login.php")
        _admin = b if admin_in(b) else False
    return need(_admin, "chưa đăng nhập được trang admin")


def admin_in(browser):
    return browser.get("/admin/").status == 200


def rows(path, marker, browser=None):
    """Dòng trong danh sách admin có chứa marker: {id: chữ trong dòng}."""
    found = {}
    for form in (browser or admin()).get(path).dom.all("form"):
        row_id = fields(form).get("id")
        if not row_id:
            continue
        # Đi lên tới khung lớn nhất vẫn chỉ nói về đúng một id.
        box, node = form, form.parent
        while node and node.tag not in ("tbody", "table", "main", "body", "root"):
            if {n.attrs.get("value") for n in node.all("input", name="id")} - {row_id}:
                break
            box, node = node, node.parent
        if marker in box.text(values=True):
            found[row_id] = box.text(values=True)
    return found


FIRST_DAY = 60 + secrets.randbelow(240)  # ngoài 45 ngày của dữ liệu mẫu
flights = {}  # mã chuyến -> ngày, của mọi chuyến lượt thử này tạo ra; ghi trước khi tạo để dọn được cả khi hỏng
versions = {}  # id chuyến -> expected_flight lúc chuyến vừa tạo


def flight_data(code, departs, eco=ECO, biz=BIZ, **over):
    return {"code": code, "origin": "SGN", "destination": "HAN", "departs_at": departs.strftime("%Y-%m-%dT%H:%M"),
            "arrives_at": (departs + timedelta(hours=2)).strftime("%Y-%m-%dT%H:%M"),
            "price_economy": eco, "price_business": biz, **over}


def flight_act(action, flight_id="", data=None, browser=None, **kw):
    return (browser or admin()).submit("/admin/flights.php", {**(data or {}), "action": action, "id": flight_id},
                                       form_page="/admin/flights.php", **kw)


def find_flights(code, day):
    """Chuyến có mã này trong ngày, tìm qua các trang của danh sách."""
    seen = set()
    for page in range(1, 20):
        path = f"/admin/flights.php?day={day}&page={page}"
        found = rows(path, code)
        ids = set(rows(path, ""))
        if found or not ids or ids <= seen:
            return found
        seen |= ids
    return {}


def book_form(browser, flight, seats=("20F",)):
    """Các ô của form đặt vé như khách nhận được, rỗng nếu trang không cho đặt."""
    page = browser.get(f"/book.php?flight={flight}&" + "&".join("seats[]=" + s for s in seats))
    return next((fields(f) for f in page.dom.all("form") if "expected_total" in fields(f)), {})


def new_flight(departs=None, eco=ECO):
    """Admin thêm một chuyến, mỗi chuyến một ngày để danh sách không sang trang 2. Trả về (id, mã, giờ bay)."""
    departs = departs or datetime.now(VN) + timedelta(days=FIRST_DAY + len(flights))
    code = "ZT" + str(secrets.randbelow(9000) + 1000)
    day = departs.strftime("%Y-%m-%d")
    flights[code] = day
    page = flight_act("add", data=flight_data(code, departs, eco))
    found = need(next(iter(find_flights(code, day)), None), f"không thêm được chuyến {code}: {page}")
    versions[found] = book_form(Browser(), found).get("expected_flight", "")
    return found, code, departs


def price(seats):
    return sum(BIZ if int(re.sub(r"\D", "", s) or 9) <= 3 else ECO for s in seats)


def order(flight, seats, who="Khách", **over):
    """Dữ liệu form đặt vé, tự dựng để gửi được cả thứ sai."""
    return {"flight": flight, "seats[]": list(seats), **{f"passenger[{s}]": f"{who} {s} {RUN}" for s in seats},
            "contact_name": f"{who} {RUN}", "phone": PHONE, "email": "khach@example.test",
            "expected_total": price(seats), "expected_flight": versions.get(flight, ""), **over}


def code_of(page):
    """Mã đặt chỗ nếu đặt được, rỗng nếu không."""
    if not 300 <= page.status < 400 or "/ticket.php" not in page.location:
        return ""
    return (parse_qs(urlsplit(page.location).query).get("code") or [""])[0]


def book(flight, seats, who="Khách", browser=None, **over):
    b = browser or Browser()
    page = b.post("/book.php", order(flight, seats, who, **over))
    return b, code_of(page), page


def taken(flight):
    """Các ghế đã có người trên sơ đồ."""
    page = Browser().get(f"/seats.php?flight={flight}")
    need(page.status == 200, f"không mở được sơ đồ ghế: {page}")
    out = set()
    for seat in page.dom.all("label", cls="seat"):
        box = seat.all("input")
        if "taken" in seat.attrs["class"].split() or (box and "disabled" in box[0].attrs):
            out.add(box[0].attrs.get("value") if box else (re.findall(r"\d+[A-F]", seat.text()) or ["?"])[0])
    return out


def bookings(marker):
    """Lượt đặt còn hiệu lực hay đã hủy có chứa marker ở trang admin."""
    return admin().get("/admin/bookings.php?q=" + quote(marker)).dom.text()


def lookup(code, phone=PHONE, browser=None):
    b = browser or Browser()
    return b, b.submit("/ticket.php", {"code": code, "phone": phone})


def cancelled(code):
    """True nếu vé đang ở trạng thái đã hủy, theo trang tra vé."""
    _, page = lookup(code)
    need(code in page.dom.text(), f"không tra được vé {code}: {page}")
    return bool(page.dom.all(cls="status-cancelled"))


def together(jobs):
    """Chạy các việc cùng một lúc: mọi luồng chờ nhau ở vạch xuất phát."""
    gate, out = threading.Barrier(len(jobs)), [None] * len(jobs)

    def run(i, job):
        gate.wait()
        try:
            out[i] = job()
        except Exception as err:
            out[i] = err
    threads = [threading.Thread(target=run, args=(i, job)) for i, job in enumerate(jobs)]
    for t in threads:
        t.start()
    for t in threads:
        t.join()
    return out


def race(flight, wishes):
    """Mỗi khách một phiên, lấy sẵn mã CSRF, rồi cùng gửi. Trả về [(ghế xin, mã đặt chỗ, trang)]."""
    jobs = []
    for i, seats in enumerate(wishes):
        b = Browser()
        data = {**order(flight, seats, f"Đua {i}"), "csrf": b.token()}
        jobs.append(lambda b=b, data=data: b.post("/book.php", data, csrf=None))
    pages = together(jobs)
    broken = [p for p in pages if isinstance(p, Exception)]
    need(not broken, f"có yêu cầu bị đứt: {broken[:1]}")
    return [(seats, code_of(p), p) for seats, p in zip(wishes, pages)]


def runs_markup(page, marker):
    """Thẻ hay thuộc tính sự kiện mang marker, tức là chữ của khách đã thành mã."""
    return [n.tag for n in page.dom.walk()
            if any(k.startswith("on") and marker in v for k, v in n.attrs.items())
            or (n.tag == "script" and any(isinstance(k, str) and marker in k for k in n.kids))]


# ---------- Các phần kiểm ----------

soon = {}


def t_soon():
    """Đặt vé trên chuyến bay ngay phút tới; cuối lượt thử chuyến này đã bay."""
    now = datetime.now(VN)
    departs = (now + timedelta(seconds=75)).replace(second=0, microsecond=0)  # còn 15 tới 75 giây
    fid, code, departs = new_flight(departs, eco=1000)  # vé này không hủy được nữa, nên để giá nhỏ cho doanh thu mẫu
    b, ticket, page = book(fid, ["10A"], "Sắp bay", expected_total=1000)
    if check("Chuyến sắp bay nhưng chưa bay thì vẫn đặt được", ticket, page):
        soon.update(id=fid, departs=departs, browser=b, ticket=ticket,
                    row=next(iter(rows("/admin/bookings.php?q=" + ticket, ticket)), None))


def t_pages():
    home = Browser()
    page = home.get("/")
    check("Trang chủ mở được", page.status == 200, page)
    outside = [v for n in page.dom.walk() for k, v in n.attrs.items()
               if k in ("src", "href") and re.match(r"(https?:)?//", v) and n.tag in ("img", "script", "link", "source")]
    check("Không tải gì từ trang ngoài", not outside, outside)
    home.get("/ticket.php")
    cookie = " ".join(home.raw_cookies).lower()
    check("Cookie phiên có HttpOnly và SameSite", "httponly" in cookie and "samesite" in cookie, cookie)
    fid, code, departs = new_flight()
    day = departs.strftime("%Y-%m-%d")
    page = Browser().get(f"/?from=SGN&to=HAN&day={day}")
    check("Tìm đúng chặng, đúng ngày thì ra chuyến và giá", code in page.dom.text() and ECO in amounts(page.dom.text()), page)
    check("Tìm chặng khác thì không ra chuyến đó", code not in Browser().get(f"/?from=HAN&to=SGN&day={day}").dom.text())
    for query in ("from=SGN&to=SGN&day=" + day, "from=XXX&to=HAN&day=" + day, "from=SGN&to=HAN&day=abc", "from=SGN&to=HAN&day=2027-02-30",
                  "from[]=SGN&to[]=HAN&day[]=1", "from=" + quote("' OR '1'='1' -- ") + "&to=HAN&day=" + day):
        got = Browser().get("/?" + query)
        check(f"Tìm với {query[:45]} không lỗi 500, không ra chuyến", got.status < 500 and code not in got.dom.text(), got)
    text = Browser().get(f"/?from=SGN&to=HAN&day={day}").dom.text()
    night = datetime.now(VN).replace(hour=23, minute=0) + timedelta(days=FIRST_DAY + len(flights))
    _, night_code, _ = new_flight(night)
    late = Browser().get(f"/?from=SGN&to=HAN&day={night:%Y-%m-%d}").dom.text()
    check("Chuyến bay qua đêm ghi giờ đến là hôm sau", night_code in late and "hôm sau" in late, late[-300:])
    if departs.hour < 22:
        check("Chuyến đến trong ngày không ghi hôm sau", code in text and "hôm sau" not in text, text[-300:])
    seats = Browser().get(f"/seats.php?flight={fid}").dom.all("label", cls="seat")
    check("Sơ đồ có 120 ghế, 18 ghế thương gia", len(seats) == 120 and
          len([s for s in seats if "business" in s.attrs["class"].split()]) == 18, len(seats))
    for path in ("/seats.php?flight=999999999", "/book.php?flight=999999999&seats[]=5A", "/seats.php?flight=abc", "/khong-co.php"):
        got = Browser().get(path)
        check(f"GET {path} trả 404", got.status == 404, got)
    for path in ("/cancel.php", "/admin/logout.php"):
        got = Browser().get(path)
        check(f"GET {path} trả 405", got.status == 405, got)
    for path in ("/.env", "/.git/config", "/src/bootstrap.php", "/database/01-schema.sql", "/assets/"):
        got = Browser().get(path)
        check(f"Không mở được {path}", got.status in (403, 404), got)


def t_book():
    fid, code, _ = new_flight()
    b = Browser()
    page = b.get(f"/book.php?flight={fid}&seats[]=2A&seats[]=5B")
    forms = [f for f in page.dom.all("form") if "expected_total" in fields(f)]
    need(check("Trang đặt vé mở được với ghế đã chọn", page.status == 200 and forms, page), "không có form đặt vé")
    data = fields(forms[0])
    check("Form mang đúng ghế và đúng tổng tiền thương gia + phổ thông",
          sorted(data.get("seats[]", [])) == ["2A", "5B"] and data["expected_total"] == str(BIZ + ECO), data)
    data.update({"passenger[2A]": f"Nguyễn Thị Thử {RUN}", "passenger[5B]": f"Trần Văn Thử {RUN}",
                 "contact_name": f"Người đặt {RUN}", "phone": "0900 000 099", "email": ""})
    got = b.post("/book.php", data, csrf=None)
    ticket = code_of(got)
    need(check("Gửi đúng form của trang thì đặt được, không cần email", ticket, got), "chưa đặt được vé")
    check("Mã đặt chỗ có 8 ký tự", re.fullmatch(r"[A-Z0-9]{8}", ticket), ticket)
    text = b.get("/ticket.php?code=" + ticket).dom.text()
    check("Vé hiện đủ mã, hai hành khách, hai ghế, tổng tiền", all(s in text for s in (
        ticket, f"Nguyễn Thị Thử {RUN}", f"Trần Văn Thử {RUN}", "2A", "5B")) and BIZ + ECO in amounts(text), text[-600:])
    check("Hai ghế vừa đặt hiện là đã có người, không ghế nào khác", taken(fid) == {"2A", "5B"}, taken(fid))
    again = b.post("/book.php", order(fid, ["5B"], "Đến sau"))
    check("Đặt ghế đã có người thì bị 409", again.status == 409, again)
    _, six, page = book(fid, [f"8{c}" for c in "ABCDEF"], "Sáu ghế")
    check("Đặt đúng 6 ghế thì được", six, page)
    before = taken(fid)

    def refused(label, data, *codes):
        got = Browser().post("/book.php", data)
        check(f"Đặt với {label}: bị từ chối ({' hoặc '.join(map(str, codes))}), không giữ ghế nào",
              got.status in codes and not code_of(got) and taken(fid) == before, got)

    for label, data in (("7 ghế", order(fid, [f"9{c}" for c in "ABCDEF"] + ["10A"])), ("0 ghế", order(fid, [])),
                        ("ghế dạng chữ thay vì danh sách", {**order(fid, ["11A"]), "seats[]": [], "seats": "11A"})):
        b = Browser()
        got = b.post("/book.php", data)
        after = b.follow(got)
        check(f"Đặt với {label}: báo lỗi (422, hoặc đưa về sơ đồ ghế), không giữ ghế nào",
              (got.status == 422 or "/seats.php" in got.location) and after.error and taken(fid) == before, (str(got), str(after)))
    for bad in ("21A", "0A", "12G", "-1A", "abc", "", "5A' OR '1'='1", "12AA", "012C"):
        refused(f"ghế không có thật {bad!r}", order(fid, [bad]), 422)
    refused("một ghế thật kèm một ghế không có thật", order(fid, ["11A", "99Z"], expected_total=2 * ECO), 422)
    refused("một ghế trống kèm một ghế đã có người", order(fid, ["11A", "5B"]), 409)
    for label, total, codes in (("thấp hơn", ECO - 1, (409,)), ("bằng 0", 0, (409, 422)), ("âm", -ECO, (409, 422)),
                                ("là chữ", "abc", (409, 422)), ("trống", "", (409, 422)), ("quá lớn", "9" * 25, (409, 422))):
        refused(f"tổng tiền {label}", order(fid, ["11A"], expected_total=total), *codes)
    refused("một ghế gửi hai lần cho 2 giá", order(fid, ["11A", "11A"], expected_total=2 * ECO), 409, 422)
    twice, ticket, got = book(fid, ["11A", "11A"], "Trùng ghế", expected_total=ECO)
    if ticket:
        text = lookup(ticket)[1].dom.text()
        check("Một ghế gửi hai lần: chỉ thành một vé, một giá", text.count("Trùng ghế 11A") == 1 and 2 * ECO not in amounts(text)
              and taken(fid) == before | {"11A"}, got)
        twice.post("/cancel.php", {"code": ticket})
    else:
        check("Một ghế gửi hai lần: bị từ chối", got.status in (409, 422), got)
    for label, over in (("thiếu tên hành khách", {"passenger[11A]": ""}), ("tên hành khách toàn dấu cách", {"passenger[11A]": "  "}),
                        ("tên hành khách toàn dấu cách U+3000", {"passenger[11A]": "\u3000" * 3}),
                        ("tên hành khách toàn ký tự U+200B", {"passenger[11A]": "\u200b" * 3}),
                        ("tên người đặt toàn U+3000 và U+200B", {"contact_name": "\u3000\u200b"}), ("tên hành khách 81 ký tự", {"passenger[11A]": "ế" * 81}), ("tên người đặt trống", {"contact_name": ""}),
                        ("tên người đặt 81 ký tự", {"contact_name": "ế" * 81}), ("số điện thoại trống", {"phone": ""}),
                        ("số điện thoại là chữ", {"phone": "không có"}), ("số điện thoại quá dài", {"phone": "0" * 30}),
                        ("email sai", {"email": "abc"}), ("email quá dài", {"email": "a" * 120 + "@example.test"})):
        refused(label, order(fid, ["11A"], **over), 422)
    data = order(fid, ["11A", "11B"])
    del data["passenger[11B]"]
    refused("hai ghế nhưng một tên", data, 422)
    got = Browser().post("/book.php", order("999999999", ["11A"]))
    check("Đặt chuyến không có thật thì bị 404", got.status == 404, got)
    got = Browser().post("/book.php", {**order(fid, ["11A"]), "price": 1, "total": 1, "price_economy": 1, "status": "cancelled"})
    fake = code_of(got)
    _, page = lookup(fake) if fake else (None, got)
    check("Giá giả gửi kèm không có tác dụng", fake and ECO in amounts(page.dom.text()) and not cancelled(fake), page)


def t_race():
    """Quan trọng nhất: cùng một ghế, cùng một lúc."""
    fid, _, _ = new_flight()
    rounds, bad = 6, []
    for row in range(1, rounds + 1):
        out = race(fid, [[f"{row}D"]] * 8)
        won = [c for _, c, _ in out if c]
        lost = [p.status for _, c, p in out if not c]
        if len(won) != 1 or lost != [409] * 7:
            bad.append((f"{row}D", len(won), lost))
    check(f"8 khách cùng đặt một ghế, {rounds} lượt: mỗi lượt đúng 1 người được, 7 người nhận 409", not bad, bad)
    check("Mỗi ghế tranh nhau chỉ có một lượt đặt", taken(fid) == {f"{r}D" for r in range(1, rounds + 1)}, taken(fid))

    def overlap(label, wishes, first_row, times=10):
        bad, letters = [], set("".join(wishes))
        for row in range(first_row, first_row + times):
            out = race(fid, [[f"{row}{c}" for c in seats] for seats in wishes])
            won = [s for s, c, _ in out if c]
            lost = [p.status for _, c, p in out if not c]
            now = {s for s in taken(fid) if s[:-1] == str(row) and s[-1] in letters}
            if len(won) != 1 or lost != [409] * (len(wishes) - 1) or now != set(won[0]):
                bad.append({"được": won, "mã trả về của người khác": lost, "ghế bị giữ": sorted(now)})
        check(f"{label}, {times} lượt: đúng 1 người được, người kia 409 và không giữ ghế nào", not bad, bad)

    overlap("Hai lượt đặt chồng một ghế (A+B với B+C)", ("AB", "BC"), 1)
    overlap("Hai lượt đặt cùng cặp ghế nhưng ngược thứ tự", ("AB", "BA"), 11)
    overlap("Ba lượt đặt chồng vòng tròn (D+E, E+F, F+D)", ("DE", "EF", "FD"), 7)
    out = race(fid, [[s] for s in ("17D", "17E", "17F", "18D", "18E", "18F")])
    check("Sáu khách cùng lúc đặt sáu ghế khác nhau thì ai cũng được", all(c for _, c, _ in out), [str(p) for _, _, p in out])
    check("Sáu mã đặt chỗ khác nhau", len({c for _, c, _ in out}) == 6)

    # Cùng một phiên gửi hai lần: lần hai phải mở đúng vé vừa đặt.
    b = Browser()
    data = order(fid, ["20D"], "Gửi lại")
    one, two = b.post("/book.php", data), b.post("/book.php", data)
    check("Gửi lại form trong cùng phiên thì mở đúng vé đã đặt", code_of(one) and code_of(one) == code_of(two), (str(one), str(two)))
    got = Browser().post("/book.php", data)
    check("Phiên khác gửi đúng form đó thì vẫn bị 409", got.status == 409, got)
    b = Browser()
    data = {**order(fid, ["19D"], "Bấm đúp"), "csrf": b.token()}
    pages = together([lambda: b.post("/book.php", dict(data), csrf=None)] * 2)
    codes = {code_of(p) for p in pages if not isinstance(p, Exception)} - {""}
    check("Bấm nút đặt hai lần liền thì chỉ thành một lượt đặt", len(codes) == 1, [str(p) for p in pages])


def t_cancel():
    fid, _, _ = new_flight()
    owner, first, page = book(fid, ["6A", "6B"], "Chủ cũ")
    need(first, f"chưa đặt được vé để thử hủy: {page}")
    page = owner.submit("/cancel.php", {"code": first})
    check("Khách hủy được vé của mình", cancelled(first) and page.status == 200, page)
    check("Hủy xong thì cả hai ghế trống lại", taken(fid) == set(), taken(fid))
    _, second, page = book(fid, ["6A"], "Chủ mới")
    check("Hủy xong thì người khác đặt lại được ghế đó", second and taken(fid) == {"6A"}, page)
    check("Vé cũ vẫn xem được, ghi là đã hủy", cancelled(first))
    page = owner.submit("/cancel.php", {"code": first})
    check("Hủy lại vé cũ lần nữa không làm mất ghế của người mới",
          taken(fid) == {"6A"} and not cancelled(second) and page.status < 500, (str(page), taken(fid)))
    # Nhiều vé đã hủy trên cùng một ghế: khóa không được chặn.
    for i in range(3):
        b, c, page = book(fid, ["6C"], f"Vòng {i}")
        if not c:
            break
        b.submit("/cancel.php", {"code": c})
    check("Đặt rồi hủy cùng một ghế 3 lần liền vẫn được", c and "6C" not in taken(fid), page)
    b, c, _ = book(fid, ["6D"], "Hủy và giành")
    other = Browser()
    a_data, b_data = {"code": c, "csrf": b.token()}, {**order(fid, ["6D"], "Giành"), "csrf": other.token()}
    got = together([lambda: b.post("/cancel.php", a_data, csrf=None), lambda: other.post("/book.php", b_data, csrf=None)])
    ok = not any(isinstance(p, Exception) for p in got) and got[1].status in (303, 302, 409)
    check("Vừa hủy vừa có người giành ghế: vé cũ hủy, ghế khớp với kết quả của người giành",
          ok and cancelled(c) and ("6D" in taken(fid)) == bool(code_of(got[1])), [str(p) for p in got])

    near, _, _ = new_flight(datetime.now(VN) + timedelta(hours=2))
    text = Browser().get(f"/book.php?flight={near}&seats[]=7A").dom.text()
    check("Chuyến còn 2 giờ là bay: trang đặt vé báo trước là không hủy được", "không hủy được" in text, text[-400:])
    text = Browser().get(f"/book.php?flight={fid}&seats[]=7A").dom.text()
    check("Chuyến còn xa: trang đặt vé không báo vậy", ECO in amounts(text) and "không hủy được" not in text, text[-400:])
    b, c, page = book(near, ["7A"], "Sát giờ")
    need(c, f"không đặt được chuyến bay sau 2 giờ: {page}")
    page = b.submit("/cancel.php", {"code": c})
    check("Còn 2 giờ là bay thì khách không hủy được, có báo", not cancelled(c) and "7A" in taken(near) and page.dom.all(cls="error"), page)
    far, _, _ = new_flight(datetime.now(VN) + timedelta(hours=3, minutes=5))
    b, c, _ = book(far, ["7A"], "Vừa kịp")
    page = b.submit("/cancel.php", {"code": c})
    check("Còn 3 giờ 5 phút thì khách hủy được", c and cancelled(c), page)
    row = next(iter(rows("/admin/bookings.php?q=" + quote(f"Sát giờ {RUN}"), RUN)), None)
    page = admin().submit("/admin/bookings.php", {"action": "cancel", "id": row or 0}, form_page="/admin/bookings.php")
    check("Admin vẫn hủy được khi còn 2 giờ", row and "7A" not in taken(near), page)


def t_privacy():
    fid, _, _ = new_flight()
    owner, code, page = book(fid, ["6A"], "Bí mật")
    need(code, f"chưa đặt được vé: {page}")
    secret = f"Bí mật 6A {RUN}"  # tên hành khách
    need(check("Chủ vé xem được vé của mình", secret in owner.get("/ticket.php?code=" + code).dom.text()), "không đọc được tên trên vé")
    stranger = Browser()
    got = stranger.follow(stranger.get("/ticket.php?code=" + code))
    check("Người lạ có mã nhưng chưa nhập số điện thoại thì không xem được vé", secret not in got.dom.text(), got)
    for label, c, phone in (("sai số điện thoại", code, "0900000001"), ("số điện thoại trống", code, ""), ("chỉ vài số cuối", code, "099"),
                            ("sai mã", "ZZZZZZZZ", PHONE), ("mã có SQL injection", "' OR '1'='1' -- ", PHONE),
                            ("số điện thoại có SQL injection", code, "' OR '1'='1"), ("dấu %", "%", "%")):
        b, got = lookup(c, phone)
        check(f"Tra vé với {label}: không lộ vé", secret not in got.dom.text() and got.status < 500, got)
        after = b.follow(b.get("/ticket.php?code=" + code))
        check(f"Tra vé với {label}: phiên đó vẫn không mở được vé", secret not in after.dom.text(), after)
    b = Browser()
    got = b.post("/ticket.php", {"code[]": code, "phone[]": PHONE})
    check("Tra vé với tham số dạng mảng không lỗi 500", got.status < 500 and secret not in got.dom.text(), got)
    _, got = lookup(code, "0900-000 099")
    check("Đúng mã, số điện thoại viết có dấu cách vẫn tra được", secret in got.dom.text(), got)

    for i, (booked, typed) in enumerate((("+84900000099", "0900000099"), ("0900000099", "+84 900 000 099"))):
        _, c, page = book(fid, [f"{8 + i}A"], "Mã vùng", phone=booked)
        _, got = lookup(c, typed)
        check(f"Đặt bằng số {booked}, tra bằng số {typed} vẫn ra vé", c and f"Mã vùng {8 + i}A {RUN}" in got.dom.text(), got)
    b, got = lookup(code)
    form = next((fields(f) for f in got.dom.all("form") if fields(f).get("action") == "close"), None)
    need(check("Trang vé có nút đóng vé", form and secret in got.dom.text(), got), "không có form đóng vé")
    b.post("/ticket.php", form, csrf=None)
    got = b.follow(b.get("/ticket.php?code=" + code))
    b.post("/cancel.php", {"code": code})
    check("Đóng vé rồi thì phiên đó không mở lại, không hủy được vé", secret not in got.dom.text() and not cancelled(code), got)
    _, got = lookup(code)
    check("Đóng vé không làm mất vé: tra lại bằng mã và số điện thoại vẫn ra", secret in got.dom.text(), got)

    stranger.post("/cancel.php", {"code": code})
    check("Người lạ biết mã cũng không hủy được vé", not cancelled(code) and "6A" in taken(fid))
    # Có vé của riêng mình rồi thử lấn sang vé người khác.
    other, own, _ = book(fid, ["6B"], "Người khác")
    got = other.follow(other.get("/ticket.php?code=" + code))
    other.post("/cancel.php", {"code": code})
    check("Khách có vé riêng cũng không xem, không hủy được vé người khác",
          own and secret not in got.dom.text() and not cancelled(code), got)
    other.post("/cancel.php", {"code[]": code})
    helper, _ = lookup(code)
    helper.post("/cancel.php", {"code": code})
    check("Tra đúng mã và số điện thoại thì hủy được từ máy khác", cancelled(code))


def t_closed():
    fid, code, departs = new_flight()
    b, kept, _ = book(fid, ["6A"], "Đặt trước khi đóng")
    page = flight_act("close", fid)
    got = Browser().post("/book.php", order(fid, ["6B"], "Đặt sau khi đóng"))
    check("Chuyến đã đóng thì không đặt được, không lỗi 500", not code_of(got) and got.status < 500 and
          f"Đặt sau khi đóng {RUN}" not in bookings(f"Đặt sau khi đóng {RUN}").replace("q=", ""), (str(page), str(got)))
    got = Browser().get(f"/?from=SGN&to=HAN&day={departs:%Y-%m-%d}")
    check("Chuyến đã đóng không còn để đặt trên trang tìm", f"flight={fid}" not in got.html, got)
    check("Vé đặt trước khi đóng vẫn xem được", kept and not cancelled(kept))
    flight_act("open", fid)
    _, c, page = book(fid, ["6B"], "Mở lại")
    check("Mở lại chuyến thì đặt được", c, page)


def t_price_change():
    fid, code, departs = new_flight()
    _, old, _ = book(fid, ["6A"], "Giá cũ")
    late = Browser()
    data = order(fid, ["6B"], "Giá mới")
    page = flight_act("edit", fid, flight_data(code, departs, eco=ECO + 7000))
    got = late.post("/book.php", data)
    need(check("Giá đổi lúc khách đang điền form thì bị 409, chưa giữ ghế", got.status == 409 and taken(fid) == {"6A"}, (str(page), str(got))),
         "giá chưa đổi")
    check("Trang 409 cho thấy giá mới", ECO + 7000 in amounts(late.follow(got).dom.text(True)), got)
    got = late.post("/book.php", {**data, "expected_total": ECO + 7000})
    check("Đồng ý giá mới thì đặt được", code_of(got), got)
    _, page = lookup(old)
    check("Vé đã đặt giữ giá cũ", ECO in amounts(page.dom.text()) and ECO + 7000 not in amounts(page.dom.text()), page)


def t_time_change():
    fid, code, departs = new_flight()
    b = Browser()
    old = book_form(b, fid, ["6A"])
    need(old.get("expected_flight"), "form đặt vé không có expected_flight")
    who = {"passenger[6A]": f"Đổi giờ {RUN}", "contact_name": f"Đổi giờ {RUN}", "phone": PHONE}
    for label, over in (("sai", {"expected_flight": "0" * len(old["expected_flight"])}), ("trống", {"expected_flight": ""}), ("thiếu", None),
                        ("dạng mảng", {"expected_flight[]": old["expected_flight"]})):
        data = {**old, **who, **(over or {})}
        if label in ("thiếu", "dạng mảng"):
            del data["expected_flight"]
        got = b.post("/book.php", data, csrf=None)
        check(f"expected_flight {label} thì bị 409, không giữ ghế", got.status == 409 and not taken(fid), got)
    later = departs + timedelta(hours=1, minutes=7)
    page = flight_act("edit", fid, flight_data(code, later))
    row = find_flights(code, flights[code]).get(fid) or find_flights(code, f"{later:%Y-%m-%d}").get(fid, "")
    flights[code] = f"{later:%Y-%m-%d}"
    need(check("Chuyến chưa ai đặt thì admin đổi được giờ", f"{later:%H:%M}" in row, page), "chưa đổi được giờ bay")
    got = b.post("/book.php", {**old, **who}, csrf=None)
    check("Giờ bay đổi lúc khách đang điền form cũ thì bị 409, không giữ ghế", got.status == 409 and not taken(fid), got)
    check("Trang 409 cho thấy giờ bay mới", f"{later:%H:%M}" in got.dom.text(), got)
    new = book_form(b, fid, ["6A"])
    got = b.post("/book.php", {**new, **who}, csrf=None)
    check("Mở lại form mới thì đặt được", code_of(got) and taken(fid) == {"6A"}, got)


def t_csrf():
    fid, code, departs = new_flight()
    owner, ticket, _ = book(fid, ["6A"], "Csrf")
    other = need(Browser().token(), "form chưa có mã CSRF")
    row = need(next(iter(rows("/admin/bookings.php?q=" + quote(f"Csrf {RUN}"), RUN)), None), "không thấy lượt đặt ở trang admin")
    posts = [(Browser(), "/book.php", order(fid, ["6B"], "Lén")), (Browser(), "/ticket.php", {"code": ticket, "phone": PHONE}),
             (owner, "/cancel.php", {"code": ticket}), (Browser(), "/admin/login.php", {"username": ADMIN[0], "password": ADMIN[1]}),
             (admin(), "/admin/flights.php", {"action": "close", "id": fid}), (admin(), "/admin/flights.php", {"action": "delete", "id": fid}),
             (admin(), "/admin/bookings.php", {"action": "cancel", "id": row}), (admin(), "/admin/logout.php", {})]
    for b, path, data in posts:
        b.get("/ticket.php")  # phiên đã mở sẵn, như trình duyệt của khách đang xem trang
        codes = [b.post(path, data, csrf=token).status for token in (None, "", "0" * 64, other)]
        codes.append(b.post(path, {**data, "csrf[]": "x"}, csrf=None).status)
        check(f"POST {path} {data.get('action', '')} thiếu, trống, sai, mượn mã CSRF hay dạng mảng đều bị 403", codes == [403] * 5, codes)
    check("Sau các lần thiếu CSRF: vé còn, ghế không đổi, chuyến còn bán, admin còn đăng nhập",
          not cancelled(ticket) and taken(fid) == {"6A"} and admin_in(admin()) and book(fid, ["6C"], "Sau CSRF")[1])


def t_admin_locked():
    fid, code, departs = new_flight()
    day = f"{departs:%Y-%m-%d}"
    _, ticket, _ = book(fid, ["6A"], "Khóa")
    row = need(next(iter(rows("/admin/bookings.php?q=" + quote(f"Khóa {RUN}"), RUN)), None), "không thấy lượt đặt ở trang admin")
    empty, empty_code, empty_at = new_flight()
    flights["ZT0001"] = day
    for path in ("/admin/", "/admin/index.php", "/admin/flights.php?day=" + day, "/admin/bookings.php?q=" + RUN):
        got = Browser().get(path)
        check(f"Chưa đăng nhập: GET {path.split('?')[0]} bị đưa về trang đăng nhập, không lộ dữ liệu",
              300 <= got.status < 400 and got.location.endswith("/admin/login.php") and RUN not in got.html and code not in got.html, got)
    for path, data in (("/admin/flights.php", {"action": "add", **flight_data("ZT0001", departs)}),
                       ("/admin/flights.php", {"action": "edit", "id": empty, **flight_data(empty_code, empty_at, eco=1)}),
                       ("/admin/flights.php", {"action": "close", "id": fid}), ("/admin/flights.php", {"action": "delete", "id": empty}),
                       ("/admin/bookings.php", {"action": "cancel", "id": row})):
        got = Browser().post(path, data)  # mã CSRF đúng của phiên lạ, để thứ chặn lại phải là quyền admin
        check(f"Chưa đăng nhập: POST {path} {data['action']} bị chặn",
              got.status == 403 or (300 <= got.status < 400 and got.location.endswith("/admin/login.php")), got)
    row = find_flights(empty_code, flights[empty_code]).get(empty, "")
    check("Gửi lén không hủy được vé, không đóng được chuyến", not cancelled(ticket) and book(fid, ["6B"], "Còn bán")[1])
    check("Gửi lén không xóa, không sửa giá, không thêm được chuyến", ECO in amounts(row) and not find_flights("ZT0001", day), row)
    for user, pw in ((ADMIN[0], "sai"), ("' OR '1'='1' -- ", "x"), (ADMIN[0] + "' -- ", "x"), (ADMIN[0], "' OR '1'='1"), ("", "")):
        b = Browser()
        page = b.submit("/admin/login.php", {"username": user, "password": pw}, form_page="/admin/login.php")
        check(f"Đăng nhập admin bằng {user!r} / {pw!r} không vào được", page.status < 500 and not admin_in(b), page)
    b = Browser()
    b.get("/admin/login.php")
    old = dict(b.cookies)
    b.submit("/admin/login.php", {"username": ADMIN[0], "password": ADMIN[1]}, form_page="/admin/login.php")
    check("Admin đăng nhập xong thì đổi mã phiên", admin_in(b) and old != b.cookies)
    b.post("/admin/logout.php", form_page="/admin/flights.php")
    check("Admin đăng xuất được", not admin_in(b))


def t_admin_flights():
    fid, code, departs = new_flight()
    day = f"{departs:%Y-%m-%d}"
    before = len(find_flights(code, day))
    good = flight_data(code, departs)
    page = flight_act("add", data=good)
    check("Thêm chuyến trùng mã và giờ bay thì báo lỗi", page.error and len(find_flights(code, day)) == before, page)
    for i, (label, over) in enumerate((
            ("điểm đi trùng điểm đến", dict(destination="SGN")), ("sân bay lạ", dict(origin="XXX")), ("mã trống", dict(code="")),
            ("mã quá dài", dict(code="ZT1234567")), ("giờ đến trước giờ đi", dict(arrives_at=(departs - timedelta(hours=1)).strftime("%Y-%m-%dT%H:%M"))),
            ("giờ bay là chữ", dict(departs_at="abc")), ("ngày không có thật", dict(departs_at="2027-02-30T08:00", arrives_at="2027-02-30T10:00")),
            ("giá âm", dict(price_economy=-1)), ("giá là chữ", dict(price_business="abc")), ("giá quá lớn", dict(price_economy="9" * 12)), ("giá thương gia thấp hơn phổ thông", dict(price_business=ECO - 1)))):
        bad = f"ZT00{i:02d}"
        flights[bad] = day
        page = flight_act("add", data=flight_data(bad, departs) | over)
        check(f"Thêm chuyến với {label} thì báo lỗi 422, không lưu", page.status == 422 and page.error and not find_flights(bad, day), page)
    page = flight_act("edit", fid, flight_data(code, departs, eco=ECO + 1000))
    check("Chuyến chưa có vé: sửa được giá", ECO + 1000 in amounts(find_flights(code, day).get(fid, "")), page)
    flight_act("edit", fid, good)
    _, ticket, _ = book(fid, ["6A"], "Giữ chuyến")
    page = flight_act("delete", fid)
    check("Chuyến đã có lượt đặt thì không xóa được", fid in find_flights(code, day) and not cancelled(ticket), page)
    flight_act("edit", fid, flight_data(code, departs, origin="DAD", destination="PQC"))
    _, page = lookup(ticket)
    check("Chuyến đã có lượt đặt thì không đổi được chặng bay", "DAD" not in page.dom.text() and "PQC" not in page.dom.text()
          and f"flight={fid}" in Browser().get(f"/?from=SGN&to=HAN&day={day}").html, page)
    empty, empty_code, _ = new_flight()
    need(empty in find_flights(empty_code, flights[empty_code]), "không thấy chuyến để thử xóa")
    page = flight_act("delete", empty)
    check("Chuyến chưa có lượt đặt thì xóa được, chuyến khác còn nguyên",
          not find_flights(empty_code, flights[empty_code]) and fid in find_flights(code, day), page)
    for query in ("page=-1", "page=abc", "page=" + "9" * 20, "day=abc", "from[]=x&day[]=1", "from=" + quote("' OR 1=1 -- ")):
        got = admin().get("/admin/flights.php?" + query)
        check(f"Danh sách chuyến với {query[:30]} không lỗi 500", got.status < 500, got)


def t_admin_bookings():
    fid, _, _ = new_flight()

    def money():
        """Doanh thu hôm nay và 7 ngày trên trang tổng quan."""
        out = {}
        for box in admin().get("/admin/").dom.all(cls="stat"):
            text = box.text().lower()
            if re.search(r"\d\s*(đ|₫)", text):
                strong = " ".join(s.text() for s in box.all("strong"))
                out["hôm nay" if "hôm nay" in text else "7 ngày" if "7 ngày" in text else text] = amounts(strong)[0]
        return out.get("hôm nay"), out.get("7 ngày")

    start = money()
    _, one, _ = book(fid, ["1A", "6A"], "Trùng Tên")
    _, two, _ = book(fid, ["6B"], "Trùng Tên")
    need(one and two, "chưa đặt được hai vé trùng tên")
    if None in start:
        check("Tổng quan có doanh thu hôm nay và 7 ngày", False, start)
    else:
        up = BIZ + 2 * ECO
        check("Đặt vé thì doanh thu hôm nay và 7 ngày tăng đúng số tiền", money() == (start[0] + up, start[1] + up), (start, money(), up))
    found = rows("/admin/bookings.php?q=" + quote(f"Trùng Tên {RUN}"), RUN)
    check("Admin tìm theo tên thấy cả hai lượt đặt trùng tên", len(found) == 2, found)
    for label, q in (("mã", one), ("số điện thoại", PHONE)):
        check(f"Admin tìm theo {label} thì ra", one in admin().get("/admin/bookings.php?q=" + quote(q)).dom.text())
    row = need(next((i for i, text in found.items() if one in text), None), "dòng của lượt đặt không có mã đặt chỗ")
    page = admin().submit("/admin/bookings.php", {"action": "cancel", "id": row}, form_page="/admin/bookings.php")
    check("Admin hủy đúng một lượt, người trùng tên còn nguyên", cancelled(one) and not cancelled(two) and taken(fid) == {"6B"}, page)
    if None not in start:
        check("Hủy vé thì doanh thu bớt đúng số tiền", money() == (start[0] + ECO, start[1] + ECO), (start, money()))
    page = admin().submit("/admin/bookings.php", {"action": "cancel", "id": "999999999"}, form_page="/admin/bookings.php")
    check("Admin hủy lượt đặt không có thật không lỗi 500", page.status < 500, page)
    for q in ("' OR '1'='1' -- ", "khong-co' OR contact_name LIKE '%", "\\", "'"):
        got = admin().get("/admin/bookings.php?q=" + quote(q))
        check(f"SQL injection ở ô tìm {q!r} không lòi ra lượt đặt nào", got.status == 200 and two not in got.dom.text(), got)
    for query in ("q[]=x", "page=-1", "page=abc", "page=" + "9" * 20, "flight=abc", "flight[]=1"):
        got = admin().get("/admin/bookings.php?" + query)
        check(f"Danh sách lượt đặt với {query[:20]} không lỗi 500", got.status < 500, got)


def t_xss():
    fid, _, departs = new_flight()
    for i, make in enumerate((lambda m: f'"><script>{m}</script>', lambda m: f"'\"><img src=x onerror={m}>")):
        mark = f"{RUN}k{i}"
        bad = make(mark)
        b = Browser()
        seat = f"{6 + i}A"
        got = b.post("/book.php", order(fid, [seat], phone="", contact_name=bad, email=bad, **{f"passenger[{seat}]": bad}))
        check(f"Form đặt vé điền lại sau lỗi: mã HTML chỉ là chữ ({i + 1})", not runs_markup(got, mark), got)
        got = b.post("/book.php", order(fid, [seat], contact_name=bad, **{f"passenger[{seat}]": bad}))
        if not code_of(got):
            check(f"Tên có mã HTML: không nhận cũng được ({i + 1})", got.status == 422, got)
            continue
        page = b.follow(got)
        check(f"Vé: mã HTML trong tên chỉ là chữ ({i + 1})", bad in page.dom.text() and not runs_markup(page, mark), page)
        page = admin().get("/admin/bookings.php?q=" + quote(bad))
        check(f"Admin: tên khách và ô tìm có mã HTML chỉ là chữ ({i + 1})",
              code_of(got) in page.dom.text() and not runs_markup(page, mark), page)
        for path in (f"/?from={quote(bad)}&to={quote(bad)}&day={quote(bad)}", f"/ticket.php?code={quote(bad)}",
                     f"/seats.php?flight={quote(bad)}", f"/book.php?flight={fid}&seats[]={quote(bad)}"):
            check(f"Địa chỉ {path.split('?')[0]} mang mã HTML chỉ là chữ ({i + 1})", not runs_markup(Browser().get(path), mark))
        _, page = lookup(bad, bad)
        check(f"Form tra vé điền lại: mã HTML chỉ là chữ ({i + 1})", not runs_markup(page, mark), page)


def t_departed():
    need(soon, "không có chuyến sắp bay để thử")
    wait = (soon["departs"].replace(tzinfo=VN) - datetime.now(VN)).total_seconds() + 2
    if wait > 0:
        print(f"  (chờ {wait:.0f} giây cho chuyến thử cất cánh)")
        time.sleep(wait)
    need(not cancelled(soon["ticket"]), "vé thử đã bị hủy từ trước giờ bay, có thể do ai đó đang dọn trang admin")
    got = Browser().post("/book.php", order(soon["id"], ["10B"], "Lỡ chuyến", expected_total=1000))
    check("Chuyến đã bay thì không đặt được, không lỗi 500", not code_of(got) and got.status < 500, got)
    page = soon["browser"].submit("/cancel.php", {"code": soon["ticket"]})
    check("Chuyến đã bay thì khách không hủy được", not cancelled(soon["ticket"]), page)
    row = need(soon["row"], "không biết id lượt đặt ở trang admin")
    page = admin().submit("/admin/bookings.php", {"action": "cancel", "id": row}, form_page="/admin/bookings.php")
    check("Chuyến đã bay thì admin cũng không hủy được", not cancelled(soon["ticket"]), page)


# ---------- Dọn ----------

def active(flight):
    """Id các lượt đặt còn hủy được của một chuyến, đọc qua mọi trang của danh sách."""
    out = set()
    for page in range(1, 20):
        path = f"/admin/bookings.php?flight={flight}&page={page}"
        if RUN not in admin().get(path).dom.text():
            break
        found = set(rows(path, RUN))
        if page > 1 and found and found <= out:
            break  # quá trang cuối thì trang có thể trả lại trang cũ
        out |= found
    return out


def cleanup():
    left, held = 0, []
    for code, day in flights.items():
        for fid in find_flights(code, day):
            for row in active(fid) if fid != soon.get("id") else ():
                admin().post("/admin/bookings.php", {"action": "cancel", "id": row}, form_page="/admin/bookings.php")
            flight_act("delete", fid)
            if fid not in find_flights(code, day):
                continue
            flight_act("close", fid)
            left += 1
            if fid != soon.get("id") and (active(fid) or not re.search(r"\bopen\b", find_flights(code, day)[fid])):
                # Chuyến đã đóng thì trong dòng có form action=open để mở bán lại.
                held.append(code)
    check("Dọn: mọi chuyến thử đã xóa hoặc đã đóng và không giữ ghế nào, trừ chuyến đã bay", not held, held)
    print(f"  Còn lại {left} chuyến ZT đã đóng: trang không cho xóa chuyến từng có lượt đặt")


SECTIONS = [("Chuyến sắp bay", t_soon), ("Trang khách và tìm chuyến", t_pages), ("Đặt vé", t_book), ("Tranh ghế cùng lúc", t_race),
            ("Hủy vé", t_cancel), ("Vé của người khác", t_privacy), ("Chuyến đã đóng", t_closed), ("Giá đổi", t_price_change), ("Giờ bay đổi", t_time_change),
            ("CSRF", t_csrf), ("Khóa trang admin", t_admin_locked), ("Admin: chuyến bay", t_admin_flights),
            ("Admin: lượt đặt và doanh thu", t_admin_bookings), ("XSS", t_xss), ("Chuyến đã bay", t_departed)]


def section(title, run):
    print(f"\n{title}")
    try:
        run()
    except Skip as why:
        skipped.append(title)
        print(f"  ----  Không kiểm được phần còn lại của mục này: {why}")
    except Exception:
        check(f"{title}: bài thử bị ngắt giữa chừng", False, traceback.format_exc(limit=-3))


def main():
    if urlsplit(BASE).hostname not in ("127.0.0.1", "localhost", "::1") and os.environ.get("ALLOW_REMOTE") != "1":
        print(f"Bộ kiểm tra tạo dữ liệu giả nên chỉ chạy trên máy mình. Muốn chạy vào {BASE} thì đặt ALLOW_REMOTE=1.")
        return 1
    try:
        Browser().get("/")
    except OSError as err:
        print(f"Không gọi được {BASE}: {err}. Trang đã chạy chưa?")
        return 1
    print(f"Kiểm tra {BASE}, dữ liệu thử có chữ {RUN}")
    try:
        for title, run in SECTIONS:
            section(title, run)
    except KeyboardInterrupt:
        skipped.append("Bị ngắt giữa chừng, các mục sau chưa chạy")
    finally:
        section("Dọn dữ liệu thử", cleanup)
    print("\nLỗi máy chủ")
    check("Không yêu cầu nào làm máy chủ trả lỗi 5xx", not server_errors,
          "\n             ".join(f"{k}: {v}" for k, v in server_errors.items()))
    print(f"\n{len(passed)} đạt, {len(failed)} hỏng, {len(skipped)} phần không kiểm được")
    for name in failed:
        print(f"  HỎNG  {name}")
    for name in skipped:
        print(f"  ----  {name}")
    return 1 if failed else 2 if skipped else 0


if __name__ == "__main__":
    sys.exit(main())
