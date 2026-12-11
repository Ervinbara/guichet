#!/usr/bin/env bash
# Banc de mesure complet. Usage : benchmarks/run.sh [browse|sale|all]
set -euo pipefail
cd "$(dirname "$0")/.."

DC=(docker compose -p guichet-bench -f compose.yaml -f compose.bench.yaml)
WORKER="worker /app/public/index.php 16"
VISITORS="${VISITORS:-5000}" QUOTA="${QUOTA:-2000}"

start() { # $1 = configuration FrankenPHP
    FRANKENPHP_CONFIG="$1" "${DC[@]}" up -d --wait --force-recreate app >/dev/null 2>&1
}
seed() { # $1 = quota, $2 = salle d'attente on|off
    "${DC[@]}" exec -T database psql -q -v ON_ERROR_STOP=1 -U app -d app -v quota="$1" -v waiting_room="$2" < benchmarks/seed.sql 2>&1 | grep -v NOTICE || true
    "${DC[@]}" exec -T redis redis-cli flushall >/dev/null
}
k6() { "${DC[@]}" run --rm -T "$@" 2>/dev/null | tail -1; }

browse() {
    echo "== Consultation du catalogue (100 visiteurs constants, 3 x 20 s)"
    for mode in classique worker; do
        [ $mode = worker ] && start "$WORKER" || start "num_threads 16"
        seed 5000 off
        k6 -e DURATION=8s k6 run -q /benchmarks/browse.js >/dev/null # échauffement
        for _ in 1 2 3; do echo "$mode $(k6 k6 run -q /benchmarks/browse.js)"; done
    done
}

sale() {
    echo "== Vente flash : $VISITORS visiteurs en 10 s pour $QUOTA places"
    for room in off on; do
        start "$WORKER"
        seed "$QUOTA" $room
        local result verdict
        result=$(k6 -e VISITORS="$VISITORS" k6 run -q /benchmarks/flash-sale.js)
        verdict=$("${DC[@]}" exec -T database psql -U app -d app -x -t < benchmarks/verify.sql | sed '/^$/d; s/^/    /')
        printf "salle d'attente %s : %s\n%s\n" "$room" "$result" "$verdict"
        if ! grep -qE 'survente +\| 0$' <<< "$verdict" || ! grep -qF '"erreurs_serveur":0,' <<< "$result" || ! grep -qF '"inattendus":0,' <<< "$result"; then
            echo "ÉCHEC : survente, erreur serveur ou réponse inattendue" >&2
            exit 1
        fi
    done
}

"${DC[@]}" build app >/dev/null
case "${1:-all}" in browse) browse ;; sale) sale ;; all) browse; sale ;; *) echo "usage : $0 [browse|sale|all]"; exit 2 ;; esac
"${DC[@]}" --profile k6 down -v >/dev/null 2>&1
