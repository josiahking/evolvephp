<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Evolve\Core\Container\ServiceLifetime;
use Evolve\Core\Container\ServiceRegistry;
use Evolve\Http\Client\MiddlewareClient;
use Facile\OpenIDClient\Client\ClientBuilder;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Lcobucci\JWT\Configuration;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Signer\Rsa\Sha256;
use League\OAuth2\Client\Provider\GenericProvider;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Clock\ClockInterface;
use Psr\Http\Client\ClientInterface as PsrClient;
use Psr\Http\Message\RequestInterface;

$autoload = getenv('EVOLVE_OAUTH_OIDC_JWT_CONSUMER_AUTOLOAD');
if (! is_string($autoload) || ! is_file($autoload) || basename($autoload) !== 'autoload.php'
    || basename(dirname($autoload)) !== 'vendor') {
    fwrite(STDERR, "Set EVOLVE_OAUTH_OIDC_JWT_CONSUMER_AUTOLOAD to the isolated consumer vendor/autoload.php.\n");
    exit(2);
}
$resolved = realpath($autoload);
$rootAutoload = realpath(dirname(__DIR__) . '/vendor/autoload.php');
if (! is_string($resolved) || ($rootAutoload !== false && $resolved === $rootAutoload)) {
    fwrite(STDERR, "Development autoloader is not an isolated consumer autoloader.\n");
    exit(2);
}
require $resolved;
if (InstalledVersions::getRootPackage()['name'] === 'evolvephp/evolvephp') {
    fwrite(STDERR, "Development project autoloader is not an isolated consumer autoloader.\n");
    exit(2);
}
require __DIR__ . '/fixtures/oauth-oidc-jwt-consumer.php';

function checkOAuth(bool $condition, string $label): void
{
    if (! $condition) {
        throw new RuntimeException($label);
    }
}

function rejectOAuth(callable $action, string $label): void
{
    [$expectedClass, $reason] = match ($label) {
        'Cross-request OAuth state', 'Invalid OAuth state', 'Replayed OAuth state' => [RuntimeException::class, 'OAuth callback rejected'],
        'Failed OAuth exchange' => [ConnectException::class, 'offline'],
        'Missing resource permission', 'Non-string resource scope' => [RuntimeException::class, 'Resource access denied'],
        'Removed rotation key', 'Unknown key', 'Algorithm confusion', 'ID token at resource', 'Access token wrong type' => [RuntimeException::class, 'Resource token profile rejected'],
        'Invalid signature', 'Incorrect issuer', 'Incorrect audience' => [RuntimeException::class, 'Invalid resource token'],
        'Expired token' => [RuntimeException::class, 'Resource token expired'],
        'Future token' => [RuntimeException::class, 'Resource token not yet valid'],
        'Unsecured token' => [RuntimeException::class, 'Resource token rejected'],
        'Cross-request OIDC state', 'Missing OIDC state', 'Invalid OIDC state', 'Replayed OIDC state' => [RuntimeException::class, 'OIDC callback rejected'],
        'Invalid OIDC nonce' => [Facile\JoseVerifier\Exception\InvalidTokenClaimException::class, 'Nonce mismatch'],
        'missing nonce' => [RuntimeException::class, 'OIDC nonce rejected'],
        'bad signature' => [Facile\JoseVerifier\Exception\InvalidTokenException::class, 'Invalid token signature'],
        'wrong issuer' => [Facile\JoseVerifier\Exception\InvalidTokenClaimException::class, 'Unknown issuer'],
        'wrong audience' => [Facile\JoseVerifier\Exception\InvalidTokenClaimException::class, 'Bad audience'],
        'expired ID token' => [Facile\JoseVerifier\Exception\InvalidTokenClaimException::class, 'expired'],
        'unknown OIDC key' => [Facile\JoseVerifier\Exception\InvalidTokenException::class, 'Unable to find the jwk'],
        'Expired refresh window' => [RuntimeException::class, 'Refresh not allowed'],
        'Failed refresh' => [RuntimeException::class, 'Refresh failed'],
        'Insecure discovery' => [InvalidArgumentException::class, 'Trusted issuer must use HTTPS'],
        'Cross-origin JWKS metadata', 'Untrusted metadata component' => [RuntimeException::class, 'Untrusted issuer metadata'],
        'Unavailable discovery' => [Facile\OpenIDClient\Exception\RuntimeException::class, 'Unable to fetch issuer metadata'],
        'Unavailable JWKS' => [Facile\JoseVerifier\Exception\RuntimeException::class, 'An error occurred fetching JWKSet'],
        'Access token as ID token' => [RuntimeException::class, 'OIDC ID-token profile rejected'],
        default => throw new LogicException('No expected rejection reason for ' . $label),
    };
    try {
        $action();
    } catch (Throwable $error) {
        if ($error instanceof $expectedClass && str_contains($error->getMessage(), $reason)) {
            return;
        }
        throw new RuntimeException($label . ' rejected for wrong reason: ' . $error::class . ': ' . $error->getMessage(), 0, $error);
    }
    throw new RuntimeException($label . ' was accepted');
}

