# Flying Pigs Worked All States (WAS) Award — PHP + SQLite

Version 4.9.0 — Club station W8PIG, Flying Pigs International QRP Club

**v4.9.0:** awards are for members. A non-member (Javelina) account can log
QSOs, import/export ADIF and track progress, but cannot apply for or earn any
award (WAS, DX, yearly, Golden Pig, Sky Dancers, CONUS) — the Apply buttons are
replaced with "Awards unlock when you join Flying Pigs" and every apply/approve
path refuses non-members server-side. On each login (and on session resume) the
roster is checked: when the callsign has joined, the account converts to a
member account automatically — FP number set (negative), password and QSOs
kept, existing QSOs count — with a one-time congratulations banner. Ambiguous
reissued callsigns and Silent Keys never auto-convert. Two columns
(`converted_at`, `congrats_seen_at`) are added to `users` automatically on
first load; no manual migration.

**v4.8.1:** FP numbers now display with the negative sign everywhere
(e.g. FP#-4286, Tess FP#-5173) and are stored negative; a positive FP
number entered anywhere is converted to negative. Roster lookup accepts
either sign, so members whose roster row carries a positive number are
found and normalised. No counting rule changed.

**v4.8.0:** the WAS and DX logs are now **one shared log** — one `qsos` table carries both a state (`spc`) and a country, so a QSO is logged once and counts for both awards when it carries both. The WAS logbook shows the rows with a state and the DX logbook the rows with a country. **One ADIF import fills both logs** — a file with US and DX QSOs is imported once, never twice, and a record with both a state and a country counts for both awards. Existing DX QSOs are merged into the shared log automatically on first load (duplicates removed, DX application snapshots remapped so approved and pending applications still resolve). No counting rule changed, and the cutoff and yearly awards are unchanged.

**v4.7.3:** the top-level yearly tab is renamed **Yearly WAS Awards** (same tab,
same `?tab=yearly` address — only the label changed), and the year tabs at the top
now wrap onto a second row when there are more years than fit on one row, so every
year stays visible and clickable. No counting rule changed.

**v4.7.2:** the yearly awards now have their own top-level **Yearly Awards** tab,
with year tabs at the top (one per year you have QSOs in, plus the current year)
and their own US states map and world map for the selected year, fed by that
year's worked states and countries. Yearly WAS, Yearly DX, Yearly CONUS, the
yearly Golden Pig and the yearly Sky Dancers all live there, sharing the same
WAS and DX logbooks — nothing is logged twice. Counting is unchanged: yearly
awards still count only QSOs from their calendar year, with no 8 December 2026
cutoff. The yearly sections are gone from the WAS / DX Map &amp; Summary views.

**v4.7.1:** the yearly view now defaults to the most recent year you have QSOs
in when the current year has none (an explicitly picked year always wins), so a
logbook from earlier years no longer opens on a bare 0/50 for the current year.
And the yearly (and standard) views now say plainly when a selected year has no
QSOs, or when QSOs in that year have no usable state (WAS) or country (DX) and
cannot count toward any award — a 0/50 is never silent. Plus the Uncle Sam pig
is now a square **~2" × 2" badge** (192 × 192 px) wherever it marks the Worked
All CONUS achievement: the badge next to the CONUS progress line and the motif
on the CONUS certificate.

**v4.7.0:** only QSOs dated **8 December 2026 or later** count toward the standard
Worked All States and DX awards (and the Golden Pig / Sky Dancers, which derive
from the same counting QSOs) — the award program launched on that date, so older
QSOs stay in the logbook but do not count. Plus yearly awards: **WAS-2026,
WAS-2027, …** (all 50 states with QSOs dated within one calendar year), the
yearly **DX Award** (DX-2026, … — a DX level in one calendar year), the yearly
**Golden Pig** (WAS-GP-2026-001, … — all 50 states in a year with FP members
only) and the yearly **Sky Dancers** (DX-SD-2026-001, … — a DX level in a year
with FP members). Yearly awards count only QSOs from their year, and the
8 December 2026 cutoff does not apply to them. One QSO can count toward several
awards at once. Plus a **Worked All CONUS** mini award: work all 48 contiguous
states (Alaska and Hawaii excluded — the hardest to work on QRP), issued
automatically at 48/48 with no application, standard (cutoff) and yearly
(WAS-CONUS-2026, …); the certificate shows a winged pig dressed as Uncle Sam.
Every certificate page now has one-click **Download PDF** and **Download PNG** buttons (the certificate is rendered in the browser with
html2canvas and jsPDF; if the libraries cannot be reached, the page still offers
Print → Save as PDF).

**v4.6.1:** digital modes (FT8, FT4, PSK, JS8, RTTY and all other digital
modes) now count. They report signal strength in dB (e.g. -07, +03) instead
of an RST, and those dB reports are now accepted and stored as 599 instead of
rejecting the QSO. Also: the ADIF upload form now sits above the import
results on both ADIF pages, and the "not toward the Golden Pig / Sky Dancers"
notes were removed from the logbook, map and help text.

**v4.6:** a QSO with no STATE (WAS) or no COUNTRY (DX) can now have it filled
in from **QRZ**. The lookup runs only when the state/country is missing — a
STATE the log file gives or the member types in is always taken as accurate
and is never looked up. The chain is: an internal `qrz_cache` table first
(callsign, state, name, country, fetched_at; an entry younger than 180 days
is used without calling QRZ at all), then the QRZ XML API, and a fresh QRZ
result is saved in the cache. It applies to ADIF import (WAS and DX — the
import result says how many states/countries were filled in) and to the
hand-entered add/edit forms (leave SPC or Country blank and it is filled in
on save). The QRZ credentials belong in server-only `config.local.php`,
never in the repo: the QRZ XML API has **no static API key** — it logs in
with a QRZ username and password and returns a session key, so the real
credentials are `FPWAS_QRZ_USERNAME` and `FPWAS_QRZ_PASSWORD`. A value
stored as `FPWAS_QRZ_API_KEY` is tried as a session key when no
username/password are set (best effort only — session keys expire, so
username/password is the reliable way). If no credentials are set, QRZ
lookup is simply off and a record with no state still fails validation
exactly as before. Upgrading from v4.5 needs no manual database change —
the `qrz_cache` table is created automatically on the first page load, and
existing users, QSOs and applications are untouched.

**v4.5:** the **band is now the required field** on a QSO, and the exact frequency is
**optional**. The logbook form has a Band dropdown (160M–6M) and a Frequency box
that may be left blank; the logbook list shows the Band, and the frequency only
when one was logged. ADIF import reads the BAND field when present (so a file with
BAND and no FREQ now imports — this was the bug that rejected Wayne's 84-record
file); when BAND is missing the band is worked out from FREQ, and a record with
neither BAND nor a usable FREQ is skipped with "Band is required". When both are
given, the explicit Band wins and the frequency is kept. ADIF export writes BAND
always, and FREQ only when a frequency was logged. Upgrading from v4.4 needs no
manual database change — a `band` column is added to both log tables automatically
on the first page load and backfilled from the stored KHz values, and existing
users, QSOs and applications are untouched.

**v4.4:** the FP number is now **optional** — for counting, and for accounts. A state
counts when you have a logged QSO with that SPC, with or without an FP number, and a
non-member can now hold an awards account (a **Javelina** account: leave the FP# field
blank on "Need a password?") and earn the standard WAS/DX awards. Two special
all-FP awards are added: the **Golden Pig** (all 50 states worked with Flying Pig
members, certificate WAS-GP-001, …) and **Sky Dancers** (a DX level reached with FP
members, certificate DX-SD-001, …). Both are issued with the standard certificate
when the admin approves, and both certificates show two flying pigs dancing in the
sky. Upgrading from v4.3 needs no database change — the new `special_awards` table
is created automatically on the first page load, and existing users, QSOs and
applications are untouched.

**v4.3:** the roster database (fpqrp.sqlite3) is now opened with a plain path instead of a `mode=ro` URI. The `mode=ro` URI failed on the club's PHP 7.4 hosting with "unable to open database file" even though the file was readable and its folder was writable, so members who were only in the live roster (not in the members.csv snapshot) could not be found. Read-only is still enforced by `PRAGMA query_only`.

## What it is

A member logbook and award system, in the style of the club's "Worked All Pigs" autolog
([fpqrp.org/wap/fpautolog.php](https://fpqrp.org/wap/fpautolog.php)), but for the
Worked All States award.

Members request a password (callsign + FP number + email, checked against the real club
roster) and the system emails them a random password. Only a password hash is stored —
the password itself is never shown on screen and never kept in the database. A
non-member can request a password too, by leaving the FP# field blank — they get a
Javelina awards account (see "Accounts and passwords" below). They log
QSOs (call, date, UTC, RSTs, band, mode, name, SPC, FP#, comment) by hand or by importing
an ADIF file, and tick a Conf box once a QSO is confirmed. The band is required —
the exact frequency (KHz) is optional, so a QSO can be logged with the band only. The page has two
top-level tabs: "WAS Award" and "DX Award". Each award tab has its own three
sub-tabs — Logbook, Map (& Summary for WAS) and ADIF Import / Export — so ADIF
goes into that award's own log and the two logs never mix. The WAS tab holds the
logbook, progress summary, US map, state grid, Apply button and holders list; the
DX tab holds a separate DX log and award with its own world map (see below). A
summary and a US map show the 50 states worked, confirmed and still needed, and how
many of the worked states are with FP members. When all
50 are worked, the member applies; the admins are notified by email, review the
50-state snapshot on the admin page, and approve (issuing certificate WAS-001,
WAS-002, …) or reject with a reason. If all 50 counting QSOs were with FP members,
the Golden Pig certificate (WAS-GP-001, WAS-GP-002, …) is issued with it. Approved
members collect a printable certificate from the site, and can download a standalone
copy — or a PDF or PNG of the certificate, with the one-click Download PDF /
Download PNG buttons on the certificate page.

## Layout and themes

- The member logbook page has two top-level tabs, just below the banner: "WAS
  Award" and "DX Award". The WAS Award tab is open by default. Each award tab has
  its own three sub-tabs: "Logbook" (the Add QSO form and the log table, with Edit,
  Delete and Conf on each row, plus a "Delete all QSOs" button below the table that
  removes every QSO in that award's log for the logged-in member only, after a
  confirmation — use it to clear a test log; applications and certificates are not
  affected), "Map & Summary" for WAS (the progress summary, US
  map, state grid, Apply button and holders list) or "Map" for DX (the country
  summary, world map, Apply button and holders list), and "ADIF Import / Export"
  (that award's own import and export — a WAS ADIF import touches only the WAS log,
  a DX ADIF import touches only the DX log). After an action the page returns to the
  tab and sub-tab the action belongs to, so the result is visible without switching
  tabs. After an ADIF import the import summary is shown in a box in that award's
  ADIF sub-tab.
- The theme picker and the member line (name, FP#, Admin page link, Log out) sit in
  a bar above the tabs, so they are reachable from either award and from the login
  page.
- Nine display themes, picked from the dropdown in that bar: Light
  (the default club look), Dark, Vice Sty (the neon Vice City look from the club's CW
  trainer game), Titanic (1912 wireless room), Marconi (1901 transatlantic spark),
  Tesla (electric coil), Spark Gap (early radio), PigPen (barn and farm), and Brass
  Pounder (CW/telegraph). The choice is saved in the browser and applies to the
  logbook, the login page, the admin page and the certificate page. The map state
  colours change with the theme so the map stays readable.

## Logo

- The banner shows the club's winged flying-pig artwork — the same picture used in the
  Flying Pigs CW Trainer game (`assets/flying-pig-farm.svg`). It is a flying pig, not
  just a pig: all pigs need wings. Graphics by Tess — K3TEA, FP-5173, credited under
  the banner.

## Counting rules (club rules, as built in)

- Modes: CW, SSB, AM, Digital. Both sides must be QRP for a QSO to count.
- **Counting cutoff (v4.7.0):** only QSOs dated **8 December 2026 or later** count
  toward the standard award — the program launched on that date, and the cutoff is
  the `FPWAS_COUNT_FROM` constant in `config.php`. Older QSOs stay in the logbook
  but do not count: they do not light up a state on the map, do not count toward
  50/50, and cannot be in an application snapshot. A QSO with no usable date does
  not count either. The ADIF import summary says how many imported QSOs are before
  the cutoff.
- **Yearly WAS (v4.7.0):** WAS-2026, WAS-2027, … — work all 50 states with QSOs
  dated within one calendar year, and apply for that year's award (a year selector
  on the Map &amp; Summary tab). A yearly award counts only QSOs from that year, and
  the cutoff does not apply to it. One QSO can count toward several awards at
  once — the same contact can count for the standard award and for its year's
  award. The yearly **Golden Pig** goes to a member who works all 50 states in a
  year with FP members only (certificate numbers WAS-GP-2026-001, …).
- **Worked All CONUS (v4.7.0):** the 48 contiguous states (Alaska and Hawaii
  excluded — DC counts as Maryland, same as the standard WAS). It is a mini
  award, issued automatically at 48/48 with no application and no admin step —
  the milestone on the way to the full 50. The standard CONUS counts QSOs dated
  8 December 2026 or later; the yearly CONUS (WAS-CONUS-2026, …) counts QSOs
  within one calendar year, with no cutoff. Certificate numbers run WAS-CONUS-001,
  … (standard) and WAS-CONUS-2026-001, … (yearly). There is no CONUS Golden Pig.
- A state counts when there is a logged QSO with that SPC, whether or not it has an
  FP number. The FP number is optional — it is kept on the QSO because it is what
  the special all-FP awards are built on (see below).
- A station with no FP number is a **Javelina** (the club's word for a station that is
  not a Flying Pig). A Javelina QSO is logged and it counts toward the award. It does
  NOT count toward the **Golden Pig**, the special award for working all 50 states
  with Flying Pig members only. The progress line shows both counts ("50/50 states,
  42 with FP#"), and the log table, progress grid and map show a state worked without
  an FP# in its own colour so it is plain which states still need an FP member. Work
  an FP member in such a state and the state upgrades — the counting QSO for a state
  is the earliest FP QSO for it when there is one, otherwise the earliest QSO.
- **Golden Pig (v4.4):** when the admin approves a 50-state application whose
  snapshot is all FP — every counting QSO with an FP number — the Golden Pig
  certificate is issued with the standard one, in the same transaction. Its
  certificate numbers run WAS-GP-001, WAS-GP-002, … so they never collide with
  WAS-001. The Golden Pig certificate shows two flying pigs dancing in the sky.
- The District of Columbia counts as Maryland.
- The Conf checkbox is recorded and shown (to the member and the admin) but does NOT
  change the count — the admin is the final check.
- SPC must be a 2-letter US state code (or DC).

## FP numbers are always negative (v3)

- The club writes FP numbers with a minus sign (FP#-6, FP#-616, FP -57), so this
  system **stores** them negative and **shows** them negative everywhere: the member
  line, the log tables, the Add/Edit forms, the admin page, the certificates, and ADIF
  export COMMENT ("FP#-4286").
- Input accepts a positive or a negative number, with or without an "FP#" prefix and
  spaces: "4286", "-4286", "FP#-4286" and "FP# -4286" all mean FP#-4286. ADIF import
  accepts "FP#1234", "FP 1234", "FP#-1234" and "FP# -1234" in COMMENT the same way.
- The roster itself (members table, members.csv, and the main database) holds the
  **positive** integer; the system compares by absolute value when it checks a stored
  FP number against the roster. Installs upgrading from v2 (which stored the positive
  integer) are migrated automatically: the first page load after the upgrade
  normalises stored FP numbers to negative.

## DX Award (v3, world map v4)

- A second award, with its own log and its own awards, in the "DX Award" tab. A DX QSO
  is a contact with a station **outside the US and Canada** (the club's PigWalk rule:
  "Canada:US Contacts not considered DX"). Each DX QSO records a Country (free text,
  e.g. England, Japan, Germany) plus the usual call/date/UTC/RSTs/band/mode/name/FP#/
  comment/Conf. The band is required; the exact frequency is optional. The WAS and DX logs never mix.
- Counting: a DX QSO counts whether or not the other station has an FP number
  (both sides QRP). A Javelina (no FP#) is logged in the DX log and counts, but
  does not count toward **Sky Dancers**, the special award for reaching a DX level
  with FP members (see below). The award counts **distinct countries** worked,
  normalised case-insensitively.
- Levels, **approved by the club leaders (N8IE, KB9BVN, W0EB) on 2026-12-04**, and set
  as config constants in `config.php` (`FPWAS_DX_LEVELS`) so they can be changed in one
  place: 10 countries "Piglet", 25 "Hog", 50 "Boar", 100 "Flying Pig".
- A member applies for the next level once they have worked that many countries; each
  level earns its own certificate (DX-001, DX-002, …). Applying stores a snapshot of
  the countries, the admins are emailed, and `admin.php` reviews it the same way as
  WAS: approve assigns the next sequential DX certificate number and records the
  approving admin and date; reject needs a reason the applicant sees. The DX
  certificate opens from `certificate.php?type=dx`, holder and admins only. A DX
  holders list is shown in the DX tab.
- **Sky Dancers (v4.4):** when the admin approves a DX application and the snapshot
  has at least the level's worth of countries worked with FP members, the Sky Dancers
  certificate is issued with the DX certificate, in the same transaction. Its
  certificate numbers run DX-SD-001, DX-SD-002, … so they never collide with DX-001.
  The Sky Dancers certificate shows two flying pigs dancing in the sky. Note the
  trigger is the level, not the whole log: a member with 25 countries, 20 of them
  with FP members, still earns Sky Dancers for the Piglet level of 10.
- **Yearly DX (v4.7.0):** DX-2026, DX-2027, … — reach a DX level with DX QSOs dated
  within one calendar year, and apply for that year's level (a year selector on the
  Map tab). Certificate numbers run DX-2026-001, DX-2026-002, … (one series per
  year). The yearly **Sky Dancers** goes to a member who reaches a DX level in a year
  with FP members (DX-SD-2026-001, …). The cutoff does not apply to yearly DX awards,
  and one DX QSO can count toward several awards at once.
- DX ADIF import/export reuses the same ADIF code: import maps COUNTRY (or DXCC) to the
  Country field and FP# from COMMENT; export writes COUNTRY and FP# into COMMENT as
  "FP#-1234". DX import/export touch only the DX log.
- The DX tab has its own world map (`worldmap.php`), coloured the same way as the WAS
  US map: worked + confirmed green, worked gold, worked without an FP# yet tan, not
  worked pale.
  The map is VectorAtlas ([github.com/melenaos/Menelabs.VectorAtlas](https://github.com/melenaos/Menelabs.VectorAtlas)),
  generated from Natural Earth public-domain data and released under CC BY 4.0 with
  attribution to Menelabs — one path per country, keyed by ISO 3166-1 alpha-2 code.
  The Country a member typed is matched to the map case-insensitively, tolerantly
  (extra spaces and common names are handled: England, Scotland and Wales all map to
  the United Kingdom shape, Asiatic and European Russia both map to Russia). A country
  worked only without an FP# shows tan — it counts, but not toward Sky Dancers. A few very small countries are
  too small to draw at this scale, so they are counted but not coloured on the map;
  Antarctica is not drawn. The map colours follow the display theme, like the US map,
  so it stays readable in all nine themes.

## Roster source (v3)

- The roster is the club's member list, and it can come from either of two sources. The
  system checks the roster when a member requests a password (callsign + FP number must
  match) and refuses Silent Key callsigns.
- **1. Main database (recommended):** the club's live member database (fpqrp.sqlite3,
  in the `/members` folder on the server). `install.php` prompts for its full path and
  saves it to `config.local.php` — a server-side file that is **never** in the GitHub
  repository. The award system then reads the roster from that file **read-only**: it
  opens it with SQLite read-only mode and only ever selects the five membership columns
  (`fpn`, `callsign`, `firstname`, `state`, `super`). It **never** reads the password,
  email, phone or address columns, and **never** writes to the file. In the main
  database a Silent Key is marked in the callsign itself ("N9KH (SK)", "K1TXU(SK)",
  "AK9N(sk)"), and `super=1` marks a site admin. When the main database is configured
  it is the roster of record: a pair not in it is not a member.
- **2. members.csv (fallback):** a roster file in the award folder, columns
  `fpn,callsign,firstname,state,is_sk,is_admin`. `install.php` seeds the local members
  table from it. That file is **not** in the GitHub repository (member privacy) — no
  sample is included. The installer provides their own roster file, or sets the
  main-database path instead. When no main-database path is set, or the file is not
  readable, the system falls back to the local members table.
- The roster lookup is one function (`fpwas_roster_lookup` in `db.php`) used everywhere
  the roster is checked, so both sources behave the same way.

## Accounts and passwords (v2, self-contained)

- This system has its own accounts. They are NOT the club website's accounts: a
  member's password here works only for this award, and the club site's password does
  not work here. (That is deliberate, for now at least.)
- To get a password: on the logbook page, enter callsign, FP number and email address.
  The callsign + FP number must match the club roster (a Silent Key callsign is
  refused). The system generates a random 12-character password, stores only its
  `password_hash()` in the users table, and emails the plain password to the address
  given. The password is never displayed on screen.
- **Javelina accounts (v4.4):** a non-member can hold an awards account too. Leave
  the FP# field blank on "Need a password?" and the system creates a Javelina
  account (stored with FP number 0) — no roster check, but the callsign must NOT be
  on the roster: a roster callsign belongs to a member, who must register with their
  FP number instead, and a Silent Key callsign is refused. Since v4.9.0 a Javelina
  account logs QSOs and tracks progress like a member account (the member line
  shows a "Javelina" badge instead of an FP#), but cannot earn any award until
  they join Flying Pigs. On login the roster is checked and a joined callsign
  converts to a member account automatically, log intact. "Forgot
  your password" works the same way — leave FP# blank for a Javelina account.
- Login is callsign + password. "Forgot your password" asks for the same callsign, FP
  number and email; if they match the account, a fresh random password is emailed and
  the old one stops working. If they do not match, the same message is shown either
  way, so nobody can probe for accounts.
- The email address is supplied by the member — the roster has no emails, so it cannot
  be checked against the club's member database. The FP number is the membership check.
  A member who mistypes their email will not receive the password and can simply
  request access again.
- Admins log in the same way (callsign + password). After login, `admin.php` admits a
  user only if they are an admin by either of two sources: the roster's `super` flag (a
  member with `super=1` in the club's main database, or the local members table) OR the
  admin list in `config.php` (callsign + FP number). The config list is the second source
  because AC9HP (Wayne, the award's creator) is not flagged super in the roster. As of
  2026-12-04 the admins are N8IE FP-6, KB9BVN FP-57, W0EB FP-616, KF8FCC FP-5200 (roster
  super) and AC9HP FP-4286 (config list). One admin page (`admin.php`) handles both
  awards: WAS applications and DX applications are both listed and approved there.
- Mail is sent with PHP `mail()`. If your host does not send mail, set
  `FPWAS_MAIL_LOG` in `config.php` to a file path (e.g. `data/mail.log`) and the emails
  are written there instead of being sent — useful for testing, and for hosts where
  `mail()` is broken. The "From" address is `FPWAS_MAIL_FROM` in `config.php`; many
  hosts require it to be an address on your own domain.

## Single sign-on with the chat

- This award system and the Flying Pigs Morse chat room share one database
  (`was.sqlite`) and one login. Both use the session name `FPSESSION` with a cookie
  path of `/`, and a shared session key `$_SESSION['fp_user']` (callsign, FP number,
  name, email, `is_javelina`). Log in on either one and you are logged in on both;
  log out of either one and you are logged out of both.
- A Javelina (a chat member with no FP number) is recognised by the chat only, and
  has no awards account — the awards page treats a chat Javelina as not logged in,
  and clears any awards login left over from an earlier FP login. The one exception
  (v4.4): a Javelina **awards** account (created on the awards page with no FP#) is a
  real awards identity, so it stays logged in on the awards page even when the shared
  key says Javelina, and the chat treats it as a Javelina there. A chat Javelina with
  a different callsign still clears an FP member's awards login, as before.
- The shared session only works while both apps run on the same host (the cookie is
  for the whole site). If the chat is installed on its own (its own `chat.sqlite`,
  standalone mode), there is no shared login.

## Summary and map

- The logbook page shows a summary: states worked, of those with an FP#, of those
  confirmed, and still needed (listed by code), plus the earliest QSO behind each
  worked state. When all 50 states are worked, the summary says whether the member
  qualifies for the Golden Pig, and which states still need an FP member if not.
- Below it is a US map (real state outlines, Albers projection — Wikimedia Commons
  "Blank US Map (states only)", public domain CC0). Each state is coloured: green =
  worked and confirmed, gold = worked but not confirmed, tan = worked without an FP#
  yet (it counts, but not toward the Golden Pig), pale = not worked yet. Hover a
  state for its name and the QSO behind it. The District of Columbia is shown as a
  small circle near Maryland, coloured the same as Maryland, because DC counts as
  Maryland.

## Admin notification

- When a member applies, each address in `FPWAS_ADMIN_EMAILS` (`config.php`) is
  emailed: who applied (callsign, name, FP#), the date, and a link to `admin.php`.
  The application is still created even if the email fails — the pending listing on
  `admin.php` is the record of truth.
- Default notification address is Wayne (AC9HP), ac9hp@protonmail.com. Add the other
  leaders' addresses to `FPWAS_ADMIN_EMAILS` in `config.php`.

## ADIF import

- On the logbook page, "Import ADIF" takes a .adi file from the member's own logger
  (up to 2 MB, 5000 QSOs per import).
- Fields mapped: CALL, QSO_DATE, TIME_ON, RST_SENT, RST_RCVD, BAND, FREQ (MHz, becomes
  KHz — and when BAND is missing the band is worked out from FREQ), MODE, NAME, STATE,
  COMMENT. QSL_RCVD=Y marks the QSO confirmed. A record with neither BAND nor a usable
  FREQ is skipped with "Band is required".
- Mode mapping: CW, SSB (and USB/LSB/Phone), AM stay as they are; FT8, FT4, PSK, RTTY,
  JT65 and other digital modes become Digital; anything else also becomes Digital and
  is noted in the comment, so nothing is silently lost.
- FP# is not a standard ADIF field. It is looked for in the COMMENT as "FP#1234",
  "FP 1234", "FP#-1234" or "FP# -1234" (or an APP_FP_NUMBER field when present).
  Otherwise the record is imported without an FP number — it is logged and it
  counts, but not toward the Golden Pig (WAS) or Sky Dancers (DX) — and the import
  summary lists it with an Edit link so the member can add the FP# after. The FP
  number is stored negative (see "FP numbers are always negative" above).
- A missing RST defaults to 599 and is noted in the comment.
- Each record is validated exactly like a manual entry: a bad callsign, date, UTC, RST,
  band, mode or SPC is skipped and listed with the reason. A record that is already
  in the member's log (same call, date and UTC) is skipped as a duplicate. Import only
  ever touches the logged-in member's own log.
- QRZ lookup (v4.6): a record with no STATE (WAS) or no COUNTRY (DX) has it filled in
  from QRZ before validation — the lookup checks an internal `qrz_cache` table first
  (an entry younger than 180 days is used without calling QRZ), then the QRZ XML API.
  A STATE the file gives is never looked up. The import summary says how many
  states/countries were filled in. QRZ needs credentials in server-only
  `config.local.php` (see "Upgrading from v4.5"); with none set the lookup is off and
  a record with no state still fails validation exactly as before.
- A test file, `was-test-50-states.adi` (in the award folder, not in the GitHub repo),
  imports 50 FT8 QSOs — one per US state, each with a real living FP member and FP# —
  and earns a full 50/50 WAS award. Import it, test the apply/approve/certificate flow,
  then clear it with the "Delete all QSOs" button in the Logbook sub-tab. Because
  all 50 test QSOs have FP numbers, the test import also qualifies for the Golden Pig.
- After import the page shows: imported N, duplicates skipped M, invalid K with
  reasons, and L records imported without an FP number, each with an Edit link.

## ADIF export

- On the logbook page, "Export ADIF" downloads the logged-in member's whole log as a
  .adi file (no filter in this version), named
  `flying-pigs-was-<callsign>-<yyyymmdd>.adi`.
- Fields written: CALL, QSO_DATE (YYYYMMDD), TIME_ON (HHMM), RST_SENT, RST_RCVD, BAND,
  FREQ (MHz, from the stored KHz — only when a frequency was logged), MODE (the stored
  mode: CW, SSB, AM or Digital), NAME, STATE (the SPC), COMMENT, QSL_RCVD (Y if the
  Conf box is ticked, N if not). A standard ADIF header (ADIF_VER 3.1.0, PROGRAMID
  "Flying Pigs WAS") is included.
- The FP number is written into COMMENT as "FP#-1234", appended to any comment text
  already on the QSO, so the file round-trips: importing it again finds the FP# in
  COMMENT. A Javelina QSO (no FP number) has no FP# in its COMMENT. Export only ever
  touches the logged-in member's own log.
- DX ADIF import/export: the DX tab has its own import and export. Import maps COUNTRY
  (or DXCC) to the Country field and FP# from COMMENT the same way, and reads BAND /
  FREQ the same way as the WAS import; export writes BAND, FREQ when a frequency was
  logged, COUNTRY and FP# into COMMENT as "FP#-1234". DX import/export touch only the DX log.

## What you need

- Apache hosting with PHP 7.4+ (fpqrp.org runs PHP 7.4.33)
- The PDO SQLite extension (pdo_sqlite) — standard on PHP hosting; check with a
  phpinfo() page if unsure
- PHP `mail()` working (or set `FPWAS_MAIL_LOG`, see above)
- A directory the web server can write to, for the database

## Files

| File | Purpose |
| --- | --- |
| `index.php` | member login + logbook + progress/map + apply + ADIF import/export |
| `admin.php` | admin login + WAS & DX applications (pending/approved/rejected) + holders — one page for both awards |
| `certificate.php` | printable certificate (holder/admin only) — WAS, DX and the special awards (Golden Pig, Sky Dancers, `?type=special`) |
| `config.php` | settings: DB path, admin list, cert prefixes (WAS-, DX-, WAS-GP-, DX-SD-), mail, admin emails |
| `db.php` | PDO/SQLite setup (WAL mode), schema, rules, admin notification |
| `auth.php` | account auth: request/forgot password, login |
| `mail.php` | mail helper (mail() or mail log) + random passwords |
| `adif.php` | ADIF parser and field mapping |
| `usmap.php` | US state outlines (public domain) + map renderer |
| `worldmap.php` | world country outlines (VectorAtlas, CC BY 4.0) + DX map renderer |
| `install.php` | one-time installer (form: roster source + seed) — DELETE after running |
| `config.local.php` | server-side roster path (main DB), written by install.php — NOT in the repo |
| `members.csv` | the club roster used to seed logins (NOT in the repo — member privacy; the installer provides their own file, or sets the main-DB path instead) |
| `assets/` | was.css, was.js, flying-pig-farm.svg (banner logo) |
| `data/` | fallback protected folder (see below) |

## Install

1. Upload the whole `flying-pigs-was` folder to the site, e.g. as `public_html/was/`
   so it appears at fpqrp.org/was/.

2. Decide where the database file lives. BEST: outside the public web folder entirely,
   so it can never be downloaded. Edit `FPWAS_DB_PATH` in `config.php`. The default
   puts it one level above the award folder:
   `public_html/fpwas-data/was.sqlite`
   That folder is still inside public_html; better is a path above public_html, e.g.
   `/home/<user>/fpwas-data/was.sqlite`. The folder is created automatically; it (and
   the database file) must be writable by the web server user — 0770 on the folder,
   0660 on the file is a good setting. When the folder is created, the system also
   writes a deny-all `.htaccess` into it, so the database cannot be downloaded from
   a browser under Apache — but moving it above `public_html` remains the safest
   option, because the `.htaccess` only helps under Apache and only while it is in
   place. If the database absolutely must live inside
   the award folder, point `FPWAS_DB_PATH` at `data/was.sqlite` — the `data/.htaccess`
   file denies web access to it under Apache, but outside-the-webroot is the safer
   choice.

3. Check the admin list in `config.php`. Admins come from the roster's `super` flag
   OR this list. Default config-list admins are the three club leaders plus Wayne:
   N8IE FP-6, KB9BVN FP-57, W0EB FP-616, AC9HP FP-4286; KF8FCC FP-5200 is an admin
   through the roster (`super=1`). Admins log in at `admin.php` with their callsign and
   password — the pair must be an admin by either source AND have an account (request
   a password first, like any member).

4. Check the mail settings in `config.php`: `FPWAS_MAIL_FROM` (use an address your
   host accepts) and `FPWAS_ADMIN_EMAILS` (add the other leaders' addresses). If
   `mail()` does not work on the host, set `FPWAS_MAIL_LOG` to a file path while
   testing.

5. Visit `https://fpqrp.org/was/install.php` once. It shows a form: enter the full
   path to the club's main member database (fpqrp.sqlite3, in the `/members` folder)
   if you want the live roster read from it, or leave it blank to use the members.csv
   fallback. Then it creates the database and, when `members.csv` is present, seeds
   the members table from it (4,481 roster rows in the club's file). No QSOs are
   seeded — every log starts empty, and no accounts exist yet. If `members.csv` is
   missing AND no main-database path is given, the install stops with a clear message
   instead of creating an empty roster. The main-database path is saved to
   `config.local.php` on the server only — it is never in the repository.

6. **DELETE install.php** (or rename it to `install.php.done`). Anyone who can reach
   it can re-seed the roster.

7. Visit `https://fpqrp.org/was/` and request a password with your callsign, FP number
   and email. Oink.

## Upgrading from v4.7.4

- Replace the v4.8.1 files with the v4.9.0 files (keep your `was.sqlite` database — do not
  delete it). **No manual database change is needed.** Existing users, QSOs,
  applications and certificates are untouched. **Back up `was.sqlite` before
  upgrading**, as always — the merge below is one-way.
- **One shared log:** the WAS and DX logs are now one table. On the first load after
  the upgrade, every DX QSO is merged into the shared log; a DX QSO that is already
  in the WAS log (same call, date, UTC, band and mode) is kept once, with any blank
  fields filled from the DX row. The old DX table is left in place but empty, and
  nothing writes to it again. The merge is safe to re-run — a second load changes
  nothing.
- **One ADIF import:** import a file once and it fills both logs — a record with a
  state goes to WAS, a record with a country goes to DX, and a record with both
  counts for both awards. The import result now says how many of each it imported.
  The WAS and DX exports still write the right fields for their award, and also
  write the other field when a row carries both.
- **Counting unchanged:** no counting rule changed in this release. WAS still counts
  rows with a state, DX still counts rows with a country, the 8 December 2026
  cutoff and the yearly awards are unchanged, and DX application snapshots still
  resolve to the merged rows.

## Upgrading from v4.7.3

- Replace the v4.7.3 files with the v4.7.4 files (keep your `was.sqlite` database — do not
  delete it). **No manual database change is needed.** Existing users, QSOs,
  applications and certificates are untouched.
- **Comment column collapses:** in the WAS and DX logbooks, a long comment no longer
  stretches its row tall. Each row shows a small **View** button instead; click it
  (tap on a phone) to reveal the full comment, and click again to hide it. Hovering
  shows the comment as a tooltip on a desktop.
- **Logbook pagination:** the WAS and DX logs now show 25 rows per page by default.
  A dropdown above each log offers 10, 25, 50, 100 or All rows per page, with page
  controls above and below the log. The yearly tab, the maps and the ADIF export
  are not paginated — the export still downloads the whole log.
- **Counting unchanged:** no counting rule changed in this release.

## Upgrading from v4.7.2

- Replace the v4.7.2 files with the v4.7.3 files (keep your `was.sqlite` database — do not
  delete it). **No manual database change is needed.** Existing users, QSOs,
  applications and certificates are untouched.
- **Tab renamed:** the top-level **Yearly Awards** tab is now called **Yearly WAS Awards**
  (same tab, same `?tab=yearly` address — only the label changed). The fine print on the
  standard views points at the new name.
- **Year tabs wrap:** when there are more year tabs than fit on one row, they now flow
  onto a second row instead of overflowing, so every year stays visible and clickable.
- **Counting unchanged:** no counting rule changed in this release.

## Upgrading from v4.7.1

- Replace the v4.7.1 files with the v4.7.2 files (keep your `was.sqlite` database — do not
  delete it). **No manual database change is needed.** Existing users, QSOs,
  applications and certificates are untouched.
- **Yearly Awards tab:** the yearly WAS / DX / CONUS sections have moved out of the WAS /
  DX Map &amp; Summary views into their own top-level **Yearly Awards** tab. Year tabs at
  the top pick the year (one tab per year with QSOs, plus the current year); the tab
  defaults to the most recent year you have QSOs in, as before. The Yearly tab shows
  its own US states map and world map for the selected year, and the Apply buttons
  there work exactly as before (same certificate series, same admin approval flow,
  same auto-issue of the yearly Golden Pig / Sky Dancers).
- **Counting unchanged:** yearly awards still count only QSOs dated within their
  calendar year, with no 8 December 2026 cutoff; the standard awards keep the cutoff.
  No counting rule changed in this release.

## Upgrading from v4.7.0

- Replace the v4.7.0 files with the v4.7.1 files (keep your `was.sqlite` database — do not
  delete it). **No manual database change is needed.** Existing users, QSOs,
  applications and certificates are untouched.
- **Yearly view default:** the yearly WAS / DX / CONUS views now open on the most recent
  year you have QSOs in when the current year has none. Picking a year in the dropdown
  still shows that year's progress.
- **Plain-English yearly notes:** when the selected year has no QSOs, the page says so
  and lists the years you do have QSOs in. When QSOs in the selected year have no usable
  state (WAS) or country (DX) and so cannot count, the page says how many are affected
  and points at the fix (re-import with STATE / COUNTRY, or enable the QRZ lookup).
- **CONUS badge:** the Uncle Sam pig is now a square ~2" × 2" badge (192 × 192 px) next
  to the CONUS progress line and on the CONUS certificate. The dancing-pigs motif on the
  Golden Pig / Sky Dancers certificates is unchanged.

## Upgrading from v4.6.1

- Replace the v4.6.1 files with the v4.7.0 files (keep your `was.sqlite` database — do not
  delete it). **No manual database change is needed:** a `year` column is added to the
  `applications`, `dx_applications` and `special_awards` tables automatically the first
  time any page loads (`ALTER TABLE ... ADD COLUMN`, in `db.php`). Existing users, QSOs,
  applications and certificates are untouched.
- **Counting cutoff:** only QSOs dated 8 December 2026 or later count toward the standard
  WAS and DX awards (and the Golden Pig / Sky Dancers). Older QSOs stay in the logbook
  but do not count — they are shown muted, and the import summary says how many imported
  QSOs are before the cutoff.
- **Yearly awards:** WAS-2026, WAS-2027, … (all 50 states in one calendar year), the
  yearly DX Award (DX-2026, …), the yearly Golden Pig (WAS-GP-2026-001, …) and the yearly
  Sky Dancers (DX-SD-2026-001, …). Yearly awards count only QSOs from their year, with
  no cutoff. One QSO can count toward several awards at once.
- **Certificate downloads:** every certificate page (standard and yearly, WAS, DX,
  Golden Pig and Sky Dancers) has one-click Download PDF and Download PNG buttons.
  The certificate is rendered in the browser with html2canvas and jsPDF from
  jsDelivr (lazy-loaded, with SRI hashes); if the libraries cannot be reached, the
  page still offers Print → Save as PDF. The PDF is landscape Letter; the filenames
  follow the standalone-download prefixes (e.g. `flying-pigs-was-2026-WAS-2026-001.pdf`).
- **Worked All CONUS (mini award):** the 48 contiguous states (Alaska and Hawaii
  excluded), issued automatically at 48/48 — no application, no admin step. The
  standard CONUS counts QSOs dated 8 December 2026 or later; the yearly CONUS
  (WAS-CONUS-2026-001, …) counts QSOs within one calendar year, with no cutoff.
  Certificate numbers run WAS-CONUS-001, … (standard) and WAS-CONUS-2026-001, …
  (yearly). The certificate shows a winged pig dressed as Uncle Sam. There is no
  CONUS Golden Pig.

## Upgrading from v4.6

- Replace the v4.6 files with the v4.6.1 files (keep your `was.sqlite` database — do not
  delete it). **No manual database change is needed.** Existing users, QSOs, applications
  and certificates are untouched.
- Digital modes (FT8, FT4, PSK, JS8, RTTY and all other digital modes) now count: a dB
  signal report (e.g. -07, +03) is accepted and stored as 599 instead of rejecting the QSO.
  CW/SSB/AM still require a 3-digit RST.

## Upgrading from v4.5

- Replace the v4.5 files with the v4.6 files (keep your `was.sqlite` database — do not
  delete it). **No manual database change is needed:** a `qrz_cache` table is created
  automatically the first time any page loads (`CREATE TABLE IF NOT EXISTS`, in `db.php`).
  Existing users, QSOs, applications and certificates are untouched.
- QRZ lookup for a missing STATE/COUNTRY is off until credentials are added to
  server-only `config.local.php` (never in the repo). The QRZ XML API has no static
  API key — it logs in with a QRZ username and password and returns a session key,
  so add your QRZ login (a QRZ XML Logbook Data subscription is needed for full data):
  `define('FPWAS_QRZ_USERNAME', 'YOURCALL');`
  `define('FPWAS_QRZ_PASSWORD', 'your-qrz-password');`
  A value stored as `FPWAS_QRZ_API_KEY` is tried as a session key when no username/
  password are set (best effort only). Optional: `FPWAS_QRZ_CACHE_DAYS` (default 180)
  changes how long a cached lookup is trusted.
- The SPC (WAS) and Country (DX) boxes on the add/edit forms are no longer marked
  required in the browser: leave one blank and it is filled in from QRZ on save.
  The server still rejects a QSO whose state could not be filled in.

## Upgrading from v4.4

- Replace the v4.4 files with the v4.5 files (keep your `was.sqlite` database — do not
  delete it). **No manual database change is needed:** a `band` column is added to
  the `qsos` and `dx_qsos` tables automatically the first time any page loads
  (`ALTER TABLE` only if the column is missing, in `db.php`), and each existing
  QSO's band is backfilled from its stored KHz value using the standard HF band
  edges (160m 1800–2000, 80m 3500–4000, 60m 5330–5405, 40m 7000–7300, 30m
  10100–10150, 20m 14000–14350, 17m 18068–18168, 15m 21000–21450, 12m 24890–24990,
  10m 28000–29700, 6m 50000–54000). A QSO whose stored frequency falls outside all
  bands, or that has no frequency at all, keeps a blank band — edit it to set the
  band by hand. Existing users, QSOs, applications and certificates are untouched.
- The add-QSO form now has a Band dropdown (required) and Frequency is optional.
  A QSO with a band and no frequency saves fine; a QSO with neither is rejected
  with "Band is required". ADIF files that only have BAND now import, and files
  that only have FREQ still import with the band worked out from the frequency.

## Upgrading from v4.3

- Replace the v4.3 files with the v4.4 files (keep your `was.sqlite` database — do not
  delete it). **No database change is needed:** the new `special_awards` table is
  created automatically the first time any page loads (`CREATE TABLE IF NOT EXISTS`
  in `db.php`), and existing users, QSOs and applications are left alone — a Javelina
  QSO logged before v4.4 now counts, so some members' progress will go up on the
  first load after the upgrade. Applications submitted before v4.4 have snapshots
  without an FP number on each entry; the admin page still works out Golden Pig /
  Sky Dancers eligibility for those from the live log (best effort).
- The FP# field is now optional on "Need a password?" and "Forgot your password?",
  and a QSO counts with or without an FP number. The progress line shows the FP
  count as well ("50/50 states, 42 with FP#"), the admin page shows special-award
  eligibility on each pending application, and approving an all-FP application
  issues the Golden Pig or Sky Dancers certificate with the standard one.
- A non-member can now request an awards account (Javelina account, FP# left blank).
  A roster callsign cannot register as a Javelina — it must use its FP number.

## Upgrading from v3

- Replace the v3 files with the v4 files (keep your `was.sqlite` database — do not
  delete it). No database change is needed: the DX tables already exist, and the
  FP-negative migration from v3 still runs for any rows it has not normalised yet.
  QSOs, applications and accounts are left alone.
- The page now has two top-level tabs (WAS Award, DX Award), each with its own three
  sub-tabs (Logbook, Map (& Summary for WAS), ADIF Import / Export). The WAS logbook,
  US map, Apply button and holders list all live in the WAS Award tab, and the DX tab
  has its own world map and its own ADIF import/export. Nothing about the logs or the
  awards themselves changed. The theme picker moved to a bar above the tabs, reachable
  from either award.
- Admin access now comes from the roster's `super` flag OR the `config.php` admin list
  (see above). KF8FCC FP-5200, flagged `super=1` in the roster, is now an admin; Wayne
  confirmed 2026-12-04 to leave him in. AC9HP still has admin access through the
  config list.
- The database folder is now protected automatically: when the folder holding
  `was.sqlite` is created, a deny-all `.htaccess` is written into it (see step 2
  above). Moving the database above `public_html` is still the safest option.

## Upgrading from v2

- Replace the v2 files with the v3 files (keep your `was.sqlite` database — do not
  delete it). The DX tables (`dx_qsos`, `dx_applications`) are created automatically
  the first time any page loads; QSOs, applications and accounts are left alone.
- FP numbers stored by v2 (positive integers) are normalised to negative automatically
  on the first page load after the upgrade; the roster (members table) stays positive.
  Nothing else needs to be done.
- To switch the roster to the live main database after upgrading, run `install.php`
  again (before deleting it) and enter the main-database path; or set
  `FPWAS_ROSTER_DB_PATH` in `config.local.php` by hand.

## Upgrading from v1

- Replace the v1 files with the v2 files (keep your `was.sqlite` database — do not
  delete it). The users table is created automatically the first time any page loads;
  QSOs and applications are left alone.
- V1 logins (callsign + FP number, no password) no longer work. Every member,
  including admins, must request a password once, as in step 7 above.

## How it works / notes

- Login: callsigns are matched case-insensitively; a trailing /SK in the roster is
  stripped for matching. Silent Key callsigns cannot get an account. Login matches
  callsign AND FP number together at request time, so the roster quirks are handled:
  FP-2421 and FP-3908 each belong to two members, and K1TXU is both a Silent Key
  (FP-1603) and a living member (FP-4242) — each gets in with their own pair, and the
  SK holder of a reissued call is still refused. At login time only the callsign and
  password are asked; if a callsign holds two accounts (reissued call), each password
  opens its own account.
- A member can only see and change their own QSOs. The Conf box is per QSO; ticking
  it is a promise that the QSO is confirmed, and the admin sees the Conf status for
  every state in the application.
- Applying stores a snapshot of the 50 states (state → callsign/date/mode/conf/FP#)
  so the admin reviews exactly what was submitted, even if the member's log changes
  later. The admins are emailed at the same time. The FP# in the snapshot is what
  decides the Golden Pig (WAS) and Sky Dancers (DX) — see "Counting rules" and "DX
  Award" above.
- Approving assigns the next sequential certificate number (WAS-001, WAS-002, …) and
  records the approving admin and date. When the snapshot is all FP, the Golden Pig
  (WAS-GP-001, …) or Sky Dancers (DX-SD-001, …) certificate is issued in the same
  transaction. Rejecting needs a reason, which the applicant sees on their log page;
  they can fix the log and re-apply.
- Certificates: only the award holder (logged in as that callsign) and admins can open
  one. Anyone else gets a plain "not found". The certificate page has a Print button
  (print CSS included) and a Download button that saves a standalone HTML copy of the
  certificate, plus one-click Download PDF and Download PNG buttons (html2canvas and
  jsPDF from jsDelivr, lazy-loaded; the PDF is landscape Letter, and the filenames
  follow the standalone-download prefixes, e.g. `flying-pigs-was-2026-WAS-2026-001.pdf`).
- Database: SQLite in WAL mode with a 5-second busy timeout, so members logging at
  once do not lock each other out. Back it up by copying `was.sqlite` (plus
  `was.sqlite-wal` if present). The members table can be re-seeded from `members.csv`
  by running `install.php` again — but that wipes nothing else; QSOs, applications
  and accounts are left alone.

## Roadmap — proposed awards (not yet approved)

These are ideas for future awards, tabled for now — none is approved or
scheduled. They are listed here so members can see what is being considered.

**Club awards — the log already has the data:**
- **Worked All Pigs** — work a set number of fellow Flying Pigs members
  (e.g. 50, 100, 250). The log already records FP numbers.
- **Worked a member in every state** — one FP member per state.
- **Worked the leaders** — work all three club leaders
  (N8IE, KB9BVN, W0EB).

**Band awards — the log already has band and state:**
- **Single-band WAS** — all 50 states on one band (e.g. 40m or 20m).
- **5-band WAS** — all 50 states on five bands.
- **160m WAS** — all 50 states on top band.

**DX awards — the log already has country:**
- **WAC (Worked All Continents)** — six continents.
- **WAZ (Worked All Zones)** — the 40 CQ zones (needs a
  country-to-zone lookup table).

**Power awards — would need a power field in the log:**
- **Milliwatt awards** — work states or countries with 1 watt or less
  (or 100 milliwatts).
- **Miles per watt** — work a station at, say, 1,000 miles per watt or
  better. Needs a power field and a grid square to compute distance.

**Portable awards — would need a reference in the log:**
- **SOTA** — work summit activators.
- **POTA** — work park activators.

**Grid awards — would need a grid field in the log:**
- **Worked 100 / 250 grid squares** — Maidenhead grid squares.
