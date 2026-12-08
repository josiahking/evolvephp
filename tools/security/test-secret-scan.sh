#!/usr/bin/env bash
set -euo pipefail

umask 077
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd -P)
runner="$root/tools/security/scan-secrets.sh"
archive=${1:?Usage: test-secret-scan.sh VERIFIED_GITLEAKS_ARCHIVE}
tmp=$(mktemp -d)
trap 'rm -rf -- "$tmp"' EXIT
mkdir -p "$tmp/runner-tmp" "$tmp/repo"
export TMPDIR="$tmp/runner-tmp"
repo="$tmp/repo"
git -C "$repo" init -q
git -C "$repo" config user.name 'Synthetic Test'
git -C "$repo" config user.email 'synthetic@example.invalid'
printf 'ordinary fixture\n' > "$repo/sample.txt"
git -C "$repo" add sample.txt
git -C "$repo" commit -qm 'safe fixture'
base=$(git -C "$repo" rev-parse HEAD)
fake_secret=$(printf 'ghp_%s%s' 'A1b2C3d4E5f6G7h8I9j0' 'K1l2M3n4O5p6Q7r8')

run_case() {
    local expected=$1 name=$2
    shift 2
    local actual=0
    bash "$runner" --archive "$archive" --repo "$repo" "$@" > "$tmp/output" 2>&1 || actual=$?
    if [[ $actual -ne $expected ]]; then
        printf 'FAIL %s: expected status %s, got %s\n' "$name" "$expected" "$actual"
        exit 1
    fi
    if grep -Fq "$fake_secret" "$tmp/output"; then
        printf 'FAIL %s: sensitive value reached console output\n' "$name"
        exit 1
    fi
    if find "$TMPDIR" -mindepth 1 -print -quit | grep -q .; then
        printf 'FAIL %s: temporary scanner files remained\n' "$name"
        exit 1
    fi
    printf 'PASS %s (status %s)\n' "$name" "$actual"
}

run_case 0 safe-tracked-content --mode protected
printf 'github_token=%s\n' "$fake_secret" > "$repo/sample.txt"
git -C "$repo" add sample.txt
git -C "$repo" commit -qm 'synthetic introduction'
introduced=$(git -C "$repo" rev-parse HEAD)
run_case 10 synthetic-finding --mode protected
printf 'ordinary fixture\n' > "$repo/sample.txt"
git -C "$repo" add sample.txt
git -C "$repo" commit -qm 'synthetic removal'
removed=$(git -C "$repo" rev-parse HEAD)
run_case 10 introduced-then-removed --mode pr --base "$base" --head "$removed"
run_case 0 safe-current-after-removal --mode protected
run_case 10 scheduled-reachable-history --mode scheduled
run_case 20 missing-scanner --mode protected --archive "$tmp/missing.tar.gz"
printf 'tampered archive\n' > "$tmp/bad.tar.gz"
run_case 21 invalid-artifact-checksum --mode protected --archive "$tmp/bad.tar.gz"
run_case 40 invalid-range --mode pr --base "$removed" --head "$base"
run_case 40 missing-history --mode pr --base 0000000000000000000000000000000000000000 --head "$removed"

main_repo=$repo
repo="$tmp/link-small"
mkdir -p "$repo"
git -C "$repo" init -q
git -C "$repo" config user.name 'Synthetic Test'
git -C "$repo" config user.email 'synthetic@example.invalid'
printf 'ordinary fixture\n' > "$repo/sample.txt"
ln -s "$tmp" "$repo/link"
git -C "$repo" add sample.txt link
git -C "$repo" commit -qm 'small symlink tree'
run_case 40 small-tracked-symlink --mode protected
repo=$main_repo

repo="$tmp/link-large"
mkdir -p "$repo"
git -C "$repo" init -q
git -C "$repo" config user.name 'Synthetic Test'
git -C "$repo" config user.email 'synthetic@example.invalid'
ln -s "$tmp" "$repo/000-link"
for number in $(seq 1 1400); do
    printf 'ordinary fixture\n' > "$repo/$(printf 'file-%04d.txt' "$number")"
done
git -C "$repo" add .
git -C "$repo" commit -qm 'large symlink tree'
run_case 40 large-tracked-symlink --mode protected
repo=$main_repo

repo="$tmp/export-repo"
mkdir -p "$repo"
git -C "$repo" init -q
git -C "$repo" config user.name 'Synthetic Test'
git -C "$repo" config user.email 'synthetic@example.invalid'
printf 'secret.txt export-ignore\n' > "$repo/.gitattributes"
printf 'github_token=%s\n' "$fake_secret" > "$repo/secret.txt"
git -C "$repo" add .gitattributes secret.txt
git -C "$repo" commit -qm 'export attribute fixture'
run_case 10 export-ignored-tracked-blob --mode protected
missing_blob=$(git -C "$repo" rev-parse HEAD:secret.txt)
rm -- "$repo/.git/objects/${missing_blob:0:2}/${missing_blob:2}"
run_case 40 missing-tracked-blob --mode protected
repo=$main_repo

repo="$tmp/gitlink-repo"
mkdir -p "$repo"
git -C "$repo" init -q
git -C "$repo" config user.name 'Synthetic Test'
git -C "$repo" config user.email 'synthetic@example.invalid'
printf 'ordinary fixture\n' > "$repo/sample.txt"
git -C "$repo" add sample.txt
git -C "$repo" commit -qm 'gitlink base'
gitlink_target=$(git -C "$repo" rev-parse HEAD)
git -C "$repo" update-index --add --cacheinfo "160000,$gitlink_target,unsupported-entry"
git -C "$repo" commit -qm 'unsupported gitlink'
run_case 40 unsupported-tracked-entry --mode protected
repo=$main_repo

