<?php

namespace Tests\Feature;

use App\Rules\PublicHeaderPrefix;
use App\Support\PlatformSettings;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

class ConfigurationCacheTest extends TestCase
{
    /**
     * `php artisan config:cache` writes the whole configuration with var_export and reads it back, so one object or
     * closure anywhere in it makes the command fail. A production container that cannot build its caches serves every
     * request uncached, so this is checked here rather than discovered on a deployed fleet.
     */
    public function test_the_whole_configuration_can_be_written_to_the_configuration_cache(): void
    {
        $unserializable = [];
        foreach (Arr::dot(config()->all()) as $key => $value) {
            if (is_object($value) || is_resource($value)) {
                $unserializable[] = $key.' is a '.get_debug_type($value);

                continue;
            }
            try {
                eval(var_export($value, true).';');
            } catch (\Throwable) {
                $unserializable[] = $key.' cannot be exported';
            }
        }
        $this->assertSame([], $unserializable, 'configuration values that config:cache cannot write');
    }

    public function test_a_rule_named_by_its_class_in_configuration_is_used_as_an_instance(): void
    {
        $field = config('platform.groups.public_headers.fields.prefix');
        $this->assertContains(PublicHeaderPrefix::class, $field['rules']);

        $rules = PlatformSettings::fieldRules($field);
        $this->assertInstanceOf(PublicHeaderPrefix::class, $rules[2]);
        $this->assertSame(['required', 'string'], array_slice($rules, 0, 2));
    }

    public function test_the_rule_named_in_configuration_still_rejects_a_reserved_prefix(): void
    {
        $rules = ['prefix' => PlatformSettings::fieldRules(config('platform.groups.public_headers.fields.prefix'))];
        foreach (['x-', 'cache-', 'no-trailing', 'Edge-'] as $rejected) {
            $this->assertTrue(Validator::make(['prefix' => $rejected], $rules)->fails(), "accepted {$rejected}");
        }
        foreach (['edge-', 'cdnf-'] as $accepted) {
            $this->assertFalse(Validator::make(['prefix' => $accepted], $rules)->fails(), "rejected {$accepted}");
        }
    }
}
