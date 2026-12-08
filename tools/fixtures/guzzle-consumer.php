<?php

declare(strict_types=1);

use Evolve\Core\Container\ServiceLifetime;
use Evolve\Core\Container\ServiceRegistry;
use Evolve\Http\Client\ClientMiddleware;
use Evolve\Http\Client\MiddlewareClient;
use GuzzleHttp\Client;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/** Application-owned composition; the transport is supplied explicitly. */
function registerApplicationHttpClient(ServiceRegistry $services, Client $transport): void
{
    $services->register(ClientInterface::class, ServiceLifetime::Application, static fn(): ClientInterface => new MiddlewareClient($transport));
}

/** Records entry and exit order while keeping request and response messages immutable. */
final class RecordingClientMiddleware implements ClientMiddleware
{
    /** @param ArrayObject<int, string> $events */
    public function __construct(private string $name, private ArrayObject $events) {}

    public function process(RequestInterface $request, ClientInterface $next): ResponseInterface
    {
        $this->events->append($this->name . '-before');
        $response = $next->sendRequest($request->withHeader('X-' . $this->name, 'checked'));
        $this->events->append($this->name . '-after');
        return $response->withHeader('X-' . $this->name, 'checked');
    }
}
