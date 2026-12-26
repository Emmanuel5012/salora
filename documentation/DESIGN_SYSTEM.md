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
| `t-3xl` | 44 | The home page headline |

Weights: 400 for text, 600 for labels and navigation, 700 for buttons and small headings, 800 for page titles.

## Space, corners, depth

- **Space:** 4, 8, 12, 16, 24, 32, 48, 64 (`s-1` to `s-16`).
- **Corners:** 10 for fields (`r-s`), 16 for cards (`r-m`), 24 for large panels (`r-l`), fully round for buttons and chips (`r-full`).
- **Depth:** `shadow-1` for a resting card, `shadow-2` when it is hovered, `shadow-3` for menus, drawers and dialogs.
- **Movement:** 160 ms, and none for people who ask their device for less movement.

## Screen widths

| Name | From | What changes |
|---|---|---|
| Phone | 0 | One column, menu in a drawer |
| Tablet | 640 px (40rem) | Two columns of cards |
| Computer | 1024 px (64rem) | Sidebars, filters beside results |
| Wide | 1280 px (80rem) | The full menu in the marketplace header |

## Components

| Component | Marketplace | Portal | Phone apps |
|---|---|---|---|
| Buttons | `.btn`, `.secondary`, `.danger`, `.icon-button`, `.link-button` | `.btn`, `.quiet`, `.danger` | `FilledButton`, `OutlinedButton`, `TextButton` |
| Fields | `.field`, `.check`, `.radios`, `.error` | `.field`, `.checks`, `.field-errors` | Theme for `TextFormField`, `PasswordField` |
| Card | `.card`, `.panel` | `Card` (`.card`) | `Panel`, `RowCard` |
| Status label | `.badge` | `Badge` | `Pill` |
| Choice | `.chip`, `.times`, `.days` | Filter links | `Choices` |
| Message | `.notice`, `.problem`, `.success`, `.info`, `.emergency` | `.problem`, `.msg`, `.secret` | `Notice`, `ErrorBanner` |
| Short message | `.toast` | Beside the button | `SnackBar` |
| Loading | `.skeleton`, the bar across the top | None yet | `Placeholders` |
| Nothing to show | `Empty` | `Empty` | `Empty` |
| Drawer or dialog | Native popover: menu and filters | Browser confirmation | `ask()` |
| Table | `table.lines`, `table.hours` | `table` | Cards on a phone |

Use one of these before making a new one. A new component goes in this table.

## Different people, one brand

- **Patients** (marketplace, patient app): roomy, one main action on a screen, drawings where they help.
- **Hospital staff** (staff app): compact, the patient's identity and allergies first, lists and tables, very little decoration. On a computer the staff app is the hospital workspace.
- **Administrators** (portal): tables, filters and clear states.

Pictures: drawings made for Salora. Stock photos are never shown as if they were a real doctor, patient or hospital.
