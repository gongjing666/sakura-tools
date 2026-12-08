#!/usr/bin/env bash
# 16-table RENAME drill for the lottery migration. Runs on a scratch database only.
set -euo pipefail

DEMO_CONFIG=${DEMO_CONFIG:-/path/to/demo-wordpress/wp-config.php}
export DEMO_CONFIG
DRILL_DB=${DRILL_DB:-test_lottery_drill}
SOURCE_DB=${SOURCE_DB:-demo}
DB_USER=${DB_USER:-demo}
case "$DRILL_DB" in
  demo|demo_*|*demo*|*prod*|production) echo "refusing to drill on production/demo database: $DRILL_DB" >&2; exit 2 ;;
esac
[[ "$DRILL_DB" =~ ^[A-Za-z0-9_]+$ ]] || { echo "invalid drill database: $DRILL_DB" >&2; exit 2; }
PREFIX=${PREFIX:-wp_}
TABLES="requests daily claims audit states campaigns prize_catalog pools inventory_buckets pool_items probability_snapshots budget_counters grants request_events boards board_tiles"
REPORT=${REPORT:-/tmp/lottery-rename-drill.md}

PW=$(php -r '$c=file_get_contents(getenv("DEMO_CONFIG")); preg_match("/DB_PASSWORD\x27?,\s*\x27([^\x27]+)\x27/", $c, $m); echo $m[1] ?? "";')
[ -n "$PW" ] || { echo 'cannot read DB password'; exit 1; }
q() { MYSQL_PWD="$PW" mysql -u"$DB_USER" -N -B "$@" 2>/dev/null; }
qd() { MYSQL_PWD="$PW" mysql -u"$DB_USER" -N -B -D "$DRILL_DB" "$@" 2>/dev/null; }

old_names=""; new_names=""; rename_pairs=""
for t in $TABLES; do
  old_names="$old_names ${PREFIX}zse_lottery_$t"
  new_names="$new_names ${PREFIX}sakura_lottery_$t"
  [ -n "$rename_pairs" ] && rename_pairs="$rename_pairs,"
  rename_pairs="$rename_pairs \`${PREFIX}zse_lottery_$t\` TO \`${PREFIX}sakura_lottery_$t\`"
done

manifest() {
  local mode=$1 out=$2 t name count maxid
  : > "$out"
  for t in $TABLES; do
    if [ "$mode" = old ]; then name=${PREFIX}zse_lottery_$t; else name=${PREFIX}sakura_lottery_$t; fi
    count=$(q -e "SELECT COUNT(*) FROM \`$DRILL_DB\`.\`$name\`")
    maxid=$(q -e "SELECT COALESCE(MAX(id),0) FROM \`$DRILL_DB\`.\`$name\`")
    printf '%s\t%s\t%s\n' "$t" "$count" "$maxid" >> "$out"
  done
}

name_count() {
  q -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$DRILL_DB' AND table_name LIKE '${PREFIX}$1_lottery_%'"
}

echo '== rebuild drill database =='
q -e "DROP DATABASE IF EXISTS \`$DRILL_DB\`"
q -e "CREATE DATABASE \`$DRILL_DB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
MYSQL_PWD="$PW" mysqldump -u"$DB_USER" --single-transaction --skip-comments "$SOURCE_DB" $old_names > /tmp/drill-dump.sql 2>/tmp/drill-dump.err || { echo 'dump failed'; cat /tmp/drill-dump.err; exit 1; }
MYSQL_PWD="$PW" mysql -u"$DB_USER" "$DRILL_DB" < /tmp/drill-dump.sql 2>/tmp/drill-import.err || { echo 'import failed'; cat /tmp/drill-import.err; exit 1; }
restored=$(name_count zse)
echo "restored tables: $restored"
[ "$restored" -eq 16 ] || { echo 'FAIL: expected 16 restored tables'; exit 1; }

manifest old /tmp/drill-before.tsv
echo "baseline rows total: $(awk -F'\t' '{s+=$2} END{print s}' /tmp/drill-before.tsv)"

echo '== conflict test: one target table already exists =='
q -e "CREATE TABLE \`$DRILL_DB\`.\`${PREFIX}sakura_lottery_audit\` (id INT PRIMARY KEY) ENGINE=InnoDB"
set +e
MYSQL_PWD="$PW" mysql -u"$DB_USER" -N -B -D "$DRILL_DB" -e "RENAME TABLE $rename_pairs" >/dev/null 2>/tmp/drill-conflict.err
rc=$?
set -e
echo "rename exit=$rc (non-zero expected): $(head -1 /tmp/drill-conflict.err)"
echo "old tables after failed rename: $(name_count zse)  new tables: $(name_count sakura)"
qd -e "DROP TABLE \`${PREFIX}sakura_lottery_audit\`"
[ "$rc" -ne 0 ] || { echo 'FAIL: conflict was not rejected'; exit 1; }
[ "$(name_count zse)" -eq 16 ] && [ "$(name_count sakura)" -eq 0 ] || { echo 'FAIL: names changed after rejected rename'; exit 1; }

