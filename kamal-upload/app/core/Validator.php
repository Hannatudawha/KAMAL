<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Small server-side validator. Rules are strings such as
 * "required|string|min:2|max:100", "required|email", "required|numeric|gt:0|lte:10000",
 * "required|date|after_or_today", "in:a,b,c", "integer|exists:material_types".
 * Returns cleaned values; throws HttpException(422) with per-field messages.
 */
final class Validator
{
    public static function validate(array $data, array $rules): array
    {
        $errors = [];
        $clean  = [];
        foreach ($rules as $field => $ruleString) {
            $rulesList = explode('|', $ruleString);
            $value = $data[$field] ?? null;
            if (is_string($value)) {
                $value = trim($value);
            }
            $present = !($value === null || $value === '');
            $label = ucfirst(str_replace('_', ' ', $field));

            if (in_array('required', $rulesList, true) && !$present) {
                $errors[$field] = "$label is required.";
                continue;
            }
            if (!$present) {
                $clean[$field] = null;
                continue;
            }
            foreach ($rulesList as $rule) {
                [$name, $arg] = array_pad(explode(':', $rule, 2), 2, null);
                $err = self::check($name, $arg, $value, $label);
                if ($err !== null) {
                    $errors[$field] = $err;
                    break;
                }
            }
            if (!isset($errors[$field])) {
                if (in_array('integer', $rulesList, true)) {
                    $value = (int)$value;
                } elseif (in_array('numeric', $rulesList, true)) {
                    $value = round((float)$value, 2);
                }
                $clean[$field] = $value;
            }
        }
        if ($errors) {
            throw HttpException::validation($errors);
        }
        return $clean;
    }

    private static function check(string $name, ?string $arg, $value, string $label): ?string
    {
        switch ($name) {
            case 'required':
                return null;
            case 'string':
                return is_string($value) ? null : "$label must be text.";
            case 'min':
                return mb_strlen((string)$value) >= (int)$arg ? null : "$label must be at least $arg characters.";
            case 'max':
                return mb_strlen((string)$value) <= (int)$arg ? null : "$label must be at most $arg characters.";
            case 'email':
                return filter_var($value, FILTER_VALIDATE_EMAIL) ? null : "$label must be a valid email address.";
            case 'integer':
                return filter_var($value, FILTER_VALIDATE_INT) !== false ? null : "$label must be a whole number.";
            case 'numeric':
                return is_numeric($value) ? null : "$label must be a number.";
            case 'gt':
                return is_numeric($value) && (float)$value > (float)$arg ? null : "$label must be greater than $arg.";
            case 'lte':
                return is_numeric($value) && (float)$value <= (float)$arg ? null : "$label must be at most $arg.";
            case 'in':
                return in_array((string)$value, explode(',', (string)$arg), true) ? null : "$label has an invalid value.";
            case 'date':
                $d = \DateTime::createFromFormat('Y-m-d', (string)$value);
                return ($d && $d->format('Y-m-d') === $value) ? null : "$label must be a date (YYYY-MM-DD).";
            case 'time':
                return preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', (string)$value) ? null : "$label must be a time (HH:MM).";
            case 'after_or_today':
                return (string)$value >= date('Y-m-d') ? null : "$label cannot be in the past.";
            case 'before_days':
                return (string)$value <= date('Y-m-d', strtotime("+$arg days")) ? null : "$label must be within $arg days.";
            case 'password':
                return (mb_strlen((string)$value) >= 8 && preg_match('/[A-Za-z]/', $value) && preg_match('/\d/', $value))
                    ? null : "$label must be at least 8 characters and include a letter and a number.";
            case 'phone':
                return preg_match('/^\+?[0-9 ()-]{7,20}$/', (string)$value) ? null : "$label must be a valid phone number.";
            case 'nohtml':
                return $value === strip_tags((string)$value) ? null : "$label must not contain HTML tags.";
        }
        throw new \LogicException("Unknown validation rule: $name");
    }
}
