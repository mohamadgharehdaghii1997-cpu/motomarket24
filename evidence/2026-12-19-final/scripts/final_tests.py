"""
LOCAL-ONLY HTTP test suites for the 2026-12-19 final stage.
Usage: python -I final_tests.py <suite> <label>
Suites: h2 m1 l5 m4 d6 l3 l4 var del l2 m3
Every row is labelled with its evidence type:
  HTTP   real HTTP request to the local copy (cookie or Application Password auth)
  DB     database read through probe.php after the request
  direct direct PHP call of a function on LOCAL test data (never Action Scheduler)
  setup  preparation of LOCAL test data (not a test)
Requires: fixtures from setup_fixtures.php, the local guard mu-plugin (no queue
runner) and, for h2/m1/l4/var, the local BACS switch flag.
"""
import html, json, re, sys, time
import os, sys
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import mmlib as m
from mmlib import fx, probe, fetch, rest, text, setup_eval

suite, label = sys.argv[1], sys.argv[2]
R = m.Results(suite, label)


def forms(body):
    out = []
    for f in re.findall(r"<form\b[^>]*>(.*?)</form>", body, re.S):
        d = {}
        for tag in re.findall(r"<input\b[^>]*>", f):
            if not re.search(r"type=[\"']hidden[\"']", tag):
                continue
            n = re.search(r"name=[\"']([^\"']+)[\"']", tag)
            v = re.search(r"value=[\"']([^\"']*)[\"']", tag)
            if n:
                d[n.group(1)] = v.group(1) if v else ""
        if d:
            out.append(d)
    return out


def status_of(pid):
    p = probe(["post", pid])["post:%d" % pid]
    return p if p == "GONE" else p["status"]


def checkout(pid, qty=1, phone=None, email="buyer@example.invalid", method="bacs"):
    s = m.StoreApi()
    st, j = s.add(pid, qty)
    if st not in (200, 201):
        return None, st, j
    addr_phone = phone
    if phone:
        s_checkout = s.call("POST", "/checkout", {
            "billing_address": {"first_name": "Test", "last_name": "Buyer", "address_1": "Street 1", "city": "Tehran", "state": "THR",
                                "postcode": "1234567890", "country": "IR", "phone": phone, "email": email},
            "shipping_address": {"first_name": "Test", "last_name": "Buyer", "address_1": "Street 1", "city": "Tehran", "state": "THR",
                                 "postcode": "1234567890", "country": "IR", "phone": phone},
            "payment_method": method})
        st, j = s_checkout
    else:
        st, j = s.checkout(method=method, email=email)
    oid = j.get("order_id") if isinstance(j, dict) else None
    return oid, st, j


def stock(pid):
    return probe(["product", pid])["product:%d" % pid]["stock"]


def order(oid):
    return probe(["order", oid])["order:%d" % oid]


def mark_status(admin_op, oid, status):
    """The order list's own action button: admin-ajax woocommerce_mark_order_status (real HTTP)."""
    st, body, h = fetch(admin_op, "/wp-admin/admin.php?page=wc-orders&status=all")
    mm = re.search(r"woocommerce_mark_order_status&(?:amp;|#038;)?status=\w+&(?:amp;|#038;)?order_id=\d+&(?:amp;|#038;)?_wpnonce=([0-9a-f]+)", body)
    if not mm:
        return "no-nonce", ""
    st, b, h = fetch(admin_op, "/wp-admin/admin-ajax.php?action=woocommerce_mark_order_status&status=%s&order_id=%d&_wpnonce=%s" % (status, oid, mm.group(1)))
    return st, h.get("Location", "")


def mm_orders_page(op):
    st, body, h = fetch(op, "/wp-admin/admin.php?page=motomarket-orders")
    return st, body


def order_numbers(body):
    return sorted(int(x) for x in re.findall(r"<td>#(\d+)</td>", body))


def find_form(body, action, oid=None):
    for f in forms(body):
        if f.get("action") == action and (oid is None or f.get("order_id") == str(oid)):
            return f
    return None


def otp_reset_limits():
    setup_eval("global $wpdb; $wpdb->query(\"DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient%mm\\_otp\\_%' OR option_name LIKE '\\_transient%mm_otp_rl%'\"); echo 'ok';")


