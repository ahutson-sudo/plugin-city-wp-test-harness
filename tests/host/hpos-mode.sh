#!/usr/bin/env bash
# Prove that HPOS_MODE=disabled gives a site that is genuinely on legacy post
# storage for the whole generic run, and that the harness refuses a site that is
# not.
#
# The state this guards against is a fresh WooCommerce whose "newly installed"
# work has not run yet. Under WP-CLI 2.x nothing in the install steps triggers
# it, so the first admin request in the generic suite did, and WooCommerce turned
# HPOS on for a shop whose plugins declare compatibility. This puts the site in
# exactly that state before the mode is applied, so the result does not depend on
# which WP-CLI image the tag resolves to today.
#
# Needs Docker and the network. Starts one throwaway Compose project and removes
# it, volumes included, on exit.

set -euo pipefail

SELF_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(cd "${SELF_DIR}/../.." && pwd)"

export PLUGIN_PATH="${REPO_ROOT}/fixtures/sample-plugin"
export PLUGIN_SLUG="sample-plugin"
export HPOS_MODE="${HPOS_MODE:-disabled}"
export WP_PORT="${WP_PORT:-18088}"
export COMPOSE_PROJECT_NAME="${COMPOSE_PROJECT_NAME:-pc-harness-hpos-selftest}"
export PC_SKIP_PLUGIN_TESTS=1

wp() {
  local out rc
  out="$("${REPO_ROOT}/scripts/wp.sh" "$@" 2>&1)" && rc=0 || rc=$?
  printf '%s\n' "${out}" | grep -v ' Container ' || true
  return "${rc}"
}

cleanup() {
  "${REPO_ROOT}/scripts/reset.sh" >/dev/null 2>&1 || true
}
trap cleanup EXIT

fail() {
  echo "FAIL: $*" >&2
  exit 1
}

"${REPO_ROOT}/scripts/start.sh"
"${REPO_ROOT}/scripts/install.sh"

echo
echo "### Put the site in the state a fresh install is in before its first admin request"
wp option update woocommerce_newly_installed yes
wp option update woocommerce_custom_orders_table_enabled "$([[ "${HPOS_MODE}" == "disabled" ]] && echo no || echo yes)"
wp eval-file /opt/pc-harness/tests/helpers/hpos-cli.php

echo
echo "### The generic suite must pass in the requested mode"
"${REPO_ROOT}/scripts/run-generic-tests.sh" || fail "generic suite failed with HPOS_MODE=${HPOS_MODE}"

echo
echo "### The option must still say so afterwards"
stored="$(wp option get woocommerce_custom_orders_table_enabled | tail -n1 | tr -d '\r')"
expected="$([[ "${HPOS_MODE}" == "disabled" ]] && echo no || echo yes)"
[[ "${stored}" == "${expected}" ]] || fail "woocommerce_custom_orders_table_enabled is '${stored}', expected '${expected}'"

echo
echo "### A site in the wrong mode must be refused, loudly"
wrong="$([[ "${HPOS_MODE}" == "disabled" ]] && echo yes || echo no)"
# WooCommerce refuses to flip the authoritative table while orders are out of
# sync, which is the guard this check must not depend on, so write the row.
wp eval "global \$wpdb; \$wpdb->update( \$wpdb->options, array( 'option_value' => '${wrong}' ), array( 'option_name' => 'woocommerce_custom_orders_table_enabled' ) );" >/dev/null
if refusal="$(wp eval-file /opt/pc-harness/tests/helpers/hpos-verify.php "self-test" 2>&1)"; then
  fail "hpos-verify.php accepted a site that is not in HPOS_MODE=${HPOS_MODE}: ${refusal}"
fi
grep -q "HPOS MODE VIOLATED" <<<"${refusal}" || fail "hpos-verify.php failed, but not with its own message: ${refusal}"
echo "${refusal}"

echo
echo "### The generic suite must refuse it too"
if "${REPO_ROOT}/scripts/run-generic-tests.sh" >/dev/null 2>&1; then
  fail "the generic suite passed on a site that is not in HPOS_MODE=${HPOS_MODE}"
fi

echo
echo "OK: HPOS_MODE=${HPOS_MODE} held, and a mismatch was refused."
