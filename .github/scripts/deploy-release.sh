#!/usr/bin/env bash
#
# Deploy a release commit to one stack: fast-forward deploy/<stack> to it, then follow the
# cd.yml run that push starts and fail if the deploy fails. Used by release.yml.
#
#   deploy-release.sh <stack> <sha>
#
# Run it from a full checkout whose `origin` can push (release.yml checks out with
# _GITHUB_AUTH_TOKEN, so the push triggers cd.yml). GH_TOKEN reads the workflow runs.
#
# Never forces. If deploy/<stack> holds a commit the release does not contain, the push is
# refused and this fails: someone deployed something that is not on main, and that is for a
# person to resolve. If deploy/<stack> is already at the commit (a re-run), nothing is pushed
# and the deploy that commit already had is checked instead.

set -euo pipefail

STACK="${1:?stack (qa or production)}"
SHA="${2:?commit to deploy}"
BRANCH="deploy/${STACK}"
WORKFLOW="${DEPLOY_WORKFLOW:-cd.yml}"
# How long to wait for cd.yml to show up after the push, and between looks.
FIND_ATTEMPTS="${DEPLOY_FIND_ATTEMPTS:-30}"
FIND_INTERVAL="${DEPLOY_FIND_INTERVAL:-10}"

case "$STACK" in
  qa|production) ;;
  *) echo "::error::Unknown stack '${STACK}' (expected qa or production)."; exit 1 ;;
esac

git fetch --quiet origin "+refs/heads/${BRANCH}:refs/remotes/origin/${BRANCH}"
CURRENT="$(git rev-parse "refs/remotes/origin/${BRANCH}")"

if [[ "$CURRENT" == "$SHA" ]]; then
  echo "::notice::${BRANCH} is already at ${SHA}; checking the deploy it had."
elif git merge-base --is-ancestor "$CURRENT" "$SHA"; then
  echo "Moving ${BRANCH} from ${CURRENT} to ${SHA}."
  git push origin "${SHA}:refs/heads/${BRANCH}"
else
  echo "::error::${BRANCH} is at ${CURRENT}, which the release ${SHA} does not contain. Not deploying over it."
  echo "::error::Bring that commit into main (or reset the branch deliberately), then run the release workflow again."
  exit 1
fi

# The run cd.yml started for this commit on this branch. It can take a few seconds to appear.
RUN_ID=""
for ((attempt = 1; attempt <= FIND_ATTEMPTS; attempt++)); do
  RUN_ID="$(gh run list --workflow "$WORKFLOW" --branch "$BRANCH" --commit "$SHA" --limit 1 --json databaseId --jq '.[0].databaseId // empty')"
  [[ -n "$RUN_ID" ]] && break
  sleep "$FIND_INTERVAL"
done

if [[ -z "$RUN_ID" ]]; then
  echo "::error::No ${WORKFLOW} run appeared for ${SHA} on ${BRANCH}. Was the push made with a token that triggers workflows?"
  exit 1
fi

echo "Following ${WORKFLOW} run ${RUN_ID} on ${BRANCH}."
if ! gh run watch "$RUN_ID" --exit-status --interval 15 > /dev/null; then
  echo "::error::The deploy to ${STACK} failed: $(gh run view "$RUN_ID" --json url --jq .url)"
  exit 1
fi

{
  echo "### Deployed to ${STACK}"
  echo
  echo "- commit: \`${SHA}\`"
  echo "- run: $(gh run view "$RUN_ID" --json url --jq .url)"
} >> "${GITHUB_STEP_SUMMARY:-/dev/null}"
echo "::notice::Deployed ${SHA} to ${STACK}."
