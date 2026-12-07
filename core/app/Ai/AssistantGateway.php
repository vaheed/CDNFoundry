<?php

namespace App\Ai;

use GuzzleHttp\Handler\CurlHandler;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Client\PendingRequest;
use Laravel\Ai\Gateway\OpenAiCompatible\OpenAiCompatibleGateway;
use Laravel\Ai\Providers\Provider;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

final class AssistantGateway extends OpenAiCompatibleGateway
{
    private const MAX_RESPONSE_BYTES = 262144;

    public function __construct(Dispatcher $events, private readonly AssistantProviderEndpoint $endpoint)
    {
        parent::__construct($events);
    }

    protected function client(Provider $provider, ?int $timeout = null): PendingRequest
    {
        if (! extension_loaded('curl')) {
            throw new RuntimeException('The inference transport requires cURL.');
        }

        return parent::client($provider, $timeout)
            ->setHandler(new CurlHandler)
            ->withoutRedirecting()
            ->connectTimeout(3)
            ->withOptions([
                'verify' => true,
                'proxy' => '',
                'decode_content' => false,
                'curl' => [CURLOPT_RESOLVE => [$this->endpoint->pin()]],
                'on_headers' => static function (ResponseInterface $response): void {
                    if ($response->getStatusCode() >= 300 || (int) $response->getHeaderLine('Content-Length') > self::MAX_RESPONSE_BYTES
                        || ! preg_match('#^application/json(?:\s*;|$)#i', $response->getHeaderLine('Content-Type'))
                        || $response->hasHeader('Content-Encoding')) {
                        throw new RuntimeException('Inference response rejected.');
                    }
                },
                'progress' => static function (int $downloadTotal, int $downloaded): void {
                    if (max($downloadTotal, $downloaded) > self::MAX_RESPONSE_BYTES) {
                        throw new RuntimeException('Inference response exceeded the size limit.');
                    }
                },
            ]);
    }
}
