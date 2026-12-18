"""
LOCAL-ONLY H3 check: the sign-in code is shown on screen only with the explicit
MOTOMARKET_OTP_DEV_DISPLAY constant and never in production.
Temporarily edits the LOCAL (untracked) wp-config.php, always restores it in
`finally` and verifies the restored file byte for byte.
Usage: python -I h3_check.py <label>
"""
import hashlib, os, re, sys
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import mmlib as m
import otp

R = m.Results("h3", sys.argv[1])
cfg = os.path.join(m.WPROOT, "wp-config.php")
original = open(cfg, "rb").read()
digest = hashlib.sha256(original).hexdigest()
text = original.decode("utf-8")
CONST = "define( 'MOTOMARKET_OTP_DEV_DISPLAY', true );"
ENV = "define( 'WP_ENVIRONMENT_TYPE', 'local' );"
assert text.count(CONST) == 1 and text.count(ENV) == 1, "expected local wp-config lines not found"


def reset_limits():
    m.setup_eval("global $wpdb; $wpdb->query(\"DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient%mm\\_otp%'\"); echo 'ok';")


def send(num):
    reset_limits()
    op, jar = m.opener()
    st, step, code, msg, body = otp.send(op, num)
    return {"http": st, "code_step": step, "code_on_screen": bool(code), "notice": msg[:70]}


try:
    open(cfg, "wb").write(text.replace(CONST, "// (constant removed for the H3 check)").encode("utf-8"))
    g = send("09125550811")
    R.add("H3-1", "local, constant removed: no code on screen, sending refused", "HTTP", "no code, no code step", g, not g["code_on_screen"] and not g["code_step"])
    open(cfg, "wb").write(text.replace(ENV, "define( 'WP_ENVIRONMENT_TYPE', 'production' );").encode("utf-8"))
    g = send("09125550812")
    R.add("H3-2", "production with the constant: no code on screen, sending refused", "HTTP", "no code, no code step", g, not g["code_on_screen"] and not g["code_step"])
finally:
    open(cfg, "wb").write(original)
restored = hashlib.sha256(open(cfg, "rb").read()).hexdigest() == digest
g = send("09125550813")
R.add("H3-3", "local with the constant (restored wp-config): code shown (positive)", "HTTP", "code shown; wp-config restored byte for byte",
      dict(g, wp_config_restored=restored), g["code_on_screen"] and restored)
R.save()
