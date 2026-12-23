#!/usr/bin/env bash
set -euo pipefail

if [[ $# == 1 && "$1" == --fingerprint ]]; then
  node <<'JS'
const links = require('./ui/.well-known/assetlinks.json');
const fingerprints = links.filter(link => link.target?.package_name === 'app.keeplore')
  .flatMap(link => link.target.sha256_cert_fingerprints ?? []);
if (fingerprints.length !== 1) {
  throw new Error('assetlinks.json must trust exactly one certificate for app.keeplore.');
}
const fingerprint = fingerprints[0].replaceAll(':', '').toLowerCase();
if (!/^[0-9a-f]{64}$/.test(fingerprint)) {
  throw new Error('Invalid release certificate fingerprint.');
}
console.log(fingerprint);
JS
  exit
fi

if [[ $# != 3 ]]; then
  echo "Usage: $0 --fingerprint | APK AAB RELEASE_CERT_SHA256" >&2
  exit 2
fi

apk=$1
aab=$2
expected=$3
apk_verification=$("$ANDROID_HOME/build-tools/36.0.0/apksigner" verify --verbose --print-certs "$apk")
printf '%s\n' "$apk_verification"
apk_signers=$(awk '/^Signer #[0-9]+ certificate SHA-256 digest: / { print tolower($NF) }' <<< "$apk_verification")
if [[ ! "$expected" =~ ^[0-9a-f]{64}$ || "$apk_signers" != "$expected" ]]; then
  echo "APK signer does not match the app.keeplore certificate." >&2
  exit 1
fi

java capacitor/VerifyBundleSigner.java "$aab" "$expected"
