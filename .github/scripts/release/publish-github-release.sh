#!/usr/bin/env bash
set -euo pipefail

repo=(--repo "$GITHUB_REPOSITORY")
archive="integrations/wordpress/dist/rkmail-wordpress-$VERSION.zip"
tag_ref="refs/tags/$TAG"
tag_commit="$(git ls-remote --tags origin "$tag_ref" "${tag_ref}^{}" | awk 'END { print $1 }')"

if [[ -n "$tag_commit" && "$tag_commit" != "$RELEASE_COMMIT" ]]; then
  echo "::error::$TAG already points to a different commit."
  exit 1
fi

view_release() {
  gh release view "$TAG" "${repo[@]}" --json author,isDraft,isPrerelease,targetCommitish,url
}

if ! release="$(view_release 2>&1)"; then
  if [[ "$release" != "release not found" ]]; then
    echo "::error::Could not determine whether $TAG already has a GitHub release."
    exit 1
  fi
  gh release create "$TAG" "${repo[@]}" --draft --target "$RELEASE_COMMIT" \
    --title "$TAG" --generate-notes --prerelease="$PRERELEASE"
  release="$(view_release)"
fi

if ! jq -e --argjson prerelease "$PRERELEASE" '.isPrerelease == $prerelease' <<< "$release" > /dev/null; then
  echo "::error::The GitHub release channel does not match $TAG."
  exit 1
fi

if jq -e '.isDraft == false' <<< "$release" > /dev/null; then
  if [[ "$tag_commit" != "$RELEASE_COMMIT" ]]; then
    echo "::error::The published release is missing the verified tag."
    exit 1
  fi
  jq -r '.url' <<< "$release"
  exit 0
fi

if ! jq -e --arg commit "$RELEASE_COMMIT" '
  .author.login == "github-actions[bot]" and .targetCommitish == $commit
' <<< "$release" > /dev/null; then
  echo "::error::An existing draft for $TAG is not managed by this workflow or targets a different commit."
  exit 1
fi

# A retry can replace assets in this workflow's own unpublished draft.
gh release upload "$TAG" "$archive" "$archive.sha256" "${repo[@]}" --clobber
if [[ -z "$tag_commit" ]]; then
  gh api --silent --method POST "repos/$GITHUB_REPOSITORY/git/refs" -f "ref=$tag_ref" -f "sha=$RELEASE_COMMIT"
fi
gh release edit "$TAG" "${repo[@]}" --draft=false
