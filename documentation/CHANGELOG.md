# Changelog

## Unreleased

### Security updates in the backend
- **Three packages the backend uses are updated,** because warnings about them were published after the last release: `egulias/email-validator` (4.0.7), `league/commonmark` (2.13.3) and `nette/utils` (4.1.7). Nothing else changed.

### Design overhaul, stage 5: quality check
- **Checked:** every page of the website at 320, 375, 768 and 1440 pixels and the signed-in pages at 375 and 1280, every page of the administration portal at 375 and 1280, and the patient app as a signed release on an Android 15 emulator. The staff app's own test already opens every screen on a small phone with text at double size, on a tablet and on computers.
- **Website, fixed:** the short description on a hospital's page sat in a stray white box; the top bar was too wide for the smallest phones and stood outside the page's column on a computer; "Doctors" had no space above it; cards had more space at the bottom than at the top; the hint in the search box was cut.
- **A tab icon** for the website and the portal.
- **Patient app, fixed:** on the home page, what scrolls under the phone's clock and battery is covered, so they stay readable.
- **Portal, fixed:** "DNS instructions" is large enough to press.
- **New tests:** every screen of the patient app, with long names and full data, on a small phone with text at double size, on ordinary phones and on a tablet; and that its buttons are big enough and named and its words readable.
- **Not checked:** a real phone, a screen reader used by a person, and an iPhone.

### Phone apps that install over the old version
- **A permanent signing key:** the apps made for staging are signed with the owner's key, so a new version installs over the one on the phone. Before, every download had a throwaway key and the old copy had to be removed first. The key is made by the owner and kept as a GitHub secret; the steps are in AZURE_STAGING.md.
- **Release builds:** the downloads are smaller and faster than the test builds were, and other programs cannot look into them. The released staff app also blocks screenshots, because patient data is on its screen.
- **A version number that goes up** with every build, shown in the phone's settings.
- **Checked before it is offered:** an app that is not signed with the owner's key, is a test build or has the wrong number cannot be downloaded. The check also understands the wording of Google's newest Android tools; before, it refused correctly signed apps there.

### The patient app, designed again
- **Home page:** the app opens with the person's next visit (when and where, not what for), a search box, the way to their prescriptions, bills and results, four kinds of care with the website's pictures, places the Salora team has verified, and how booking works. It no longer opens on a form. Nothing on it needs an account.
- **Search** has a screen of its own. It suggests places, specialties, doctors, tests, medicines and towns while the person types (the same suggestions as the website). State and filters are one press away, and the results start near the top.
- **A hospital's page** opens at once with what the list already said. "Book a time" stays within reach at the bottom, and every service has its own "Book this".
- **Booking in three steps:** time, reason, check. Days show how many times are free, times are grouped into morning, afternoon and evening, and everything is shown once more before it is sent. Back keeps what was filled in. Afterwards the app says what has happened and what has not: "Your booking is sent. It is not final until the hospital confirms it."
- **Appointments** have the day and month beside them; one that is over offers "Book here again".
- **My records:** clearer cards. A prescription now says what became of it in a patient's words ("Checked by the pharmacy", "Not accepted by the pharmacy: ask your doctor") instead of the system's word. The website says the same.
- **Movement** is short, the same everywhere, and stops when the phone asks for less. Records never move.
- **Tablets:** lines stay at a readable width.
- No change to the API or the database, and no new packages.
- **Not there yet:** notifications on the phone, because they need a push service.

### The operating theatre in the staff app
- **The menu has "Operating theatre" now,** for the people who work there. It shows one week, one day at a time, with how much is planned on each. Every line says who, which operation and which side, when, in which room, who operates, and where it stands: from "Consent is missing" to "Left recovery". What an earlier day left open stands on top of today.
- **Planning:** the page shows what is in the room on that day while a time is chosen, and says on the button what is still missing. An operation can get another time, room or team until the patient has been signed in. The operation and its side cannot be changed, because the consent belongs to them: it is cancelled and planned again, and the patient agrees again.
- **One page for each operation:** the patient, the allergies, the operation with its side, the safety checks with who and when, and one next step. The three checks (before the anaesthetic, before the first cut, before the patient leaves the room) are ticked line by line; there is no "tick all".
- **Anaesthesia record:** medicines, fluids, readings and events with their time. Readings are typed together, as they stand on the monitor. The app offers names of medicines and never an amount. Nothing written can be changed, and a closed record takes no more lines.
- **Recovery:** five questions make the score. With less than the hospital's least score a patient leaves only with a written reason.
- **What stays in the body** is written down with its serial or lot number, and can be found again by it when a maker calls it back. **What was used** is taken from the shelf with its batch. Medicines are not offered there: they come from the pharmacy.
- **People are told** when an operation of theirs is planned, moved, given to somebody else or cancelled. The notice never names the patient.
- **A recorded death cancels** what was still planned for that patient.
- **Rooms:** people who set up the hospital add, rename and close theatre rooms, without seeing who is operated on.
- **Home** shows the theatre team what is under way, who is in recovery, what is still to come, and a missing consent. A patient's record has "Operations".
- **Demo data:** two theatres with an operation at every step of the way today, others in the next days, day surgery in the eight weeks before, and two new accounts: "Surgeon" and "Nurse Anaesthetist". A demo that exists already gets all of it with the next load.
- **API:** see API_DOCUMENTATION.md. The anaesthesia record takes medicines and readings from the sign-in on; before, only once the operation had begun. No database change.
- **Not in the app yet:** ready-made sets of instruments, printing the operating list, and a graph of the readings.
- The menu words in Hausa, Igbo and Yoruba await review by a speaker.

### Reports in the staff app
- **The menu has "Reports" now,** for the people who may see them. It has up to four parts: Activity, Care, Money and Books. Each person sees only the parts they have the right to.
- **Every number says how it compares** with the same number of days before, in words ("12 more than the 30 days before"). More is not called better or worse: more emergencies is not good news, and more visits may be.
- **Over time:** choosing a number shows it day by day, by week or by month, depending on how long the period is. The exact number is read by pointing, by touch or with the arrow keys, and the same numbers can be shown as a table.
- **Below it** is what the number is made of: visits by kind, appointments by how they ended, beds, stays, waiting times in the emergency department, diagnoses, prescriptions, tests, takings by way of paying, claims.
- **Books:** whether the books agree with the bills, and the balance of every account, for the people who look after the whole hospital's money.
- **For a spreadsheet:** a report is saved with headings and naira that a person can read. This works in the browser; phones cannot save files yet.
- **Days are the hospital's own.** A report used to count days in universal time, so the first hour after midnight in Nigeria belonged to the day before. That is corrected.
- **Home** leads to the reports from "The last 30 days" and "Received today".
- **The time on a record** (payments, entries in the books, supplies from the pharmacy, signed notes, steps of a sample or an appointment) now always comes from the application's clock. It came from the database server's, which can stand in another time zone. No database change.
- **Demo data:** the eight weeks before today are filled with invented visits, tests, medicines, stays, emergencies, bills and payments of 24 invented people, so that the reports have something to show. A later load adds only the days since the last one. On a slow server the load stops in good time and says how many days are still to come; loading again adds them.
- **Not in the app yet:** reports for one doctor or one ward, printing, reports sent by e-mail, and choosing a report's own columns.
- The menu words in Hausa, Igbo and Yoruba await review by a speaker.

### Staff and HR in the staff app
- **The menu has "Staff" now,** for the people who manage staff. It has five parts: Today, Roster, Leave, People and Training.
- **Today:** who is planned and whether they have come, who is here without a shift, who is on leave, and what waits: requests for leave, licences and certificates that ended or end within 60 days.
- **Roster:** one week, every person and every day at a glance; on a phone, one day at a time. Several days are planned in one go. Days that are not possible (another shift, leave) are left out, and the app names them. A shift is cancelled after a question. Somebody whose leave was approved after the shift was planned is marked, because somebody else has to be found.
- **Leave:** a request shows how many working days it takes, what is left of the allowance, and how many shifts fall into it. Declining needs a reason, which the person reads. Nobody decides about their own leave.
- **People:** everybody who works here, found by name or by what is missing. The page of a person has their record, licence, shifts, leave, certificates and appraisals. The licence number is shown only there.
- **Training:** certificates that are missing, have ended or end soon, written down from the list. Courses and public holidays are kept here too.
- **Appraisals:** written over time, handed over when they are ready, then read and confirmed by the person. Nobody appraises themselves.
- **Everybody has "My work" now,** under a new heading "For you": clock in and out, their own shifts, leave, certificates and appraisals. Asking for leave shows what it costs before it is sent.
- **People are told:** about new and cancelled shifts, about the answer to their request, and about an appraisal; the staff office is told about a new request for leave. The notice leads to the page and never says what kind of leave it is.
- **Home:** the staff office sees who is here and what waits. Everybody sees whether they are clocked in and their next shift.
- **API:** see API_DOCUMENTATION.md. The list of staff no longer contains licence numbers. No database change.
- **Demo data:** staff records, a roster for this week and the next two, people at work, leave at every step, an ended licence, missing certificates, and appraisals. The public holidays are only those of Nigeria with a fixed date. A demo loaded before this gets it all the next time the button is pressed.
- **Not in the app yet:** pay, swapping shifts between colleagues, copying a week, correcting a forgotten clock-out, clocking in only when at the hospital (anybody who is signed in can clock in from anywhere).
- The menu words in Hausa, Igbo and Yoruba await review by a speaker.

