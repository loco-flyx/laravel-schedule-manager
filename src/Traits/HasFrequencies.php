<?php

namespace Studio\Totem\Traits;

use ArgumentCountError;
use Closure;
use Cron\CronExpression;
use Illuminate\Console\Scheduling\ManagesFrequencies;
use Illuminate\Contracts\Filesystem\FileNotFoundException;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Arr;
use InvalidArgumentException;
use Studio\Totem\Exceptions\InvalidTaskFrequency;
use Studio\Totem\Frequency;
use Studio\Totem\Task;
use TypeError;

use function json_decode;
use function request;

trait HasFrequencies
{
    use ManagesFrequencies;

    /**
     * The array of filter callbacks.
     *
     * @var array
     */
    protected array $filters = [];

    /**
     * The array of reject callbacks.
     *
     * @var array
     */
    protected array $rejects = [];

    /**
     * Boot HasFrequencies Trait.
     */
    public static function bootHasFrequencies()
    {
        static::saved(function ($model) {
            $model->afterSave();
        });

        static::deleting(function ($model) {
            $model->beforeDelete();
        });
    }

    /**
     * When task is updated or created, we grab the input. If the type is set to frequency in input we try to either
     * update or create the frequencies included in input else delete the frequency. If the type is not frequency and
     * the task in question has frequencies saved in databased, delete them all.
     */
    public function afterSave()
    {
        $input = $this->processData();

        if (isset($input['type'])) {
            if ($input['type'] == 'frequency') {
                foreach ($this->frequencies as $frequency) {
                    if (! in_array($frequency->interval, collect($input['frequencies'])->pluck('interval')->toArray())) {
                        $frequency->delete();
                    }
                }

                foreach ($input['frequencies'] as $_frequency) {
                    $this->frequencies()->updateOrCreate(Arr::only($_frequency, ['task_id', 'label', 'interval']));
                }
            } else {
                $this->frequencies->each(function ($frequency) {
                    $frequency->delete();
                });
            }
        }
    }

    /**
     * Task Deleted.
     */
    public function beforeDelete()
    {
        $this->frequencies->each(function ($frequency) {
            $frequency->delete();
        });

        $this->results()->delete();
    }

    /**
     * Frequencies Relation.
     *
     * @return HasMany
     */
    public function frequencies(): HasMany
    {
        return $this->hasMany(Frequency::class, 'task_id', 'id')->with('parameters');
    }

    /**
     * Generate a cron expression from frequencies.
     *
     * @return string
     */
    public function getCronExpression(): string
    {
        if ($this->expression) {
            return $this->assertValidExpression($this->expression);
        }

        $allowed = collect(config('totem.frequencies', []))->pluck('interval')->all();

        $this->expression = '* * * * *';

        try {
            foreach ($this->frequencies as $frequency) {
                $interval = (string) $frequency->interval;

                // The interval is a method name called on this model: only configured frequencies may run.
                if (! in_array($interval, $allowed, true)) {
                    throw InvalidTaskFrequency::unknownInterval($this->id, $interval);
                }

                try {
                    $this->{$interval}(...$frequency->parameters->pluck('value')->all());
                } catch (ArgumentCountError|TypeError|InvalidArgumentException $e) {
                    throw InvalidTaskFrequency::badParameters($this->id, $interval, $e);
                }
            }

            return $this->assertValidExpression($this->expression);
        } finally {
            $this->expression = null;
        }
    }

    /**
     * Laravel's frequency helpers accept out-of-range values (hourlyAt(60) gives "60 * * * *") and the
     * scheduler only parses the expression while collecting due events, where one bad task would stop
     * the whole tick. Reject it here, inside the per-task guard.
     */
    private function assertValidExpression(string $expression): string
    {
        if (! CronExpression::isValidExpression($expression)) {
            throw InvalidTaskFrequency::invalidExpression($this->id, $expression);
        }

        return $expression;
    }

    /**
     * The cron expression, or null when the task's frequencies cannot build one.
     */
    public function safeCronExpression(): ?string
    {
        try {
            return $this->getCronExpression();
        } catch (InvalidTaskFrequency) {
            return null;
        }
    }

    /**
     * Determine if the filters pass for the event.
     *
     * @param  Application  $app
     * @return bool
     */
    public function filtersPass(Application $app): bool
    {
        foreach ($this->filters as $callback) {
            if (! $app->call($callback)) {
                return false;
            }
        }

        foreach ($this->rejects as $callback) {
            if ($app->call($callback)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Register a callback to further filter the schedule.
     *
     * @param  Closure  $callback
     * @return $this
     */
    public function when(Closure $callback): static
    {
        $this->filters[] = $callback;

        return $this;
    }

    /**
     * Schedule the event to run between start and end time.
     *
     * @param  string  $startTime
     * @param  string  $endTime
     * @return $this
     */
    public function between($startTime, $endTime): static
    {
        return $this->when($this->inTimeInterval($startTime, $endTime));
    }

    /**
     * Process input data. If its an import action we must find out if the imported json has frequencies or not and
     * prepare data accordingly.
     *
     * @throws FileNotFoundException
     */
    private function processData(): array
    {
        $data = request()->all();

        if (! request()->hasFile('tasks')) {
            return $data;
        }

        $task = collect(json_decode(request()->file('tasks')->get()))
            ->filter(function ($task) {
                return $task->id === $this->id;
            })
            ->first();

        if ($task && ($task->frequencies ?? false)) {
            $data['type'] = 'frequency';
            $data['frequencies'] = collect($task->frequencies)->map(function ($frequency) {
                return (array) $frequency;
            })->toArray();
        }

        return $data;
    }
}
