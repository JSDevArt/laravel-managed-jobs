<?php

namespace JSDevArt\LaravelManagedJobs\Support;

use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use JSDevArt\LaravelManagedJobs\Contracts\JobPayload;
use JSDevArt\LaravelManagedJobs\Enums\JobStatusEnum;
use JSDevArt\LaravelManagedJobs\Jobs\BaseJob;
use JSDevArt\LaravelManagedJobs\Models\ManagedJob;
use Throwable;

class JobRunner
{
    private const UNIQUE_DISPATCH_LOCK_SECONDS = 10;

    /**
     * Dispatch a managed background job.
     *
     * The ManagedJob record is created synchronously inside a transaction.
     * The actual queue dispatch happens after the transaction commits to avoid
     * the worker picking up the job before the DB record is visible.
     *
     * @param  class-string<BaseJob>  $job          Fully qualified class name of the job.
     * @param  JobPayload             $payload      Serializable payload for the job.
     * @param  Model|null             $owner        Optional: any Eloquent model that owns this job execution.
     *                                              null = ownerless job (stored without an owner, never broadcast).
     * @param  Model|null             $triggeredBy  Optional: admin/system model acting on behalf of the owner.
     * @param  string|null            $queue        Override the queue name for this dispatch only.
     *                                              null = use global config('managed-jobs.queue.name').
     * @param  string|null            $connection   Override the queue connection for this dispatch only.
     *                                              null = use global config('managed-jobs.queue.connection').
     *
     * @throws InvalidArgumentException if $job does not extend BaseJob or $owner is not saved.
     */
    public static function dispatch(
        string $job,
        JobPayload $payload,
        ?Model $owner = null,
        ?Model $triggeredBy = null,
        ?string $queue = null,
        ?string $connection = null,
    ): ManagedJob {
        if (! is_subclass_of($job, BaseJob::class)) {
            throw new InvalidArgumentException(
                "The class [{$job}] must extend " . BaseJob::class
            );
        }

        if ($owner !== null && $owner->getKey() === null) {
            throw new InvalidArgumentException('The owner of a managed job must be saved before dispatching it.');
        }

        $jobExecution = new ManagedJob([
            'type'              => $job,
            'status'            => JobStatusEnum::PENDING,
            'payload'           => $payload->toArray(),
            'owner_type'        => $owner?->getMorphClass(),
            'owner_id'          => $owner?->getKey(),
            'triggered_by_type' => $triggeredBy?->getMorphClass(),
            'triggered_by_id'   => $triggeredBy?->getKey(),
        ]);

        $instance = new $job($jobExecution);

        if (! $instance instanceof ShouldBeUnique) {
            return self::store($jobExecution, fn () => self::enqueueOrFail($jobExecution, $queue, $connection));
        }

        return self::dispatchUnique($instance, $queue, $connection);
    }

    private static function uniqueKey(ShouldBeUnique $instance): string
    {
        $uniqueId = method_exists($instance, 'uniqueId')
            ? $instance->uniqueId()
            : ($instance->uniqueId ?? '');

        return hash('xxh128', (string) $uniqueId);
    }

    private static function uniqueDispatchLock(BaseJob&ShouldBeUnique $instance): Lock
    {
        $cache = method_exists($instance, 'uniqueVia')
            ? ($instance->uniqueVia() ?? app(Cache::class))
            : app(Cache::class);

        return $cache->lock(
            'managed-jobs:dispatch:' . $instance::class . ':' . self::uniqueKey($instance),
            self::UNIQUE_DISPATCH_LOCK_SECONDS,
        );
    }

    private static function dispatchUnique(BaseJob&ShouldBeUnique $instance, ?string $queue, ?string $connection): ManagedJob
    {
        $jobExecution             = $instance->jobExecution;
        $jobExecution->unique_key = self::uniqueKey($instance);

        $dispatchLock = self::uniqueDispatchLock($instance);
        $dispatchLock->block(self::UNIQUE_DISPATCH_LOCK_SECONDS + 1);

        $live = self::liveRecordFor($instance);

        if ($live !== null) {
            $dispatchLock->release();

            return $live;
        }

        try {
            return self::store($jobExecution, function () use ($instance, $jobExecution, $queue, $connection, $dispatchLock) {
                try {
                    (new UniqueLock(app(Cache::class)))->release($instance);
                    self::enqueueOrFail($jobExecution, $queue, $connection);
                } finally {
                    $dispatchLock->release();
                }
            });
        } catch (Throwable $e) {
            $dispatchLock->release();

            throw $e;
        }
    }

    private static function store(ManagedJob $jobExecution, callable $afterCommit): ManagedJob
    {
        return DB::transaction(function () use ($jobExecution, $afterCommit) {
            $jobExecution->save();

            DB::afterCommit($afterCommit);

            return $jobExecution;
        });
    }

    private static function liveRecordFor(BaseJob&ShouldBeUnique $instance): ?ManagedJob
    {
        $uniqueFor = self::uniqueFor($instance);

        return ManagedJob::withTrashed()
            ->where('type', $instance::class)
            ->where('unique_key', $instance->jobExecution->unique_key)
            ->whereIn('status', self::blockingStatuses($instance))
            ->when($uniqueFor > 0, fn ($query) => $query->where('created_at', '>=', now()->subSeconds($uniqueFor)))
            ->lockForUpdate()
            ->oldest('job_id')
            ->first();
    }

    private static function blockingStatuses(ShouldBeUnique $instance): array
    {
        if ($instance instanceof ShouldBeUniqueUntilProcessing) {
            return [JobStatusEnum::PENDING];
        }

        return [JobStatusEnum::PENDING, JobStatusEnum::RUNNING];
    }

    private static function uniqueFor(ShouldBeUnique $instance): int
    {
        if (method_exists($instance, 'uniqueFor')) {
            return (int) $instance->uniqueFor();
        }

        return (int) ($instance->uniqueFor ?? 0);
    }

    private static function enqueueOrFail(ManagedJob $jobExecution, ?string $queue, ?string $connection): void
    {
        try {
            self::enqueue($jobExecution, $queue, $connection);
        } catch (Throwable $e) {
            self::markAsNotQueued($jobExecution, $e);

            throw $e;
        }
    }

    private static function markAsNotQueued(ManagedJob $jobExecution, Throwable $queueError): void
    {
        try {
            ManagedJob::withTrashed()
                ->whereKey($jobExecution->getKey())
                ->where('status', JobStatusEnum::PENDING)
                ->update([
                    'status'        => JobStatusEnum::FAILED,
                    'failed_reason' => 'The job could not be queued: ' . $queueError->getMessage(),
                    'finished_at'   => now(),
                ]);
        } catch (Throwable $saveError) {
            report($saveError);
        }
    }

    private static function enqueue(ManagedJob $jobExecution, ?string $queue, ?string $connection): void
    {
        $pending = $jobExecution->type::dispatch($jobExecution);

        if ($connection !== null) {
            $pending->onConnection($connection);
        }

        if ($queue !== null) {
            $pending->onQueue($queue);
        }
    }
}
