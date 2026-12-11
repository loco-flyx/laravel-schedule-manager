<?php

namespace Studio\Totem\Providers;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;
use Studio\Totem\Events\Executed;
use Studio\Totem\Events\Executing;
use Studio\Totem\Exceptions\InvalidTaskFrequency;
use Studio\Totem\Totem;

class ConsoleServiceProvider extends ServiceProvider
{
    /**
     * Register any services.
     *
     * @return void
     */
    public function boot()
    {
        $this->app->resolving(Schedule::class, function ($schedule) {
            if (Totem::isEnabled()) {
                $this->schedule($schedule);
            }
        });
    }

    /**
     * Prepare schedule from tasks.
     *
     * @param  Schedule  $schedule
     */
    public function schedule(Schedule $schedule)
    {
        $tasks = app('totem.tasks')->findAllActive();

        $tasks->each(function ($task) use ($schedule) {
            // One misconfigured task must not stop the others, nor every artisan process that builds the schedule.
            try {
                $expression = $task->getCronExpression();
            } catch (InvalidTaskFrequency $e) {
                report($e);

                return;
            }

            $event = $schedule->command($task->command, $task->compileParameters(true));

            $event->cron($expression)
                ->name($task->description)
                ->timezone($task->timezone)
                ->before(function () use ($task, $event) {
                    $task->last_start_at = microtime(true);
                    Executing::dispatch($task);
                })
                ->thenWithOutput(function ($output) use ($event, $task) {
                    Executed::dispatch($task, $task->last_start_at ?? microtime(true), $output);
                    unset($task->last_start_at);
                });
            if ($task->dont_overlap) {
                $event->withoutOverlapping($task->meta['overlap_expires_at'] ?? 1440);
            }
            if ($task->run_in_maintenance) {
                $event->evenInMaintenanceMode();
            }
            if ($task->run_on_one_server && in_array(config('cache.default'), ['memcached', 'redis', 'database', 'dynamodb'])) {
                $event->onOneServer();
            }
            if ($task->run_in_background) {
                $event->runInBackground();
            }
        });
    }
}