repo="$tmp/binary-repo"
mkdir -p "$repo"
git -C "$repo" init -q
git -C "$repo" config user.name 'Synthetic Test'
git -C "$repo" config user.email 'synthetic@example.invalid'
printf 'ordinary fixture\n' > "$repo/sample.txt"
git -C "$repo" add sample.txt
git -C "$repo" commit -qm 'binary base'
binary_base=$(git -C "$repo" rev-parse HEAD)
printf 'binary\0content\n' > "$repo/sample.txt"
git -C "$repo" commit -qam 'binary change'
binary_head=$(git -C "$repo" rev-parse HEAD)
run_case 40 binary-history-coverage --mode pr --base "$binary_base" --head "$binary_head"
run_case 40 binary-tracked-content --mode protected
grep -Fq 'unsupported-binary' "$tmp/output" || { printf 'FAIL binary inventory missing\n'; exit 1; }
printf 'ordinary fixture\n' > "$repo/sample.txt"
git -C "$repo" commit -qam 'remove current binary'
printf 'github_token=%s\n' "$fake_secret" > "$repo/history-secret.txt"
git -C "$repo" add history-secret.txt
git -C "$repo" commit -qm 'text secret after binary history'
binary_with_secret=$(git -C "$repo" rev-parse HEAD)
run_case 10 text-finding-with-binary-history --mode pr --base "$binary_base" --head "$binary_with_secret"
run_case 10 scheduled-text-finding-with-binary-history --mode scheduled
repo=$main_repo

for path in DEVELOPMENT.md website/docs/next/packages/redis.md .github/workflows/redis-compatibility.yml tests/Documentation/EvolvePhp2RedisCompatibilitySecurityPolicyTest.php tools/security/scan-secrets.sh tools/security/test-secret-scan.sh tests/Documentation/EvolvePhp2SecretScanningPolicyTest.php; do
    mkdir -p "$repo/$(dirname "$path")"
    cp -- "$root/$path" "$repo/$path"
done
run_case 0 authorized-seven-path-overlay --mode candidate
printf 'ordinary fixture\n' > "$repo/unexpected.txt"
run_case 40 unexpected-candidate-path --mode candidate
rm -- "$repo/unexpected.txt"
mkdir -p "$repo/.github/workflows"
printf 'ordinary fixture\n' > "$repo/.github/workflows/security.yml"
run_case 40 unexpected-security-workflow --mode candidate
rm -- "$repo/.github/workflows/security.yml"
printf 'binary\0fixture\n' > "$repo/website/docs/next/packages/redis.md"
run_case 40 unreviewed-binary-documentation --mode candidate
cp -- "$root/website/docs/next/packages/redis.md" "$repo/website/docs/next/packages/redis.md"
printf 'binary\0fixture\n' > "$repo/tools/security/test-secret-scan.sh"
run_case 40 unreviewed-binary-candidate --mode candidate
printf '\211PNG\r\n\032\nopaque' > "$repo/tools/security/test-secret-scan.sh"
run_case 40 unreviewed-signature-binary-candidate --mode candidate
cp -- "$root/tools/security/test-secret-scan.sh" "$repo/tools/security/test-secret-scan.sh"

repo="$tmp/merge-repo"
mkdir -p "$repo"
git -C "$repo" init -q
git -C "$repo" config user.name 'Synthetic Test'
git -C "$repo" config user.email 'synthetic@example.invalid'
printf 'initial\n' > "$repo/sample.txt"
git -C "$repo" add sample.txt
git -C "$repo" commit -qm 'merge base'
base_branch=$(git -C "$repo" branch --show-current)
git -C "$repo" checkout -qb feature
printf 'feature side\n' > "$repo/sample.txt"
git -C "$repo" commit -qam 'feature side'
git -C "$repo" checkout -q "$base_branch"
printf 'main side\n' > "$repo/sample.txt"
git -C "$repo" commit -qam 'main side'
merge_base=$(git -C "$repo" rev-parse HEAD)
git -C "$repo" merge --no-ff feature >/dev/null 2>&1 || :
printf 'github_token=%s\n' "$fake_secret" > "$repo/sample.txt"
git -C "$repo" add sample.txt
git -C "$repo" commit -qm 'synthetic merge resolution'
merge_head=$(git -C "$repo" rev-parse HEAD)
run_case 10 merge-resolution-introduction --mode pr --base "$merge_base" --head "$merge_head"
repo=$main_repo

introduced_blob=$(git -C "$repo" rev-parse "$introduced:sample.txt")
rm -- "$repo/.git/objects/${introduced_blob:0:2}/${introduced_blob:2}"
run_case 40 damaged-history-cannot-pass --mode pr --base "$base" --head "$introduced"

mkdir -p "$tmp/bad-path"
cat > "$tmp/bad-path/timeout" <<'EOF'
#!/usr/bin/env bash
exit 19
EOF
chmod 700 "$tmp/bad-path/timeout"
PATH="$tmp/bad-path:$PATH" run_case 30 scanner-execution-error --mode protected
cat > "$tmp/bad-path/timeout" <<'EOF'
#!/usr/bin/env bash
exit 124
EOF
PATH="$tmp/bad-path:$PATH" run_case 31 scanner-timeout --mode protected

rm -rf -- "$tmp"
trap - EXIT
[[ ! -e $tmp ]] || { printf 'FAIL fixture cleanup\n'; exit 1; }
printf 'PASS fixture cleanup\n'
