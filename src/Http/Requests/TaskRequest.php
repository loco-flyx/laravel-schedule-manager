<?php

namespace Studio\Totem\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class TaskRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     *
     * @return bool
     */
    public function authorize()
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules()
    {
        return [
            'description' => 'required',
            'command' => 'required',
            'expression' => 'nullable|required_if:type,expression|cron_expression',
            'frequencies' => 'required_if:type,frequency|array',
            'notification_email_address' => 'nullable|email',
            'notification_phone_number' => 'nullable|digits_between:11,13',
            'notification_slack_webhook' => 'nullable|url',
            'overlap_expires_at' => 'nullable|numeric|min:1'
        ];
    }

    /**
     * Get custom messages for validator errors.
     *
     * @return array
     */
    public function messages()
    {
        return [
            'description.required' => 'Task description is required',
            'command.required' => 'Please select a command',
            'expression.required_if' => 'Cron Expression is required if task type is expression',
            'frequencies.required_if' => 'At least one frequency is required',
            'frequencies.array' => 'At least one frequency is required',
            'cron_expression' => 'This is not a valid cron expression.',
            'notification_email_address.email' => 'Email address is not valid',
            'notification_phone_number.digits_between' => 'Phone number should be between 11 and 13 digits including country code',
            'notification_slack_webhook.url' => 'Slack Webhook must be a valid url',
            'overlap_expires_at.numeric' => 'Overlap expires at must be a number',
            'overlap_expires_at.min' => 'Overlap expires at must be at least 1 minute',
        ];
    }

    /**
     * Each frequency must be a configured interval with every one of its parameters filled in.
     * The scheduler calls the interval as a method with the stored values, so a missing value
     * makes the cron expression impossible to build.
     *
     * @param  Validator  $validator
     */
    public function withValidator($validator): void
    {
        $validator->after(function (Validator $validator) {
            if ($this->input('type') !== 'frequency' || ! is_array($this->input('frequencies'))) {
                return;
            }

            $definitions = collect(config('totem.frequencies', []))->keyBy('interval');

            foreach ($this->input('frequencies') as $index => $frequency) {
                $interval = is_array($frequency) ? ($frequency['interval'] ?? null) : null;
                $definition = is_string($interval) ? $definitions->get($interval) : null;

                if ($definition === null) {
                    $validator->errors()->add("frequencies.$index.interval", 'Please select a valid frequency');

                    continue;
                }

                $given = collect($frequency['parameters'] ?? [])
                    ->filter(fn ($parameter) => is_array($parameter))
                    ->mapWithKeys(fn ($parameter) => [(string) ($parameter['name'] ?? '') => $parameter['value'] ?? null]);

                foreach ($definition['parameters'] ?: [] as $parameter) {
                    $value = $given->get($parameter['name']);

                    if ($value === null || trim((string) $value) === '') {
                        $validator->errors()->add(
                            "frequencies.$index.parameters",
                            sprintf('%s: "%s" is required', $definition['label'], $parameter['label'])
                        );
                    }
                }
            }
        });
    }

    /**
     * Get data to be validated from the request.
     *
     * @return array
     */
    public function validationData()
    {
        if ($this->input('type') == 'frequency') {
            $this->merge(['expression' => null]);
        }

        return $this->all();
    }
}
