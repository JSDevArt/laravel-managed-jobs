# Changelog

All notable changes to `laravel-managed-jobs` are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [3.4.0] - Unreleased

### Changed

- **`ShouldBeUniqueUntilProcessing` behaves as in Laravel.** A job implementing
  it is unique only while it waits on the queue: a `PENDING` record of the same
  class and unique id still blocks a new dispatch (and is returned), but a
  `RUNNING` one no longer does, so the dispatch creates and queues a new record
  while the running one carries on. A job can now queue its own next run from
  `handle()`. Jobs implementing only `ShouldBeUnique` still get the `PENDING`
  or `RUNNING` record back, as before.
- **Live unique records expire after `uniqueFor`.** When the job defines
  `uniqueFor` (property or method), a `PENDING` or `RUNNING` record created more
  than `uniqueFor` seconds before a new dispatch no longer blocks it: a new
  record is created and queued and the old one is left unchanged. Without
  `uniqueFor` (or with `0`) a live record never expires, as before. A
  soft-deleted record that is still `PENDING` or `RUNNING` keeps blocking, and
  expires the same way.

### Fixed

- **A job the queue could not receive no longer leaves a `PENDING` record
  behind.** When the queue connection throws while the job is being queued
  (after its record was stored), the record becomes `FAILED` with the reason
  `The job could not be queued: <error>` and `finished_at`, and
  `JobRunner::dispatch()` rethrows the exception. For unique jobs the unique id
  is free again, so the next dispatch creates and queues a new record. No
  `JobFailed` event is fired for it. Only a record that is still `PENDING` is
  marked: a job that already ran and failed on the `sync` connection keeps its
  own reason. If storing the `FAILED` status fails too,
  the queue's exception is still rethrown and the record stays `PENDING`.

### Upgrading

No migration and no code changes are required. Review your
`ShouldBeUniqueUntilProcessing` jobs: a dispatch while one of them is running now
queues a new run instead of returning the running record. If a unique job
defines `uniqueFor`, a record older than that no longer blocks new dispatches.

## [3.3.0] - Unreleased

### Added

- **Pruning of old records.** `ManagedJob` uses Laravel's `Prunable` trait:
  with `managed-jobs.pruning.enabled`, `model:prune` permanently deletes
  records in a final status (completed, failed, stopped) whose `finished_at`
  is more than `pruning.days` (default 30) days old, together with their
  `managed_job_files` rows and the files still on the disk. Pending and
  running records are never pruned. Pruning is off by default.
- When pruning is enabled, the service provider schedules a daily
  `model:prune --model=ManagedJob` run at `pruning.schedule_at` (default
  `03:00`) with the same overlap, single-server and background options as the
  file expiry task. Set `pruning.schedule` to `false` to run it yourself.
- README guide "Retries, failures and deploys": attempts and backoff,
  `retryUntil()`, `$this->fail()`, checkpoints, dead workers and `retry_after`,
  graceful deploys with Horizon, manual retries with `queue:retry` / Horizon,
  and scheduling managed jobs. Every example runs in the test suite.

### Changed

- `ManagedJobFile::deleteStoredFile()` now holds the physical file deletion
  shared by `managed-jobs:expire-files` and pruning.

## [3.2.0] - 2026-11-29

### Added

- **Job middleware that keeps the lifecycle tracking.** Declare queue middleware
  (`WithoutOverlapping`, `RateLimited`, ...) in the new `BaseJob::jobMiddleware()`
  method; the package appends it after its own lifecycle middleware, which wraps
  it. Middleware added at dispatch time with `through()` also runs with tracking.
- **Real status between attempts.** While the queue holds a job for another
  attempt, its record is `PENDING` instead of staying `RUNNING`: after an
  exception with attempts left, or when a middleware releases it back onto the
  queue. Picking it up again moves it to `RUNNING`. Retries exhausted still end
  in `FAILED` with `JobFailed`.