### Emergency in the staff app
- **The menu has "Emergency" now.** The board shows everybody who is in the department: first who has not been triaged, then the most urgent, then the one who waited longest. It looks for changes every 30 seconds but never moves by itself while somebody reads it.
- **Somebody arrived:** find the patient, or write a short description when nobody knows who it is. Nobody waits for a registration. Who it is can be said later; the page asks for a second look, because that cannot be changed afterwards.
- **Triage:** red, orange, yellow, green or blue, always with the word for it, and what was found. Every triage is kept and stays visible, so it can be seen that somebody got better or worse.
- **The doctors of the place are told at once** when somebody is triaged red and no doctor is with them yet. The notice does not name the patient and leads to the board.
- **Treating:** a doctor takes a patient with one press; a nurse says which doctor. Vital signs, notes, prescriptions and requests for X-rays are written from the page of the visit, with the allergies always beside them.
- **Resuscitation:** what is done is written down minute by minute with few presses. Medicines are offered by name only, never with a dose. Nothing that was written can be changed; a mistake is corrected with another line.
- **Leaving:** home, a ward (with a bed), another hospital, left before being seen, or died. Only what is possible at that moment is offered, and the page asks before it ends the visit. A death is recorded by a doctor with its time.
- **Home** shows who waits and how urgent, and leads to the board. **A patient's record** shows their emergency visits.
- **Changed rules:** one person cannot be on the board twice at the same place. A visit cannot end while a resuscitation is under way. Doctors and nurses can now read the allergies and history of somebody who was brought in to, or admitted at, their place, also when that person was registered at another branch; before, they could not.
- **API and database:** see API_DOCUMENTATION.md. One new column, `ed_visits.encounter_id`, may stay empty.
- **Demo data:** seven people a day: one at every step, one nobody knows, brought in by the police and resuscitated, and two who left. A demo loaded before this gets them the next time the button is pressed.
- **Not in the app yet:** target waiting times for each colour (each hospital has to decide them first), taking back a visit that was entered by mistake (it is ended as "Left before being seen"), a screen for the wall of the waiting room.
- The menu words in Hausa, Igbo and Yoruba await review by a speaker.

### Radiology in the staff app
- **The menu has "Radiology" now.** The imaging department sees every request with what it waits for: to be examined, under way, the report, the signature. The most urgent stands first, then the one that waited longest. Doctors see what they asked for and which reports are ready.
- **Doctors ask for an X-ray or a scan** from an open visit or from the page of a hospital stay: which examination, how soon, and why. Allergies and what was asked for already stand beside the form, and it says how the patient prepares. For examinations with radiation the question about pregnancy has to be answered.
- **The examination:** book a time, compare the patient's name and date of birth before it begins, attach pictures or documents, finish. A file of the wrong patient can be taken back with a reason, until a report was written from it.
- **The report** is written beside the pictures. What it means stands above what was seen, because the doctor reads that first. A draft can be kept; only the department sees it. A signed report is corrected with a reason, which stands above it, and the earlier versions stay readable.
- **People are told:** the department when an examination is needed immediately, the doctor when a report is signed or was corrected. The notice leads to Radiology and never contains anything about the patient.
- **Examinations and prices:** a list everybody who works with them can read. The administrator adds, changes and withdraws examinations; a new price counts from the next request.
- **Home:** the department sees its open requests. **A patient's record, visit and stay** show the X-rays and scans.
- **The menu shows only departments that are part of the hospital's plan.** Before, a doctor in a hospital without a department could open its page and got an error.
- **Fixed:** the second page of a long imaging list could leave out older routine requests.
- **API:** filters and counts on `GET /imaging-requests`, `POST /admissions/{id}/imaging-requests`, `DELETE /imaging-files/{id}`, names and `allowed` on a request, `modules` in `GET /auth/me`. See API_DOCUMENTATION.md. No database change.
- **Demo data:** five invented examinations and a request at every step, one report with a picture and one that was corrected. The picture says "DEMO PICTURE, not a real examination". New account "Radiologist". A demo loaded before this gets it all the next time the button is pressed, and the picture is put back when a restarted test server lost it.
- **Not in the app yet:** taking over the draft of somebody who is away, looking at DICOM files (they are saved for another program), requests for patients of other hospitals. On a phone, pictures cannot be attached.
- The menu words in Hausa, Igbo and Yoruba await review by a speaker.

### Inventory in the staff app
- **The menu has "Inventory" now,** under a new heading "Running the hospital", for everybody who may see stock. It has up to four parts: Stock, Needs attention, Ordering and Suppliers. People who only look see the first two.
- **Stock:** every item with how much can be used, where it is, and how it stands in words: enough, running low, out of stock, expires soon, on order. Expired stock is counted apart, because it must not be used. Search by name or code, or look at one place.
- **The page of an item:** every batch, where it lies and until when it can be used, and what happened to it, with who did it and why. From here stock is moved to another place, counted again, or asked for.
- **A count is corrected by writing what is really there.** The app works out the difference and says it ("This takes 3 boxes out of the book") before it is saved, with a reason and a note.
- **A hospital can enter the stock it already has when it starts,** with batch and expiry date. Before this, stock could only come in through an order, so the shelves of a new hospital could not be written down at all.
- **Needs attention:** what expired, place by place, to be taken out of the book after it was taken off the shelf; what is running low, to be asked for in one go (what is on order already is left out); and what expires within 90 days.
- **Ordering:** somebody asks, somebody else approves, the order goes to a supplier, somebody else approves that too, and the goods are received. Every page says who has to act next. Nobody can approve their own request or order, and the page says so.
- **Receiving goods:** people write what they counted, with the batch and the expiry date as printed on the pack ("08/2027" is understood, and shown as a full date). One item can come in several batches. What did not come stays open on the order. Nothing is filled in beforehand, so that nobody confirms a number they have not counted.
- **Home:** "Running low" and "Batches expiring soon" lead to these pages. People who approve supplies see how many requests and orders wait for them.
- **Changed rule:** when an order that came from a request is cancelled, the request can be ordered again. Before this it stayed "ordered" for ever, although nothing was coming.
- **API:** `GET /inventory/overview`, `GET /inventory-items/{id}`, `GET /purchase-requests/{id}`, `GET /purchase-orders/{id}`; names and `allowed` on requests and orders; names on stock movements; `POST /stock-adjustments` takes a new batch. See API_DOCUMENTATION.md. No database change.
- **Demo data:** a central store and a ward cupboard with gloves, syringes and the like, two invented suppliers, and a purchase at every step: waiting for a decision, approved, to be approved as an order, half delivered, finished. New account "Inventory Manager"; the Hospital Administrator approves. A demo loaded before this gets it all the next time the button is pressed.
- **Not in the app yet:** counting a whole store in one session, closing a place, sending an order to the supplier (it is approved here, but someone still has to send it), returning goods to a supplier.
- The menu words in Hausa, Igbo and Yoruba await review by a speaker.

### Online bookings in the staff app
- **A time that a patient books on the website or in the patient app is now found in the staff app.** Before, it waited only in the hospital's own page of the admin portal, so a doctor who opened Appointments on that day saw nothing.
- **Appointments** shows online bookings among that day's appointments, in the order of the clock, marked "Booked online, not confirmed". The top of the page says how many wait on any day and when the first one is, because a patient often books for a day nobody has opened yet. When online bookings cannot be loaded, the page says so instead of looking empty.
- **Reception answers in the app:** confirm the time or decline it with a reason the patient can read, then say which patient it is. The page suggests similar patients, takes a patient number, or registers a new patient, and asks once more before a second record is made for somebody similar. That makes the appointment.
- **Doctors and nurses** see who comes, when, and what for. They do not see the phone number or date of birth, and cannot answer: that did not change.
- **Home** counts the online bookings that wait, for the people who answer them. The notice about a new booking leads to the appointments.
- **API:** `GET /appointments/online`. No database change.
- **Demo data:** a second online booking, from an invented person who has the app but no patient record, so that registering somebody from a booking can be shown. A demo loaded before this gets it the next time the button is pressed.
- **Admin portal:** the demo card says where patients' bookings are found. A platform administrator still does not see them: they belong to the hospital.

### Prescribing in the staff app
- **A doctor can prescribe in the app now,** from a visit, from the page of a hospital stay, or from the medicine chart. One prescription can hold up to 20 medicines.
- **What matters is beside the form all the time:** the patient's allergies, and what they take already as far as this hospital knows. The page says so when either could not be read, and asks the doctor to ask about medicines from elsewhere.
- **Medicines come from the hospital's own list** as the name is typed, with form and strength. One that is not on the list can be prescribed as it is written; the page then says that only its name is compared with the allergies.
- **When a check finds something, nothing is prescribed yet.** An allergy, a medicine the patient already takes, or a dangerous combination is shown in words. The doctor changes the prescription or writes why it is right (at least 15 characters, kept with the prescription). Choosing another medicine clears earlier findings and reasons. A lesser interaction does not stop the prescription but has to be read.
- **Controlled medicines** need the number of days and the exact quantity, and cannot be repeated.
- **Stopping one medicine:** any doctor at the facility can end a single medicine with a reason, also after the pharmacy gave it out and also one from before the stay. The other medicines on the prescription go on. The ward no longer gives it, the pharmacy gives out no more, and it no longer counts as something the patient takes. A nurse can still write down a dose given before it was stopped. Before this, only a whole prescription could be cancelled, only by the person who wrote it, and only until something had been given out.
- **A page for each prescription:** how far it is, why the pharmacy refused it, how much was given out, who stopped what and why, repeats left, and what this person may still do: change, repeat, stop, cancel, or show the slip. One that the pharmacy refused can be written again, starting from what was refused, with the pharmacist's words on the page.
- **Prescriptions are listed by medicine** on the visit (which showed only a number before), and in the patient's record.
- **Prescribing during a hospital stay works after the visit was closed.** The server opens one visit for the ward the first time it is needed and closes it when the stay ends.
- **Pharmacy:** a stopped medicine is marked, is not screened and cannot be given out. When every medicine was stopped before anything was given out, the prescription leaves the queue.
- **Patients** see "Stopped on ...: do not take it any more" on the website and in the patient app. They do not see the doctor's reason.
- **Fixed:** the list of prescriptions in a patient's record showed "Prescription" on every line, because the app read a field that the server does not send.
- **API:** `POST /admissions/{id}/prescriptions`, `POST /prescription-items/{id}/stop`, and more on each prescription (`allowed`, `prescriber_name`, `rejected_because` and others). See API_DOCUMENTATION.md. **Database:** two small migrations (three columns on `prescription_items`, one on `admissions`).
- **Demo data:** a prescription that may be repeated three times, one the pharmacist sent back with a question, and a ward medicine that was given once and then stopped. A demo loaded before this gets the first two the next time the button is pressed, and the third with the next stay.
- **Not in the app yet:** ready-made sets of medicines, doses worked out from weight or age, and ordering laboratory tests from a visit.