function originOAuth(string $class, string $directory): void
{
    $file = realpath((string) (new ReflectionClass($class))->getFileName());
    $root = realpath($directory);
    checkOAuth(is_string($file) && is_string($root)
        && str_starts_with(str_replace('\\', '/', $file), str_replace('\\', '/', $root) . '/'), 'Unexpected class origin: ' . $class);
}

/** @return array{string, string, array<string, mixed>} */
function rsaPair(): array
{
    $handle = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    checkOAuth($handle instanceof OpenSSLAsymmetricKey, 'Ephemeral RSA key generation failed: ' . (openssl_error_string() ?: 'unknown OpenSSL error'));
    checkOAuth(openssl_pkey_export($handle, $private), 'Ephemeral RSA key export failed');
    $details = openssl_pkey_get_details($handle);
    checkOAuth(is_array($details) && isset($details['key'], $details['rsa']['n'], $details['rsa']['e']), 'Ephemeral RSA key details failed');
    return [$private, $details['key'], $details['rsa']];
}

/** @param array<string, mixed> $extra */
function jwtOAuth(string $private, string $kid, string $issuer, string $audience, DateTimeImmutable $now, array $extra = [], string $type = 'at+jwt'): string
{
    $config = Configuration::forAsymmetricSigner(new Sha256(), InMemory::plainText($private), InMemory::plainText('unused-verification-key'));
    $builder = $config->builder()->withHeader('kid', $kid)->withHeader('typ', $type)
        ->issuedBy($issuer)->permittedFor($audience)->relatedTo('synthetic-subject')
        ->issuedAt($now->modify('-1 minute'))->canOnlyBeUsedAfter($now->modify('-1 minute'))
        ->expiresAt($now->modify('+5 minutes'));
    foreach ($extra as $name => $value) {
        $builder = $builder->withClaim($name, $value);
    }
    return $builder->getToken($config->signer(), $config->signingKey())->toString();
}

/** @param array<string, mixed> $body */
function jsonResponse(array $body): Response
{
    return new Response(200, ['content-type' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR));
}

/** @param list<Response|Throwable> $queue */
function mockHttp(array $queue): Client
{
    return new Client(['handler' => new MockHandler($queue), 'http_errors' => false, 'allow_redirects' => false]);
}

function lastRequest(Client $http, string $method, string $uri): RequestInterface
{
    $handler = $http->getConfig('handler');
    checkOAuth($handler instanceof MockHandler, 'Missing mock transport');
    $request = $handler->getLastRequest();
    checkOAuth($request instanceof RequestInterface && $request->getMethod() === $method
        && (string) $request->getUri() === $uri, 'Unexpected HTTP request at ' . $uri . '; observed ' . ($request instanceof RequestInterface ? (string) $request->getUri() : 'none'));
    return $request;
}

/** @return array<string, string> */
function formBody(RequestInterface $request): array
{
    checkOAuth(str_starts_with($request->getHeaderLine('Content-Type'), 'application/x-www-form-urlencoded'), 'Unexpected token form type');
    parse_str((string) $request->getBody(), $body);
    return array_filter($body, 'is_string');
}

