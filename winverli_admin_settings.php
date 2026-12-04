<?php
declare(strict_types=1);

function wva_settings_catalog(): array
{
    static $catalog;
    return $catalog ??= json_decode(file_get_contents(__DIR__ . '/winverli_admin_settings.json'), true, 16, JSON_THROW_ON_ERROR);
}

function wva_settings_schema(): string
{
    return hash_file('sha256', __DIR__ . '/winverli_admin_settings.json');
}

function wva_settings(array $input, bool $patch = false): array
{
    $catalog = wva_settings_catalog();
    if ($input === [] || count($input) > count($catalog)) throw new InvalidArgumentException('invalid_settings');
    $result = [];
    foreach ($input as $key => $value) {
        $field = $catalog[$key] ?? null;
        if (!is_array($field) || !is_string($value) || ($patch && !$field['editable'])
            || strlen($value) > 4096 || str_contains($value, "\0")
            || preg_match('/[\x01-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value)
            || @iconv('UTF-8', 'Windows-1250', $value) === false) {
            throw new InvalidArgumentException('invalid_settings');
        }
        $valid = match ($field['type']) {
            'bool' => $value === '0' || $value === '1',
            'int' => preg_match('/\A(?:0|-?[1-9][0-9]*)\z/', $value)
                && (float) $value >= -2147483648 && (float) $value <= 2147483647,
            'uint' => preg_match('/\A(?:0|[1-9][0-9]*)\z/', $value) && (float) $value <= 4294967295,
            'double' => preg_match('/\A-?(?:[0-9]+(?:\.[0-9]*)?|\.[0-9]+)(?:[eE][+-]?[0-9]+)?\z/', $value)
                && is_finite((float) $value),
            'text' => true,
            default => false,
        };
        if (!$valid) throw new InvalidArgumentException('invalid_settings');
        if ($patch && preg_match('/\Amax_users[0-6]?\z/', $key) && ((int) $value < 1 || (int) $value > 6000)) {
            throw new InvalidArgumentException('invalid_settings');
        }
        $result[$key] = $value;
    }
    ksort($result, SORT_STRING);
    if (strlen(json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) > 45000) {
        throw new InvalidArgumentException('settings_too_large');
    }
    return $result;
}
