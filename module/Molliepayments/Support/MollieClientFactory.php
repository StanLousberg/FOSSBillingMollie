<?php

declare(strict_types=1);

namespace Box\Mod\Molliepayments\Support;

use Mollie\Api\Contracts\HttpAdapterContract;
use Mollie\Api\Exceptions\NetworkRequestException;
use Mollie\Api\Http\Adapter\PSR18MollieHttpAdapter;
use Mollie\Api\Http\LinearRetryStrategy;
use Mollie\Api\Http\PendingRequest;
use Mollie\Api\Http\Response;
use Mollie\Api\MollieApiClient;
use Mollie\Api\Traits\HasDefaultFactories;
use Symfony\Component\HttpClient\Psr18Client;

final class MollieClientFactory
{
    /** Register the private SDK without changing FOSSBilling's Composer installation. */
    public static function bootSdk(): void
    {
        $autoloader = dirname(__DIR__) . '/vendor/autoload.php';

        if (!is_file($autoloader)) {
            throw new SdkUnavailableException('Mollie SDK is not installed. Run composer install from the MolliePayments repository.');
        }

        require_once $autoloader;
    }

    public static function create(string $apiKey, ?int $deadline = null): MollieApiClient
    {
        if ($apiKey === '') {
            throw new \InvalidArgumentException('A Mollie API key is required.');
        }

        self::bootSdk();

        $transport = new class($deadline) implements HttpAdapterContract {
            use HasDefaultFactories;

            private readonly Psr18Client $http;

            public function __construct(private readonly ?int $deadline)
            {
                $factory = $this->factories();
                $this->http = new Psr18Client(responseFactory: $factory->responseFactory, streamFactory: $factory->streamFactory);
            }

            public function sendRequest(PendingRequest $pendingRequest): Response
            {
                $remaining = $this->deadline === null ? 3.0 : ($this->deadline - hrtime(true)) / 1e9;
                if ($remaining < 0.001) {
                    throw new NetworkRequestException($pendingRequest, message: 'Mollie provider callback budget exhausted.');
                }
                $http = $this->http->withOptions(['timeout' => min(1.0, $remaining), 'max_duration' => min(3.0, $remaining), 'max_redirects' => 0]);
                $factory = $this->factories();

                return (new PSR18MollieHttpAdapter($http, $factory->requestFactory, $factory->responseFactory, $factory->streamFactory, $factory->uriFactory))
                    ->sendRequest($pendingRequest);
            }

            public function version(): string
            {
                return 'Symfony HttpClient';
            }
        };
        $client = new MollieApiClient($transport);
        $client->setRetryStrategy(new LinearRetryStrategy(maxRetries: 0));
        $client->setApiKey($apiKey);

        return $client;
    }
}