# --------------------------------------------------------------------------- H2
if suite == "h2":
    adm, ajar = m.admin_session()

    # H2-1 checkout leaves stock alone (reservation only).
    s0 = stock(fx["a_simple"])
    o1, st, j = checkout(fx["a_simple"], 2)
    d = order(o1)
    rs = probe(["reserved", o1])["reserved:%d" % o1]
    R.add("H2-1", "BACS checkout: on-hold, stock not reduced, 2 reserved", "HTTP+DB", "on-hold, stock same, reserved 2",
          {"order": o1, "status": d["status"], "stock_before": s0, "stock_after": stock(fx["a_simple"]), "reserved": rs},
          d["status"] == "on-hold" and stock(fx["a_simple"]) == s0 and rs and rs[0]["stock_quantity"] == "2")

    # H2-2 (D21) admin moves the order to processing with the list action button: NOT a payment confirmation.
    st, loc = mark_status(adm, o1, "processing")
    d = order(o1)
    R.add("H2-2", "D21: admin status change on-hold->processing (order list button) does not confirm the payment", "HTTP+DB",
          "processing; not confirmed; warning flag; stock unchanged; reservation kept",
          {"http": st, "status": d["status"], "stock": stock(fx["a_simple"]), "confirmed": d["meta"].get("_motomarket_payment_confirmed"),
           "flag": d["meta"].get("_motomarket_payment_unconfirmed_paid_status"), "reserved": len(probe(["reserved", o1])["reserved:%d" % o1])},
          d["status"] == "processing" and stock(fx["a_simple"]) == s0 and not d["meta"].get("_motomarket_payment_confirmed")
          and d["meta"].get("_motomarket_payment_unconfirmed_paid_status") == "yes")
    vop0, vjar0 = m.vendor_session("a")
    R.add("H2-2a", "...and vendor A does not see that order", "HTTP", "not listed", {"listed": o1 in order_numbers(mm_orders_page(vop0)[1])},
          o1 not in order_numbers(mm_orders_page(vop0)[1]))
    st, body = mm_orders_page(adm)
    f = find_form(body, "motomarket_confirm_bacs_payment", o1)
    if f:
        fetch(adm, "/wp-admin/admin-post.php", f)
    d = order(o1)
    R.add("H2-2b", "The dedicated 'confirm payment' action on that order: confirmed, stock -2 once, flag removed, reservation released, status kept",
          "HTTP+DB", "processing; confirmed; stock -2; no flag; no reservation",
          {"button": bool(f), "status": d["status"], "stock": stock(fx["a_simple"]), "confirmed": d["meta"].get("_motomarket_payment_confirmed"),
           "flag": d["meta"].get("_motomarket_payment_unconfirmed_paid_status"), "reserved": probe(["reserved", o1])["reserved:%d" % o1], "stock_reduced": d["stock_reduced"]},
          bool(f) and d["status"] == "processing" and stock(fx["a_simple"]) == s0 - 2 and d["meta"].get("_motomarket_payment_confirmed") == "yes"
          and not d["meta"].get("_motomarket_payment_unconfirmed_paid_status") and not probe(["reserved", o1])["reserved:%d" % o1])

    # H2-3 explicit confirm button on the MotoMarket orders page.
    s0 = stock(fx["a_simple_2"])
    o2, st, j = checkout(fx["a_simple_2"], 1)
    st, body = mm_orders_page(adm)
    f = find_form(body, "motomarket_confirm_bacs_payment", o2)
    if f:
        st, b, h = fetch(adm, "/wp-admin/admin-post.php", f)
    d = order(o2)
    R.add("H2-3", "Explicit admin 'confirm payment' button", "HTTP+DB", "button present; processing; stock -1 exactly once; date_paid set",
          {"button": bool(f), "status": d["status"], "stock": stock(fx["a_simple_2"]), "date_paid": bool(d["date_paid"]),
           "confirmed": d["meta"].get("_motomarket_payment_confirmed"), "by": d["meta"].get("_motomarket_payment_confirmed_by"),
           "reduced_item": d["items"][0]["reduced"]},
          bool(f) and d["status"] == "processing" and stock(fx["a_simple_2"]) == s0 - 1 and d["date_paid"] and d["items"][0]["reduced"] == "1")

    # H2-4 replay of the same confirmation.
    if f:
        st, b, h = fetch(adm, "/wp-admin/admin-post.php", f)
    else:
        st, b = "no-form", ""
    R.add("H2-4", "Replay of the same confirmation is refused, stock unchanged", "HTTP+DB", "refused (4xx), stock unchanged",
          {"http": st, "msg": text(b, 90), "stock": stock(fx["a_simple_2"])},
          f and st in (400, 403, 409) and stock(fx["a_simple_2"]) == s0 - 1)

    # H2-5 processing -> completed never reduces again.
    st, loc = mark_status(adm, o2, "completed")
    d = order(o2)
    R.add("H2-5", "processing -> completed does not reduce stock again", "HTTP+DB", "completed, stock unchanged",
          {"http": st, "status": d["status"], "stock": stock(fx["a_simple_2"])}, d["status"] == "completed" and stock(fx["a_simple_2"]) == s0 - 1)

    # H2-6 cancelled order cannot be confirmed.
    s0 = stock(fx["b_simple"])
    o3, st, j = checkout(fx["b_simple"], 1)
    st, loc = mark_status(adm, o3, "cancelled")
    form = {"action": "motomarket_confirm_bacs_payment", "order_id": str(o3),
            "_wpnonce": m.server_nonce(ajar, 1, "motomarket_confirm_bacs_payment_%d" % o3), "_wp_http_referer": "/wp-admin/admin.php?page=motomarket-orders"}
    st, b, h = fetch(adm, "/wp-admin/admin-post.php", form)
    d = order(o3)
    R.add("H2-6", "Cancelled order: confirmation refused, reservation released, stock unchanged", "HTTP+DB", "refused, cancelled, stock same",
          {"http": st, "msg": text(b, 90), "status": d["status"], "stock": stock(fx["b_simple"]), "reserved": probe(["reserved", o3])["reserved:%d" % o3]},
          st in (400, 403, 409) and d["status"] == "cancelled" and stock(fx["b_simple"]) == s0 and not probe(["reserved", o3])["reserved:%d" % o3])

    # H2-7 a vendor cannot confirm payments.
    o4, st, j = checkout(fx["a_simple"], 1)
    vop, vjar = m.vendor_session("a")
    form = {"action": "motomarket_confirm_bacs_payment", "order_id": str(o4),
            "_wpnonce": m.server_nonce(vjar, fx["vendor_a"], "motomarket_confirm_bacs_payment_%d" % o4)}
    st, b, h = fetch(vop, "/wp-admin/admin-post.php", form)
    d = order(o4)
    R.add("H2-7", "Vendor (valid nonce) cannot confirm a payment", "HTTP+DB", "refused, order still on-hold", {"http": st, "msg": text(b, 80), "status": d["status"]},
          st in (400, 403) and d["status"] == "on-hold")

    # H2-8 vendor status change through the WooCommerce AJAX action is refused by WooCommerce.
    st, b, h = fetch(vop, "/wp-admin/admin-ajax.php?action=woocommerce_mark_order_status&status=processing&order_id=%d&_wpnonce=%s"
                     % (o4, m.server_nonce(vjar, fx["vendor_a"], "woocommerce-mark-order-status")))
    d = order(o4)
    R.add("H2-8", "Vendor cannot change WooCommerce order status (mark_order_status)", "HTTP+DB", "refused, on-hold", {"http": st, "status": d["status"]},
          d["status"] == "on-hold")

    # H2-9 manual review pauses the expiry; confirmation still allowed after the original deadline.
    st, body = mm_orders_page(adm)
    f = find_form(body, "motomarket_toggle_bacs_manual_review", o4)
    if f:
        fetch(adm, "/wp-admin/admin-post.php", f)
    setup_eval("$o = wc_get_order(%d); $o->update_meta_data('_motomarket_checkout_expiry_timestamp', time() - 60); $o->save(); echo 'ok';" % o4)
    out = setup_eval("motomarket_expire_unpaid_checkout_order(%d); echo wc_get_order(%d)->get_status();" % (o4, o4))
    R.add("H2-9", "Review flag set over HTTP; expiry callback (direct call, after the deadline) does not cancel", "HTTP+direct",
          "on-hold", {"review_form": bool(f), "status_after_callback": out.strip()[-12:], "review": order(o4)["meta"].get("_motomarket_bacs_manual_review")},
          bool(f) and out.strip().endswith("on-hold"))
    s0 = stock(fx["a_simple"])
    st, body = mm_orders_page(adm)
    f = find_form(body, "motomarket_confirm_bacs_payment", o4)
    if f:
        fetch(adm, "/wp-admin/admin-post.php", f)
    d = order(o4)
    R.add("H2-10", "Order under review past its deadline can still be confirmed", "HTTP+DB", "processing, stock -1",
          {"button": bool(f), "status": d["status"], "stock_delta": stock(fx["a_simple"]) - s0}, d["status"] == "processing" and stock(fx["a_simple"]) == s0 - 1)

    # H2-11 review off: the clock resumes with the paused time added.
    o5, st, j = checkout(fx["c_simple"], 1)
    st, body = mm_orders_page(adm)
    f = find_form(body, "motomarket_toggle_bacs_manual_review", o5)
    if f:
        fetch(adm, "/wp-admin/admin-post.php", f)
    before = order(o5)["meta"]
    setup_eval("$o = wc_get_order(%d); if ($o->get_meta('_motomarket_manual_review_started')) { $o->update_meta_data('_motomarket_manual_review_started', time() - 600); $o->save(); } echo 'ok';" % o5)
    st, body = mm_orders_page(adm)
    f2 = find_form(body, "motomarket_toggle_bacs_manual_review", o5)
    if f2:
        fetch(adm, "/wp-admin/admin-post.php", f2)
    after = order(o5)["meta"]
    acts = probe(["actions", o5])["actions:%d" % o5]
    old_exp = int(before.get("_motomarket_checkout_expiry_timestamp", 0))
    new_exp = int(after.get("_motomarket_checkout_expiry_timestamp", 0))
    R.add("H2-11", "Review on then off (10 min of review): deadline moves by the paused time; a pending expiry action exists; nothing ran",
          "HTTP+DB", "new deadline = old + ~600 s; review meta cleared; actions only pending",
          {"old": old_exp, "new": new_exp, "delta": new_exp - old_exp, "review": after.get("_motomarket_bacs_manual_review"),
           "actions": [(a["status"], a["scheduled_date_gmt"]) for a in acts]},
          590 <= new_exp - old_exp <= 620 and not after.get("_motomarket_bacs_manual_review") and acts and all(a["status"] == "pending" for a in acts))

    # H2-15 the old action is still pending: a direct call before the moved deadline neither cancels nor duplicates.
    out = setup_eval("motomarket_expire_unpaid_checkout_order(%d); echo wc_get_order(%d)->get_status();" % (o5, o5))
    acts = probe(["actions", o5])["actions:%d" % o5]
    R.add("H2-15", "Callback before the moved deadline (direct call) while the old action is pending: no cancel, no duplicate action", "direct+DB",
          "on-hold; still exactly 1 pending action",
          {"status": out.strip()[-12:], "actions": [(a["status"], a["scheduled_date_gmt"]) for a in acts]},
          out.strip().endswith("on-hold") and len([a for a in acts if a["status"] == "pending"]) == 1)
    # H2-15b when no pending action is left (the real case: the firing action is in-progress), one follow-up is scheduled.
    out = setup_eval(
        "$o = wc_create_order(); $o->set_payment_method('bacs'); $o->set_status('on-hold'); $o->save();"
        " $o->update_meta_data('_motomarket_checkout_origin','yes'); $o->update_meta_data('_motomarket_checkout_expiry_timestamp', time() + 900); $o->save();"
        " $id = $o->get_id(); $n0 = count(as_get_scheduled_actions(array('hook'=>'motomarket_expire_unpaid_checkout_order','args'=>array('order_id'=>$id),'status'=>'pending'),'ids'));"
        " motomarket_expire_unpaid_checkout_order($id);"
        " $a = as_get_scheduled_actions(array('hook'=>'motomarket_expire_unpaid_checkout_order','args'=>array('order_id'=>$id),'status'=>'pending'),'ids');"
        " $t = $a ? ActionScheduler::store()->fetch_action(reset($a))->get_schedule()->get_date()->getTimestamp() : 0;"
        " echo 'R=' . wp_json_encode(array('order'=>$id,'pending_before'=>$n0,'pending_after'=>count($a),'at_deadline'=>abs($t - (int) $o->get_meta('_motomarket_checkout_expiry_timestamp')) <= 2,'status'=>wc_get_order($id)->get_status()));")
    got = json.loads(out.split("R=")[-1])
    R.add("H2-15b", "Test order (wc_create_order, no pending action, deadline in 15 min): callback (direct call) schedules exactly one action at the deadline, no cancel",
          "direct+DB", "0 -> 1 pending at the deadline; on-hold", got,
          got["pending_before"] == 0 and got["pending_after"] == 1 and got["at_deadline"] and got["status"] == "on-hold")

    # H2-16 not enough stock any more: confirmation refused, stock untouched.
    o8, st, j = checkout(fx["b_simple"], 2)
    setup_eval("$p = wc_get_product(%d); $p->set_stock_quantity(1); $p->save(); echo 'ok';" % fx["b_simple"])
    st, body = mm_orders_page(adm)
    f = find_form(body, "motomarket_confirm_bacs_payment", o8)
    form = f or {"action": "motomarket_confirm_bacs_payment", "order_id": str(o8), "_wpnonce": m.server_nonce(ajar, 1, "motomarket_confirm_bacs_payment_%d" % o8)}
    st, b, h = fetch(adm, "/wp-admin/admin-post.php", form)
    d = order(o8)
    R.add("H2-16", "Stock fell below the ordered quantity: confirmation refused, stock unchanged", "HTTP+DB", "409 stock message, on-hold, stock 1",
          {"button_shown": bool(f), "http": st, "msg": text(b, 90), "status": d["status"], "stock": stock(fx["b_simple"])},
          st == 409 and d["status"] == "on-hold" and stock(fx["b_simple"]) == 1)

    # H2-12 expired without review: callback cancels and releases the reservation.
    s0 = stock(fx["d_simple"])
    o6, st, j = checkout(fx["d_simple"], 1)
    setup_eval("$o = wc_get_order(%d); $o->update_meta_data('_motomarket_checkout_expiry_timestamp', time() - 60); $o->save(); echo 'ok';" % o6)
    out = setup_eval("motomarket_expire_unpaid_checkout_order(%d); echo wc_get_order(%d)->get_status();" % (o6, o6))
    R.add("H2-12", "Expired, no review: callback (direct call) cancels; reservation released; stock unchanged", "direct+DB", "cancelled",
          {"status": out.strip()[-12:], "stock": stock(fx["d_simple"]) - s0, "reserved": probe(["reserved", o6])["reserved:%d" % o6]},
          out.strip().endswith("cancelled") and stock(fx["d_simple"]) == s0 and not probe(["reserved", o6])["reserved:%d" % o6])

    # H2-13 an expired order without review cannot be confirmed with the button either.
    o7, st, j = checkout(fx["d_simple"], 1)
    setup_eval("$o = wc_get_order(%d); $o->update_meta_data('_motomarket_checkout_expiry_timestamp', time() - 60); $o->save(); echo 'ok';" % o7)
    form = {"action": "motomarket_confirm_bacs_payment", "order_id": str(o7), "_wpnonce": m.server_nonce(ajar, 1, "motomarket_confirm_bacs_payment_%d" % o7)}
    st, b, h = fetch(adm, "/wp-admin/admin-post.php", form)
    d = order(o7)
    R.add("H2-13", "Deadline passed, no review: confirmation refused", "HTTP+DB", "refused, on-hold", {"http": st, "msg": text(b, 90), "status": d["status"]},
          st in (400, 403, 409) and d["status"] == "on-hold")

    # H2-17 a BACS order confirmed by hand BEFORE this code (no MotoMarket marker) moves processing -> completed:
    # moving between paid statuses is not a payment event, so no "unconfirmed" flag and still visible to the vendor.
    o9, st, j = checkout(fx["a_simple_2"], 1, phone="09125550940")
    setup_eval("wp_set_current_user(1); $o = wc_get_order(%d); $o->update_status('processing'); $o = wc_get_order(%d);"
               " foreach (array('_motomarket_payment_confirmed','_motomarket_payment_confirmed_by','_motomarket_payment_confirmed_at',"
               "'_motomarket_payment_confirmed_via','_motomarket_payment_unconfirmed_paid_status') as $k) { $o->delete_meta_data($k); } $o->save(); echo 'ok';" % (o9, o9))
    before = order(o9)
    st, loc = mark_status(adm, o9, "completed")
    d = order(o9)
    vop2, vjar2 = m.vendor_session("a")
    st2, body2 = mm_orders_page(vop2)
    R.add("H2-17", "Order confirmed before this code (no marker) moved processing -> completed by the admin: no warning flag, still listed for vendor A",
          "HTTP+DB", "completed; no _motomarket_payment_unconfirmed_paid_status; listed",
          {"http": st, "status_before": before["status"], "status": d["status"], "flag": d["meta"].get("_motomarket_payment_unconfirmed_paid_status"),
           "listed_for_vendor": o9 in order_numbers(body2)},
          d["status"] == "completed" and not d["meta"].get("_motomarket_payment_unconfirmed_paid_status") and o9 in order_numbers(body2))

    # H2-19 (D21) a second way to "pay": the admin REST order update with set_paid=true (calls payment_complete()).
    s19 = stock(fx["zeta_visible"])
    o19, st, j = checkout(fx["zeta_visible"], 1)
    st, j, b = rest("admin", "PUT", "/wc/v3/orders/%d" % o19, {"set_paid": True})
    d = order(o19)
    R.add("H2-19", "D21: admin REST PUT /wc/v3/orders/<BACS on-hold> {set_paid:true} does not confirm the payment", "HTTP+DB",
          "not confirmed; on-hold; stock unchanged", {"http": st, "status": d["status"], "confirmed": d["meta"].get("_motomarket_payment_confirmed"),
          "stock_delta": stock(fx["zeta_visible"]) - s19, "date_paid": bool(d["date_paid"])},
          not d["meta"].get("_motomarket_payment_confirmed") and d["status"] == "on-hold" and stock(fx["zeta_visible"]) == s19)

    # H2-19b the same on a PENDING BACS order (WooCommerce calls payment_complete() when the order needs payment).
    s19b = stock(fx["zeta_hidden"])
    o19b, st, j = checkout(fx["zeta_hidden"], 1)
    setup_eval("wp_set_current_user(1); wc_get_order(%d)->update_status('pending'); echo 'ok';" % o19b)
    st, j, b = rest("admin", "PUT", "/wc/v3/orders/%d" % o19b, {"set_paid": True})
    d = order(o19b)
    R.add("H2-19b", "D21: admin REST {set_paid:true} on a PENDING BACS order does not confirm the payment either", "HTTP+DB",
          "not confirmed; not paid; stock unchanged", {"http": st, "status": d["status"], "confirmed": d["meta"].get("_motomarket_payment_confirmed"),
          "stock_delta": stock(fx["zeta_hidden"]) - s19b, "date_paid": bool(d["date_paid"])},
          not d["meta"].get("_motomarket_payment_confirmed") and d["status"] == "pending" and stock(fx["zeta_hidden"]) == s19b)

    # H2-14 COD stays off.
    s = m.StoreApi()
    s.add(fx["a_simple_2"], 1)
    st, j = s.checkout(method="cod")
    R.add("H2-14", "COD is not available at checkout", "HTTP", "error", {"http": st, "code": j.get("code") if isinstance(j, dict) else str(j)[:60]}, st >= 400)
    R.save()

