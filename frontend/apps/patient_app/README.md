# Salora patient app (Flutter)

For patients: find a hospital, pick one of its free times, pay online when the hospital asks for it, and see your own appointments, prescriptions, bills and released lab results. It uses the same API and account as the marketplace website.

## Run

```
flutter pub get
flutter run --dart-define=SALORA_API=http://10.0.2.2:8000/api/v1 --dart-define=SALORA_SITE=http://10.0.2.2:3000     # Android emulator
```

- `SALORA_API`: address of the API. `SALORA_SITE`: address of the marketplace website, for the privacy notice.
- A **release** build refuses to start unless both are `https://` addresses. Neither is a secret.

## Test

```
flutter analyze
flutter test
```

Tests use a pretend server (`package:salora_core/testing.dart`); no network is needed.

## How it is built

- `lib/session.dart`: the signed-in account. `lib/patient_api.dart`: every other request. `lib/models.dart`: what the API returns. `lib/words.dart`: dates (always Nigerian time), status wording and the form rules. `lib/screens/`: one file per screen. `lib/parts.dart`: what several screens share. `lib/motion.dart`: every movement there is.
- **Four tabs:** Home (next visit, search, kinds of care, verified places), Appointments, My records, Account. The search and a hospital's page open on top of Home and need no account.
- **Booking has three steps:** time, reason, check. Nothing is sent before the last one. Back goes one step back and keeps what was filled in.
- **Movement** stops when the phone asks for less, and a person's own records never move (documentation/DESIGN_SYSTEM.md).
- **Pictures** are listed with their licences in documentation/DESIGN_ASSETS_AND_ATTRIBUTION.md. They never stand for a real hospital, doctor or patient.
- `frontend/packages/salora_core` holds what this app and the staff app share: API client, colours, token storage, money.
- **Payment** opens the payment provider's page in the phone's browser. When the person comes back, the app asks the server, and the server asks the provider. The app never sees card details and never decides that something is paid.
- **Records** stay empty until a hospital's front desk connects the account with the 10-minute code from "Connect a hospital". A booking never opens a record.
- The sign-in token is in the Android Keystore / iOS Keychain. Nothing medical is stored on the phone, so records need a connection.

## Not there yet

Password reset (needs an email or SMS provider), notifications, languages other than English, app lock (PIN or fingerprint), accounts for children. The iOS project exists but has not been built.
