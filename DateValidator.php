<?php
declare(strict_types=1);

/**
 * DateValidator
 * -------------
 * Centralized, server-driven date validation for PERSYS.
 *
 * - Always derives current date/year dynamically from the PHP server clock
 *   in `Asia/Manila` timezone (zero hardcoded current/rolling years).
 * - Strictly validates YYYY-MM-DD (4-digit year) and real calendar dates via
 *   DateTimeImmutable::createFromFormat('!Y-m-d', ...) + getLastErrors().
 * - Enforces global sanity bounds (1950-01-01 .. (serverYear + 5)-12-31)
 *   plus reusable rule presets:
 *     - appointment      : (serverYear - 65)-01-01 .. serverToday
 *     - appointment_edit : 1950-01-01 .. serverToday (historical/archived safety)
 *     - dob              : (serverYear - 100)-01-01 .. (serverYear - 18)-MM-DD
 *     - leave            : (serverYear - 1)-01-01 .. (serverYear + 2)-12-31
 *     - past_event       : (serverYear - 65)-01-01 .. serverToday
 *     - filter           : 1950-01-01 .. (serverYear + 2)-12-31
 *     - holiday          : 1950-01-01 .. (serverYear + 5)-12-31
 */
final class DateValidator
{
    public const TIMEZONE = 'Asia/Manila';
    public const GLOBAL_MIN_DATE = '1950-01-01';
    public const GLOBAL_MAX_FUTURE_YEARS = 5;

    public const RULE_APPOINTMENT      = 'appointment';
    public const RULE_APPOINTMENT_EDIT = 'appointment_edit';
    public const RULE_DOB              = 'dob';
    public const RULE_LEAVE            = 'leave';
    public const RULE_PAST_EVENT       = 'past_event';
    public const RULE_FILTER           = 'filter';
    public const RULE_HOLIDAY          = 'holiday';

