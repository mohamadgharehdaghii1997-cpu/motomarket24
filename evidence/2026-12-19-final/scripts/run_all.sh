#!/bin/bash
# LOCAL-ONLY: run every 2026-12-19 suite on the current code, restoring the
# fixtures snapshot before each one. Usage: bash run_all.sh <label>
L=${1:-final}
cd "$(dirname "$0")"
RESTORE="../../../../motomarket24-runtime/test-secrets/restore.sh"
LEGACY="../../../../motomarket24-runtime/test-secrets/legacy-run"
for s in h2 m1 m4 d6 l4 var del l2; do bash "$RESTORE" >/dev/null && python -I final_tests.py $s $L; done
bash "$RESTORE" >/dev/null && python -I sec_tests.py $L
bash "$RESTORE" >/dev/null && python -I otp.py concurrency $L
bash "$RESTORE" >/dev/null && python -I smoke.py $L
for t in rest_tests.py admin_tests.py batch_tests.py; do bash "$RESTORE" >/dev/null && (cd "$LEGACY" && python -I $t $L); done
cp "$LEGACY/results-$L.json" "../results/legacy-h1-rest-27-$L.json"
cp "$LEGACY/admin-results-$L.json" "../results/legacy-l1-admin-$L.json"
cp "$LEGACY/batch-results.json" "../results/legacy-batch-$L.json"
bash "$RESTORE" >/dev/null
echo "ALL DONE"
