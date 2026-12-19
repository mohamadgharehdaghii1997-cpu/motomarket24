"""LOCAL-ONLY HTTP smoke test of the main pages (guest, admin, vendor).
Checks the status code, PHP error text in the HTML and referenced theme/plugin
assets. No browser: JavaScript console errors are NOT covered by this script.
Usage: python -I smoke.py <label>"""
import os, re, sys
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import mmlib as m
from mmlib import fx, fetch

R = m.Results("smoke", sys.argv[1])
BAD = re.compile(r"(Fatal error|Parse error|Warning</b>|Notice</b>|Deprecated</b>|Uncaught |There has been a critical error)")
log = os.path.join(m.WPROOT, "wp-content", "debug.log")
log_size = os.path.getsize(log) if os.path.exists(log) else 0
slug = m.setup_eval("echo get_post_field('post_name', %d);" % fx["a_var"]).strip().splitlines()[-1]
store = m.setup_eval("echo get_permalink(%d);" % fx["store_a"]).strip().splitlines()[-1]


def check(op, who, path, want=(200,)):
    st, body, h = fetch(op, path)
    bad = BAD.findall(body)
    assets = sorted(set(re.findall(r"""(/wp-content/(?:themes/motomarket|plugins/motomarket-core)/[^"'?\s]+\.(?:css|js))""", body)))
    broken = [a for a in assets if fetch(m.opener()[0], a)[0] != 200]
    R.add("%s %s" % (who, path[:60]), "page loads without PHP errors; own assets load", "HTTP", "%s, no PHP error text" % (want,),
          {"http": st, "php_errors": bad[:3], "assets": len(assets), "broken_assets": broken}, st in want and not bad and not broken)


g = m.opener()[0]
for p in ["/", "/shop/", "/product/%s/" % slug, "/my-account/", "/cart/", store.replace(m.BASE, ""), "/?s=MMFin&post_type=product"]:
    check(g, "guest", p)
check(g, "guest", "/checkout/", (200, 302))  # empty cart: WooCommerce redirects to the cart
adm = m.admin_session()[0]
for p in ["/wp-admin/", "/wp-admin/admin.php?page=motomarket-orders", "/wp-admin/edit.php?post_type=product", "/wp-admin/admin.php?page=wc-orders",
          "/wp-admin/site-editor.php", "/wp-admin/post.php?post=%d&action=edit" % fx["a_var"]]:
    check(adm, "admin", p)
ven = m.vendor_session("a")[0]
for p in ["/wp-admin/edit.php?post_type=product", "/wp-admin/admin.php?page=motomarket-orders", "/wp-admin/post.php?post=%d&action=edit" % fx["a_var"],
          "/wp-admin/post-new.php?post_type=product"]:
    check(ven, "vendor", p)
new_log = ""
if os.path.exists(log) and os.path.getsize(log) > log_size:
    with open(log, encoding="utf-8", errors="replace") as fh:
        fh.seek(log_size)
        new_log = "".join(l for l in fh if "wp_version_check" not in l and "wp_update_" not in l)
R.add("debug.log", "no new PHP warnings/notices while loading these pages", "HTTP+log", "empty", new_log[:300], not new_log.strip())
R.save()