### Nursing on the wards in the staff app
- **The Wards page has four parts now:** Beds, Medicines, Rounds and Handovers. Each person sees the parts they work with; someone who only runs the beds sees the page as it was.
- **Medicines:** bed by bed, what is ordered for each patient, with allergies first and when each medicine was last given, by whom. Give, refuse, hold back or miss a dose in a few presses; the button says exactly what will be written ("Record: 1 g given now") and nothing is chosen beforehand. From one patient's chart "Next" leads to the next bed.
- **The chart of a stay:** what is ordered now, what was stopped and why, what was ordered before the stay, and everything recorded. A wrong entry is corrected with a reason, and both stay readable.
- **The app never says that a dose is due or late.** How often a medicine is given is written in words by the doctor ("when in pain"), so the app says when it was last given and leaves the judgement to the nurse.
- **Two nurses cannot give the same dose by accident.** If a colleague recorded the medicine while the form was open, nothing is saved: the newest entry is shown and the nurse decides.
- **Controlled medicines** need a second person who types their own password, or a written reason why nobody could watch. Before this, a name was enough and nobody confirmed it.
- **Ward rounds:** start one, see for each patient what was planned last time, write what was found and the plan, mark who should be seen again, and end it. Ending names who was not seen. The notes are also on the page of the stay.
- **Shift handovers:** one patient after the other, in the usual four parts (situation, background, assessment, what to do), starting from the last text if wanted. How closely a patient must be watched is chosen every time, never filled in. Before sending, the app names patients left out. The next shift reads it with high risk first and confirms it; whoever wrote it cannot.
- **API:** `GET /wards/{id}/medicines`, `GET /admissions/{id}/medicines`, `GET /admissions/{id}/round-entries`, `GET /medication-administrations/witnesses`, and names and beds on rounds and handovers. **Changed rules:** a witness needs `witness_password`, and a controlled medicine that is given needs a witness or a reason. See API_DOCUMENTATION.md. No database change.
- **Demo data:** what is ordered for the four patients in beds, doses given, refused, missed and corrected, a round that is finished and one that goes on, and a handover on every ward, one of them waiting to be received. New account "Night Nurse", so that one person can hand over to the other and watch a controlled medicine being given. A demo loaded before this gets it all the next time the button is pressed.
- **Not in the app yet:** writing a prescription. A doctor cannot order a medicine in the staff app, only through the API, so in a real hospital the ward list stays empty until that screen exists. Also nursing assessments, fluid charts and care plans.
- The menu words in Hausa, Igbo and Yoruba await review by a speaker.

### Wards and hospital stays in the staff app
- **New place in the menu, "Wards",** for people who admit, see patients or nurse. One ward at a time, every bed with who is in it, the responsible doctor, the day of the stay, and whether an empty bed is free, being cleaned or out of use and why. "Beds occupied" and "Beds by ward" on the dashboard lead there.
- **Admit a patient** from a free bed, from the patient's record, or by completing a visit as "Admitted" (the visit stays linked). The form shows allergies, only the free beds, the price per day, and the doctors who work at that facility.
- **A page for a stay:** reason, responsible doctor, beds used, bed charges so far, and what to do next: move, discharge, record vital signs, open the record. A discharge names how the stay ends; nothing is chosen beforehand, and it asks once more before it ends the stay. Only a doctor can discharge someone who died, with the time of death.
- **Beds:** ready after cleaning, out of use with a reason, back in use. Administrators add wards and beds, set the price per day, and close or open a ward.
- **The board does not move by itself.** It looks for changes every minute and offers "Show it as it is now". A bed someone else took a moment earlier is refused, and nothing typed is lost.
- **Private by default:** the reason for admission is not on the board, and people who may not see patients (a facility manager, for example) see that a bed is occupied but not by whom.
- **The patient's record** says "In hospital" with the ward and bed, and lists earlier stays.
- **Fixed, recording a death:** two of the four places in the form, "In this facility" (chosen beforehand) and "Brought in dead", were words the server refuses, so those deaths could not be recorded in the app. The places are now the server's own (on a ward, in the emergency department, in a clinic, on the way, at home, elsewhere), and none is chosen beforehand. A test compares the app's words with the server's.
- **Fixed, allergies:** scrolling down a patient's record and back made the allergy box say "Checking…" again. It now stays.
- **API:** `GET /wards/{id}`, `GET /admissions/attending`, and names on the admission answers, see API_DOCUMENTATION.md. No database change.
- **Demo data:** three wards with a price per day, four patients in beds who stay for different lengths of time, one bed being cleaned and one out of use. A later day shows stays that ended beside stays that go on. A demo loaded before this gets the new wards the next time the button is pressed; a ward a visitor closed stays closed.
- **Not in the app yet:** putting bed charges on a bill.
- The menu words in Hausa, Igbo and Yoruba await review by a speaker.

### Administration portal: an ended sign-in leads to the sign-in page
- **Fixed:** opening the portal after a sign-in had ended showed "Something went wrong" instead of the sign-in page, and pressing "Try again" did not help. The page tried to delete the old cookie, which Next.js allows only when a form is sent. The old cookie now stays until the next sign-in replaces it; it opens nothing, because the API no longer accepts it.
- The same happens when a sign-in ends while a page is loading its data. A server that cannot be reached still shows the error page and does not sign anyone out.

### "Load demo data" in the administration portal
- **One button on the Organizations page** creates the demo hospital if there is none, or fills the one that is there, and gives it a fresh 72 hours. The first time it shows the sign-in addresses and one password, once. A tick box gives the demo accounts a new password and signs everyone out of the demo.
- **Work in every department:** 13 invented patients, two queues with people waiting, visits with readings, notes and prescriptions, a referral, laboratory requests at every step with two dangerous values, bills and payments, two people in beds, three emergencies, appointments, booking requests, a website address waiting to be proved, and a patient who can sign in on the website and in the patient app.
- **A new day each day.** Loading again on the same day adds only what has run out, such as appointments still to come. On a later day the open work of the invented patients is finished the ordinary way and a new day starts, so no screen is empty in front of a client. Records a visitor made are left alone.
- **No other hospital can be touched.** The demo hospital is recognised by its own accounts and its demo mark together.
- **A part that cannot be loaded** (a visitor switched a test off, say) is named in the answer; the rest is still loaded.
- **On a server marked as production** (staging is one) the button fills a demo that is there but never creates one: the first is made with `php artisan salora:seed-demo --allow-production`.
- **Command:** `salora:seed-demo` loads the same data and has `--refresh` and `--new-password`. It is also several times faster.
- **Portal on a phone:** a tick box stays beside its words, and lists of names and values are stacked instead of squeezed.
- **Left out on purpose:** a live connection key for an outside system, and a website address shown as working.

### Laboratory worklist in the staff app
- **New place in the menu, "Laboratory",** for people who collect, receive, enter or verify. It shows what each request is waiting for, most urgent first, with a count for every step and for overdue work. Typing or scanning a request or tube number opens that request.
- **One page for a request:** patient, tests and samples together. Record the collection (the numbers for the tubes come back), receive or reject a sample, enter results, verify or send back, correct a value with a reason, and cancel a test.
- **Safety rules stay on the server and are now explained before someone types:** a test without a passing quality control says so and offers to record one, and the person who entered a result is told that someone else has to verify it. A critical value is confirmed in words straight after saving. A large change from the last result has to be read before it is verified.
- **Culture reports** (what grew, which medicines work) and a **quality control** page.
- **The list does not move by itself.** It looks for changes every minute and offers "Show the new list", so a row never moves under someone's finger.
- **Dashboard:** the laboratory figure counts all open requests and says how many are overdue.
- **Fixed, API:** page two of the laboratory worklist could leave out older routine requests, and requests made in the same second. Every request now appears exactly once.
- **API:** new filters and fields on `lab-requests` and `lab-quality-controls`, see API_DOCUMENTATION.md. No database change.
- **Not in the app yet:** ordering tests, editing the test catalogue, sending a test to an outside laboratory, results from instruments, and cancelling a whole request at once.

