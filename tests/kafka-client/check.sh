#!/bin/sh
set -eu

for client in direct koco; do
    echo "== $client =="
    php produce.php "$client" missing
    status=0
    php produce.php "$client" crash > /tmp/reports || status=$?
    cat /tmp/reports
    [ "$status" -eq 137 ]
    [ "$(grep '^confirmed ' /tmp/reports)" = 'confirmed first' ]
    grep -q '^delivery second error=0 partition=0 offset=1$' /tmp/reports
    php produce.php "$client" term
    php consume.php "$client" term
    php consume.php "$client" restart
done