# --------------------------------------------------------------------------- M1 + L5
elif suite == "m1":
    adm, ajar = m.admin_session()
    statuses = ["pending", "on-hold", "processing", "completed", "cancelled", "failed", "refunded"]
    oids = {}
    for i, sname in enumerate(statuses):
        oid, st, j = checkout(fx["a_simple_2"], 1, phone="0912555%04d" % (910 + i))
        oids[sname] = oid
        if sname in ("processing", "completed"):
            # Paid orders: confirmed through the dedicated action (D21), then completed if needed.
            setup_eval("wp_set_current_user(1); $r = motomarket_confirm_bacs_payment_for_order(%d, 'test setup');"
                       " if ('completed' === '%s') { wc_get_order(%d)->update_status('completed'); } echo is_wp_error($r) ? 'ERR' : 'ok';" % (oid, sname, oid))
        elif sname != "on-hold":
            setup_eval("wp_set_current_user(1); $o = wc_get_order(%d); $o->update_status('%s'); echo 'ok';" % (oid, sname))
    ob, st, j = checkout(fx["b_simple"], 1, phone="09125550930")
    setup_eval("wp_set_current_user(1); motomarket_confirm_bacs_payment_for_order(%d, 'test setup'); echo 'ok';" % ob)
    # An order moved to Processing without a manager (no user): payment stays unconfirmed (H2 flag).
    ou, st, j = checkout(fx["a_simple_2"], 1, phone="09125550931")
    setup_eval("wc_get_order(%d)->update_status('processing'); echo 'ok';" % ou)
    R.add("M1-0", "Setup: one A order per status + one B order (Store API checkouts, statuses set on test orders)", "setup", "-", {"a": oids, "b": ob, "a_unconfirmed_processing": ou}, True)

    vop, vjar = m.vendor_session("a")
    st, body = mm_orders_page(vop)
    seen = order_numbers(body)
    want = sorted([oids["processing"], oids["completed"]])
    R.add("M1-1", "Vendor A orders page lists only Processing/Completed orders of A", "HTTP", want, {"http": st, "seen": seen}, seen == want)
    leaked = [p for p in ("09125550910", "09125550911", "09125550914", "09125550915", "09125550916", "09125550930", "09125550931") if p in body]
    R.add("M1-2", "No customer phone of unpaid/cancelled/failed/refunded orders or of store B on vendor A's page", "HTTP", [], leaked, not leaked)

    form = {"action": "motomarket_update_store_order_status", "order_id": str(oids["on-hold"]), "store_id": str(fx["store_a"]), "target_status": "preparing",
            "_wpnonce": m.server_nonce(vjar, fx["vendor_a"], "motomarket_update_store_order_status_%d_%d" % (oids["on-hold"], fx["store_a"]))}
    st, b, h = fetch(vop, "/wp-admin/admin-post.php", form)
    meta = order(oids["on-hold"])["meta"].get("_motomarket_store_status_%d" % fx["store_a"])
    R.add("M1-3", "Vendor A store-status change on an unpaid (on-hold) order is refused", "HTTP+DB", "refused, status new", {"http": st, "msg": text(b, 80), "store_status": meta},
          st == 403 and meta == "new")

    f = find_form(body if False else mm_orders_page(vop)[1], "motomarket_update_store_order_status", oids["processing"])
    if f:
        st, b, h = fetch(vop, "/wp-admin/admin-post.php", f)
    meta = order(oids["processing"])["meta"].get("_motomarket_store_status_%d" % fx["store_a"])
    R.add("M1-4", "Vendor A moves own processing order one step (positive)", "HTTP+DB", "preparing", {"form": bool(f), "store_status": meta}, meta == "preparing")

    form = {"action": "motomarket_update_store_order_status", "order_id": str(ob), "store_id": str(fx["store_b"]), "target_status": "preparing",
            "_wpnonce": m.server_nonce(vjar, fx["vendor_a"], "motomarket_update_store_order_status_%d_%d" % (ob, fx["store_b"]))}
    st, b, h = fetch(vop, "/wp-admin/admin-post.php", form)
    meta = order(ob)["meta"].get("_motomarket_store_status_%d" % fx["store_b"])
    R.add("M1-5", "Vendor A cannot change store B's status on B's order", "HTTP+DB", "refused", {"http": st, "store_status": meta}, st in (403, 500) and meta == "new")
    form = {"action": "motomarket_update_store_order_status", "order_id": str(ou), "store_id": str(fx["store_a"]), "target_status": "preparing",
            "_wpnonce": m.server_nonce(vjar, fx["vendor_a"], "motomarket_update_store_order_status_%d_%d" % (ou, fx["store_a"]))}
    st, b, h = fetch(vop, "/wp-admin/admin-post.php", form)
    meta = order(ou)["meta"].get("_motomarket_store_status_%d" % fx["store_a"])
    R.add("M1-11", "Processing order without a confirmed payment: hidden from vendor A and not workable", "HTTP+DB", "not listed; 403",
          {"listed": ou in seen, "http": st, "store_status": meta, "flag": order(ou)["meta"].get("_motomarket_payment_unconfirmed_paid_status")},
          ou not in seen and st == 403 and meta == "new")

    st, b, h = fetch(vop, "/wp-admin/admin.php?page=wc-orders")
    R.add("M1-6", "Vendor A: WooCommerce orders screen (WooCommerce answers with an empty wp_die)", "HTTP", "refused (403/500), no order data",
          {"http": st, "order_data": "#%d" % ob in b}, st in (403, 500) and ("#%d" % ob) not in b and "MMFin" not in b)
    st, b, h = fetch(vop, "/wp-admin/admin.php?page=wc-orders&action=edit&id=%d" % ob)
    R.add("M1-7", "Vendor A: edit screen of B's order", "HTTP", "refused (403/500), no order data",
          {"http": st, "order_data": "09125550930" in b}, st in (403, 500) and "09125550930" not in b and "MMFin" not in b)
    st, j, b = rest("a", "GET", "/wc/v3/orders")
    R.add("M1-8", "Vendor A: GET /wc/v3/orders", "HTTP", "401/403", {"http": st, "code": (j or {}).get("code") if isinstance(j, dict) else None}, st in (401, 403))
    st, j, b = rest("a", "GET", "/wc/v3/orders/%d" % ob)
    R.add("M1-9", "Vendor A: GET /wc/v3/orders/<B order>", "HTTP", "401/403", {"http": st}, st in (401, 403))
    st, j, b = rest("a", "GET", "/wc/v3/customers")
    R.add("M1-10", "Vendor A: GET /wc/v3/customers", "HTTP", "401/403", {"http": st}, st in (401, 403))

    # L5: admin-created orders (REST, then the order screen's add-item AJAX).
    st, j, b = rest("admin", "POST", "/wc/v3/orders", {"status": "processing", "set_paid": False,
                                                        "line_items": [{"product_id": fx["a_simple"], "quantity": 1}, {"product_id": fx["b_simple"], "quantity": 1}]})
    oa = j.get("id") if isinstance(j, dict) else None
    d = order(oa) if oa else {}
    R.add("L5-1", "Admin creates an order over REST: items carry their store, order has both store indexes and 'new' statuses", "HTTP+DB",
          "store on both items; _motomarket_store_A/B=yes; statuses new",
          {"http": st, "order": oa, "items": d.get("items"), "meta": d.get("meta")},
          bool(d) and all(str(i["store"]) for i in d["items"]) and d["meta"].get("_motomarket_store_%d" % fx["store_a"]) == "yes"
          and d["meta"].get("_motomarket_store_%d" % fx["store_b"]) == "yes" and d["meta"].get("_motomarket_store_status_%d" % fx["store_a"]) == "new")
    st, body = mm_orders_page(vop)
    R.add("L5-2", "Vendor A sees the admin-created processing order", "HTTP", "listed", {"listed": oa in order_numbers(body)}, oa in order_numbers(body))
    st, body, h = fetch(adm, "/wp-admin/admin.php?page=wc-orders&action=edit&id=%d" % oa)
    nonce = re.search(r'"order_item_nonce":"([0-9a-f]+)"', body)
    if nonce:
        st, b, h = fetch(adm, "/wp-admin/admin-ajax.php", {"action": "woocommerce_add_order_item", "order_id": oa, "security": nonce.group(1),
                                                            "data[0][id]": fx["d_simple"], "data[0][qty]": 1})
    d = order(oa)
    new_item = [i for i in d["items"] if i["product"] == fx["d_simple"]]
    R.add("L5-3", "Admin adds an item on the order screen (AJAX): the new item gets its store and the order gets store D's index", "HTTP+DB",
          "store D on item; index yes", {"nonce": bool(nonce), "item": new_item, "index": d["meta"].get("_motomarket_store_%d" % fx["store_d1"])},
          new_item and str(new_item[0]["store"]) == str(fx["store_d1"]) and d["meta"].get("_motomarket_store_%d" % fx["store_d1"]) == "yes")
    R.save()

