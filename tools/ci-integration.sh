#!/usr/bin/env bash
# Disposable native WordPress + MariaDB fixture; also verifies built release packages.
set -euo pipefail
if [[ "${CI:-}" != true || "${P9_RUN_INTEGRATION_TESTS:-}" != 1 ]]; then
  echo 'Only run in a disposable CI database with P9_RUN_INTEGRATION_TESTS=1.' >&2
  exit 1
fi
plugin_dir="${1:?Pass the plugin directory to install}"
source_dir="$(cd "$(dirname "$0")/.." && pwd)"
wp_version="${P9_WP_VERSION:-7.2}"
wc_version="${P9_WC_VERSION:-11.3.2}"
storage="${P9_STORAGE:-both}"
if [[ "$storage" == both ]]; then stores=(no yes); elif [[ "$storage" == hpos ]]; then stores=(yes); elif [[ "$storage" == cpt ]]; then stores=(no); else exit 1; fi
for hpos in "${stores[@]}"; do
  site_dir="$(mktemp -d "${RUNNER_TEMP:?}/p9-site.XXXXXX")"
  wp_site() { wp --path="$site_dir" "$@"; }
  wp_site core download --version="$wp_version" --quiet
  wp_site config create --dbname=wordpress --dbuser=root --dbpass=wordpress --dbhost=127.0.0.1:3306 --skip-check --quiet
  # This is the dedicated MariaDB service, never a deployment database.
  wp_site db reset --yes --quiet
  wp_site core install --url=http://localhost:8891 --title='P9 disposable test' --admin_user=p9test --admin_password=p9-ci-only-password --admin_email=test@example.org --skip-email --quiet
  if [[ "$wp_version" != latest ]]; then
    [[ "$(wp_site core version)" == "$wp_version" ]] || { echo "Unexpected WordPress version" >&2; exit 1; }
  fi
  if [[ "$wc_version" == latest ]]; then
    wp_site plugin install woocommerce --quiet
  else
    wp_site plugin install woocommerce --version="$wc_version" --quiet
    [[ "$(wp_site plugin get woocommerce --field=version)" == "$wc_version" ]] || { echo "Unexpected WooCommerce version" >&2; exit 1; }
  fi
  wp_site plugin activate woocommerce
  wp_site plugin is-active woocommerce
  wp_site eval 'if ( ! class_exists( "WooCommerce" ) || ! get_option( "woocommerce_db_version" ) ) { exit( 1 ); }'
  mkdir -p "$site_dir/wp-content/plugins/patsch9-accounting-bridge"
  cp -a "$plugin_dir/." "$site_dir/wp-content/plugins/patsch9-accounting-bridge/"
  wp_site plugin activate patsch9-accounting-bridge
  wp_site plugin is-active patsch9-accounting-bridge
  if [[ -n "${P9_FAMILY_ROOT:-}" ]]; then
    for other in patsch9-rental-engine patsch9-foodsettings patsch9-orderdate; do
      cp -a "$P9_FAMILY_ROOT/$other" "$site_dir/wp-content/plugins/$other"
      wp_site plugin activate "$other"
      wp_site plugin is-active "$other"
    done
  fi
  wp_site option update woocommerce_custom_orders_table_enabled "$hpos"
  php --version
  wp_site core version
  wp_site plugin get woocommerce --field=version
  echo "Order storage HPOS=$hpos"
  PATSACBR_RUN_UPGRADE_TESTS=1 wp_site eval-file "$source_dir/tests/test-upgrade-locks.php"
  PATSACBR_RUN_UPGRADE_TESTS=1 wp_site eval-file "$source_dir/tests/test-review-20261201.php"
  if [[ -n "${P9_FAMILY_ROOT:-}" ]]; then
    P9_FAMILY_TESTS=1 wp_site eval-file "$source_dir/tests/test-plugin-family.php"
  fi
  # Use an independently extracted installable package for Plugin Check as well.
  wp_site plugin install plugin-check --activate --quiet
  wp_site plugin check patsch9-accounting-bridge --format=strict-json --require="$site_dir/wp-content/plugins/plugin-check/cli.php" > "$site_dir/plugin-check.json" 2>&1 || { cat "$site_dir/plugin-check.json"; exit 1; }
  cat "$site_dir/plugin-check.json"
  python3 "$source_dir/tests/check-plugin-check.py" "$site_dir/plugin-check.json" 0
  wp_site plugin deactivate patsch9-accounting-bridge
  rm -rf "$site_dir"
done
