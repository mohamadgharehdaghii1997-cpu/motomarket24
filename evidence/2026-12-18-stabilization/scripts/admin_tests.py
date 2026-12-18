"""
LOCAL-ONLY HTTP tests through wp-admin (cookie login of mmstab test vendors):
AJAX preflights (L1), trash / untrash / bulk trash / permanent delete.
Usage: python -I admin_tests.py <label>
"""
import http.cookiejar, json, os, re, subprocess, sys, urllib.parse, urllib.request, urllib.error, html

sys.stdout.reconfigure(encoding="utf-8")
HERE = os.path.dirname(os.path.abspath(__file__))
BASE = "http://localhost:8080"
RUNTIME = r"C:\Users\Alex\Desktop\New folder\motomarket24-runtime"
WPROOT = r"C:\Users\Alex\Desktop\New folder\motomarket24\app\public"
creds = json.load(open(os.path.join(HERE, "creds.json")))
fx = json.load(open(os.path.join(HERE, "fixtures.json")))


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *a, **k):
        return None


def session(user):
    jar = http.cookiejar.CookieJar()
    op = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar), NoRedirect)
    op.open(BASE + "/wp-login.php").read()
    data = urllib.parse.urlencode({"log": creds[user]["login"], "pwd": creds[user]["password"], "wp-submit": "Log In", "testcookie": "1", "redirect_to": BASE + "/wp-admin/"}).encode()
    try:
        op.open(BASE + "/wp-login.php", data)
    except urllib.error.HTTPError as e:
        if e.code not in (301, 302):
            raise
    names = [c.name for c in jar]
    assert any(n.startswith("wordpress_logged_in_") for n in names), "login failed for " + user
    return op, jar


def fetch(op, url, data=None):
    try:
        r = op.open(url, urllib.parse.urlencode(data, doseq=True).encode() if data is not None else None, timeout=60)
        return r.status, r.read().decode("utf-8", "replace"), r.headers.get("Location", "")
    except urllib.error.HTTPError as e:
        return e.code, e.read().decode("utf-8", "replace"), e.headers.get("Location", "")


def server_nonce(jar, user_id, action):
    """Nonce for an action the vendor UI never shows (to test the capability layer, not the nonce)."""
    cookie = next(c for c in jar if c.name.startswith("wordpress_logged_in_"))
    code = (
        "wp_set_current_user(%d); $_COOKIE[LOGGED_IN_COOKIE] = urldecode(getenv('MM_COOKIE'));"
        " echo wp_create_nonce('%s');" % (user_id, action)
    )
    env = dict(os.environ, MM_COOKIE=cookie.value)
    out = subprocess.run([os.path.join(RUNTIME, "php", "php.exe"), os.path.join(RUNTIME, "dl", "wp-cli.phar"), "eval", code],
                         cwd=WPROOT, env=env, capture_output=True, text=True)
    return out.stdout.strip()[-10:]


def post_status(pid):
    out = subprocess.run([os.path.join(RUNTIME, "php", "php.exe"), os.path.join(RUNTIME, "dl", "wp-cli.phar"), "eval",
                          "$p = get_post(%d); echo $p ? $p->post_status : 'GONE';" % pid], cwd=WPROOT, capture_output=True, text=True)
    return out.stdout.strip()


def meta(pid, key):
    out = subprocess.run([os.path.join(RUNTIME, "php", "php.exe"), os.path.join(RUNTIME, "dl", "wp-cli.phar"), "eval",
                          "echo get_post_meta(%d, '%s', true);" % (pid, key)], cwd=WPROOT, capture_output=True, text=True)
    return out.stdout.strip()


def short(body):
    t = re.sub(r"<[^>]+>", " ", body)
    t = html.unescape(re.sub(r"\s+", " ", t)).strip()
    return t[:110]


label = sys.argv[1] if len(sys.argv) > 1 else "run"
results = []


def record(tid, status, info, ok, extra=""):
    results.append({"test": tid, "status": status, "info": info, "pass": ok, "extra": extra})
    print(f"{'PASS' if ok else 'FAIL'}  {tid:44s} {status}  {info[:90]} {extra}")


opA, jarA = session("a")
# Nonces from vendor A's own edit page.
st, page, _ = fetch(opA, f"{BASE}/wp-admin/post.php?post={fx['a_var']}&action=edit")
m_save = re.search(r'"save_variations_nonce":"([0-9a-f]+)"', page)
m_link = re.search(r'"link_variation_nonce":"([0-9a-f]+)"', page)
assert m_save and m_link, "variation nonces not found (edit page status %s)" % st
save_nonce, link_nonce = m_save.group(1), m_link.group(1)
AJAX = BASE + "/wp-admin/admin-ajax.php"
v0 = fx["a_var_variations"][0]