    public static function serverNow(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone(self::TIMEZONE));
    }

    public static function serverToday(): string
    {
        return self::serverNow()->format('Y-m-d');
    }

    public static function serverYear(): int
    {
        return (int) self::serverNow()->format('Y');
    }

    /**
     * Return server clock metadata for frontend bootstrap / server-date endpoint.
     *
     * @return array{server_date: string, server_year: int, timezone: string, global_min: string, global_max: string}
     */
    public static function getServerDateInfo(): array
    {
        $now = self::serverNow();
        $year = (int) $now->format('Y');

        return [
            'server_date' => $now->format('Y-m-d'),
            'server_year' => $year,
            'timezone'    => self::TIMEZONE,
            'global_min'  => self::GLOBAL_MIN_DATE,
            'global_max'  => ($year + self::GLOBAL_MAX_FUTURE_YEARS) . '-12-31',
        ];
    }

    /**
     * Compute dynamic [min, max] bounds (YYYY-MM-DD) for a rule preset using the server clock.
     *
     * @return array{min: string, max: string}
     */
    public static function getBounds(string $rule, ?DateTimeImmutable $now = null): array
    {
        $now = $now ?? self::serverNow();
        $today = $now->format('Y-m-d');
        $year = (int) $now->format('Y');
        $globalMin = self::GLOBAL_MIN_DATE;
        $globalMax = ($year + self::GLOBAL_MAX_FUTURE_YEARS) . '-12-31';

        switch ($rule) {
            case self::RULE_APPOINTMENT:
                $minYear = max(1950, $year - 65);
                $min = $minYear . '-01-01';
                $max = $today;
                break;

            case self::RULE_APPOINTMENT_EDIT:
                $min = $globalMin;
                $max = $today;
                break;

            case self::RULE_DOB:
                $minYear = max(1950, $year - 100);
                $min = $minYear . '-01-01';
                $max = $now->modify('-18 years')->format('Y-m-d');
                break;

            case self::RULE_LEAVE:
                $min = ($year - 1) . '-01-01';
                $max = ($year + 2) . '-12-31';
                break;

            case self::RULE_PAST_EVENT:
                $minYear = max(1950, $year - 65);
                $min = $minYear . '-01-01';
                $max = $today;
                break;

            case self::RULE_FILTER:
                $min = $globalMin;
                $max = ($year + 2) . '-12-31';
                break;

            case self::RULE_HOLIDAY:
            default:
                $min = $globalMin;
                $max = $globalMax;
                break;
        }

        // Enforce global guardrails on every preset
        if ($min < $globalMin) {
            $min = $globalMin;
        }
        if ($max > $globalMax) {
            $max = $globalMax;
        }

        return ['min' => $min, 'max' => $max];
    }

    /**
     * Strictly parse a YYYY-MM-DD string into DateTimeImmutable (rejects e.g. 2026-02-30, 100-01-01, 20260-01-01).
     */
    public static function parseStrictDate(string $value): ?DateTimeImmutable
    {
        $trimmed = trim($value);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed)) {
            return null;
        }

        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $trimmed, new DateTimeZone(self::TIMEZONE));
        $errors = DateTimeImmutable::getLastErrors();
        if (
            $dt === false ||
            (is_array($errors) && (($errors['warning_count'] ?? 0) > 0 || ($errors['error_count'] ?? 0) > 0)) ||
            $dt->format('Y-m-d') !== $trimmed
        ) {
            return null;
        }

        return $dt;
    }

    /**
     * Validate a single date value against global guardrails and a rule preset.
     *
     * Options:
     *   - required (bool, default true)
     *   - label (string, default 'Date')
     *   - dob (string|null, optional YYYY-MM-DD for appointment >= dob + 18 years check)
     *   - unchanged_from (string|null, optional existing YYYY-MM-DD on edit; if unchanged, skips rolling min)
     *
     * @param array<string, mixed> $options
     * @return array{valid: bool, value: ?string, error: ?string}
     */
    public static function validate(?string $rawDate, string $rule = self::RULE_FILTER, array $options = []): array
    {
        $required = array_key_exists('required', $options) ? (bool) $options['required'] : true;
        $label = (string) ($options['label'] ?? 'Date');
        $dobRaw = isset($options['dob']) ? trim((string) $options['dob']) : '';
        $unchangedFrom = isset($options['unchanged_from']) ? trim((string) $options['unchanged_from']) : '';

        $trimmed = trim((string) ($rawDate ?? ''));
        if ($trimmed === '') {
            if ($required) {
                return [
                    'valid' => false,
                    'value' => null,
                    'error' => "{$label} is required.",
                ];
            }
            return [
                'valid' => true,
                'value' => null,
                'error' => null,
            ];
        }

        $parsed = self::parseStrictDate($trimmed);
        if ($parsed === null) {
            return [
                'valid' => false,
                'value' => null,
                'error' => "{$label} must be a valid calendar date in YYYY-MM-DD format.",
            ];
        }

        $now = self::serverNow();
        $year = (int) $now->format('Y');
        $globalMin = self::GLOBAL_MIN_DATE;
        $globalMax = ($year + self::GLOBAL_MAX_FUTURE_YEARS) . '-12-31';

        if ($trimmed < $globalMin || $trimmed > $globalMax) {
            return [
                'valid' => false,
                'value' => null,
                'error' => "{$label} must be between {$globalMin} and {$globalMax}.",
            ];
        }

        $effectiveRule = $rule;
        if (
            $rule === self::RULE_APPOINTMENT &&
            $unchangedFrom !== '' &&
            $trimmed === $unchangedFrom
        ) {
            $effectiveRule = self::RULE_APPOINTMENT_EDIT;
        }

        $bounds = self::getBounds($effectiveRule, $now);

        if ($trimmed < $bounds['min']) {
            return [
                'valid' => false,
                'value' => null,
                'error' => "{$label} cannot be earlier than {$bounds['min']}.",
            ];
        }

        if ($trimmed > $bounds['max']) {
            $maxHint = ($effectiveRule === self::RULE_APPOINTMENT || $effectiveRule === self::RULE_APPOINTMENT_EDIT || $effectiveRule === self::RULE_PAST_EVENT)
                ? "cannot be in the future (latest allowed: {$bounds['max']})."
                : "cannot be later than {$bounds['max']}.";
            return [
                'valid' => false,
                'value' => null,
                'error' => "{$label} {$maxHint}",
            ];
        }

        // Cross-field check: appointment >= dob + 18 years
        if (
            ($rule === self::RULE_APPOINTMENT || $rule === self::RULE_APPOINTMENT_EDIT) &&
            $dobRaw !== ''
        ) {
            $dobParsed = self::parseStrictDate($dobRaw);
            if ($dobParsed !== null) {
                $minAppointmentFromDob = $dobParsed->modify('+18 years')->format('Y-m-d');
                if ($trimmed < $minAppointmentFromDob) {
                    return [
                        'valid' => false,
                        'value' => null,
                        'error' => "{$label} must be at least 18 years after Date of Birth ({$minAppointmentFromDob} or later).",
                    ];
                }
            }
        }

        return [
            'valid' => true,
            'value' => $trimmed,
            'error' => null,
        ];
    }

    /**
     * Validate a start/end date pair (enforces end >= start when both are present).
     *
     * @param array<string, mixed> $options
     * @return array{valid: bool, start: ?string, end: ?string, error: ?string}
     */
    public static function validateRange(
        ?string $startRaw,
        ?string $endRaw,
        string $rule = self::RULE_FILTER,
        array $options = []
    ): array {
        $startRequired = array_key_exists('start_required', $options) ? (bool) $options['start_required'] : true;
        $endRequired   = array_key_exists('end_required', $options) ? (bool) $options['end_required'] : true;
        $startLabel    = (string) ($options['start_label'] ?? 'Start date');
        $endLabel      = (string) ($options['end_label'] ?? 'End date');

        $startRes = self::validate($startRaw, $rule, [
            'required'       => $startRequired,
            'label'          => $startLabel,
            'dob'            => $options['dob'] ?? null,
            'unchanged_from' => $options['start_unchanged_from'] ?? null,
        ]);
        if (!$startRes['valid']) {
            return [
                'valid' => false,
                'start' => null,
                'end'   => null,
                'error' => $startRes['error'],
            ];
        }

        $endRes = self::validate($endRaw, $rule, [
            'required'       => $endRequired,
            'label'          => $endLabel,
            'dob'            => $options['dob'] ?? null,
            'unchanged_from' => $options['end_unchanged_from'] ?? null,
        ]);
        if (!$endRes['valid']) {
            return [
                'valid' => false,
                'start' => $startRes['value'],
                'end'   => null,
                'error' => $endRes['error'],
            ];
        }

        if ($startRes['value'] !== null && $endRes['value'] !== null && $endRes['value'] < $startRes['value']) {
            return [
                'valid' => false,
                'start' => $startRes['value'],
                'end'   => $endRes['value'],
                'error' => "{$endLabel} cannot be earlier than {$startLabel}.",
            ];
        }

        return [
            'valid' => true,
            'start' => $startRes['value'],
            'end'   => $endRes['value'],
            'error' => null,
        ];
    }
}
