"""Print a compact view of result files: python -I summary.py <label> [suite ...]"""
import glob, json, os, sys
sys.stdout.reconfigure(encoding="utf-8")
res = os.path.join(os.path.dirname(os.path.dirname(os.path.abspath(__file__))), "results")
label, suites = sys.argv[1], sys.argv[2:]
for p in sorted(glob.glob(os.path.join(res, "*-%s.json" % label))):
    d = json.load(open(p, encoding="utf-8"))
    if not isinstance(d, dict) or (suites and d["suite"] not in suites):
        continue
    print("== %s %s %d/%d" % (d["suite"], label, d["passed"], d["total"]))
    for r in d["rows"]:
        print(" %s %-6s %s" % ("ok " if r["pass"] else "BAD", r["id"], json.dumps(r["got"], ensure_ascii=False)[:150]))
