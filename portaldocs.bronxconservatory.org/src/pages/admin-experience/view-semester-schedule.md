---
layout: ../../layouts/DocsLayout.astro
title: View the Semester Schedule
description: The weekly grid — cell colors, adding and confirming reservations, and drag-to-move.
---

# View the Semester Schedule

`/admin/schedule.php` — the **Schedule** item in the top bar, and the page
admins land on. It shows the *abstract weekly pattern* for the selected
semester: what usually happens each week. (For a real week's actual lessons,
see [the calendar](/admin-experience/view-week-schedule).)

## The grid

One grid per class day **and location**, stacked — every Saturday location on
top, then on through the week — because each day has its own columns and its
own hours, and a site with many teachers should not widen the others.

- **Columns** are that location's teachers — the `semester_location_teachers`
  rows **for that day**, in their import order, each with the teacher's room
  (or meeting link) under the name when one is set. A Saturday-only teacher has no Tuesday column, and a Saturday-only
  location does not appear in the Tuesday grid at all. No columns yet means
  no grid: "Import location teachers to build the grid."
- **Rows** are 30-minute slots over that day's real opening hours from the
  class-date calendar (9:00 am–4:30 pm when there are no dates yet, widened
  automatically to fit whatever is booked). A longer booking spans rows.
- **Cells** hold a reservation (student name + status), a hold block (title
  + "Held", grey diagonal hatch), or nothing. An accidental double-booking
  renders both occupants on a red hatch so nothing is ever hidden.

On narrower screens the grid condenses (short names) and pages by location,
with a jump-to-teacher select on phones. Hovering any cell shows its full
context ("SA 10:00 am · 30 min · Marisol Vega · Bronx Community College"),
including the start date of a student who joins late.

## The color code

The colors carry meaning and are locked by the design spec:

| Cell state | Appearance |
| --- | --- |
| Pending reach out | White, italic gray text |
| Pending confirmation | White, normal text |
| Confirmed — no outstanding balance | Pastel blue |
| Confirmed — full semester's charges outstanding | Pastel yellow |
| Confirmed — about half outstanding (±50¢) | Pastel purple |
| Confirmed — any other outstanding balance | Dark blue, white text |
| Hold block (unpaid — lunch, errand) | Grey with diagonal hatch |
| Guitar Ensemble hold block | Pastel green, no hatch |
| Musicianship Skills hold block | Pastel rose, no hatch |

The two **class** kinds of hold block drop the hatching on purpose — that's
teaching time, not the teacher's own. Behaviorally all three kinds follow
the same conflict rules today; the kind drives the color (and is the hook
for future class attendance and billing).

The balance behind the color is the student's **all-time** balance — a
family that still owes from last semester shows a balance color here even if
this term is paid, which is deliberate: the grid is the org's collection
radar.

## Clicking a cell

- **Empty cell → "Reserve this slot."** Location, teacher, day, and time are
  prefilled from the cell; two tabs:
  - **Student Lesson** — pick the student (typeahead), length (30/60/90/120),
    starting status, and an optional **First lesson** date for someone
    starting late.
  - **Hold Block** — a title ("What is this time for?"), a **Kind** (Hold —
    unpaid; Guitar Ensemble — paid class; Musicianship Skills — paid class),
    and a length: one of the usual ones, or **Other** for any multiple of 30
    minutes up to four hours; the slot is then held on every class date this semester.
- **Reservation → the edit modal.** Shows the student's outstanding balance,
  an icon beside the name that opens
  [their page](/admin-experience/view-a-student) in a new tab, and three
  controls — **Length** (see
  [Change a Lesson's Duration](/admin-experience/change-lesson-duration)),
  **First lesson**, and **Status** — plus **Delete reservation** ("Future
  lessons will be removed; past lessons are kept").
- **Hold block → its edit modal** — retitle, resize, or delete on the same
  future-only terms.

## Starting late

A **First lesson** date is for a student who joins part-way through the
semester; blank means the whole semester. Lessons are generated only from the
first class day on or after it, and confirming charges the lesson fee for the
lessons that remain (package fee ÷ lessons per semester × remaining).
Registration and recital fees are not prorated.

Changing the date on a confirmed reservation adds or removes lessons, but never
removes one that has attendance, a note, or materials, and it leaves charges
already posted alone.

## What confirming does

The status change is where the schedule meets the money
(`ReservationManagement::setStatus`):

- **→ Confirmed:** the slot is re-checked for conflicts first (a week may
  have been hand-moved into it while this sat pending), then the semester's
  **lessons are generated** — one per active class date at that location on
  that weekday, numbered 1..N by the calendar (holidays generate nothing;
  past dates *are* generated when confirming mid-semester) — and the
  semester's **charges post** to the student's ledger: registration,
  lessons (priced by duration; 90/120-minute lessons prorate off the
  30-minute rate), and recital fee, each skipped if zero **or already live
  for this student+semester** — so a second reservation adds no further
  charges. The registration fee is one per **family**, so it is also skipped
  when a sibling has been charged it. The lesson rate (Bronx resident,
  non-resident, or online) follows the slot's location and the family's
  address, and is named on the line. The **installment plan fee** posts only if
  "include installment fee" is checked in the confirmation dialog, which is
  ticked already for a family that chose the plan when registering (otherwise
  the daily sweep applies it later if the balance goes unpaid). Before anything
  posts, a **charge-review dialog** itemizes the lines, any credit the student
  or [parent](/admin-experience/accept-a-check) holds, and the balance that
  will be left; the endpoint refuses the change without its acknowledgement.
  (The guitar ensemble fee is *not* posted automatically — see
  [ledger entries](/admin-experience/accept-a-check).)
- **Confirmed → pending:** future lessons are deleted (past ones stay) and
  the charges are **reversed** — offsetting credits described "Reversal:
  lessons (registration unconfirmed)"; the original debits remain for the
  audit trail. The same review dialog shows the credits first — or warns
  that none will be issued when the student has already had a lesson this
  semester or still holds another confirmed reservation, in which case
  adjust the ledger by hand.
- **Delete** soft-deletes the reservation (terminal — it can't be
  un-deleted), removes future lessons, and reverses charges on the same
  terms (with the same review dialog when the reservation was confirmed).

## Edit mode: drag a weekly slot

Dragging is off by default so reading the schedule can't move someone's
lesson by a trackpad brush. Press **Edit**, drag a reservation **or a hold
block** to any empty slot — another time, teacher, or location — and press
**Done**. When a cell holds exactly one booking, the whole cell is the drag
handle (grabbing the whitespace beside the name works); a double-booked cell
keeps per-item dragging so you choose which one moves.

**⌘Z (Ctrl+Z) undoes a move** — up to 20 per editing session, surviving the
reload after each move. An undo is itself a server-validated move back to
where the item came from, so if the old slot has since been taken the undo
is refused with the reason. The undo history starts fresh each time you
press Edit.

The mechanics and conflict rules are covered in
[Move a Lesson's Time](/admin-experience/move-a-lesson); a refused move
shows the server's reason and changes nothing.
