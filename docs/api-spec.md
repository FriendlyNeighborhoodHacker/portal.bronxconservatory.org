# BCM Portal — API Specification

**Status: built (December 2 2026), phases 0 to 3:** the admin API, its 135
endpoints, and the MCP server that wraps them. Not built: OAuth (phase 4) and
the `my/` endpoints, login and card payments for an app (phase 5). §6 says
what was built and where it differs from the plan this document began as.
This document is the contract; `www/api/_lib/registry.php` is its
machine-readable form, and where the two differ the registry is what runs.

A JSON HTTP API for the portal. Its first client is an admin's AI agent,
through an MCP server that wraps these endpoints. Its second will be an iOS
app for teachers, parents and students. So every endpoint states who may call
it, and the admin surface is built first.

The API is a **thin JSON wrapper over the management classes** in `www/lib/`.
An endpoint authenticates the caller, reads the parameters, calls the method
the web page calls, and serializes the result. The site and the API apply the
same rules because they run the same code.

It follows the two sibling APIs:

- `../hackleyclubz.org/docs/api-spec.md` §1-§2 for the conventions: one PHP
  file per operation, `verb_noun.php`, GET reads and POST writes, one
  envelope, always HTTP 200, Bearer tokens, a JSON-lines request log.
- `../westchester-jewish-basketball/` for everything built on top of that:
  `Api::run`, the endpoint registry, scopes, typed error codes, and the MCP
  server generated from the registry. Its code (`www/api/_lib/`,
  `www/mcp/index.php`, `www/lib/ApiTokens.php`, `ApiLog.php`,
  `Exceptions.php`) is the starting point and is ported, not reinvented.
  (Its `docs/api-spec.md` is missing §1 to §4.6 at HEAD; the full text is in
  `git show 3260461:docs/api-spec.md`.)

## Decisions to review

| # | Decision | Where |
| --- | --- | --- |
| 1 | **Every agent is a real person's agent.** A token belongs to a real user and acts as that user, with that user's permissions; there are no bot accounts. This differs from WJBL, where the agent had its own account. | §2.2 |
| 1a | **Expect most users to run an agent one day**: teachers, parents and students, not only admins. So nothing in the design is admin-only by construction; admins are simply first. | §2.2, §6 |
| 2 | A person makes **her own tokens** on her profile (admins only, to begin with). Nobody hands a token to anybody. New tokens are read-only unless full access is chosen. | §2.1, §2.3 |
| 3 | The activity log records **how each action arrived** (`web`, `api`, `mcp`, `cron`) and which token, so "she did it" and "her agent did it through MCP" can be told apart and filtered. | §2.4 |
| 4 | **Money never moves on a flag.** The site shows a line-item dialog before posting charges. The API's equivalent: a `preview_` endpoint returns the lines and a total, and the write must send that total back (`expected_total_cents`); a mismatch answers `conflict` and posts nothing. | §3.1 |
| 5 | Money writes that the site does not protect against a double submit (record payment, scholarship, custom entry, moving credit to a parent) take a `request_id`; a repeat returns the first result. Agents retry. | §3.2 |
| 6 | Rules that lived in `_eval.php` pages moved into the management classes, so the page and the endpoint share them. | §6 |
| 7 | Read permissions move into the management classes as `canView...` / `assertCanView...` methods. | §2.5 |
| 8 | Logs stay developer-only, as on the site. | §4.17 |
| 9 | **A read-only SQL endpoint, for now**, ported from WJBL, so the agent can answer any question about the data while the system is being migrated. Admin only, behind its own scope, secrets withheld, every query logged, and meant to be retired. | §4.18 |
| 10 | The token goes in a header where the client can send one. For Claude's Connectors screen, **a token in the MCP URL is allowed for now**, behind a config flag and limited to expiring connector tokens, as a stopgap for the migration. OAuth replaces it later. | §5.1 |
| 11 | The admin surface and MCP are built now; `my/` endpoints, login and card payments wait for the app. | §6 |

---

## 1. Conventions

Identical to WJBL §1 unless noted.