def save_variations_body(product_id, var_id, price, color):
    return {
        "security": save_nonce, "product_id": product_id, "product-type": "variable",
        "variable_post_id[0]": var_id, "variable_regular_price[0]": price,
        "attribute_pa_mmstabcolor[0]": color, "variable_menu_order[0]": "0",
    }

# J1 valid own save (action in body).
b = save_variations_body(fx["a_var"], v0, "701", "black"); b["action"] = "woocommerce_save_variations"
st, body, _ = fetch(opA, AJAX, b)
record("J1 own save_variations valid (body action)", st, short(body), st == 200 and meta(v0, "_regular_price") == "701", "price=" + meta(v0, "_regular_price"))

# J2 invalid attribute value, action in body -> MotoMarket preflight rejects.
b = save_variations_body(fx["a_var"], v0, "702", "not-a-registered-term"); b["action"] = "woocommerce_save_variations"
st, body, _ = fetch(opA, AJAX, b)
record("J2 own invalid attr (body action)", st, short(body), st == 400 and meta(v0, "_regular_price") == "701", "price=" + meta(v0, "_regular_price"))

# J3 same, action only in the query string (L1).
b = save_variations_body(fx["a_var"], v0, "703", "not-a-registered-term")
st, body, _ = fetch(opA, AJAX + "?action=woocommerce_save_variations", b)
record("J3 own invalid attr (query action, L1)", st, short(body), st == 400 and meta(v0, "_regular_price") == "701", "price=" + meta(v0, "_regular_price") + " attr=" + meta(v0, "attribute_pa_mmstabcolor"))

# J4/J5 other vendor's product.
bv0 = fx["b_var_variations"][0]
b = save_variations_body(fx["b_var"], bv0, "1", "black"); b["action"] = "woocommerce_save_variations"
st, body, _ = fetch(opA, AJAX, b)
record("J4 other save_variations (body action)", st, short(body), st in (400, 403) and meta(bv0, "_regular_price") == "500", "B price=" + meta(bv0, "_regular_price"))
b = save_variations_body(fx["b_var"], bv0, "2", "black")
st, body, _ = fetch(opA, AJAX + "?action=woocommerce_save_variations", b)
record("J5 other save_variations (query action)", st, short(body), meta(bv0, "_regular_price") == "500", "B price=" + meta(bv0, "_regular_price"))

# J6-J8 link all variations.
st, body, _ = fetch(opA, AJAX, {"action": "woocommerce_link_all_variations", "security": link_nonce, "post_id": fx["a_var"]})
record("J6 own link_all (body action)", st, short(body), st == 200)
st, body, _ = fetch(opA, AJAX, {"action": "woocommerce_link_all_variations", "security": link_nonce, "post_id": fx["b_var"]})
record("J7 other link_all (body action)", st, short(body), st in (400, 403) or body.strip() in ("-1", "0"))
st, body, _ = fetch(opA, AJAX + "?action=woocommerce_link_all_variations", {"security": link_nonce, "post_id": fx["b_var"]})
record("J8 other link_all (query action)", st, short(body), st in (400, 403) or body.strip() in ("-1", "0"))


# E: post.php product save with a custom (non-global) attribute, which the
# MotoMarket save preflight rejects. L1 variants: action only in the query
# string, and no post_type field.
def attrs(pid):
    out = subprocess.run([os.path.join(RUNTIME, "php", "php.exe"), os.path.join(RUNTIME, "dl", "wp-cli.phar"), "eval",
                          "$a = get_post_meta(%d, '_product_attributes', true); echo is_array($a) ? implode(',', array_keys($a)) : '-';" % pid], cwd=WPROOT, capture_output=True, text=True)
    return out.stdout.strip()

ep = fx["a_simple"]
for tid, qs, with_action, with_type in (
    ("E1 post.php custom attr (body action)", "", True, True),
    ("E2 post.php custom attr (query action, L1)", "?action=editpost", False, True),
    ("E3 post.php custom attr (no post_type, L1)", "", True, False),
):
    st, editpage, _ = fetch(opA, f"{BASE}/wp-admin/post.php?post={ep}&action=edit")
    mn = re.search(r'id="_wpnonce" name="_wpnonce" value="([0-9a-f]+)"', editpage)
    data = {"_wpnonce": mn.group(1) if mn else "", "post_ID": ep, "post_title": "MMStab A Simple", "product-type": "simple",
            "_regular_price": "1000", "attribute_names[0]": "MMStab Custom", "attribute_values[0]": "x | y",
            "attribute_visibility[0]": "1", "attribute_position[0]": "0", "original_post_status": "publish", "post_status": "publish"}
    if with_action:
        data["action"] = "editpost"
    if with_type:
        data["post_type"] = "product"
    st, body, loc = fetch(opA, f"{BASE}/wp-admin/post.php{qs}", data)
    a = attrs(ep)
    record(tid, st, loc or short(body), "mmstab-custom" not in a and "MMStab Custom" not in a, "attrs=" + a)

