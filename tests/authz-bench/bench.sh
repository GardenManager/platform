#!/bin/sh
# make bench-authz: tests/authz-bench/bench.sh [iterations per variant]
# Starts OpenFGA three times on one PostgreSQL in a Compose project of its own: `openfga` as Compose runs it, with its
# check cache of 10 s and the cache controller of 1 s, `bench-openfga-cache-only` without the controller and
# `bench-openfga-uncached` without caches. Creates a store with the model of contracts/authz and its tuples, starts a
# FrankenPHP worker of four threads that calls OpenFGA through platform-authz, and lets k6 measure each variant with
# four virtual users. Then measures how long a check keeps its answer after a write and how soon it fails when OpenFGA
# cannot be reached, and prints the report with the machine and its load. Removes the project, its volumes and images
# on exit. Run from the repository root.

set -u

iterations=${1:-3000}
project="gm-authz-bench-$(od -An -N4 -tx4 /dev/urandom | tr -d ' ')"
dir="var/authz-bench/$project"

compose() {
    COMPOSE_PROJECT_NAME=$project docker compose --progress quiet --file compose.yaml --file tests/authz-bench/compose.yaml --profile core --profile authz "$@"
}

trap 'compose down --volumes --remove-orphans --rmi local >/dev/null 2>&1; rm -rf "$dir"' EXIT
trap 'exit 130' INT TERM HUP

mkdir -p "$dir" var/openfga || exit 1

machine() {
    echo "$1: $(date -u +%Y-%m-%dT%H:%M:%SZ), load average $(cut -d' ' -f1-3 /proc/loadavg)"
}
{
    echo "CPU: $(grep -m1 'model name' /proc/cpuinfo | cut -d: -f2- | sed 's/^ *//'), $(nproc) threads"
    echo "Memory: $(awk '/MemTotal/ { printf "%.0f GiB", $2 / 1048576 }' /proc/meminfo)"
    echo "Kernel: $(uname -sr)"
    echo "Docker: $(docker version --format '{{.Server.Version}}'), Compose $(docker compose version --short)"
    echo "Other Compose projects running: $(docker compose ls --quiet | grep -cv "^$project\$")"
    echo "Worker: FrankenPHP prod base image, 4 worker threads; k6: 4 virtual users, $iterations requests per variant"
    machine 'Start'
} > "$dir/machine.txt"

echo '== OpenFGA, three times'
compose up --detach --wait valkey openfga bench-openfga-cache-only bench-openfga-uncached || exit 1

echo '== the store, the model of contracts/authz and the tuples'
compose run --rm --no-deps --user "$(id -u):$(id -g)" fga fga model transform --file /contracts/authz/fga.mod --output-format json > "$dir/model.json" || exit 1
compose build --quiet bench-worker || exit 1
compose run --rm --no-deps --user "$(id -u):$(id -g)" --entrypoint php bench-worker /srv/gm/tests/authz-bench/setup.php || exit 1

echo '== the worker'
compose up --detach bench-worker || exit 1
compose pull --quiet bench-load || exit 1

cat > "$dir/variants.txt" <<'VARIANTS'
check-compose-reuse op=check&server=compose&connection=reuse
check-compose-fresh op=check&server=compose&connection=fresh
check-compose-higher op=check&server=compose&connection=reuse&consistency=higher
check-cache-only-reuse op=check&server=cache-only&connection=reuse
check-uncached-reuse op=check&server=uncached&connection=reuse
check-uncached-fresh op=check&server=uncached&connection=fresh
check10-compose-reuse op=check10&server=compose&connection=reuse
check10-uncached-reuse op=check10&server=uncached&connection=reuse
batch10-compose-reuse op=batch10&server=compose&connection=reuse
batch10-compose-fresh op=batch10&server=compose&connection=fresh
batch10-compose-higher op=batch10&server=compose&connection=reuse&consistency=higher
batch10-uncached-reuse op=batch10&server=uncached&connection=reuse
batch10-uncached-fresh op=batch10&server=uncached&connection=fresh
client-cache-memory op=memory&server=uncached&connection=reuse
client-cache-valkey op=valkey&server=uncached&connection=reuse
VARIANTS

status=0
while read -r variant query; do
    compose run --rm --no-deps --user "$(id -u):$(id -g)" --env VARIANT="$variant" --env QUERY="$query" \
        --env ITERATIONS="$iterations" bench-load < /dev/null || status=1
done < "$dir/variants.txt"

echo '== stale answers and failures'
compose run --rm --no-deps --user "$(id -u):$(id -g)" --entrypoint php bench-worker /srv/gm/tests/authz-bench/staleness.php >/dev/null || status=1

machine 'End' >> "$dir/machine.txt"
report="var/authz-bench/report-$(date -u +%Y%m%dT%H%M%SZ).md"
compose run --rm --no-deps --user "$(id -u):$(id -g)" --entrypoint php bench-worker /srv/gm/tests/authz-bench/report.php > "$report" || status=1
echo
cat "$report"
echo
echo "The report is in $report."
exit "$status"
