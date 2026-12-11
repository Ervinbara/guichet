#!/bin/sh
set -e

# Un seul service doit porter RUN_MIGRATIONS=1, sinon plusieurs conteneurs migreraient en même temps.
if [ "${RUN_MIGRATIONS:-0}" = "1" ]; then
    bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration
fi

exec "$@"
