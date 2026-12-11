<?php

namespace Studio\Totem\Tests\Feature;

use Illuminate\Console\Application as ConsoleApplication;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Studio\Totem\Console\Commands\ListSchedule;
use Studio\Totem\Exceptions\InvalidTaskFrequency;
use Studio\Totem\Frequency;
use Studio\Totem\Parameter;
use Studio\Totem\Task;
use Studio\Totem\Tests\TestCase;

class BrokenFrequencyTest extends TestCase
{
    /**
     * A task saved with a frequency that needs a parameter but has none: the row shape left behind
     * when the parameter insert failed after the task and frequency were already committed.
     */
    private function brokenTask(string $interval = 'dailyAt'): Task
    {
        $task = Task::factory()->create(['expression' => null, 'description' => 'Broken task']);

        Frequency::unguarded(fn () => Frequency::query()->insert([
            'task_id' => $task->id,
            'label' => 'Daily at',
            'interval' => $interval,
        ]));

        return $task->fresh();
    }

    public function test_get_cron_expression_throws_a_named_exception_for_a_missing_parameter()
    {
        $task = $this->brokenTask();

        try {
            $task->getCronExpression();
            $this->fail('Expected InvalidTaskFrequency');
        } catch (InvalidTaskFrequency $e) {
            $this->assertStringContainsString('#'.$task->id, $e->getMessage());
            $this->assertStringContainsString('dailyAt', $e->getMessage());
        }

        // A failed build must not leave a half-built expression on the model.
        $this->assertNull($task->expression);
    }

    public function test_get_cron_expression_refuses_an_interval_that_is_not_a_configured_frequency()
    {
        $task = $this->brokenTask('delete');

        $this->expectException(InvalidTaskFrequency::class);

        try {
            $task->getCronExpression();
        } finally {
            $this->assertDatabaseHas('tasks', ['id' => $task->id]);
        }
    }

    public function test_get_cron_expression_still_builds_valid_frequencies()
    {
        $this->signIn();
        $this->post(route('totem.task.create'), [
            'description' => 'Valid task',
            'command' => 'Studio\Totem\Console\Commands\ListSchedule',
            'type' => 'frequency',
            'frequencies' => [[
                'interval' => 'dailyAt',
                'label' => 'Daily at',
                'parameters' => [['name' => 'at', 'value' => '22:30']],
            ]],
        ])->assertSessionHasNoErrors();

        $this->assertSame('30 22 * * *', Task::query()->where('description', 'Valid task')->first()->getCronExpression());
    }

    public function test_schedule_skips_a_broken_task_and_keeps_the_others()
    {
        Task::factory()->create(['expression' => '*/5 * * * *', 'description' => 'Healthy task']);
        $this->brokenTask();

        $reported = [];
        $this->app->instance(ExceptionHandler::class, $handler = $this->mock(ExceptionHandler::class));
        $handler->shouldReceive('report')->andReturnUsing(function ($e) use (&$reported) {
            $reported[] = $e;
        });

        $events = $this->app->make(Schedule::class)->events();

        $this->assertSame(['Healthy task'], array_map(fn ($event) => $event->description, $events));
        $this->assertCount(1, $reported);
        $this->assertInstanceOf(InvalidTaskFrequency::class, $reported[0]);
    }

    public function test_booting_artisan_does_not_build_the_schedule()
    {
        $this->brokenTask();

        // TestCase::setUp already ran artisan, so start from a schedule that has not been built yet.
        $this->app->forgetInstance(Schedule::class);
        $resolved = false;
        $this->app->resolving(Schedule::class, function () use (&$resolved) {
            $resolved = true;
        });

        $artisan = new ConsoleApplication($this->app, $this->app['events'], 'testing');
        $artisan->resolveCommands([ListSchedule::class])->setContainerCommandLoader();

        // Running another command (queue:work, tinker...) only instantiates that command.
        $artisan->find('help');

        $this->assertFalse($resolved, 'schedule:list must be lazy so a broken task cannot crash every artisan command');
    }

    public function test_view_page_of_a_broken_task_renders()
    {
        $this->signIn();
        $task = $this->brokenTask();

        $this->get(route('totem.task.view', ['totemTask' => $task]))
            ->assertStatus(200)
            ->assertSee('Invalid frequency');
    }

    public function test_create_rejects_a_frequency_whose_parameter_is_blank()
    {
        $this->signIn();

        $response = $this->post(route('totem.task.create'), [
            'description' => 'Blank time',
            'command' => 'Studio\Totem\Console\Commands\ListSchedule',
            'type' => 'frequency',
            'frequencies' => [[
                'interval' => 'dailyAt',
                'label' => 'Daily at',
                'parameters' => [['name' => 'at', 'value' => '']],
            ]],
        ]);

        $response->assertSessionHasErrors('frequencies.0.parameters');
        $this->assertDatabaseMissing('tasks', ['description' => 'Blank time']);

        $this->get(route('totem.task.create'))->assertSee('Daily at: &quot;At&quot; is required', false);
    }

