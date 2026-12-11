# Release downloads

Place the built release artifacts here (or point the `TRIPROOF_*` environment
variables at GitHub Releases / a CDN):

| File | Build output |
|---|---|
| `app-customer-release.apk` | `mobile/build/app/outputs/flutter-apk/app-customer-release.apk` |
| `app-customer-arm64-v8a-release.apk` | customer `--split-per-abi` build |
| `app-customer-armeabi-v7a-release.apk` | customer `--split-per-abi` build |
| `app-factory-release.apk` | `mobile/build/app/outputs/flutter-apk/app-factory-release.apk` |
| `triproof-nfc-studio.zip` | zipped `desktop/triproof-nfc-studio/` |

The public `/downloads` page reads these paths from `config/triproof.php`
(`downloads` block) and overrides them with `TRIPROOF_CUSTOMER_APK*`,
`TRIPROOF_FACTORY_APK`, `TRIPROOF_DESKTOP_DOWNLOAD` and
`TRIPROOF_RELEASE_NOTES_URL`.

APK binaries are build outputs and should not be committed to git.
