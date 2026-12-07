<?php

namespace App\Ai;

use App\Support\NetworkAddress;
use RuntimeException;

final readonly class AssistantProviderEndpoint
{
    private const PRIVATE_NETWORKS = ['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', 'fc00::/7'];

    private function __construct(public string $url, public string $host, public int $port, private ?string $privateAddress) {}

    public static function forProvider(string $provider, ?string $url, ?string $address = null): self
    {
        $endpoint = self::fromUrl($url, $address);
        if ($provider !== $endpoint->storageMode()) {
            throw new RuntimeException('The inference endpoint transport changed.');
        }

        return $endpoint;
    }

    public static function fromUrl(?string $url, ?string $address = null): self
    {
        if (! is_string($url) || strlen($url) > 255
            || ! preg_match('#\Ahttps://(?<host>(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?)(?::(?<port>[1-9][0-9]{0,4}))?(?:/[a-zA-Z0-9_-]+)+/?\z#D', $url, $parts)
            || ($address !== null && ! self::allowsPrivateAddress($address))) {
            throw new RuntimeException('Invalid inference endpoint configuration.');
        }

        $port = (int) (($parts['port'] ?? '') ?: 443);
        if ($port > 65535) {
            throw new RuntimeException('Invalid inference port.');
        }

        return new self(rtrim($url, '/'), $parts['host'], $port, $address);
    }

    public static function allowsPrivateAddress(string $address): bool
    {
        return collect(self::PRIVATE_NETWORKS)->contains(fn (string $network): bool => NetworkAddress::inCidr($address, $network));
    }

    public function pin(): string
    {
        $address = $this->privateAddress ?? $this->publicAddress();
        $hostAddress = str_contains($address, ':') ? "[$address]" : $address;

        return "$this->host:$this->port:$hostAddress";
    }

    public function fingerprint(): string
    {
        return hash('sha256', $this->url.'|'.$this->privateAddress);
    }

    /** The persisted value distinguishes public egress from an address pinned on a private network. */
    public function storageMode(): string
    {
        return $this->privateAddress === null ? 'openai' : 'private';
    }

    private function publicAddress(): string
    {
        $records = @dns_get_record($this->host.'.', DNS_A | DNS_AAAA);
        if ($records === false) {
            throw new RuntimeException('Inference DNS resolution failed.');
        }

        $addresses = [];
        foreach ($records as $record) {
            $address = $record['ip'] ?? $record['ipv6'] ?? null;
            if ($address === null) {
                continue;
            }
            if (! filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) || NetworkAddress::isUnsafe($address)) {
                throw new RuntimeException('Inference DNS returned a disallowed address.');
            }
            $addresses[] = $address;
        }

        return $addresses[0] ?? throw new RuntimeException('Inference DNS returned no address.');
    }
}