- `managed_jobs.attempts`: how many times a worker has picked the job up (the
  value of Laravel's `attempts()`), `0` until the first pickup. Added by a new
  migration; existing records get `0`.
- `JobRequeued` event (`job.requeued`), fired each time a job goes back to wait,
  with the record and a `JobRequeueReason` (`exception` or `middleware`). It
  broadcasts on the same channels as the other lifecycle events.

### Changed

- A class that overrides `middleware()` without the package's middleware is no
  longer silently untracked: its first run fails the job for good (`FAILED`, no
  retries) with a message pointing to `jobMiddleware()`.
- A job whose record is `STOPPED` when a worker picks it up (for example, stopped
  while waiting for a retry) no longer runs `handle()`: the record stays
  `STOPPED` and gets its `finished_at`. A `STOPPED` record never goes back to
  `PENDING`, and it no longer turns `FAILED` (nor fires `JobFailed`) when
  Laravel fails the job afterwards, for example because its attempts ran out.

### Upgrading

Run `php artisan migrate` to add the `attempts` column (the migration honours
`managed-jobs.table_prefix`) before restarting your workers on 3.2. Deploy the
new version to your workers before (or together with) the code that dispatches
jobs: jobs dispatched by 3.2 carry a middleware class that older workers do not
have. For the same reason, drain the jobs dispatched by 3.2 before rolling
workers back to an earlier version.

## [3.1.0] - 2026-11-29

### Added

- **Ownerless jobs.** The `owner` argument of `JobRunner::dispatch()` is now
  optional. A job dispatched without an owner is stored with `owner_type` and
  `owner_id` set to `null` and runs exactly like an owned one (lifecycle,
  progress, checkpoints, files, events). The default channel resolver returns no
  channel for it, and `ManagedJob::ownedBy()` never returns it.
- **`ShouldBeUnique` support.** Dispatching a job that implements
  `ShouldBeUnique` while a record of the same class and unique id is `PENDING`
  or `RUNNING` returns that record unchanged instead of creating a new one that
  would never run. Once the record reaches a final status, the next dispatch
  creates a new record and queues it; a unique lock left behind by the previous
  run no longer blocks it. Concurrent dispatches of the same unique job are
  serialized with a short cache lock, so they all return the same record and
  queue a single job.
- `JobRunner::dispatch()` throws `InvalidArgumentException` for an owner model
  that has not been saved, instead of storing a record with an owner type and no
  owner id.
- New migration making `managed_jobs.owner_type` and `owner_id` nullable and
  adding a nullable `unique_key` column (a hash of the unique id) with an index
  on (`type`, `unique_key`).
  Rolling it back fails with an explicit error, and changes nothing, while
  ownerless records exist.

### Upgrading

Run `php artisan migrate` before (or together with) deploying 3.1.0: dispatching
a `ShouldBeUnique` job needs the new `unique_key` column. No code changes are
required; jobs that do not implement `ShouldBeUnique` behave as in 3.0.0.

Unique jobs queued by 3.0.0 have no `unique_key`, so 3.1.0 does not see them as
pending or running. Let the queue drain those jobs before deploying, or a new
dispatch of the same job may run alongside one of them.

## [3.0.0] - 2026-11-29

### Changed (breaking)

- **New namespace.** Every class moves from `YourVendor\ManagedJobs` to
  `JSDevArt\LaravelManagedJobs`, including the auto-discovered
  `ManagedJobsServiceProvider` and the default `broadcasting.resolver` class in
  `config/managed-jobs.php`. No alias for the old namespace is provided, so jobs
  queued with v2 cannot be processed by v3 workers: drain the queue before
  deploying. The package behaviour (statuses, events, columns and commands) is
  unchanged.

### Removed

- **Laravel 11 support.** Laravel 11 no longer receives security fixes, so v3
  requires Laravel 12 or 13 (`illuminate/*` `^12.0|^13.0`). Apps that stay on
  Laravel 11 should keep using v2.x.

### Added

- Test suite that runs managed jobs through Laravel's `database` queue driver and
  a real queue worker, covering the lifecycle, failures and retries, external
  stops, progress, checkpoints, file registration and expiry, and transactional
  dispatch.
- GitHub Actions workflow running the suite on every push to `master` and every
  pull request, on each supported Laravel / PHP combination plus a lowest
  dependencies run.

### Upgrading

See [UPGRADE.md](UPGRADE.md#v2--v3).

## [2.0.0] - 2026-07-22

### Changed (breaking)

- **Polymorphic job owner.** `managed_jobs.owner_user_id`, `owner_tenant_id` and
  `triggered_by_user_id` are replaced by `owner_type` + `owner_id` and
  `triggered_by_type` + `triggered_by_id`. Any Eloquent model can now own a job —
  the package no longer assumes a user/tenant shape.
- **`JobRunner::dispatch()`** accepts any `Illuminate\Database\Eloquent\Model` as
  `$owner` / `$triggeredBy` instead of a `JobOwner`. Existing calls that pass a
  model (`owner: $request->user()`) keep working unchanged.
- **Broadcast channel names** include the owner type by default:
  `jobs.{ownerType}.{ownerId}` (e.g. `jobs.user.5`) instead of `jobs.{id}`.
  Update Echo subscriptions and `routes/channels.php`, or set
  `broadcasting.include_owner_type` to `false` to keep flat `jobs.{id}` names
  (safe only with a single owner type).
- Config keys `user_model` and `user_primary_key` removed — the owner is resolved
  polymorphically. A published config that still contains them is unaffected
  (unknown keys are ignored).

### Added

- `JobChannelResolver` contract and `DefaultJobChannelResolver`: broadcast channel
  policy is now pluggable via `broadcasting.resolver`, so apps can broadcast to
  tenant / team / service channels without patching the package.
- `broadcasting.include_owner_type` config flag.
- `ManagedJob::owner()` / `ManagedJob::triggeredBy()` polymorphic `morphTo` relations.
- `ManagedJob::ownedBy($model)` query scope (replaces the `where('owner_user_id', …)` idiom).
- Testbench-based test suite for the channel resolver.
- Publishable v1 → v2 data migration (`--tag=managed-jobs-upgrades`).

### Fixed

- **Cross-owner broadcast channel collision.** In v1 a `user 7` job and a
  `tenant 7` job both broadcast on `jobs.7`, leaking lifecycle events across
  owners. The owner type is now part of the channel name (`jobs.user.7` vs
  `jobs.tenant.7`), so this no longer happens; register a morph map to guarantee
  a distinct, stable segment per owner type. (Supersedes PR #1.)

### Deprecated

- `JobOwner` is now an empty marker interface with no required methods, kept only
  so v1 `implements JobOwner` declarations keep compiling. Pass the owner model
  directly to `JobRunner::dispatch()`.

### Upgrading

See [UPGRADE.md](UPGRADE.md).

## [1.x]

- Initial releases: job lifecycle tracking, real-time progress broadcasting via
  Laravel Echo, file management with automatic expiry, and per-dispatch queue
  overrides.
