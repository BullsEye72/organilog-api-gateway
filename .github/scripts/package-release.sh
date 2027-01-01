#!/usr/bin/env bash
set -euo pipefail

# Package committed application inputs only, never files from a local installation.
version="${1:-dev}"
if [[ "$version" != dev && ! "$version" =~ ^v[0-9]+\.[0-9]+\.[0-9]+$ ]]; then
    echo 'Usage: bash .github/scripts/package-release.sh [dev|vMAJOR.MINOR.PATCH]' >&2
    exit 1
fi

cd "$(git rev-parse --show-toplevel)"
mkdir -p dist
archive="organilog-${version}.zip"
git archive --format=zip --prefix=organilog/ --output="dist/$archive" HEAD -- \
    .htaccess config.example.php \
    src public data \
    bin/setup.php bin/keygen.php bin/router.php \
    deploy/nginx.conf \
    README.md README.fr.md docs LICENSE NOTICE SECURITY.md CODE_OF_CONDUCT.md CONTRIBUTING.md

commit=$(git rev-parse --verify HEAD)
signature=''
if [[ "$version" != dev ]]; then
    tag="refs/tags/$version"
    [[ "$(git rev-parse --verify "$tag^{commit}")" == "$commit" ]] || { echo 'Release tag must point to HEAD.' >&2; exit 1; }
    signature=$(git for-each-ref --format='%(contents)' "$tag" | sed -n 's/^Organilog-Manifest-Signature: //p')
    [[ "$signature" =~ ^[A-Za-z0-9+/]{86}==$ ]] || { echo 'Missing or invalid release signature.' >&2; exit 1; }
fi
php .github/scripts/release-manifest.php "dist/$archive" "$version" dist/organilog-updates.json "$commit" "$signature"
unzip -t "dist/$archive"
test "$(unzip -p "dist/$archive" organilog/data/VERSION)" = "$version"
(
    cd dist
    sha256sum "$archive" > "$archive.sha256"
)
