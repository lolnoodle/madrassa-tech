# Module 02 — BMCE PDF Statement Parser

Session: 2026-07-16. What we built, and the concepts to understand tonight so you can re-explain them tomorrow.

---

## What we built

A parser that takes a BMCE bank statement PDF and returns a structured, typed list of transactions with a built-in correctness check.

Files:
- `madrassa-api/app/Services/PdfImport/BmceStatementParser.php` — the parser
- `madrassa-api/app/Services/PdfImport/Dtos/StatementParseResult.php` — outer DTO (the whole statement)
- `madrassa-api/app/Services/PdfImport/Dtos/ParsedTransaction.php` — inner DTO (one transaction)
- `madrassa-api/app/Console/Commands/PdfTestCommand.php` — throwaway CLI driver, `php artisan pdf:test <path>`

Result on your real statement: 122 transactions extracted, computed totals match printed totals exactly.

---

## Concept 1 — DTOs (Data Transfer Objects)

**A DTO is a plain object whose only job is to carry structured data between layers.** No behaviour. No database. Just fields.

We built two:
```php
final class ParsedTransaction {
    public function __construct(
        public readonly string $bookingDate,
        public readonly string $valueDate,
        public readonly string $description,
        public readonly string $amount,
        public readonly string $direction,
        public readonly ?string $referenceCode,
    ) {}
}
```

**Why not just use an associative array?**
- Type safety — PHP screams if you pass wrong types or forget a field. Arrays give you nothing.
- Readable — future you sees `$tx->amount`, not `$tx['amount']` and hopes the key exists.
- Immutable — `readonly` means once set, cannot be mutated. For money, that matters.

**Why nested?** `StatementParseResult` has-a list of `ParsedTransaction`. Mirrors reality: one PDF has many transactions.

**Where they live:** `app/Services/PdfImport/Dtos/`. Not in `Models/` because Models are Eloquent (database rows). Not in `Http/`. DTOs go with the service that produces them.

---

## Concept 2 — Services vs Controllers

**Controllers should be thin.** Their job: take an HTTP request, delegate to a service, return a JSON response. That's it.

**Services** contain the actual business logic. They are pure PHP — no knowledge of HTTP, sessions, or requests. That's why the parser can be tested by a CLI command today and by an HTTP controller tomorrow without any change to the parser itself.

Rule of thumb:
- Controller: "who called me, what did they send, what should I send back?"
- Service: "given this input, do the work."

We put the parser in `app/Services/PdfImport/`. When Module 02's HTTP endpoint gets built, its controller will be ~10 lines that call `$parser->parse(...)`.

---

## Concept 3 — Money must never touch a float

You've probably heard `0.1 + 0.2 != 0.3` in JavaScript. Same in PHP. Floats are approximations. Adding a thousand rows of `0.1` gives you `100.00000000001` or `99.9999999999`. For a school's monthly report, that is unacceptable.

Two rules we followed:
1. **Store amounts as strings.** `"6000.00"`, never `6000.00`.
2. **Aggregate with bcmath.** `bcadd($a, $b, 2)` — takes strings, returns string, exact to 2 decimals. See `StatementParseResult::verify()`.

For the DB later: use `decimal(10, 2)` in the migration. Same reason. Eloquent returns those as strings when you cast properly.

---

## Concept 4 — Regex ambiguity (the CNSS bug)

**The scariest bug of the session.** Everything looked right — 122 transactions, opening/closing balances correct — but totals were off by 235,000 dirhams.

The bad line: `12 12 VOTRE PRELEVEMENT CNSS_GESTION_GENERALE E 11 12 27 547,82`

My first regex: `^(\d{2}) (\d{2}) (.+) (\d{2}) (\d{2}) (amount)$`

This line has TWO valid parses:
- **Correct:** booking=`12 12`, description=`VOTRE PRELEVEMENT CNSS...E`, value=`11 12`, amount=`27 547,82`
- **Wrong (but also matches!):** booking=`12 12`, description=`VOTRE PRELEVEMENT CNSS...E 11 12`, value=`27 12`, amount=`547,82`

The regex engine found the wrong one first. Every transaction over 1,000 dirhams was silently wrong.

**Fix:** try the "amount has thousand separator" pattern first, fall back to plain amount. Force the amount to eat its thousand groups instead of letting the value-date matcher steal them.

```php
private const AMOUNT_WITH_SEP = '\d{1,3}(?:\s\d{3})+,\d{2}';  // 27 547,82
private const AMOUNT_PLAIN    = '\d+,\d{2}';                   // 547,82 or 3,00

if (preg_match($withSep, $line, $m) || preg_match($plain, $line, $m)) { ... }
```

**Lesson worth remembering:** when a regex has multiple valid parses, the engine picks one and you don't get to know which. Either restructure the regex to eliminate ambiguity, or extract fields in an unambiguous order (e.g., match amount from the end first, then dates, then description). Ambiguous parses are the classic hidden bug in data extraction code.

---

## Concept 5 — Self-verifying parsers

Every BMCE statement prints its own totals at the bottom:
```
263 642,54  255 500,00      ← total debit / total credit for the month
40 781,78                    ← closing balance
```

We parse those separately, then compare against the sum of our extracted transactions. Mismatch → we know instantly the parser is wrong, even without knowing which transaction is off.

