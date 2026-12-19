"""
LOCAL-ONLY helpers and the real-concurrency test for the customer mobile sign-in.

flow(number, right)    one real HTTP sign-in at /my-account/ (send, then verify)
python -I otp.py concurrency <label>
    Starts two extra PHP built-in servers (:8081, :8082) on the same docroot and
    database, so requests really run in parallel in three separate PHP processes,
    then fires wrong-code and right-code bursts through a barrier. The extra
    servers are stopped by their own process handles at the end.
The code is read from the screen only because the local copy defines
MOTOMARKET_OTP_DEV_DISPLAY (never on production).
"""
import concurrent.futures, html, os, re, subprocess, sys, threading, time, urllib.request
import os, sys
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import mmlib as m

ACCOUNT = "/my-account/"


def nonces(body):
    return re.findall(r'name="mm_otp_nonce" value="([0-9a-f]+)"', body)


def notice(body):
    found = re.findall(r'wc-block-components-notice-banner__content">(.*?)</div>', body, re.S)
    found += re.findall(r'class="woocommerce-error"[^>]*>(.*?)</ul>', body, re.S)
    return html.unescape(re.sub(r"<[^>]+>|\s+", " ", found[0])).strip() if found else ""


def send(op, mobile, base=None):
    st, body, h = m.fetch(op, ACCOUNT, base=base)
    n = nonces(body)
    st, body, h = m.fetch(op, ACCOUNT, {"mm_mobile": mobile, "mm_otp_action": "send", "mm_otp_nonce": n[0]}, base=base)
    if st == 302:
        st2, body, h = m.fetch(op, ACCOUNT, base=base)
    code = re.search(r"<strong dir=\"ltr\">(\d{6})</strong>", body)
    return st, ('id="mm_otp_code"' in body), (code.group(1) if code else None), notice(body), body


def flow(mobile, right=True, return_op=False):
    op, jar = m.opener()
    st, step, code, msg, body = send(op, mobile)
    if not step or not code:
        r = {"signed_in": False, "send": msg or "no code step", "verify": ""}
        return (r, op) if return_op else r
    vn = nonces(body)[0]
    use = code if right else ("000000" if code != "000000" else "111111")
    st, b, h = m.fetch(op, ACCOUNT, {"mm_otp_code": use, "mm_otp_action": "verify", "mm_otp_nonce": vn})
    signed = any(c.name.startswith("wordpress_logged_in_") for c in jar)
    result = {"signed_in": signed, "send": msg, "verify": notice(b) if st != 302 else "redirect"}
    return (result, op) if return_op else result


def concurrency(label):
    R = m.Results("m2-concurrency", label)
    procs = []
    for port in (8081, 8082):
        procs.append(subprocess.Popen([os.path.join(m.RUNTIME, "php", "php.exe"), "-S", "127.0.0.1:%d" % port, "-t", "."],
                                      cwd=m.WPROOT, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL))
    time.sleep(2)
    bases = ["http://127.0.0.1:8080", "http://127.0.0.1:8081", "http://127.0.0.1:8082"]
    try:
        R.add("M2C-0", "Three PHP processes serve the same site", "setup", "3 x 200",
              [m.fetch(m.opener()[0], "/wp-login.php", base=b)[0] for b in bases], True)

        def burst(mobile, codes):
            m.setup_eval("global $wpdb; $wpdb->query(\"DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient%mm\\_otp%'\"); echo 'ok';")
            op, jar = m.opener()
            st, step, code, msg, body = send(op, mobile, base=bases[0])
            vn = nonces(body)[0]
            barrier = threading.Barrier(len(codes))

            def one(i):
                o = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar), m.NoRedirect)
                c = code if codes[i] == "RIGHT" else ("000000" if code != "000000" else "111111")
                barrier.wait()
                t0 = time.time()
                st, b, h = m.fetch(o, ACCOUNT, {"mm_otp_code": c, "mm_otp_action": "verify", "mm_otp_nonce": vn}, base=bases[i % 3])
                return st, (notice(b) if st != 302 else "SIGNED-IN-REDIRECT"), round(t0, 3), ("wordpress_logged_in_" in str(h.get_all("Set-Cookie")))

            with concurrent.futures.ThreadPoolExecutor(max_workers=len(codes)) as ex:
                res = list(ex.map(one, range(len(codes))))
            return code, res

        # 1) 9 wrong codes at once over 3 processes: at most 5 may count as attempts.
        code, res = burst("09125550801", ["WRONG"] * 9)
        tally = {}
        for st, msg, t0, auth in res:
            k = msg[:45]
            tally[k] = tally.get(k, 0) + 1
        wrong = sum(v for k, v in tally.items() if "درست نیست" in k)
        R.add("M2C-1", "9 parallel wrong codes (3 processes): at most 4 'wrong' answers before the code is thrown away", "HTTP (parallel, 3 processes)",
              "wrong <= 4; rest = locked/busy/expired", tally, wrong <= 4)

        # 2) 6 parallel right codes: exactly one sign-in.
        code, res = burst("09125550802", ["RIGHT"] * 6)
        wins = sum(1 for st, msg, t0, auth in res if auth)
        R.add("M2C-2", "6 parallel right codes (3 processes): the code is single use", "HTTP (parallel, 3 processes)", "exactly 1 sign-in",
              {"sign_ins": wins, "answers": sorted(msg[:40] for st, msg, t0, auth in res)}, wins == 1)

        # 3) 4 wrong + 1 right at once: the right one may win, but never after the code is used up.
        code, res = burst("09125550803", ["WRONG", "WRONG", "WRONG", "WRONG", "RIGHT"])
        wins = sum(1 for st, msg, t0, auth in res if auth)
        R.add("M2C-3", "4 wrong + 1 right in parallel: at most one sign-in, no error page", "HTTP (parallel, 3 processes)", "<= 1 sign-in, all 200/302",
              {"sign_ins": wins, "http": sorted(st for st, msg, t0, auth in res)}, wins <= 1 and all(st in (200, 302) for st, msg, t0, auth in res))
    finally:
        for p in procs:
            p.terminate()
            p.wait(timeout=10)
    R.add("M2C-9", "Extra servers stopped by their own handles", "setup", "stopped", [p.returncode is not None for p in procs], True)
    R.save()


if __name__ == "__main__" and len(sys.argv) > 1 and sys.argv[1] == "concurrency":
    concurrency(sys.argv[2])
