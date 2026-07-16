# Madrasa Tech — Setup to Launch Guide

Companion to `CLAUDE.md`. That file tells Claude Code how to behave; this file is the build plan. Keep both in the repo root.

---

## 0. Ground Rules

Working model — three modes, chosen per task:

1. **Claude Code writes** — boilerplate, CRUD, config, patterns Issam has already built before. Claude Code explains what it's writing as it goes and asks before making non-obvious decisions (new package, schema change, architectural choice). It does not bulldoze ahead through multiple steps without a check-in.
2. **Issam writes** — anything on the learning-targets list (new Laravel patterns, the matching logic, anything he'll be asked about in a code review at work). Claude Code explains the concept first, Issam implements, Claude Code reviews the diff.
3. **Default when unclear:** Claude Code proposes the approach and waits for a go before generating.

**The comprehension gate, non-negotiable:** no code gets committed that Issam cannot explain line-by-line without the explanation open. Reading an explanation is not understanding. If he can't re-explain it, the task is not done — stop, learn it, then commit.

- One module at a time. Module N+1 does not start until Module N works with real data.
- Manual entry is always a fallback. No automated feature (PDF import, SMS) may ever be the only way to do something.
- Every core table gets a `school_id` column from day one. One school now, sellable to more later without a rewrite.

---

## 1. Architecture

```
┌─────────────────┐         JSON over HTTPS          ┌──────────────────┐
│  madrasa-web    │  ───────────────────────────────▶│   madrasa-api    │
│  Next.js 14     │  ◀───────────────────────────────│   Laravel 11     │
│  (Vercel)       │        Sanctum token auth        │   (VPS/Forge)    │
└─────────────────┘                                  └────────┬─────────┘
                                                              │
                                                     ┌────────▼─────────┐
                                                     │  PostgreSQL/     │
                                                     │  MySQL           │
                                                     └──────────────────┘
                                                     External: Twilio (SMS)
```

- Laravel is API-only. No Blade views. Every response is JSON.
- Next.js never touches the database. All data flows through the API.
- PDF parsing runs inside Laravel (see §5 for the pipeline and why it moved out of Node).

---

## 2. Prerequisites

Local machine needs:

- PHP 8.3+ with `pdo_pgsql` (or `pdo_mysql`), `mbstring`, `xml` extensions
- Composer 2
- Node.js 20+ and npm
- PostgreSQL or MySQL running locally (Docker is fine: one container, one volume)
- Git configured with the correct personal account (already fixed)

---

## 3. Repository Setup

```
madrasa-tech/
├── CLAUDE.md
├── MADRASA-TECH-GUIDE.md
├── madrasa-api/          Laravel
└── madrasa-web/          Next.js
```

One Git repo at the root (monorepo) is fine for a solo dev. Two repos adds ceremony with zero benefit at this scale.

### Backend init

```bash
composer create-project laravel/laravel madrasa-api
cd madrasa-api
php artisan install:api        # Sanctum + api.php routes
```

`.env` essentials:

```
APP_ENV=local
APP_KEY=            # php artisan key:generate
DB_CONNECTION=pgsql # or mysql — your call, both fine
FRONTEND_URL=http://localhost:3000
```

CORS (`config/cors.php`): allow origin `http://localhost:3000`, `supports_credentials => true`.

### Frontend init

```bash
npx create-next-app@latest madrasa-web --typescript --tailwind --app
```

`.env.local`:

```
NEXT_PUBLIC_API_URL=http://localhost:8000
```

All fetch logic lives in `madrasa-web/lib/api.ts` — one place, never scattered across components.

---

## 4. Database Schema

Migration order matters (foreign keys):

1. `schools` — name, settings. One row for now. Everything references it.
2. `users` — admin login (Sanctum). `school_id`.
3. `students` — name, grade, enrollment_date, `school_id`, soft deletes.
4. `parents` — name, phone, email, `reference_code` (unique, `SCH-YYYY-###`), `school_id`.
5. `student_parent` — pivot: two `foreignId()->constrained()` columns, composite primary key, no `id`.
6. `fee_structures` — student_id, monthly amount, effective_from.
7. `payments` — student_id, parent_id, amount, method (`wire|cash`), status (`paid|partial|unpaid`), paid_at, note, `school_id`.
8. `bank_transactions` — raw imported rows: date, description, amount, `matched` bool, `payment_id` nullable, `import_batch_id`, `school_id`.
9. `import_batches` — one row per uploaded PDF: filename, uploaded_at, status, counts. Gives you an audit trail per upload.
10. `expenses` — category enum (`salary|utilities|supplies|other`), amount, date, description, `school_id`.
11. `budgets` — category, monthly limit, `school_id`.
12. `reminder_logs` — parent_id, sent_at, channel, status, `school_id`.

Rules:

- Money columns: `decimal(10,2)`. Never float. Ever.
- Soft deletes on `students` and `parents` — schools never really delete people, and payment history must survive.
- Seed 10 fake students + parents + a fee structure so every module is testable without real data.

---

## 5. The PDF Pipeline (the bottleneck, solved properly)

The constraint: BMCE gives PDF only. No CSV, no API, and no Moroccan open-banking regulation forcing them to. This does not change in the MVP's lifetime. So the pipeline must be robust, and its failure mode must be graceful.

### Decision: parse in PHP, not Node

The earlier validation used `pdf-parse` in a Node script — that proved the PDFs are text-based, which was the point. But now the backend is Laravel, and running a Node sidecar service just for parsing is a second deployment and a second failure point. Use `smalot/pdfparser` (Composer package) inside Laravel instead. Same job, same process, one deployment.

**First task of Module 02: re-run the extraction test with `smalot/pdfparser` on the same statement.** You already know the PDF is text-based, so this is porting a validated result, not a new gamble. If output quality is somehow worse than pdf-parse, fallback plan: keep parsing in a tiny Node script invoked by Laravel via `Symfony Process`. Decide based on evidence, not preference.

### Pipeline stages

```
PDF upload
  → store file (storage/app/statements, private)
  → extract raw text            PdfParserService
  → strip noise lines           you already did this exercise
  → parse lines to transactions {date, description, amount}
  → match:                      MatchingService
      1. reference code in description   (SCH-YYYY-###)
      2. exact amount + expected month   (only if single candidate)
      3. otherwise → review queue
  → human confirms/assigns in review UI
  → confirmed matches create/update Payment records
```

### Robustness rules

- **Never auto-assign on amount alone if two parents pay the same fee.** Ambiguity always goes to the review queue.
- Every import is a batch (`import_batches`) — reviewable, and reversible if the school uploads the wrong month.
- Parser failure (layout change, scanned page, corrupt file) returns a clear error and the school falls back to manual payment logging. The business never stops because parsing broke.
- Keep 3–4 real statements (blacked out) as test fixtures. When BMCE changes their layout — they will, eventually — you fix against fixtures, not in production panic.
- The reference code system is the real fix for matching quality. Push the school to enforce it with parents from day one: it converts a fuzzy-matching problem into a lookup.

---

## 6. Module Build Order

Same as CLAUDE.md, with definition-of-done per module:

| Module | Done when |
|---|---|
| 01 Payment Overview | Admin can CRUD students/parents, log payments, filter unpaid, statuses correct with seeded + real data |
| 02 PDF Import | A real BMCE statement uploads, parses, matches ≥80% automatically, rest resolvable in review UI, confirmed matches update payments |
| 03 Expenses | Categories, budgets, log expenses, progress bars turn amber at 80% / red at 100% |
| 04 Reports | Month summary renders, PDF + Excel export open correctly in real Excel / a real PDF reader |
| 05 SMS | Twilio sends to a real Moroccan number (test with Iliass's phone), scheduled run works, log accurate, auto-resolve on payment |

Module 05 note: verify Twilio's Moroccan SMS delivery and pricing **before** building — one test SMS in week one of July, not a surprise in week four.

---

## 7. Security Checklist

Non-negotiables for a finance app, even a small one:

**Transport & auth**
- HTTPS everywhere in production (Forge/Let's Encrypt handles this)
- Sanctum token auth; tokens expire; logout revokes
- Rate limiting on `/login` (Laravel throttle middleware) — brute force is script kiddie #1
- Passwords hashed by Laravel's bcrypt default — never touched manually

**Input & data**
- FormRequest validation on every write endpoint. No exceptions.
- Eloquent/parameterized queries only — no raw SQL string interpolation
- Uploaded PDFs: validate mime type + size limit (5MB), store outside public directory, never execute or serve raw
- Mass-assignment protection: `$fillable` on every model

**Secrets & environment**
- `.env` never committed. `.env.example` committed with empty values.
- Twilio credentials backend-only. Frontend never sees a secret key.
- Separate `.env` per environment; production APP_DEBUG=false always

**Operational**
- Automated daily DB backups (Forge/managed DB does this — verify restore actually works once)
- An `audit` mindset: `import_batches` and `reminder_logs` already give you traceability on the two automated actions
- Dependency updates monthly: `composer outdated`, `npm outdated`

**Later (not MVP):** roles/permissions when a second user type appears, 2FA when there's money-moving functionality, encryption-at-rest decisions if you ever store bank credentials (you don't — keep it that way).

---

## 8. Testing (minimum viable, not aspirational)

Solo dev + deadline ≠ full TDD. But two areas get real tests because breakage there is silent and costly:

1. **The matching logic** (Pest/PHPUnit feature tests): reference match, amount match, ambiguity → review, no match → review. This is the heart of the product.
2. **The noise stripper / line parser** against fixture statements: layout regressions caught before the client sees them.

Everything else: manual testing per module against the seeded data, then against real data. Write additional tests when a bug bites twice.

---

## 9. Deployment

**Frontend:** Vercel, connected to repo, auto-deploy on push to `main`. You know this flow.

**Backend:** a VPS (Hetzner ~€5/mo is plenty) managed by **Laravel Forge** (~$13/mo), or Ploi as the cheaper alternative. Forge handles: server provisioning, deploys on push, SSL, scheduler (needed for Module 05's monthly reminder cron), queue workers, backups. For a solo dev, that money buys you not being a sysadmin at 2am.

**Database:** on the same VPS to start. Managed Postgres later if the client base grows.

**Scheduler:** Laravel's scheduler (`routes/console.php` / `Schedule`) runs the monthly reminder command. Forge sets up the cron entry. Test with a `--dry-run` flag that logs instead of sends.

**Environments:** local → production. No staging for MVP; your seeded local environment is staging. Add staging when school #2 signs.

### Launch checklist

- [ ] Real data migrated (students, parents, fee structures) — do this WITH the finance manager, it doubles as training
- [ ] Reference codes generated and communicated to parents by the school
- [ ] One full month simulated end-to-end: statement import → review → reports → reminder dry-run
- [ ] Backups verified by actually restoring one
- [ ] APP_DEBUG=false, HTTPS live, rate limits on
- [ ] Handover doc: 1 page, in French, with screenshots — how to log a payment, import a statement, read the dashboard
- [ ] Agreed support window: what happens when something breaks (this is your maintenance-contract conversation)

---

## 10. Post-MVP Roadmap

Ordered by likely business value, not coolness:

1. **Parent portal + online payment** — parents see their balance, pay online (CMI or local PSP). Kills the reminder problem at the root.
2. **Multi-school / multi-tenant** — the `school_id` columns exist; this becomes auth scoping + a school onboarding flow + per-school settings. This is the "sell it to other schools" feature.
3. **Roles & permissions** — headmaster read-only, accountant reports-only.
4. **Offline-capable desktop app** — honest assessment: this is a data-layer rebuild (local SQLite + sync + conflict resolution, wrapped in Tauri/Electron), not a packaging step. Only do it if a real customer refuses the product without it. Revisit the question then, not before.
5. **WhatsApp reminders** — parents ignore SMS more every year; WhatsApp Business API becomes worth the Meta verification pain at 3+ schools.
6. **Bank API integration** — parked until Moroccan open banking regulation actually lands. Watch Bank Al-Maghrib announcements once a quarter; do not build against it speculatively.
7. **Tayssir import/bridge** — one-time student list import (CSV/Excel) to make onboarding new schools painless.

---

## 11. How to Work With Claude Code on This

- Point it at `CLAUDE.md` + this file at the start of each session.
- Per issue: ask it to explain the approach first, then you implement, then it reviews the diff.
- When it proposes something not in this guide (new package, new pattern), make it justify against: does this ship Module N faster without hurting maintainability?
- If a session goes sideways, restart it with a clean context rather than arguing with drift.