# --------------------------------------------------------------------------- M4 (+ M3 existing account)
elif suite == "m4":
    import otp
    cases = [
        ("M4-1", "Legacy account with unique billing phone '0912 555 0701' is linked, no new account", "09125550701", "legacy_unique", "link"),
        ("M4-2", "Legacy account '+98 912 555 0702' (format variant) is linked", "09125550702", "legacy_plus98", "link"),
        ("M4-3", "Legacy account with Persian digits is linked", "09125550703", "legacy_fa", "link"),
        ("M4-4", "Two accounts share the number: refused, nothing linked, no new account", "09125550704", None, "refuse"),
        ("M4-5", "Number belongs to a staff account: refused, no new account", "09125550705", None, "refuse"),
        ("M4-6", "Billing number of an account that already has another verified mobile: refused, no new account", "09125550706", None, "refuse"),
        ("M4-7", "Unknown number: a new customer account is created (positive control)", "09125550709", None, "create"),
    ]
    # Unverified: wrong code only -> nothing linked.
    otp_reset_limits()
    before = probe(["user", fx["legacy_plus98"]], ["user_count", 0])
    res = otp.flow("09125550702", right=False)
    after = probe(["user", fx["legacy_plus98"]], ["user_count", 0])
    R.add("M4-0", "Wrong code only: number not linked, no account created", "HTTP+DB", "no change",
          {"login": res, "mobile_meta": after["user:%d" % fx["legacy_plus98"]]["mobile_meta"], "users": [before["user_count:0"], after["user_count:0"]]},
          not after["user:%d" % fx["legacy_plus98"]]["mobile_meta"] and before["user_count:0"] == after["user_count:0"])
    for tid, title, num, key, expect in cases:
        otp_reset_limits()
        q = [["user_count", 0], ["users_by_mobile", num]] + ([["user", fx[key]]] if key else [])
        before = probe(*q)
        res = otp.flow(num, right=True)
        after = probe(*q)
        got = {"login": res, "users": [before["user_count:0"], after["user_count:0"]], "holders": after["users_by_mobile:" + num]}
        if key:
            b, a = before["user:%d" % fx[key]], after["user:%d" % fx[key]]
            got.update({"linked": a["mobile_meta"], "pass_unchanged": a["pass_hash_fp"] == b["pass_hash_fp"],
                        "display_unchanged": a["display_name"] == b["display_name"], "email_kept": a["email_set"]})
        if expect == "link":
            ok = (res["signed_in"] and after["user_count:0"] == before["user_count:0"] and after["users_by_mobile:" + num] == [fx[key]]
                  and got["pass_unchanged"] and got["display_unchanged"] and got["email_kept"])
        elif expect == "refuse":
            ok = (not res["signed_in"]) and after["user_count:0"] == before["user_count:0"] and after["users_by_mobile:" + num] == []
        else:
            ok = res["signed_in"] and after["user_count:0"] == before["user_count:0"] + 1
        R.add(tid, title, "HTTP+DB", expect, got, ok)
    # ---- D20: manual linking by the administrator after an identity check.
    def full_form(body, form_id):
        mm = re.search(r'<form[^>]*id="%s"[^>]*>(.*?)</form>' % form_id, body, re.S)
        f, data = (mm.group(1) if mm else ""), {}
        def attr(tag, a):
            mm2 = re.search(r"""\b%s=(["'])(.*?)\1""" % a, tag, re.S)
            return mm2.group(2) if mm2 else None
        for tag in re.findall(r"<input\b[^>]*>", f):
            n, t, v = attr(tag, "name"), attr(tag, "type"), attr(tag, "value")
            typ = t or "text"
            if not n or typ in ("submit", "button", "password", "file"):
                continue
            if typ in ("checkbox", "radio") and not re.search(r"\bchecked\b", tag):
                continue
            data[n] = html.unescape(v) if v is not None else ""
        for sel_tag, inner in re.findall(r"(<select\b[^>]*>)(.*?)</select>", f, re.S):
            name = attr(sel_tag, "name")
            opts = re.findall(r"<option\b[^>]*>", inner)
            chosen = [o for o in opts if re.search(r"\bselected\b", o)] or opts[:1]
            if name and chosen and attr(chosen[0], "value") is not None:
                data[name] = html.unescape(attr(chosen[0], "value"))
        for name, inner in re.findall(r'<textarea[^>]*name="([^"]+)"[^>]*>(.*?)</textarea>', f, re.S):
            data[name] = html.unescape(inner)
        return data

    adm, ajar = m.admin_session()

    def admin_link(uid, number, confirm):
        st, body, h = fetch(adm, "/wp-admin/user-edit.php?user_id=%d" % uid)
        data = full_form(body, "your-profile")
        data["mm_manual_mobile"] = number
        if confirm:
            data["mm_manual_mobile_confirm"] = "1"
        st, body, h = fetch(adm, "/wp-admin/user-edit.php", data)
        err = re.findall(r'<div[^>]*class="[^"]*error[^"]*"[^>]*>(.*?)</div>', body, re.S)
        return st, html.unescape(re.sub(r"<[^>]+>|\s+", " ", " ".join(err))).strip()[:120], "mm_manual_mobile" in data

    st, err, field = admin_link(fx["legacy_dup1"], "09125550704", False)
    meta = probe(["user", fx["legacy_dup1"]])["user:%d" % fx["legacy_dup1"]]["mobile_meta"]
    R.add("D20-1", "Admin links 0704 to one of two accounts WITHOUT ticking the identity check", "HTTP+DB", "error, not linked",
          {"field_shown": field, "http": st, "error": err, "mobile_meta": meta}, field and not meta and bool(err))
    st, err, field = admin_link(fx["legacy_dup1"], "0912 555 0704", True)
    u = probe(["user", fx["legacy_dup1"]])["user:%d" % fx["legacy_dup1"]]
    R.add("D20-2", "Admin links it with the identity check ticked", "HTTP+DB", "linked (normalized), method manual",
          {"http": st, "error": err, "mobile_meta": u["mobile_meta"]}, u["mobile_meta"] == "09125550704")
    st, err, field = admin_link(fx["legacy_dup2"], "09125550704", True)
    meta = probe(["user", fx["legacy_dup2"]])["user:%d" % fx["legacy_dup2"]]["mobile_meta"]
    R.add("D20-3", "The same number on the second account is refused (no merge)", "HTTP+DB", "error, not linked", {"http": st, "error": err, "mobile_meta": meta},
          not meta and bool(err))
    vop, vjar = m.vendor_session("a")
    st, body, h = fetch(vop, "/wp-admin/user-edit.php?user_id=%d" % fx["legacy_dup1"])
    R.add("D20-4", "A vendor cannot open a customer's profile (WordPress answers with wp_die)", "HTTP", "refused (403/500), no profile form",
          {"http": st, "form": "your-profile" in body}, st in (403, 500) and "your-profile" not in body)
    role = probe(["user", fx["legacy_dup1"]])["user:%d" % fx["legacy_dup1"]]["roles"]
    R.add("D20-2b", "Saving the profile kept the customer's role", "DB", ["customer"], role, role == ["customer"])
    otp_reset_limits()
    before = probe(["user_count", 0])["user_count:0"]
    res = otp.flow("09125550704", right=True)
    after = probe(["user_count", 0], ["users_by_mobile", "09125550704"])
    R.add("D20-5", "After the manual link, signing in with 0704 opens that account (no new account)", "HTTP+DB", "signed in; holder = legacy_dup1",
          {"login": res, "users": [before, after["user_count:0"]], "holders": after["users_by_mobile:09125550704"]},
          res["signed_in"] and before == after["user_count:0"] and after["users_by_mobile:09125550704"] == [fx["legacy_dup1"]])

    # ---- M3: the number never shows up with a review.
    otp_reset_limits()
    res, cop = otp.flow("09125550791", right=True, return_op=True)
    pid = fx["zeta_visible"]
    slug = setup_eval("echo get_post_field('post_name', %d);" % pid).strip().splitlines()[-1]
    # Reviews need a verified owner on this site: buy the product (Store API as the
    # signed-in customer), the admin confirms the payment (setup), then review.
    shop = m.StoreApi(cop, None)
    shop.add(pid, 1)
    stc, jc = shop.checkout()
    bought = jc.get("order_id") if isinstance(jc, dict) else None
    setup_eval("wp_set_current_user(1); motomarket_confirm_bacs_payment_for_order(%d, 'test setup'); echo 'ok';" % (bought or 0))
    st, body, h = fetch(cop, "/product/%s/" % slug)
    time.sleep(16)  # WordPress comment-flood window (order notes from the same IP are comments too)
    st, body, h = fetch(cop, "/wp-comments-post.php", {"comment_post_ID": pid, "comment": "MMFin review text", "rating": "5", "submit": "Submit", "comment_parent": "0"})
    setup_eval("$c = get_comments(array('post_id'=>%d,'number'=>1,'orderby'=>'comment_ID','order'=>'DESC')); if ($c) { wp_set_comment_status($c[0]->comment_ID, 'approve'); } echo 'ok';" % pid)
    stored = setup_eval("$c = get_comments(array('post_id'=>%d,'number'=>1,'orderby'=>'comment_ID','order'=>'DESC')); echo $c ? $c[0]->comment_author : 'NONE';" % pid).strip().splitlines()[-1]
    g = m.opener()[0]
    st, page, h = fetch(g, "/product/%s/" % slug)
    st2, cj, cb = rest("guest", "GET", "/wp/v2/comments?post=%d" % pid)
    st3, uj, ub = rest("guest", "GET", "/wp/v2/users?per_page=100")
    R.add("M3-2", "A mobile customer's review: author shown as 'مشتری موتومارکت'; the number is in no public page or REST output",
          "HTTP+DB", "author = مشتری موتومارکت; number absent", {"signed_in": res["signed_in"], "order": bought, "stored_author": stored, "on_product_page": "مشتری موتومارکت" in page,
          "number_on_page": "09125550791" in page, "number_in_rest_comments": "09125550791" in cb, "number_in_rest_users": "09125550791" in ub},
          res["signed_in"] and stored == "مشتری موتومارکت" and "09125550791" not in page and "09125550791" not in cb and "09125550791" not in ub)

    # ---- Account recovery and registration.
    op2, jar2 = m.opener()
    fetch(op2, "/wp-login.php?action=lostpassword")
    st, body, h = fetch(op2, "/wp-login.php?action=lostpassword", {"user_login": "09125550791", "redirect_to": "", "wp-submit": "Get New Password"})
    R.add("ACC-1", "Password reset for a mobile-only customer at wp-login.php is refused", "HTTP", "no 'check your email' redirect",
          {"http": st, "location": h.get("Location", "")[:60], "msg": text(body, 400)[-140:]}, "checkemail" not in h.get("Location", ""))
    st, body, h = fetch(op2, "/my-account/lost-password/")
    n = re.search(r'name="woocommerce-lost-password-nonce" value="([0-9a-f]+)"', body)
    st, body, h = fetch(op2, "/my-account/lost-password/", {"user_login": "mmfin_legacy_unique@example.invalid", "wc_reset_password": "true",
                                                           "woocommerce-lost-password-nonce": n.group(1) if n else "", "_wp_http_referer": "/my-account/lost-password/"})
    R.add("ACC-2", "Password reset for a linked legacy customer (by e-mail) in My Account is refused", "HTTP", "no 'reset link sent'",
          {"http": st, "location": h.get("Location", "")[:70]}, "reset-link-sent" not in h.get("Location", ""))
    reg = setup_eval("echo (int) get_option('users_can_register');").strip()[-1:]
    st, body, h = fetch(m.opener()[0], "/wp-login.php?action=register")
    R.add("ACC-3", "WordPress registration (wp-login.php?action=register)", "HTTP", "disabled", {"users_can_register": reg, "http": st, "location": h.get("Location", "")[:70]},
          reg == "0" and "registration=disabled" in h.get("Location", ""))
    st, body, h = fetch(m.opener()[0], "/my-account/")
    R.add("ACC-4", "My Account shows no e-mail registration form", "HTTP", "no register form", {"http": st, "register_form": "woocommerce-form-register" in body},
          "woocommerce-form-register" not in body)

    # M3: an account created before M3 keeps its fields.
    otp_reset_limits()
    b = probe(["user", fx["old_mobile_customer"]])["user:%d" % fx["old_mobile_customer"]]
    res = otp.flow("09125550708", right=True)
    a = probe(["user", fx["old_mobile_customer"]])["user:%d" % fx["old_mobile_customer"]]
    R.add("M3-1", "Account created before M3 signs in; its display name / nicename are left as they were", "HTTP+DB", "unchanged",
          {"login": res, "before": [b["display_name"], b["nicename"]], "after": [a["display_name"], a["nicename"]]},
          res["signed_in"] and a["display_name"] == b["display_name"] and a["nicename"] == b["nicename"])
    # Password sign-in of a legacy customer stays refused.
    op, jar = m.opener()
    fetch(op, "/wp-login.php")
    st, body, h = fetch(op, "/wp-login.php", {"log": m.creds["mmfin_legacy_unique"]["login"], "pwd": m.creds["mmfin_legacy_unique"]["password"],
                                              "wp-submit": "Log In", "testcookie": "1"})
    signed = any(c.name.startswith("wordpress_logged_in_") for c in jar)
    R.add("M4-8", "Legacy customer password sign-in at wp-login.php is refused", "HTTP", "no auth cookie", {"http": st, "signed_in": signed}, not signed)
    R.save()

