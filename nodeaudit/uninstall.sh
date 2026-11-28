#!/usr/bin/env bash
set -euo pipefail
export PATH=/usr/sbin:/usr/bin:/sbin:/bin LC_ALL=C

src=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)
lib_dir=/usr/local/lib/xboard-traffic-audit
unit_dir=/etc/systemd/system
prefix=xboard-traffic-audit
marker='# Managed by Xboard traffic-audit'
dropin=90-xboard-traffic-audit.conf

dry_run=0
while (($#)); do
    case "$1" in
        --dry-run) dry_run=1 ;;
        -h|--help) printf 'Usage: %s [--dry-run]\n' "$0"; exit 0 ;;
        *) printf 'traffic-audit uninstall: unknown option %s\n' "$1" >&2; exit 1 ;;
    esac
    shift
done
if ((dry_run)); then
    printf '%s\n' 'Would stop and remove the audit services/timers, owned drop-ins and private nft table.'
    printf '%s\n' 'Would retain /etc/xboard-traffic-audit, /var/lib/xboard-traffic-audit and the service accounts.'
    exit 0
fi
[[ $(uname -s) == Linux && $EUID == 0 ]] || { printf '%s\n' 'Run as root on the Linux host.' >&2; exit 1; }

managed() {
    local first
    [[ ! -L $1 && -f $1 ]] && IFS= read -r first < "$1" && [[ $first == "$marker" ]]
}

for role in sample push; do
    timer=$prefix-$role.timer
    if managed "$unit_dir/$timer"; then
        systemctl disable --now "$timer"
    fi
done
for role in sample push; do
    service=$prefix-$role.service
    if managed "$unit_dir/$service"; then
        systemctl stop "$service"
    fi
done

script=$lib_dir/traffic-audit.py
[[ -f $script ]] || script=$src/traffic-audit.py
rc=0
if ! /usr/bin/python3 -I "$script" nft-remove; then
    printf '%s\n' 'Could not remove the owned audit nft table; check the error and rerun.' >&2
    rc=1
fi
for role in sample push; do
    for type in timer service; do
        file=$unit_dir/$prefix-$role.$type
        if managed "$file"; then rm -f -- "$file"; fi
    done
done
for file in "$unit_dir"/*.service.d/"$dropin"; do
    managed "$file" || continue
    dir=${file%/*}
    [[ ! -L $dir ]] || continue
    rm -f -- "$file"
    rmdir -- "$dir" 2>/dev/null || true
done
systemctl daemon-reload
if ((rc == 0)); then
    rm -f -- "$lib_dir/traffic-audit.py"
    rmdir -- "$lib_dir" 2>/dev/null || true
fi
printf '%s\n' 'Configuration, token, local buffer and service accounts retained; no proxy was restarted.'
exit "$rc"