- **One file per operation** under `www/api/<area>/verb_noun.php`. No router.
- **Verbs:** `get_` (one), `list_` (many; "get by X" is a filter),
  `search_` (typeahead, `{id, label}`), `create_`, `update_`, `delete_`
  (the site's soft delete), `restore_`, `set_` (replace a value or a set),
  `add_` / `remove_` (one link), `send_` (**sends email, always and only**),
  `preview_` (writes nothing; says what a write would do), and the site's own
  words: `cancel_lesson`, `move_lesson`, `convert_lead`, `validate_import`,
  `commit_import`, `carry_forward_reservations`.
- **GET** reads, parameters in the query string. **POST** writes, parameters
  as form fields, multipart or a JSON body, read from one merged bag.
- **Parameters:** scalars plain, booleans `1`/`0`, arrays as a JSON array.
  `update_` endpoints change only what is sent; sent empty clears.
- **Optional semester.** `semester_id?` left out means
  `SemesterManagement::resolveDefaultSemester()`. The admin's semester
  selector is session state and does not exist in the API.
- **Envelope:** HTTP 200, `{ "ok": true, "data": {} }` or
  `{ "ok": false, "error": { "code", "message" } }`. The message is the
  management layer's exception message, never swallowed.

| `error.code` | Meaning |
| --- | --- |
| `bad_request` | parameter missing or malformed, wrong HTTP method |
| `not_authenticated` | no token, or unknown, expired, revoked |
| `forbidden` | the token's user may not do this |
| `scope_required` | the user could, but this token was narrowed |
| `not_found` | no such record |
| `validation_failed` | the management layer refused the input |
| `conflict` | the slot is taken, or the figures changed since the preview |
| `query_refused` | the SQL endpoint refused the statement (§4.18) |

- **No CSRF** on `api/` (a Bearer token is not sent ambiently).
- **Dates:** datetime ISO-8601 with the site's offset (`Settings::timezone()`);
  date `YYYY-MM-DD`; time of day `HH:MM`. Day of week as the site stores it,
  plus its name.
- **Money:** integer cents, in fields named `..._cents`. Requests too.
- **Paging:** long lists (students, users, leads, ledger, logs) take `limit`
  (default 50, max 500) and `offset`, and return `total`. Lists bounded by a
  semester return everything.
- **Never serialized:** `password_hash`, verification and reset tokens,
  `api_tokens.token_hash`, file blobs. `ApiSerialize` builds every resource
  from a list of named fields, so a new column is not exposed by accident.

Skeleton, as WJBL:

```php
require_once __DIR__ . '/../_lib/api.php';
Api::run(__FILE__, function (UserContext $ctx, array $p): array {
    LessonManagement::cancelLesson($ctx, $p['lesson_id'], $p['reason'], $p['rebookable']);
    return ['lesson' => ApiSerialize::lesson(LessonManagement::getLesson($p['lesson_id']))];
});
```

`Api::run` finds the endpoint in the registry, checks the method,
authenticates, checks scope and access, reads typed parameters into `$p`,
runs the handler, and writes the envelope and the log line.

---

## 2. Authentication and permissions

### 2.1 Tokens

`Authorization: Bearer <token>`. 32 random bytes in hex, shown once; the
database keeps the SHA-256 hash.

```sql
CREATE TABLE api_tokens (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  user_id       INT NOT NULL,                 -- the account the token acts as
  kind          VARCHAR(20) NOT NULL DEFAULT 'header',    -- header | url | oauth | app_session
  name          VARCHAR(100) NOT NULL,        -- "Claude connector"
  token_hash    CHAR(64) NOT NULL,
  scopes        VARCHAR(1000) NOT NULL DEFAULT 'read',  -- '*' = whatever the account may do; else a space-separated list
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_used_at  DATETIME DEFAULT NULL,
  expires_at    DATETIME DEFAULT NULL,
  revoked_at    DATETIME DEFAULT NULL,
  UNIQUE KEY uq_api_tokens_hash (token_hash),
  KEY idx_api_tokens_user (user_id),
  CONSTRAINT fk_api_tokens_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;
```

One table serves all three ways a token comes to exist: made by hand
(`header` or `url`, now), issued by the OAuth flow (`oauth`, §5), issued by an app
login (`app_session`, later). In `schema.sql` and a migration.

**Making one.** Profile > API Access (`profile/api_tokens.php` + `_eval`):
name it, choose read only (the default) or full access, optionally tick SQL,
choose header token or connector token (§5.1), set an expiry, copy it once.
The page lists her tokens with last-used time, **Renew** (a new token of the
same kind and scopes; the old one is revoked) and **Revoke**. Shown to
admins only at first; it opens to teachers, parents and students once the
endpoints they can reach have been exercised as each of those roles (phase
5), with no change to the page. Making, renewing and revoking a token are
logged.

Developers also get Admin > Maintenance > API Tokens: every token, whose it
is, when it was last used, and Revoke. Nobody makes a token for someone
else.

A token stops working the moment its user is deleted (soft) or may no longer
have tokens. `ApiTokens::mayHaveTokens()` is the one place that says who
may: admins, for now. Opening API access to everyone (phase 5) is changing
that one function.

The form's choices: **Read only** (`read`, the default), optionally with
**read-only SQL** (`read sql:read`), or **Full access** (`*`); a **header
token** or a **connector token** (§5.1); and how long it lasts (a connector
token: 90 days at most, 30 by default).

### 2.2 The rule

> A token can do **what its user can do on the site**, as that user.

Two principles sit behind it:

- **No bots without a person.** Every token belongs to a real user's
  account, and every call is that person acting. There is no agent or
  service account, and none should be added: an action in this system is
  always answerable to someone who can sign in.
- **Agents will be ordinary.** In time most users, a parent checking next
  week's lesson or a teacher marking attendance, may do it through an agent.
  The API, the token page and the MCP server are therefore built for every
  role: the MCP tool list is whatever that user may call (a parent's agent
  sees a parent's tools), read rules are per person (§2.5), and the `my/`
  endpoints (§4.16) serve agents as much as the app. Admins come first only
  because that is the first need.

`ApiAuth` builds `new UserContext($user['id'], (bool)$user['is_admin'])`,
the same object the site builds, and every management method decides as it
already does. An admin's token is an admin, and loses that the moment she
does. A teacher's token (later, for the app) can mark attendance on their
own lessons and nothing else, because
`LessonManagement::assertAdminOrEffectiveTeacher` already says so.

`super` and impersonation never apply: a token says exactly who is acting.

Two things a token cannot do even for an admin, because they would let an
agent widen its own reach: there is no endpoint that makes or changes
tokens, and none that sets a password. Changing who is an admin
(`set_user_role`) is behind its own scope, `users:admin`.

### 2.3 Scopes: optional narrowing

A token's scopes are `*` (no narrowing) or a list; a list removes powers
from that one token. The form that makes a token offers two presets, **"Read
only" (`read`), which is selected by default,** and "Full access" (`*`),
which has to be chosen on purpose; the rest exist for a hand-made token.
Moving an agent from reading to writing is making it a new token.

| Scope | Allows |
| --- | --- |
| `read` | every GET the user may call, except logs |
| `people:write` | students, teachers, parents, users, instruments, links |
| `users:admin` | admin and developer flags |
| `schedule:write` | reservations (not their status), hold blocks, lessons, attendance, notes, materials |
| `billing:write` | anything that posts to a ledger: reservation status, duration change, payments, scholarships, entries, credit moves, installment fees |
| `leads:write` | leads and uncompleted inquiries |
| `semesters:write` | semesters, fees, locations, class days and dates, teacher assignments, carry-forward |
| `content:write` | announcements, email templates, settings |
| `imports:write` | committing an import (validating needs `read`) |
| `email:send` | every `send_` endpoint |
| `logs:read` | activity and email logs (the user must also be a developer) |
| `sql:read` | the read-only SQL endpoint (§4.18; the user must be an admin). Not part of `read`: a "Read only" token gets it only if ticked |

### 2.4 Telling the agent's work from the person's

The activity log records her as the actor, since the agent acts as her. It
also records **how** each action arrived, in two new columns on
`activity_log` (schema.sql + migration), so it can be filtered and counted
rather than dug out of the metadata:

```sql
ALTER TABLE activity_log
  ADD COLUMN via VARCHAR(10) NOT NULL DEFAULT 'web',   -- web | api | mcp | cron
  ADD COLUMN api_token_id INT DEFAULT NULL,            -- which token, for api and mcp
  ADD INDEX idx_activity_log_via (via);
```

- `web`: a page on the site. `api`: a direct HTTP call to `api/`. `mcp`: a
  tool call through the MCP server, which is to say an AI agent. `cron`: a
  scheduled job (`bin/`).
- `Api::run` sets `ActivityLog::$via` and `ActivityLog::$apiTokenId` for the
  request; the MCP server sets `mcp` before it runs the endpoint in-process.
  `ActivityLog::log` writes them on every entry, so no management method
  changes and none can forget.
- Admin > Maintenance > Activity Log shows a badge on those entries ("MCP ·
  Claude connector", the token's name) and filters by `via`. The same badge
  appears wherever the site shows who did something from the activity log.
- `logs/list_activity` takes `via?` and returns both fields.

The request log (§5.3) carries the same `via` and records every call,
reads included. Revoking the token stops the agent without touching her
account.

### 2.5 Who may read what

Writes are already checked in the management classes. Reads are checked by
pages (`require_admin()`, "is this my child?"). The API needs those answers
in the classes:

| Method | True for | Status |
| --- | --- | --- |
| `LessonManagement::canUserViewLesson` | admin, effective teacher, the student, their parents | exists |
| `ResourceManagement::canUserDownload` | same, via the lesson | exists |
| `StudentTeacherManagement::canViewStudent($ctx, $id)` | admin, the student, their parents, a teacher with a reservation or lesson for them in a current or future semester | **new** |
| `Billing::canViewStudentLedger($ctx, $id)` | admin, the student, their parents (not teachers) | **new** |
| `UserManagement::canView($ctx, $id)` | admin, self, parent of | **new** |

Each has an `assertCan...` twin throwing `ForbiddenException`, and
`LessonManagement::assertCanViewLesson($ctx, $id)` does the same for a
lesson. (The classes' `assertAdmin` stayed private: an endpoint the registry
marks `admin` is refused by `Api::run` before its handler runs.) What a
teacher sees of a student they teach is the name, instruments and the
reservations they share, never contact details, medical notes or money
(`ApiViews::studentDetail`). Three rules cover the catalog:

1. **Signed in:** locations, instruments, semesters and their class dates,
   active announcements, site info.
2. **Connected:** one student's, lesson's or ledger's details, by the table
   above.
3. **Admin:** every list across people, the schedule grid, leads, settings,
   templates, imports. **Developer:** logs.

Checks are not pushed into `find()`/`list...()`, which are called from
imports, cron and email with no user. Pages may adopt the `assert` methods
over time.

### 2.6 Exceptions

`www/lib/Exceptions.php`: `ForbiddenException` (extends `RuntimeException`),
`NotFoundException` and `ConflictException` (both extend
`InvalidArgumentException`: a slot clash was thrown as one before, and code
that skips a clashing row catches that). Management classes throw these
where they threw the parent before, with the same messages, so every
existing `catch` behaves as it did. `Api` maps them to `forbidden`, `not_found`, `conflict`; any other
management exception is `validation_failed`; a `PDOException` or PHP error
is `server_error` with a generic message and the detail in the log.

---

## 3. Two rules specific to this portal

### 3.1 Money: preview, then post with the previewed total

The site's rule (app spec §4): every admin action that posts charges or
reversal credits shows the line items first, and the endpoint refuses
without the acknowledgement. An agent can set a flag without looking, so
the API asks for proof that it looked:

1. A `preview_...` endpoint (GET) returns a `review`: `kind` (`charges`,
   `reversal` or `none`), `lines` (`entry_type, description, amount_cents,
   will_post, skip_reason`), `total_cents`, the student's balance before
   and after, and `expected_total_cents`.
2. The write takes `expected_total_cents`. If what would post now differs,
   it answers `conflict`, naming both figures, and nothing changes.

| Write | Its preview | What is compared |
| --- | --- | --- |
| `set_reservation_status` | `preview_reservation_status` | the charges confirming posts, or the credits leaving confirmed posts (0 when the reversal is blocked, and the review says why) |
| `delete_reservation` | `preview_reservation_delete` | the reversal credits (0 for a reservation that was never confirmed) |
| `apply_installment_fees` | `preview_installment_fees` | the sum of the fees the sweep would post |
| `change_reservation_duration` | `preview_duration_change` | nothing is compared: the caller sends `refund_cents` and `new_charge_cents` themselves, the preview's figures or the amounts the person decided on, as the page's editable boxes allow |
| `convert_lead` | `preview_lead_conversion` | `expected_payment_cents`: the payment held on the lead that will move onto ledgers (0 for an unpaid lead). The charges a paid lead's slots post are shown as an **estimate**, because the students they are charged to do not exist yet |

The rule lives in the management classes
(`ReservationManagement::statusChangeReview` / `setStatusReviewed` /
`deleteReview` / `deleteReservationReviewed` / `durationChangeReview` /
`changeConfirmedDuration`, `Billing::confirmationChargesReview` /
`reversalReview` / `applyInstallmentFeesReviewed` / `assertExpectedTotal`,
`LeadManagement::conversionReview` / `convertLeadReviewed`). The API never
creates a reservation already confirmed: `create_reservation` makes it
pending, and confirming is `set_reservation_status`. The MCP instructions
tell the agent to show the person the lines before the second call.

### 3.2 Money: no accidental double posting

`record_payment`, `apply_scholarship`, `add_ledger_entry` and
`move_student_credit_to_parent` have no idempotency on the site
("submitting twice records two payments"). Each takes a required
`request_id` (any text the caller makes up, unique per intended entry).
`Api::run` handles it for any endpoint whose registry entry has that
parameter, through `ApiRequests` and the table `api_requests (user_id,
request_id, endpoint, params_hash, response_json, created_at,
UNIQUE(user_id, request_id))`:

- the id is **claimed before** the handler runs, so two copies of a request
  arriving together cannot both post;
- the same request again returns the stored answer with `replayed: true`
  and posts nothing;
- the same id with different parameters, or for another endpoint, is
  `conflict`;
- a request that fails releases its id, so it can be corrected and resent.

An id belongs to the person, not the token, so a renewed token still
replays. The site's forms are unchanged.

### 3.3 Email

The site's rule: an admin action that emails a family announces it first.
In the API every endpoint whose purpose is email is a `send_` endpoint
behind `email:send`, its response names the recipient, and the MCP tool is
annotated so clients ask first. Nothing else in the admin catalog sends
mail (lead conversion, scheduling changes, substitutes and cancellations
send nothing, as on the site). The one side effect, `create_user` with
`mode=require_password_setup`, says so and needs `email:send` too.
`get_site_info` reports whether mail is being redirected.

---

## 4. Endpoint catalog

These tables are the plan the endpoints were built from, kept as the map of
what backs what. The registry (`www/api/_lib/registry.php`) is exact about
parameters, and its summaries say what each endpoint does and does not do;
`meta/list_endpoints` serves it.

Columns: file, method, parameters, backing method, access · scope (write
scope shown; reads need `read`). "New" marks code that does not exist yet.
Parameter lists are the intent; the registry is exact.

### 4.1 `api/auth/`, `api/meta/`

| File | M | Params | Backing | Access |
| --- | --- | --- | --- | --- |
| `auth/get_me.php` | GET | | `UserManagement::findById`, `Application::rolesForUser` | signed in. `{ user, roles, token: { name, scopes, expires_at } }` |
| `meta/get_site_info.php` | GET | | `Application::isDevSite`, email redirect constants, `resolveDefaultSemester`, `Settings` | signed in. Site title, base URL, timezone, `dev_mode`, email redirect state, current semester, registration semester |
| `meta/list_endpoints.php` | GET | `area?` | the registry | signed in. What this token may call |

### 4.2 Semesters — `api/semesters/`

| File | M | Params | Backing | Access · scope |
| --- | --- | --- | --- | --- |
| `list_semesters.php` | GET | | `listSemesters` | signed in |
| `get_semester.php` | GET | `id?` | `find`, fee getters, `activeLocations`, `locationWeekdays` | signed in (fees: admin) |
| `create_semester.php` | POST | `season, year, start_date, end_date`, fees (the second-installment due date is derived: start + 4 weeks) | `createSemester` | admin · `semesters:write` |
| `update_semester.php` | POST | `id`, any of the above | `updateSemester` | admin · `semesters:write` |
| `set_semester_locations.php` | POST | `semester_id, location_ids` | `setActiveLocations` | admin · `semesters:write` |
| `set_location_weekdays.php` | POST | `semester_id, location_id, days` (`[{ day_of_week, start_time, end_time }]`) | `setLocationWeekdays` | admin · `semesters:write` |
| `list_class_dates.php` | GET | `semester_id?, location_id?` | `locationDates` | signed in |
| `set_class_date.php` | POST | `semester_id, location_id, date, is_active, title?, start_time?, end_time?` | `upsertLocationDate` (+ `resyncLessonsForLocation`, `resyncHoldBlocksForLocation`, as the import does) | admin · `semesters:write` |
| `delete_class_date.php` | POST | `id` | `deleteLocationDate` | admin · `semesters:write` |
| `list_location_teachers.php` | GET | `semester_id?, day_of_week?` | `locationTeachers`, `locationTeacherRooms` | admin |
| `add_location_teacher_day.php` | POST | `semester_id, location_id, teacher_user_id, day_of_week, room?` | `addLocationTeacherDay` | admin · `semesters:write` |
| `remove_location_teacher_day.php` | POST | same keys | `removeLocationTeacherDay` | admin · `semesters:write` |
| `set_location_teacher_room.php` | POST | same keys, `room` | `setLocationTeacherRoom` | admin · `semesters:write` |
| `preview_carry_forward.php` | GET | `target_semester_id, source_semester_id` | `ReservationManagement::carryForwardPreview` | admin |
| `carry_forward_reservations.php` | POST | same | `carryForwardFromSemester` | admin · `semesters:write` |

### 4.3 Locations, instruments — `api/locations/`, `api/instruments/`

| File | M | Params | Backing | Access · scope |
| --- | --- | --- | --- | --- |
| `list_locations.php` | GET | `active_only?` | `LocationManagement::all` | signed in |
| `get_location.php` | GET | `id` | `find` | signed in |
| `create_location.php` | POST | `name, address?, is_online?` | `create` | admin · `semesters:write` |
| `update_location.php` | POST | `id, name?, address?, is_active?, is_online?` | `update` | admin · `semesters:write` |
| `list_instruments.php` | GET | | `InstrumentCatalog::all` | signed in |

### 4.4 The schedule — `api/schedule/`

| File | M | Params | Backing | Access |
| --- | --- | --- | --- | --- |
| `get_semester_schedule.php` | GET | `semester_id?, day_of_week?, teacher_user_id?, location_id?` | `ScheduleGridData::semesterWeeklyGrid`, `Billing::semesterBalancesByStudent` | admin. The grid as data: per day, the (location, teacher, room) columns, hours, and each occupant (reservation with status and what the student owes, or hold block) |
| `get_week_calendar.php` | GET | `date` (any day of the week), filters | `LessonManagement::lessonsBetween`, `HoldBlockManagement::holdBlocksBetween` | admin. Real lessons under their effective teacher and location |
| `list_open_slots.php` | GET | `semester_id?, duration_minutes, teacher_user_id?, location_id?, day_of_week?, instrument_id?` | **new** `ScheduleGridData::openSlots`, over the grid | admin. The question an agent asks most: "where can a 30-minute piano lesson go?" |
| `check_slot.php` | GET | the slot, `ignore_reservation_id?` | `ScheduleConflicts::weeklySlotConflict` / `occurrenceConflict` | admin. `{ free, conflict }` |

### 4.5 Reservations — `api/reservations/`

| File | M | Params | Backing | Access · scope |
| --- | --- | --- | --- | --- |
| `list_reservations.php` | GET | `semester_id?, student_user_id?, teacher_user_id?, status?` | `reservationsForSemester` / `ForStudent` / `ForTeacher` | admin |
| `get_reservation.php` | GET | `id` | `findReservation`, lessons, `Billing::lessonsUsedAndRemaining` | admin |
| `create_reservation.php` | POST | `semester_id?, student_user_id, teacher_user_id, location_id, day_of_week, start_time, duration_minutes?, status?` (a pending one), `first_lesson_date?` | `createReservation` | admin · `schedule:write`. Always created pending; confirming is its own call |
| `update_reservation.php` | POST | `id, duration_minutes?, first_lesson_date?` | `updateReservation`, `setFirstLessonDate` | admin · `schedule:write`. Refuses a duration change on a confirmed reservation and names `change_reservation_duration` |
| `move_reservation.php` | POST | `id`, new teacher / location / day / time | `updateReservation` (what `reservation_move.php` calls) | admin · `schedule:write`. Says whether future lessons were retimed or regenerated |
| `preview_reservation_status.php` | GET | `id, status, include_installment_fee?` | `ReservationManagement::statusChangeReview` | admin. §3.1 |
| `set_reservation_status.php` | POST | `id, status, include_installment_fee?, expected_total_cents` | `setStatusReviewed` | admin · `billing:write` |
| `preview_duration_change.php` | GET | `id, duration_minutes` | `ReservationManagement::durationChangeReview` | admin |
| `change_reservation_duration.php` | POST | `id, duration_minutes, refund_cents, new_charge_cents` | `ReservationManagement::changeConfirmedDuration` | admin · `billing:write` |
| `preview_reservation_delete.php` | GET | `id` | `ReservationManagement::deleteReview` | admin |
| `delete_reservation.php` | POST | `id, expected_total_cents` | `deleteReservationReviewed` | admin · `billing:write` (soft; past lessons stay) |

### 4.6 Hold blocks — `api/hold_blocks/`

| File | M | Params | Backing (`HoldBlockManagement`) | Access · scope |
| --- | --- | --- | --- | --- |
| `list_hold_block_reservations.php` | GET | `semester_id?` | `holdBlockReservationsForSemester` | admin |
| `create_hold_block_reservation.php` | POST | teacher, location, day, time, duration, `title, block_type` | `createHoldBlockReservation` | admin · `schedule:write` |
| `update_hold_block_reservation.php` | POST | `id`, any | `updateHoldBlockReservation` | admin · `schedule:write` |
| `delete_hold_block_reservation.php` | POST | `id` | `deleteHoldBlockReservation` | admin · `schedule:write` |
| `list_hold_blocks.php` | GET | `from, to, teacher_user_id?` | `holdBlocksBetween` / `...ForTeacher` | admin, or the teacher |
| `create_hold_block.php` | POST | one dated block | `createAdHocHoldBlock` | admin · `schedule:write` |
| `update_hold_block.php` | POST | `id, start_time?, duration_minutes?, title?` | `rescheduleBlockWithinDay`, `setBlockDuration`, `setBlockTitleOverride` | admin · `schedule:write` |
| `delete_hold_block.php` | POST | `id` | `deleteBlock` | admin · `schedule:write` |

### 4.7 Lessons, notes, materials — `api/lessons/`

| File | M | Params | Backing | Access · scope |
| --- | --- | --- | --- | --- |
| `list_lessons.php` | GET | `from?, to?, semester_id?, student_user_id?, teacher_user_id?, include_cancelled?` | `lessonsBetween`, `...ForStudentsInSemesters`, `...ForTeacherInSemesters` | admin; others only filtered to themselves or their children |
| `get_lesson.php` | GET | `id` | `getLesson`, `lessonNotesForLesson`, `resourcesForLesson` | lesson view |
| `create_lesson.php` | POST | `student_user_id, teacher_user_id, location_id, date, start_time, duration_minutes, reason` (`makeup`/`extra`/`other`), `note?` | `createAdHocLesson` | admin · `schedule:write`. A one-off; charges nothing |
| `delete_lesson.php` | POST | `id` | `deleteAdHocLesson` | admin · `schedule:write`. One-offs only |
| `move_lesson.php` | POST | `id, date?, start_time?` | `moveLesson` | admin · `schedule:write` |
| `set_lesson_duration.php` | POST | `id, duration_minutes` | `setLessonDuration` | admin · `schedule:write`. One week; no billing |
| `set_lesson_location.php` | POST | `id, location_id` (empty clears) | `setLocationOverride` | admin · `schedule:write` |
| `set_lesson_substitute.php` | POST | `id, teacher_user_id` (empty clears) | `setSubstituteTeacher` | admin · `schedule:write` |
| `cancel_lesson.php` | POST | `id, reason, rebookable?` | `cancelLesson` | admin · `schedule:write`. No un-cancel |
| `set_lesson_attendance.php` | POST | `id, attended` (`1`/`0`/empty to unmark) | `markAttendance` | admin or effective teacher · `schedule:write` |
| `get_makeup_credits.php` | GET | `student_user_id, semester_id?` | `makeupCreditsForStudent`, `adHocLessonsForStudent` | student view |
| `list_lesson_notes.php` | GET | `lesson_id` or `student_user_id, semester_id?` | `NotesManagement` | lesson view / student view |
| `add_lesson_note.php` | POST | `lesson_id, body` | `addLessonNote` | lesson view · `schedule:write`. Append-only |
| `list_lesson_materials.php` | GET | `lesson_id` or `student_user_id, semester_id?` | `ResourceManagement` | lesson view / student view |
| `add_lesson_link.php` | POST | `lesson_id, title, url` | `addLinkResource` | admin or effective teacher · `schedule:write` |
| `upload_lesson_file.php` | POST | multipart `lesson_id, title, file` | `addFileResource` | same. Not offered as an MCP tool |
| `delete_lesson_material.php` | POST | `id` | `deleteResource` | whoever `canUserDelete` allows |
| `download_lesson_material.php` | GET | `id` | `canUserDownload`, `Files::getPrivateFileForDownload` | lesson view. Returns the file, not the envelope. Not an MCP tool |

### 4.8 Students — `api/students/`

| File | M | Params | Backing | Access · scope |
| --- | --- | --- | --- | --- |
| `list_students.php` | GET | `q?, teacher_user_id?, instrument_id?, semester_id?, limit, offset` | `listStudentsFiltered` | admin |
| `search_students.php` | GET | `q, limit?` | `searchStudentsByNamePrefix` | admin |
| `get_student.php` | GET | `id, semester_id?` | `UserManagement::findById`, `parentsOfStudent`, `InstrumentCatalog::namesForStudent`, `reservationsForStudent`, `Billing::balanceSummaryForStudent` | student view (teachers get no balance) |
| `create_student.php` | POST | name, `email?`, contact and address fields, `date_of_birth?` or `class_of?`, `instrument_ids?`, `parent_user_id?` | what `student_add_eval.php` does, moved to **new** `StudentTeacherManagement::createStudent` | admin · `people:write`. First looks for an active person of the same name and answers `conflict` unless `allow_duplicate=1` |
| `update_student.php` | POST | `id`, any field | `updateProfile`, `ensureStudentProfile`, `setStudentDemographic` | admin, self, parent · `people:write` |
| `delete_student.php` | POST | `id` | `deleteUser` | admin · `people:write`. Soft |
| `set_student_instruments.php` | POST | `id, instrument_ids` | `InstrumentCatalog::setStudentInstruments` | admin · `people:write` |
| `add_student_parent.php` | POST | `student_user_id`, and `parent_user_id` or a person's details; `role?` | `UserManagement::adoptOrCreatePerson`, `linkParentChild` | admin · `people:write`. `{ parent_user_id, existed }` |
| `remove_student_parent.php` | POST | `student_user_id, parent_user_id` | `unlinkParentChild` | admin · `people:write` |

### 4.9 Teachers and parents — `api/teachers/`, `api/parents/`

| File | M | Params | Backing | Access · scope |
| --- | --- | --- | --- | --- |
| `list_teachers.php` | GET | `q?, instrument_id?` | `listTeachersFiltered` | admin |
| `search_teachers.php` | GET | `q` | `searchTeachersByNamePrefix` | admin |
| `get_teacher.php` | GET | `id, semester_id?` | profile, instruments, `locationTeacherDaysForTeacher`, `studentsForTeacherInSemester` | admin, self |
| `create_teacher.php` | POST | name, `email?`, contact, `instrument_ids?` | what `teacher_add_eval.php` does, as **new** `createTeacher` | admin · `people:write` |
| `update_teacher.php` | POST | `id`, any | `updateProfile`, `ensureTeacherProfile` | admin · `people:write` |
| `delete_teacher.php` | POST | `id` | `deleteUser` | admin · `people:write` |
| `set_teacher_instruments.php` | POST | `id, instrument_ids` | `setTeacherInstruments` | admin · `people:write` |
| `search_parents.php` | GET | `q, for_child_user_id?` | `searchPeopleForParentLink` | admin |
| `get_parent.php` | GET | `id` | `childrenOfParent`, `Billing::balancesForParentChildren`, `parentCreditBalanceCents` | admin, self |
| `update_parent.php` | POST | `id`, any | `updateProfile` | admin, self · `people:write` |
| `delete_parent.php` | POST | `id` | `deleteUser` | admin · `people:write` |

### 4.10 Users — `api/users/`

| File | M | Params | Backing (`UserManagement`) | Access · scope |
| --- | --- | --- | --- | --- |
| `list_users.php` | GET | `q?, include_deleted?, limit, offset` | `listUsers` | admin |
| `get_user.php` | GET | `id` or `email` | `findById` / `findByEmailAnyState`, `rolesForUser` | user view |
| `create_user.php` | POST | name, `email?, mode` (`no_login` / `require_password_setup`), `is_admin?` | `createUser` | admin · `people:write` (+ `users:admin` for the flag, + `email:send` for setup mode) |
| `update_user.php` | POST | `id`, any profile field | `updateProfile` | admin, self, parent of · `people:write` |
| `delete_user.php` / `restore_user.php` | POST | `id` | `deleteUser` / `restoreUser` | admin · `people:write` |
| `set_user_role.php` | POST | `id, role` (`admin`/`developer`), `value` | `setAdminFlag` / `setDeveloperFlag` | admin (developer for `developer`) · `users:admin` |
| `send_account_invite.php` | POST | `id` | `sendAccountInvite` | admin · `email:send` |
| `send_password_reset.php` | POST | `id` | `setPasswordResetToken` + the mail the page sends | admin · `email:send` |

No endpoint sets a password. Passwords are set by their owner, by link.

### 4.11 Billing — `api/billing/`

| File | M | Params | Backing (`Billing`) | Access · scope |
| --- | --- | --- | --- | --- |
| `get_student_ledger.php` | GET | `student_user_id, semester_id?` | `ledgerForStudent`, `semesterBalancesForStudent`, `balanceSummaryForStudent` | ledger view |
| `get_family_balance.php` | GET | `parent_user_id` | `balancesForParentChildren`, `outstandingByChildForParent`, `parentCreditEntries` | admin, self |
| `list_balances.php` | GET | `semester_id?, owing_only?, past_due_only?` | `semesterBalancesByStudent`, `isSemesterPaymentBehind` | admin. Who owes what this term |
| `record_payment.php` | POST | `student_user_id, amount_cents, date, semester_id?, description, request_id` | `recordManualPayment` | admin · `billing:write` |
| `apply_scholarship.php` | POST | `student_user_id, amount_cents, semester_id?, description, request_id` | `applyScholarship` | admin · `billing:write` |
| `add_ledger_entry.php` | POST | `student_user_id, accounting_type` (`debit`/`credit`), `amount_cents, semester_id?, description, request_id` | `addCustomEntry` | admin · `billing:write` |
| `move_student_credit_to_parent.php` | POST | `student_user_id, parent_user_id, amount_cents, note?, request_id` | `moveStudentCreditToParent` | admin · `billing:write` |
| `apply_parent_credit.php` | POST | `parent_user_id, student_user_id` | `applyParentCreditByChoice` | admin, or that parent · `billing:write` |
| `preview_installment_fees.php` | GET | | `applyAutomaticInstallmentFees(dryRun: true)` | admin |
| `apply_installment_fees.php` | POST | `expected_total_cents` | `applyAutomaticInstallmentFees` | admin · `billing:write` |

Every response from a billing write includes the student's new balance.

### 4.12 Leads — `api/leads/`

| File | M | Params | Backing | Access · scope |
| --- | --- | --- | --- | --- |
| `list_leads.php` | GET | `status?` (one status, `active`, or `all`), `source?, limit, offset` | `listLeads`, `countLeads`, `statusCounts` | admin |
| `get_lead.php` | GET | `id` | `findLead`, `studentsForLead`, `notesForLead` | admin. Includes the frozen quote and any payment held |
| `add_lead_note.php` | POST | `id, body, status?` | `addLeadNote` | admin · `leads:write` |
| `preview_lead_conversion.php` | GET | `id, students?` | `LeadManagement::conversionReview` | admin. Who would be created or adopted, whether a picked slot clashes; for a paid lead, the payment and an estimate of the charges |
| `convert_lead.php` | POST | `id, students?` (`[{ lead_student_id, instrument_id?, date_of_birth?, slot? }]`), `expected_payment_cents` | `LeadManagement::convertLeadReviewed` (slots checked before anyone is created) | admin · `leads:write` + `billing:write` when paid. Idempotent, as on the site |
| `send_lead_invite.php` | POST | `id` | what `lead_invite_eval.php` calls | admin · `email:send` |
| `list_incomplete_inquiries.php` | GET | `limit, offset` | `InquiryManagement::listIncomplete` | admin |
| `get_incomplete_inquiry.php` | GET | `id` | `find`, `notesFor` | admin |
| `update_incomplete_inquiry.php` | POST | `id`, contact and address | `saveContactAndAddress` | admin · `leads:write` |
| `add_incomplete_inquiry_note.php` | POST | `id, body` | `addNote` | admin · `leads:write` |
| `complete_incomplete_inquiry.php` | POST | `id`, student and details | `completeAsLead` | admin · `leads:write`. Sends nothing |
| `delete_incomplete_inquiry.php` | POST | `id` | `delete` | admin · `leads:write` |

### 4.13 Announcements, email templates, settings

| File | M | Params | Backing | Access · scope |
| --- | --- | --- | --- | --- |
| `announcements/list_announcements.php` | GET | `active_only?` | `listAll` / `listActive` | admin (active: signed in) |
| `announcements/create_announcement.php` | POST | `title, body, valid_until` | `create` | admin · `content:write` |
| `announcements/update_announcement.php` | POST | `id`, any | `update` | admin · `content:write` |
| `announcements/delete_announcement.php` | POST | `id` | `delete` | admin · `content:write` |
| `email_templates/list_email_templates.php` | GET | | `listTemplates` | admin |
| `email_templates/get_email_template.php` | GET | `key` | `find`, `availableVariables` | admin |
| `email_templates/update_email_template.php` | POST | `key, subject, body_markdown` | `update` | admin · `content:write` |
| `email_templates/send_email_template_test.php` | POST | `key` | what `email_template_test_eval.php` calls | admin · `email:send`. To the caller |
| `settings/get_settings.php` | GET | | `Settings::get` per key | admin |
| `settings/update_settings.php` | POST | the keys `admin/settings.php` saves, and only those | **new** `Settings::updateFromAdmin`, the page's checks moved out of the page | admin · `content:write` |

### 4.14 CSV imports — `api/imports/`

The semester wizard's importers, each an existing `*CsvImport` class. Bulk
create and update, matching people the way the site does.

| File | M | Params | Backing | Access · scope |
| --- | --- | --- | --- | --- |
| `list_import_types.php` | GET | | **new** `ImportFlows::all()` (the list now inside `admin/import/import_ui.php`) | admin. Each type, its columns, whether it needs a semester |
| `validate_import.php` | POST | `type, semester_id?, csv, mapping?` | `CsvImport::parseCsv`, `suggestColumnMapping`, the class's validate step | admin · `read`. Writes nothing; per row: status, changes, messages |
| `commit_import.php` | POST | the same | validate, then commit | admin · `imports:write` (+ `billing:write` for the ledger import) |

### 4.15 Logs — `api/logs/`

| File | M | Params | Backing | Access |
| --- | --- | --- | --- | --- |
| `list_activity.php` | GET | `user_id?, action_type?, via?, since?, until?, limit, offset` | `ActivityLog::list`, `count` | developer · `logs:read` |
| `list_activity_types.php` | GET | | `distinctActionTypes` | developer · `logs:read` |
| `list_emails_sent.php` | GET | `to_email?, since?, until?, limit, offset` | `EmailLog::list`, `count` | developer · `logs:read` |
| `get_email_sent.php` | GET | `id` | **new** `EmailLog::find` | developer · `logs:read` |

### 4.16 For everyone else, later — `api/auth/`, `api/my/`

For the app, and for teachers', parents' and students' own agents. Listed
so the admin build does not paint them out. Not built now.

| File | M | Notes |
| --- | --- | --- |
| `auth/login.php` | POST | `email, password, device_name` → an `app_session` token (30-day sliding, as Hackley's `sessions`). Rate-limited per email. Same refusals as `login_eval.php` |
| `auth/logout.php` | POST | revokes the presenting token |
| `my/get_my_home.php` | GET | per role: a parent's children, next lessons and balance; a teacher's day; a student's next lesson |
| `my/list_my_children.php`, `my/list_my_lessons.php`, `my/list_my_teaching_days.php`, `my/get_my_billing.php` | GET | the parent, student and teacher pages as data (`ScheduleTimeline`, `Billing`) |
| `my/update_my_profile.php`, `my/upload_my_photo.php`, `my/change_my_password.php` | POST | |
| `my/create_payment.php` | POST | a Stripe PaymentIntent for the app's payment sheet (`StripeCheckout`); the webhook records it as today |

Most of the app's other needs are already in §4.7, §4.8 and §4.11, because
those endpoints are open to "lesson view", "student view" and "ledger view",
not just admins.

### 4.17 Not in the API

| Web only | Why |
| --- | --- |
| Reset, Load Sample Data, Load Real Data | wipes the database |
| Migrations, server logs, mail test | maintenance on the server itself |
| "Log in as", the super password | a token already says who is acting |
| The public inquiry and registration forms | browser flows for people with no account; staff work the resulting leads in §4.12 |
| Signing in, forgot / set / reset password, verifying an email | browser flows, by link |
| Paying by card | Stripe in the browser; an app endpoint in §4.16 |
| Setting someone's password, making or reading other people's tokens | never |
| Writing with SQL | the SQL endpoint reads only (§4.18) |

### 4.18 Read-only SQL — `api/sql/`

A stopgap for the migration: while data is being loaded and reconciled, the
agent can answer questions no endpoint covers yet ("which students in the
old roster have no reservation?"). It reads; it cannot write. When it is no
longer needed, the three files, `SqlReadOnly.php` and the scope are removed
and nothing else changes. Ported from WJBL (`www/lib/SqlReadOnly.php`,
`SqlReadOnlyTest`).

| File | M | Params | Access · scope | Notes |
| --- | --- | --- | --- | --- |
| `describe_tables.php` | GET | | admin · `sql:read` | `{ tables: [{ name, comment, row_count }] }` |
| `describe_table.php` | GET | `table` | admin · `sql:read` | columns, keys, what each foreign key points at, with `schema.sql`'s comments |
| `run_query.php` | POST | `sql, limit?` (default 200, max 2000) | admin · `sql:read` | `{ columns, rows, row_count, truncated }`. A read sent as POST because a query does not belong in a URL |

Read-only is enforced in layers:

1. **The database refuses writes.** `run_query` opens its own connection and
   sets `SET SESSION TRANSACTION READ ONLY` before anything runs. A unit test
   tries each kind of write through it and requires every one to fail.
2. **One statement, and it must read:** a single `SELECT`, `WITH`, `SHOW`,
   `DESCRIBE` or `EXPLAIN`; no `INTO OUTFILE`, no `FOR UPDATE`.
3. **Secrets stay out.** Naming a secret column is refused, and a result
   column with a secret column's name is dropped (which covers `SELECT *`):
   `users.password_hash`, the email-verification, password-setup and
   password-reset token columns, `api_tokens.token_hash`, the OAuth tables'
   secrets, Stripe references' client secrets if any are stored, and the
   blob columns of the file tables. The exact list is built from `schema.sql`
   when this is implemented and pinned by a test that fails when a new
   column whose name contains `token`, `hash`, `secret` or `password` is not
   on it.
4. **Bounded:** a row limit and a five-second time limit.

Every query's text goes in the request log (the one exception to "no
bodies"). The tool is in the MCP list for a token that has the scope, and
`?mode=read` includes it.

---

## 5. The MCP server

`www/mcp/index.php`, ported from WJBL (`McpServer.php`): MCP over streamable
HTTP, stateless, one PHP file, nothing to install or keep running.

- **One tool per endpoint**, named for the file, described by the registry
  summary, input schema from the registry parameters. Annotated read-only,
  destructive, or sends-email.
- **A tool call runs the endpoint in-process** through `Api::call`, as the
  token's user. No rules of its own; same permissions, activity log and
  request log (`"via":"mcp"`). Refusals come back as readable tool errors.
- **The tool list is what the token may do.** `?mode=read` offers only tools
  that change nothing.
- **Left out of MCP:** file upload and download.
- **Instructions on connect** (`McpServer::instructions`): start with
  `get_site_info` and `get_me`; look people up before creating them; check a
  slot before booking it; preview before any money call and show the person
  the lines; say so before any `send_` tool; never retry a billing write
  with a new `request_id`; validate an import before committing.

Registry summaries are written for a model choosing a tool: what it does,
what it does not do (charges nothing; sends nothing), and what to call first.

### 5.1 Authentication

- **Now:** `Authorization: Bearer <token>`, a token from her profile, sent
  as a header. With Claude that covers:
  - **Claude Code:** `claude mcp add --transport http bcm
    https://<site>/mcp/index.php --header "Authorization: Bearer <token>"`.
  - **Claude Desktop:** an entry in its config file that runs the
    `mcp-remote` bridge with the same header (needs Node on her computer).
  - **The Claude API's MCP connector:** `authorization_token`.
  A connector added in Claude's settings (claude.ai on the web, the phone
  apps, Desktop's Connectors screen) takes no header; see the next point.
- **In the URL, for now:** `/mcp/index.php?token=<token>`, only where
  `MCP_ALLOW_URL_TOKEN` is `true` in `config.local.php`, as WJBL does. This
  is what lets her add the server in Claude's Connectors screen (web, phone,
  Desktop), where a URL is the only thing a person can enter. A token in a
  URL is weaker: the web server writes it to its access log, which DreamHost
  does not let us filter, and it is shown in her Claude settings. Accepted
  until the migration is done because one known person uses it, the API
  cannot charge a card (only post to ledgers inside the portal), and the
  site is moving to a VPS where the log can be filtered. To keep it small:
  - only a token made as a **connector token** on her API Access page is
    accepted in a URL (`api_tokens.kind = 'url'`); a header token sent
    that way is refused, so turning the flag on weakens nothing else;
  - a connector token must have an expiry (default 30 days, renewable);
  - the page shows the whole URL to paste, once, and Revoke beside it;
  - the request log and the activity log never record the query string;
  - `Referrer-Policy: no-referrer` and `Cache-Control: no-store` on the
    MCP response.
  The flag is off by default and off on any site that does not set it. The
  plain HTTP API under `api/` never accepts a token in the URL.
- **Not in the request body.** An MCP client writes the body of every
  request itself, so there is nowhere for a person to put a token.
- **OAuth (phase 4):** replaces the token in the URL; `MCP_ALLOW_URL_TOKEN`
  is then turned off and the connector tokens revoked. The portal becomes its own authorization
  server: metadata at `/.well-known/oauth-protected-resource` and
  `/.well-known/oauth-authorization-server`, dynamic client registration,
  `oauth/authorize.php` (the normal portal sign-in, then a consent page
  naming the client and "read only" or "full"), `oauth/token.php`
  (authorization code with PKCE, refresh tokens). The access token is an
  `api_tokens` row of kind `oauth`, so everything downstream is unchanged
  and it appears, revocable, on her API Access page. Two small tables
  (`oauth_clients`, `oauth_codes`). Check the current MCP authorization
  spec and the target client's requirements when building; they have moved.

### 5.2 What an agent sees

An admin's token exposes families' and children's details and finances to
whatever model the agent runs on. That is the admin's choice to make with
her own access; tokens are read-only by default and scopes exist to limit
it. The
portaldocs page (§6 phase 3) says this plainly.

### 5.3 Request log

`ApiLog`, one JSON line per response, to `API_LOG_FILE` (default
`logs/api.log`, outside what the web server serves; add it to
`ADMIN_LOG_FILES` so it shows under Server Logs): timestamp, method, path,
status or error code, user id, token id, latency, IP, user agent, `via`.
Never tokens, headers, query strings or bodies.

---

## 6. What was built

### Phase 0: rules moved into `www/lib/` (done)

- `Exceptions.php`, and the management classes throw the typed exceptions
  (§2.6).
- Read rules: `StudentTeacherManagement::canViewStudent`,
  `Billing::canViewStudentLedger`, `UserManagement::canView`, each with its
  `assert` twin, and `LessonManagement::assertCanViewLesson` (§2.5).
- Page logic now in management methods, which the pages call:

  | Was in | Is now |
  | --- | --- |
  | `admin/student_add_eval.php`, `teacher_add_eval.php` | `StudentTeacherManagement::createStudent`, `createTeacher` |
  | `admin/duration_change_accounting_eval.php` | `ReservationManagement::changeConfirmedDuration` |
  | `admin/lead_convert_eval.php` (the slot checks) | `LeadManagement::assertPlacementsFree` |
  | `admin/user_edit_eval.php` (send reset) | `UserManagement::sendPasswordResetByAdmin` |
  | `admin/email_template_test_eval.php` | `EmailTemplateManagement::sendTest` |
  | `admin/settings.php` (definitions and saving) | `Settings::ADMIN_SETTINGS`, `Settings::updateFromAdmin`: validated, all-or-nothing, and now logged |
  | `admin/import/import_ui.php` (the list of imports) | `ImportFlows::all()`, with `ImportFlows::validate()` for CSV text |
  | `admin/user_edit_eval.php` (who may be made admin) | also `UserManagement::setRoleFlag`, which the API uses; the page keeps its own form handling |

- New for the API: the review methods (§3.1), `ScheduleGridData::openSlots`,
  `Billing::balancesForSemester`, `SemesterManagement::saveClassDate` /
  `deleteClassDate` (a class date changed by hand brings lessons and hold
  blocks along, as the import does), `UserManagement::findActiveByName`,
  `EmailLog::find`.
- Two fixes found on the way: `UserManagement::updateProfile` refuses an
  email another account already has (it was a database error before); and a
  semester fee of $1,000 or more is stored correctly
  (`SemesterManagement` formatted it with a thousands comma, which the
  database does not read as a number).

### Phase 1: foundation (done)

Migration `2026-12-02_api_tokens_and_activity_via.sql` and `schema.sql`:
`api_tokens`, `api_requests`, `activity_log.via` and `.api_token_id`.
`www/lib/ApiTokens.php`, `ApiRequests.php`, `ApiLog.php`, `SqlReadOnly.php`.
`www/api/_lib/` (`api.php`, `registry.php`, `ApiSerialize.php`,
`ApiViews.php`, `McpServer.php`), `www/api/.htaccess`, `www/mcp/.htaccess`.
`config.php` and `Application::init()` start no session for an API request.
`ActivityLog` writes `via` and the token on every entry, and keeps working
on an install where the migration has not been applied yet. Profile > API
Access, Admin > Maintenance > API Tokens, the "Done through" filter and
badge on the Activity Log, and the API request log under Server Logs.

### Phase 2: MCP server (done)

`www/mcp/index.php` and `McpServer` (§5).

### Phase 3: the admin endpoints (done)

135 endpoints in 21 directories: 58 GET and 77 POST. Two of the POSTs
(`imports/validate_import`, `sql/run_query`) only read, so 60 endpoints
change nothing. 133 are MCP tools (all but the two that move files).

### Tests

Unit tests, per docs/php-guidelines.md ("no endpoint tests"): `ApiTokensTest`
(tokens, kinds, scopes, expiry, renew, revoke), `ApiFoundationTest` (the
registry against the files, naming rules, parameters, error codes,
serializers, a token acting within its scopes, `via` in the activity log,
`request_id` replay, the reviewed total), `McpServerTest`, `SqlReadOnlyTest`
(including the database's own refusal of writes, and a check that fails when
a new column that looks like a secret is not accounted for), and
`ApiSupportTest` (the new management methods). The 135 endpoint files are
not called one by one in the suite. While building, every endpoint was run
end to end in-process against the sample data (246 checks, as a full-access
and a read-only admin token), and the API, the MCP server and the pages were
exercised over HTTP on a local server, with a script that is not in the
repository. `Api::call` runs an endpoint in-process if such a check is
wanted in the suite later.

### Where this differs from the plan

1. **The schedule grid's own dialog still posts with
   `charges_acknowledged=1`.** The plan had the web dialog send the total it
   showed. The dialog already puts the lines in front of a person, and
   rewriting its JavaScript was a risk to a page in daily use for no gain,
   so the pages (`admin/reservation_create.php`, `_update.php`,
   `_delete.php`) are unchanged. The API uses the reviewed methods.
2. **`change_reservation_duration` and `convert_lead`** take the amounts
   described in §3.1, not a single `expected_total_cents`.
3. **`api_requests` is keyed by user**, not by token (§3.2).
4. **Not every `_eval.php` page was reduced to one call.** The ones the API
   needed were (the table above). Pages whose extra logic is form handling
   (re-filling a form, choosing a redirect) were left as they are.
5. **Only admins can have tokens**, so the endpoints open to teachers,
   parents and students (`signed_in` in the registry) have been tested for
   their rules in the unit tests but not yet called as those people.
   Phase 5 does that before opening API Access to them.
6. `Application::adminSelectedSemesterId()` was already read only by pages,
   so nothing needed to change there.

### Still to do

**Phase 4, OAuth**, retiring the token in the URL (§5.1).

**Phase 5, everyone else:** `my/` endpoints; every endpoint open to
non-admins exercised as a teacher, a parent and a student; API Access
opened to all users (`ApiTokens::mayHaveTokens`), so their agents can
connect through the same MCP server. Then, for the app, `auth/login` and
card payments (§4.16).

**The documentation site:** the page "Connecting an AI agent" is written
(`portaldocs.bronxconservatory.org/src/pages/admin-experience/`); the site
has to be rebuilt and published for it to appear.

---

## 7. Open questions

1. **When does the URL token go away?** When OAuth is built, or when the
   site is on a VPS whose access log leaves out query strings, whichever
   comes first. Until then it is the migration's stopgap (§5.1), and it is
   off unless `MCP_ALLOW_URL_TOKEN` is set.
2. **When is the SQL endpoint retired?** When the migration no longer needs
   it: remove `www/api/sql/`, `SqlReadOnly.php`, its three registry entries,
   the `sql:read` scope and the box on the token form.