### Design overhaul, stage 3: the hospital workspace and the administration portal
- **Staff app on a computer:** it is now a workspace with a menu at the side, a patient search in the top bar on every page (Ctrl K), notifications, and a red button while a critical result waits. Phones keep the phone layout.
- **A dashboard for each role:** what is waiting, today's appointments, laboratory requests, prescriptions, invoices, beds, emergency, low stock, money received and the last 30 days. Everything comes from the hospital's own records and follows the person's permissions. A number that could not be loaded says so instead of showing 0.
- **Lists are tables** on a computer: patients, appointments, queues, visits, laboratory, pharmacy, billing, records and phones. On a phone they are cards, as before.
- **Patient record on one page:** identity and allergies first, then visits, vital signs, laboratory, appointments and prescriptions.
- **Allergies are always in view** on the patient, visit, prescription and dispensing pages, for people who may read them. "Could not be loaded" is never shown as "none recorded". Where a medicine is approved or given, the box also says that the automatic check compares names and ingredients only (ADR-025).
- **New screen: critical results,** with the patient, the value and an acknowledgement note. It uses the existing API.
- **Registration** has two fields to a row on a computer, so it fits on one screen.
- **Typed words are kept:** going back or choosing in the menu asks first when a form has unsaved words.
- **Administration portal:** a menu with icons that marks the open page and becomes a drawer on a phone, tables that become cards on a phone, its own confirmation box with "Cancel" first, a loading outline, and an error page.
- **Fixed, laboratory report:** a result with no reference range was shown in red as if it were abnormal. It now says "No reference range". Flags are written in words ("High", "Critically low") instead of codes. The report names the patient and the tests still to come, and shows culture results (what grew, which medicines work), which were left out before.
- **Fixed, appointments:** a day with more than 50 appointments showed only the first 50.
- **API:** the laboratory worklist and the critical results list also say which patient each row is about. Only people who may see patients get this.
- **Unchanged:** permissions, addresses, database, and what is sent when something is saved.

### Marketplace website: photos, one short film and movement
- **Photos:** fourteen, on the home page, the headings of the search and care pages, and the sign-in page. They are free stock pictures kept in the project, each with its source and licence in `documentation/DESIGN_ASSETS_AND_ATTRIBUTION.md`. None is on a listing, profile or record, and "How this site works" tells visitors that they do not show places or people on Salora.
- **Film:** five silent seconds in a new home page section, "Care that comes to you", with a pause button. It is fetched only when in view, and does not start by itself for people who ask for less movement, save data or are on a slow line.
- **Movement:** pages fade into each other, a tile's photo grows into the next page's heading, home page sections and the first search results settle in, and menus and the filter sheet slide. A patient's records and mistake messages do not move. People who ask for less movement get none, and nothing depends on a script to be visible.
- **Size:** each photo is under 60 KB, only the size a screen needs is fetched, and phones skip the ones they do not show. Pictures may be kept by the browser for a month.
- **Hosting:** the marketplace image now includes the `public` folder.

### Design overhaul, stage 2: the marketplace website
- **Home page:** one large panel with a drawn map of Nigeria, the search hanging over its edge, popular searches, four main kinds of care as tiles and the other eight as a list, verified listings, how booking works.
- **Header and menu:** an "Emergency 112" button on every page; the More menu has two columns.
- **Results pages** (hospitals, doctors, tests, medicines, saved, search): the main search is at the top and always in view, other filters are beside the results or in a sheet on a phone, and every result uses the same card with its price and buttons in one place.
- **Profiles:** hours today, consultation price, number of doctors and insurance in one row at the top; what happens next beside the booking button.
- **Booking a time:** on one page, with days as calendar tiles, times grouped by morning, afternoon and evening, and a summary that fills in while choosing.
- **Account:** calendar tile for the next visit; sign-in and registration say what an account is for.
- **Fixed:** after a mistake in the booking or request form, the chosen service and doctor went back to the first choice without saying so. A request could then be sent without them. They are now kept, with tests.
- **Unchanged:** addresses, API calls, what is sent to hospitals, and the wording about verification. Pages still work without JavaScript.

### Design overhaul, stage 1: one design system
- **New colours everywhere:** violet and indigo on a pale violet page, measured from the picture the owner chose. They replace teal and blue on the marketplace and in both phone apps, and the administration portal now matches them.
- **Shared values:** colours, sizes, spacing, corners and shadows are in `tokens.css` on both websites and in the shared phone app theme. Tests check that they stay the same and that words can be read on every background.
- **Controls:** buttons have their own look when hovered, pressed and unavailable (no longer just faded). Fields, cards, tables, status labels and messages follow one style.
- **Portal:** white sidebar, the marketplace's font, tables on cards, and a clearer sign-in page.
- **Guide:** `documentation/DESIGN_SYSTEM.md`. Screen layouts change in the next stages; what each screen does is unchanged.

### Security update: date library
- **Security:** `nesbot/carbon` 3.17.0 (two advisories published on 26 December about slow parsing of very long dates, which also stopped CI at its `composer audit` step).

### Phone apps: clearer names and simpler downloads
- The patient app is now called "Salora Patient" on the phone, next to "Salora Staff".
- CI offers `salora-staff.apk` and `salora-patient.apk` directly. Before, both downloads were zips holding a file with the same name, `app-debug.apk`.

### Websites: development error about eval()
- The admin portal and the marketplace no longer show "eval() is not supported in this environment" when run with `next dev`. The security rule allows `unsafe-eval` there only, because React's development tools need it. Built sites send the same rule as before; a test in each site checks it.

### Staff app redesign
- **Every screen** now has the same look as the patient app and the website: grouped home tiles, cards, and a status that is always written in words as well as coloured. What people can do, permissions and API calls are unchanged.
- **Safer to read:** the patient's name, record number and date of birth head the vitals, visit, dispensing and lab-list screens (name and record number on an invoice); allergies come before any button on the patient screen; abnormal lab results are highlighted with their reference range; the unit of every vital sign shows before typing; emergency and urgent tickets are outlined in a queue; recording a death is last and quiet.
- **Small additions:** tap the date in Appointments to open a calendar; a patient opened from a queue shows their date of birth and sex; the offline vitals screen shows the visit's time in local time.
- **Shared design parts** for both phone apps are in `frontend/packages/salora_core/lib/parts.dart`.
- **Tests** open every main screen on a small phone with text at double size, on a tablet, and on a normal phone for contrast, button size and button names.
- **Not done:** not tried on a real phone. The new Hausa, Igbo and Yoruba words need a speaker's review.

### Patient app redesign
- **Find** now searches places, doctors, medicines and tests, with kinds of place, "Can be booked here", "Verified" and "Emergency services" as filters. Hospital pages show services with how to prepare, doctors, the week's hours, insurers and directions. The next visit is shown large, and a booking shows how far it has got.
- **Shared theme** (`frontend/packages/salora_core`) uses the website's colours, so the staff app changes colour too; its screens are otherwise as they were. A test measures the contrast of every tone.
- **Needs the new API** for doctors; against an older one that search shows an error and the rest works.

### Marketplace website redesign
- **New look** for every page: teal and blue on a light page, Plus Jakarta Sans, one set of icons, cards, forms and buttons (all in `marketplace-web/src/app/globals.css`). The menu is a drawer on phones, and filters are a sheet on phones and a sidebar on wide screens.
- **New pages:** one search over everything (`/search`) with suggestions while typing, doctors and a doctor's page, insurers, saved places (kept in the browser only), and pages for ambulance, home care, telemedicine and health packages that show only what facilities list and say what Salora does not do.
- **Clearer:** listings say "Verified listing" or "Not verified yet"; results show today's hours (verified listings only), services and the lowest consultation price; bookings show how far they have got; the account page starts with the next visit.
- **API:** `GET /public/doctors`, `/public/insurers` and `/public/suggest`; `bookable` on facilities; `max_price_minor` and `sort` on services; a few more fields on cards. No migration. **Deploy the API before the website.**
- **Not included, because there is no data or it needs a decision:** ratings and reviews, photos and logos, distance, a map of results, amenities, notifications to patients.

