# cthm-hotel

Working notes for Claude Code. Read this first, then the rules in `hotel/CLAUDE.md` (Laravel) before touching PHP.

## What the project does

cthm-hotel is a hotel property management system (PMS) for running daily hotel operations. One login can run several properties; each property has its own rooms, rates, staff roles, business date and settings. The demo property is "Hospitality Management" (short code HM), timezone Asia/Manila, currency PHP, check-in 14:00, check-out 12:00.

Screens that work today:

- **Front desk** (`/front-desk/*`): Overview, In House ("Guests in Hotel"), Early Arrival Queue, Bookings, Room Plan (tape chart), Guests (history), Bills & Payments (billing), Cashbox, Companies & Agents (billing accounts), End of Day (night audit), Booking Calendar, Waitlist, Blocked Rooms, Group Bookings, Reports.
- **Housekeeping** (`/housekeeping/*`): Room Board, Tasks, Queue Rooms, Lost & Found, Laundry, Maintenance, Daily Summary.
- **Food and beverage** (`/food-and-beverage/*`, gated by `fb.view`): a shell with seven modules (Restaurant POS, F&B Dashboard, Kitchen Display, Menu, Ingredients, Kitchen Inventory, Outlets). Every module is a placeholder page until it is built.
- **Hotel and admin** (`/hotel`, `/admin`, `/properties`, `/users`, `/roles`, `/role-profiles`, `/business-date`, `/config`): staff, property settings, business date, audit log.

Gaps, as of the latest work (check before relying on any of these): the laundry folio posting, the restaurant till, the room move from the tape chart, the rate change, group cancel and edit, the occupant list on the registration card, ID photos, deposit waive and refund. Booking payment: a deposit taken at booking is posted as an Advance payment on the folio in the same transaction as the booking. Refunds and waiving a deposit at booking are not built. The booking file (guest history review, special request review, payment arrangement, confirmation to the guest) shows incomplete for older bookings, since nothing is backfilled. Staff record the confirmation method; the system sends no email. Booking conditions on the confirmation are a default text until a property has its own.

Booking rates apply the room type price, the matching season and the chosen rate plan, and the night audit posts each night's own rate. Not priced yet, and listed as "not included" on every quote: children, extra beds, room levy, long-stay discounts, vouchers, company and agent rates, and group booking prices. A season whose minimum nights is not met is left out of the price, and the quote says so. A waitlist entry is a reservation with status Waitlist. It holds no room, and nobody is told automatically when a room opens.

Rate restrictions (stop-sell, closed to arrival or departure, minimum and maximum nights) are set under Settings → Rates and stored in `rate_restrictions`. `App\Support\Pricing\RateRestrictions` works out which ones a stay breaks. New booking, booking a waitlist entry, changing a booking and booking a group all check it on the server and refuse with 422 on `rate_restrictions`. A user with `reservations.override_restrictions` (Hotel Admin) can send `restriction_override_reason`; `App\Support\Reservations\RestrictionOverride` keeps it in `reservation_changes` and the audit log. A change to a booking checks only what changed, and an in-house guest can always leave early. Groups have no rate plan, so only rules for every plan apply to them. Any new way to save a booking must call both classes.

Who pays: a stay's room (and its tax) can be billed to a company or travel agent approved for billing; the guest pays the extras. The choice is kept on the folio and can change until check-out, when `App\Support\Folio\Payers` moves the room off the folio as a "Billed to Account" credit and records an Invoice in `city_ledger_entries`. What the guest owes is `payer.guest_owes`, not the folio balance. Recording an account's payments, credit limits, commission, emailed invoices and billing a group booking to an account are not built.