This is the parser's own **canary**. When BMCE tweaks their PDF layout in six months and we start missing lines, this check will scream immediately in production instead of silently producing wrong reports.

**Generalize:** whenever a data source publishes redundant totals or checksums, use them. Don't trust your parser blindly — make it prove itself every run.

---

## Concept 6 — Line normalization pipeline

The raw PDF text is messy: page headers, address block, running totals per page, multi-line transaction descriptions, columnar whitespace. Solution: transform through a series of clear stages.

```
raw PDF
  → smalot extracts text
  → collapse whitespace, trim, drop empty lines
  → skip everything until "SOLDE" line (start of real content)
  → per line:
       is it noise?              (REPORT, page header, standalone number, AUX)  → skip
       does it match TXN regex?  → new transaction
       else                       → append as continuation of previous description
  → flush last transaction
```

**Design rule:** each stage does one thing. If the parser gets weirder, we split each stage into its own method rather than growing a monster function.

**Continuation handling** is the non-obvious bit: descriptions wrap to a second physical line without any date. If a line doesn't match "new transaction" AND isn't noise, it belongs to the previous transaction. Simple in code, easy to break if you forget the "isn't noise" check.

---

## Concept 7 — Artisan commands as spike drivers

`php artisan make:command PdfTest` scaffolds a class. Laravel 11 auto-registers anything in `app/Console/Commands/` — no wiring needed.

We used it as a **throwaway driver** to test the parser from the CLI before there's any HTTP layer. This lets us focus on the parsing logic without also building authentication, routes, controllers, error responses.

**Delete rule:** once the real HTTP endpoint exists (Module 02 continued), this command goes away. Its docstring says so. Don't leave zombie commands cluttering the codebase — every one is a maintenance surface.

---

## Homework — be able to re-explain these tomorrow

Pick three, be ready to explain them out loud without notes at the start of the next session:

1. **Why we used DTOs instead of arrays**, and why `StatementParseResult` contains a list of `ParsedTransaction` (nested).
2. **Why money is a string in this codebase**, and what `bcadd` gives us that `+` does not.
3. **The CNSS bug**: what made the regex ambiguous, why the wrong parse still "worked", and why splitting the amount pattern into two variants fixed it.

If you can explain those three cleanly, you own this parser — you can defend it in code review and fix it when it breaks. If you can't, we pause tomorrow before writing more code.

---

## What's next (next session)

1. Tests: 2-3 Pest/PHPUnit tests using the current BMCE PDF as a fixture. Locks in the current behaviour so future refactors are safe.
2. Migrations: `bank_transactions`, `import_batches` (see MADRASA-TECH-GUIDE.md §4).
3. `MatchingService`: **fuzzy name matching** + review queue for the ambiguous cases (NOT reference-code lookup — see Session 2).
4. HTTP endpoint `POST /api/statements` that accepts a PDF, runs the parser, persists to `bank_transactions` + `import_batches`.
5. Delete `PdfTestCommand`.

---

# Session 2 — 2026-07-27: payer extraction

## The finding that changes the roadmap

**Zero of 122 real transactions carry a `SCH-YYYY-###` reference code.** The code that CLAUDE.md calls "the primary matching key" does not exist in production data. Parents wire money with only their **name**. So the real matching key is the payer name — extracted from the description blob. `MatchingService` must be built around fuzzy name matching, not code lookup. (`reference_code` extraction stays in the parser but is always null — harmless, don't depend on it.)

## What we built

`extractSender($description)` on the parser, returning `[name, method, rib]`, wired into `buildTransaction` so every `ParsedTransaction` now carries `senderName` (nullable), `method`, `rib`. Three real credit shapes:

| method | line shape | name location |
|---|---|---|
| wire | `...RECU DE[:] NAME , MOTIF...` | after `RECU DE`, up to next comma |
| cash | `VERSEMENT ESPECE ... PAR NAME :VERS` | after `PAR `, up to `:VERS` |
| cheque | `REGLEMENT DE VOTRE REMISE CHEQUES...` | **none** — batch → review queue |

Result: 39 credits → 31 named payers + 8 cheque batches routed to review. Totals still verify.

## Concepts to be able to re-explain (homework — verified at start of next session)

1. **Method-detection must run before name extraction.** Why? The name sits in a different place per method, so you can't know *where* to look until you know *which shape* the line is. The `match($method)` is that decision made concrete.
2. **Why `matchName` takes the regex as a parameter** instead of being two methods: wire and cash share identical steps (match, trim, null-if-empty); only the pattern differs. One method, two callers, no duplication.
3. **Why the totals canary could NOT catch the missing-name bug (#28).** The canary sums *amounts* and compares to printed totals. A missing name changes no amount, so the sums still matched. A checksum only guards what it sums — name quality needs its own hand-check. Two different classes of bug, two different checks.
4. **Non-greedy `(.+?)`**: stops at the *first* comma so the name doesn't swallow the motif and RIB. Same greed-vs-precision theme as the Session-1 CNSS amount bug.

## What's next (Session 3)

1. `VERS` (outgoing) extraction — same method-first pattern, new shape. Issam flagged this as wanted for later modules.
2. Then continue the "next session" list above (tests, migrations, MatchingService around fuzzy names).
