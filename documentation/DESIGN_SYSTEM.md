# Design system

One look for the marketplace, the administration portal and both phone apps. Agreed with the owner on 26 December 2026 (ADR-089).

- **Layout and feel** follow a healthcare app concept the owner chose: one large panel at the top, search first, a row of equal quick actions, short sections with "View all", large corners and soft depth.
- **Colours** were measured from a second picture the owner chose (a violet dashboard). They replace the earlier teal and blue.

## Where it lives

| Part | File |
|---|---|
| Website tokens | `marketplace-web/src/app/tokens.css`, and the same file in `admin-web/src/app/tokens.css` |
| Marketplace components | `marketplace-web/src/app/globals.css`, `marketplace-web/src/components/` |
| Portal components | `admin-web/src/app/globals.css`, `admin-web/src/components/` |
| Phone app colours and theme | `frontend/packages/salora_core/lib/theme.dart` |
| Phone app components | `frontend/packages/salora_core/lib/parts.dart` |
| Computer layout of the staff app (tables, two columns, charts, asking before typed words are lost) | `frontend/packages/salora_core/lib/desk.dart` |
| Staff app workspace (menu, top bar, dashboard) | `frontend/apps/staff_app/lib/features/home/` |

To change a token, edit both `tokens.css` files and `theme.dart`. Two tests fail if they drift apart or if words become hard to read: `marketplace-web/src/app/tokens.test.ts` and `frontend/apps/patient_app/test/theme_test.dart`.

## Colours

"Measured" values come from the picture, which is a compressed JPEG, so small icon colours are close approximations. "Derived" values were made darker or lighter so that words can be read.

| Token | Value | Source | Use |
|---|---|---|---|
| `brand` | `#5B5BEA` | Measured | Buttons, selected items, icons. White words on it are fine |
| `brand-strong` | `#4A48CC` | Derived | Links, hover, brand-coloured words |
| `brand-press` | `#3E3A93` | Measured | A button while it is pressed |
| `brand-soft`, `brand-faint`, `brand-line` | `#EDEBFD`, `#F2F1FD`, `#CBC8F6` | `brand-faint` measured | Tint, selected or hovered row, outline |
| `accent` | `#7A55D8` | Measured | The end of the gradient, a second icon colour |
| `accent-text`, `accent-soft` | `#6A45C9`, `#F1ECFC` | Derived | Violet words and their tint |
| `indigo` | `#2D2C72` | Measured | Dark panels, footer, focus ring |
| `bg` | `#F7F5FE` | Measured | Page |
| `surface` | `#FFFFFF` | Measured as `#FDFDFE` | Cards |
| `ink`, `text` | `#171527`, `#393847` | Measured | Headings, body text |
| `muted` | `#63616D` | Derived | Quiet text |
| `line` | `#EDEDF4` | Measured | Card and table lines |
| `field-line` | `#8A87A3` | Derived | Outline of a field (3:1 or better) |
| `off`, `off-text` | `#EDEDF4`, `#6F6D80` | Derived | Disabled controls |

### Status

| Meaning | Icon or shape | Words | Tint |
|---|---|---|---|
| Good, done | `#63B786` | `#1F6B41` | `#E8F6ED` |
| Waiting, take care | `#F89A45` | `#8A4A08` | `#FFF3E5` |
| Error, emergency, cannot be undone | `#B3262E` | `#B3262E` | `#FDEEEE` |
| Information, in progress | `#46A8B5` | `#1D6772` | `#E6F5F7` |

Rules:

1. Colour never carries a clinical status alone. A word says it, usually with an icon.
2. Red is only for emergencies, refusals, allergies, abnormal results and things that cannot be undone. The paler red in the picture (`#D86868`) is too weak for that and is not used for status.
3. Words use the `-text` colour, never the plain icon colour.
4. White words go only on `brand`, `brand-strong`, `brand-press`, `accent`, `indigo`, `bad`, or the `band` gradient.
5. The gradient is for one panel on a screen. Clinical information sits on plain white, not on glass or a gradient.

## Type

Plus Jakarta Sans on both websites. It is copied into each site while building, so no visitor contacts a font service. The phone apps use the phone's own font.