# --------------------------------------------------------------------------- D6 + L3 + L4 + variations + delete
elif suite == "d6":
    st, j, b = rest("d", "PUT", "/wc/v3/products/%d" % fx["d_simple"], {"name": "MMFin D Simple edited"})
    R.add("D6-1", "Vendor D (1 published + 1 draft store) edits own product over REST", "HTTP", "200", {"http": st, "code": (j or {}).get("code") if isinstance(j, dict) else None}, st == 200)
    st, j, b = rest("d", "POST", "/wc/v3/products", {"name": "MMFin D created", "regular_price": "100", "categories": [{"id": fx["cat"]}]})
    pid = j.get("id") if isinstance(j, dict) else None
    store = m.probe(["post", pid])["post:%d" % pid] if pid else None
    R.add("D6-2", "Vendor D creates a product over REST (assigned to the published store)", "HTTP+DB", "201", {"http": st, "id": pid}, st == 201)
    vop, vjar = m.vendor_session("d")
    st, body, h = fetch(vop, "/wp-admin/post.php?post=%d&action=edit" % fx["d_simple"])
    R.add("D6-3", "Vendor D opens own product in wp-admin", "HTTP", "200 editor", {"http": st, "editor": 'id="post"' in body}, st == 200 and 'id="post"' in body)
    st, j, b = rest("c", "PUT", "/wc/v3/products/%d" % fx["c_simple"], {"name": "x"})
    R.add("D6-4", "Vendor C (two published stores) cannot edit over REST", "HTTP", "403", {"http": st}, st == 403)
    st, j, b = rest("e", "POST", "/wc/v3/products", {"name": "MMFin E created", "regular_price": "100", "categories": [{"id": fx["cat"]}]})
    R.add("D6-5", "Vendor E (only a draft store) cannot create", "HTTP", "403", {"http": st}, st == 403)
    st, j, b = rest("e", "PUT", "/wc/v3/products/%d" % fx["e_simple"], {"name": "x"})
    R.add("D6-6", "Vendor E cannot edit the product of its draft store", "HTTP", "403", {"http": st}, st == 403)
    eop, ejar = m.vendor_session("e")
    st, body, h = fetch(eop, "/wp-admin/post.php?post=%d&action=edit" % fx["e_simple"])
    R.add("D6-7", "Vendor E cannot open that product in wp-admin", "HTTP", "403", {"http": st}, st == 403)
    # L3: one ownership answer for wp-admin and REST.
    aop, ajar = m.vendor_session("a")
    st1, body, h = fetch(aop, "/wp-admin/post.php?post=%d&action=edit" % fx["a_admin_authored"])
    st2, j, b = rest("a", "PUT", "/wc/v3/products/%d" % fx["a_admin_authored"], {"name": "MMFin A Admin Authored (edited by A)"})
    R.add("L3-1", "Product in store A authored by the admin: wp-admin and REST give the same answer to vendor A", "HTTP", "same answer (both allowed)",
          {"wp_admin": st1, "rest": st2}, (st1 == 200) == (st2 == 200) and st2 == 200)
    st1, body, h = fetch(aop, "/wp-admin/post.php?post=%d&action=edit" % fx["b_simple"])
    st2, j, b = rest("a", "PUT", "/wc/v3/products/%d" % fx["b_simple"], {"name": "x"})
    R.add("L3-2", "Vendor A on B's product: denied in both", "HTTP", "403 / 403", {"wp_admin": st1, "rest": st2}, st1 == 403 and st2 == 403)
    st1, body, h = fetch(aop, "/wp-admin/post.php?post=%d&action=edit" % fx["a_var_variations"][0])
    st2, j, b = rest("a", "PUT", "/wc/v3/products/%d/variations/%d" % (fx["a_var"], fx["a_var_variations"][0]), {"regular_price": "550"})
    R.add("L3-3", "Vendor A on own variation over REST (positive)", "HTTP", "200", {"rest": st2}, st2 == 200)
    st2, j, b = rest("a", "PUT", "/wc/v3/products/%d/variations/%d" % (fx["b_var"], fx["b_var_variations"][0]), {"regular_price": "1"})
    R.add("L3-4", "Vendor A on B's variation over REST", "HTTP", "403", {"rest": st2}, st2 == 403)
    R.save()

