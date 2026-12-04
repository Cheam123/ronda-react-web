# Shape briefs: Today's round, and form records tied to an outlet

From the critique of 4 Dec 2026 (ROLE-F2, FORM-F4). Decided with you on 4 Dec:
- The round lists follow-ups due.
- It is worked out from saved data, not planned by hand.
- Forms tie records to an outlet through a per-form setting.
- Both features reach the phone API as well as the web.

---

## 1. Today's round (ROLE-F2)

**Job and audience.** A field rep (Aiman) at a desk before the day's visits, or between them. Operate mode. They need to know which outlets to go to today and what to raise at each, without opening the outlets list or old visit reports.

**Outcome and proof.**
- **The task:** open the dashboard and see today's outlets in order. Each shows what the last visit said to do next and one Drink idea to pitch. From the row, the rep opens the outlet or records an order.
- **Evidence in the demo data:** 2 of Aiman's 8 outlets have a follow-up due today, Kopi Kita Bangsar and Sweet Crumbs Penang.

**Direction.** Inside the existing surface look (panels, rows, chips); no new visual language. The round becomes the rep dashboard's lead panel and tasks step back. The first outlet in the round is the focal point.

**Scope.**
- **In:**
  - The Field Rep dashboard (`/index`).
  - The phone API's `/api/mobile/home`, which gets a `round` list with the same content.
- **Untouched:**
  - The manager and admin dashboards.
  - The Needs attention rules.
  - The outlet page.
- **Not doing:**
  - No route map.
  - No reordering, adding or ticking off by hand.
  - No new tables.
  - No GPS check-in.

**The rule.**
- **Who is on the round:** the rep's own outlets (assigned to them) whose latest visit report *filed before today* set a next follow-up on or before today. Basing it on reports before today keeps the list steady through the day.
- **Order:** overdue follow-ups first, oldest first, then those due today.
- **Visited today:** an outlet on the round that gets a visit report today stays on the list. It is marked "Visited" and moves to the end. The panel head counts "1 of 3 visited".

**Each row.**
- The outlet name, linking to the outlet page, with its area tag.
- When it's due: "Follow-up due today" or "Overdue since 2 Dec".
- The follow-up plan from the last visit report, on one line.
- The last order: "Last order 15 Nov", or "No orders yet".
- One Drink idea: its name and its first reason. The line is left out when the outlet has no ideas.
- Actions: Record order and Open outlet.

**States and ranges.**
- **How many:** usually 2–6 outlets, sometimes none. Past 8, the list shows "Show all N", which opens in place.
- **Nothing due:** "No follow-ups due today." followed by the next one: "Next: Daily Grind SS2 on 10 Dec."
- **No visit reports yet:** "Your round comes from the next-visit date on your visit reports."

**Layout.**
- **Wide screens:** row 1 is Today's round (two thirds) beside Your last 7 days (one third). Row 2 is Needs attention (two thirds). The empty lower 60% of today's screen fills.
- **Under 1200px:** the round, then Needs attention, then the last 7 days.
- **Header:** the lede says "3 outlets on today's round. 2 tasks are overdue." New task stops being the main button and becomes a normal one.

**Build notes.**
- **Where the rule lives:** in one place, a round method shared by the web dashboard and the phone `/home` endpoint.
- **Drink ideas:** come from the existing per-outlet Drink ideas, worked out only for the outlets shown (8 at most). No AI calls.
- **No database changes.**
- **Tests:** overdue and due today, visited today, other reps' outlets left out, and the empty and next-follow-up states.

---

## 2. Form records tied to an outlet (FORM-F4)

**Job and audience.**
- **Reps:** filling a form about an outlet (site visit request, install, complaint) on the web or the phone.
- **Managers:** reviewing records who want every record for one outlet.
- **The problem today:** nothing links a record to an outlet, so reps type the outlet into the free-text title ("Kopi Kita Bangsar install").

**Outcome.** The record knows its outlet. A rep picks it, or it is filled in when the form is started from the outlet page. Records can be filtered by outlet, and the outlet page lists its records.

**Direction.** Existing look. The picker is the same searchable select used across the app. The setting sits in the builder's Details step.

**Scope.**
- **Builder, Details step:** a setting, "Records are about an outlet", off by default. Forms left off behave exactly as now.
- **Fill page (web):** when the setting is on, an Outlet picker comes first and must be filled in. Started from an outlet page, it arrives filled in, showing the outlet's name with a Change link.
- **Record page:**
  - The outlet shows in the header and links to its page.
  - A record saved without an outlet on a form that asks for one gets "Set outlet". The person who submitted it or a form admin can use it.
- **Records list:** an Outlet column and an Outlet filter.
- **Outlet page:**
  - A Forms tab in the activity panel lists the outlet's records: form, title, status and date.
  - A "Fill a form" menu offers the enabled forms that ask for an outlet.
- **Phone API:**
  - Each form says whether it asks for an outlet.
  - Submitting accepts an outlet, checked against the outlets that user may see.
  - Records return their outlet.
- **Untouched:**
  - The approval process.
  - The field types.
  - Existing records, which keep having no outlet.
  - Record titles.
- **Not doing:**
  - No new Outlet field type.
  - No guessing the outlet from the title text.

**States.**
- **Setting off:** nothing changes.
- **Setting on, web:** the outlet must be filled in.
- **Setting on, current phone app:** the app sends no outlet, so the record is accepted and saved without one. It shows "No outlet" and can be set later on the web. Refusing would break the app until it's updated.
- **Outlet deleted later:** the record keeps its name, greyed, without a link.

**Build notes.**
- **Database:** one migration adds an optional outlet link to form records (an index; cleared if the outlet is removed). The AWS server needs `php artisan migrate` after deploying.
- **Form setting:** saved with the form's other settings, so forms need no database change.
- **Who sees which outlets:** the same rule as the outlets list.
- **Tests:** web fill with and without the setting, starting from the outlet page, the records filter, the outlet's Forms tab, and the phone submitting with an outlet, without one, and with someone else's outlet (refused).
- **Demo data:** the main local database has no forms, so the review database's "E2E Site visit request" form is where this gets checked.