| Token | Size | Use |
|---|---|---|
| `t-xs` | 12 | Labels above a group, chart labels |
| `t-s` | 14 | Hints, tables |
| `t-m` | 16 | Body text |
| `t-l` | 20 | Card and section headings |
| `t-xl` | 24 | Section headings, portal page titles |
| `t-2xl` | 32 | Page titles |
| `t-3xl` | 44 | Large headline. The marketplace home page grows its headline from 32 to 56 with the width of the screen |

Weights: 400 for text, 600 for labels and navigation, 700 for buttons and small headings, 800 for page titles.

## Space, corners, depth

- **Space:** 4, 8, 12, 16, 24, 32, 48, 64 (`s-1` to `s-16`).
- **Corners:** 10 for fields (`r-s`), 16 for cards (`r-m`), 24 for large panels (`r-l`), fully round for buttons and chips (`r-full`).
- **Depth:** `shadow-1` for a resting card, `shadow-2` when it is hovered, `shadow-3` for menus, drawers and dialogs.

## Movement

| Token | Time | Use |
|---|---|---|
| `quick` | 160 ms | Hover, press, focus, small menus |
| `steady` | 280 ms | Drawers, sheets, a page arriving |
| `calm` | 560 ms | The top of the home page, once, when it opens |

On the marketplace: pages fade when the address changes, and a photo on a home page tile grows into the heading of the page it opens; sections of the home page and the first four search results settle in; menus, the filter sheet and the short message slide in and out.

In the patient app (`lib/motion.dart`): a page rises a little and fades in over the one before it (an iPhone keeps its own way, because people swipe back there); the letters of a place travel from its card to its page; the first four listings settle in once; a card gives way a little under a finger; one step of a booking fades into the next while the progress line fills; loading shapes grow lighter and darker; a tick is drawn once when a booking has been sent. The three lists of My records change without sliding.

In the hospital workspace: the menu entry and buttons change colour, a page fades in once, the menu narrows, and a loading outline stands still. Numbers, readings, results, allergies and queues never move, count up or fade when they are refreshed. A worklist that people press on (the laboratory) does not reorder itself either: it says that the work has changed and waits for a press on "Show the new list". In the portal: the phone drawer, the confirmation box and the loading outline.

Rules:

1. Movement shows where something came from or that a press was noticed. Nothing moves only to be noticed.
2. **A patient's records never move:** test results, medicines, bills, allergies, names, visit times, and messages about a mistake. The page they are on may fade in once (280 ms); after that they stay where they are. A form's answer on the same page does not fade.
3. Nothing waits for a script or an animation to become visible.
4. For people who ask their device for less movement, nothing moves and nothing is missing. All movement on the websites is inside `@media (prefers-reduced-motion: no-preference)`; a test checks it. In the patient app every movement asks `stillness(context)` first; a test checks that too.
5. No counting-up numbers unless the number is real and useful. The public site has none.
6. CSS and the browser's own page transitions on the websites, Flutter's own animations in the apps. No animation library.

## Screen widths

| Name | From | What changes |
|---|---|---|
| Phone | 0 | One column, menu in a drawer |
| Tablet | 640 px (40rem) | Two columns of cards |
| Computer | 1024 px (64rem) | Sidebars, filters beside results |
| Wide | 1280 px (80rem) | The full menu in the marketplace header |

The staff app shows its workspace in a browser, and in any window that has been 1024 px or wider; phones keep the phone app. Under 1240 px the workspace menu shows icons only, and the names appear when it is opened or pointed at. With large text (over 1.3 times) tables become cards and columns go under each other again.

## Components

