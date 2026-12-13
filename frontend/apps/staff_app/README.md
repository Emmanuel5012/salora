# Salora Staff App (Flutter)

The first client of the Salora API. **Early foundation, not a finished app.** What exists:

- Sign in with email and password, two-step verification (TOTP or recovery code), choosing the organization when a person belongs to several.
- A home screen that shows only the screens the person's role allows (the server still checks every request).
- Patient search (name, MRN or phone number) and a patient detail screen (demographics, contacts, masked identifiers, and allergies for roles that may read clinical history).
- **Queues:** the list of queues at your facilities and today's board (who is waiting, called, in service; most urgent first; refreshes every 20 seconds and after every action). Staff with queue permission can call, start, complete or mark a patient as left (with confirmation), and add a walk-in with a reason and priority. If someone else already moved a ticket, the server's reason is shown and the board reloads.
- **Vital signs:** from a patient (or from the queue board) record temperature, pulse, blood pressure, respiratory rate, oxygen saturation, weight, height, glucose and pain score against the patient's open visit (or start one if the role may), with the most recent readings listed. Limits only catch typing slips; they are not clinical normal ranges. If the connection drops while saving, what was typed stays on screen and the person is told to check the list before sending again (a reading must never be silently duplicated or lost).
- A tested core: API client (error envelope, timeouts, 401 handling), session state, token held in the platform keystore.

**Not built yet:** appointment check-in, booking, notes, pharmacy, billing, the offline sync client (the server side exists: see `documentation/OFFLINE_SYNCHRONIZATION.md`), push notifications, localisation, and any visual design work beyond the default Material 3 theme. It has been run only by automated tests and a web build; it has **not** been run on a phone or emulator, and the Android and iOS builds have not been attempted.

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
