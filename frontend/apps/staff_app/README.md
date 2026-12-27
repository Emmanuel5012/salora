# Salora Staff App (Flutter)

The first client of the Salora API. **Early foundation, not a finished app.** What exists:

- Sign in with email and password, two-step verification (TOTP or recovery code), choosing the organization when a person belongs to several.
- A home screen that shows only the screens the person's role allows (the server still checks every request).
- **On a computer** (a browser, or a window that has been 1024 px or wider) the app is the hospital workspace: a menu at the side, patient search in the top bar on every page (Ctrl K), notifications, critical results, and a dashboard whose parts follow the person's permissions. Lists become tables, and a patient's record is one page. Code: `lib/features/home/` and `salora_core/lib/desk.dart`. The home screen of the phone and the menu of the computer come from one list, `placesFor` in `places.dart`: add a new screen there.
- Patient search (name, MRN or phone number) and a patient detail screen (demographics, contacts, masked identifiers, and allergies for roles that may read clinical history).
- **Billing:** invoices "To collect", "Drafts" and "All", each naming the patient and showing what is due. People who manage billing start an invoice for a patient, add services from the price list or another charge, set a discount (a written reason of at least 10 characters), issue it (prices are then fixed) or void it (reason, not possible once payments exist). People who take payments record cash, card (POS) or bank transfer against an issued invoice: the amount starts at what is due and cannot exceed it, and a card or transfer needs its reference. Money is held and sent in whole kobo, never as fractions, and shown as naira. **A retry cannot charge twice:** every payment carries a one-time key; if the connection drops and the outcome is unknown, entering the same payment again reuses the key (the server answers "already recorded"), while a different payment gets a new key. Not built: refunds and their approval, insurance claims, online (gateway) payments, printing receipts.
- **Pharmacy:** for people who may dispense. A queue of prescriptions "To check" and "Ready to dispense", each naming the patient. A prescription shows what is prescribed, what each item maps to in the formulary, and the warnings the system found (allergy, interaction). A pharmacist links free-text items to the formulary, then approves or rejects: an allergy or a contraindicated interaction needs the warning read and a written reason (at least 15 characters, as the server requires); a major interaction needs it read. Dispensing is from a stock location, with quantities starting at what is left and checked before sending; the server is all-or-nothing and refuses an allergy found at the bench unless a written reason is given. A **controlled medicine needs a witness**: another pharmacy staff member chosen from a list the server supplies, who types THEIR OWN password on the phone when Dispense is pressed. That password is sent once with the dispense, only on the controlled line, and is never stored or shown. Not built: over-the-counter sales, dispensing history, cancelling a prescription.
- **Laboratory:** for people who collect, receive, enter or verify. The worklist shows what each request waits for, most urgent first, with a count per step; a request or tube number opens its request. On the request page they record the collection, receive or reject samples, enter results, verify or send back, correct with a reason, cancel a test and write a culture report. Quality control has its own page, and a test without a passing control offers to record one. The list never reorders itself: it offers "Show the new list". The server decides every rule. Code: `lib/features/lab/`. Not in the app: the test catalogue, outside laboratories, instruments.
- **Wards:** for people who admit, see patients or nurse. The board shows one ward: every bed, who is in it, and whether an empty bed is free, being cleaned or out of use. From it, from a patient's record, or from a visit completed as "Admitted", staff admit a patient, move them, and end the stay; administrators add wards and beds. The board never changes by itself: it offers "Show it as it is now". A name is shown only to people who may see patients. The words sent to the server are checked against the server's own code in `test/ward_test.dart`. Code: `lib/features/wards/`. Not in the app: putting bed charges on a bill.
- **Nursing, on the Wards page:** beside "Beds" there are "Medicines" (for people who may read clinical notes and prescriptions), "Rounds" (people who see patients) and "Handovers" (nurses). A dose is recorded against what was on the chart when the form was opened, so two people cannot record the same one by accident; a controlled medicine needs a second person's own password or a written reason; a wrong entry is replaced with a reason and stays readable. The app says when a medicine was last given and never when it is due. A round shows the last plan of every patient and names who was not seen; a handover names who was left out and is confirmed by the next shift. Nothing here works without a connection. Code: `lib/features/nursing/`, tests: `test/nursing_test.dart`. Not in the app: nursing assessments, fluid charts, care plans.
- **Prescribing:** for people who may write prescriptions, from an open visit, the page of a stay, or the medicine chart. Allergies and what the patient takes stay beside the form. Medicines come from the hospital's list; a name that is not on it can be used as it is written. The server's checks (allergy, already taken, dangerous combination) stop the prescription until it is changed or a reason is written, one check after the other. Each prescription has a page with its state, and what this person may do comes from the server (`allowed`). Any doctor at the facility can stop a single medicine with a reason. Nothing here works without a connection. Code: `lib/features/prescribing/`, tests: `test/prescribing_test.dart`. Not in the app: ready-made sets, doses by weight or age.
- **Lab results (read-only):** from a patient, "Lab results" lists their laboratory requests (newest first, with stage and urgency) and opens the verified report: each test with values, units, the reference range, anything the laboratory flagged as abnormal in bold with a word for it, and what grew in a culture with the medicines that work. Only verified results are shown; a request still in progress says results are not ready. Ordering tests is not in the app yet. Checked against the API on a local computer with invented patients.
- **Releasing a lab result:** doctors see "Release to patient" on a verified test. The patient sees it (with an optional message) in their app only after that; a corrected result has to be released again.
- **Connecting a patient's app:** from a patient, "Patient app" (for people who may edit patients). Check the person's ID, then type the 8-character code shown on their phone. If the name or date of birth differs, the screen asks for a second look. The same screen disconnects them.
- **Forgot password and invitations:** on the sign-in screen, "Forgot password, or have an invitation code?" asks for the email address and sends a one-time code to it (the answer is the same whether or not an account exists); the second step takes the code and a new password (12+ characters, capital and small letters, a number; checked before sending). The same second step is how an invited person chooses their first password. Setting a password signs the person out everywhere else. The email must actually be delivered by a configured mail provider (see DEPLOYMENT_GUIDE); in development the code is in the server log.
- **Visits and notes:** from a patient, "Visits and notes" lists their visits. People who manage encounters can start one (kind, reason), record vital signs on it, add notes, and complete it (outcome, follow-up) or cancel it (with a reason). Notes follow the clinical rules: a draft can be edited (each save is a new version, refused if someone else changed it meanwhile), then signed; a signed note is never edited in place, it is amended with a reason of at least 10 characters and the signed version stays in the history. Nurses write and sign nursing notes; clinicians write and sign the rest. Prescriptions of the visit are listed and can be written here. Diagnoses and the number of referrals are shown only.
- **Register a patient (online):** a Register button on the patient search for people who may register patients. The form is checked first (names, date of birth, sex); the server then looks for the same person. A possible match is listed with the reasons for a person to decide: open the existing record, or confirm this is someone different and register anyway. An exact identifier match cannot be overridden: the existing record must be used.
- **Appointments:** a day at a time (previous/next day): who is coming, when and in what state. Staff who manage appointments can book an open time for a patient (patient search, facility, day, time, reason), confirm a request, cancel with a reason, or mark a no-show; staff who manage queues check an arrival into an open queue at the appointment's facility with a priority. The server decides every rule (a time taken meanwhile, a no-show too early); its message is shown and stays on screen after the list reloads.
- **Online bookings:** times that patients pick on the website or in the patient app. They stand among that day's appointments, marked "Booked online, not confirmed", and the top of the page says how many wait on any day. Reception (people who manage appointments) confirms or declines one with a reason the patient can read, then says which patient it is: a similar one that is suggested, a patient number, or a new registration. That makes the appointment. Doctors and nurses see who comes and what for, without the phone number or date of birth.
- **Queues:** the list of queues at your facilities and today's board (who is waiting, called, in service; most urgent first; refreshes every 20 seconds and after every action). Staff with queue permission can call, start, complete or mark a patient as left (with confirmation), and add a walk-in with a reason and priority. If someone else already moved a ticket, the server's reason is shown and the board reloads.
- **Vital signs:** from a patient (or from the queue board) record temperature, pulse, blood pressure, respiratory rate, oxygen saturation, weight, height, glucose and pain score against the patient's open visit (or start one if the role may), with the most recent readings listed. Limits only catch typing slips; they are not clinical normal ranges. If the connection drops while saving, what was typed stays on screen and the person is told to check the list before sending again (a reading must never be silently duplicated or lost).
- **Offline mode (phone app only):** keeps today's patients for one facility on the phone so vital signs can be recorded, new patients registered and booked appointments checked in without a connection, then sends them when online. Set-up is: ask for approval (someone else with permission must approve the phone), collect the device token, choose a 6-digit PIN, load today's patients. Patient data is kept in one AES-256-GCM encrypted file whose key is in the platform keystore; the token and PIN hash are in the keystore too. The data is locked after 2 minutes in the background, unusable after 72 hours without a sync (the phone must connect first), and erased by: an administrator removing the phone, 5 wrong PINs, deliberately signing out, a different account signing in, or removing it from the Offline screen. An expired login alone does not erase unsent readings. Signing out or switching organization warns first if readings are unsent. Readings that the server could not accept (for example the visit was closed meanwhile) stay in an Outbox with a plain-words reason until a person clears them; nothing is silently dropped. The web build has no offline mode.
- A tested core: API client (error envelope, timeouts, 401 handling), session state, token held in the platform keystore.