elif suite == "l4":
    s = m.StoreApi()
    st, j = s.add(fx["e_simple"], 1)
    st2, j2 = s.checkout()
    oid = j2.get("order_id") if isinstance(j2, dict) else None
    R.add("L4-1", "Guest buys a product whose store is a draft: checkout refused", "HTTP", "checkout error, no order",
          {"add": st, "checkout": st2, "order": oid, "msg": ((j2.get("message") if isinstance(j2, dict) else "") or "")[:90]}, st2 >= 400 and not oid)
    s = m.StoreApi()
    s.add(fx["a_simple_2"], 1)
    st2, j2 = s.checkout()
    R.add("L4-2", "Guest buys a product of a published store (positive)", "HTTP", "order created", {"checkout": st2, "status": (j2 or {}).get("status") if isinstance(j2, dict) else None},
          st2 == 200)
    R.save()

elif suite == "var":
    vid = fx["a_draft_var_variations"][0]
    st, j = m.StoreApi().call("GET", "/products/%d" % vid)
    R.add("V-1", "Guest reads a variation whose parent is a draft (Store API)", "HTTP", "404", {"http": st}, st == 404)
    s = m.StoreApi()
    st, j = s.add(vid, 1)
    R.add("V-2", "Guest adds that variation to the cart (Store API)", "HTTP", "refused", {"http": st, "code": (j or {}).get("code") if isinstance(j, dict) else None}, st >= 400)
    st2, j2 = s.checkout()
    oid = j2.get("order_id") if isinstance(j2, dict) else None
    R.add("V-3", "...and cannot check it out", "HTTP", "no order", {"http": st2, "order": oid}, not oid or st2 >= 400)
    st, j, b = rest("guest", "GET", "/wc/v3/products/%d/variations/%d" % (fx["a_draft_var"], vid))
    R.add("V-4", "Guest reads it over /wc/v3", "HTTP", "401", {"http": st}, st in (401, 403, 404))
    op, jar = m.opener()
    st, body, h = fetch(op, "/?p=%d" % vid)
    R.add("V-5", "Guest opens /?p=<variation>", "HTTP", "not shown", {"http": st, "title_shown": "MMFin A Draft Variable" in body}, "MMFin A Draft Variable" not in body)
    R.save()

