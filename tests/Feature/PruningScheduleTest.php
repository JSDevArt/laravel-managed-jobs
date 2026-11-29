<?php

namespace JSDevArt\LaravelManagedJobs\Tests\Feature;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use JSDevArt\LaravelManagedJobs\Enums\JobStatusEnum;
use JSDevArt\LaravelManagedJobs\Models\ManagedJob;
use JSDevArt\LaravelManagedJobs\Tests\Fixtures\TestOwner;
use JSDevArt\LaravelManagedJobs\Tests\QueueTestCase;
use Orchestra\Testbench\Attributes\DefineEnvironment;

class PruningScheduleTest extends QueueTestCase
{
    #[DefineEnvironment('enablePruning')]
    public function test_enabled_pruning_is_scheduled_daily_at_three_by_default(): void
    {
        $event = $this->pruneEvent();

        $this->assertNotNull($event);
        $this->assertSame('0 3 * * *', $event->expression);
        $this->assertStringContainsString(ManagedJob::class, $event->command);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertTrue($event->onOneServer);
    }

    #[DefineEnvironment('enablePruningAtQuarterPastFour')]
    public function test_enabled_pruning_is_scheduled_at_the_configured_time(): void
    {
        $this->assertSame('15 4 * * *', $this->pruneEvent()?->expression);
    }

    public function test_pruning_is_not_scheduled_when_pruning_is_disabled(): void
    {
        $this->assertNull($this->pruneEvent());
        $this->assertNotNull($this->eventFor('managed-jobs:expire-files'));
    }

    #[DefineEnvironment('enablePruningWithoutSchedule')]
    public function test_pruning_without_schedule_is_not_scheduled_and_a_manual_prune_still_cleans(): void
    {
        $owner = TestOwner::create();
        $old   = ManagedJob::create([
            'type'        => 'synthetic',
            'status'      => JobStatusEnum::COMPLETED,
            'payload'     => [],
            'owner_type'  => $owner->getMorphClass(),
            'owner_id'    => $owner->getKey(),
            'finished_at' => now()->subDays(31),
        ]);

        $this->assertNull($this->pruneEvent());

        $this->artisan('model:prune', ['--model' => [ManagedJob::class]])->assertSuccessful();

        $this->assertNull(ManagedJob::withTrashed()->find($old->getKey()));
    }

    protected function enablePruning($app): void
    {
        $app['config']->set('managed-jobs.pruning.enabled', true);
    }

    protected function enablePruningAtQuarterPastFour($app): void
    {
        $this->enablePruning($app);
        $app['config']->set('managed-jobs.pruning.schedule_at', '04:15');
    }

    protected function enablePruningWithoutSchedule($app): void
    {
        $this->enablePruning($app);
        $app['config']->set('managed-jobs.pruning.schedule', false);
    }

    private function pruneEvent(): ?Event
    {
        return $this->eventFor('model:prune');
    }

    private function eventFor(string $command): ?Event
    {
        return collect($this->app->make(Schedule::class)->events())
            ->first(fn (Event $event): bool => str_contains((string) $event->command, $command));
    }
}
