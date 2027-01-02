#!/usr/bin/env bash
# Builds one phone app for people to install, signed with the owner's key, and refuses to hand over anything else.
# usage (from the app's folder): build-signed-apk.sh BUILD_NUMBER OUTPUT.apk
# needs: SALORA_KEYSTORE (file), SALORA_KEYSTORE_PASSWORD, SALORA_API and SALORA_SITE (https addresses), ANDROID_HOME
set -euo pipefail

number=$1 output=$2
for name in SALORA_API SALORA_SITE; do
  [[ ${!name:-} == https://* ]] || { echo "::error::$name must be an https address (Settings > Secrets and variables > Actions > Variables). The app does not start without it."; exit 1; }
done

flutter build apk --release --build-name="1.0.$number" --build-number="$number" --dart-define=SALORA_API="$SALORA_API" --dart-define=SALORA_SITE="$SALORA_SITE"
apk=build/app/outputs/flutter-apk/app-release.apk

tools=$(ls -d "$ANDROID_HOME"/build-tools/* | sort -V | tail -1)
signer=$tools/apksigner
[[ -e $signer ]] || signer=$tools/apksigner.bat          # Windows
certs=$("$signer" verify --print-certs "$apk")
# Older Android tools write "Signer #1 certificate SHA-256 digest", newer ones (37) "V2 Signer: certificate SHA-256 digest". Every signer must be the owner.
signed_by=$(sed -n 's/^.*Signer.* certificate SHA-256 digest: //p' <<<"$certs" | tr -d '\r' | sort -u)
owner=$(keytool -exportcert -keystore "$SALORA_KEYSTORE" -alias "${SALORA_KEY_ALIAS:-salora}" -storepass:env SALORA_KEYSTORE_PASSWORD 2>/dev/null | sha256sum | cut -d' ' -f1)
[[ -n $owner && $signed_by == "$owner" ]] || { echo "::error::The app is not signed with the owner's key. It is not offered for download. Owner: ${owner:-unknown}. App: ${signed_by:-no fingerprint found}."; exit 1; }
if grep -q "CN=Android Debug" <<<"$certs"; then echo "::error::The app is signed with a debug key."; exit 1; fi

about=$("$tools/aapt2" dump badging "$apk")
if grep -q application-debuggable <<<"$about"; then echo "::error::This is a debug build."; exit 1; fi
grep -q "versionCode='$number'" <<<"$about" || { echo "::error::The version number is not $number: phones would refuse it or not see it as newer."; exit 1; }

cp "$apk" "$output"
echo "Signed: $output, version 1.0.$number, key $owner"
