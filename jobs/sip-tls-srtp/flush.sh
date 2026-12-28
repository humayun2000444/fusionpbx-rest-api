# sourced by install.sh and rollback.sh: FusionPBX keeps the dial setting per
# domain and per extension in files that never expire. FreeSWITCH asks again
# when they are gone. Twice, for a call that was reading the old one just now.
flush_dial_cache() {
    local dir i n=0
    dir=${CACHE_DIR:-$(awk -F' *= *' '$1 == "cache.location" { print $2 }' /etc/fusionpbx/config.conf 2>/dev/null || true)}
    dir=${dir:-/var/cache/fusionpbx}
    [ -d "$dir" ] || { echo "cache:    no $dir"; return 0; }
    n=$(find "$dir" -maxdepth 1 -type f -name 'directory.*' | wc -l)
    for i in 1 2; do
        find "$dir" -maxdepth 1 -type f -name 'setting.*.domain.dial_string.text' -delete
        find "$dir" -maxdepth 1 -type f -name 'directory.*' -delete
        [ "$i" = 2 ] || sleep 2
    done
    echo "cache:    $n cached extensions cleared, they are read again when needed"
}
