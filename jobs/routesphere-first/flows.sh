#!/bin/bash
#
# What FreeSWITCH had on its list for a call, out of FusionPBX's table v_xml_cdr_flow. FusionPBX fills it on every server, also where it keeps no other details of a call.
# For the time in which RouteSphere only watches a domain (README.md, "Watching a domain").
#
#   flows.sh < ids > lists     one id of a leg in each line. Gives the id, a tab and the list, for every leg that has a call record
#
# Run it as root on the PBX. It only reads, and only by the call's id: a hundred at a time, each question for eight seconds at most.
# What comes out holds your customers' numbers: keep it in a file that nobody else can read, and delete it afterwards.
set -euo pipefail
export LC_ALL=C
cd /

CONF=/etc/fusionpbx/config.conf
value() { sed -n "s/^database\.0\.$1[[:space:]]*=[[:space:]]*//p" "$CONF" | head -1; }

# config.conf can name the port of pgbouncer, where the limit of eight seconds does not count. The database server's own port is needed here.
PGPORT=${PGPORT:-$(value port)}
[ "$PGPORT" != 6432 ] || PGPORT=5432
PGHOST=$(value host) PGUSER=$(value username) PGDATABASE=$(value name) PGPASSWORD=$(value password)
PGOPTIONS='-c default_transaction_read_only=on -c statement_timeout=8000'
export PGPORT PGHOST PGUSER PGDATABASE PGPASSWORD PGOPTIONS

while mapfile -t -n 100 ids && [ ${#ids[@]} -gt 0 ]; do
    wanted=
    for id in "${ids[@]}"; do
        [[ $id =~ ^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$ ]] || { echo "not an id: $id" >&2; exit 1; }
        wanted+=",'$id'"
    done
    psql -X -q -At -v ON_ERROR_STOP=1 -c "select xml_cdr_uuid || chr(9) || call_flow::text from v_xml_cdr_flow where xml_cdr_uuid in (${wanted:1})"
    sleep 0.2
done
