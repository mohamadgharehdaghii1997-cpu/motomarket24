"""
LOCAL-ONLY real-concurrency test of the dedicated "confirm payment" action (D21).
Two extra PHP built-in servers (:8081, :8082) on the same docroot and database
give three PHP processes; six identical confirm requests are released together
through a barrier. Expected: exactly one confirmation, stock reduced once.
The extra servers are stopped by their own process handles.
Usage: python -I pay_concurrency.py <label>   (needs the local BACS switch)
"""
import concurrent.futures, os, re, subprocess, sys, threading, time, urllib.request
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import mmlib as m
from mmlib import fx, probe, fetch

R = m.Results("pay-concurrency", sys.argv[1])
pid = fx["a_simple_2"]
s = m.StoreApi()
s.add(pid, 1)
st, j = s.checkout()
oid = j.get("order_id")
stock0 = probe(["product", pid])["product:%d" % pid]["stock"]
adm, jar = m.admin_session()
st, body, h = fetch(adm, "/wp-admin/admin.php?page=motomarket-orders")
form = None
for f in re.findall(r"<form\b[^>]*>(.*?)</form>", body, re.S):
    d = {}
    for tag in re.findall(r"<input\b[^>]*>", f):
        n = re.search(r"name=[\"']([^\"']+)[\"']", tag)
        v = re.search(r"value=[\"']([^\"']*)[\"']", tag)
        if n and "hidden" in tag:
            d[n.group(1)] = v.group(1) if v else ""
    if d.get("action") == "motomarket_confirm_bacs_payment" and d.get("order_id") == str(oid):
        form = d
R.add("PC-0", "Setup: guest BACS checkout and the admin's confirm form", "setup", "-", {"order": oid, "stock_before": stock0, "form": bool(form)}, bool(form))

procs = [subprocess.Popen([os.path.join(m.RUNTIME, "php", "php.exe"), "-S", "127.0.0.1:%d" % port, "-t", "."], cwd=m.WPROOT,
                          stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL) for port in (8081, 8082)]
time.sleep(2)
bases = ["http://localhost:8080", "http://localhost:8081", "http://localhost:8082"]  # same cookie host as the admin login
try:
    barrier = threading.Barrier(6)

    def one(i):
        o = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar), m.NoRedirect)
        barrier.wait()
        st, b, h = fetch(o, "/wp-admin/admin-post.php", form, base=bases[i % 3])
        return st, m.text(b, 160)[-90:] if st != 302 else "CONFIRMED-REDIRECT"

    with concurrent.futures.ThreadPoolExecutor(max_workers=6) as ex:
        res = list(ex.map(one, range(6)))
finally:
    for p in procs:
        p.terminate()
        p.wait(timeout=10)
d = probe(["order", oid], ["product", pid])
o = d["order:%d" % oid]
notes = [n for n in o["notes"] if "به‌صورت دستی تأیید شد" in n]
wins = sum(1 for st, msg in res if st == 302)
R.add("PC-1", "6 simultaneous confirm requests over 3 PHP processes: one confirmation, the others refused (busy / already confirmed)",
      "HTTP (parallel, 3 processes) + DB", "1 x 302; 5 x 409; 1 confirmation note; stock -1",
      {"http": sorted(st for st, msg in res), "answers": sorted(set(msg for st, msg in res)), "confirmation_notes": len(notes),
       "stock_after": d["product:%d" % pid]["stock"], "status": o["status"], "stock_reduced": o["stock_reduced"]},
      wins == 1 and len(notes) == 1 and d["product:%d" % pid]["stock"] == stock0 - 1 and o["status"] == "processing")
lock_rows = m.setup_eval("global $wpdb; echo (int) $wpdb->get_var(\"SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE 'motomarket\\_lock\\_pay\\_%'\");").strip()[-3:]
R.add("PC-2", "No payment lock row is left behind", "DB", "0", lock_rows, lock_rows.strip() == "0")
R.add("PC-9", "Extra servers stopped by their own handles", "setup", "stopped", [p.returncode is not None for p in procs], True)
R.save()
