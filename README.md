# Gym Billing

A subscription billing service for fitness clubs, written in PHP 8.3 and Laravel 11.

Clubs sell membership plans. Members are invoiced every billing cycle, the invoice is
collected through a payment gateway, and failed payments are retried on a schedule
before the subscription is marked past due.

This is a portfolio project. It is an API only (no frontend) and it talks to a **fake
payment gateway** that lives inside the application: no real provider, no real keys,
no real money. Everything else is built the way a production system would be:
integer money, idempotent billing, signed webhooks, row locks, an explicit state machine.

- [Run it](#run-it)
- [Try it](#try-it)
- [Architecture](#architecture)
- [Design decisions](#design-decisions)
- [Notes for readers coming from C#/.NET](#notes-for-readers-coming-from-cnet)
- [Tests and code quality](#tests-and-code-quality)
- [What is left out](#what-is-left-out)

## Run it

You need Docker. Nothing else.

```bash
docker compose up
```

The first start takes a few minutes: it builds the PHP image, installs Composer
packages, creates `.env` from `.env.example`, migrates the database and seeds demo data.

| Container   | What it does                                                                 |
|-------------|------------------------------------------------------------------------------|
| `app`       | The API on <http://localhost:8000/api/v1>                                    |
| `queue`     | Queue worker: payment attempts, dunning retries, webhook processing          |
| `scheduler` | Laravel scheduler: daily billing run (02:00 UTC), hourly dunning sweeper     |
| `postgres`  | PostgreSQL 16                                                                |
| `redis`     | Redis 7, used for queues and cache                                           |

The seeder creates two demo clubs and prints one API token per club. Find them with:

```bash
docker compose logs app | grep "API token"
```

Need another token later?

```bash
docker compose exec app php artisan club:token demo-northgate
```

## Try it

The full API is described in [`docs/openapi.yaml`](docs/openapi.yaml) (OpenAPI 3.0).

```bash
TOKEN="paste a token here"
API=http://localhost:8000/api/v1

# Plans and members of this club
curl -s -H "Authorization: Bearer $TOKEN" $API/plans
curl -s -H "Authorization: Bearer $TOKEN" "$API/members?per_page=5"

# Invoices that are in dunning (the demo data has two members whose card fails)
curl -s -H "Authorization: Bearer $TOKEN" "$API/invoices?status=open"

# One invoice with its lines (VAT is its own line) and every payment attempt
curl -s -H "Authorization: Bearer $TOKEN" $API/invoices/1
```

Run the billing run by hand. Each demo club has one subscription that is due but
not invoiced yet, so the first run creates two invoices and the second run creates none:

```bash
docker compose exec app php artisan billing:run
docker compose exec app php artisan billing:run
```

**The fake gateway.** How a charge ends is decided by the member's `payment_method_token`:

| Token                        | Result                                             |
|------------------------------|----------------------------------------------------|
| `pm_fake_success`            | Payment succeeds                                   |
| `pm_fake_card_declined`      | Fails with `card_declined`                         |
| `pm_fake_insufficient_funds` | Fails with `insufficient_funds`                    |
| `pm_fake_timeout`            | The gateway does not answer; counted as `timeout`  |

## Architecture

```
app/
  Actions/        One class per use case (BillSubscription, ChangeSubscriptionPlan, ...)
  Services/       Domain logic used by actions (InvoiceIssuer, ProrationCalculator,
                  SubscriptionStateMachine, DunningSchedule, WebhookSignature)
  Gateways/       PaymentGateway interface + FakeGateway
  Jobs/           CollectInvoicePayment, ProcessWebhookEvent
  Console/        billing:run, billing:retry-due, club:token
  Http/           Thin controllers, Form Requests, API Resources, signature middleware
  Models/         Eloquent models        Enums/   States as backed enums
  Policies/       Per-club authorization ValueObjects/Money.php
```

Controllers validate, authorize and call one action. Actions own the transaction.
Nothing outside `Gateways/` knows which payment provider is behind the interface.

### Billing and dunning flow

```mermaid
flowchart TD
    S([Scheduler, daily 02:00]) --> RUN[billing:run]
    RUN --> DUE{{Subscriptions with<br/>next_billing_at <= today<br/>and status trialing/active}}
    DUE --> TX1

    subgraph TX1 [BillSubscription - one transaction per subscription]
        L1[Lock subscription row] --> CHK{Still due?<br/>Key not used?}
        CHK -- no --> SKIP([Skip: already billed])
        CHK -- yes --> INV[Create invoice: draft -> lines + VAT line -> open]
        INV --> ADV[Advance billing period<br/>trialing -> active]
    end

    ADV -- after commit --> JOB[[Job: CollectInvoicePayment<br/>attempt 1]]
    JOB --> BEGIN[Tx: lock invoice, write attempt as pending]
    BEGIN --> GW[/PaymentGateway.charge<br/>no lock held/]
    GW --> REC

    WH([Gateway webhook]) --> SIG{HMAC signature<br/>valid?}
    SIG -- no --> R401([401, nothing stored])
    SIG -- yes --> STORE[Store event<br/>duplicate id -> 200, stop]
    STORE --> WJOB[[Job: ProcessWebhookEvent]]
    WJOB --> REC

    subgraph REC [RecordPaymentOutcome - transaction, invoice row locked]
        OUT{Outcome}
    end

    OUT -- succeeded --> PAID([Invoice paid<br/>past_due -> active])
    OUT -- failed --> LEFT{Retries left?}
    LEFT -- "yes: day 1, 3, 7" --> DELAY[[Delayed job: next attempt]]
    DELAY --> BEGIN
    LEFT -- no --> DEAD([Invoice uncollectible<br/>Subscription past_due])

    SW([Scheduler, hourly]) --> SWEEP[billing:retry-due<br/>re-dispatch lost retries]
    SWEEP --> DELAY
```

### Subscription state machine

```mermaid
stateDiagram-v2
    [*] --> trialing: plan has trial days
    [*] --> active
    trialing --> active: first invoice
    trialing --> cancelled
    active --> paused
    active --> past_due: dunning exhausted
    active --> cancelled
    paused --> active: resume
    paused --> cancelled
    past_due --> active: late payment
    past_due --> cancelled
    cancelled --> [*]
```

Any other transition throws `IllegalStateTransition`, which the API returns as `409`.

## Design decisions

### Money as integers

Amounts are stored and calculated as **integer minor units** (cents, kuruş) with an
ISO 4217 currency code (`EUR`, `USD`, `TRY`). A float cannot represent 0.10 exactly, and
a billing system that loses a cent per invoice is broken.

- `App\ValueObjects\Money` is a small `readonly` value object. It refuses to add two
  currencies and has exactly one place that divides (`multipliedByRatio`), with one
  rounding rule: half away from zero.
- Database columns are `bigint`. Requests validate prices with the `integer` rule, so
  `19.99` is rejected instead of being silently truncated.
- VAT is a per-club rate in basis points (`2000` = 20 %). It is calculated once per
  invoice on the net subtotal and written as its own invoice line of type `tax`. The
  rate is copied onto the invoice, so changing a club's rate never changes old invoices.

### Idempotency

The billing run can be started twice, by two servers, or be killed half-way and
restarted. It must never invoice a period twice. Three layers make sure of that:

1. **Lock and re-check.** `BillSubscription` locks the subscription row
   (`SELECT ... FOR UPDATE`) and only then checks whether it is still due. A second
   process waits for the lock and then sees that the billing date has moved on.
2. **Idempotency key.** Every invoice has a deterministic key
   (`sub:{id}:cycle:{period start}`) in a column with a unique index.
3. **Unique constraint on the business fact.** A partial unique index allows only one
   cycle invoice per subscription and period start.

Layer 1 makes duplicates not happen. Layers 2 and 3 make them impossible even if the
code has a bug. The same idea is used for payments: each attempt has the key
`inv:{invoice}:attempt:{n}`, which is unique in the database and is also sent to the
gateway, so a retried job can never charge the member twice for one attempt.
`POST /subscriptions/{id}/change-plan` accepts an `Idempotency-Key` header for the same reason.

### Webhook handling

- **Verify first.** `X-Gateway-Signature: t=<time>,v1=<hmac>` is an HMAC-SHA256 over
  `"<time>.<raw body>"`. It is checked on the raw bytes, with a constant-time comparison,
  before the body is parsed. Timestamps older than five minutes are rejected, so a
  captured request cannot be replayed.
- **Store, then process.** The endpoint only inserts the event and returns `202`.
  A queue job applies it. A slow or failing handler therefore never causes the gateway
  to time out and resend, and no event is lost if a worker crashes.
- **Duplicates.** The insert is `ON CONFLICT DO NOTHING` on the gateway's event id.
  A duplicate gets `200` and is not queued. The job also locks the event row and
  checks its status, so even a job that runs twice applies the event once.
- **Out of order.** Events are not trusted to arrive in order. All payment results
  go through one class, `RecordPaymentOutcome`, with these rules: a success is final;
  a failure that arrives after a success is ignored; a success that arrives after a
  failure wins (this is what happens when a charge "timed out" on our side but went
  through); a failure only moves dunning forward if it belongs to the latest attempt.
  An event for a payment attempt we have not committed yet is retried with backoff.

### Locking

The billing run, the payment job and the webhook job can all touch the same invoice at
the same moment. Every write path opens a transaction and locks the rows it is going
to change with `lockForUpdate()` before it reads the state it decides on.

- Locks are always taken in the same order, **invoice → subscription → club**, so two
  processes cannot deadlock by waiting for each other.
- **No lock is held while calling the gateway.** A payment attempt is three steps:
  a short transaction that writes the attempt as `pending`, the HTTP call with no
  transaction open, and a second short transaction that records the result.
- Jobs are dispatched **after commit**, so a worker never picks up a job for an
  invoice that is not visible in the database yet.
- Tests run against PostgreSQL, not SQLite, because these guarantees are database features.

### Smaller decisions

- **Dunning retries are delayed queue jobs**, with a scheduled sweeper
  (`billing:retry-due`) as a safety net in case a delayed job is lost. The job is
  idempotent, so it does not matter if both fire.
- **Another club's record returns 404, not 403.** A caller should not be able to find
  out which ids exist in someone else's account.
- **Plans are archived, not deleted**, and members with subscriptions cannot be
  deleted. Billing history is never removed.
- **Downgrades create credit, not refunds.** The unused amount stays on the
  subscription and is deducted from the next invoice.

## Notes for readers coming from C#/.NET

If you know ASP.NET Core, this table is the shortest way into the code base.

| Laravel                                   | ASP.NET Core                                    | Where to look                                    |
|-------------------------------------------|-------------------------------------------------|--------------------------------------------------|
| Service container, `AppServiceProvider`   | `IServiceCollection` / built-in DI in `Program.cs` | `app/Providers/AppServiceProvider.php`        |
| Constructor injection (auto-wired)        | Constructor injection (must be registered)      | any class in `app/Actions`                       |
| Eloquent model (Active Record)            | EF Core entity + `DbContext` (Unit of Work)     | `app/Models`                                     |
| Migrations (`php artisan migrate`)        | EF Core migrations (`dotnet ef database update`) | `database/migrations`                           |
| Form Request                              | Model validation (`[ApiController]`, FluentValidation) | `app/Http/Requests`                       |
| API Resource                              | Response DTO / AutoMapper profile               | `app/Http/Resources`                             |
| Middleware                                | Middleware                                      | `app/Http/Middleware`                            |
| Policy + `Gate::authorize`                | `IAuthorizationHandler` + resource-based authorization | `app/Policies`                            |
| Queued job (`ShouldQueue`) + worker       | `BackgroundService` / Hangfire job              | `app/Jobs`                                       |
| Scheduler (`routes/console.php`)          | Hosted service with a timer / Hangfire recurring job | `routes/console.php`                        |
| Artisan command                           | Console app / `dotnet` CLI tool                 | `app/Console/Commands`                           |
| Backed `enum`                             | `enum` (but PHP enums can have methods)         | `app/Enums`                                      |
| `final readonly class`                    | `record` / `readonly struct`                    | `app/ValueObjects/Money.php`                     |
| PHPStan (Larastan), Pint                  | Roslyn analyzers / nullable reference types, `dotnet format` | `phpstan.neon`, `pint.json`         |

A few differences worth knowing:

- **Service container vs. DI.** Laravel's container resolves concrete classes
  automatically by reflection; you only register something when there is a decision to
  make (which implementation of `PaymentGateway`? what secret goes into
  `WebhookSignature`?). In ASP.NET Core everything is registered, with an explicit
  lifetime. Laravel's default is "transient"; `singleton()` is the opt-in.
- **Eloquent vs. EF Core.** Eloquent is Active Record: the model saves itself
  (`$invoice->save()`), there is no `DbContext` and no change tracker that flushes
  everything in `SaveChanges()`. Transactions are therefore explicit
  (`DB::transaction(...)`), and so is locking (`lockForUpdate()`), which is easy
  to reason about for billing code. Lazy loading is on by default; this project turns
  it into an exception outside production to catch N+1 queries.
- **Queues vs. hosted services.** PHP has no long-running application process: each
  request starts from zero. Background work is not a thread inside the web app but a
  separate worker process (`php artisan queue:work`) that pulls serialized jobs from
  Redis. It is closer to Hangfire or a message consumer than to `BackgroundService`.
- **Form Requests vs. model validation.** A Form Request is a class with the rules for
  one endpoint. It is resolved before the controller method runs, so the controller only
  ever sees valid input, similar to `[ApiController]` returning 400 automatically.
- **Types.** PHP is typed at run time, not compile time. `declare(strict_types=1)` in
  every file, typed properties, enums and PHPStan at level 8 together give most of what
  the C# compiler gives.

## Tests and code quality

With the stack running:

```bash
docker compose exec app composer test       # PHPUnit (unit + feature, against PostgreSQL)
docker compose exec app composer lint       # Laravel Pint, check only
docker compose exec app composer analyse    # PHPStan / Larastan, level 8
```

GitHub Actions runs the same three on every pull request (`.github/workflows/ci.yml`).

What the tests cover:

| Area                    | Test                                                 |
|-------------------------|------------------------------------------------------|
| Billing-run idempotency | `tests/Feature/BillingRunTest.php`                   |
| Proration maths         | `tests/Unit/ProrationCalculatorTest.php`, `tests/Feature/PlanChangeTest.php` |
| Each dunning step       | `tests/Feature/DunningTest.php`                      |
| Webhook signature, duplicates, out-of-order events | `tests/Feature/WebhookTest.php`, `tests/Unit/WebhookSignatureTest.php` |
| Illegal state transitions | `tests/Unit/StateTransitionTest.php`, `tests/Feature/SubscriptionStateMachineTest.php` |
| Cross-club access denied | `tests/Feature/Api/CrossClubAccessTest.php`         |
| Money                   | `tests/Unit/MoneyTest.php`                           |

## What is left out

Deliberately, to keep the project readable:

- **A real payment provider.** Only `FakeGateway` exists. It does not send webhooks by
  itself; the tests post signed events to the endpoint.
- **Refunds and credit notes.** A payment that arrives for a voided invoice is logged, not refunded.
- **Users and roles.** A token belongs to a club; there are no staff accounts or scopes within a club.
- **Emails, PDFs** and other invoice delivery.
- **Time zones.** Billing dates are UTC dates. A real product would bill on the club's local date.
- **Billing anchor day.** A subscription that starts on 31 January renews on 28 February
  and then stays on the 28th.
- **Catching up.** If the billing run did not run for more than one whole period, each
  run invoices one missed period, not all of them at once.
- **Currency conversion** and plan changes between currencies.


### A note on Laravel 11

Laravel 11 no longer receives security fixes, and Composer now refuses to install it
because of published advisories. The project is pinned to Laravel 11 on purpose, so
`composer.json` tells Composer to ignore advisories for `laravel/framework` only
(`config.policy.advisories.ignore`). For a real deployment the first task would be the
upgrade to a supported Laravel release.
