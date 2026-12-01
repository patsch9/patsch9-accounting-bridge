#!/usr/bin/env bash
# setup-php can succeed even when a tool download failed. Verify the pinned CLI.
set -euo pipefail
if command -v wp >/dev/null 2>&1 && [[ "$(wp --version 2>/dev/null)" == 'WP-CLI 2.12.0' ]]; then
  exit 0
fi
: "${RUNNER_TEMP:?This helper requires a GitHub Actions runner}"
: "${GITHUB_PATH:?This helper requires the Actions path file}"
cli_dir="$RUNNER_TEMP/p9-wp-cli"
cli_download="$(mktemp "$RUNNER_TEMP/p9-wp-cli.XXXXXX")"
trap 'rm -f "$cli_download"' EXIT
curl --fail --location --retry 3 --retry-all-errors --connect-timeout 15 --max-time 120 \
  https://github.com/wp-cli/wp-cli/releases/download/v2.12.0/wp-cli-2.12.0.phar \
  --output "$cli_download"
printf '%s  %s\n' ce34ddd838f7351d6759068d09793f26755463b4a4610a5a5c0a97b68220d85c "$cli_download" | sha256sum --check --status
mkdir -p "$cli_dir"
install -m 0755 "$cli_download" "$cli_dir/wp"
[[ "$("$cli_dir/wp" --version)" == 'WP-CLI 2.12.0' ]]
printf '%s\n' "$cli_dir" >> "$GITHUB_PATH"
