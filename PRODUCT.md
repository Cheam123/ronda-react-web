# Product

<!-- impeccable:product-schema 1 -->

## Platform

web

## Users

Field sales and service teams at suppliers to Malaysia's food and beverage (F&B) outlets. Every role uses this web console:

- **Field reps** do their daily rounds of outlet visits. They open the console on their phones during visits, often on their feet and juggling several jobs, to prepare a visit, record tasks and place orders. They also have the companion Expo phone app, which talks to this back end through `routes/mobile.php`.
- **Managers** watch the team board, check at-risk and overdue work, read the Morning Round-Up to plan the day, and approve forms.
- **Admins and back-office staff** manage users, products, areas and system health.

English is the main language, but for many users it is a second language.

## Product Purpose

Ronda replaces paper for field teams. Reps plan their rounds, visit outlets, file reports and forms with a location stamp, and record orders with suggested products for each outlet. Managers get a team dashboard, at-risk alerts and an AI-written morning brief.

Ronda is a university final-year project (FYP). Success is a working, credible product that the supervisor and the viva panel can judge.

## Positioning

Ronda is built around the routine of doing the rounds ("Every outlet, every round"), not around surveillance:

- Location is stamped only when the user performs an action, such as stamping a form, never tracked in the background.
- Suggestions for an outlet come from data the back end holds (what the rep recorded about the outlet, what is nearby, its orders). The language model explains them and writes the morning brief from figures the back end hands it. Every suggestion shows its reason in plain terms.

## Operating Context

- A rep's day: the Morning Round-Up and the visits planned for today, then outlet visits, each with a visit brief, forms, orders and a follow-up.
- A manager's day: the team board, the needs-attention list, form approvals and the Morning Round-Up.
- Push notifications (Firebase) reach users on the move and must make sense at a glance.
- Public privacy, terms and account-deletion pages are server-rendered so the Google Play Console can read them without JavaScript.

## Capabilities and Constraints

- Outlets (still called "leads" in the code) with activity history, a visit brief, "Ask Ronda", follow-up drafts and a map location picker.
- Tasks with appointments and risk checks; Focus Alerts for at-risk and overdue work.
- Products and orders.
- Product suggestions: the catalogue products (drink ingredients only: coffee, milk, syrups, tea and mixers, no food or packaging) that fit an outlet best, worked out by rules (not AI) from its type and customers, what the owner said (best-selling drinks, goals, typical drink price), what it already orders and the area around it (Amazon Location). Menus are not captured. Each shows why it fits, how the outlet could use it and a starting monthly quantity; the rep answers Interested, Not interested, Already using or Not pitched, and orders from the card. Admins tag products, read Suggestion performance and change the settings, each save a new version. Drinks (recipes made from catalogue products) show as ways to use a product.
- IFE reports.
- Areas and users.
- A form builder with multi-stage approvals, filling in, records and tasks.
- Manager, admin and rep dashboards; an admin System Health page.
- Terminology: the UI says "outlet", "visit", "round", "location stamp" and "record", even where the code and database still say "lead" or "task".
- Pages that have not been redrawn still use the older Bootstrap (Minible) look.

## Brand Commitments

- Name: **Ronda**. Tagline: **"Every outlet, every round."**
- Voice: `brand-voice.md` is the voice guide. Reliable and routine-focused, supportive, simple and clear (plain English at CEFR B1 level, no idioms or jargon), and trustworthy (never sneaky or pressure-filled).
- Words: use outlet, customer, visit, round, location stamp, routine, schedule, Product suggestions, at-risk, overdue, record. Avoid lead, prospect, track, monitor, surveillance, upsell, AI picks, Suggested Orders, Drink ideas, recommended products, problem, error, mistake.
- Feature names: Morning Round-Up, Product suggestions, Focus Alert, Location Stamp. "Product suggestions" replaced "Drink ideas" on 6 Dec 2026, when the engine moved from ranking drinks to ranking catalogue products (drinks stay as ways to use a product); "Drink ideas" had replaced "Suggested Orders" before that. Say "Product suggestions" everywhere, screens and docs alike.
- Style: sentence case for every heading, label and button; numerals ("3 visits"); dates as "28 Sep 2026"; times as "2:30 PM"; money as "RM 1,234.00".

## Evidence on Hand

- Ronda runs on demo data only. There are no real suppliers, outlets, customers, orders, sales figures, testimonials or case studies. Design work must not invent any, or present demo data as real proof.
- Outlet names in `brand-voice.md` (such as "Daily Grind SS2") are illustrations, not real customers.
- The FYP Investigation Report, kept outside this repo, holds the project's research, including survey results.

## Product Principles

1. **Rounds, not surveillance.** Speak the language of routine. Record actions only when the user takes them, and say so plainly.
2. **Plain words for busy people.** Short, direct sentences anyone with B1 English can read in a glance, on their feet.
3. **Every suggestion shows its reason.** A recommendation is only as good as the reason the rep can repeat to the outlet.
4. **One console, every role.** The same screens serve a rep on a phone mid-visit and a manager at a desk, so both must work.
5. **Honest by default.** Show demo data as demo data, and never fake proof, numbers or quotes.

## Accessibility & Inclusion

No formal standard (such as WCAG) is required; follow good accessibility practice. Many users read English as a second language, and reps often use the console on a phone while on their feet.
