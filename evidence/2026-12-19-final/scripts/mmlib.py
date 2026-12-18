"""
Shared helpers for the LOCAL-ONLY MotoMarket test harness (2026-12-19).

Everything here talks to the local copy at http://localhost:8080 (PHP built-in
server + local MySQL). Nothing here may be pointed at the Clone or the main site.

Secrets (test passwords, application passwords) are read from MM_SECRETS_DIR,
which lives outside the repository; they are never printed or written to results.
"""
import base64, html, http.cookiejar, json, os, re, subprocess, sys, time, urllib.error, urllib.parse, urllib.request

sys.stdout.reconfigure(encoding="utf-8")
HERE = os.path.dirname(os.path.abspath(__file__))
BASE = os.environ.get("MM_BASE", "http://localhost:8080")
RUNTIME = os.environ.get("MM_RUNTIME", r"C:\Users\Alex\Desktop\New folder\motomarket24-runtime")
WPROOT = os.environ.get("MM_WPROOT", r"C:\Users\Alex\Desktop\New folder\motomarket24\app\public")
SECRETS = os.environ.get("MM_SECRETS_DIR", os.path.join(RUNTIME, "test-secrets"))
RESULTS = os.path.join(os.path.dirname(HERE), "results")
assert BASE.startswith("http://localhost:") or BASE.startswith("http://127.0.0.1:"), "local copy only"

creds = json.load(open(os.path.join(SECRETS, "creds.json"), encoding="utf-8"))
fx = json.load(open(os.path.join(SECRETS, "fixtures.json"), encoding="utf-8"))


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *a, **k):
        return None


def opener(jar=None):
    jar = jar if jar is not None else http.cookiejar.CookieJar()
    return urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar), NoRedirect), jar


def fetch(op, url, data=None, method=None, headers=None, json_body=None, base=None):
    if not url.startswith("http"):
        url = (base or BASE) + url
    body = None
    hdrs = dict(headers or {})
    if json_body is not None:
        body = json.dumps(json_body).encode()
        hdrs["Content-Type"] = "application/json"
    elif data is not None:
        body = urllib.parse.urlencode(data, doseq=True).encode()
    req = urllib.request.Request(url, data=body, headers=hdrs, method=method)
    try:
        r = op.open(req, timeout=120)
        return r.status, r.read().decode("utf-8", "replace"), r.headers
    except urllib.error.HTTPError as e:
        return e.code, e.read().decode("utf-8", "replace"), e.headers


def admin_password():
    with open(os.path.join(RUNTIME, "admin-password.txt"), encoding="utf-8") as fh:
        return fh.read().strip().split("=", 1)[1]


def wp_login(login, password):
    op, jar = opener()
    fetch(op, "/wp-login.php")
    fetch(op, "/wp-login.php", {"log": login, "pwd": password, "wp-submit": "Log In", "testcookie": "1", "redirect_to": BASE + "/wp-admin/"})
    assert any(c.name.startswith("wordpress_logged_in_") for c in jar), "login failed for " + login
    return op, jar


def admin_session():
    return wp_login(creds["admin"]["login"], admin_password())


def vendor_session(k):
    c = creds["mmfin_vendor_" + k]
    return wp_login(c["login"], c["password"])


def rest(who, method, path, body=None):
    """Real HTTP REST call with an Application Password (Basic auth)."""
    if who == "guest":
        hdr = {}
    else:
        c = creds["admin"] if who == "admin" else creds["mmfin_vendor_" + who]
        login = c["login"]
        hdr = {"Authorization": "Basic " + base64.b64encode((login + ":" + c["app"]).encode()).decode()}
    op, _ = opener()
    st, b, h = fetch(op, "/wp-json" + path, method=method, headers=hdr, json_body=body)
    try:
        j = json.loads(b)
    except Exception:
        j = None
    return st, j, b