**Not in the app yet:** screens for inventory, radiology, the emergency department, theatre, human resources and reports (the server has them); moving a booking to another time; refunds; push notifications. An Android test build has been installed and signed in to on a phone; a build for iPhones has not been tried. The words in Hausa, Igbo and Yoruba await review by a speaker.

## Run

```
flutter pub get
flutter run --dart-define=SALORA_API=http://10.0.2.2:8000/api/v1     # Android emulator -> API on this computer
```

In a browser, to work on the computer layout:

```
flutter run -d chrome --web-port 5000 --dart-define=SALORA_API=http://127.0.0.1:8000/api/v1
```

The API must allow that address: `CORS_ALLOWED_ORIGINS=http://localhost:5000` in `backend/.env`.

Start the API with `php artisan serve` in `backend/` (and `php artisan salora:seed-demo` for labelled demo accounts). A **release** build refuses to start unless `SALORA_API` is an `https://` address.

## Test

```
flutter analyze
flutter test
```

## Structure

`lib/core` (session and app-only code; the API client, config, theme, token store and shared UI live in `frontend/packages/salora_core`, used by the patient app too, and are re-exported here), `lib/features/<area>` (screens and repositories). Screens never call HTTP directly; they use a repository or the session. Tests use a fake server (`test/helpers.dart`), so no network is needed.

