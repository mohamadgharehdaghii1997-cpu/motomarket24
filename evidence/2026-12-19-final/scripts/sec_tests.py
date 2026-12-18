"""
LOCAL-ONLY HTTP checks of the findings of the 2026-12-19 read-only security review
(Abilities API, variation re-parenting, publish checks outside the WooCommerce
save, global term creation, featured flag, attachment rename, term ordering).
Usage: python -I sec_tests.py <label>
"""
import json, os, re, sys
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import mmlib as m
from mmlib import fx, probe, fetch, rest, text, setup_eval

R = m.Results("sec", sys.argv[1])
vop, vjar = m.vendor_session("a")
VA = fx["vendor_a"]

# Setup: one image attachment owned by the administrator (test data).
att = setup_eval(
    "$u = wp_upload_dir(); $f = $u['path'] . '/mmfin-admin-image.png';"
    " file_put_contents($f, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII='));"
    " $id = wp_insert_attachment(array('post_title'=>'MMFin Admin Image','post_mime_type'=>'image/png','post_status'=>'inherit','post_author'=>1), $f);"
    " require_once ABSPATH . 'wp-admin/includes/image.php'; wp_update_attachment_metadata($id, wp_generate_attachment_metadata($id, $f)); echo 'ID=' . $id;").split("ID=")[-1]
att = int(att)
R.add("SEC-0", "Setup: administrator-owned image attachment", "setup", "-", {"attachment": att}, True)

# 1) Abilities API read of all products.
st, j, b = rest("a", "GET", "/wp-abilities/v1/abilities/woocommerce/products-query/run?input%5Bper_page%5D=100")
names = sorted(set(re.findall(r"MMFin B [A-Za-z ]+", b)))
R.add("SEC-1", "Vendor A runs the products-query ability (WP Abilities REST)", "HTTP", "403, no store-B product", {"http": st, "store_b_products_seen": names[:5]},
      st in (401, 403) and not names)
st, j, b = rest("a", "DELETE", "/wp-abilities/v1/abilities/woocommerce/product-delete/run?input%5Bid%5D=" + str(fx["a_simple_2"]) + "&input%5Bforce%5D=true")
p = probe(["post", fx["a_simple_2"]])["post:%d" % fx["a_simple_2"]]
R.add("SEC-2", "Vendor A runs product-delete (force) on own product through the ability", "HTTP+DB", "refused, product kept", {"http": st, "post": p}, p != "GONE")

# 2) Variation moved under another vendor's product (Quick Edit endpoint).
vid = fx["a_var_variations"][0]
nonce = m.server_nonce(vjar, VA, "inlineeditnonce")
st, b, h = fetch(vop, "/wp-admin/admin-ajax.php", {"action": "inline-save", "_inline_edit": nonce, "post_ID": vid, "post_type": "product",
                                                    "screen": "edit-product", "post_parent": fx["b_var"], "menu_order": "-1"})
parent = probe(["post", vid])["post:%d" % vid]["parent"]
R.add("SEC-3", "Vendor A re-parents own variation under B's product (inline-save)", "HTTP+DB", "parent unchanged",
      {"http": st, "parent_after": parent, "own_parent": fx["a_var"], "victim": fx["b_var"]}, int(parent) == fx["a_var"])
st, b, h = fetch(vop, "/wp-admin/admin-ajax.php", {"action": "inline-save", "_inline_edit": nonce, "post_ID": vid, "post_type": "product",
                                                    "screen": "edit-product", "menu_order": "3"})
R.add("SEC-3b", "Quick Edit of own variation without a parent change still works (positive)", "HTTP", "not a 4xx/5xx refusal", {"http": st}, st == 200)

# 3) Publishing with a forbidden category outside the WooCommerce save.
setup_eval("wp_update_post(array('ID'=>%d,'post_status'=>'draft')); echo 'ok';" % fx["a_simple"])
st, j, b = rest("a", "POST", "/wp/v2/product/%d" % fx["a_simple"], {"status": "publish", "product_cat": [15]})
p = probe(["post", fx["a_simple"]])["post:%d" % fx["a_simple"]]
R.add("SEC-4", "Vendor A publishes own product with a forbidden category via /wp/v2/product", "HTTP+DB", "back to draft",
      {"http": st, "status": p["status"]}, p["status"] == "draft")
st, j, b = rest("a", "POST", "/wp/v2/product/%d" % fx["a_simple"], {"status": "publish", "product_cat": [17]})
p = probe(["post", fx["a_simple"]])["post:%d" % fx["a_simple"]]
R.add("SEC-4b", "Same route with an allowed category stays published (positive)", "HTTP+DB", "publish", {"http": st, "status": p["status"]}, p["status"] == "publish")