try {
    foreach (['evolvephp/core', 'evolvephp/contracts', 'evolvephp/http-client'] as $package) {
        checkOAuth(InstalledVersions::getPrettyVersion($package) === '2.x-dev', 'Unexpected local package version');
    }
    foreach ([
        'league/oauth2-client' => '2.10.0',
        'lcobucci/jwt' => '5.7.0',
        'facile-it/php-openid-client' => '1.0.0',
        'web-token/jwt-library' => '4.3.1',
    ] as $package => $version) {
        checkOAuth(InstalledVersions::getPrettyVersion($package) === $version, 'Unexpected upstream package version');
    }
    originOAuth(ServiceRegistry::class, dirname($resolved) . '/evolvephp/core/src');
    originOAuth(GenericProvider::class, dirname($resolved) . '/league/oauth2-client/src');
    originOAuth(Configuration::class, dirname($resolved) . '/lcobucci/jwt/src');
    originOAuth(ClientBuilder::class, dirname($resolved) . '/facile-it/php-openid-client/src');
    checkOAuth(! (new ServiceRegistry())->freeze()->has(GenericProvider::class), 'OAuth was registered implicitly');

    $issuer = 'https://issuer.example.invalid';
    $audience = 'resource-api';
    foreach (['https://user@issuer.example.invalid', 'https://user:pass@issuer.example.invalid',
        'https://issuer.example.invalid/#fragment'] as $unsafeIssuer) {
        checkOAuth(! isTrustedOidcEndpoint($unsafeIssuer, $unsafeIssuer), 'Unsafe issuer accepted: ' . $unsafeIssuer);
    }
    foreach (['https://user@issuer.example.invalid/authorize', 'https://user:pass@issuer.example.invalid/token',
        'https://issuer.example.invalid/jwks#fragment'] as $unsafeEndpoint) {
        checkOAuth(! isTrustedOidcEndpoint($issuer, $unsafeEndpoint), 'Unsafe endpoint accepted: ' . $unsafeEndpoint);
    }
    $now = new DateTimeImmutable('2026-12-12T12:00:00+00:00');
    $clock = new class ($now) implements ClockInterface {
        public function __construct(private DateTimeImmutable $time) {}
        public function now(): DateTimeImmutable
        {
            return $this->time;
        }
    };
    [$private, $public, $rsa] = rsaPair();
    [$otherPrivate, $otherPublic] = rsaPair();
    $keys = ['current' => $public, 'next' => $otherPublic];

    $oauthHttp = mockHttp([jsonResponse(['access_token' => 'synthetic-code-token', 'token_type' => 'Bearer', 'expires_in' => 300]),
        jsonResponse(['access_token' => 'synthetic-client-token', 'token_type' => 'Bearer', 'expires_in' => 300])]);
    $providerOptions = [
        'clientId' => 'synthetic-client', 'clientSecret' => 'synthetic-secret',
        'redirectUri' => 'https://app.example.invalid/callback',
        'urlAuthorize' => $issuer . '/authorize',
        'urlAccessToken' => $issuer . '/token',
        'urlResourceOwnerDetails' => $issuer . '/userinfo',
        'pkceMethod' => GenericProvider::PKCE_METHOD_S256,
    ];
    $oauthRegistry = new ServiceRegistry();
    $oauthRegistry->register(
        GenericProvider::class,
        ServiceLifetime::Transient,
        static fn(): GenericProvider => new GenericProvider($providerOptions, ['httpClient' => $oauthHttp]),
    );
    $oauthServices = $oauthRegistry->freeze();
    $provider = $oauthServices->get(GenericProvider::class);
    $callbackProvider = $oauthServices->get(GenericProvider::class);
    checkOAuth($provider instanceof GenericProvider && $callbackProvider instanceof GenericProvider, 'Application OAuth registration failed');
    checkOAuth($provider !== $callbackProvider && $callbackProvider->getPkceCode() === null, 'OAuth callback provider reused authorization state');
    $browser = [];
    $url = beginOAuth($provider, $browser);
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    $verifier = $browser['oauth']['verifier'];
    $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    checkOAuth(($query['code_challenge_method'] ?? null) === 'S256'
        && ($query['code_challenge'] ?? null) === $challenge
        && isset($query['state']) && strlen($verifier) >= 43, 'OAuth S256 PKCE missing');
    $otherBrowser = [];
    rejectOAuth(static function () use ($provider, &$otherBrowser, $query): void {
        completeOAuth($provider, $otherBrowser, $query['state'], 'code');
    }, 'Cross-request OAuth state');
    rejectOAuth(static function () use ($provider, &$browser): void {
        completeOAuth($provider, $browser, 'wrong', 'code');
    }, 'Invalid OAuth state');
    checkOAuth(
        ! isset($browser['oauth']) && count($oauthHttp->getConfig('handler')) === 2,
        'Rejected OAuth callback retained transaction or sent HTTP',
    );
    $url = beginOAuth($provider, $browser);
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    $verifier = $browser['oauth']['verifier'];
    $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    checkOAuth(($query['code_challenge'] ?? null) === $challenge, 'OAuth S256 challenge mismatch');
    completeOAuth($callbackProvider, $browser, $query['state'], 'synthetic-code');
    $oauthForm = formBody(lastRequest($oauthHttp, 'POST', $issuer . '/token'));
    checkOAuth(($oauthForm['grant_type'] ?? null) === 'authorization_code'
        && ($oauthForm['code'] ?? null) === 'synthetic-code'
        && ($oauthForm['code_verifier'] ?? null) === $verifier
        && $callbackProvider->getPkceCode() === '', 'OAuth exchange omitted saved PKCE verifier');
    rejectOAuth(static function () use ($provider, &$browser, $query): void {
        completeOAuth($provider, $browser, $query['state'], 'synthetic-code');
    }, 'Replayed OAuth state');
    checkOAuth(count($oauthHttp->getConfig('handler')) === 1, 'Replayed OAuth callback sent HTTP');
    $clientProvider = $oauthServices->get(GenericProvider::class);
    checkOAuth($clientProvider instanceof GenericProvider, 'Application client-credentials registration failed');
    clientCredentials($clientProvider);
    $clientForm = formBody(lastRequest($oauthHttp, 'POST', $issuer . '/token'));
    checkOAuth(($clientForm['grant_type'] ?? null) === 'client_credentials'
        && ! isset($clientForm['code_verifier']), 'Client credentials exchange carried PKCE state');
    $failedOAuthHttp = mockHttp([new ConnectException('offline', new Request('POST', $issuer . '/token'))]);
    $failedOAuthProvider = new GenericProvider($providerOptions, ['httpClient' => $failedOAuthHttp]);
    $failedOAuthSession = [];
    $failedOAuthUrl = beginOAuth($failedOAuthProvider, $failedOAuthSession);
    parse_str((string) parse_url($failedOAuthUrl, PHP_URL_QUERY), $failedOAuthQuery);
    rejectOAuth(static function () use ($failedOAuthProvider, &$failedOAuthSession, $failedOAuthQuery): void {
        completeOAuth($failedOAuthProvider, $failedOAuthSession, $failedOAuthQuery['state'], 'code');
    }, 'Failed OAuth exchange');
    checkOAuth(
        $failedOAuthSession === [] && $failedOAuthProvider->getPkceCode() === '',
        'Failed OAuth exchange retained transaction or verifier',
    );
    lastRequest($failedOAuthHttp, 'POST', $issuer . '/token');

    $claims = validateResourceToken(
        jwtOAuth($private, 'current', $issuer, $audience, $now, ['scope' => 'read:items']),
        $keys,
        $issuer,
        $audience,
        $clock,
    );
    authorizeResource($claims, 'read:items');
    rejectOAuth(static fn() => authorizeResource($claims, 'write:items'), 'Missing resource permission');
    rejectOAuth(static fn() => authorizeResource(['scope' => ['read:items']], 'read:items'), 'Non-string resource scope');
    rejectOAuth(static fn() => validateResourceToken(
        jwtOAuth($private, 'current', $issuer, $audience, $now, ['scope' => 'read:items'], 'JWT'),
        $keys,
        $issuer,
        $audience,
        $clock,
    ), 'ID token at resource');
    rejectOAuth(static fn() => validateResourceToken(
        jwtOAuth($private, 'current', $issuer, $audience, $now, ['scope' => 'read:items'], 'unknown'),
        $keys,
        $issuer,
        $audience,
        $clock,
    ), 'Access token wrong type');
    validateResourceToken(jwtOAuth($otherPrivate, 'next', $issuer, $audience, $now), $keys, $issuer, $audience, $clock);
    rejectOAuth(static fn() => validateResourceToken(jwtOAuth($otherPrivate, 'next', $issuer, $audience, $now), ['current' => $public], $issuer, $audience, $clock), 'Removed rotation key');
    rejectOAuth(static fn() => validateResourceToken(jwtOAuth($otherPrivate, 'current', $issuer, $audience, $now), $keys, $issuer, $audience, $clock), 'Invalid signature');
    rejectOAuth(static fn() => validateResourceToken(jwtOAuth($private, 'unknown', $issuer, $audience, $now), $keys, $issuer, $audience, $clock), 'Unknown key');
    rejectOAuth(static fn() => validateResourceToken(jwtOAuth($private, 'current', 'https://other.invalid', $audience, $now), $keys, $issuer, $audience, $clock), 'Incorrect issuer');
    rejectOAuth(static fn() => validateResourceToken(jwtOAuth($private, 'current', $issuer, 'other-api', $now), $keys, $issuer, $audience, $clock), 'Incorrect audience');
    $old = $now->modify('-1 hour');
    rejectOAuth(static fn() => validateResourceToken(jwtOAuth($private, 'current', $issuer, $audience, $old), $keys, $issuer, $audience, $clock), 'Expired token');
    $future = $now->modify('+1 hour');
    rejectOAuth(static fn() => validateResourceToken(jwtOAuth($private, 'current', $issuer, $audience, $future), $keys, $issuer, $audience, $clock), 'Future token');
    $none = rtrim(strtr(base64_encode('{"alg":"none","kid":"current"}'), '+/', '-_'), '=') . '.'
        . rtrim(strtr(base64_encode('{"iss":"https://issuer.example.invalid"}'), '+/', '-_'), '=') . '.';
    rejectOAuth(static fn() => validateResourceToken($none, $keys, $issuer, $audience, $clock), 'Unsecured token');
    $confused = explode('.', jwtOAuth($private, 'current', $issuer, $audience, $now));
    $confused[0] = rtrim(strtr(base64_encode('{"alg":"HS256","kid":"current"}'), '+/', '-_'), '=');
    rejectOAuth(static fn() => validateResourceToken(implode('.', $confused), $keys, $issuer, $audience, $clock), 'Algorithm confusion');

    $jwk = ['kty' => 'RSA', 'kid' => 'oidc-current', 'use' => 'sig', 'alg' => 'RS256',
        'n' => rtrim(strtr(base64_encode($rsa['n']), '+/', '-_'), '='),
        'e' => rtrim(strtr(base64_encode($rsa['e']), '+/', '-_'), '=')];
    $discovery = jsonResponse([
        'issuer' => $issuer, 'authorization_endpoint' => $issuer . '/authorize',
        'token_endpoint' => $issuer . '/token', 'jwks_uri' => $issuer . '/jwks',
        'id_token_signing_alg_values_supported' => ['RS256'],
    ]);
    $factory = new Psr17Factory();
    $oidcHttp = mockHttp([$discovery, jsonResponse(['id_token' => 'placeholder'])]);
    $oidc = oidcClient($issuer, $oidcHttp, $factory, $factory);
    $service = oidcService($oidcHttp, $factory);
    $session = [];
    $url = beginOidc($service, $oidc, $session);
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    checkOAuth(($query['code_challenge_method'] ?? null) === 'S256'
        && ($query['code_challenge'] ?? null) === rtrim(strtr(base64_encode(hash('sha256', $session['oidc']['code_verifier'], true)), '+/', '-_'), '=')
        && isset($query['state'], $query['nonce']), 'OIDC transaction missing');
    $otherSession = [];
    rejectOAuth(static function () use ($service, $oidc, &$otherSession, $query): void {
        completeOidc($service, $oidc, $otherSession, $query['state'], 'code');
    }, 'Cross-request OIDC state');
    rejectOAuth(static function () use ($service, $oidc, &$session): void {
        completeOidc($service, $oidc, $session, null, 'code');
    }, 'Missing OIDC state');
    checkOAuth(
        ! isset($session['oidc']) && count($oidcHttp->getConfig('handler')) === 1,
        'Rejected OIDC callback retained transaction or sent HTTP',
    );
    $session = [];
    beginOidc($service, $oidc, $session);
    rejectOAuth(static function () use ($service, $oidc, &$session): void {
        completeOidc($service, $oidc, $session, 'wrong', 'code');
    }, 'Invalid OIDC state');
    checkOAuth(
        ! isset($session['oidc']) && count($oidcHttp->getConfig('handler')) === 1,
        'Invalid OIDC callback retained transaction or sent HTTP',
    );

    $nonceSession = [];
    beginOidc($service, $oidc, $nonceSession);
    $badNonce = jwtOAuth($private, 'oidc-current', $issuer, 'offline-client', new DateTimeImmutable(), ['nonce' => 'wrong'], 'JWT');
    $badHttp = mockHttp([$discovery, jsonResponse(['id_token' => $badNonce, 'token_type' => 'Bearer']), jsonResponse(['keys' => [$jwk]])]);
    $badClient = oidcClient($issuer, $badHttp, $factory, $factory);
    rejectOAuth(static function () use ($badHttp, $factory, $badClient, &$nonceSession): void {
        completeOidc(oidcService($badHttp, $factory), $badClient, $nonceSession, $nonceSession['oidc']['state'], 'code');
    }, 'Invalid OIDC nonce');
    checkOAuth(! isset($nonceSession['oidc']), 'Failed OIDC transaction was retained');

    foreach (['missing nonce', 'bad signature', 'wrong issuer', 'wrong audience', 'expired ID token', 'unknown OIDC key'] as $case) {
        $failureHttp = mockHttp([$discovery]);
        $failureClient = oidcClient($issuer, $failureHttp, $factory, $factory);
        $failureService = oidcService($failureHttp, $factory);
        $failureSession = [];
        beginOidc($failureService, $failureClient, $failureSession);
        $failureNonce = $case === 'missing nonce' ? [] : ['nonce' => $failureSession['oidc']['nonce']];
        $failureToken = jwtOAuth(
            $case === 'bad signature' ? $otherPrivate : $private,
            $case === 'unknown OIDC key' ? 'unknown' : 'oidc-current',
            $case === 'wrong issuer' ? 'https://other.invalid' : $issuer,
            $case === 'wrong audience' ? 'other-client' : 'offline-client',
            $case === 'expired ID token' ? new DateTimeImmutable('-1 hour') : new DateTimeImmutable(),
            $failureNonce,
            'JWT',
        );
        $failureHttp->getConfig('handler')->append(jsonResponse(['id_token' => $failureToken, 'token_type' => 'Bearer']));
        $failureHttp->getConfig('handler')->append(...array_fill(0, 4, jsonResponse(['keys' => [$jwk]])));
        rejectOAuth(static function () use ($failureService, $failureClient, &$failureSession): void {
            completeOidc($failureService, $failureClient, $failureSession, $failureSession['oidc']['state'], 'code');
        }, $case);
        checkOAuth(! isset($failureSession['principal']), $case . ' created an application principal');
    }

    $goodSession = [];
    $goodHttp = mockHttp([$discovery]);
    $oidcRegistry = new ServiceRegistry();
    $oidcRegistry->register(
        PsrClient::class,
        ServiceLifetime::Application,
        static fn(): PsrClient => new MiddlewareClient($goodHttp),
    );
    $oidcServices = $oidcRegistry->freeze();
    $transport = $oidcServices->get(PsrClient::class);
    checkOAuth($transport instanceof MiddlewareClient && $transport === $oidcServices->get(PsrClient::class), 'Application PSR transport registration failed');
    $goodClient = oidcClient($issuer, $transport, $factory, $factory);
    $goodService = oidcService($transport, $factory);
    beginOidc($goodService, $goodClient, $goodSession);
    $goodVerifier = $goodSession['oidc']['code_verifier'];
    $idToken = jwtOAuth($private, 'oidc-current', $issuer, 'offline-client', new DateTimeImmutable(), ['nonce' => $goodSession['oidc']['nonce']], 'JWT');
    $tokenRequests = [];
    $goodHttp->getConfig('handler')->append(static function (RequestInterface $request) use (&$tokenRequests, $idToken): Response {
        $tokenRequests[] = $request;
        return jsonResponse(['id_token' => $idToken, 'token_type' => 'Bearer', 'refresh_token' => 'first-refresh']);
    });
    $goodHttp->getConfig('handler')->append(jsonResponse(['keys' => [$jwk]]));
    $state = $goodSession['oidc']['state'];
    checkOAuth(completeOidc($goodService, $goodClient, $goodSession, $state, 'code') === 'synthetic-subject', 'OIDC ID token verification failed');
    checkOAuth(count($tokenRequests) === 1, 'OIDC token exchange request missing');
    $oidcForm = formBody($tokenRequests[0]);
    checkOAuth($tokenRequests[0]->getMethod() === 'POST' && (string) $tokenRequests[0]->getUri() === $issuer . '/token'
        && ($oidcForm['grant_type'] ?? null) === 'authorization_code'
        && ($oidcForm['code'] ?? null) === 'code'
        && ($oidcForm['code_verifier'] ?? null) === $goodVerifier, 'OIDC exchange omitted saved PKCE verifier');
    checkOAuth(($goodSession['principal'] ?? null) === 'synthetic-subject', 'Application principal was not session bound');
    $accessAsIdSession = [];
    $accessAsIdHttp = mockHttp([$discovery]);
    $accessAsIdClient = oidcClient($issuer, $accessAsIdHttp, $factory, $factory);
    $accessAsIdService = oidcService($accessAsIdHttp, $factory);
    beginOidc($accessAsIdService, $accessAsIdClient, $accessAsIdSession);
    $accessAsId = jwtOAuth(
        $private,
        'oidc-current',
        $issuer,
        'offline-client',
        new DateTimeImmutable(),
        ['nonce' => $accessAsIdSession['oidc']['nonce']],
        'at+jwt',
    );
    $accessAsIdHttp->getConfig('handler')->append(jsonResponse(['id_token' => $accessAsId, 'token_type' => 'Bearer']));
    $accessAsIdHttp->getConfig('handler')->append(jsonResponse(['keys' => [$jwk]]));
    rejectOAuth(static function () use ($accessAsIdService, $accessAsIdClient, &$accessAsIdSession): void {
        completeOidc($accessAsIdService, $accessAsIdClient, $accessAsIdSession, $accessAsIdSession['oidc']['state'], 'code');
    }, 'Access token as ID token');
    checkOAuth($accessAsIdSession === [], 'Rejected ID-token profile retained transaction');
    rejectOAuth(static function () use ($goodService, $goodClient, &$goodSession, $state): void {
        completeOidc($goodService, $goodClient, $goodSession, $state, 'code');
    }, 'Replayed OIDC state');
    checkOAuth(! isset($goodSession['oidc']), 'Successful OIDC transaction was retained');
    checkOAuth(($goodSession['refresh_token'] ?? null) === 'first-refresh', 'OIDC refresh credential missing');
    $goodHttp->getConfig('handler')->append(jsonResponse(['access_token' => 'synthetic-refreshed', 'token_type' => 'Bearer']));
    refreshOidc($goodService, $goodClient, $goodSession, 100, 200);
    $refreshForm = formBody(lastRequest($goodHttp, 'POST', $issuer . '/token'));
    checkOAuth(($refreshForm['grant_type'] ?? null) === 'refresh_token'
        && ($refreshForm['refresh_token'] ?? null) === 'first-refresh', 'OIDC refresh request omitted credential');
    rejectOAuth(static function () use ($goodService, $goodClient, &$goodSession): void {
        refreshOidc($goodService, $goodClient, $goodSession, 200, 200);
    }, 'Expired refresh window');
    checkOAuth($goodSession === [], 'Expired refresh window retained credentials');
    clearApplicationAuth($goodSession);
    checkOAuth(! array_intersect(['oauth', 'oidc', 'principal', 'refresh_token'], array_keys($goodSession)), 'Logout retained application credentials');
    $goodSession['principal'] = 'old-principal';
    $goodSession['refresh_token'] = 'stale-refresh';
    beginOidc($goodService, $goodClient, $goodSession);
    checkOAuth(! isset($goodSession['principal']) && ! isset($goodSession['refresh_token'])
        && isset($goodSession['oidc']), 'New login retained stale credentials');
    clearApplicationAuth($goodSession);
    checkOAuth($goodSession === [], 'Logout did not remove complete credential state');

    $failedRefreshHttp = mockHttp([$discovery, jsonResponse(['error' => 'invalid_grant'])]);
    $failedRefreshClient = oidcClient($issuer, $failedRefreshHttp, $factory, $factory);
    $failedRefreshService = oidcService($failedRefreshHttp, $factory);
    $failedRefreshSession = ['principal' => 'synthetic-subject', 'refresh_token' => 'revoked-refresh'];
    rejectOAuth(static function () use ($failedRefreshService, $failedRefreshClient, &$failedRefreshSession): void {
        refreshOidc($failedRefreshService, $failedRefreshClient, $failedRefreshSession, 100, 200);
    }, 'Failed refresh');
    checkOAuth($failedRefreshSession === [], 'Failed refresh retained credentials');
    $failedForm = formBody(lastRequest($failedRefreshHttp, 'POST', $issuer . '/token'));
    checkOAuth(($failedForm['refresh_token'] ?? null) === 'revoked-refresh', 'Failed refresh did not send saved credential');

    foreach (['http://issuer.example.invalid', 'https://user@issuer.example.invalid',
        'https://user:pass@issuer.example.invalid', 'https://issuer.example.invalid/#fragment'] as $unsafeIssuer) {
        $unsafeHttp = mockHttp([]);
        rejectOAuth(static fn() => oidcClient($unsafeIssuer, $unsafeHttp, $factory, $factory), 'Insecure discovery');
        checkOAuth($unsafeHttp->getConfig('handler')->getLastRequest() === null, 'Unsafe issuer sent discovery HTTP');
    }
    $untrustedMetadata = jsonResponse([
        'issuer' => $issuer, 'authorization_endpoint' => $issuer . '/authorize',
        'token_endpoint' => $issuer . '/token', 'jwks_uri' => 'https://other.invalid/jwks',
    ]);
    rejectOAuth(static fn() => oidcClient($issuer, mockHttp([$untrustedMetadata]), $factory, $factory), 'Cross-origin JWKS metadata');
    foreach (['issuer', 'authorization_endpoint', 'token_endpoint', 'jwks_uri'] as $field) {
        foreach (['https://user@issuer.example.invalid/endpoint',
            'https://user:pass@issuer.example.invalid/endpoint',
            'https://issuer.example.invalid/endpoint#fragment'] as $unsafeUrl) {
            $metadataBody = [
                'issuer' => $issuer, 'authorization_endpoint' => $issuer . '/authorize',
                'token_endpoint' => $issuer . '/token', 'jwks_uri' => $issuer . '/jwks',
                'id_token_signing_alg_values_supported' => ['RS256'],
            ];
            $metadataBody[$field] = $unsafeUrl;
            $metadataHttp = mockHttp([jsonResponse($metadataBody)]);
            rejectOAuth(static fn() => oidcClient($issuer, $metadataHttp, $factory, $factory), 'Untrusted metadata component');
            lastRequest($metadataHttp, 'GET', $issuer . '/.well-known/openid-configuration');
            checkOAuth(count($metadataHttp->getConfig('handler')) === 0, 'Metadata rejection sent unexpected HTTP');
        }
    }
    $unavailable = mockHttp(array_fill(
        0,
        8,
        new ConnectException('offline', new Request('GET', $issuer . '/.well-known/openid-configuration')),
    ));
    rejectOAuth(static fn() => oidcClient($issuer, $unavailable, $factory, $factory), 'Unavailable discovery');
    lastRequest($unavailable, 'GET', $issuer . '/.well-known/webfinger?resource=https%3A%2F%2Fissuer.example.invalid&rel=http%3A%2F%2Fopenid.net%2Fspecs%2Fconnect%2F1.0%2Fissuer');
    $jwksSession = [];
    $jwksHttp = mockHttp([$discovery]);
    $jwksClient = oidcClient($issuer, $jwksHttp, $factory, $factory);
    $jwksService = oidcService($jwksHttp, $factory);
    beginOidc($jwksService, $jwksClient, $jwksSession);
    $jwksToken = jwtOAuth($private, 'oidc-current', $issuer, 'offline-client', new DateTimeImmutable(), ['nonce' => $jwksSession['oidc']['nonce']], 'JWT');
    $jwksHttp->getConfig('handler')->append(jsonResponse(['id_token' => $jwksToken, 'token_type' => 'Bearer']));
    $jwksHttp->getConfig('handler')->append(new ConnectException('offline', new Request('GET', $issuer . '/jwks')));
    rejectOAuth(static function () use ($jwksService, $jwksClient, &$jwksSession): void {
        completeOidc($jwksService, $jwksClient, $jwksSession, $jwksSession['oidc']['state'], 'code');
    }, 'Unavailable JWKS');
    lastRequest($jwksHttp, 'GET', $issuer . '/jwks');
    checkOAuth($jwksSession === [], 'Failed JWKS retrieval retained transaction');

    echo "PASS isolated OAuth 2.0, OIDC and JWT consumer: positive and negative offline matrix\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'FAIL OAuth/OIDC/JWT consumer: ' . $error::class . ': ' . $error->getMessage() . "\n");
    exit(1);
}
