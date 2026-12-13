# Salora Staff App (Flutter)

The first client of the Salora API. **Early foundation, not a finished app.** What exists:

- Sign in with email and password, two-step verification (TOTP or recovery code), choosing the organization when a person belongs to several.
- A home screen that shows only the screens the person's role allows (the server still checks every request).
- Patient search (name, MRN or phone number) and a patient detail screen (demographics, contacts, masked identifiers, and allergies for roles that may read clinical history).
- A tested core: API client (error envelope, timeouts, 401 handling), session state, token held in the platform keystore.

**Not built yet:** queues and check-in, vitals entry, appointments, notes, pharmacy, billing, the offline sync client (the server side exists: see `documentation/OFFLINE_SYNCHRONIZATION.md`), push notifications, localisation, and any visual design work beyond the default Material 3 theme. It has been run only by automated tests and a web build; it has **not** been run on a phone or emulator, and the Android and iOS builds have not been attempted.

## Run

```
flutter pub get
flutter run --dart-define=SALORA_API=http://10.0.2.2:8000/api/v1     # Android emulator -> API on this computer
```

Start the API with `php artisan serve` in `backend/` (and `php artisan salora:seed-demo` for labelled demo accounts). A **release** build refuses to start unless `SALORA_API` is an `https://` address.

## Test

```
flutter analyze
flutter test
```

## Structure

`lib/core` (config, API client, session, token store, shared UI), `lib/features/<area>` (screens and repositories). Screens never call HTTP directly; they use a repository or the session. Tests use a fake server (`test/helpers.dart`), so no network is needed.

## Security notes

- The session token lives in the Android Keystore / iOS Keychain via `flutter_secure_storage`; the half-authenticated "MFA pending" token is kept in memory only.
- Nothing patient-related is written to local storage or logs by this version (there is no offline cache yet).
- Showing or hiding a screen is not authorization. Never rely on it.