Desk controls, all enforced on the server: check-in (single or group) needs the main guest's ID number on file or an `id_waiver_reason` from any desk user. Check-out needs a room night on the bill (`App\Support\Folio\UnchargedStay`): the desk charges the first night with `POST /reservations/{id}/room-night`, or a user with `folio.waive_room_charge` gives a `no_room_charge_reason`. Both reasons are kept in `reservation_changes` and the audit log. The check-out dialog saves nothing until its last step: the night, payer, payments and deposit moves are held there, shown through `POST /reservations/{id}/check-out-preview` (which runs them and rolls back), and sent as `actions` with `POST /reservations/{id}/check-out` (`App\Support\Reservations\CheckOutActions`). When `room_charges_allowed` is off, `App\Support\Folio\RoomCharges` keeps food, minibar, laundry, spa and taxi off the bill, at the front desk and at the restaurant POS. The people in a room are limited by the room type's adults plus children capacity when both are set.

The cashbox (`App\Support\Cashbox`, stored in `cashier_sessions` and `cashier_transactions`) is one per hotel and shared by the shift. `Ledger` and `Deposits` add every cash movement to it as they post, so nothing else should write to it. Cash posted while it is closed is allowed and not listed. Restaurant POS cash is not in it.

The other people in a room are rows in `stay_occupants`. New booking and the waitlist save the names given (optional, with children's ages) through `StayGuests::saveBooked`, and check-in opens one card per person booked with those names filled in. IDs are taken at check-in. A card left empty is not saved, and an adult it stands for needs a reason.

Unconfirmed bookings (Requested, Held, Pending Payment) hold a room, so Bookings and Room Plan show them. `POST /reservations/{id}/confirm` (`App\Support\Reservations\Unconfirmed`, needs `reservations.amend`) makes one Confirmed; until then it cannot be given a room, checked in or marked a no-show. End of Day warns about the ones due. No screen creates these statuses yet, only the sample data, and a hold does not expire by itself.

The Early Arrival Queue is a different thing: a Confirmed booking for today whose guest has arrived before the room is ready. The booking keeps its status; `reservations.queued_at` and the other `queue_*` columns record the wait, and `App\Support\ArrivalQueue` works out the queue status (Arrived – Waiting, Room Pending, Ready for Check-in) from the room. Joining the queue makes the room's clean Urgent, a checkout clean for a queued room is created Urgent, and check-in (single or group) ends the queue entry. Housekeeping sees the same rooms on Queue Rooms. The app sends no SMS: the front desk calls the guest.

`docs/system-context.md` is out of date. It says the project has no controllers or screens yet. That is no longer true.

## Where things live

```
hotel/   Laravel 13 API on PHP 8.5, Sanctum auth, PostgreSQL in dev, SQLite in tests
fe/      Vue 3 + TypeScript + Vite + Tailwind 4 + FontAwesome (the front-end app)
context/ background notes (mostly empty)
docs/    system notes and configuration notes (system-context.md is stale; docs/ is gitignored)
DESIGN.md  design system: colors, layout, components, typography, UX rules
DEPLOY.md  free hosting guide (Neon, Render, Cloudflare Pages) and the production .env checklist
render.yaml  Render blueprint for the API (hotel/Dockerfile, hotel/docker/start.sh)
skills/  content-writing skill
scripts/ validation: validate-on-edit.sh (the edit hook) and validate.sh (run every check by hand, --watch to loop)
```

**Validation loop.** `.claude/settings.json` runs `scripts/validate-on-edit.sh` after every Edit or Write. A PHP edit under `hotel/` runs Pint on that file and the full Pest suite. A front-end edit under `fe/` runs `vue-tsc --build` and `vite build`. A failure comes back as a blocker: fix it before moving on to anything else.

### Back end (`hotel/`)

- `routes/api.php`: every API route, in one file. The property routes sit under `/api/properties/{property}/...` with `property.access` and `permission:` middleware. Housekeeping routes are under `/housekeeping`, with read routes gated by `housekeeping.view` and write routes by `housekeeping.update`.
- `app/Http/Controllers/`, by area:
  - `FrontDesk/`: reservations, guests, rooms, folios, night audit, group bookings, room transfers, check-in details.
  - `Housekeeping/`: board, tasks, lost and found, maintenance, laundry.
  - `Hotel/`, `Config/`, `Properties/`, `Users/`, `Roles/`, `RoleProfiles/`, `Auth/`, `Audit/`, `BusinessDate/`.
- `app/Support/`: shared logic used by controllers.
  - `Access/`: permission and role definitions, including `RoleDefinitions`.
  - `Folio/`: `Folios::openMissing()` and `recalculate()`, `Ledger` (all folio writes), `Payers` (who pays, and billing accounts).
  - `Pricing/`: `RateEngine` (the price of a stay) and `RateRestrictions` (the dates and lengths of stay that are closed).
  - `Housekeeping.php`: task creation and time helpers.
  - `NightAudit.php`, `RoomOccupancy.php`, `RoomReadiness.php`, `GuestIdentity.php`, `BusinessDate.php`, `Audit/AuditLogger`.
  - `SampleData.php`: demo data.
- `database/migrations/`: the schema. The table list is also in `database/cthm-hotel.dbml`.
- `tests/Feature/Http/Controllers/<Area>/`: Pest feature tests, one file per controller. `tests/Support/Access.php` has helpers: `Access::propertyPayload()` and `Access::userWith([...permissions])`.

Operational tables (reservations, guests, folios, laundry, housekeeping tasks) are read and written with `DB::table()`, not Eloquent models. Match the nearby code.

### Front end (`fe/src/`)

- `router/index.ts`: all routes. Each area has a layout (`FrontDeskLayout`, `HousekeepingLayout`, `HotelLayout`).
- `lib/`:
  - `api.ts`: the axios client. The token is stored under `cthm_token`. `errorMessage(e)` gives the first Laravel validation message.
  - `session.ts`: `can(permission)` for showing or hiding controls. The API enforces the same permissions.
  - `properties.ts`: `workingProperty`, the property the user is working in.
  - `front-desk.ts`: sidebar entries for the front desk.
  - `housekeeping.ts`: housekeeping sidebar entries, task and room types, `hkUrl()`, `loadBoard()`.
  - `fb.ts`: food and beverage module list and `fbUrl()`. The shell is `layouts/FbLayout.vue`; placeholder pages are in `views/fb/`.
  - `reservation-detail.ts`: the reservation detail type, `PAYMENT_MODES`, `ID_TYPES`, `GENDERS`, `formatMoney`, `shortDate`.
  - `laundry.ts`: laundry types, the next-step map, `piecesOf()`.
- `components/`: sidebars and dialogs, for example `CheckInSidebar`, `NewBookingPanel`, `RoomTransferDialog`, `CheckOutDialog`, `RegistrationCardDialog`, `BookingConfirmationDialog`, `ReservationDetailPanel`, `LaundryLogSidebar`, `LaundryDocketDialog`, `NewHousekeepingTaskSidebar`.
- `views/front-desk/`, `views/housekeeping/`, `views/hotel/`, and the rest by area.
- `icons.ts`: every FontAwesome icon used in the app must be imported and added to the library here. `Icon.vue` takes the icon name, for example `shirt`, `print` or `xmark`.

## Conventions

**Design.** Read `DESIGN.md` before making or changing any screen, component or style. It is the target design for the whole app. Where it differs from the shadow, icon or corner notes below, `DESIGN.md` is the goal and the notes describe the code today; its last section says how to handle the parts not migrated yet.

**Permissions and access.** Permission names look like `front_desk.view`, `housekeeping.view`, `housekeeping.update`, `housekeeping.supervise`, `config.view`. A supervisor is a user with `housekeeping.supervise`. Every property route also checks that the user is attached to that property, so a user with access to one hotel gets a 403 on another.

**Errors.** Validation failures use `ValidationException::withMessages` (422). Business rules that fail use `abort_if` or `abort_unless` with a plain message. The UI shows the first message through `errorMessage(e)`.

**Audit.** Every change that matters records an event with `AuditLogger::record(event, subject, changes, property)`. Event names look like `reservation.room_transferred` and `laundry.advanced`.

**Business date.** Use `BusinessDate::current($property)`, not `now()`, for anything tied to the hotel day (arrivals, departures, stays, charges).

**Money.** Store decimals in the database and cast with `(float)` before returning them. PostgreSQL returns decimals as strings. Currency symbol is ₱ (PHP) throughout the UI. The laundry screens and docket use the same format helper, so keep new money output consistent.

**Sidebars and overlays.** Panels open as right-side sidebars or centred dialogs with local state, not as new URLs. A click outside a sidebar does not close it: use its Close button, so a stray click cannot lose what was typed. Use `fixed inset-y-0 right-0 z-50` for a sidebar and `z-40 bg-ink/40` for its backdrop. Sidebars and dialogs take focus when they open (`tabindex="-1"` and `focus()` on mount) so Escape works.

**Text sizes.** `main.css` sets the scale from `DESIGN.md`: `text-xs` 12px, `text-sm` 13px, `text-base` 14px (body text with no class), `text-lg` 16px, `text-xl` 18px, `text-2xl` 24px, `text-3xl` 26px, `text-4xl` 28px, `text-5xl` 30px, `text-6xl` and up 32px. Page titles use `text-2xl` to `text-4xl`, section titles `text-lg` or `text-xl`. Do not use `text-[...]` sizes. To size an icon, use a FontAwesome class such as `fa-xl`, not a text class.

**Shadows.** No shadow on in-page cards and sections. Keep shadows on sidebars, modals, popovers and controls only.

**Tailwind.** Brand tokens: `bg-brand`, `hover:bg-brand-dark` (hover shade), `bg-brand-soft`, `bg-brand-subtle`, `bg-canvas` (page background), `ring-brand-line`, `text-ink`, `text-muted`, `rounded-xs`, `rounded-sm`, `bg-ink/40` for overlays.

**Test helpers.** Pest helper functions are global. Their names must be unique across the whole test suite. Use a short prefix per area, for example `ln` for laundry, `hk` for housekeeping, `transferRoom` for room transfers.

**Naming in the UI.** Use plain words that front-desk staff recognise. Earlier renames: "In House" became "Guests in Hotel", "Reservations" became "Bookings".

## How work gets done

1. **Backend first.** Add the controller method, the route in `routes/api.php` and a Pest test in the matching `tests/Feature/Http/Controllers/<Area>/` folder. Run the narrowest test:
   ```
   cd hotel
   php artisan test --compact tests/Feature/Http/Controllers/<Area>/<File>.php
   vendor/bin/pint --dirty --format agent
   ```
   Before finishing a PHP change, run the area folder and the front-desk folder together, then `vendor/bin/pint --test --format agent`.
2. **Then the screen.** Add the view or sidebar, register any new icon in `fe/src/icons.ts`, add a route in `router/index.ts` if it is a page, and add a sidebar entry in `lib/front-desk.ts` or `lib/housekeeping.ts`.
3. **Check the front end.**
   ```
   cd fe
   npx vue-tsc --build      # must exit 0
   npx vite build           # must exit 0
   ```
4. **Check in the browser when the change is user-facing.** The dev app runs at `http://localhost:5173` and the API at `http://127.0.0.1:8000/api` (returns 401 when not logged in). Edge is installed; drive it with `playwright-core` from a folder outside the repo (for example the session scratch folder), using `channel: 'msedge'`. Keep test scripts out of the project.
5. **Report what was not verified.** If a screen was not clicked through, say so.

Dev servers: `composer run dev` in `hotel/` starts the API, and `npm run dev` in `fe/` starts Vite.

## Working rules

- Ask before writing to the dev database beyond what the user asked for. Say what each test writes, and clean up test records where the app allows it. Some records (delivered laundry, folio deposits, housekeeping tasks) cannot be deleted from the UI.
- Never put login details, tokens or passwords in files, commits or CLAUDE.md. Pass them as environment variables for a one-off browser run.
- Do not change user roles or permissions to make a test pass. Ask for an account with the right role instead.
- Do not commit anything in `hotel/storage`, `.env` files or `node_modules`. The repo has existing uncommitted changes from earlier work; check `git status` before committing and only stage what the task changed.
- Commit only when asked. Commit messages end with the attribution lines from the session.
- Keep the file list in this document up to date when a new area or top-level folder is added.
