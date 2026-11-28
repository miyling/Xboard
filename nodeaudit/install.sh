#!/usr/bin/env bash
set -euo pipefail
export PATH=/usr/sbin:/usr/bin:/sbin:/bin LC_ALL=C
umask 077

src=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)
config_dir=/etc/xboard-traffic-audit
lib_dir=/usr/local/lib/xboard-traffic-audit
state_dir=/var/lib/xboard-traffic-audit
unit_dir=/etc/systemd/system
prefix=xboard-traffic-audit
marker='# Managed by Xboard traffic-audit'
dropin=90-xboard-traffic-audit.conf
config=$config_dir/config.json
token=$config_dir/panel.token
dry_run=0

fail() { printf 'traffic-audit install: %s\n' "$*" >&2; exit 1; }
usage() { printf 'Usage: %s [--config FILE] [--token-file FILE] [--dry-run]\n' "$0"; }
while (($#)); do
    case "$1" in
        --config) (($# >= 2)) || fail "$1 requires a filename"; config=$2; shift ;;
        --token-file) (($# >= 2)) || fail "$1 requires a filename"; token=$2; shift ;;
        --dry-run) dry_run=1 ;;
        -h|--help) usage; exit 0 ;;
        *) usage >&2; fail "unknown option $1" ;;
    esac
    shift
done

[[ $(uname -s) == Linux && $EUID == 0 ]] || fail 'run as root on the Linux host'
[[ -f $config ]] || fail 'supply --config FILE (see config.example.json)'
[[ -f $token ]] || fail 'supply --token-file FILE (mode 0600, per-machine token only)'
[[ -x /usr/bin/python3 ]] || fail '/usr/bin/python3 is required'
/usr/bin/python3 -I -c 'import fcntl, sqlite3, ssl, sys; sys.exit(sys.version_info < (3, 9))' \
    || fail 'Python >= 3.9 with SQLite and TLS support is required'
command -v systemctl >/dev/null || fail 'systemd is required'
command -v nft >/dev/null || fail 'nftables is required'
version=$(systemctl --version)
read -r _ major _ <<< "$version"
[[ $major =~ ^[0-9]+$ && $major -ge 247 ]] || fail 'systemd >= 247 is required for LoadCredential'

managed() {
    local first
    [[ ! -L $1 && -f $1 ]] && IFS= read -r first < "$1" && [[ $first == "$marker" ]]
}
check_target() {
    if [[ -e $1 || -L $1 ]]; then
        managed "$1" || fail "will not replace unmanaged file $1"
    fi
}
units=("$prefix-sample.service" "$prefix-sample.timer" "$prefix-push.service" "$prefix-push.timer")
for dir in "$config_dir" "$lib_dir" "$state_dir"; do
    [[ ! -L $dir ]] || fail "refusing symlink at $dir"
done
for unit in "${units[@]}"; do
    managed "$src/$unit" || fail "missing or unrecognized packaged unit $unit"
    check_target "$unit_dir/$unit"
done

script=$src/traffic-audit.py
/usr/bin/python3 -I "$script" preflight --config "$config" --token-file "$token"
accounting=$(/usr/bin/python3 -I "$script" accounting-units --config "$config")
while IFS= read -r unit; do
    [[ -n $unit ]] || continue
    dir=$unit_dir/$unit.d
    [[ ! -L $dir ]] || fail "refusing symlink at $dir"
    check_target "$dir/$dropin"
done <<< "$accounting"
if ((dry_run)); then
    printf 'Would install the two audit services/timers and check the private inet table.\n'
    printf 'Would enable IPAccounting for:\n%s\n' "${accounting:-  (no matching systemd services)}"
    printf 'No files, services or firewall rules changed; no requests sent.\n'
    exit 0
fi

# 两个 UID 只共享 SQLite 状态，均不可写入采集脚本或配置。
getent group xboard-audit >/dev/null || groupadd --system xboard-audit
nologin=$(command -v nologin) || fail 'nologin is required'
for user in xboard-audit-sample xboard-audit-push; do
    if ! getent passwd "$user" >/dev/null; then
        useradd --system --gid xboard-audit --home-dir /nonexistent --shell "$nologin" --no-create-home "$user"
    fi
    entry=$(getent passwd "$user")
    [[ $(id -u "$user") != 0 && $(id -gn "$user") == xboard-audit && ${entry##*:} == "$nologin" ]] \
        || fail "existing account $user does not match the service account configuration"
done
[[ $(id -u xboard-audit-sample) != "$(id -u xboard-audit-push)" ]] || fail 'service accounts must have distinct UIDs'
install -d -o root -g root -m 0755 "$config_dir" "$lib_dir"
install -d -o root -g xboard-audit -m 2770 "$state_dir"

replace_file() {
    local tmp
    tmp=$(mktemp "${2}.XXXXXX")
    if ! install -o root -g root -m "$3" -- "$1" "$tmp" || ! mv -fT -- "$tmp" "$2"; then
        rm -f -- "$tmp"
        fail "could not write $2"
    fi
}
replace_file "$config" "$config_dir/config.json" 0644
replace_file "$token" "$config_dir/panel.token" 0600
replace_file "$script" "$lib_dir/traffic-audit.py" 0755
for unit in "${units[@]}"; do
    replace_file "$src/$unit" "$unit_dir/$unit" 0644
done

# 只移除带有管理标记的过期 drop-in，不修改管理员自建文件。
for file in "$unit_dir"/*.service.d/"$dropin"; do
    managed "$file" || continue
    dir=${file%/*}
    [[ ! -L $dir ]] || continue
    unit=${dir##*/}
    unit=${unit%.d}
    if [[ $'\n'"$accounting"$'\n' != *$'\n'"$unit"$'\n'* ]]; then
        rm -f -- "$file"
        rmdir -- "$dir" 2>/dev/null || true
    fi
done
accounting_file=$(mktemp)
trap 'rm -f -- "$accounting_file"' EXIT
printf '%s\n[Service]\nIPAccounting=yes\n' "$marker" > "$accounting_file"
while IFS= read -r unit; do
    [[ -n $unit ]] || continue
    dir=$unit_dir/$unit.d
    mkdir -p -- "$dir"
    replace_file "$accounting_file" "$dir/$dropin" 0644
done <<< "$accounting"

systemctl daemon-reload
systemctl enable --now "$prefix-sample.timer" "$prefix-push.timer"
printf '%s\n' 'Xboard traffic-audit timers enabled. No proxy service was restarted.'
printf '%s\n' 'If IPAccounting is not active for a running proxy, apply it at the next maintenance restart.'
