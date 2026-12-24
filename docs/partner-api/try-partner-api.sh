#!/usr/bin/env bash
# One signed call to the SimpHub Partner API with nothing but bash, curl and openssl.
#
#   ./try-partner-api.sh /api/v1/clients
#   ./try-partner-api.sh /api/v1/clients/<client_id>/transactions "month=2026-11&pageSize=50"
#
# The query (2nd argument) must already be in canonical form: name=value pairs sorted by
# name, RFC 3986 encoded (space = %20), joined with &. Fill in the five settings below first.
set -euo pipefail

BASE_URL="https://simphub.example.com"      # base_url from your credentials file (no /api at the end)
CLIENT_ID="spc_..."                           # client_id
CLIENT_SECRET="sps_..."                       # client_secret (better: read it from your secret store)
KEY_ID="ptk_sandbox_..."                      # signing_key_id
PRIVATE_KEY_FILE="private.pem"                # your signing private key (PEM)
SIMPHUB_PUBLIC_KEY_FILE="simphub-public.pem"  # SimpHub's public key (from simphub_public_keys)

REQ_PATH="${1:?usage: $0 /api/v1/... [canonical-query]}"
QUERY="${2:-}"
WORK="$(mktemp -d)"; trap 'rm -rf "$WORK"' EXIT

# 1. Token (reuse it for up to an hour in real code).
TOKEN="$(curl -sS -u "$CLIENT_ID:$CLIENT_SECRET" -d grant_type=client_credentials "$BASE_URL/api/oauth/token" \
  | sed -nE 's/.*"access_token":"([^"]+)".*/\1/p')"
[ -n "$TOKEN" ] || { echo "No token: check client id, secret and base URL." >&2; exit 1; }

# 2. The text to sign: 9 lines joined with LF, no LF at the end.
TS="$(date +%s)"
NONCE="$(openssl rand -hex 16)"
BODY_HASH="$(printf '' | openssl dgst -sha256 -hex | sed 's/^.* //')"
printf 'SIMPHUB-PARTNER-V1\nGET\n%s\n%s\n%s\n%s\n%s\n\n%s' \
  "$REQ_PATH" "$QUERY" "$CLIENT_ID" "$TS" "$NONCE" "$BODY_HASH" > "$WORK/request.txt"

# 3. Sign it: ECDSA P-256 + SHA-256, DER, then base64 on one line.
SIGNATURE="$(openssl dgst -sha256 -sign "$PRIVATE_KEY_FILE" "$WORK/request.txt" | openssl base64 -A)"

# 4. Send it.
URL="$BASE_URL$REQ_PATH${QUERY:+?$QUERY}"
STATUS="$(curl -sS -o "$WORK/body" -D "$WORK/headers" -w '%{http_code}' "$URL" \
  -H "Authorization: Bearer $TOKEN" \
  -H "X-SH-Key-Id: $KEY_ID" \
  -H "X-SH-Timestamp: $TS" \
  -H "X-SH-Nonce: $NONCE" \
  -H "X-SH-Signature: $SIGNATURE")"

echo "HTTP $STATUS  GET $URL"
cat "$WORK/body"; echo

# 5. Check SimpHub's signature on the answer before trusting it.
header() { grep -i "^$1:" "$WORK/headers" | head -1 | cut -d' ' -f2- | tr -d '\r\n'; }
ANSWER_HASH="$(openssl dgst -sha256 -hex "$WORK/body" | sed 's/^.* //')"
printf 'SIMPHUB-RESPONSE-V1\n%s\nGET\n%s\n%s\n%s\n%s\n%s' \
  "$STATUS" "$REQ_PATH" "$NONCE" "$CLIENT_ID" "$(header X-SH-Timestamp)" "$ANSWER_HASH" > "$WORK/answer.txt"
header X-SH-Signature | openssl base64 -d -A > "$WORK/answer.sig"
if openssl dgst -sha256 -verify "$SIMPHUB_PUBLIC_KEY_FILE" -signature "$WORK/answer.sig" "$WORK/answer.txt" >/dev/null; then
  echo "SimpHub signature: VALID (key $(header X-SH-Key-Id))"
else
  echo "SimpHub signature: NOT VALID - do not use this answer" >&2; exit 1
fi
