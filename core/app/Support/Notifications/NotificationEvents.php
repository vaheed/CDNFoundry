<?php

namespace App\Support\Notifications;

/** The notification events a channel can subscribe to. Domain events carry a domain; platform events never reach domain users. */
final class NotificationEvents
{
    public const PLATFORM = ['alert.firing' => 'Platform alert'];

    public const DOMAIN = [
        'certificate.issued' => 'Certificate issued',
        'certificate.failed' => 'Certificate issuance failed',
        'certificate.expiring' => 'Certificate expiring',
        'domain.verified' => 'Domain verified',
        'dns.deployment_failed' => 'DNS deployment failed',
        'security.state_changed' => 'Security state changed',
        'incident.started' => 'Incident profile started',
        'incident.ended' => 'Incident profile ended',
        'origin.errors_high' => 'Origin errors above threshold',
        'server.errors_high' => 'Server errors jumped',
        'response_time.high' => 'Response time jumped',
        'security.mitigations_high' => 'Mitigated requests above threshold',
        'log_push.failing' => 'Log push failing',
        'client_script.new' => 'New script or connection seen on a page',
    ];

    /** @return array<string, string> */
    public static function forDomainUsers(): array
    {
        return self::DOMAIN;
    }

    /** @return array<string, string> */
    public static function all(): array
    {
        return self::PLATFORM + self::DOMAIN;
    }

    public static function isDomainEvent(string $event): bool
    {
        return array_key_exists($event, self::DOMAIN);
    }
}
