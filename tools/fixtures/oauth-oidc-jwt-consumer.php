<?php

declare(strict_types=1);

use Facile\JoseVerifier\JWK\JwksProviderBuilder;
use Facile\OpenIDClient\Client\ClientBuilder;
use Facile\OpenIDClient\Client\ClientInterface as OidcClient;
use Facile\OpenIDClient\Client\Metadata\ClientMetadata;
use Facile\OpenIDClient\Issuer\IssuerBuilder;
use Facile\OpenIDClient\Issuer\Metadata\Provider\MetadataProviderBuilder;
use Facile\OpenIDClient\Service\AuthorizationService;
use Facile\OpenIDClient\Service\Builder\AuthorizationServiceBuilder;
use Facile\OpenIDClient\Session\AuthSession;
use Lcobucci\JWT\Configuration;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Signer\Rsa\Sha256;
use Lcobucci\JWT\UnencryptedToken;
use Lcobucci\JWT\Validation\Constraint\IssuedBy;
use Lcobucci\JWT\Validation\Constraint\PermittedFor;
use Lcobucci\JWT\Validation\Constraint\SignedWith;
use Lcobucci\JWT\Validation\Constraint\StrictValidAt;
use League\OAuth2\Client\Provider\GenericProvider;
use Nyholm\Psr7\ServerRequest;
use Psr\Clock\ClockInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\UriFactoryInterface;

/** The caller owns this array as one browser session, never a static or process-global store. */
/** @param array<string, mixed> $session */
function beginOAuth(GenericProvider $provider, array &$session): string
{
    unset($session['principal'], $session['refresh_token']);
    $url = $provider->getAuthorizationUrl();
    $session['oauth'] = ['state' => $provider->getState(), 'verifier' => $provider->getPkceCode()];
    return $url;
}

/** @param array<string, mixed> $session */
function completeOAuth(GenericProvider $provider, array &$session, ?string $state, ?string $code): void
{
    $transaction = $session['oauth'] ?? null;
    unset($session['oauth']); // Consume before network I/O, including failed exchanges.
    if (! is_array($transaction) || ! is_string($state) || $state === ''
        || ! is_string($transaction['state'] ?? null)
        || ! hash_equals($transaction['state'], $state)
        || ! is_string($transaction['verifier'] ?? null) || $transaction['verifier'] === ''
        || ! is_string($code) || $code === '') {
        throw new RuntimeException('OAuth callback rejected');
    }
    $provider->setPkceCode($transaction['verifier']);
    try {
        $token = $provider->getAccessToken('authorization_code', ['code' => $code]);
    } finally {
        $provider->setPkceCode('');
    }
    if ($token->getToken() === '') {
        throw new RuntimeException('OAuth exchange rejected');
    }
}

/** Server-to-server only; the application must decide where this credential is allowed. */
function clientCredentials(GenericProvider $provider): void
{
    if ($provider->getAccessToken('client_credentials')->getToken() === '') {
        throw new RuntimeException('Client credentials exchange rejected');
    }
}

/** Discovery is restricted to a configured HTTPS issuer and a caller-supplied PSR transport. */
function oidcClient(string $trustedIssuer, ClientInterface $http, RequestFactoryInterface $requests, UriFactoryInterface $uris): OidcClient
{
    if (! isTrustedOidcEndpoint($trustedIssuer, $trustedIssuer)) {
        throw new InvalidArgumentException('Trusted issuer must use HTTPS');
    }
    $metadata = (new MetadataProviderBuilder())
        ->setHttpClient($http)->setRequestFactory($requests)->setUriFactory($uris);
    $jwks = (new JwksProviderBuilder())->withHttpClient($http)->withRequestFactory($requests);
    $issuer = (new IssuerBuilder())->setMetadataProviderBuilder($metadata)->setJwksProviderBuilder($jwks)->build($trustedIssuer);
    $remote = $issuer->getMetadata();
    if ($remote->getIssuer() !== $trustedIssuer
        || ! isTrustedOidcEndpoint($trustedIssuer, $remote->getAuthorizationEndpoint())
        || ! isTrustedOidcEndpoint($trustedIssuer, (string) $remote->getTokenEndpoint())
        || ! isTrustedOidcEndpoint($trustedIssuer, $remote->getJwksUri())) {
        throw new RuntimeException('Untrusted issuer metadata');
    }
    return (new ClientBuilder())
        ->setIssuer($issuer)
        ->setClientMetadata(new ClientMetadata('offline-client', [
            'client_secret' => 'offline-synthetic-secret',
            'redirect_uris' => ['https://app.example.invalid/callback'],
            'id_token_signed_response_alg' => 'RS256',
        ]))
        ->setHttpClient($http)
        ->build();
}

