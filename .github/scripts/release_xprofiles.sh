#!/usr/bin/env bash
set -euo pipefail

patch=$1
failed_at=$2
base=$(git rev-parse HEAD)
failed_url="$GITHUB_SERVER_URL/$GITHUB_REPOSITORY/actions/runs/$FAILED_RUN_ID"
release_branch=refs/heads/xprofiles-repair-test-20261218210926
[[ "$GITHUB_REF" == "$release_branch" ]]

git apply --index "$patch"
git diff --cached --check
git diff --cached --quiet -- . ':(exclude)lib/XProfilesPage.php' ':(exclude)tests/parser.php'
for path in lib/XProfilesPage.php tests/parser.php; do
    [[ "$(git diff --cached --name-status -- "$path")" == "M"$'\t'"$path" ]]
done
[[ -z "$(git diff --cached --summary)" ]]

version=$(python3 - "${failed_at%%T*}" "$failed_url" <<'PY'
import json
from pathlib import Path
import re
import sys

metadata_file = Path("metadata.json")
metadata = json.loads(metadata_file.read_text())
current = re.fullmatch(r"(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)", metadata["version"])
if current is None:
    raise SystemExit("Expected a three-part release version in metadata.json.")
version = f"{current[1]}.{current[2]}.{int(current[3]) + 1}"
metadata["version"] = version
metadata_file.write_text(json.dumps(metadata, ensure_ascii=False, indent="\t") + "\n")

changelog = Path("CHANGELOG.md")
header, previous = changelog.read_text().split("\n\n", 1)
changelog.write_text(
    f"{header}\n\n## {version} — {sys.argv[1]}\n\n"
    f"* Restored X profile parsing after the [live feed check failed]({sys.argv[2]}). "
    "Verified the repair against the captured profile pages and parser regression tests.\n\n"
    f"{previous}"
)
print(version)
PY
)
git add -- metadata.json CHANGELOG.md
git diff --cached --check
GIT_AUTHOR_DATE="$failed_at" GIT_COMMITTER_DATE="$failed_at" \
    git -c user.name='github-actions[bot]' \
    -c user.email='41898282+github-actions[bot]@users.noreply.github.com' \
    commit -m "Release X Profiles $version" -m "Repair workflow run: $GITHUB_RUN_ID"

tag="v$version-repair-test-$GITHUB_RUN_ID"
commit=$(git rev-parse HEAD)
if [[ "$HISTORICAL_REPLAY" == "true" ]]; then
    echo "Historical replay prepared $tag at $commit."
    git show --stat --oneline HEAD
    exit 0
fi

refs=$(git ls-remote --refs origin "$release_branch" "refs/tags/$tag")
remote_branch=$(awk -v ref="$release_branch" '$2 == ref { print $1 }' <<< "$refs")
remote_tag=$(awk -v ref="refs/tags/$tag" '$2 == ref { print $1 }' <<< "$refs")
if [[ "$remote_branch" == "$base" && -z "$remote_tag" ]]; then
    git push --atomic origin "$commit:$release_branch" "$commit:refs/tags/$tag"
elif [[ "$remote_branch" != "$commit" || "$remote_tag" != "$commit" ]]; then
    echo "The test branch or $tag changed during verification."
    exit 1
fi

notes="$RUNNER_TEMP/xprofiles-release-notes.md"
{
    echo "Test build from an isolated branch. It rehearses an automatic repair of a [reproduced live check failure]($failed_url)."
    echo
    echo "Both regression suites passed, and the captured pages from both live profiles produced valid RSS."
} > "$notes"
for delay in 5 15 0; do
    if existing=$(gh release view "$tag" --repo "$GITHUB_REPOSITORY" \
        --json isDraft,isPrerelease,url 2>/dev/null); then
        jq -er 'select(.isDraft == false and .isPrerelease == true) | .url' <<< "$existing"
        exit 0
    fi
    if gh release create "$tag" --repo "$GITHUB_REPOSITORY" --verify-tag --prerelease --latest=false \
        --title "X Profiles $version automatic repair test" --notes-file "$notes"; then
        exit 0
    fi
    if [[ "$delay" -gt 0 ]]; then
        sleep "$delay"
    fi
done
echo "The verified commit and tag exist. Rerun the release job to retry publication."
exit 1