def php(args, env_extra=None):
    env = dict(os.environ, **(env_extra or {}))
    out = subprocess.run([os.path.join(RUNTIME, "php", "php.exe"), os.path.join(RUNTIME, "dl", "wp-cli.phar")] + args,
                         cwd=WPROOT, env=env, capture_output=True, text=True, encoding="utf-8")
    return out.stdout.strip(), out.stderr.strip()


def probe(*queries):
    """Read-only database check through probe.php (label: DB Verification)."""
    out, err = php(["eval-file", os.path.join(HERE, "probe.php")], {"MM_PROBE": json.dumps(list(queries))})
    try:
        return json.loads(out[out.index("{"):])
    except Exception:
        raise RuntimeError("probe failed: " + out[-300:] + err[-300:])


def setup_eval(code):
    """Test-data setup on LOCAL test objects only (label: setup, not a test)."""
    out, err = php(["eval", code])
    return out


def server_nonce(jar, user_id, action):
    """A valid nonce for a form the user interface never shows, to test the capability layer behind it."""
    cookie = next(c for c in jar if c.name.startswith("wordpress_logged_in_"))
    code = ("wp_set_current_user(%d); $_COOKIE[LOGGED_IN_COOKIE] = urldecode(getenv('MM_COOKIE'));"
            " echo 'N=' . wp_create_nonce('%s');" % (user_id, action))
    out, _ = php(["eval", code], {"MM_COOKIE": cookie.value})
    return out.split("N=")[-1].strip()


def text(body, n=140):
    t = re.sub(r"<script.*?</script>|<style.*?</style>", " ", body, flags=re.S)
    t = re.sub(r"<[^>]+>", " ", t)
    return html.unescape(re.sub(r"\s+", " ", t)).strip()[:n]


class StoreApi:
    """A guest (or cookie-authenticated) shopper using the real Store API over HTTP."""

    def __init__(self, op=None, jar=None):
        self.op, self.jar = (op, jar) if op else opener()
        self.nonce = None

    def call(self, method, path, body=None):
        hdr = {"Nonce": self.nonce} if self.nonce else {}
        st, b, h = fetch(self.op, "/wp-json/wc/store/v1" + path, method=method, headers=hdr, json_body=body)
        if h.get("Nonce"):
            self.nonce = h.get("Nonce")
        try:
            return st, json.loads(b)
        except Exception:
            return st, b

    def add(self, pid, qty=1):
        if not self.nonce:
            self.call("GET", "/cart")
        return self.call("POST", "/cart/add-item", {"id": pid, "quantity": qty})

    def checkout(self, method="bacs", email="buyer@example.invalid"):
        addr = {"first_name": "Test", "last_name": "Buyer", "address_1": "Test street 1", "city": "Tehran",
                "state": "THR", "postcode": "1234567890", "country": "IR", "phone": "09125550900"}
        b = dict(addr, email=email)
        return self.call("POST", "/checkout", {"billing_address": b, "shipping_address": addr, "payment_method": method})


class Results:
    def __init__(self, suite, label):
        self.suite, self.label, self.rows = suite, label, []

    def add(self, tid, title, kind, expect, got, ok, note=""):
        self.rows.append({"id": tid, "title": title, "type": kind, "expect": expect, "got": got, "pass": bool(ok), "note": note})
        print(("PASS " if ok else "FAIL ") + tid + " [" + kind + "] " + title + " -> " + json.dumps(got, ensure_ascii=False)[:220])

    def save(self):
        os.makedirs(RESULTS, exist_ok=True)
        path = os.path.join(RESULTS, "%s-%s.json" % (self.suite, self.label))
        summary = {"suite": self.suite, "label": self.label, "time": time.strftime("%Y-%m-%d %H:%M:%S %z"),
                   "base": BASE, "passed": sum(r["pass"] for r in self.rows), "total": len(self.rows), "rows": self.rows}
        with open(path, "w", encoding="utf-8") as fh:
            json.dump(summary, fh, ensure_ascii=False, indent=1)
        print("== %s/%s: %d/%d  -> %s" % (self.suite, self.label, summary["passed"], summary["total"], path))