### Patient accounts, online booking and payment, patient app
- **Patients** can register (18 or over), find a hospital, pick one of its real free times, pay online when the hospital asks for it, and see their appointments, prescriptions, bills and released lab results: on the marketplace website (`/account`) and in a new Flutter app (`frontend/apps/patient_app`).
- **Records open only at the desk:** the patient shows a 10-minute code, reception checks their ID and types it in (staff app: patient > Patient app). A booking never opens a record.
- **Hospital side:** online booking is off until a hospital turns it on. Admin portal: Bookings (confirm or decline a set time, then say which patient it is, which makes the appointment), Booking refunds, Online booking (switch, prices, linking doctors to their schedules). Receptionists see set-time bookings only. Staff app: "Release to patient" on a verified lab result (new permission `lab-results.release`: Doctor, Organization Owner).
- **Platform side:** Marketplace listings page (review; the hospital's own payment account, which only the platform can set).
- **Payment** goes through Paystack to the hospital's own subaccount. **Tested only against a pretend provider, never the real one.** Refunds are made by the hospital and recorded by hand.
- **Shared Flutter code** moved to `frontend/packages/salora_core`; the staff app re-exports it.
- **Behaviour change:** the `sanctum` guard accepts staff accounts only; patients have their own guard. The privacy notice is version `v2`.
- An independent review before release found ten problems, all fixed with tests where one could be written: a moved booking could free a time someone else held; money arriving after a booking ended could go unnoticed (new hourly job `patient-bookings:find-late-payments`); cancelling a matched, paid booking did not list the money to be returned; bookings now follow their appointment when staff move or cancel it; staff can call off a confirmed booking before it has an appointment.
- **Security:** `guzzlehttp/guzzle` 7.19.1 and `league/commonmark` 2.11.4 (advisories of 17 and 22 December, which also stopped CI at its `composer audit` step).
- Migration `2026_02_27`. **Existing databases must re-run the seeder** for `lab-results.release`.
- **Not done:** a live payment, password reset and phone verification for patients (need an email/SMS provider), notifications, accounts for children, app lock, iOS build.

### Light, colourful look
- **Behaviour change:** the staff app, admin portal and marketplace site are light for everyone; they no longer follow the device's dark mode.
- One shared palette (teal, blue, violet, coral, amber): coloured headers, sidebar, home-screen icons and marketplace tiles. Text meets 4.5:1 contrast; input borders are darker (3:1). Staff app colours live in `lib/core/theme.dart`, the websites' at the top of each `globals.css`.

### Demo expiry and organization suspension
- `organizations.demo_expires_at`; `salora:seed-demo` sets it 72 hours ahead (`DEMO_LIFETIME_HOURS`). Hourly `platform:expire-demos` suspends expired demos (data kept). `POST /platform/organizations/{id}/demo/extend` renews a demo.
- **Admin portal:** new Organizations page with Suspend, Reactivate and Extend 72 hours.
- **Security:** Symfony components updated to 7.4.27 (`composer audit --no-dev` clean).

### Documents, rescheduling, packages, integration, admin portal and staff app
- **Print layouts** for receipts, prescription slips, referral letters, claim forms and lab reports as safe HTML (`?format=html`); no PDF library.
- **Self-service rescheduling** of public booking requests; SMS to the requester on staff decisions and to patients on appointment moves (queued; delivery needs a provider).
- **Packages:** `max_facilities` / `max_users` limits enforced; plan prices; package invoices and a daily billing command; encrypted tenant export. **Behaviour change:** an organization above its package limit cannot add facilities or people.
- **Integration API:** `POST /payments/status` and `POST /notifications` (recorded and shown on the visitor's status page).
- **Admin portal:** booking-request inbox, organization switcher, package prices, invoices and limits.
- **Staff app:** screens for referrals, prescriptions, counter sales and receipts, claims and pre-authorizations, death recording; biometric unlock of the offline data; Hausa, Yoruba and Igbo for the home screen and unlock button.
- **Not done:** marketplace listings projection into the provider tables (needs the in-process connection design: today it would show a listing twice); push notifications (needs a Firebase/Apple account and keys); iOS build and test (needs a Mac); e-signature; real SMS/email delivery; online collection of package fees; translations beyond the home screen; native-speaker review of the translations.

### Death follow-ups, nursing and HR, prescribing and referrals, laboratory, finance, counter sales
- **Death:** medical certificate of cause of death (data, not a registration), mortuary chain of custody with coroner holds and release rules, next-of-kin contact request (never says why). New permission `mortuary.manage`.
- **Nursing:** fluid balance charts and Braden/Morse/GCS/pain assessments. **HR:** public holidays, leave allowances and balances (working days), training with compliance, appraisals.
- **Prescribing:** repeat prescriptions, controlled-medicine rules, drug-class allergy matching, contraindicated-interaction check at prescribing. **Referrals:** patient consent (or recorded override), attachments, patient notice. **Behaviour change:** a referral without consent or an override reason is refused.
- **Laboratory:** delta checks, opt-in auto-verification (off by default), culture and sensitivity, outsourced tests, analyser result staging.
- **Finance:** VAT (off by default), credit notes, patient deposits, per-payer price lists, deductible and fixed co-pay, claims by line with per-line decisions, remittance import and submission export. **Behaviour change:** invoice balance is now total less credits, payments and insurer share.
- **Counter sales:** posted to the ledger (reversed on void/return), discounts with supervisor approval, optional VAT, partial returns, cash shifts. **Behaviour change:** a paid counter sale can no longer be put on an invoice (it would be charged and counted twice).
- Migrations `2026_02_16` to `2026_02_22`. **Existing databases must re-run the seeder** for `mortuary.manage` and the new chart accounts are created on first use.
- **Not done:** automatic refund payout through a payment provider (the gateway adapter has no refund call), electronic transmission to insurers or HMOs, real analyser protocols (HL7/ASTM) and instrument connections, civil death registration, drug interaction content (the organization loads its own), per-line VAT rates, VAT on counter-sale returns beyond proportional shares, a hospital-wide cash-office (multi-till) reconciliation.

### Wards, theatre, emergency, notifications and reports
- **Bed-day billing:** wards have a daily rate; each calendar day of a stay is recorded once (admission day in, discharge day out, minimum one day) at the rate of the ward the patient was in; the days are put on a draft invoice with `POST /admissions/{id}/bed-days/bill`. New schedule `admissions:accrue-bed-days` (daily 00:15).
- **Ward rounds** and **ward handover** (SBAR per admitted patient, omissions flagged, acknowledged by the incoming nurse).
- **Theatre:** anaesthesia record (timeline, finalize), recovery stage with an Aldrete check before leaving, implant tracking (searchable by serial/lot), consumables issued from stock per case (batch-traceable).
- **Emergency:** resuscitation record (timed, append-only). An unidentified patient who dies: time and cause are held on the visit and the death is recorded when they are identified. **Behaviour change:** closing an ED visit as `deceased` needs `died_at` and a doctor even if the patient is unidentified.
- **Notifications:** in-app notifications (referral received/answered, critical lab result, staff message), email/SMS outbox with a dispatcher (`messages:dispatch`), staff-to-staff messages. New permission `messaging.manage` (outbox). Settings: `MESSAGING_EMAIL_DRIVER` (`mail`|`log`), `MESSAGING_SMS_DRIVER` (`http`|`log`), `SMS_GATEWAY_URL`, `SMS_GATEWAY_TOKEN`, `MESSAGING_MAX_ATTEMPTS`. **The `mail` and `http` drivers have only been exercised against fakes in tests, never a real mail server or SMS provider; the `http` driver is a generic JSON POST, not any vendor's API.** With the `log` driver messages are marked `logged`, not `sent`.
- **Reports:** `/reports/operations`, `/reports/clinical`, `/reports/finance` with JSON or CSV (formula-neutralized), facility-scoped, no patient in any row.
- Migrations `2026_02_13`, `2026_02_14`, `2026_02_15`. **Existing databases must re-run the seeder** for `messaging.manage`.
- **Not done:** real email/SMS delivery verification, push notifications, notifying patients of appointment changes (separate item), dashboards as screens (the API returns the figures), scheduled/emailed reports, theatre consumables are not priced or billed, supplies cannot be returned to stock, per-minute anaesthesia charts or device integration, a recall workflow beyond the search.

### Patient death recording
- **Fixed gap:** discharging an inpatient as `deceased`, closing an ED visit as `deceased` or completing an encounter as `deceased` used to leave the patient record `active`, with their appointments, prescriptions and open encounters still running. All three now record the death (`death_records`) and the patient becomes `deceased` with `deceased_at`, which blocks new encounters, admissions and orders.
- Recording a death closes what was open for the patient: admission discharged (bed released for cleaning), open encounters and ED visits closed, future appointments and waiting-list entries cancelled, undispensed prescriptions cancelled. Counts are kept on the record (`effects`). Lab and imaging in progress finish; invoices are untouched.
- New `POST /patients/{id}/death` (a death outside an admission/visit), `GET /patients/{id}/death`, and `POST /patients/{id}/death/reverse` for a record made in error (new permission `patients.reverse_death`: Organization Owner, Hospital Administrator, Medical Director; reason required, audited; the record is kept and the patient is active again, but cancelled appointments and prescriptions are not restored).
- **Behaviour change:** the three `deceased` routes now need `died_at` and a doctor (`clinical-notes.sign`); nurses recording a death through a discharge or an ED close get 403. **Existing databases must re-run the seeder** to create the new permission; until then nobody can reverse a death record.
- Migration `2026_02_12_000100`.
- **Not done:** the medical certificate of cause of death and any civil registration or notification (no external system; the cause is the doctor's free text, not a coded cause), mortuary and body-release workflow, notifying next of kin, theatre deaths (a surgical case that ends in death is closed as a death through the standalone endpoint), unidentified ED patients who die are not linked to a record automatically after identification, undoing the clean-up on reversal.

### Insurance: pre-authorization, resubmission, claim form, ageing
- **Pre-authorizations** (`/pre-authorizations`): staff record a request to the insurer for a planned service, then the insurer's answer (approved with authorization code, amount and valid-until date, or declined with a reason). A claim can be drawn on an approval (`pre_authorization_id`) and the claims on it cannot exceed it; cancelled and rejected claims give their share back; an approval past its date is expired. Insurers can be set to **require** a pre-authorization (`requires_preauth`), in which case a claim without one is refused.
- **Filing deadline:** an insurer can carry `filing_days`; claims are refused at creation and at submission once that many days have passed since the invoice was issued.
- **Resubmission:** `POST /claims/{id}/resubmit` for a rejected claim creates a new draft that points back at it, with a note on what was corrected. Once per rejected claim (unique index) and at most `INSURANCE_MAX_RESUBMISSIONS` (default 2) in a chain.
- **Claim form:** `GET /claims/{id}/form` returns the claim as the insurer needs it (full member number, invoice lines, authorization). Every view is audited. Diagnosis codes are included only for readers who may see diagnoses.
- **Ageing:** `GET /claims/aging` shows what insurers owe by insurer and age bucket. Claims list gained `insurer_id`, `patient_id` and `number` filters.
- Migration `2026_02_11_000100`. Existing insurers default to no pre-authorization requirement and no filing limit, so existing behaviour is unchanged until a hospital sets them.
- **Not done:** any connection to an insurer or HMO (everything is recorded by staff from what the payer said), electronic claim submission or remittance import, per-line claims and per-line rejection, tariff/price lists per insurer, co-payment and deductible rules beyond the coverage percentage, automatic pre-authorization lookup from a planned order, PDF layout, screens in the admin portal or Flutter app.

### Pharmacy: over-the-counter sales history, voids and receipts
- **API change:** `POST /pharmacy/sales` now requires `payment_method` (`cash`, `card_pos`, `bank_transfer`; a `payment_reference` for the last two), refuses a medicine with no sale price (`no_price`), and numbers the sale (`SALE-000001`). The payment is a record of what was taken at the counter for till reconciliation; it is **not** posted to the ledger and does not create an invoice.
- New: `GET /pharmacy/sales` (history with filters), `GET /pharmacy/sales/{id}`, `GET /pharmacy/sales/{id}/receipt`, `GET /pharmacy/sales/summary` (daily till by payment method, voids and refunds).
- **Cancellation:** `POST /pharmacy/sales/{id}/void` reverses a sale once, inside a window (default 24 hours, `PHARMACY_OTC_VOID_WINDOW_HOURS`). Stock either goes back to the same batches (`restock`, as new `sale_return` ledger movements; the original rows are never edited) or stays out (`write_off`, for medicine that left the pharmacy's control; an expired batch can only be written off). A refund method is recorded when money was taken. Refused when the sale is on a live invoice. Optional policy `PHARMACY_VOID_REQUIRES_OTHER_PERSON` stops the seller voiding their own sale. The void is its own append-only row with a unique index, and is audited.
- Migration `2026_02_10_000100`. Sales made before this release have no number or payment record; they still list, show and can be voided (the refund method is then asked for from the items' total), and the till summary counts them separately.
- **Not done:** the sale is not posted to the ledger or the cash book and is not an invoice (a patient who must be billed is billed by an invoice line from the dispensed item), partial returns of single lines, a cash-drawer shift open/close with counted cash, tax/VAT, discounts, a supervisor-approval step for voids, printing, a screen in the Flutter app.

### Laboratory: ordering and results
- **Ordering:** requests are numbered (`LAB-000001`) and every test line has a due time from the test's turnaround (`due_at`, `overdue`; filter `GET /lab-requests?overdue=1`, also `?encounter_id=`). Ordering a test the patient already has open now stops with `409 duplicate_test` unless `duplicate_override_reason` is given (stored encrypted, audited); completed and cancelled orders never block. New order sets (**panels**): the laboratory authors them (`/lab-panels`), clinicians order by `panel_ids`, and the request records the individual tests. `POST /lab-requests/{id}/tests` adds tests to an open request; `POST /lab-request-items/{id}/cancel` cancels one test that has no results and is not on a live invoice, and closes the request when it was the last open one.
- **Results:** each result value can carry a `comment` (encrypted; also on corrections) that appears on the report. `GET /patients/{id}/lab-results` lists a patient's verified results across requests (current values only; `parameter_id` for a trend series; facility-scoped; audited). The report now carries the request number, patient (name, MRN, date of birth, sex), laboratory, samples, ordering clinician, who verified each test and when, and the tests still pending.
- **Behaviour change:** ordering the same test again for a patient with one still open is refused without a reason, so integrations that re-submit orders must handle `duplicate_test`.
- Migration `2026_02_09_000100`; older requests have no number or due time.
- **Not done:** analyser/instrument interfacing (the adapter contract exists, no instrument is connected), delta checks and auto-verification rules, result printing/PDF layout, reference-range sets shipped with the system (the lab enters its own), notifying clinicians of ready or critical results (no provider; staff use the critical-results list), outsourced/referral lab tracking, microbiology culture and sensitivity workflows, screens in the Flutter app.

### Clinical: diagnoses, prescriptions and referrals
- **Diagnoses:** the same diagnosis cannot be active twice on an encounter (`duplicate_diagnosis`). `PATCH /encounter-diagnoses/{id}` can now change `is_primary`; a status change records who, when and why, and `entered_in_error` needs a reason and is final (hidden from lists by default, never deleted). Only an active diagnosis can be primary. New `GET /encounters/{id}/diagnoses` and `GET /patients/{id}/diagnoses` (history across encounters, facility-scoped, `?active=1` for the current problem list); both audited.
- **Prescriptions:** each prescription gets a number (`RX-000001`) and an expiry (`valid_until`, `PRESCRIPTION_VALIDITY_DAYS`, default 30). The pharmacy refuses to approve or dispense an expired prescription (`prescription_expired`; rejecting one still works; prescriptions issued before this release have no expiry). Issuing now also stops on **duplicate therapy**: a medicine the patient is still on under another current prescription (matched by formulary medicine or identical name, within its course; 30 days assumed when no duration) needs `duplicate_override_reason` (stored and audited), and the same medicine twice in one request is refused. `POST /prescriptions/{id}/revise` (prescriber only) cancels the original and issues a linked replacement atomically. `GET /prescriptions/{id}/document` returns the prescription slip as data.
- **Referrals:** rebuilt as a two-sided workflow. Numbered (`RFL-000001`); the destination is a facility of the organization or an outside provider; self-referral, a duplicate open referral and a referral from a cancelled encounter are refused. Status flow issued, accepted, completed (outcome required), or declined / cancelled (reason required); closed referrals never change; the receiving facility answers (for an outside provider the sending side records the answer) and only the sending side cancels. **Behaviour change:** `PATCH /referrals/{id}` no longer allows jumping straight to `completed`, and `completed` needs `outcome`. New `GET /referrals?direction=incoming|outgoing`, `GET /referrals/{id}`, `GET /referrals/{id}/letter`, `GET /patients/{id}/referrals`. The receiving facility sees the referral addressed to it (reason, patient name and MRN, active diagnoses on the letter) and nothing else of the encounter; everyone else gets 404.
- Migration `2026_02_08_000100` adds the columns; existing rows keep working (numbers and expiry stay empty on old rows).
- **Not done:** notifying the receiving facility or the patient (no provider; staff must open the incoming queue), patient consent to share a referral, drug-class, brand or interaction checking at prescribing (duplicate and allergy screening is by name only; the pharmacy's own screening at verification is separate), repeat/refill prescriptions, controlled-drug rules at prescribing, PDF/print layout (clients lay the documents out), referral attachments, external e-referral exchange, screens in the Flutter app.

### Appointments: stricter rescheduling
- **API change:** `POST /appointments/{id}/reschedule` now needs `reason` (3 to 300 characters). Clients that send only `slot_id` get a 422 and must be updated (the mobile app and the marketplace do not call it today).
- The history entry records the old and new times and the reason; the appointment keeps a `reschedule_count`.
- The same slot is refused (`same_slot`); an appointment whose time (plus the 15-minute grace) has passed is refused (`already_started`: mark it no-show and book again).
- The slot given up is offered to the waiting list, as a cancellation does (nobody is booked automatically).
- Optional hospital policy `SCHEDULING_MAX_RESCHEDULES` (unset = no limit) refuses further moves with `reschedule_limit`.
- **Not done:** patient-initiated rescheduling (self-service), notifying the patient (no provider), rescheduling to a different provider's slot needs no extra approval, reschedule events for marketplace booking requests (the provider booking sync has no "reschedule" status).

### Billing: refund payouts and receipts
- An approved refund now gets a number (`RFD-000001`, per organization) and a payout state (`pending`). `POST /refunds/{id}/payout` (`payments.take`) records that the money went back: method (cash, card terminal, bank transfer, provider dashboard), a reference for anything but cash, who and when; once only. It does not move money and does not post to the ledger (approval already did); it is the operational record and is audited (`refund.paid_out`).
- `GET /refunds?payout=pending|paid` lists what is still to be handed back. Refunds approved before this release count as pending and are numbered when their payout is recorded.
- `GET /payments/{id}/receipt` and `GET /refunds/{id}/receipt` return the document for the patient as data (seller, patient name and MRN, invoice, amounts, method, who received or approved, refunds so far, payout). Built from stored records on every request, so a reprint is current and keeps its number. A refund receipt exists only for an approved refund. Facility restrictions apply (another facility's or organization's receipt is a 404).
- **Not done:** PDF or print layout (the client lays the data out), sending a receipt by email or SMS (no provider), a credit note document and VAT, automatic payout through a payment provider (the gateway adapter has no refund call), cash-drawer shifts.

### Packages, entitlements, tenant export (delivery phase 7)
- Plans now carry `entitlements`; a subscription can carry per-contract overrides. New `Entitlements` service (fail closed). Enforced: custom domain count, deployment model on assignment, webhook registration, mTLS and public-key (signed assertion) authentication, brand colours. Refusals use `package_limit` / `not_in_package`.
- New plan `marketplace` (Marketplace listing: core modules plus `marketplace`); `starter` is displayed as "Standard". **Existing databases must re-run the seeder** to get the plan names, the new plan and the entitlement values; until then every organization is treated as the most restricted package (webhooks, mTLS and extra domains refused).
- API: `GET /organization/entitlements` (package and usage), `PUT /platform/organizations/{id}/entitlements` (overrides, reason required, audited; `platform.subscriptions.manage`).
- `php artisan tenant:export <organization> <dir>` and `tenant:import <dir> [--plan] [--dry-run] [--allow-different-key]`: per-table JSON lines, accounts without passwords, attachments, manifest with checksums; import verifies before and after loading, refuses a different APP_KEY, release, existing organization or accounts, and never merges. `documentation/MIGRATION_RUNBOOK.md`.
- Admin portal: package card on the hospital deployment page; platform Packages page with per-hospital overrides.
- **Not done:** a real model-to-model migration, MySQL round trip, prices and billing, enforcement of user/facility limits, encrypted export.

### Administration portal (delivery phase 6)
- New Next.js app `admin-web` (port 3100): sign-in with the second step, then screens by what the account may do. The API token is kept in an httpOnly, SameSite=Strict cookie (Secure in production); every API call is made from the portal's server, never from the browser. One-time secrets (client secret, webhook signing secret) are shown once in the result of the action and never stored by the portal.
- Hospital: connection health (status, heartbeat age, queue, conflicts), recent events (metadata only, never payloads), credential rotate/retire, webhook register/rotate, conflict resolution, deployment details, domains (add, DNS instructions, check, make primary, suspend, reinstate, remove).
- Platform: connections (create, permissions, suspend, reinstate, revoke), provider profile review, domains (suspend, reinstate), deployments (read-only).
- Identifiers that reach an API path are validated; filters from the address bar are checked against known values; API failures are shown in plain words (a server fault never shows its detail); an expired token ends the session.
- Found and fixed while driving the portal against a real backend: a pending (`next`) credential could not be retired from the page, and hiding the "new credential" form after success would have hidden the one-time secret.
- **Not done:** booking inbox screen for hospitals, package screens (phase 7), organization switcher, browser end-to-end tests in CI, accessibility audit, deployment of the portal. Platform screens are shown to all platform staff and the API refuses what a role may not do.

### Outbound connector and two-instance harness (delivery phase 5)
- `php artisan connector:run [--once]` for a hospital's own deployment: heartbeat, send pending decisions, pull events from the hub's checkpoint, handle each event once (local record of processed ids), acknowledge. It only calls out; the hospital needs no open port. Local tables `connector_state`, `connector_processed_events`, `connector_booking_inbox`, `connector_outbox`.
- Crash safety: a decision is written to the local outbox in the same transaction as the "processed" record and sent with a stable idempotency key, so a crash at any point repeats nothing and loses nothing.
- `connector:publish <file>` publishes the profile and catalogue; `connector:decide` answers a request waiting in the inbox. The default handler (`ManualReviewHandler`) never decides by itself.
- Public booking rate limits are now configurable (`MARKETPLACE_BOOKING_RATE_PER_HOUR`, `..._PER_MINUTE`; defaults unchanged).
- Harness `ConnectorHarnessTest`: two real processes, separate databases, real HTTP.
- **Not done:** TLS and real-network verification, a real hospital scheduler integration, a service/supervisor recipe, an on-premises installer and runbook, a staff screen for the inbox.

### Booking synchronization (delivery phase 4)
- Public requests to externally hosted providers (`POST /public/facilities/{slug}/booking-requests` now serves them too) are stored encrypted in `provider_booking_requests` and queued as a `booking.requested` event in the same transaction; the visitor gets a reference immediately.
- Integration endpoints `GET /bookings/{id}`, `POST /bookings/{id}/decision` (accept, reject, propose) and `POST /bookings/{id}/status` (cancelled_by_hospital, completed, no_show): one decision per booking, idempotent retries, a booking of another connection is a 404.
- Visitor: `POST /public/booking-requests/lookup` finds either kind of request and shows history for provider requests; `POST /public/booking-requests/cancel` withdraws one and tells the hospital (`booking.cancelled_by_visitor`).
- Expiry (`booking.expired` event) and retention purge run in the existing `marketplace:maintain-requests`; `booking_request_history` is append-only.
- **Not done:** payment status, notifications (no provider exists), reschedule, history rows for local requests, a staff-facing decision screen.

### Publication (delivery phase 3)
- `provider_public_profiles` and `provider_service_publications`; integration endpoints `PUT/DELETE /provider/profiles/{id}`, `PUT/DELETE /provider/items/{kind}/{id}`, `POST /provider/items:batch`, `PUT /provider/availability`. Only allow-listed public fields are stored: unknown fields are refused, never silently kept; known-dangerous names (licence numbers, bank details, anything patient-related) are `field_not_publishable`; a doctor needs recorded consent.
- Versioned writes (applied, unchanged, stale). A new profile waits for platform review (`GET /platform/provider-profiles`, `POST .../{id}/review`); the hospital is told by a `profile.review_decided` event. Changing identity or contact fields of an approved profile returns it to review and removes the verified mark.
- The public API now lists, searches and shows published providers hosted elsewhere together with local listings, in the same response shape; availability hints are shown with their time, collapse to "has room", and expire to "ask the hospital" after 6 hours. A suspended or revoked connection disappears from the public; an offline one stays listed but stops accepting online requests.
- **Not done:** projecting existing shared-cloud listings into the new tables (both paths remain live); online requests to externally hosted providers (phase 4); medicine availability for external pharmacies.

### Integration gateway core (delivery phase 2)
- `/integration/v1` (central role only): OAuth 2.0 client-credentials token endpoint (client secret, or `private_key_jwt` with RS256, replay-protected by `jti`), optional mutual TLS (fingerprint believed only from configured proxies), stateless 10-minute tokens re-checked against the live connection and credential on every request (suspension and retirement take effect at once), scopes, per-connection rate limits with `Retry-After`, `Idempotency-Key` on every write (7-day replay store, 409 on a different body), request size and HTTPS rules, strict unknown-field rejection.
- Transactional outbox with per-connection sequence, encrypted payloads, immutable identity; inbox that turns a repeated event id into a no-op; pull (`GET /events`, long poll, `POST /events/ack`) with checkpoint and redelivery; push webhooks signed `Salora-Signature: t=..,v1=..` over the raw body (two signatures during rotation); in-process transport; retry 1, 2, 4, 8, 16, 32, 60 minutes with jitter then hourly; dead-letter after 24 hours into `integration_conflicts`; manual retry restarts the clock; delivery log per attempt (no bodies).
- Heartbeat with `degraded` after 5 and `offline` after 15 minutes; `integration:upkeep dispatch|monitor` scheduled each minute.
- Admin: platform creates, scopes, suspends, reinstates and revokes connections (secret shown once); hospital views its connection, rotates credentials, registers a webhook (https, public hostname, standard port only), sees event metadata (never payloads) and resolves conflicts.
- New tables `integration_connections`, `integration_credentials`, `integration_events`, `integration_webhooks`, `integration_delivery_logs`, `integration_sync_checkpoints`, `integration_conflicts`, plus `integration_idempotency_keys`. New permissions `integrations.view`, `integrations.manage`, `platform.integrations.manage` (granted to `platform_admin`; `integration_admin` already had it).
- **Not done:** publication and booking endpoints, the separate-process connector, real receivers and network delivery, load testing.

### Domains and deployment foundations (delivery phase 1)
- Domain registry: register a hostname for an organization (optionally one facility), prove ownership with a TXT record and routing with a CNAME or address at the environment's edge, then a certificate check; a domain becomes **active** only after both proofs and a serving certificate. Suspend, reinstate, remove (30-day cooling-off), one primary per purpose, retry after expiry. Every transition is audited.
- Host guard: with `SALORA_ENFORCE_HOSTS` on, a request whose Host is neither a platform host nor an active customer domain gets a 404 before any application code. The host is a presentation hint (`GET /api/v1/host/config`), never a way to gain access.
- Edge eligibility endpoint `GET /api/internal/domains/allowed` (shared secret) for on-demand TLS; certificate monitor (valid, expiring, expired, mismatch, untrusted, unreachable) run by `domains:upkeep`.
- Deployment roles (`SALORA_ROLES`, `hms` and/or `central`), deployment instances and environments, hospital "Deployment" and domain endpoints, platform domain and deployment endpoints, branding setting. New permissions `deployment.view`, `domains.view`, `domains.manage`, `platform.domains.*`, `platform.deployments.manage`.
- `organization_domains` replaced by `tenant_domains`; new `deployment_instances`, `deployment_environments`, `organizations.deployment_instance_id`.
- **Not done and not verified:** real DNS lookups and real certificate issuance against a real edge (staging only), the integration gateway, publication, booking synchronization, the outbound connector, the admin portal. See `DEPLOYMENT_ARCHITECTURE.md` section 16.

### Design: private domains, independent hosting and marketplace integration
- Added `DEPLOYMENT_ARCHITECTURE.md`, `INTEGRATION_API.md` (the `/integration/v1` contract), `INTEGRATION_SEQUENCES.md` (13 sequence diagrams, all parsed with the Mermaid parser), a proposed database extension, a test plan with named scenarios, and proposed decisions. Design only: nothing implemented, nothing verified, nine open decisions listed for the owner.

### Marketplace website (Next.js)
- `marketplace-web/`: the public site for Nigeria: search hospitals, clinics, pharmacies and laboratories, listing pages, medicine and test search, booking request with an unverified-request warning, request status, privacy and about pages, robots and sitemap, security headers. No cookies, analytics or third-party scripts. 57 tests (including accessibility checks) and a smoke script, and a real booking sent and checked through the running site against a demo API.
- Backend: `salora:seed-demo` publishes two labelled DEMO listings (a verified hospital with services, a doctor and medicines, and an unverified clinic).

### Billing in the staff app
- Invoice lists (to collect, drafts, all), building a draft (services, other charges, discount), issuing, voiding, and taking cash, card or transfer payments with a retry-safe idempotency key. Backend: the invoice list names the patient. Checked against the real API (kobo arithmetic, a replayed key recognised, a reused key for a different payment refused, an overpayment refused, a paid invoice not voidable). 229 app tests.

### Pharmacy in the staff app
- Prescription queue, pharmacist check (link to formulary, approve or reject, warnings and written reasons) and dispensing with the witness rule for controlled medicines. Backend: the queue and prescription name the patient and show what is left per item; new witness list endpoint; the demo organization now has a stocked dispensary. Checked against the real API (check, partial dispensing, wrong and right witness, allergy refused and then overridden). 211 app tests.

### Lab results in the staff app
- Read-only list of a patient's laboratory requests and the verified report with abnormal values marked. Widget-tested only; not yet checked against the real API.

### Password reset and invitations
- Backend: one-time codes (hashed, single use, 5 attempts, 30 minute reset and 72 hour invitation lifetimes), rate limits, same answer for every address, sessions ended on reset, invitation email when a person is added without a password, resend endpoint. 15 new backend tests.
- Staff app: Forgot password / invitation code screens. Checked end to end against the real API (the email was read from the server log; no real mail provider has been connected).

### Visits and clinical notes in the staff app
- Start, view, complete and cancel visits; add, edit (as new versions), sign and amend notes under the clinical rules; checked against the real API including stale edits, signed notes and completed visits. 177 app tests.

### Register a patient in the staff app
- Online registration with the server's lookalike check shown for a person to decide (open the existing record, or confirm it is someone different); an exact identifier match must use the existing record. The new-patient rules are shared with offline registration. 164 app tests including a live check against the real API.

### Appointments in the staff app
- Day view of appointments with patient names; book an open slot, confirm, cancel (with reason), mark a no-show, and check an arrival into a queue. Backend: the appointment list now carries a patient card for staff who may see patients. 158 app tests including live checks against the real API.

### Offline registration and check-in
- Staff app: register a new patient and check in a booked appointment without a connection; the MRN and queue ticket are shown after the next sync; lookalike patients are never forced. Front-desk staff can now see the Offline tile. 138 app tests, a live test against the real API, and 25 sync tests on the backend.
- Backend: queues of a device's facilities travel in the snapshot and change feed. Fixed: a newly created queue reached phones with no status, so they dropped it.

### Flutter staff app: Phones screen for administrators
- Administrators with `sync.devices.manage` can approve, decline or remove phones (with a recorded reason) from a Phones screen, replacing the API-only step. 113 app tests (9 new). Checked against the real API, which caught one wrong field name.

### Flutter staff app: offline client hardening (after independent review)
- Lock/erase/sync races closed with a store generation and a single write queue; sign-out and organization switch warn about unsent readings; erasing releases the device on the server; clock-rollback and left-open expiry; working-set pruning; PIN counting before comparison; retry/malformed-answer handling; Android backup off and screen capture blocked. 104 app tests (22 new regression tests); live end-to-end test re-run against a real API.

### Flutter staff app: offline vital signs
- Offline mode on the phone: request a device (approved by someone else), PIN, encrypted on-device working set, record vital signs without a connection, outbox with plain-words reasons, 72-hour rule, erase on removal / wrong PINs / sign-out / different account. Shared vitals form between online and offline screens. 82 app tests, plus a live end-to-end test against a real API. Not yet run on a phone or emulator.

### Flutter staff app: queue board and vital signs
- Queue list and today's board (call, start, complete, leave with confirmation, walk-in with priority), vital-signs entry with plausibility checks and safe handling of a dropped connection, a "Record vital signs" action on the patient screen. 45 app tests. The queue board endpoint now includes each waiting patient's name, MRN, date of birth and sex (for staff who may see patients); patient full names no longer contain a double space when there is no middle name.

### Flutter staff app (foundation)
- `frontend/apps/staff_app`: sign in, two-step verification, organization choice, role-aware home, patient search and detail; tested core (API client, session, secure token storage). 28 tests plus a clean `flutter analyze` and a release web build. Not yet run on a phone or emulator. `/auth/me` returns per-membership permissions.

### Phase 11: production readiness (partial: what can be done without hosting)
- Security headers on every API response (no-store on private data, HSTS over https), explicit CORS allow-list, trusted-proxy support, health endpoints (`/health`, `/health/ready`), `salora:preflight` production checklist, a labelled `salora:seed-demo` demo organization (generated password, refused in production), GitHub Actions workflow for SQLite and MySQL (never run: no remote yet).
- Documentation: SECURITY_AND_PRIVACY, DEPLOYMENT_GUIDE, TESTING_STRATEGY (each states what is and is not verified). `composer audit --no-dev` is clean.
- Not done and not claimable: load testing, penetration test, a deployed environment, backup/restore drill, Dockerfile for production.

### Phase 9: marketplace medicine availability and service discovery
- Pharmacies opt in per medicine; a scheduled job copies a coarse in-stock/low/out status into the marketplace tables (no quantities, prices or internal ids); public service and test search; telemedicine and ambulance are contracts only.

### Phase 8: public marketplace core (Nigeria only)
- Facility listings reviewed by the platform, verified badge, public search with allow-listed responses, doctors listed with consent, booking requests (not appointments) with encrypted personal data, per-IP and per-phone limits, expiry and erasure of old requests.

### Phase 7: admissions, emergency, theatre and HR
- Wards and beds with race-safe allocation and append-only bed history; emergency department with unknown-patient registration, triage and priority board; operating theatre scheduling with conflict prevention and an enforced WHO safety checklist; HR profiles with licence expiry, rosters, leave with approval, attendance.

### Phase 6: billing, payments, ledger and insurance claims
- Invoices built from the price snapshots taken by lab, imaging and pharmacy (plus a service catalogue and audited manual lines); one billable item can be on only one live invoice; issue freezes, void reverses.
- Double-entry general ledger with a starter hospital chart; append-only entries, unique idempotency keys, reversals for corrections, trial balance, receivables ageing, collections, and a reconcile report that proves ledger = invoices = claims.
- Payments: counter payments with mandatory idempotency keys and receipts; refunds need a second person; online payments through a gateway contract with a signed-callback reference implementation (off by default, no provider connected); callbacks that cannot be applied safely are parked for human review.
- Insurance: insurers, policies (encrypted member numbers), claims with cover limits, submission, adjudication, partial settlements and close-short; the ledger follows the money.
- Independent-review fixes: zero-value lines, discount-approval bypass, out-of-order gateway events, stuck intents, short-paid claims, lock ordering, smaller input gaps.
- 35 new tests.

### Phase 5: pharmacy, inventory and procurement
- Inventory: items, batches, locations, suppliers; stock is an append-only **ledger** (`stock_movements`) with derived balances that can never go negative (atomic conditional decrement plus a database trigger); first-expiry-first-out issuing; expired stock never issued; transfers, audited adjustments, expiry reports and write-off, reorder alerts that account for stock on order; reconcile endpoint that recomputes balances from the ledger.
- Procurement: purchase requests -> approval -> purchase orders -> approval -> goods received notes (immutable) that create batches and receipt movements; separation of duties (nobody approves their own request or order); over-receipt refused.
- Pharmacy: formulary on top of inventory items with ingredients; prescriptions can link to formulary medications and be routed to a dispensing pharmacy; pharmacist verification with allergy (ingredient-level) and interaction screening; overrides need a written reason; partial and full dispensing from stock with remaining-quantity control; second-person witness for controlled medicines; over-the-counter sales restricted to non-controlled, non-prescription medicines; immutable dispensing records.
- No drug-interaction data is bundled: each organization loads its own rules (with a recorded source).
- Allergy conflicts are now reported once per item and allergen.
- Independent-review fixes: witness must confirm with their own password, no formulary substitution by the pharmacy, facility-matched purchase requests, row locks against approve/cancel/dispense races, quantity normalisation, order-price valuation, scoped reconcile, audited OTC overrides.

### Phase 4: laboratory and radiology
- Laboratory: per-organization test catalogue with parameters and **laboratory-authored** sex/age reference ranges; requests (with or without an encounter), priority worklist, sample collection with accession numbers, receipt/rejection and an immutable chain of custody.
- Result entry only against a received sample; flags from the lab's own ranges ("unflagged" when none exists); failed QC blocks entry; a second person must verify (policy switch available); corrections supersede, never overwrite; critical values raise alerts that must be acknowledged; clinicians see verified results only.
- Radiology: service catalogue, requests with mandatory clinical indication and a pregnancy-consideration checkpoint for ionising imaging, scheduling, studies, content-checked image/DICOM file uploads, reports with append-only versions, radiologist finalisation, amendments; ordering clinicians only ever see the final version.
- Analyzer and PACS integration points are contracts only (nothing connected).
- Independent review fixes: no cross-facility nursing reads, critical values hidden until verified, QC required (24 h window), race backstops (unique indexes), PHI removed from audit entries, stricter MAR correction/witness rules.
- 44 new tests (163 total), passing on SQLite and MySQL.

### Phase 3: clinical records
- Encounters with encrypted complaint/symptoms, facility-scoped access, break-glass read-only access, and an open/completed/cancelled lifecycle.
- Clinical notes that are never silently overwritten: append-only versions (DB triggers), stale-edit protection (409), author-only signing, signatures over a content hash, amendments with a reason, verifiable hash chain.
- Vital signs (plausibility validation, BMI, entered-in-error instead of delete), ICD-10 diagnosis catalogue (starter sample + importer, ICD-11 ready), prescriptions with recorded-allergy screening and audited overrides, referrals.
- Nursing: care plans and tasks, SBAR handovers, medication administration record with corrections as new rows.
- Hospital Administrator template no longer reads clinical content.
- MySQL run of the whole suite found and fixed an over-long index name; audit tamper tests now cover MySQL triggers.

### Phase 2: patients, appointments, queues
- Patients: registration with per-organization MRNs, encrypted identifiers + blind-index lookup, contacts, addresses, guardians, consents, allergies, conditions, alerts, documents (private storage, sniffed mime types).
- Duplicate detection (identifier / phone+DOB / name+DOB) with block-or-confirm registration; audited, reversible-by-record patient merge.
- Clinical history gated by a care relationship; break-glass grants now honoured (read-only, audited).
- Scheduling: doctor schedules -> UTC slots, atomic slot claiming, instant and request-based booking, confirm/reschedule/cancel/no-show state machine with history, check-in, walk-ins, queues, waiting list (offers, never auto-books).
- Audit log can now mask PHI values (`auditClear`): it records that a field changed without copying patient data.
- 40 new tests (92 total).

### 2026-12-12: Phase 0
- Repository reset to an empty state; new git repository initialised.
- Added architecture, decisions, requirements, database design, ERD, API outline, roadmap and README.
