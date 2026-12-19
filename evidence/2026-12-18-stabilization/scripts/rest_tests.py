"""
LOCAL-ONLY HTTP REST tests for MotoMarket H1 (route case sensitivity) and
vendor REST paths. Real HTTP requests to http://localhost:8080 with
Application Password Basic auth of the mmstab test vendors.
Usage: python rest_tests.py <label>   (writes results-<label>.json)
"""
import base64, json, sys, os, urllib.request, urllib.error, urllib.parse

sys.stdout.reconfigure(encoding="utf-8")
HERE = os.path.dirname(os.path.abspath(__file__))
BASE = "http://localhost:8080/"
creds = json.load(open(os.path.join(HERE, "creds.json")))
fx = json.load(open(os.path.join(HERE, "fixtures.json")))


def call(user, method, route, body=None):
    url = BASE + "?" + urllib.parse.urlencode({"rest_route": route})
    data = json.dumps(body).encode() if body is not None else None
    req = urllib.request.Request(url, data=data, method=method)
    c = creds[user]
    req.add_header("Authorization", "Basic " + base64.b64encode(f"{c['login']}:{c['app']}".encode()).decode())
    req.add_header("Content-Type", "application/json")
    try:
        with urllib.request.urlopen(req, timeout=60) as r:
            raw = r.read().decode("utf-8", "replace")
            status = r.status
    except urllib.error.HTTPError as e:
        raw = e.read().decode("utf-8", "replace")
        status = e.code
    try:
        js = json.loads(raw)
    except Exception:
        js = {"_raw": raw[:200]}
    return status, js


def summary(js):
    if isinstance(js, dict):
        if "code" in js:
            return js.get("code")
        if "id" in js:
            return f"id={js['id']} status={js.get('status')}"
        if any(k in js for k in ("create", "update", "delete")):
            parts = []
            for k in ("create", "update", "delete"):
                items = js.get(k) or []
                errs = [i.get("error", {}).get("code") for i in items if isinstance(i, dict) and "error" in i]
                parts.append(f"{k}:{len(items)}" + (f" errors={errs}" if errs else ""))
            return " ".join(parts)
        if "count" in js or "deleted_count" in js:
            return f"count={js.get('count')} deleted={js.get('deleted_count')}"
    if isinstance(js, list):
        return f"list[{len(js)}]"
    return str(js)[:80]


