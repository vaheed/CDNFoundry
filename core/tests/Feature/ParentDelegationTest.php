<?php

namespace Tests\Feature;

use App\Support\NameserverResolver;
use Tests\TestCase;

class ParentDelegationTest extends TestCase
{
    public function test_only_exact_nonrecursive_parent_referrals_are_accepted(): void
    {
        $header = ";; ->>HEADER<<- opcode: QUERY, status: NOERROR, id: 1\n;; flags: qr; QUERY: 1, ANSWER: 0, AUTHORITY: 2;\n";
        $records = "example.com. 300 IN NS a.ns.provider.net.\nexample.com. 300 IN NS b.ns.provider.net.\n";
        $this->assertSame(['a.ns.provider.net', 'b.ns.provider.net'], NameserverResolver::parentRecords($header.$records, 'example.com'));
        $this->assertSame([], NameserverResolver::parentRecords($header.str_replace('example.com.', 'com.', $records), 'example.com'));
        foreach (['aa', 'rd', 'tc'] as $flag) {
            try {
                NameserverResolver::parentRecords(str_replace('flags: qr;', "flags: qr {$flag};", $header).$records, 'example.com');
                $this->fail("Accepted invalid parent response: {$flag}");
            } catch (\RuntimeException) {
            }
        }
    }

    public function test_a_name_the_parent_has_not_delegated_has_no_current_delegation_for_allocation_only(): void
    {
        $authoritativeNxdomain = ";; ->>HEADER<<- opcode: QUERY, status: NXDOMAIN, id: 1\n;; flags: qr aa; QUERY: 1, ANSWER: 0, AUTHORITY: 1;\n"
            ."example.com. 300 IN SOA ns1.example.com. hostmaster.example.com. 1 7200 900 1209600 86400\n";
        $this->assertTrue(NameserverResolver::authoritativeWithoutDelegation($authoritativeNxdomain, 'new.example.com'));

        $resolver = new class($authoritativeNxdomain) extends NameserverResolver
        {
            public function __construct(private string $childAnswer) {}

            protected function execute(array $arguments): string
            {
                if ($arguments[0] === 'delv') {
                    [, , $name, , $type] = $arguments;
                    $name = rtrim($name, '.');

                    return match (true) {
                        $type === 'DS' => ";; resolution failed: ncache nxrrset\n",
                        $name === 'example.com' && $type === 'NS' => "; unsigned answer\nexample.com. NS ns1.example.com\n",
                        $name === 'ns1.example.com' && $type === 'A' => "; unsigned answer\nns1.example.com. A 93.184.216.34\n",
                        default => ";; resolution failed: ncache nxdomain\n",
                    };
                }

                return $this->childAnswer;
            }
        };

        // Allocation may choose any pair, because there is no delegation for a new pair to differ from.
        $this->assertSame([], $resolver->delegationOrNone('new.example.com'));
        // Verification keeps refusing it: an undelegated name proves nothing.
        $this->expectException(\RuntimeException::class);
        $resolver->delegation('new.example.com');
    }

    public function test_bogus_dnssec_cannot_be_treated_as_a_successful_empty_response(): void
    {
        $resolver = new class extends NameserverResolver
        {
            protected function execute(array $arguments): string
            {
                return ";; broken trust chain resolving 'com/DS/IN'\n;; resolution failed: broken trust chain\n";
            }
        };
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('DNSSEC validation');
        $resolver->resolve('example.com');
    }
}