elif suite == "del":
    p1, p2, p3 = fx["a_simple"], fx["a_simple_2"], fx["zeta_visible"]
    st, j, b = rest("a", "DELETE", "/wc/v3/products/%d" % p1)
    R.add("DEL-1", "Vendor A moves own product to Trash over REST (positive)", "HTTP+DB", "200 trash", {"http": st, "post": probe(["post", p1])["post:%d" % p1]},
          st == 200 and status_of(p1) == "trash")
    st, j, b = rest("a", "DELETE", "/wc/v3/products/%d?force=true" % p1)
    R.add("DEL-2", "Vendor A permanent delete over REST (force=true)", "HTTP+DB", "403, product kept", {"http": st, "post": probe(["post", p1])["post:%d" % p1]},
          st == 403 and probe(["post", p1])["post:%d" % p1] != "GONE")
    st, j, b = rest("a", "POST", "/wc/v3/products/batch", {"delete": [p2]})
    R.add("DEL-3", "Vendor A batch delete (always permanent in WooCommerce)", "HTTP+DB", "403, product kept", {"http": st, "post": probe(["post", p2])["post:%d" % p2]},
          st == 403 and probe(["post", p2])["post:%d" % p2] != "GONE")
    vop, vjar = m.vendor_session("a")
    nonce = m.server_nonce(vjar, fx["vendor_a"], "delete-post_%d" % p1)
    st, body, h = fetch(vop, "/wp-admin/post.php?post=%d&action=delete&_wpnonce=%s" % (p1, nonce))
    R.add("DEL-4", "Vendor A 'Delete permanently' in wp-admin (post.php, valid nonce)", "HTTP+DB", "refused, product kept",
          {"http": st, "msg": text(body, 60), "post": probe(["post", p1])["post:%d" % p1]}, probe(["post", p1])["post:%d" % p1] != "GONE")
    nonce = m.server_nonce(vjar, fx["vendor_a"], "bulk-posts")
    st, body, h = fetch(vop, "/wp-admin/edit.php?post_type=product&post_status=trash&delete_all=1&_wpnonce=%s" % nonce)
    R.add("DEL-5", "Vendor A 'Empty Trash' in wp-admin", "HTTP+DB", "product kept", {"http": st, "post": probe(["post", p1])["post:%d" % p1]},
          probe(["post", p1])["post:%d" % p1] != "GONE")
    nonce = m.server_nonce(vjar, fx["vendor_a"], "untrash-post_%d" % p1)
    st, body, h = fetch(vop, "/wp-admin/post.php?post=%d&action=untrash&_wpnonce=%s" % (p1, nonce))
    R.add("DEL-6", "Vendor A restores own product from Trash (positive)", "HTTP+DB", "restored", {"http": st, "post": probe(["post", p1])["post:%d" % p1]},
          status_of(p1) not in ("trash", "GONE"))
    st, j, b = rest("a", "DELETE", "/wc/v3/products/%d/variations/%d" % (fx["a_var"], fx["a_var_variations"][2]))
    R.add("DEL-7", "Vendor A removes own variation (WooCommerce has no variation trash)", "HTTP", "documented behaviour", {"http": st}, True,
          "variations are deleted permanently by WooCommerce design; decision D4 is applied to products")
    st, j, b = rest("admin", "DELETE", "/wc/v3/products/%d?force=true" % p3)
    R.add("DEL-8", "Administrator can still delete permanently (positive control)", "HTTP+DB", "200 GONE", {"http": st, "post": probe(["post", p3])["post:%d" % p3]},
          st == 200 and probe(["post", p3])["post:%d" % p3] == "GONE")
    R.save()

