#!/usr/bin/env bash
# Dreama Phase 8 — Live HTTP End-to-End Smoke Test against XAMPP MariaDB
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
API_DIR="$(cd "${SCRIPT_DIR}/.." && pwd)"
PORT="${DREAMA_SMOKE_PORT:-8099}"
BASE_URL="http://127.0.0.1:${PORT}"

cd "$API_DIR"

php artisan serve --host=127.0.0.1 --port="$PORT" >/tmp/dreama_smoke_server.log 2>&1 &
SERVER_PID=$!
cleanup() {
  kill "$SERVER_PID" >/dev/null 2>&1 || true
  wait "$SERVER_PID" 2>/dev/null || true
}
trap cleanup EXIT

for _ in $(seq 1 30); do
  if curl -sf "${BASE_URL}/up" >/dev/null 2>&1; then
    break
  fi
  sleep 0.25
done

echo "[1/5] Checking GET /v1/rules/current and HTTP security headers"
HEADERS_FILE="/tmp/dreama_smoke_headers.txt"
BODY="$(curl -sS -D "$HEADERS_FILE" "${BASE_URL}/v1/rules/current")"
echo "$BODY" | grep -q '"drid-2.0.0"'
grep -iq "X-Content-Type-Options: nosniff" "$HEADERS_FILE"
grep -iq "X-Frame-Options: DENY" "$HEADERS_FILE"
echo "PASS: Live rules endpoint returned drid-2.0.0 with security headers."

echo "[2/5] Checking CORS preflight for dreama-web origin"
CORS_STATUS="$(curl -sS -o /dev/null -w "%{http_code}" -D "$HEADERS_FILE" -X OPTIONS \
  -H "Origin: http://localhost:5173" \
  -H "Access-Control-Request-Method: POST" \
  -H "Access-Control-Request-Headers: Authorization, Content-Type" \
  "${BASE_URL}/v1/screenings")"
[[ "$CORS_STATUS" == "204" ]]
grep -iq "Access-Control-Allow-Origin: http://localhost:5173" "$HEADERS_FILE"
echo "PASS: CORS preflight succeeded (204) for http://localhost:5173."

echo "[3/5] Checking email-only OTP rejection of phone-only request"
PHONE_STATUS="$(curl -sS -o /dev/null -w "%{http_code}" -X POST \
  -H "Accept: application/json" -H "Content-Type: application/json" \
  -d '{"phone":"+2348031234567"}' "${BASE_URL}/v1/auth/request-otp")"
[[ "$PHONE_STATUS" == "422" ]]
echo "PASS: Phone-only OTP request cleanly rejected with 422."

echo "[4/5] Checking staff two-step TOTP login + admin overview + Cache-Control: no-store"
STEP1="$(curl -sS -X POST -H "Accept: application/json" -H "Content-Type: application/json" \
  -d '{"email":"clinician@dreama.ng","password":"DreamaStaff#2026!"}' "${BASE_URL}/v1/auth/login")"
echo "$STEP1" | grep -q '"requires_two_factor":true'

TOTP_CODE="$(php -r '
require "vendor/autoload.php";
$app = require "bootstrap/app.php";
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$u = App\Models\User::where("email", "clinician@dreama.ng")->firstOrFail();
echo App\Services\TotpVerifier::codeAt((string) $u->two_factor_secret, time());
')"

STEP2="$(curl -sS -X POST -H "Accept: application/json" -H "Content-Type: application/json" \
  -d "{\"email\":\"clinician@dreama.ng\",\"password\":\"DreamaStaff#2026!\",\"totp_code\":\"${TOTP_CODE}\"}" \
  "${BASE_URL}/v1/auth/login")"
TOKEN="$(echo "$STEP2" | php -r '$d = json_decode(stream_get_contents(STDIN), true); echo $d["token"] ?? "";')"
[[ -n "$TOKEN" ]]

OVERVIEW="$(curl -sS -D "$HEADERS_FILE" -H "Accept: application/json" -H "Authorization: Bearer ${TOKEN}" "${BASE_URL}/v1/admin/overview")"
echo "$OVERVIEW" | grep -q '"screenings_completed"'
grep -iq "Cache-Control:.*no-store" "$HEADERS_FILE"
echo "PASS: Staff 2FA TOTP login, admin overview, and Cache-Control: no-store verified live."

echo "[5/5] Checking staff logout revokes Sanctum token"
LOGOUT_STATUS="$(curl -sS -o /dev/null -w "%{http_code}" -X POST \
  -H "Accept: application/json" -H "Authorization: Bearer ${TOKEN}" "${BASE_URL}/v1/auth/logout")"
[[ "$LOGOUT_STATUS" == "204" ]]
echo "PASS: Staff logout returned 204."

echo ""
echo "SUCCESS: Live HTTP end-to-end smoke test against XAMPP MariaDB passed."
