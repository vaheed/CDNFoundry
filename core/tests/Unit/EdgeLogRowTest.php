<?php

namespace Tests\Unit;

use App\Support\EdgeLogRow;
use Tests\TestCase;

class EdgeLogRowTest extends TestCase
{
    public function test_an_empty_string_is_not_shown_in_place_of_the_field_behind_it(): void
    {
        $row = ['hostname' => '', 'edge_id' => '0b6c1c4e-1111-4222-8333-444455556666', 'method' => '', 'path' => '/', 'status' => 0, 'event_type' => 'health',
            'origin_error' => 'connect_timeout', 'tls_error' => '', 'security_reason' => ''];

        $this->assertSame('0b6c1c4e-1111-4222-8333-444455556666', EdgeLogRow::title($row));
        $this->assertSame('/', EdgeLogRow::summary($row));
        $this->assertSame('Connect timeout', EdgeLogRow::reason($row));
        $this->assertSame(['label' => 'No response', 'tone' => 'danger'], EdgeLogRow::status($row));
    }

    public function test_an_event_without_a_request_names_its_kind_and_an_unknown_source_is_a_platform_event(): void
    {
        $row = ['hostname' => '', 'edge_id' => '', 'domain_id' => 0, 'method' => '', 'path' => '', 'event_type' => 'deployment', 'status' => 0, 'tls_error' => 'handshake_failed'];

        $this->assertSame('Platform event', EdgeLogRow::title($row));
        $this->assertSame('Deployment', EdgeLogRow::summary($row));
        $this->assertSame('Handshake failed', EdgeLogRow::reason($row));
    }

    public function test_status_tones_follow_the_response_class(): void
    {
        $this->assertSame('danger', EdgeLogRow::status(['status' => 503])['tone']);
        $this->assertSame('warning', EdgeLogRow::status(['status' => 404])['tone']);
        $this->assertSame('success', EdgeLogRow::status(['status' => 200])['tone']);
        $this->assertNull(EdgeLogRow::status([]));
    }

    public function test_an_upload_finding_is_the_reason_and_a_clean_upload_is_not(): void
    {
        $this->assertSame('Upload malware', EdgeLogRow::reason(['upload_verdict' => 'blocked', 'upload_reason' => 'malware', 'security_reason' => 'upload']));
        $this->assertSame('Upload timed out', EdgeLogRow::reason(['upload_verdict' => 'timed_out']));
        $this->assertNull(EdgeLogRow::reason(['upload_verdict' => 'clean']));
    }
}
