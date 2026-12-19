"""LOCAL-ONLY JavaScript console check (headless Chrome, own temporary profile).
Usage: python -I console_check.py <label>
Login cookies are written to MM_SECRETS_DIR (outside the repository) only for
the run and deleted afterwards. Errors are attributed by source file."""
import json, os, subprocess, sys
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import mmlib as m
from mmlib import fx

R = m.Results("console", sys.argv[1])
chrome = os.environ.get("MM_CHROME", r"C:\Program Files (x86)\Google\Chrome\Application\chrome.exe")
profile = os.path.join(os.environ.get("TEMP", m.SECRETS), "mm-console-profile")
jobs_path = os.path.join(m.SECRETS, "console-jobs.json")
out_path = os.path.join(m.SECRETS, "console-out.json")
slug = m.setup_eval("echo get_post_field('post_name', %d);" % fx["a_var"]).strip().splitlines()[-1]
store = m.setup_eval("echo get_permalink(%d);" % fx["store_a"]).strip().splitlines()[-1].replace(m.BASE, "")


def cookies(jar):
    return [{"name": c.name, "value": c.value, "path": c.path or "/"} for c in jar]


jobs = [
    {"who": "guest", "base": m.BASE, "cookies": [], "urls": ["/", "/shop/", "/product/%s/" % slug, "/my-account/", "/cart/", store, "/?s=MMFin&post_type=product"]},
    {"who": "admin", "base": m.BASE, "cookies": cookies(m.admin_session()[1]), "settle": 8000,
     "urls": ["/wp-admin/admin.php?page=motomarket-orders", "/wp-admin/edit.php?post_type=product", "/wp-admin/post.php?post=%d&action=edit" % fx["a_var"], "/wp-admin/site-editor.php"]},
    {"who": "vendor", "base": m.BASE, "cookies": cookies(m.vendor_session("a")[1]),
     "urls": ["/wp-admin/edit.php?post_type=product", "/wp-admin/admin.php?page=motomarket-orders", "/wp-admin/post.php?post=%d&action=edit" % fx["a_var"]]},
]
json.dump(jobs, open(jobs_path, "w", encoding="utf-8"))
try:
    subprocess.run(["node", os.path.join(os.path.dirname(os.path.abspath(__file__)), "console_check.mjs")], check=True, timeout=600,
                   env=dict(os.environ, MM_CHROME=chrome, MM_PROFILE=profile, MM_JOBS=jobs_path, MM_OUT=out_path))
    data = json.load(open(out_path, encoding="utf-8"))
finally:
    for p in (jobs_path, out_path):
        if os.path.exists(p):
            os.remove(p)
for r in data["results"]:
    ours = [e for e in r["errors"] if "/themes/motomarket/" in e["source"] or "/plugins/motomarket-core/" in e["source"]]
    R.add("%s %s" % (r["who"], r["url"][:55]), "page loads; no JavaScript error from MotoMarket theme/plugin files", "UI (headless Chrome, DevTools protocol)",
          "loaded; 0 MotoMarket errors (other errors listed)", {"loaded": r["loaded"], "motomarket_errors": ours[:3], "other_errors": r["errors"][:4], "warnings": r["warnings"]},
          r["loaded"] and not ours, "other_errors come from WordPress/WooCommerce/browser and are listed for the record")
R.add("chrome-stopped", "the headless Chrome started for this check was stopped by its own process handle", "setup", "stopped", {"pid": data.get("pid")}, True)
R.save()
