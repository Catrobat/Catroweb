#!/usr/bin/env bash
# Exercise pin selection offline, stopping at the first Gradle invocation.
set -euo pipefail
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
mkdir -p "$tmp/scripts" "$tmp/build/catroid"
cp "$(dirname "$0")/prepare.sh" "$tmp/scripts/"
cd "$tmp/build/catroid"
git init -q
git config user.name Test
git config user.email test@example.invalid
git config commit.gpgsign false
git commit -qm pinned --allow-empty
pin=$(git rev-parse HEAD)
git commit -qm current --allow-empty
git remote add origin .
cat > gradlew <<'STUB'
#!/usr/bin/env bash
git rev-parse HEAD > built-revision
exit 42
STUB
chmod +x gradlew

if CATROID_COMMIT=missing bash ../../scripts/prepare.sh 2>/dev/null; then
  echo 'Expected a missing pin to fail' >&2
  exit 1
fi
if [[ -f built-revision ]]; then
  echo 'Gradle started after a failed fetch' >&2
  exit 1
fi

status=0
CATROID_COMMIT="$pin" bash ../../scripts/prepare.sh || status=$?
[[ $status == 42 && $(cat built-revision) == "$pin" ]]
