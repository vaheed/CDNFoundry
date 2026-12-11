<?php

namespace Tests\Unit;

use App\Support\OpenApiDescriber;
use PHPUnit\Framework\TestCase;

class OpenApiDescriberTest extends TestCase
{
    public function test_rules_become_typed_fields_with_their_bounds(): void
    {
        $schema = (new OpenApiDescriber)->schemaFromRules([
            'name' => ['required', 'string', 'max:100'],
            'ttl' => ['required', 'integer', 'between:30,86400'],
            'mode' => ['nullable', 'in:dns_only,proxied'],
            'email' => ['sometimes', 'email', 'max:255'],
            'enabled' => ['sometimes', 'boolean'],
        ]);

        $this->assertSame('object', $schema['type']);
        $this->assertSame(['name', 'ttl'], $schema['required']);
        $this->assertSame(['type' => 'string', 'maxLength' => 100], $schema['properties']['name']);
        $this->assertSame(['type' => 'integer', 'minimum' => 30, 'maximum' => 86400], $schema['properties']['ttl']);
        $this->assertSame(['enum' => ['dns_only', 'proxied', null], 'type' => ['string', 'null']], $schema['properties']['mode']);
        $this->assertSame(['format' => 'email', 'type' => 'string', 'maxLength' => 255], $schema['properties']['email']);
        $this->assertSame(['type' => 'boolean'], $schema['properties']['enabled']);
    }

    public function test_nested_keys_become_items_and_properties(): void
    {
        $schema = (new OpenApiDescriber)->schemaFromRules([
            'abilities' => ['sometimes', 'array', 'min:1', 'max:4'],
            'abilities.*' => ['string', 'in:read,dns', 'distinct'],
            'origin' => ['required', 'array'],
            'origin.host' => ['required', 'string'],
        ]);

        $abilities = $schema['properties']['abilities'];
        $this->assertSame('array', $abilities['type']);
        $this->assertSame(1, $abilities['minItems']);
        $this->assertTrue($abilities['uniqueItems']);
        $this->assertSame(['enum' => ['read', 'dns'], 'type' => 'string'], $abilities['items']);
        $this->assertSame('object', $schema['properties']['origin']['type']);
        $this->assertSame(['host'], $schema['properties']['origin']['required']);
    }

    public function test_an_unknown_rule_adds_no_claim(): void
    {
        $this->assertSame([], (new OpenApiDescriber)->fieldSchema(['sometimes', 'custom_rule']));
    }
}