| Component | Marketplace | Portal | Phone apps |
|---|---|---|---|
| Buttons | `.btn`, `.secondary`, `.danger`, `.icon-button`, `.link-button` | `.btn`, `.quiet`, `.danger` | `FilledButton`, `OutlinedButton`, `TextButton` |
| Fields | `.field`, `.check`, `.radios`, `.error` | `.field`, `.checks`, `.field-errors` | Theme for `TextFormField`, `PasswordField` |
| Card | `.card`, `.panel` | `Card` (`.card`) | `Panel`, `RowCard` |
| Status label | `.badge` | `Badge` | `Pill` |
| Choice | `.chip`, `.times`, `.days` | `Filters` | `Choices` |
| Message | `.notice`, `.problem`, `.success`, `.info`, `.emergency` | `.problem`, `.msg`, `.secret` | `Notice`, `ErrorBanner` |
| Short message | `.toast` | Beside the button | `SnackBar` |
| Loading | `.skeleton`, the bar across the top | `loading.tsx` (`.skeleton`) | `Placeholders`, `LoadingLines` |
| Nothing to show | `Empty` | `Empty` | `Empty` |
| Drawer or dialog | Native popover: menu and filters | Native popover: menu. Native `<dialog>`: `confirm` on `ActionForm` | `ask()` |
| Table | `table.lines`, `table.hours` | `Table`: scrolls sideways, and becomes cards when narrow | `Rows` of `RowCard`: a table on a computer, cards on a phone |

Only in the marketplace:

| Component | Where | Use |
|---|---|---|
| Emergency button | `.sos` in `chrome.tsx` | In the header of every page: calls 112. The word "Emergency" is still read aloud where a phone has no room to show it |
| Page heading | `PageHead` | Tinted panel with the title, one line and an icon. The search of a results page goes inside it |
| Main search | `MainSearch` | What, where, and on small screens the button for the other filters. Its boxes belong to the filter form, so all choices are sent together, without a script |
| Result card | `ResultCard` | Every hospital, doctor, test, medicine and saved place. It changes with its own width, not the screen's. The heading is the link for the whole card |
| Quick actions | `.tiles`, `.rows` | Home page: four main kinds of care, then the others as a list |
| Key facts | `KeyFact` in `.key-facts` | Hours, price, doctors, insurance at the top of a profile. A fact the place has not given is left out, never guessed |
| What happens next | `NextSteps` | Three steps, for booking a time and for sending a request |
| Date tile | `DateTile` | Day and month beside a visit. Decorative: the full date is always written in words too |
| Booking summary | `.summary` in `time-form.tsx` | What has been chosen so far, with the button. All its lines are there from the start, so the button does not move under a finger |
| Sign-in page | `AuthFrame` | The form, and beside it what an account is for |
| Photo | `Photo` | One of the site's own pictures, by name, in the size the screen needs. Decorative: the words beside it say what it stands for. In a page heading, pass `photo` to `PageHead` |
| Film | `Clip` | A short silent film over its still picture, with a pause button |
| Page change | `PageMotion` | Around every page, once, in the layout |

Only in the hospital workspace (staff app on a computer):

