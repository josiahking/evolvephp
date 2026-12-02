<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Evolve\Core\Container\ServiceRegistry;
use Evolve\Http\Client\ClientMiddleware;
use Evolve\Http\Client\MiddlewareClient;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

$autoload = getenv('EVOLVE_GUZZLE_CONSUMER_AUTOLOAD');
if (! is_string($autoload) || ! is_file($autoload) || basename($autoload) !== 'autoload.php'
    || basename(dirname($autoload)) !== 'vendor') {
    fwrite(STDERR, "Set EVOLVE_GUZZLE_CONSUMER_AUTOLOAD to the isolated consumer vendor/autoload.php.\n");
    exit(2);
}
$resolvedAutoload = realpath($autoload);
$taskRootAutoload = realpath(dirname(__DIR__) . '/vendor/autoload.php');
if (! is_string($resolvedAutoload) || ($taskRootAutoload !== false && $resolvedAutoload === $taskRootAutoload)) {
    fwrite(STDERR, "Development autoloader is not an isolated consumer autoloader.\n");
    exit(2);
}
require $resolvedAutoload;
if (InstalledVersions::getRootPackage()['name'] === 'evolvephp/evolvephp') {
    fwrite(STDERR, "Development project autoloader is not an isolated consumer autoloader.\n");
    exit(2);
}
require __DIR__ . '/fixtures/guzzle-consumer.php';

function checkGuzzle(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

function guzzleOrigin(string $class, string $prefix): void
{
    $file = realpath((string) (new ReflectionClass($class))->getFileName());
    $root = realpath($prefix);
    checkGuzzle(is_string($file) && is_string($root)
        && str_starts_with(str_replace('\\', '/', $file), str_replace('\\', '/', $root) . '/'), "$class loaded from an unexpected origin.");
}

/**
 * @param list<Response|Throwable> $queue
 * @return array{Client, ArrayObject<int, array{request: RequestInterface, response: ResponseInterface|null, error: mixed, options: array<array-key, mixed>}>}
 */
function offlineGuzzle(array $queue): array
{
    $history = new ArrayObject();
    $stack = HandlerStack::create(new MockHandler($queue));
    $stack->push(Middleware::history($history));
    return [new Client(['handler' => $stack, 'http_errors' => true, 'allow_redirects' => true]), $history];
}

try {
    foreach (['evolvephp/core', 'evolvephp/contracts', 'evolvephp/http-client'] as $package) {
        checkGuzzle(InstalledVersions::getPrettyVersion($package) === '2.0.x-dev', "Unexpected $package version.");
    }
    checkGuzzle(InstalledVersions::getPrettyVersion('guzzlehttp/guzzle') === '8.2.0', 'Unexpected Guzzle version.');
    checkGuzzle(InstalledVersions::getPrettyVersion('guzzlehttp/psr7') === '3.1.0', 'Unexpected Guzzle PSR-7 version.');
    guzzleOrigin(ServiceRegistry::class, dirname(__DIR__) . '/packages/core/src');
    guzzleOrigin(\Evolve\Contracts\Lifecycle\ApplicationLifecycle::class, dirname(__DIR__) . '/packages/contracts/src');
    guzzleOrigin(MiddlewareClient::class, dirname(__DIR__) . '/packages/http-client/src');
    guzzleOrigin(Client::class, dirname($autoload) . '/guzzlehttp/guzzle/src');
    guzzleOrigin(Request::class, dirname($autoload) . '/guzzlehttp/psr7/src');

    $request = new Request('GET', 'https://example.invalid/item', ['X-Original' => 'retained']);
    [$transport, $history] = offlineGuzzle([new Response(201, ['X-Origin' => 'mock'], 'created')]);
    $result = (new MiddlewareClient($transport))->sendRequest($request);
    $delegated = $history[0]['request'] ?? null;
    checkGuzzle(count($history) === 1 && $delegated instanceof RequestInterface
        && $delegated->getMethod() === $request->getMethod()
        && (string) $delegated->getUri() === (string) $request->getUri()
        && (string) $delegated->getBody() === (string) $request->getBody()
        && $delegated->getHeaderLine('X-Original') === 'retained'
        && $request->getHeaderLine('X-Original') === 'retained', 'Direct delegation changed request semantics.');
    checkGuzzle($result->getStatusCode() === 201 && $result->getHeaderLine('X-Origin') === 'mock'
        && (string) $result->getBody() === 'created', 'Success response changed.');

    $events = new ArrayObject();
    [$transport, $history] = offlineGuzzle([new Response(200, [], 'ok')]);
    $client = new MiddlewareClient($transport, new RecordingClientMiddleware('first', $events), new RecordingClientMiddleware('second', $events));
    $response = $client->sendRequest($request);
    checkGuzzle(iterator_to_array($events) === ['first-before', 'second-before', 'second-after', 'first-after'], 'Middleware order changed.');
    checkGuzzle(count($history) === 1
        && $history[0]['request']->getHeaderLine('X-first') === 'checked'
        && $history[0]['request']->getHeaderLine('X-second') === 'checked'
        && ! $request->hasHeader('X-first'), 'Immutable request modification failed.');
    checkGuzzle($response->getHeaderLine('X-first') === 'checked' && $response->getHeaderLine('X-second') === 'checked', 'Reverse response processing failed.');

    [$transport, $history] = offlineGuzzle([new Response(200)]);
    $shortCircuit = new class implements ClientMiddleware {
        public function process(RequestInterface $request, ClientInterface $next): ResponseInterface
        {
            return new Response(202, [], 'local');
        }
    };
    $response = (new MiddlewareClient($transport, $shortCircuit))->sendRequest($request);
    checkGuzzle($response->getStatusCode() === 202 && (string) $response->getBody() === 'local' && count($history) === 0, 'Short circuit invoked transport.');

    foreach ([404, 503, 302] as $status) {
        [$transport, $history] = offlineGuzzle([new Response($status, ['Location' => 'https://example.invalid/other'], 'status')]);
        $response = (new MiddlewareClient($transport))->sendRequest($request);
        checkGuzzle($response->getStatusCode() === $status && count($history) === 1
            && (string) $response->getBody() === 'status', "HTTP $status was not returned normally.");
    }

    $failure = new ConnectException('offline network failure', $request);
    [$transport, $history] = offlineGuzzle([$failure]);
    try {
        (new MiddlewareClient($transport))->sendRequest($request);
        throw new RuntimeException('Network failure did not propagate.');
    } catch (NetworkExceptionInterface $caught) {
        checkGuzzle($caught === $failure && count($history) === 1, 'Network exception identity or transport invocation changed.');
    }

    [$transport, $history] = offlineGuzzle([new Response(204)]);
    $services = new ServiceRegistry();
    checkGuzzle(! $services->freeze()->has(ClientInterface::class), 'Client was automatically registered.');
    $services = new ServiceRegistry();
    registerApplicationHttpClient($services, $transport);
    $container = $services->freeze();
    $registered = $container->get(ClientInterface::class);
    checkGuzzle($registered === $container->get(ClientInterface::class), 'Application client lifetime changed.');
    checkGuzzle($registered->sendRequest($request)->getStatusCode() === 204 && count($history) === 1, 'Registered client failed.');
    echo "PASS isolated Guzzle 8.2.0 consumer\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'FAIL Guzzle consumer: ' . $error::class . ': ' . $error->getMessage() . "\n");
    exit(1);
}
