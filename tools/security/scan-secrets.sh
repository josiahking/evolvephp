#!/usr/bin/env bash
set -euo pipefail

# Exit codes: 0 clean, 10 finding, 20 missing scanner, 21 invalid scanner,
# 30 scanner failure, 31 timeout, 40 incomplete coverage.
umask 077
expected_sha=551f6fc83ea457d62a0d98237cbad105af8d557003051f41f3e7ca7b3f2470eb
mode= archive= repo= base= head=
while (($#)); do
    case "$1" in
        --mode|--archive|--repo|--base|--head)
            (($# >= 2)) || { printf 'secret-scan status=incomplete\n'; exit 40; }
            case "$1" in
                --mode) mode=$2 ;;
                --archive) archive=$2 ;;
                --repo) repo=$2 ;;
                --base) base=$2 ;;
                --head) head=$2 ;;
            esac
            shift 2 ;;
        *) printf 'secret-scan status=incomplete\n'; exit 40 ;;
    esac
done

case "$mode" in pr|protected|scheduled|candidate) ;; *) printf 'secret-scan status=incomplete\n'; exit 40 ;; esac
[[ -n $repo && -d $repo ]] || { printf 'secret-scan status=incomplete\n'; exit 40; }
repo=$(cd "$repo" && pwd -P) || { printf 'secret-scan status=incomplete\n'; exit 40; }
git -C "$repo" rev-parse --is-inside-work-tree >/dev/null 2>&1 || { printf 'secret-scan status=incomplete\n'; exit 40; }
[[ -n $archive && -f $archive ]] || { printf 'secret-scan status=missing-scanner\n'; exit 20; }
actual_sha=$(sha256sum -- "$archive" 2>/dev/null | cut -d ' ' -f 1) || { printf 'secret-scan status=invalid-scanner\n'; exit 21; }
[[ $actual_sha == "$expected_sha" ]] || { printf 'secret-scan status=invalid-scanner\n'; exit 21; }

tmp=$(mktemp -d) || { printf 'secret-scan status=execution-error\n'; exit 30; }
trap 'rm -rf -- "$tmp"' EXIT
tar -xzf "$archive" -C "$tmp" gitleaks >/dev/null 2>&1 || { printf 'secret-scan status=invalid-scanner\n'; exit 21; }
scanner="$tmp/gitleaks"
[[ -x $scanner ]] || chmod 700 "$scanner" 2>/dev/null || { printf 'secret-scan status=invalid-scanner\n'; exit 21; }
version=$("$scanner" version 2>/dev/null) || { printf 'secret-scan status=invalid-scanner\n'; exit 21; }
[[ $version == 8.30.1 ]] || { printf 'secret-scan status=invalid-scanner\n'; exit 21; }
printf '[extend]\nuseDefault = true\n' > "$tmp/config.toml"
: > "$tmp/ignore"

fail_coverage() { printf 'secret-scan status=incomplete\n'; exit 40; }
commit_exists() {
    [[ $1 =~ ^[0-9a-f]{40}$ ]] && git -C "$repo" cat-file -e "$1^{commit}" >/dev/null 2>&1
}
scan() {
    local scan_kind=$1 target=$2 label=$3 rc=0 count
    local report="$tmp/$label.json" log="$tmp/$label.log"
    local common=(--config "$tmp/config.toml" --gitleaks-ignore-path "$tmp/ignore"
        --ignore-gitleaks-allow --redact=100 --no-banner --log-level error
        --report-format json --report-path "$report" --exit-code 42 --timeout 100)
    if [[ $scan_kind == git ]]; then
        env -u GITLEAKS_CONFIG -u GITLEAKS_CONFIG_TOML timeout 110s "$scanner" "${common[@]}" git --log-opts="$target" "$repo" > "$log" 2>&1 || rc=$?
    else
        env -u GITLEAKS_CONFIG -u GITLEAKS_CONFIG_TOML timeout 110s "$scanner" "${common[@]}" dir "$target" > "$log" 2>&1 || rc=$?
    fi
    case $rc in
        0) printf 'secret-scan scope=%s status=clean findings=0\n' "$label" ;;
        42)
            count=$(python3 -c 'import json,sys; data=json.load(open(sys.argv[1])); assert isinstance(data,list); print(len(data))' "$report" 2>/dev/null) || { printf 'secret-scan status=execution-error\n'; exit 30; }
            [[ $count =~ ^[1-9][0-9]*$ ]] || { printf 'secret-scan status=execution-error\n'; exit 30; }
            printf 'secret-scan scope=%s status=finding findings=%s\n' "$label" "$count"
            exit 10 ;;
        124|137) printf 'secret-scan status=timeout\n'; exit 31 ;;
        *) printf 'secret-scan status=execution-error\n'; exit 30 ;;
    esac
}

if [[ $mode == pr ]]; then
    commit_exists "$base" && commit_exists "$head" || fail_coverage
    [[ $(git -C "$repo" rev-parse --is-shallow-repository 2>/dev/null) == false ]] || fail_coverage
    merge_base=$(git -C "$repo" merge-base "$base" "$head" 2>/dev/null) || fail_coverage
    [[ $merge_base != "$head" ]] || fail_coverage
    [[ $(git -C "$repo" rev-list --count "$merge_base..$head" 2>/dev/null) -gt 0 ]] || fail_coverage
    git -C "$repo" log --format= --patch --diff-merges=first-parent "$merge_base..$head" >/dev/null 2>&1 || fail_coverage
    git -C "$repo" log --format= --numstat --diff-merges=first-parent "$merge_base..$head" > "$tmp/numstat" 2>/dev/null || fail_coverage
    grep -q $'^-\t-\t' "$tmp/numstat" && fail_coverage
    scan git "--diff-merges=first-parent $merge_base..$head" introduced-history
    exit 0