| Component | Where | Use |
|---|---|---|
| Workspace | `Workspace` | The menu, the top bar and one page. Opening a part of the menu replaces the page, so screens do not pile up |
| Menu places | `placesFor` in `places.dart` | The one list of what a person may open. The phone home and the computer menu are both made from it |
| Patient finder | `PatientFinder` | In the top bar on every page. Ctrl K (Cmd K on a Mac) goes to it. Enter opens only a patient found with the words now in the box, never one from the search before |
| Critical results | The red button in the top bar | Shown on every page while a dangerous result waits. Its number and words say what it is, not only its colour |
| Dashboard | `Dashboard`, `DashboardModel` | Parts appear by permission, in the order of the person's work. A part that could not be loaded says so and **never shows 0** |
| Two columns | `Sides` | The work, and beside it what helps with it. The patient's identity and allergies come first |
| What to do next | `nextSteps` | The buttons that move the work on, in one place beside it |
| Bars | `Bars`, `Fraction` | One colour, longest first, every value written beside its bar. Used instead of a chart that must be read off a scale |
| Allergies | `AllergyBox` | On the patient, visit, prescription and dispensing pages. It has four states: checking, none recorded, the list in red, and could not be loaded. "Could not be loaded" is never shown as "none". It is kept while the page is open, so scrolling never turns it back into "checking" |
| Ward board | `WardBoardScreen`, `BedTag`, `bedPill` | One row per bed, in the order of the ward. A bed's state is an icon and a word as well as a colour. An empty bed is written quietly (`RowCard.quiet`), so the patients stand out |
| Parts of one workplace | `WardBoardScreen` with `TabBar` | When people work in one place on several things (beds, medicines, rounds, handovers), they are parts of that page, not new places in the menu. Someone with one part sees no tabs |
| A medicine and what happened to it | `MedicineLine`, `LastDose`, `dosePill` | Name, dose, route and how often; then when it was last given and by whom. Never "due" or "late" |
| Who this is about, on a ward | `OnWardTitle` | Bed, name, age and record number, then allergies or warnings |
| Recording something that was done | `RecordMedicineScreen` | Nothing chosen beforehand, and the button says in full what will be written |
| Writing a prescription | `PrescribeScreen`, `TakenNow` | One card per medicine, with allergies and what the patient takes beside it. The button says what is still missing. A check that finds something appears above the button on red, in words, with room for the reason |
| An online booking | `bookingPill`, `bookingRow` | Stands in the same list as appointments, in the order of the clock, with words that say it is not one yet. What waits on another day is named at the top of the page: a list of one day never hides it |
| State of a prescription | `orderPill`, `orderRows` | An icon and words ("Refused by the pharmacy"), never only a colour. Lists name the medicines first, the number second |
| Stopping a medicine | `stopMedicine` | One dialog everywhere: what stopping does, usual reasons to pick, and a button that waits for a reason |
| How stock stands | `itemPills`, `expiryPill` | Out of stock and expired are red, running low and expiring soon amber, on order blue-green; always with an icon and words. Expired stock is never added to what can be used |
| An amount of something | `counted` | "1,680 tablets", never a bare number, because a box and a piece are not the same |
| A small form over the page | `FormDialog` | Title, fields, "Back" and one button named after what it does. It stays shut until everything needed is there |
| Choosing a bed | `BedPicker` | Only free beds, by ward, with the price per day. The button names the bed it will use |
| A department's work | `WorkList` (staff app) | Choices with how much waits at each step, 50 rows at a time, and a look every minute that announces a change instead of moving the rows |
| Unsaved words | `KeepTyping` | Around every form. Going back or choosing in the menu asks first when something was typed |

A clinical value outside its range is marked by an icon, a word ("High", "Critically low") and weight, as well as by colour. A result with no reference range is not marked: it says "No reference range". Every page with results, medicines or money names the patient (`PatientHeader`).

A drop-down list in a form that can come back with mistakes needs `key={the value sent back}`, or it silently returns to its first choice.

Use one of these before making a new one. A new component goes in this table.

### Patient app only (`frontend/apps/patient_app/lib/parts.dart` and `motion.dart`)

| Component | Use |
|---|---|
| `BottomBar` | The one thing to do next, always within reach of a thumb: book, continue, pay |
| `StepsLine` | How far a booking has got, and the steps of making one. Each state is also said in words to a screen reader |
| `DateTile` | Day and month beside a visit, which also says the date in words |
| `NumberedLine` | One step of an explanation |
| `HeadingWith` | A heading and the way to everything under it |
| `Photo` | One of the app's five pictures: a kind of care, never on a listing, a profile or a record |
| `Reading` | Keeps a page at a comfortable width on a tablet |
| `CalmPages`, `Arrive`, `Changes`, `Gives`, `Breathing`, `DoneMark` | The only movements there are (see Movement) |

## Different people, one brand

- **Patients** (marketplace, patient app): roomy, one main action on a screen, drawings where they help.
- **Hospital staff** (staff app): compact, the patient's identity and allergies first, lists and tables, very little decoration. On a computer the staff app is the hospital workspace.
- **Administrators** (portal): tables, filters and clear states.

## Pictures

- Photos and drawings show a kind of care. They are never shown as if they were a real doctor, patient or hospital on Salora, so none is used on a listing, a profile or a record. A place without its own picture has its first letters.
- One look: daylight, plain backgrounds, people at work or talking, mostly Nigerian or African, 3:2, corners from the `r-` tokens. Where words sit on the same panel, the photo fades into the panel's colour and the words stay off it.
- On a phone, page headings and the top of the home page have no photo: the search comes first and nothing extra is downloaded.
- Sources, licences and how to add one: [DESIGN_ASSETS_AND_ATTRIBUTION.md](DESIGN_ASSETS_AND_ATTRIBUTION.md).
