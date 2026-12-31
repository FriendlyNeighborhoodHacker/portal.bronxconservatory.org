---
layout: ../../layouts/DocsLayout.astro
title: Billing & Payments
description: The ledger that makes every balance explainable, and Stripe webhook deduplication.
---

# Billing & Payments

**Tables:** `ledger_entries`, `parent_credit_entries`, `stripe_webhook_events`

## `ledger_entries`

Light double-entry-style accounting so balances are **explainable**. A
student's balance is simply:

```sql
SUM(debits) - SUM(credits)   -- per for_student_user_id
```

Key columns:

- **`for_student_user_id`** — money is tracked per *student*, not per parent.
  A parent's balance is the sum over their children. Money that is not yet any
  one child's is a [parent credit](#parent_credit_entries).
- **`accounting_type`** ENUM(`debit`,`credit`) — charges are debits; payments,
  scholarships, and downward adjustments are credits.
- **`entry_type`** ENUM(`registration`, `lessons`, `recital_fee`,
  `installment_plan_fee`, `payment`, `scholarship_application`, `other`) —
  what kind of line this is.
- **`amount_cents`** `INT UNSIGNED` — integer cents: exact math, and the same
  unit Stripe uses.
- **`semester_id`** — ties money to a term. It is what the parent portal
  groups a family's balance by, and what "are they on schedule?" is judged
  against: half the term's charges two weeks before it starts, the rest
  before the first lesson — or, on the installment plan, by the semester's
  **second installment due date**, the first day of its fifth week. Only entries that genuinely belong to no term —
  an old book fee, say — leave it `NULL`. `ON DELETE SET NULL`.
- **`stripe_checkout_session_id`** / **`stripe_payment_intent_id`** — set on
  entries recorded from Stripe.
- **`created_by_user_id`** — `NULL` for webhook-recorded Stripe payments.

### Idempotency

Recording money must survive being attempted twice — the Stripe webhook and
the browser's return trip can both try to record the same payment. Two unique
keys guarantee only one wins:

- (`stripe_checkout_session_id`, `for_student_user_id`) — for Checkout
  payments
- (`stripe_payment_intent_id`, `for_student_user_id`) — for embedded card-form
  payments, where there is a PaymentIntent but no Checkout Session

Charge posting is idempotent too: confirming a reservation posts its debits
at most once per student + semester + entry type
(`Billing::postSemesterConfirmationCharges`), un-confirming reverses them
(`reverseSemesterConfirmationCharges`), and the daily installment-fee sweep
never charges a fee that is already live on the term. The **registration fee**
and the **installment plan fee** go further: each is charged once per *family*
per semester, so a sibling's confirmation posts neither again.

### The policy: line-item confirmation first

No admin action charges a family silently. Confirming, un-confirming, or
deleting a confirmed reservation shows a **charge-review dialog** itemizing
the debits (or reversal credits) first, and the endpoints refuse the change
without its acknowledgement; duration changes go through their own
[review page](/admin-experience/change-lesson-duration).

### How entries are created

- **Confirming a reservation** posts the semester's registration, lessons,
  and recital-fee debits, priced from the `semesters` row. The lesson rate is
  chosen at that moment (`Billing::lessonRateFor`): online for a slot at an
  online location, otherwise resident or non-resident by the addresses on the
  student's and parents' accounts, with no address on file counting as
  resident. The ledger line names it ("Semester lessons, Non-resident,
  30-minutes"). A reservation with a **first lesson date** is charged lessons
  only for the class days that remain; registration and recital fees are not
  prorated. The **installment plan fee** posts only when "include installment
  fee" is ticked in the confirmation dialog, which happens by itself for a
  family that chose the plan when registering.
- **Converting a paid lead** confirms the slots chosen for its students, posts
  those same charges, and sets the payment against them. See
  [Convert a Lead](/admin-experience/convert-a-lead).
- **Parent credit** — whenever a student is charged, what they then owe is paid
  from their parents' credit, as a `payment` line "Paid from parent credit
  (Name)".
- **The daily installment-fee sweep**
  (`www/bin/apply_installment_fees.php`, run nightly by cron — see
  `docs/cron.md`): from the second day of a semester on, confirmed students
  who still owe part of that term's balance and don't already carry the fee
  are charged it automatically. Idempotent; entries carry a `NULL`
  `created_by_user_id` like webhook writes. Admins can preview (dry-run) and
  trigger it from Admin › Maintenance › Installment Fee Sweep.
- **Online payment** — Stripe (Checkout for registration; Elements on the
  parent Balance & Payments page). Recorded by `Billing::recordStripePayment`
  or `recordStripeIntentPayment`.
- **Manual payment** — an admin accepting a check or cash
  (`Billing::recordManualPayment`).
- **Scholarship** — an admin-specified credit
  (`Billing::applyScholarship`).
- **Custom entry** — an admin-specified debit or credit for anything else
  (`Billing::addCustomEntry`).
- **Duration change** — the refund credit and new charge posted from the
  [accounting review page](/admin-experience/change-lesson-duration).
- **CSV import** — opening balances when migrating an existing roster into the
  portal (semester wizard step 8); re-uploading the same file is a no-op
  (rows already on the ledger are skipped), though identical rows *within*
  one file are deliberately all imported.

## `parent_credit_entries`

Money a parent has paid that no child's charges have used yet. It exists so
that a family payment made before every child has a confirmed slot is not parked
on one child, where a sibling could never use it. It is the parent's own small
ledger: `credit` rows add to it, `debit` rows are uses, and the balance is
credits minus debits.

Key columns: `parent_user_id`, `accounting_type`, `amount_cents`,
`semester_id`, the two Stripe identifiers (unique per parent, so one payment
cannot be credited twice), and on `debit` rows `applied_to_student_user_id` and
`ledger_entry_id`, the payment line it created on the child's ledger.

How it moves:

- **In** — the unused part of a registration payment, for a family with more
  than one child; or an admin's **Move Credit to Parent** on a student in
  credit. It cannot be adjusted by hand any other way.
- **Out, automatically** — whenever one of the children is charged, after that
  child's own credit. On the installment plan it pays the fees and the first
  half of the tuition only; the second half is not due yet, so the money stays
  available to a sibling.
- **Out, by choice** — a parent can apply it to a child's balance from their
  Billing page, including an installment plan's second half.

Reversing a student's charges returns the money to the student's ledger, not to
the parent credit.

## `stripe_webhook_events`

A dedup ledger for incoming Stripe webhook deliveries: `stripe_event_id` is
unique, so an event id is processed at most once and webhook retries (and the
success-redirect fallback) are harmless. Also stores `event_type`, the raw
`payload_json`, and `processed_at` for debugging.
