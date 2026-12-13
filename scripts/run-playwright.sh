#!/usr/bin/env bash
#
# Run Playwright tests via Microsoft's official Playwright Docker image.
#
# Why: running against the official image (an Ubuntu Noble base with all
# browsers and their dependencies) avoids host operating systems that
# `npx playwright install chromium` does not support yet, and needs no sudo.
#
# The container gets:
#   - --network=host  -> reaches the application under test as if the
#                        tests ran on the host itself.
#   - --ipc=host      -> prevents Chromium's /dev/shm OOM on small
#                        shared-memory partitions.
#   - The project mounted on /work, working dir = /work, so the image
#                        reads the project's node_modules and test files
#                        and writes `test-results/` back to the host.
#   - EF_BASE_URL, the URL of the application under test. The tests read
#                        it through `baseURL: process.env.EF_BASE_URL` in
#                        playwright.config.mjs.
#
# Usage (EF_BASE_URL is required):
#   EF_BASE_URL=http://127.0.0.1:8000 ./scripts/run-playwright.sh
#       -> runs all specs (config.testMatch)
#   EF_BASE_URL=http://127.0.0.1:8000 ./scripts/run-playwright.sh tests/Playwright/scenario-map-isolation.spec.mjs
#       -> runs only that spec
#   EF_BASE_URL=http://127.0.0.1:8000 ./scripts/run-playwright.sh --reporter=list tests/Playwright/...
#       -> extra Playwright flags are passed through unchanged
#
# Requires the Playwright image to be pulled once:
#   docker pull mcr.microsoft.com/playwright:v1.59.1-noble
# The version matches @playwright/test in package.json (^1.59.1).

set -euo pipefail

PROJECT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PLAYWRIGHT_IMAGE="mcr.microsoft.com/playwright:v1.59.1-noble"

if [[ -z "${EF_BASE_URL:-}" ]]; then
    cat >&2 <<'MSG'
Error: EF_BASE_URL is not set.

Set it to the URL of the application under test, for example:

    EF_BASE_URL=http://127.0.0.1:8000 ./scripts/run-playwright.sh

The container runs with --network=host, so the URL must be reachable
from the host's network.
MSG
    exit 1
fi
BASE_URL="${EF_BASE_URL}"

cd "${PROJECT_DIR}"

# Draft database cleanup happens per test through an HTTP endpoint
# (POST /_test/reset-draft, only in the local/testing environment). The
# Playwright container reaches that endpoint through --network=host, so
# no pre-flight Sail call is needed here.

# --user $(id -u):$(id -g) makes sure artifacts (screenshots, traces,
# reports) are written as the host user, not as root.
docker run --rm \
    --network=host \
    --ipc=host \
    --user "$(id -u):$(id -g)" \
    -v "${PROJECT_DIR}:/work" \
    -w /work \
    -e "EF_BASE_URL=${BASE_URL}" \
    -e "HOME=/tmp" \
    "${PLAYWRIGHT_IMAGE}" \
    npx playwright test --workers=1 "$@"