fi

head_commit=$(git -C "$repo" rev-parse HEAD 2>/dev/null) || fail_coverage
commit_exists "$head_commit" || fail_coverage
mkdir -p "$tmp/snapshot"
git -C "$repo" ls-tree -rz --full-tree "$head_commit" > "$tmp/manifest" 2>/dev/null || fail_coverage
: > "$tmp/manifest-paths"
entry_count=0
safe_path() {
    local rest=$1 part
    [[ -n $rest && $rest != /* && $rest != *\\* ]] || return 1
    while :; do
        part=${rest%%/*}
        [[ -n $part && $part != . && $part != .. ]] || return 1
        [[ $rest == */* ]] || break
        rest=${rest#*/}
    done
}
safe_parents() {
    local root=$1 path=$2 part current=$1 rest=$2
    while [[ $rest == */* ]]; do
        part=${rest%%/*}
        current="$current/$part"
        [[ ! -L $current ]] || return 1
        rest=${rest#*/}
    done
}
while IFS= read -r -d '' entry; do
    [[ $entry == *$'\t'* ]] || fail_coverage
    header=${entry%%$'\t'*}
    path=${entry#*$'\t'}
    [[ $header =~ ^(100644|100755)[[:space:]]blob[[:space:]]([0-9a-f]{40})$ ]] || fail_coverage
    oid=${BASH_REMATCH[2]}
    safe_path "$path" && safe_parents "$tmp/snapshot" "$path" || fail_coverage
    destination="$tmp/snapshot/$path"
    [[ ! -e $destination && ! -L $destination ]] || fail_coverage
    mkdir -p -- "$(dirname "$destination")" || fail_coverage
    git -C "$repo" cat-file blob "$oid" > "$destination" 2>/dev/null || fail_coverage
    [[ $(git hash-object --no-filters -- "$destination" 2>/dev/null) == "$oid" ]] || fail_coverage
    printf '%s\0' "$path" >> "$tmp/manifest-paths"
    entry_count=$((entry_count + 1))
done < "$tmp/manifest"
[[ $entry_count -gt 0 ]] || fail_coverage
find "$tmp/snapshot" -type f -printf '%P\0' > "$tmp/snapshot-paths" || fail_coverage
sort -z "$tmp/manifest-paths" > "$tmp/manifest-sorted" || fail_coverage
sort -z "$tmp/snapshot-paths" > "$tmp/snapshot-sorted" || fail_coverage
cmp -s "$tmp/manifest-sorted" "$tmp/snapshot-sorted" || fail_coverage

if [[ $mode == candidate ]]; then
    git -C "$repo" status --porcelain=v1 -uall -z > "$tmp/status" 2>/dev/null || fail_coverage
    while IFS= read -r -d '' status_entry; do
        [[ ${status_entry:0:3} == ' M ' || ${status_entry:0:3} == '?? ' ]] || fail_coverage
        changed_path=${status_entry:3}
        case "$changed_path" in
            DEVELOPMENT.md|.github/workflows/security.yml|tools/security/scan-secrets.sh|tools/security/test-secret-scan.sh|tests/Documentation/EvolvePhp2SecretScanningPolicyTest.php) ;;
            *) fail_coverage ;;
        esac
    done < "$tmp/status"
    for path in DEVELOPMENT.md .github/workflows/security.yml tools/security/scan-secrets.sh tools/security/test-secret-scan.sh tests/Documentation/EvolvePhp2SecretScanningPolicyTest.php; do
        safe_parents "$repo" "$path" && safe_parents "$tmp/snapshot" "$path" || fail_coverage
        [[ -f "$repo/$path" && ! -L "$repo/$path" ]] || fail_coverage
        mkdir -p "$tmp/snapshot/$(dirname "$path")"
        cp -- "$repo/$path" "$tmp/snapshot/$path" || fail_coverage
    done
fi

python3 - "$tmp/snapshot" <<'PY' || fail_coverage
import os
import sys

for root, directories, files in os.walk(sys.argv[1]):
    for name in files:
        with open(os.path.join(root, name), 'rb') as handle:
            content = handle.read()
        if b'\0' in content:
            sys.exit(1)
PY

scan dir "$tmp/snapshot" tracked-content
if [[ $mode == scheduled ]]; then
    [[ $(git -C "$repo" rev-parse --is-shallow-repository 2>/dev/null) == false ]] || fail_coverage
    git -C "$repo" log --format= --patch --diff-merges=first-parent HEAD >/dev/null 2>&1 || fail_coverage
    git -C "$repo" log --format= --numstat --diff-merges=first-parent HEAD > "$tmp/numstat" 2>/dev/null || fail_coverage
    grep -q $'^-\t-\t' "$tmp/numstat" && fail_coverage
    scan git '--diff-merges=first-parent HEAD' reachable-history
fi
