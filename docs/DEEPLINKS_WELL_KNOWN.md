# `/.well-known` — App Links (Mercado Pago identity OAuth return)

Pairs with mobile PR [carpoolear#776](https://github.com/STS-Rosario/carpoolear/pull/776): after MP OAuth the backend redirects to `https://carpoolear.com.ar/app/setting/identity-validation?result=...`. Android App Links and iOS Universal Links must serve these files on the **site root** (this repo’s `public/` is the production document root).

## Files

| Path on disk | Public URL |
|--------------|------------|
| `public/.well-known/assetlinks.json` | `https://carpoolear.com.ar/.well-known/assetlinks.json` |
| `public/.well-known/apple-app-site-association` | `https://carpoolear.com.ar/.well-known/apple-app-site-association` |

Also required on **`https://www.carpoolear.com.ar`** (same paths). If `www` is another vhost, deploy the same files there or alias this directory.

Requirements: HTTPS, no auth, no redirect away from `/.well-known/*`, `Content-Type: application/json` is recommended.

## Finalize `assetlinks.json` (Android)

1. Open [Google Play Console](https://play.google.com/console) → Carpoolear → **Release** → **Setup** → **App integrity** → **App signing**.
2. Copy **SHA-256 certificate fingerprint** for **App signing key certificate** (not the upload key unless you intentionally verify sideload/debug builds).
3. Replace `REPLACE_WITH_PLAY_APP_SIGNING_SHA256` in `public/.well-known/assetlinks.json`.
   - Use the format Play shows (colon-separated hex pairs), e.g. `AB:CD:...`.
4. Optional: add a second fingerprint for **debug** keystore if you want `adb`/local builds to verify domain links without forcing the package name:
   ```bash
   keytool -list -v -keystore /path/to/debug.keystore -alias androiddebugkey -storepass android -keypass android | grep SHA256
   ```

## Finalize `apple-app-site-association` (iOS)

`appID` is already set to `H65F9YMYCQ.com.sts.carpoolear` from the Xcode `DEVELOPMENT_TEAM` + bundle id `com.sts.carpoolear`. Re-check in Xcode → App target → Signing if you rotate teams.

## After deploy

```bash
curl -sI "https://carpoolear.com.ar/.well-known/assetlinks.json"
curl -s "https://carpoolear.com.ar/.well-known/assetlinks.json"
curl -sI "https://carpoolear.com.ar/.well-known/apple-app-site-association"
curl -s "https://www.carpoolear.com.ar/.well-known/assetlinks.json"
```

On a device with the store (or internal) build that includes the new intent filters / associated domains:

```bash
adb shell pm get-app-links com.sts.carpoolear
```

`carpoolear.com.ar` should show **verified** once the fingerprint matches the installed APK’s signing cert.

## Backend env (no change in this PR)

`MERCADO_PAGO_OAUTH_FRONTEND_REDIRECT=https://carpoolear.com.ar/app` (prod) — redirect path must stay under `/app/setting/identity-validation`.