function isTrustedOidcEndpoint(string $issuer, string $endpoint): bool
{
    $base = parse_url($issuer);
    $target = parse_url($endpoint);
    return is_array($base) && is_array($target)
        && ($base['scheme'] ?? null) === 'https' && ($target['scheme'] ?? null) === 'https'
        && isset($base['host'], $target['host'])
        && $base['host'] === $target['host']
        && ($base['port'] ?? 443) === ($target['port'] ?? 443)
        && ! isset($base['user']) && ! isset($base['pass']) && ! isset($base['fragment'])
        && ! isset($target['user']) && ! isset($target['pass']) && ! isset($target['fragment']);
}

function oidcService(ClientInterface $http, RequestFactoryInterface $requests): AuthorizationService
{
    $builder = new AuthorizationServiceBuilder();
    $builder->setHttpClient($http)->setRequestFactory($requests);
    return $builder->build();
}

/** @param array<string, mixed> $session */
function beginOidc(AuthorizationService $service, OidcClient $client, array &$session): string
{
    unset($session['principal'], $session['refresh_token']);
    $state = bin2hex(random_bytes(24));
    $nonce = bin2hex(random_bytes(24));
    $verifier = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    $session['oidc'] = ['state' => $state, 'nonce' => $nonce, 'code_verifier' => $verifier];
    return $service->getAuthorizationUri($client, [
        'response_type' => 'code', 'scope' => 'openid', 'state' => $state, 'nonce' => $nonce,
        'code_challenge' => $challenge, 'code_challenge_method' => 'S256',
    ]);
}

/** Return a validated subject, not an application role or permission. */
/** @param array<string, mixed> $session */
function completeOidc(AuthorizationService $service, OidcClient $client, array &$session, ?string $state, ?string $code): string
{
    $transaction = $session['oidc'] ?? null;
    unset($session['oidc']);
    if (! is_array($transaction) || ! is_string($state) || $state === ''
        || ! is_string($transaction['state'] ?? null) || ! hash_equals($transaction['state'], $state)
        || ! is_string($code) || $code === '') {
        throw new RuntimeException('OIDC callback rejected');
    }
    $authSession = AuthSession::fromArray($transaction);
    $request = new ServerRequest('GET', 'https://app.example.invalid/callback?' . http_build_query(['code' => $code, 'state' => $state]));
    $tokens = $service->callback($client, $service->getCallbackParams($request, $client), null, $authSession);
    $idToken = $tokens->getIdToken();
    if ($idToken === null) {
        throw new RuntimeException('OIDC identity rejected');
    }
    $parser = Configuration::forAsymmetricSigner(new Sha256(), InMemory::plainText('unused-signing-key'), InMemory::plainText('unused-verification-key'))->parser();
    $id = $parser->parse($idToken);
    if (! $id instanceof UnencryptedToken || $id->headers()->get('typ', null) !== 'JWT') {
        throw new RuntimeException('OIDC ID-token profile rejected');
    }
    $session['principal'] = oidcSubject($tokens->claims(), $transaction['nonce']);
    if ($tokens->getRefreshToken() !== null) {
        $session['refresh_token'] = $tokens->getRefreshToken();
    }
    return $session['principal'];
}