## Security notes

- The session token lives in the Android Keystore / iOS Keychain via `flutter_secure_storage`; the half-authenticated "MFA pending" token is kept in memory only.
- **In a browser** the token is in the browser's own storage, which is weaker than a phone's keystore, and a sign-in lasts 8 hours with no automatic sign-out. Add automatic sign-out for unattended computers before a hospital uses the browser version for real work.
- Nothing patient-related is written to local storage or logs by this version (there is no offline cache yet).
- Showing or hiding a screen is not authorization. Never rely on it.

## Approving a phone

A person with the permission `sync.devices.manage` (the Hospital Administrator role has it), who is not the person asking, opens **Phones** on the home screen. It lists phones that are Waiting, Approved or Removed. **Approve** lets the phone collect its token (the person then taps "Check again" on their phone); **Decline** or **Remove** asks for a reason of at least 5 characters, which is kept in the record. A removed phone erases its patient data the next time it connects, and unsent readings on it are lost. The server refuses to let someone approve their own phone, and the screen shows that message.

The same can be done through the API if needed:

```
GET  /api/v1/sync/devices?status=requested
POST /api/v1/sync/devices/{id}/approve      (Authorization: Bearer <admin token>, X-Organization: <organization id>)
POST /api/v1/sync/devices/{id}/revoke       {"reason": "..."}
```

## Live check against a real API

`test/live_sync_smoke_test.dart` plays the whole protocol (enrol, snapshot, offline reading, send, replay, feed, revoke and erase) against a running API with freshly seeded demo data. It is skipped unless `SALORA_LIVE_API` and `SALORA_LIVE_PASSWORD` are given as `--dart-define`s.

## Records screens, biometric unlock and languages

- **Screens:** referrals (sent/received, letter), a patient's prescriptions (slip), counter sales (receipt with discount, VAT, returns), insurance claims (claim form) and pre-authorizations, death recording. Documents are shown from the server's own JSON, section by section; ids are not shown.
- **Biometric unlock** of the offline data (`local_auth`): switched on from the offline screen after the owner confirms once; the PIN always still works; a failed fingerprint never counts towards the wrong-PIN wipe and never erases anything; it is switched off when the phone data is wiped. The phone matches the fingerprint or face; the app never sees or stores it. Not tested on a real device in this build: only the logic is tested with a fake.
- **Languages:** English, Hausa, Yoruba and Igbo for the home screen and the unlock button (`lib/l10n/*.arb`). Other screens are English only. The translations were written without a native-speaker review and must be checked before release.
- **Not built:** push notifications (needs a Firebase project for Android and an Apple developer account for iOS); the iOS build (needs a Mac and Xcode; the project folder and Face ID text are present but nothing was built or run).
