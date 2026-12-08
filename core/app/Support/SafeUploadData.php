<?php

namespace App\Support;

use App\Models\Domain;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

final class SafeUploadData
{
    public const MODES = ['off', 'observe', 'block'];

    public const METHODS = ['POST', 'PUT', 'PATCH'];

    /** The cell refuses larger request bodies, so no larger upload can be inspected. */
    public const MAXIMUM_BYTES = 8388608;

    private const DEFAULT_DENIED = ['asp', 'aspx', 'bat', 'cgi', 'cmd', 'com', 'dll', 'exe', 'jar', 'jsp', 'msi', 'phar', 'php', 'phtml', 'pl', 'ps1', 'sh', 'vbs'];

    public static function defaults(): array
    {
        return [
            'mode' => 'off', 'endpoints' => [], 'max_files' => 10, 'max_file_bytes' => self::MAXIMUM_BYTES, 'max_total_bytes' => self::MAXIMUM_BYTES,
            'denied_extensions' => self::DEFAULT_DENIED, 'allowed_extensions' => [], 'deny_executables' => true,
        ];
    }

    /** Validates the whole settings object and returns it in the stored shape. */
    public static function validate(array $input): array
    {
        $extension = ['string', 'regex:/^[a-z0-9]{1,16}$/'];
        $data = Validator::make($input, [
            'mode' => ['required', Rule::in(self::MODES)],
            'endpoints' => ['array', 'max:10', 'required_unless:mode,off'],
            'endpoints.*' => ['array:path_prefix,methods,raw'],
            // The same normalized prefix the managed WAF accepts, so the cell's comparison is exact.
            'endpoints.*.path_prefix' => ['required', 'string', 'max:200', 'regex:#^/([A-Za-z0-9._~-]+(/[A-Za-z0-9._~-]+)*/?)?$#', 'not_regex:#(^|/)\.\.?(/|$)#'],
            'endpoints.*.methods' => ['required', 'array', 'min:1', 'max:3'],
            'endpoints.*.methods.*' => ['string', Rule::in(self::METHODS)],
            'endpoints.*.raw' => ['boolean'],
            'max_files' => ['integer', 'between:1,50'],
            'max_file_bytes' => ['integer', 'between:1,'.self::MAXIMUM_BYTES],
            'max_total_bytes' => ['integer', 'between:1,'.self::MAXIMUM_BYTES],
            'denied_extensions' => ['array', 'max:100'], 'denied_extensions.*' => $extension,
            'allowed_extensions' => ['array', 'max:100'], 'allowed_extensions.*' => $extension,
            'deny_executables' => ['boolean'],
        ])->validate();
        $settings = [...self::defaults(), ...$data];
        $sorted = function (array $values): array {
            $values = array_values(array_unique($values));
            sort($values);

            return $values;
        };

        return [
            'mode' => $settings['mode'],
            'endpoints' => array_values(array_map(fn (array $endpoint): array => [
                'path_prefix' => $endpoint['path_prefix'], 'methods' => $sorted($endpoint['methods']), 'raw' => (bool) ($endpoint['raw'] ?? false),
            ], $settings['endpoints'])),
            'max_files' => (int) $settings['max_files'],
            'max_file_bytes' => (int) $settings['max_file_bytes'],
            'max_total_bytes' => (int) $settings['max_total_bytes'],
            'denied_extensions' => $sorted($settings['denied_extensions']),
            'allowed_extensions' => $sorted($settings['allowed_extensions']),
            'deny_executables' => (bool) $settings['deny_executables'],
        ];
    }

    public static function forDomain(Domain $domain): array
    {
        return [...self::defaults(), ...($domain->safe_upload ?? [])];
    }

    public static function enabled(Domain $domain): bool
    {
        return ($domain->safe_upload['mode'] ?? 'off') !== 'off';
    }
}