# 4) Global terms created by a vendor.
st, j, b = rest("a", "POST", "/wp/v2/product_tag", {"name": "MMFin injected tag"})
R.add("SEC-5", "Vendor A creates a global product tag via REST", "HTTP", "403", {"http": st, "code": (j or {}).get("code") if isinstance(j, dict) else None}, st in (401, 403))
st, b, h = fetch(vop, "/wp-admin/admin-ajax.php", {"action": "inline-save", "_inline_edit": nonce, "post_ID": fx["a_simple_2"], "post_type": "product",
                                                    "screen": "edit-product", "tax_input[pa_mmfincolor]": "MMFinInjectedValue", "tax_input[product_tag]": "MMFinInjectedTag2"})
terms = setup_eval("echo wp_json_encode(array(term_exists('MMFinInjectedValue','pa_mmfincolor') ? 1 : 0, term_exists('MMFinInjectedTag2','product_tag') ? 1 : 0));")
R.add("SEC-6", "Vendor A creates an attribute value and a tag through Quick Edit tax_input", "HTTP+DB", "no new terms", {"http": st, "created [pa, tag]": terms},
      terms.strip().endswith("[0,0]"))

# 5) Featured flag of another vendor's product.
nonce_f = m.server_nonce(vjar, VA, "woocommerce-feature-product")
before = setup_eval("echo wc_get_product(%d)->get_featured() ? 'Y' : 'N';" % fx["b_simple"]).strip()[-1:]
st, b, h = fetch(vop, "/wp-admin/admin-ajax.php?action=woocommerce_feature_product&product_id=%d&_wpnonce=%s" % (fx["b_simple"], nonce_f))
after = setup_eval("echo wc_get_product(%d)->get_featured() ? 'Y' : 'N';" % fx["b_simple"]).strip()[-1:]
R.add("SEC-7", "Vendor A toggles 'featured' on B's product", "HTTP+DB", "unchanged", {"http": st, "before": before, "after": after}, before == after)

# 6) Rename/alt of someone else's attachment through product images[].
st, j, b = rest("a", "PUT", "/wc/v3/products/%d" % fx["a_simple"], {"images": [{"id": att, "alt": "pwned alt", "name": "pwned title"}]})
t = setup_eval("echo get_the_title(%d) . '|' . get_post_meta(%d, '_wp_attachment_image_alt', true);" % (att, att))
R.add("SEC-8", "Vendor A renames the administrator's image via images[] on own product", "HTTP+DB", "403, title unchanged", {"http": st, "title|alt": t[-40:]},
      "pwned" not in t)

own = int(setup_eval(
    "$u = wp_upload_dir(); $f = $u['path'] . '/mmfin-vendor-a-image.png'; copy($u['path'] . '/mmfin-admin-image.png', $f);"
    " $id = wp_insert_attachment(array('post_title'=>'MMFin Vendor A Image','post_mime_type'=>'image/png','post_status'=>'inherit','post_author'=>%d), $f);"
    " require_once ABSPATH . 'wp-admin/includes/image.php'; wp_update_attachment_metadata($id, wp_generate_attachment_metadata($id, $f)); echo 'ID=' . $id;" % VA).split("ID=")[-1])
st, j, b = rest("a", "PUT", "/wc/v3/products/%d" % fx["a_simple"], {"images": [{"id": own, "alt": "own alt", "name": "own title"}]})
t = setup_eval("echo get_the_title(%d) . '|' . get_post_meta(%d, '_wp_attachment_image_alt', true);" % (own, own))
R.add("SEC-8b", "Vendor A sets title/alt of its own image (positive)", "HTTP+DB", "200, updated", {"http": st, "title|alt": t[-30:]}, st == 200 and "own alt" in t)

# 7) Global term ordering.
nonce_t = m.server_nonce(vjar, VA, "term-ordering")
st, b, h = fetch(vop, "/wp-admin/admin-ajax.php", {"action": "woocommerce_term_ordering", "security": nonce_t, "id": 24, "nextid": 17, "thetaxonomy": "product_cat"})
order_meta = setup_eval("echo get_term_meta(24, 'order', true);").strip()
R.add("SEC-9", "Vendor A reorders global product categories", "HTTP+DB", "refused, no 'order' meta", {"http": st, "order_meta": order_meta}, order_meta == "")

# 8) wc/v4 is not registered in this WooCommerce version.
st, j, b = rest("a", "GET", "/wc/v4/products")
R.add("SEC-10", "Vendor A on /wc/v4/products (route not registered in WC 11.3.2)", "HTTP", "404 or 403", {"http": st}, st in (403, 404))
R.save()
