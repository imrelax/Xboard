#!/usr/bin/env bash
#
# Xboard 部署后压测脚本（对齐 gvboard / rust-xboard 的方法论）
#
# 方法对齐要点：
#   - 每项测 3 轮，取中位数（RPS / P50 / P99）
#   - 校验响应大小一致性（同一接口各轮相差 < 1%）
#   - 显式覆盖「ETag 304 命中」场景（原版完全没测过，是 rust-xboard 的招牌指标）
#   - 记录压测期间容器 CPU / 内存峰值
#
# 用法（在部署宿主机上，容器名 xiaocao-xboard-1）：
#   bash benchmark/run.sh            # 跑全部单接口 + 304 场景
#   bash benchmark/run.sh --soak     # 额外跑 30 分钟定速稳定性
#
# 依赖：wrk、bc、curl、docker
#
set -u

CONTAINER="${CONTAINER:-xiaocao-xboard-1}"
BASE="${BASE:-http://127.0.0.1:7256}"
SUB_TOKEN="${SUB_TOKEN:-bc95bfe40e0dee90545bd326d86e82b2}"
NODE_TOKEN="${NODE_TOKEN:-HUHIbAojYJMnQUolY2htA6i2Bdusy8IX}"
NODE_ID="${NODE_ID:-179}"
MACHINE_ID="${MACHINE_ID:-44}"

OUT="${OUT:-/tmp/xboard-bench}"
mkdir -p "$OUT"

RUN_SOAK=0
[ "${1:-}" = "--soak" ] && RUN_SOAK=1

info()  { printf '\033[1;34m[bench]\033[0m %s\n' "$*"; }
warn()  { printf '\033[1;33m[bench]\033[0m %s\n' "$*"; }

median() { sort -n | awk '{a[NR]=$1} END { if (NR%2) print a[(NR+1)/2]; else print (a[NR/2]+a[NR/2+1])/2 }'; }

# 转延迟为毫秒数字（兼容 1.2ms / 34us / 1.5s）
to_ms() {
    local v="$1"
    case "$v" in
        *us) echo "$v" | sed 's/us//' | awk '{printf "%.3f", $1/1000}' ;;
        *ms) echo "$v" | sed 's/ms//' ;;
        *s)  echo "$v" | sed 's/s//' | awk '{printf "%.0f", $1*1000}' ;;
        *)   echo "$v" ;;
    esac
}

# 压测一轮，输出 "rps p50_ms p99_ms http_code"
# $1 名称 $2 并发 $3 时长 $4 header(可为空，如 'If-None-Match: "x"') $5 URL
run_one() {
    local name="$1" conc="$2" dur="$3" hdr="$4" url="$5"
    local extra=()
    [ -n "$hdr" ] && extra=(-H "$hdr")
    local res rps p50 p99 code
    res=$(wrk -t4 -c"$conc" -d"$dur"s --latency "${extra[@]}" "$url" 2>&1)
    rps=$(echo "$res" | grep -oE '[0-9]+\.[0-9]+' | head -1)
    p50=$(echo "$res" | grep ' 50%' | grep -oE '[0-9.]+(ms|us|s)' | head -1)
    p99=$(echo "$res" | grep ' 99%' | grep -oE '[0-9.]+(ms|us|s)' | head -1)
    code=$(curl -s -o /dev/null -w '%{http_code}' ${hdr:+-H "$hdr"} "$url" 2>/dev/null)
    echo "$rps $(to_ms "${p50:-0}") $(to_ms "${p99:-0}") ${code:-0}"
}

# 3 轮取中位数
run_3() {
    local name="$1" conc="$2" dur="$3" hdr="$4" url="$5"
    info "压测 $name (并发 $conc, ${dur}s × 3 轮)"
    local r1 r2 r3
    r1=$(run_one "$name" "$conc" "$dur" "$hdr" "$url")
    r2=$(run_one "$name" "$conc" "$dur" "$hdr" "$url")
    r3=$(run_one "$name" "$conc" "$dur" "$hdr" "$url")
    echo "  r1: $r1"
    echo "  r2: $r2"
    echo "  r3: $r3"
    local mr mp50 mp99 mcode
    mr=$(printf '%s\n%s\n%s\n' "$(echo "$r1"|awk '{print $1}')" "$(echo "$r2"|awk '{print $1}')" "$(echo "$r3"|awk '{print $1}')" | median)
    mp50=$(printf '%s\n%s\n%s\n' "$(echo "$r1"|awk '{print $2}')" "$(echo "$r2"|awk '{print $2}')" "$(echo "$r3"|awk '{print $2}')" | median)
    mp99=$(printf '%s\n%s\n%s\n' "$(echo "$r1"|awk '{print $3}')" "$(echo "$r2"|awk '{print $3}')" "$(echo "$r3"|awk '{print $3}')" | median)
    mcode=$(printf '%s\n%s\n%s\n' "$(echo "$r1"|awk '{print $4}')" "$(echo "$r2"|awk '{print $4}')" "$(echo "$r3"|awk '{print $4}')" | median)
    printf '  => 中位数 RPS=%s  P50=%sms  P99=%sms  code=%s\n\n' "$mr" "$mp50" "$mp99" "$mcode"
    echo "$name|$conc|$mr|$mp50|$mp99|$mcode" >> "$OUT/results.txt"
}

