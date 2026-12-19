"""LOCAL-ONLY HTTP tests of the customer mobile sign-in (My Account).
Usage: python -I otp_tests.py <mode> [mobile]
  send      : one send, report whether the step opened and whether a code is on screen
  flow      : send, wrong code, right code, check signed in
  parallel  : send, then 12 parallel wrong-code verifies, then the right code
"""
import concurrent.futures, http.cookiejar, os, re, sys, urllib.parse, urllib.request, urllib.error, html
sys.stdout.reconfigure(encoding="utf-8")
BASE = "http://localhost:8080/my-account/"


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *a, **k):
        return None


def opener():
    jar = http.cookiejar.CookieJar()
    return urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar), NoRedirect), jar


def fetch(op, data=None, url=BASE):
    try:
        r = op.open(url, urllib.parse.urlencode(data).encode() if data else None, timeout=60)
        return r.status, r.read().decode("utf-8", "replace")
    except urllib.error.HTTPError as e:
        return e.code, e.read().decode("utf-8", "replace")


def nonces(body):
    return re.findall(r'name="mm_otp_nonce" value="([0-9a-f]+)"', body)


def notice(body):
    m = re.findall(r'wc-block-components-notice-banner__content">(.*?)</div>', body, re.S)
    return html.unescape(re.sub(r"<[^>]+>|\s+", " ", m[0])).strip() if m else ""


def send(op, mobile):
    st, body = fetch(op)
    n = nonces(body)
    st, body = fetch(op, {"mm_mobile": mobile, "mm_otp_action": "send", "mm_otp_nonce": n[0]})
    if st == 302:
        st2, body = fetch(op)
    code = re.search(r'mm-auth__dev.*?<strong dir="ltr">(\d{6})</strong>', body, re.S)
    return st, ('id="mm_otp_code"' in body), (code.group(1) if code else None), notice(body), body


mode = sys.argv[1]
mobile = sys.argv[2] if len(sys.argv) > 2 else "09125550199"
op, jar = opener()
st, step_open, code, msg, body = send(op, mobile)
print(f"send: http={st} code-step={step_open} code-on-screen={'yes' if code else 'no'} notice={msg!r}")
if mode == "send":
    sys.exit(0)

verify_nonce = nonces(body)[0]

def verify(c):
    o = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar), NoRedirect)
    return fetch(o, {"mm_otp_code": c, "mm_otp_action": "verify", "mm_otp_nonce": verify_nonce})

if mode == "flow":
    st, b = verify("000000" if code != "000000" else "111111")
    print(f"wrong: http={st} notice={notice(b)!r}")
    st, b = verify(code)
    print(f"right: http={st}")
    st, b = fetch(op)
    print("signed in:", "woocommerce-MyAccount-navigation" in b)
elif mode == "parallel":
    wrong = "000000" if code != "000000" else "111111"
    with concurrent.futures.ThreadPoolExecutor(max_workers=12) as ex:
        res = list(ex.map(lambda _: verify(wrong), range(12)))
    msgs = {}
    for st, b in res:
        k = notice(b)[:60]
        msgs[k] = msgs.get(k, 0) + 1
    for k, v in msgs.items():
        print(f"  {v:2d} x {k}")
    st, b = verify(code)
    print(f"right code after the burst: http={st} notice={notice(b)!r}")
