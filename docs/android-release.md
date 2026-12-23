# Android releases

The Android app's Keeplore K launcher icons and splash screens are already in
`capacitor/assets/` and `capacitor/android/app/src/main/res/`. GitHub's last
published Android version is 2.1.1 (`versionCode` 10, published 2026-11-09),
and the version numbers in this repository still say 2.1.1. Choosing the next
release version is #366; until it is decided and the versions are raised
(see "For later releases", below), the release workflow stops at its version
check because the 2.1.1 tag already exists.

Issue #291's A icon is still present in the published 2.1.0 APK, including its
adaptive foreground. Updating the website does not replace an installed native
app's icon. The next release will be signed with the replacement signing key
created in #355, so Android cannot install it over 2.1.0 or 2.1.1 as an
upgrade: both are signed with the previous certificate. Once that release is
published, uninstall the old release first, then install the signed APK;
until it is published, keep the installed release. A debug build still cannot
replace a release installation.

As of 2026-12-21, the new release keystore exists (#355). It lives outside
this repository in the maintainer's `~/.keystores/keeplore/` directory (the
signing directory, below) as `keeplore-release.jks` (PKCS12, RSA 4096,
alias `artifact-manager`, certificate `CN=Keeplore, O=Keeplore`, valid to
2056-12-13), with its passwords in the `keystore.properties` beside it
(PKCS12 uses one password, so the store and key passwords are the same
value). Its certificate SHA-256 fingerprint is the only fingerprint
published for `app.keeplore` in `ui/.well-known/assetlinks.json`, which
`tests/Unit/AndroidAssetLinksTest.php` pins. The previous certificate's
fingerprint was removed from that file on 2026-12-21 to retire it (#358),
so an installed 2.1.0 or 2.1.1 - both signed with that certificate - no
longer passes App Link verification once the updated file is served. A
signing password for the old key appeared in this repository before #349
removed it and remains in git history; it is none of the new passwords,
and the certificate it protected is no longer trusted. The repository
Actions secrets now hold the new
keystore and passwords (#356, set 2026-12-21 from the signing directory).
A signed build using the keystore in the signing directory succeeded on
2026-12-21 (#357): `./gradlew --no-daemon test lint assembleRelease
bundleRelease` passed locally, the signed APK and AAB both carry the new
certificate, and the K icon check passed on the release APK. Back up the
signing directory somewhere safe and offline: it is the only copy of the
new signing identity, and losing it means the app can never be updated
under this certificate.

## Verify the packaged icon

The **Verify Keeplore Android icons** workflow builds and checks a debug APK on
Android changes without release credentials. Both it and the release workflow
run `capacitor/verify-android-icons.py` on the built APK. The check compares the
decoded pixels and dimensions of all six densities of regular, round, foreground
and background launcher resources with independent approved K fingerprints in
the verifier. It rejects any other configuration of those resources, so a
closer qualifier cannot replace the K at install time. The application icon and round icon must reference those approved resources.
A launcher activity or activity-alias must resolve to those same resources,
including an alias that inherits its target activity's icon. The adaptive-icon
XML must stay the approved background and foreground insets of 16.7%.
Mentioning the approved ids on some other component is not enough. It rejects the published A-icon APK even if the source PNGs have
also regressed to A.
PNG compression differences do not affect the check. Update the fingerprints
only after visually reviewing an intentional artwork change.

After building locally, install Pillow (for example, `sudo apt-get install
python3-pil` on Debian/Ubuntu) and run from the repository root, with
`ANDROID_HOME` pointing to the SDK:

```bash
python3 capacitor/verify-android-icons.py capacitor/android/app/build/outputs/apk/debug/app-debug.apk
```

Use the release APK path instead to verify the signed download before publishing.

The CI regression test uses the published 2.1.0 APK as a known A-artwork fixture,
checks its SHA-256, and verifies that matching source PNGs cannot approve it:

```bash
gh release download 2.1.0 --pattern keeplore-v2.1.0.apk --dir /tmp/keeplore-icon-test
python3 capacitor/test-android-icons.py /tmp/keeplore-icon-test/keeplore-v2.1.0.apk
```

## Publish the next release

Do not run this recipe until #366 has chosen the next version and the version
numbers have been raised together, as "For later releases" below describes.
As written today the repository still says 2.1.1, whose tag and GitHub
release already exist, so the workflow's version check refuses to run.

The **Release Keeplore Android** workflow builds and checks the APK and AAB, then
publishes them with `SHA256SUMS` under a version tag at the selected commit.

Before running it, configure these repository Actions secrets. They now hold
the new signing values (#356, set 2026-12-21):

- `KEEPLORE_ANDROID_KEYSTORE_B64`: base64 of the new `keeplore-release.jks`
  in the signing directory (#355), with the `artifact-manager` alias.
- `KEEPLORE_ANDROID_KEYSTORE_PASSWORD`: the new keystore password, from
  `keystore.properties` in the signing directory. Keep this value only in
  Actions secrets. Never write it in `capacitor/android/app/build.gradle`,
  docs or any other tracked file, and do not reuse a password that appeared in
  this repository before.
- `KEEPLORE_ANDROID_KEY_PASSWORD`: the key password, from `keystore.properties`
  in the signing directory. The new PKCS12 keystore uses one password for
  both, so this secret holds the same value as
  `KEEPLORE_ANDROID_KEYSTORE_PASSWORD` (#356): when the password rotates,
  update both secrets. The build also falls back to the keystore password
  when this secret is unset. The same Actions-secrets-only rule applies.

The workflow checks that the selected commit is on `main` before it starts
the job that uses signing secrets. It checks the keystore before building
and verifies the signatures on both the APK and AAB before publishing.
All three checks use the `app.keeplore` release certificate fingerprint in
`ui/.well-known/assetlinks.json`. Because the signing identity changed, an
installed 2.1.0 or 2.1.1 cannot upgrade to this release: users uninstall it first.

Once this workflow is on `main` and the next version is prepared, publish it
with:

```bash
gh workflow run android-release.yml --ref main
gh run list --workflow android-release.yml --limit 1
gh run watch <run-id> --exit-status
gh release view "$(node -p 'require("./capacitor/package.json").version')"
```

Then verify the files GitHub actually serves, using a fresh download directory
and the Android SDK and Pillow setup described below and above:

```bash
set -euo pipefail
version=$(node -p 'require("./capacitor/package.json").version')
release_dir=$(mktemp -d "/tmp/keeplore-$version.XXXXXX")
gh release download "$version" --repo JacobStephens2/keeplore \
  --pattern "keeplore-v$version.apk" --pattern "keeplore-v$version.aab" \
  --pattern SHA256SUMS --dir "$release_dir"
(cd "$release_dir" && sha256sum --check --strict SHA256SUMS)
"$ANDROID_HOME/build-tools/36.0.0/apksigner" verify --verbose --print-certs \
  "$release_dir/keeplore-v$version.apk"
expected=$(python3 -c 'import json; fps=[fp for link in json.load(open("ui/.well-known/assetlinks.json")) if link["target"].get("package_name") == "app.keeplore" for fp in link["target"].get("sha256_cert_fingerprints", [])]; assert len(fps) == 1, fps; print(fps[0].replace(":", "").lower(), end="")')
aab_digest=$(keytool -printcert -jarfile "$release_dir/keeplore-v$version.aab" | python3 -c 'import sys,re; text=sys.stdin.read(); match=re.search(r"SHA256:\s*([0-9A-Fa-f:]+)", text); print(match.group(1).replace(":", "").lower() if match else "", end="")')
if [[ "$aab_digest" != "$expected" ]]; then
  echo "AAB signer ${aab_digest:-unsigned} does not match the app.keeplore certificate" >&2
  exit 1
fi
python3 capacitor/verify-android-icons.py "$release_dir/keeplore-v$version.apk"
```

Compare the printed APK signer certificate SHA-256 digest with the `app.keeplore`
fingerprint in `ui/.well-known/assetlinks.json` (ignoring colons and letter case).
The commands reject the AAB unless its signer digest is that same fingerprint.
`SHA256SUMS` is downloaded from the same release as the files, so a checksum
match does not say which key signed the bundle. Finally, uninstall any 2.1.0
or 2.1.1 installation (the signing identity changed, so an in-place upgrade
is refused), install that APK, sign in again and check that the app shows
the K launcher icon.

For later releases, increase `versionCode` in `capacitor/android/app/build.gradle`
and update `versionName`, `capacitor/package.json` and `capacitor/package-lock.json`
together. The workflow refuses mismatched version names and existing version
tags rather than replacing downloads.

## Build locally

Install JDK 21, Node 24 and the Android SDK (platform 36 and build tools 36.0.0).
Set `JAVA_HOME` and `ANDROID_HOME` for those installations. The release build
accepts `KEEPLORE_ANDROID_KEYSTORE` as the path to the new keystore in the
signing directory and the same password environment variables listed above,
read from that directory's `keystore.properties`. Without `KEEPLORE_ANDROID_KEYSTORE`,
it looks for `capacitor/keystore.jks`. There is no default password: when the
password variables are unset, the signing passwords stay unset, so configuration
and debug builds still run but a release build cannot sign until they are set.

```bash
cd capacitor
npm ci
npx cap sync android
cd android
./gradlew --no-daemon test lint assembleRelease bundleRelease
```

The signed files are `app/build/outputs/apk/release/app-release.apk` and
`app/build/outputs/bundle/release/app-release.aab`. Without the release key,
`./gradlew --no-daemon assembleDebug` can still verify the K icon in a debug APK.
Debug builds cannot upgrade a release installation.