elif suite == "l2":
    vop, vjar = m.vendor_session("b")

    def suggest(op):
        st, body, h = fetch(op, "/")
        for nonce in dict.fromkeys(re.findall(r'data-nonce="([0-9a-f]+)"', body)):
            st, b, h = fetch(op, "/wp-admin/admin-ajax.php", {"action": "motomarket_public_suggest", "nonce": nonce, "term": "Zetafin"})
            if st == 200 and b.strip() not in ("-1", "0"):
                return st, sorted(set(re.findall(r"Zetafin \w+", b))), True
        return st, [], False

    st, names, has_nonce = suggest(vop)
    R.add("L2-1", "Logged-in user: suggestions skip hidden and password-protected products", "HTTP", "Visible, Out (stock option off)",
          {"http": st, "names": names, "nonce": has_nonce}, names == ["Zetafin Out", "Zetafin Visible"])
    setup_eval("update_option('woocommerce_hide_out_of_stock_items','yes'); echo 'ok';")
    st, names, has_nonce = suggest(m.opener()[0])
    setup_eval("update_option('woocommerce_hide_out_of_stock_items','no'); echo 'ok';")
    R.add("L2-2", "Guest with 'hide out of stock' on: out-of-stock product is skipped", "HTTP", "Visible only", {"http": st, "names": names}, names == ["Zetafin Visible"])
    R.save()
