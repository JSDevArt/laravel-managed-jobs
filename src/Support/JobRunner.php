<?php

namespace JSDevArt\LaravelManagedJobs\Support;

use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Bus\PendingDispatch;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use JSDevArt\LaravelManagedJobs\Contracts\JobPayload;
use JSDevArt\LaravelManagedJobs\Enums\JobStatusEnum;
use JSDevArt\LaravelManagedJobs\Jobs\BaseJob;
use JSDevArt\LaravelManagedJobs\Models\ManagedJob;

class JobRunner
{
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
     * @throws InvalidArgumentException if $job does not extend BaseJob.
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

        return DB::transaction(function () use ($instance, $jobExecution, $queue, $connection) {
            $uniqueKey = self::uniqueKey($instance);

            if ($uniqueKey !== null) {
                $live = self::liveRecordFor($jobExecution->type, $uniqueKey);

                if ($live !== null) {
                    return $live;
                }

                $jobExecution->unique_key = $uniqueKey;
            }

            $jobExecution->save();

            DB::afterCommit(fn () => self::enqueue($instance, $queue, $connection));

            return $jobExecution;
        });
    }

    private static function uniqueKey(BaseJob $instance): ?string
    {
        if (! $instance instanceof ShouldBeUnique) {
            return null;
        }

        return (string) (method_exists($instance, 'uniqueId')
            ? $instance->uniqueId()
            : ($instance->uniqueId ?? ''));
    }

    private static function liveRecordFor(string $type, string $uniqueKey): ?ManagedJob
    {
        return ManagedJob::query()
            ->where('type', $type)
            ->where('unique_key', $uniqueKey)
            ->whereIn('status', [JobStatusEnum::PENDING, JobStatusEnum::RUNNING])
            ->oldest('job_id')
            ->first();
    }

    private static function enqueue(BaseJob $instance, ?string $queue, ?string $connection): void
    {
        if ($instance instanceof ShouldBeUnique) {
            (new UniqueLock(app(Cache::class)))->release($instance);
        }

        $pending = new PendingDispatch($instance);

        if ($connection !== null) {
            $pending->onConnection($connection);
        }

        if ($queue !== null) {
            $pending->onQueue($queue);
        }
    }
}