/** @param array<string, mixed> $claims */
function oidcSubject(array $claims, string $expectedNonce): string
{
    if (! is_string($claims['nonce'] ?? null) || ! hash_equals($expectedNonce, $claims['nonce'])) {
        throw new RuntimeException('OIDC nonce rejected');
    }
    if (! is_string($claims['sub'] ?? null) || $claims['sub'] === '') {
        throw new RuntimeException('OIDC identity rejected');
    }
    return $claims['sub'];
}

/** Refresh is an explicit application decision within a fixed session lifetime. */
/** @param array<string, mixed> $session */
function refreshOidc(AuthorizationService $service, OidcClient $client, array &$session, int $now, int $deadline): void
{
    if (! is_string($session['principal'] ?? null) || ! is_string($session['refresh_token'] ?? null)
        || $now >= $deadline) {
        clearApplicationAuth($session);
        throw new RuntimeException('Refresh not allowed');
    }
    try {
        $tokens = $service->refresh($client, $session['refresh_token']);
        if ($tokens->getAccessToken() === null) {
            throw new RuntimeException('Refresh failed');
        }
        if ($tokens->getRefreshToken() !== null) {
            $session['refresh_token'] = $tokens->getRefreshToken();
        }
    } catch (Throwable) {
        clearApplicationAuth($session);
        throw new RuntimeException('Refresh failed');
    }
}

/** @param array<string, mixed> $session */
function clearApplicationAuth(array &$session): void
{
    unset($session['oauth'], $session['oidc'], $session['principal'], $session['refresh_token']);
}

/** Access-token validation has its own audience, key set and policy, separate from OIDC ID-token validation. */
/** @param array<string, string> $trustedKeys
 *  @return array<string, mixed>
 */
function validateResourceToken(string $encoded, array $trustedKeys, string $issuer, string $audience, ClockInterface $clock): array
{
    $configuration = Configuration::forAsymmetricSigner(new Sha256(), InMemory::plainText('unused-signing-key'), InMemory::plainText('unused-verification-key'));
    try {
        $token = $configuration->parser()->parse($encoded);
        if (! $token instanceof UnencryptedToken) {
            throw new RuntimeException('Unsupported resource token');
        }
        $kid = $token->headers()->get('kid', null);
        if ($token->headers()->get('alg', null) !== 'RS256'
            || $token->headers()->get('typ', null) !== 'at+jwt'
            || ! is_string($kid) || ! isset($trustedKeys[$kid])) {
            throw new RuntimeException('Resource token profile rejected');
        }
        $valid = $configuration->validator()->validate(
            $token,
            new SignedWith(new Sha256(), InMemory::plainText($trustedKeys[$kid])),
            new IssuedBy($issuer),
            new PermittedFor($audience),
        );
        if (! $valid) {
            throw new RuntimeException('Invalid resource token');
        }
        if (! $configuration->validator()->validate($token, new StrictValidAt($clock))) {
            $expiration = $token->claims()->get('exp', null);
            $notBefore = $token->claims()->get('nbf', null);
            $issuedAt = $token->claims()->get('iat', null);
            if ($expiration instanceof DateTimeImmutable && $expiration <= $clock->now()) {
                throw new RuntimeException('Resource token expired');
            }
            if (($notBefore instanceof DateTimeImmutable && $notBefore > $clock->now())
                || ($issuedAt instanceof DateTimeImmutable && $issuedAt > $clock->now())) {
                throw new RuntimeException('Resource token not yet valid');
            }
            throw new RuntimeException('Invalid resource token time claims');
        }
        return $token->claims()->all();
    } catch (RuntimeException $error) {
        throw $error;
    } catch (Throwable) {
        throw new RuntimeException('Resource token rejected');
    }
}

/** @param array<string, mixed> $claims */
function authorizeResource(array $claims, string $requiredScope): void
{
    if (! is_string($claims['scope'] ?? null)
        || ! in_array($requiredScope, preg_split('/\s+/', trim($claims['scope'])) ?: [], true)) {
        throw new RuntimeException('Resource access denied');
    }
}