echo '== forward rename =='
start=$(date +%s%N)
qd -e "RENAME TABLE $rename_pairs"
elapsed=$(( ($(date +%s%N) - start) / 1000000 ))
echo "renamed in ${elapsed}ms; old=$(name_count zse) new=$(name_count sakura)"
manifest new /tmp/drill-after.tsv

echo '== verify =='
engines=$(q -e "SELECT CONCAT(engine,':',COUNT(*)) FROM information_schema.tables WHERE table_schema='$DRILL_DB' AND table_name LIKE '${PREFIX}sakura_lottery_%' GROUP BY engine")
echo "engines: $engines"
bad_check=$(q -e "CHECK TABLE $(for t in $TABLES; do printf '%s.%s,' "$DRILL_DB" "${PREFIX}sakura_lottery_$t"; done | sed 's/,$//')" | awk '$4!="OK"' | wc -l)
dangling_requests=$(q -e "SELECT COUNT(*) FROM \`$DRILL_DB\`.\`${PREFIX}sakura_lottery_requests\` r LEFT JOIN \`$DRILL_DB\`.\`${PREFIX}sakura_lottery_prize_catalog\` c ON c.id=r.prize_catalog_id WHERE r.prize_catalog_id IS NOT NULL AND c.id IS NULL")
dangling_campaigns=$(q -e "SELECT COUNT(*) FROM \`$DRILL_DB\`.\`${PREFIX}sakura_lottery_campaigns\` c LEFT JOIN \`$DRILL_DB\`.\`${PREFIX}sakura_lottery_probability_snapshots\` s ON s.id=c.current_snapshot_id WHERE c.current_snapshot_id IS NOT NULL AND s.id IS NULL")
diff_counts=$(diff -u /tmp/drill-before.tsv /tmp/drill-after.tsv | grep -cE '^[-+][^-+]' || true)
echo "row/manifest diff lines: $diff_counts (0 expected)"
echo "CHECK TABLE bad rows: $bad_check (0 expected)"
[ "$bad_check" -eq 0 ] || { echo 'FAIL: CHECK TABLE reported problems'; exit 1; }
echo "dangling requests=$dangling_requests campaigns=$dangling_campaigns (0 expected)"

echo '== reverse rename =='
reverse_pairs=$(echo "$rename_pairs" | sed -E 's/`(wp_)(zse_lottery_[a-z_]+)` TO `(wp_)(sakura_lottery_[a-z_]+)`/`\3\4` TO `\1\2`/g')
qd -e "RENAME TABLE $reverse_pairs"
echo "rollback: old=$(name_count zse) new=$(name_count sakura)"
manifest old /tmp/drill-rollback.tsv
diff_rollback=$(diff -u /tmp/drill-before.tsv /tmp/drill-rollback.tsv | grep -cE '^[-+][^-+]' || true)
echo "rollback manifest diff lines: $diff_rollback (0 expected)"

cat > "$REPORT" <<EOF
# 抽奖 16 表 RENAME 演练报告

- 时间：$(date '+%Y-%m-%d %H:%M:%S %Z')
- 演练库：$DRILL_DB（独立库，demo 正本未动）
- 冲突测试：已存在一张目标表时 RENAME 被拒绝，16 张旧表保持原样（exit=$rc）
- 正向改名：16/16，耗时 ${elapsed}ms
- 引擎：$engines
- 行数/MAX(id) 对比：$diff_counts 处差异（0 = 完全一致）
- 悬挂引用：requests=$dangling_requests，campaigns=$dangling_campaigns（0 = 无）
- 反向回滚：16/16 恢复，行数对比 $diff_rollback 处差异（0 = 完全一致）

## 逐表行数（迁移前 / 改名后 / 回滚后）

| 表 | 行数 | MAX(id) |
|---|---:|---:|
$(awk -F'\t' '{printf "| %s | %s | %s |\n", $1, $2, $3}' /tmp/drill-before.tsv)
EOF
echo "report: $REPORT"
q -e "DROP DATABASE \`$DRILL_DB\`"
echo 'drill database dropped'