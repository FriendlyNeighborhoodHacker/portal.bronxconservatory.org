---
layout: ../layouts/DocsLayout.astro
title: Parent Experience
description: The four-card parent homepage, lesson visibility, and how families pay.
---

# Parent Experience

Parents are the portal's most important audience, and their experience is
built for a phone on the bus: **four cards**, each legible in seconds. The
parent menu is `[Calendar] [Billing] [Profile photo]`.

## The homepage

1. **Announcements** — recent active announcements (those whose `valid_until`
   hasn't passed), in chronological order.
2. **My Children** — one card per child: photo, name, instrument, teacher.
   *When the next lesson is, is the loudest thing on the card* — it is what a
   parent opens the portal to check. A child who owes money shows
   "Balance due: $X" linking to Balance & Payments; the amount is red **only**
   when the family has fallen behind the payment schedule — a balance that is
   simply not due yet is not an alarm.
3. **Upcoming Lessons** — the family's next four lessons across all children:
   date, time, child, location, each with Notes and Materials links that open
   that lesson in a modal.
4. **Balance & Payments** — "You are paid in full. Thank you!", "No balance
   due." (for a family that has never been charged), or the balance and a way
   to pay it. A family credit, when there is one, is announced here too.

Below the cards, **Reregister for next semester** starts
[re-registration](/registration/re-registration) with the family's answers
already filled in.

Wherever a lesson's place is shown, it includes the teacher's room when one is
set. An online lesson says "Online", with a **Join** link when the teacher's
meeting link is on file.

Clicking into a child shows their schedule, recent teacher notes, and
materials. Every lesson — past and upcoming — opens its notes and materials in
a modal the parent can add to; a note like "she has a cold, can we make this
up?" lands in the same thread as the teacher's account of the lesson.

## The payment schedule

Money is tracked per term: every ledger entry carries its semester, and a
term's surplus credit rolls forward into the next. What families are asked to
pay is:

- **at least half the term's charges by two weeks before the term starts**, and
- **the rest before the first lesson** — or, for a family on the
  **installment plan**, by the term's **second installment due date**, which is
  always the first day of its fifth week.

A balance that has missed either deadline is *past due* and shows in red.
Everywhere a balance appears — the child card, the admin schedule grid — red
means "behind the schedule," not merely "unpaid."

## The Billing page

The page opens with the family total, then a table per child with one row per
term: **Charges** (net of reversals, scholarships, and adjustments), **Paid**
(only money the family paid), the balance, and where it stands: "Paid", "Past
due", or when the next part is due, such as "Half ($232.50) due by Jan 11,
2027" or "Due by Feb 22, 2027". Below that is the full line-by-line history.

### Family credit

Sometimes a parent has paid money that no child's charges have used yet, most
often a registration payment made before every child had a time. The page shows
it as a **family credit**. It is used automatically the next time one of their
children is charged. When a child already owes something, the parent can also
use it right away with that child's **Apply $X of my credit** button. Until it
is applied, the credit is not included in the balances shown, and the page
says so.

## Paying

On Balance & Payments a parent can pay **any amount up to what they owe**, by
card via Stripe Elements — card details never reach BCM's server. The payment
is applied to the **oldest debt first, child by child**
(`Billing::allocatePaymentAcrossStudents`), and recording is idempotent
between the Stripe webhook and the browser's return trip. Families who prefer
to pay by check or cash hand it to the office, and an admin records it against
the balance directly.
