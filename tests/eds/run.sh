#!/bin/sh
# EDS integration test in Docker with the test keys of the NUC SDK.
#   tests/eds/run.sh <path to the unpacked "SDK 2.0" folder>
# The SDK (library and keys) is mounted read-only and never copied into the repository.
set -eu
[ $# -eq 1 ] || { echo "usage: $0 <path to SDK 2.0>" >&2; exit 2; }
sdk=$(cd "$1" && pwd -W 2>/dev/null || pwd)
root=$(cd "$(dirname "$0")/../.." && pwd -W 2>/dev/null || pwd)
export MSYS_NO_PATHCONV=1
DOCKER_BUILDKIT=1 docker build -q -t customs-eds-test -f "$root/tests/eds/Dockerfile" "$root" >/dev/null
docker run --rm -v "$root:/app:ro" -v "$sdk:/sdk:ro" customs-eds-test php /app/tests/eds/integration.php /sdk
