<?php

declare(strict_types=1);

namespace Nex\Validation;

use InvalidArgumentException;
use Nex\Validation\Contracts\ValidationResultInterface;
use Nex\Validation\Contracts\ValidatorInterface;

class Validator implements ValidatorInterface
{
    public function validate(array $data, array $rules): ValidationResultInterface
    {
        $errors = [];
        $validated = [];

        foreach ($rules as $field => $fieldRules) {
            $ruleList = $this->parseRuleList($fieldRules);
            $keyExists = array_key_exists($field, $data);
            $value = $keyExists ? $data[$field] : null;

            $isNullable = in_array('nullable', $ruleList, true);
            $isRequired = in_array('required', $ruleList, true);

            // Handle missing, null, empty string, or empty array values
            if ($value === null || $value === '' || $value === []) {
                if ($isRequired) {
                    $errors[$field][] = "The $field field is required.";
                    continue;
                }
                if ($isNullable) {
                    if ($keyExists) {
                        $validated[$field] = null;
                    }
                    continue;
                }
                // Optional field not provided or empty
                continue;
            }

            $fieldPassed = true;

            foreach ($ruleList as $rule) {
                if ($rule === 'nullable' || $rule === 'required' || $rule === '') {
                    continue;
                }

                [$ruleName, $param] = str_contains($rule, ':') ? explode(':', $rule, 2) : [$rule, null];

                $error = $this->validateRule($field, $value, $ruleName, $param, $data, $ruleList);
                if ($error !== null) {
                    $errors[$field][] = $error;
                    $fieldPassed = false;
                }
            }

            if ($fieldPassed) {
                $validated[$field] = $value;
            }
        }

        return new ValidationResult($validated, $errors);
    }

    /**
     * Parse rules string without breaking regex alternation pipes like `regex:/^(a|b)$/|string`.
     *
     * @param string|list<string> $fieldRules
     * @return list<string>
     */
    private function parseRuleList(string|array $fieldRules): array
    {
        if (is_array($fieldRules)) {
            return array_values($fieldRules);
        }

        $rules = [];
        $length = strlen($fieldRules);
        $i = 0;

        while ($i < $length) {
            if (str_starts_with(substr($fieldRules, $i), 'regex:')) {
                $patternStart = $i + 6;
                if ($patternStart < $length) {
                    $delimiter = $fieldRules[$patternStart];
                    $pos = $patternStart + 1;
                    $escaped = false;
                    while ($pos < $length) {
                        $ch = $fieldRules[$pos];
                        if ($escaped) {
                            $escaped = false;
                        } elseif ($ch === '\\') {
                            $escaped = true;
                        } elseif ($ch === $delimiter) {
                            $pos++;
                            // Include trailing regex modifiers (e.g. 'i', 'u', 'm') up to next '|'
                            while ($pos < $length && $fieldRules[$pos] !== '|') {
                                $pos++;
                            }
                            break;
                        }
                        $pos++;
                    }
                    $rules[] = substr($fieldRules, $i, $pos - $i);
                    $i = $pos + 1;
                    continue;
                }
            }

            $nextPipe = strpos($fieldRules, '|', $i);
            if ($nextPipe === false) {
                $rules[] = substr($fieldRules, $i);
                break;
            }

            $rules[] = substr($fieldRules, $i, $nextPipe - $i);
            $i = $nextPipe + 1;
        }

        return $rules;
    }

    /**
     * @param list<string> $ruleList
     */
    private function validateRule(string $field, mixed $value, string $rule, ?string $param, array $allData, array $ruleList): ?string
    {
        return match ($rule) {
            'string' => !is_string($value) ? "The $field field must be a string." : null,
            'integer' => $this->validateInteger($field, $value),
            'numeric' => (is_bool($value) || !is_numeric($value)) ? "The $field field must be a number." : null,
            'boolean' => !in_array($value, [true, false, 0, 1, '0', '1', 'true', 'false'], true) ? "The $field field must be a boolean." : null,
            'email' => (!is_string($value) || filter_var($value, FILTER_VALIDATE_EMAIL) === false) ? "The $field field must be a valid email address." : null,
            'url' => $this->validateUrl($field, $value),
            'min' => $this->validateMin($field, $value, (int) $param, $ruleList),
            'max' => $this->validateMax($field, $value, (int) $param, $ruleList),
            'in' => $this->validateIn($field, $value, explode(',', (string) $param)),
            'confirmed' => ($value !== ($allData[$field . '_confirmation'] ?? null)) ? "The $field confirmation does not match." : null,
            'same' => ($value !== ($allData[$param] ?? null)) ? "The $field and $param must match." : null,
            'regex' => $this->validateRegex($field, $value, (string) $param),
            default => throw new InvalidArgumentException("Unknown validation rule: [{$rule}]."),
        };
    }