A, B = fx["a_simple"], fx["b_simple"]
T = [
    # id, user, method, route, body, expected-after-fix (status set)
    ("P1 own GET", "a", "GET", f"/wc/v3/products/{A}", None, {200}),
    ("P2 own edit", "a", "PUT", f"/wc/v3/products/{A}", {"regular_price": "1100"}, {200}),
    ("P2u own edit UPPER", "a", "PUT", f"/WC/V3/PRODUCTS/{A}", {"regular_price": "1150"}, {200}),
    ("P3 own duplicate", "a", "POST", f"/wc/v3/products/{A}/duplicate", {}, {201, 200}),
    ("P3u own duplicate UPPER", "a", "POST", f"/wc/v3/products/{A}/DUPLICATE", {}, {201, 200}),
    ("P4 own variations batch", "a", "POST", f"/wc/v3/products/{fx['a_var']}/variations/batch", {"update": [{"id": fx["a_var_variations"][0], "regular_price": "600"}]}, {200}),
    ("P4u own variations batch UPPER", "a", "POST", f"/wc/v3/Products/{fx['a_var']}/Variations/Batch", {"update": [{"id": fx["a_var_variations"][0], "regular_price": "610"}]}, {200}),
    ("P5 own products batch", "a", "POST", "/wc/v3/products/batch", {"update": [{"id": fx["a_simple_2"], "regular_price": "1200"}]}, {200}),
    ("P5u own products batch UPPER", "a", "POST", "/WC/V3/PRODUCTS/BATCH", {"update": [{"id": fx["a_simple_2"], "regular_price": "1210"}]}, {200}),
    ("P6 own generate", "a", "POST", f"/wc/v3/products/{fx['a_var']}/variations/generate", {}, {200}),
    ("P7 vendor A create", "a", "POST", "/wc/v3/products", {"name": "MMStab A Created", "type": "simple", "regular_price": "900", "categories": [{"id": 17}]}, {201}),
    ("P8 vendor A create UPPER", "a", "POST", "/WC/V3/PRODUCTS", {"name": "MMStab A Created U", "type": "simple", "regular_price": "900", "categories": [{"id": 17}]}, {201}),
    ("N1 dup other draft", "a", "POST", f"/wc/v3/products/{fx['b_draft']}/duplicate", {}, {403}),
    ("N2 dup other draft UPPER", "a", "POST", f"/wc/v3/products/{fx['b_draft']}/DUPLICATE", {}, {403}),
    ("N2b dup other draft MixedNS", "a", "POST", f"/Wc/V3/Products/{fx['b_draft']}/duplicate", {}, {403}),
    ("N3 edit other UPPER", "a", "PUT", f"/WC/V3/PRODUCTS/{B}", {"name": "hacked"}, {403, 401}),
    ("N4 generate+delete other UPPER", "a", "POST", f"/wc/v3/products/{fx['b_var']}/VARIATIONS/GENERATE", {"delete": True}, {403}),
    ("N4l generate+delete other", "a", "POST", f"/wc/v3/products/{fx['b_var']}/variations/generate", {"delete": True}, {403}),
    ("N5 batch other UPPER", "a", "POST", "/wc/v3/PRODUCTS/batch", {"update": [{"id": B, "regular_price": "1"}]}, {403}),
    ("N6 inject term UPPER", "a", "PUT", f"/wc/v3/Products/{A}", {"attributes": [{"id": fx["attr_id"], "options": ["MMStab Injected Upper"], "visible": True}]}, {403, 400}),
    ("N6l inject term", "a", "PUT", f"/wc/v3/products/{A}", {"attributes": [{"id": fx["attr_id"], "options": ["MMStab Injected Lower"], "visible": True}]}, {403, 400}),
    ("N7 C (2 stores) create", "c", "POST", "/wc/v3/products", {"name": "MMStab C Created", "type": "simple", "regular_price": "900", "categories": [{"id": 17}]}, {403}),
    ("N7u C (2 stores) create UPPER", "c", "POST", "/WC/V3/PRODUCTS", {"name": "MMStab C Created U", "type": "simple", "regular_price": "900", "categories": [{"id": 17}]}, {403}),
    ("N8 C create wp/v2", "c", "POST", "/wp/v2/product", {"title": "MMStab C wp2", "status": "draft"}, {403}),
    ("N8u C create WP/V2 UPPER", "c", "POST", "/WP/V2/PRODUCT", {"title": "MMStab C wp2 U", "status": "draft"}, {403}),
    ("N9 edit other variation UPPER", "a", "PUT", f"/WC/V3/products/{fx['b_var']}/variations/{fx['b_var_variations'][0]}", {"regular_price": "1"}, {403, 401}),
    ("N10 batch delete other variations UPPER", "a", "POST", f"/wc/v3/products/{fx['b_var']}/VARIATIONS/batch", {"delete": [fx["b_var_variations"][1]]}, {403}),
]

def main():
    label = sys.argv[1] if len(sys.argv) > 1 else "run"
    only = sys.argv[2:]  # optional test ids prefix filter
    results = []
    for tid, user, method, route, body, expected in T:
        if only and not any(tid.startswith(o) for o in only):
            continue
        status, js = call(user, method, route, body)
        ok = status in expected
        results.append({"test": tid, "user": user, "method": method, "route": route, "status": status, "summary": summary(js), "expected": sorted(expected), "pass": ok})
        print(f"{'PASS' if ok else 'FAIL'}  {tid:36s} {method:5s} {status}  {summary(js)}")
    json.dump(results, open(os.path.join(HERE, f"results-{label}.json"), "w", encoding="utf-8"), ensure_ascii=False, indent=1)
    print(f"\n{sum(r['pass'] for r in results)}/{len(results)} as expected-after-fix")


if __name__ == "__main__":
    main()
