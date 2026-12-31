---
layout: ../../layouts/DocsLayout.astro
title: Re-registration
description: How a returning family renews its lessons for the next semester.
---

# Re-registration

A family that already has an account does not start from a blank form.
**Reregister for next semester**, at the bottom of the parent and student home
pages, opens the [registration wizard](/registration/registration-form) with
their answers filled in (`/register/reregister.php`,
`ReregistrationManagement`).

It is for the semester that registration is open for, and only until that
semester ends. Otherwise the page says registration is not open yet and gives
the office phone number.

## What the family sees

The first page shows each student's current day, time, and location.
**Continue to re-register** then opens the wizard. A few things differ from a
new registration:

- **Who is on it.** A parent sees all their children, and themself if they take
  lessons. A child with a login sees only themself. Students already registered
  for the semester are listed as such and left out.
- **The sign-in email is read-only.** It can be changed from the profile page.
- **Each student's current lesson is shown**, and the location, day, and times
  are already chosen to match it. Leaving everything alone keeps the same
  lessons.
- **Policies are agreed to afresh** each semester.

### Which lesson is renewed

If staff have already
[pre-populated the semester](/admin-experience/create-a-semester), it is the
student's own pending reservation there. Otherwise it is their confirmed lesson
from the family's most recent earlier semester.

### When something is no longer available

A location that is not in use that semester is left blank, and so is a time
whose teacher no longer teaches there that day or whose slot is taken. The form
says "Availability has changed, please change your input here." and that answer
has to be given again.

## What happens on submit

Re-registering creates a lead, like any registration. In
[Admin &gt; Leads](/admin-experience/process-leads) it carries a
**Re-registration** pill and says whether the family is keeping the same
lessons or asked for changes.

| The family… | Result |
| --- | --- |
| kept everything **and** paid in full | The lead converts itself as soon as the payment is recorded: the lessons are **confirmed**, the charges post, and the payment is set against them. |
| changed anything, chose the installment plan, or did not pay | The lead waits for an admin to convert it. |

A change means a different time, length, location, instrument, or Guitar
Ensemble answer, an added student, or a note to staff. Leaving a student out is
not a change for the others.

If something prevents the automatic confirmation, such as the slot being taken
in the meantime, the payment stays safely on the lead with a note telling staff
why.

## Converting one by hand

It works as in [Convert a Lead](/admin-experience/convert-a-lead), except that
the lead names accounts that already exist. Converting **updates** those people
with the name, phone, and address they gave, and **moves** the reservation a
student already holds instead of adding a second one. When the family kept
their lessons, the slot comes already picked. An added student whose name
matches one of the family's children is treated as that child.