    public function test_create_rejects_a_frequency_with_no_parameters_when_some_are_required()
    {
        $this->signIn();

        $response = $this->post(route('totem.task.create'), [
            'description' => 'No params',
            'command' => 'Studio\Totem\Console\Commands\ListSchedule',
            'type' => 'frequency',
            'frequencies' => [['interval' => 'twiceDaily', 'label' => 'Twice Daily']],
        ]);

        $response->assertSessionHasErrors('frequencies.0.parameters');
        $this->assertDatabaseMissing('tasks', ['description' => 'No params']);
    }

    public function test_create_rejects_an_unknown_interval()
    {
        $this->signIn();

        $response = $this->post(route('totem.task.create'), [
            'description' => 'Unknown interval',
            'command' => 'Studio\Totem\Console\Commands\ListSchedule',
            'type' => 'frequency',
            'frequencies' => [['interval' => 'delete', 'label' => 'Oops']],
        ]);

        $response->assertSessionHasErrors('frequencies.0.interval');
        $this->assertDatabaseMissing('tasks', ['description' => 'Unknown interval']);
    }

    public function test_a_failed_parameter_insert_rolls_back_the_task_and_frequency()
    {
        $this->signIn();

        Parameter::saving(function () {
            throw new \RuntimeException('parameter insert failed');
        });

        $this->post(route('totem.task.create'), [
            'description' => 'Rolled back',
            'command' => 'Studio\Totem\Console\Commands\ListSchedule',
            'type' => 'frequency',
            'frequencies' => [[
                'interval' => 'dailyAt',
                'label' => 'Daily at',
                'parameters' => [['name' => 'at', 'value' => '22:30']],
            ]],
        ]);

        $this->assertDatabaseMissing('tasks', ['description' => 'Rolled back']);
        $this->assertSame(0, Frequency::query()->count());
    }

    public function test_an_out_of_range_parameter_is_isolated_like_a_missing_one()
    {
        $this->signIn();
        Task::factory()->create(['expression' => '*/5 * * * *', 'description' => 'Healthy task']);

        // The form only checks that a value is present: hourlyAt(60) builds "60 * * * *" without throwing.
        $this->post(route('totem.task.create'), [
            'description' => 'Minute sixty',
            'command' => 'Studio\Totem\Console\Commands\ListSchedule',
            'type' => 'frequency',
            'frequencies' => [[
                'interval' => 'hourlyAt',
                'label' => 'Hourly at',
                'parameters' => [['name' => 'at', 'value' => '60']],
            ]],
        ])->assertSessionHasNoErrors();
        $task = Task::query()->where('description', 'Minute sixty')->firstOrFail();

        try {
            $task->getCronExpression();
            $this->fail('Expected InvalidTaskFrequency');
        } catch (InvalidTaskFrequency $e) {
            $this->assertStringContainsString('60 * * * *', $e->getMessage());
        }
        $this->assertNull($task->expression);
        $this->assertNull($task->upcoming);

        $this->app->instance(ExceptionHandler::class, $handler = $this->mock(ExceptionHandler::class));
        $handler->shouldReceive('report')->once();
        $events = $this->app->make(Schedule::class)->events();
        $this->assertSame(['Healthy task'], array_map(fn ($event) => $event->description, $events));

        $this->get(route('totem.task.view', ['totemTask' => $task]))
            ->assertStatus(200)
            ->assertSee('Invalid frequency');
    }

    public function test_an_in_range_parameter_still_builds()
    {
        $task = Task::factory()->create(['expression' => null]);
        $frequencyId = Frequency::query()->insertGetId(['task_id' => $task->id, 'label' => 'Hourly at', 'interval' => 'hourlyAt']);
        Parameter::query()->insert(['frequency_id' => $frequencyId, 'name' => 'at', 'value' => '59']);

        $this->assertSame('59 * * * *', $task->fresh()->getCronExpression());
    }

    public function test_a_stored_invalid_expression_is_rejected_inside_the_guard()
    {
        $task = Task::factory()->create(['expression' => '99 * * * *']);

        $this->expectException(InvalidTaskFrequency::class);
        $task->getCronExpression();
    }

    public function test_form_keeps_the_submitted_command_after_a_frequency_error()
    {
        $this->signIn();

        $this->post(route('totem.task.create'), [
            'description' => 'Keeps command',
            'command' => 'Studio\Totem\Console\Commands\ListSchedule',
            'type' => 'frequency',
            'frequencies' => [[
                'interval' => 'dailyAt',
                'label' => 'Daily at',
                'parameters' => [['name' => 'at', 'value' => '']],
            ]],
        ])->assertSessionHasErrors('frequencies.0.parameters');

        $this->get(route('totem.task.create'))
            ->assertSee('command="Studio\Totem\Console\Commands\ListSchedule"', false);
    }
}
