<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Widget;

use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * The relay's own check of a widget report. A report the relay buffers is a promise of a ticket, so nothing the hub would answer 422 may ever be
 * buffered: the rules are those of the hub's `SubmitWidgetReportRequest` (a drift test sends a battery of inputs to both and compares the verdicts).
 *
 * The hub's ingest group does not trim a string (the drift test showed it: a padded `locale` or `contact_email` is a 422 there and a padded description is stored as sent),
 * so neither does the relay; an empty string is read as absent, as there. Only the closed set of fields below survives: anything else the browser sent
 * (a `priority_code`, a `status`, a `reporter_address`, a tenant or client) is dropped, never forwarded.
 */
final class ReportValidator
{
    public const MAX_DESCRIPTION = 5000;

    private const SINGLE_LINE = 'regex:/^[^\x00-\x1F\x7F]*$/u';

    /** @var list<string> */
    public const FIELDS = ['description', 'contact_email', 'route', 'browser', 'release_version', 'client_system_id', 'locale'];

    /** @return array<string, mixed> */
    public static function rules(): array
    {
        return [
            'description' => ['required', 'string', 'max:'.self::MAX_DESCRIPTION, 'regex:/^[^\x00-\x08\x0B\x0C\x0E-\x1F\x7F]*$/u', 'regex:/[^\s\p{Z}\p{Cc}\p{Cf}]/u'],
            'contact_email' => ['nullable', 'string', 'max:255', 'email:rfc', self::SINGLE_LINE],
            'route' => ['nullable', 'string', 'max:255', self::SINGLE_LINE],
            'browser' => ['nullable', 'string', 'max:200', self::SINGLE_LINE],
            'release_version' => ['nullable', 'string', 'max:120', self::SINGLE_LINE],
            'client_system_id' => ['nullable', 'string', 'uuid'],
            'locale' => ['nullable', 'string', 'in:en,ms'],
        ];
    }

    /**
     * @param  array<string, mixed>  $input  the decoded JSON object
     * @return array{body: array<string, string>, errors: list<array{field: string, rule: string}>}
     */
    public static function check(array $input): array
    {
        $data = [];
        foreach (self::FIELDS as $field) {
            $value = $input[$field] ?? null;
            if ($value === '') {
                $value = null;
            }
            if ($value !== null) {
                $data[$field] = $value;
            }
        }
        $validator = Validator::make($data, self::rules());
        if ($validator->fails()) {
            $errors = [];
            foreach ($validator->failed() as $field => $rules) {
                foreach (array_keys($rules) as $rule) {
                    $errors[] = ['field' => (string) $field, 'rule' => Str::snake((string) $rule)];
                }
            }

            return ['body' => [], 'errors' => $errors];
        }

        return ['body' => array_map('strval', $data), 'errors' => []];
    }
}