    private function validateInteger(string $field, mixed $value): ?string
    {
        if (is_int($value)) {
            return null;
        }

        if (is_string($value) && filter_var($value, FILTER_VALIDATE_INT) !== false) {
            return null;
        }

        return "The $field field must be an integer.";
    }

    private function validateUrl(string $field, mixed $value): ?string
    {
        if (!is_string($value) || filter_var($value, FILTER_VALIDATE_URL) === false) {
            return "The $field field must be a valid URL.";
        }

        $scheme = strtolower((string) parse_url($value, PHP_URL_SCHEME));
        if (!in_array($scheme, ['http', 'https'], true)) {
            return "The $field field must use http or https URL scheme.";
        }

        return null;
    }

    private function validateRegex(string $field, mixed $value, string $pattern): ?string
    {
        if (!is_scalar($value) && !$value instanceof \Stringable) {
            return "The $field format is invalid.";
        }

        $matched = @preg_match($pattern, (string) $value);
        if ($matched === false) {
            throw new InvalidArgumentException("Invalid regex pattern in validation rule for [{$field}]: [{$pattern}].");
        }

        return $matched === 1 ? null : "The $field format is invalid.";
    }

    /**
     * @param list<string> $ruleList
     */
    private function validateMin(string $field, mixed $value, int $min, array $ruleList): ?string
    {
        $isNumericRule = in_array('integer', $ruleList, true) || in_array('numeric', $ruleList, true);
        $isStringRule = in_array('string', $ruleList, true);

        if ($isNumericRule && is_numeric($value) && !is_bool($value)) {
            return $value < $min ? "The $field field must be at least $min." : null;
        }

        if ($isStringRule && is_string($value)) {
            return mb_strlen($value) < $min ? "The $field field must be at least $min characters." : null;
        }

        if (is_array($value)) {
            return count($value) < $min ? "The $field field must have at least $min items." : null;
        }

        if ((is_int($value) || is_float($value) || is_numeric($value)) && !$isStringRule && !is_bool($value)) {
            return $value < $min ? "The $field field must be at least $min." : null;
        }

        if (is_string($value)) {
            return mb_strlen($value) < $min ? "The $field field must be at least $min characters." : null;
        }

        return null;
    }

    /**
     * @param list<string> $ruleList
     */
    private function validateMax(string $field, mixed $value, int $max, array $ruleList): ?string
    {
        $isNumericRule = in_array('integer', $ruleList, true) || in_array('numeric', $ruleList, true);
        $isStringRule = in_array('string', $ruleList, true);

        if ($isNumericRule && is_numeric($value) && !is_bool($value)) {
            return $value > $max ? "The $field field must not be greater than $max." : null;
        }

        if ($isStringRule && is_string($value)) {
            return mb_strlen($value) > $max ? "The $field field must not be greater than $max characters." : null;
        }

        if (is_array($value)) {
            return count($value) > $max ? "The $field field must not have more than $max items." : null;
        }

        if ((is_int($value) || is_float($value) || is_numeric($value)) && !$isStringRule && !is_bool($value)) {
            return $value > $max ? "The $field field must not be greater than $max." : null;
        }

        if (is_string($value)) {
            return mb_strlen($value) > $max ? "The $field field must not be greater than $max characters." : null;
        }

        return null;
    }

    private function validateIn(string $field, mixed $value, array $allowed): ?string
    {
        if (!is_scalar($value) || is_bool($value) || !in_array((string) $value, $allowed, true)) {
            $list = implode(', ', $allowed);
            return "The selected $field is invalid. Allowed values: $list.";
        }
        return null;
    }
}
