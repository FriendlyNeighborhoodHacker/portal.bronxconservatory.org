---
layout: ../../layouts/DocsLayout.astro
title: Admin Experience
description: The administrative pages — schedule grid, calendar, people management, and maintenance.
---

# Admin Experience

Administrators run the conservatory from the portal. Their menu is
`[Schedule] [Calendar] [Students] [Teachers] [Leads] [Admin] [Semester
selector] [Profile photo]` — most admin pages operate in the context of the
selected semester.

When there are no semesters yet (a fresh install), the admin is walked
through a bootstrap: confirm locations, upload teachers by CSV, then create
the first semester through the wizard. Once at least one semester exists, the
system resolves a default: the semester containing today, else the next
future one, else the most recent past one (test semesters are ignored unless
nothing else exists).

## The key flows

Each operational flow has its own detailed page:

| Flow | What it covers |
| --- | --- |
| [Create a Semester](/admin-experience/create-a-semester) | The wizard, the six CSV imports, pre-populating from a previous semester |
| [View the Semester Schedule](/admin-experience/view-semester-schedule) | The weekly grid, cell colors, confirming reservations (lessons + charges), drag-to-move |
| [View the Calendar & a Week](/admin-experience/view-week-schedule) | The semester date list and the weekly grid of real lessons |
| [View a Student](/admin-experience/view-a-student) | The student page — parents, reservations, charges, notes, and Edit Profile |
| [Process Leads & Uncompleted Forms](/admin-experience/process-leads) | The queues, statuses, append-only notes, account invites |
| [Convert a Lead to a Family](/admin-experience/convert-a-lead) | Creating people, placing reservations, moving held payments |
| [Accept a Check & Other Ledger Entries](/admin-experience/accept-a-check) | Manual payments, scholarships, custom adjustments |
| [Move a Lesson's Time](/admin-experience/move-a-lesson) | Standing-slot moves vs. one-week reschedules |
| [Change a Lesson's Duration](/admin-experience/change-lesson-duration) | One-week changes, and standing changes with pro-rata accounting |
| [Assign a Substitute Teacher](/admin-experience/assign-a-substitute) | Covering one lesson, and what changes for everyone |
| [Cancellations & One-Off Changes](/admin-experience/cancellations-and-one-offs) | Cancelling, attendance, room changes, ad hoc lessons |
| [Connect an AI Agent](/admin-experience/connect-an-ai-agent) | Letting an AI assistant work in the portal as you, with an API token |

## The main pages

**Schedule** — the semester's weekly grid; the admin landing page. Covered in
[View the Semester Schedule](/admin-experience/view-semester-schedule).

**Calendar** — the semester's class dates as month grids or a list (class
days green, holidays purple), and a weekly view of real lessons. Covered in
[View the Calendar & a Week](/admin-experience/view-week-schedule).

**Students** and **Teachers** — filterable lists with the same pattern: a
keyword filter doing prefix-token search over names, phone numbers, and
address lines (for students, parent names too), with extra filters — by
teacher and by instrument — under a `[+]`. The students list shows Name /
Parent(s) (name on one line, phone + email on the next, per parent) /
Actions; the teachers list shows Name / Contact / Actions. Add buttons sit
top-right.

**The Student page** — where every student link lands
([View a Student](/admin-experience/view-a-student)), in three tabs:
**Summary** (parents with big copy-friendly contact info, this semester's
lesson reservations, and read-only details), **Lessons** (every lesson with
its notes, and one-offs), and **Payments / Billing** (make-up credits, the
balance, and the line items; from here an admin records
[payments and adjustments](/admin-experience/accept-a-check)).
**Edit Profile** (top right) opens the form for the basic
fields and the demographic; deleting flags `is_deleted` after a
confirmation; nothing is actually removed.

Demographics is a single code — `B`, `L`, `W`, `AAPI`, or `O`, plus "Not
recorded" — kept for the conservatory's own reporting. It is edited as a
field on the Edit Profile form, shown as one line on the student page, and
appears nowhere else: the accessors behind it require an admin, and the
column is absent from every query a parent, student, or teacher page runs. The
Students & Parents CSV import has a matching optional `Demographic` column,
so a roster can be loaded with the codes already in it; a blank cell leaves
whatever is on file alone.

**Edit Teacher** — photo, basic info, this semester's students (linked), a
**Schedule Days** card for adding or removing the teacher's (location, day)
columns on the semester schedule and setting the room (or, at an online
location, the meeting link) for each, and soft delete.

**Edit Parent** — photo, basic info, children with an **Add Child** dialog
offering two paths: *Add New Child* (name, suffix, preferred name, class of)
or *Link Existing Child* (typeahead + Link Child). A **Parent credit** card
shows the balance and history of any
[parent credit](/admin-experience/accept-a-check). Soft delete.

**Leads** — sits in the top bar rather than the Admin submenu, because
working the queue is daily work. Covered in
[Process Leads](/admin-experience/process-leads).

## Admin menu

The `[Admin]` menu collects the back-office pages: Semesters (the creation
wizard, imports, and carry-forward), Locations, Announcements, Email
Templates, and Settings. A location can be marked **Online** (taught by video,
no address).

## Maintenance (developers only)

Visible only to users with **both** `is_admin` and `is_developer`: the email
log (which also says whether mail is being redirected), the activity log
(filterable by how each action arrived: a page, the API, an AI agent, a
scheduled job), server logs (paths configured via `ADMIN_LOG_FILES`), **API
Tokens** (every token on the site, with Revoke), database migrations (Admin › Migrations, enabled where `MIGRATIONS_DIR`
is configured), and the **Installment Fee Sweep** — a dry-run preview of the
daily job that charges the installment plan fee to unpaid accounts, with a
run-now button (see
[Accept a Check](/admin-experience/accept-a-check)).

Developers also see **Login as this user** on people's pages, which shows the
portal as that person sees it (see the [User Model](/user-model)).

**Load Real Data** appears only where `REAL_DATA_DIR` is set in
`config.local.php`. It **wipes the database** and loads the real roster and
schedule, so it is for launch only: remove the setting afterwards. Dev sites
have a **Reset & Load All Sample Data** button on Get Started that does the
same with the [sample data](/sample-data).

## The yellow strip

A thin yellow strip at the top of every page appears when the site is not
behaving like the live one:

- **DEV MODE** — this is a development site.
- **PAYMENT TEST MODE** — no real charges; the strip lists Stripe's test card
  numbers to pay with.
- **Emails suppressed** — all mail goes to a set address instead of its real
  recipient. Admins also see which address, and any exceptions.

For outside monitoring, `/uptime.php` answers 200 when the site and its
database are working and 503 when the database is not.