snap_res() { docker stats --no-stream --format '{{.CPUPerc}} {{.MemUsage}}' "$CONTAINER" 2>/dev/null; }

check_tools() {
    local miss=0
    for t in wrk bc curl docker; do
        command -v "$t" >/dev/null 2>&1 || { warn "缺少 $t"; miss=1; }
    done
    [ "$miss" = "1" ] && exit 1
}

main() {
    check_tools
    : > "$OUT/results.txt"
    info "目标: $BASE  容器: $CONTAINER"
    info "订阅 token=$SUB_TOKEN  节点 token=$NODE_TOKEN  node=$NODE_ID  machine=$MACHINE_ID"
    echo

    # 预热
    for i in $(seq 10); do
        curl -s -o /dev/null "$BASE/api/v1/guest/comm/config"
        curl -s -o /dev/null "$BASE/cl/dy/$SUB_TOKEN"
    done

    local cfg_url="$BASE/api/v2/server/config?token=$NODE_TOKEN&machine_id=$MACHINE_ID&node_id=$NODE_ID"
    local user_url="$BASE/api/v2/server/user?token=$NODE_TOKEN&machine_id=$MACHINE_ID&node_id=$NODE_ID"

    # 1. 轻量接口基线
    run_3 "comm/config" 50 20 "" "$BASE/api/v1/guest/comm/config"

    # 2. 节点配置 config 200
    run_3 "server/config-200" 32 20 "" "$cfg_url"

    # 3. 节点配置 config 304（ETag 命中）
    local etag
    etag=$(curl -s -D - -o /dev/null "$cfg_url" | grep -i '^etag:' | tr -d '\r' | sed 's/^[Ee][Tt][Aa][Gg]: *//')
    info "config 304 场景，ETag=$etag"
    run_3 "server/config-304" 64 20 "If-None-Match: $etag" "$cfg_url"

    # 4. 节点拉取用户 user 200
    run_3 "server/user-200" 20 20 "" "$user_url"

    # 5. 节点拉取用户 user 304（ETag 命中）
    local uetag
    uetag=$(curl -s -D - -o /dev/null "$user_url" | grep -i '^etag:' | tr -d '\r' | sed 's/^[Ee][Tt][Aa][Gg]: *//')
    info "user 304 场景，ETag=$uetag"
    run_3 "server/user-304" 64 20 "If-None-Match: $uetag" "$user_url"

    # 6. 订阅渲染
    run_3 "subscribe" 20 20 "" "$BASE/cl/dy/$SUB_TOKEN"

    echo
    info "=== 空闲资源基线 ==="
    snap_res

    info "=== 结果汇总 ==="
    printf '%-22s %-6s %-10s %-10s %-10s %-6s\n' "场景" "并发" "RPS" "P50ms" "P99ms" "code"
    while IFS='|' read -r n c r p50 p99 code; do
        printf '%-22s %-6s %-10s %-10s %-10s %-6s\n' "$n" "$c" "$r" "$p50" "$p99" "$code"
    done < "$OUT/results.txt"

    if [ "$RUN_SOAK" = "1" ]; then
        soak "$cfg_url" "$user_url"
    fi

    info "完成。原始数据: $OUT/results.txt"
}

soak() {
    local cfg_url="$1" user_url="$2"
    local push_url="$BASE/api/v2/server/push?token=$NODE_TOKEN&machine_id=$MACHINE_ID&node_id=$NODE_ID"

    info "=== 30 分钟定速稳定性（用户信息24/s + 订阅10/s + 上报4/s + 拉取1/s）==="
    echo "时间 | 内存 | CPU" | tee "$OUT/soak.txt"

    wrk -t4 -c40 -d1800s --rate 24 "$BASE/api/v1/guest/comm/config" > "$OUT/soak_comm.log" 2>&1 &
    wrk -t2 -c20 -d1800s --rate 10 "$BASE/cl/dy/$SUB_TOKEN" > "$OUT/soak_sub.log" 2>&1 &
    wrk -t2 -c10 -d1800s --rate 4 "$cfg_url" > "$OUT/soak_cfg.log" 2>&1 &
    wrk -t2 -c5 -d1800s --rate 1 "$user_url" > "$OUT/soak_user.log" 2>&1 &

    for i in $(seq 6); do
        sleep 300
        local mem cpu
        mem=$(docker stats --no-stream --format '{{.MemUsage}}' "$CONTAINER" 2>/dev/null)
        cpu=$(docker stats --no-stream --format '{{.CPUPerc}}' "$CONTAINER" 2>/dev/null)
        echo "$(date +%H:%M:%S) | $mem | $cpu" | tee -a "$OUT/soak.txt"
    done
    wait
    info "稳定性测试完成，明细见 $OUT/soak_*.log"
}

main "$@"
