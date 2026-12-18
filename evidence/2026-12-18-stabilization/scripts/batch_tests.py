"""LOCAL-ONLY HTTP REST tests: batch item limit, batch/REST delete behaviour."""
import json, os, sys, subprocess
sys.stdout.reconfigure(encoding="utf-8")
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from rest_tests import call, summary, fx  # noqa: E402  (rest_tests runs its suite only under __main__)

RUNTIME = r"C:\Users\Alex\Desktop\New folder\motomarket24-runtime"
WPROOT = r"C:\Users\Alex\Desktop\New folder\motomarket24\app\public"


def status_of(pid):
    out = subprocess.run([os.path.join(RUNTIME, "php", "php.exe"), os.path.join(RUNTIME, "dl", "wp-cli.phar"), "eval",
                          "$p = get_post(%d); echo $p ? $p->post_status : 'GONE';" % pid], cwd=WPROOT, capture_output=True, text=True)
    return out.stdout.strip()


rows = []
def rec(tid, st, js, ok, extra=""):
    rows.append({"test": tid, "status": st, "summary": summary(js), "pass": ok, "extra": extra})
    print(f"{'PASS' if ok else 'FAIL'}  {tid:46s} {st}  {summary(js)} {extra}")

a1, a2 = fx["a_simple"], fx["a_simple_2"]
st, js = call("a", "POST", "/wc/v3/products/batch", {"update": [{"id": a1, "regular_price": "1300"}] * 101})
rec("B1 vendor batch 101 items (limit 100)", st, js, st == 413)
st, js = call("a", "POST", "/wc/v3/products/batch", {"update": [{"id": a1, "regular_price": "1301"}] * 100})
rec("B2 vendor batch 100 items", st, js, st == 200)
st, js = call("a", "POST", f"/wc/v3/products/{fx['a_var']}/variations/batch", {"update": [{"id": fx["a_var_variations"][0], "regular_price": "620"}] * 101})
rec("B3 vendor variations batch 101 items", st, js, st == 413)
st, js = call("a", "DELETE", f"/wc/v3/products/{a2}")
rec("B4 REST DELETE own (no force)", st, js, st == 200, "status=" + status_of(a2))
st, js = call("a", "DELETE", f"/wc/v3/products/{fx['b_simple']}")
rec("B5 REST DELETE other", st, js, st == 403, "B status=" + status_of(fx["b_simple"]))
st, js = call("a", "POST", "/wc/v3/products/batch", {"delete": [a1]})
rec("B6 vendor batch delete own (behaviour record)", st, js, True, "status=" + status_of(a1))
st, js = call("a", "POST", "/wc/v3/products/batch", {"delete": [fx["b_simple"]]})
rec("B7 vendor batch delete other", st, js, st == 403, "B status=" + status_of(fx["b_simple"]))
st, js = call("a", "DELETE", f"/wc/v3/products/{fx['a_var']}/variations/{fx['a_var_variations'][2]}", None)
rec("B8 REST DELETE own variation (behaviour record)", st, js, True, "status=" + status_of(fx["a_var_variations"][2]))

json.dump(rows, open(os.path.join(os.path.dirname(os.path.abspath(__file__)), "batch-results.json"), "w", encoding="utf-8"), ensure_ascii=False, indent=1)
print(f"\n{sum(r['pass'] for r in rows)}/{len(rows)} as expected")
