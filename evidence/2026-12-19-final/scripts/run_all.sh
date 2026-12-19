#!/bin/bash
# LOCAL-ONLY: run every 2026-12-19 suite on the current code, restoring the
# fixtures snapshot before each one. Usage: bash run_all.sh <label>
L=${1:-final}
cd "$(dirname "$0")"
RESTORE="../../../../motomarket24-runtime/test-secrets/restore.sh"
WPCLI="../../../../motomarket24-runtime/php/php.exe ../../../../motomarket24-runtime/dl/wp-cli.phar --path=../../../app/public"
GUARD="../results/as-guard-$L.tsv"
printf "after_suite\tAS_log_rows_from_runs\taction_status_counts_id_ge_5000\n" > "$GUARD"
# Action Scheduler evidence for each window: read after a suite, before the next restore wipes it.
asg(){ r=$($WPCLI db query "SELECT COUNT(*) FROM wp_actionscheduler_logs WHERE message LIKE '%Async%' OR message LIKE '%WP Cron%' OR message LIKE '%WP-CLI%' OR message LIKE '%started%' OR message LIKE '%شروع شد%'" --skip-column-names 2>/dev/null | tr -d '\r'); c=$($WPCLI db query "SELECT GROUP_CONCAT(CONCAT(status,'=',n)) FROM (SELECT status, COUNT(*) n FROM wp_actionscheduler_actions WHERE action_id >= 5000 GROUP BY status) t" --skip-column-names 2>/dev/null | tr -d '\r'); printf "%s\t%s\t%s\n" "$1" "$r" "$c" >> "$GUARD"; }
LEGACY="../../../../motomarket24-runtime/test-secrets/legacy-run"
for s in h2 m1 m4 d6 l4 var del l2; do bash "$RESTORE" >/dev/null && python -I final_tests.py $s $L; asg $s; done
bash "$RESTORE" >/dev/null && python -I sec_tests.py $L; asg sec
bash "$RESTORE" >/dev/null && python -I otp.py concurrency $L; asg m2-concurrency
bash "$RESTORE" >/dev/null && python -I smoke.py $L; asg smoke
bash "$RESTORE" >/dev/null && python -I pay_concurrency.py $L; asg pay-concurrency
bash "$RESTORE" >/dev/null && python -I h3_check.py $L; asg h3
bash "$RESTORE" >/dev/null && python -I console_check.py $L; asg console
for t in rest_tests.py admin_tests.py batch_tests.py; do bash "$RESTORE" >/dev/null && (cd "$LEGACY" && python -I $t $L); asg legacy-$t; done
cp "$LEGACY/results-$L.json" "../results/legacy-h1-rest-27-$L.json"
cp "$LEGACY/admin-results-$L.json" "../results/legacy-l1-admin-$L.json"
cp "$LEGACY/batch-results.json" "../results/legacy-batch-$L.json"
bash "$RESTORE" >/dev/null
echo "ALL DONE"