# Trash / untrash / delete through wp-admin.
st, listpage, _ = fetch(opA, f"{BASE}/wp-admin/edit.php?post_type=product")
own = fx["a_simple_2"]
m = re.search(r'post\.php\?post=%d&amp;action=trash&amp;_wpnonce=([0-9a-f]+)' % own, listpage)
record("D0 own trash link present in vendor list", st, "nonce found" if m else "no trash link", bool(m))
if m:
    st, body, loc = fetch(opA, f"{BASE}/wp-admin/post.php?post={own}&action=trash&_wpnonce={m.group(1)}")
    record("D1 own trash", st, loc or short(body), post_status(own) == "trash", "status=" + post_status(own))
    st, trashpage, _ = fetch(opA, f"{BASE}/wp-admin/edit.php?post_status=trash&post_type=product")
    mu = re.search(r'post\.php\?post=%d&amp;action=untrash&amp;_wpnonce=([0-9a-f]+)' % own, trashpage)
    if mu:
        st, body, loc = fetch(opA, f"{BASE}/wp-admin/post.php?post={own}&action=untrash&_wpnonce={mu.group(1)}")
        record("D2 own untrash", st, loc or short(body), post_status(own) in ("draft", "publish"), "status=" + post_status(own))
    else:
        record("D2 own untrash", st, "no untrash link", False)

uid_a = fx["vendor_a"]
other = fx["b_simple"]
st, body, _ = fetch(opA, f"{BASE}/wp-admin/post.php?post={other}&action=trash&_wpnonce={server_nonce(jarA, uid_a, 'trash-post_%d' % other)}")
record("D3 other trash (valid nonce)", st, short(body), post_status(other) == "publish", "B status=" + post_status(other))

mb = re.search(r'name="_wpnonce" value="([0-9a-f]+)"', listpage)
own2 = fx["a_simple"]
st, body, loc = fetch(opA, f"{BASE}/wp-admin/edit.php?" + urllib.parse.urlencode({"post_type": "product", "action": "trash", "post[]": [own2, other], "_wpnonce": mb.group(1) if mb else ""}, doseq=True))
record("D4 bulk trash own+other", st, loc or short(body), post_status(other) == "publish", f"own={post_status(own2)} B={post_status(other)}")

# B's product moved to trash by the admin (CLI) to test cross-vendor untrash / delete.
subprocess.run([os.path.join(RUNTIME, "php", "php.exe"), os.path.join(RUNTIME, "dl", "wp-cli.phar"), "eval", "wp_trash_post(%d);" % fx["b_draft"]], cwd=WPROOT, capture_output=True)
bd = fx["b_draft"]
st, body, _ = fetch(opA, f"{BASE}/wp-admin/post.php?post={bd}&action=untrash&_wpnonce={server_nonce(jarA, uid_a, 'untrash-post_%d' % bd)}")
record("D5 other untrash (valid nonce)", st, short(body), post_status(bd) == "trash", "B status=" + post_status(bd))
st, body, _ = fetch(opA, f"{BASE}/wp-admin/post.php?post={bd}&action=delete&_wpnonce={server_nonce(jarA, uid_a, 'delete-post_%d' % bd)}")
record("D7 other permanent delete (valid nonce)", st, short(body), post_status(bd) == "trash", "B status=" + post_status(bd))

# Own permanent delete (documents current behaviour; decision OPEN).
if post_status(own2) != "trash":
    subprocess.run([os.path.join(RUNTIME, "php", "php.exe"), os.path.join(RUNTIME, "dl", "wp-cli.phar"), "eval", "wp_trash_post(%d);" % own2], cwd=WPROOT, capture_output=True)
st, trashpage, _ = fetch(opA, f"{BASE}/wp-admin/edit.php?post_status=trash&post_type=product")
md = re.search(r'post\.php\?post=%d&amp;action=delete&amp;_wpnonce=([0-9a-f]+)' % own2, trashpage)
record("D6a own 'delete permanently' link shown", st, "shown" if md else "not shown", True, "(behaviour record)")
if md:
    st, body, loc = fetch(opA, f"{BASE}/wp-admin/post.php?post={own2}&action=delete&_wpnonce={md.group(1)}")
    record("D6 own permanent delete", st, loc or short(body), True, "status=" + post_status(own2) + " (behaviour record)")

json.dump(results, open(os.path.join(HERE, f"admin-results-{label}.json"), "w", encoding="utf-8"), ensure_ascii=False, indent=1)
print(f"\n{sum(r['pass'] for r in results)}/{len(results)} as expected")
