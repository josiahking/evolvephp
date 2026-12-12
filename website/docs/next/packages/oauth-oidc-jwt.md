---
title: OAuth 2.0, OIDC and JWT compatibility
description: Compose optional upstream authentication and token libraries with application-owned policy.
---

# OAuth 2.0, OIDC and JWT compatibility

An EvolvePHP 2 application can use `league/oauth2-client:2.10.0`, `facile-it/php-openid-client:1.0.0` and `lcobucci/jwt:5.7.0` as optional upstream libraries. They are not EvolvePHP packages or automatically registered services. The isolated consumer also pins the OIDC library's JOSE dependency `web-token/jwt-library:4.3.1`; audit the complete resolved graph and platform requirements before using a different lock. PHP 8.4 needs OpenSSL and sodium for this consumer. These examples were exercised with synthetic credentials, ephemeral keys and offline HTTP responses; they are not live Keycloak certification.

~~~text
composer require league/oauth2-client:2.10.0 facile-it/php-openid-client:1.0.0 lcobucci/jwt:5.7.0 web-token/jwt-library:4.3.1 guzzlehttp/guzzle:^8.5.2
~~~

The isolated checker is `tools/validate-oauth-oidc-jwt-compatibility.php`. Set `EVOLVE_OAUTH_OIDC_JWT_CONSUMER_AUTOLOAD` to an independent consumer's `vendor/autoload.php`. The checker rejects the development autoloader, checks installed versions and origins, and uses `tools/fixtures/oauth-oidc-jwt-consumer.php` for application-owned composition. Neither script is a production identity provider.

## Authorization code and client credentials

The application supplies a configured Guzzle transport and a trusted provider endpoint set. Use TLS verification, finite timeouts, and a fixed allowlist of authorization, token and user-info origins. Do not derive these endpoints from a callback parameter. The companion fixture's `beginOAuth()` uses the upstream `GenericProvider` with S256 PKCE and places state and code verifier in the current browser session. `completeOAuth()` consumes that transaction before exchanging the code, restores the verifier through upstream `setPkceCode()`, then clears it. Resolve a fresh provider for the callback; the saved browser transaction carries the verifier across provider instances. Session storage and cookie protection belong to the host application.

~~~php
<?php

use GuzzleHttp\Client;
use Evolve\Core\Container\ServiceLifetime;
use Evolve\Core\Container\ServiceRegistry;
use League\OAuth2\Client\Provider\GenericProvider;

$transport = new Client(['timeout' => 5.0, 'verify' => true, 'allow_redirects' => false]);
$providerOptions = [
    'clientId' => $configuredClientId,
    'clientSecret' => $resolvedClientSecret,
    'redirectUri' => 'https://app.example.invalid/callback',
    'urlAuthorize' => $trustedIssuer . '/authorize',
    'urlAccessToken' => $trustedIssuer . '/token',
    'urlResourceOwnerDetails' => $trustedIssuer . '/userinfo',
    'pkceMethod' => GenericProvider::PKCE_METHOD_S256,
];
$services = new ServiceRegistry();
$services->register(GenericProvider::class, ServiceLifetime::Transient,
    static fn(): GenericProvider => new GenericProvider($providerOptions, ['httpClient' => $transport]));
$container = $services->freeze();
$redirect = beginOAuth($container->get(GenericProvider::class), $browserSession);
// Redirect only to the configured authorization origin.
// On the callback, resolve another provider and pass parsed state and code:
// completeOAuth($container->get(GenericProvider::class), $browserSession, $state, $code);
~~~

`clientCredentials($provider)` exercises the upstream client-credentials grant separately for server-to-server use. It does not establish a browser identity. Restrict its scope and storage separately from the authorization-code transaction.

## OpenID Connect authentication

Use a fixed HTTPS issuer without user information or a fragment. The fixture's `oidcClient()` configures upstream discovery and JWKS builders with the same explicit PSR-18 transport and PSR-17 factory, checks the exact discovered issuer, and requires authorization, token and JWKS endpoints on the same HTTPS origin without user information or fragments. In production, restrict the transport's destination host and resolved addresses too, including redirects and DNS changes. Discovery and JWKS failures must fail closed. Keep trusted issuer metadata and key cache lifetimes bounded; refresh keys through the provider rather than accepting a token-supplied key URL.

~~~php
<?php

use Nyholm\Psr7\Factory\Psr17Factory;
use Evolve\Core\Container\ServiceLifetime;
use Evolve\Core\Container\ServiceRegistry;
use Evolve\Http\Client\MiddlewareClient;
use GuzzleHttp\Client;
use Psr\Http\Client\ClientInterface;

$transport = new Client(['timeout' => 5.0, 'verify' => true, 'allow_redirects' => false]);
$factory = new Psr17Factory();
$services = new ServiceRegistry();
$services->register(ClientInterface::class, ServiceLifetime::Application,
    static fn(): ClientInterface => new MiddlewareClient($transport));
$http = $services->freeze()->get(ClientInterface::class);
$oidcClient = oidcClient($trustedIssuer, $http, $factory, $factory);
$oidcService = oidcService($http, $factory);
$redirect = beginOidc($oidcService, $oidcClient, $browserSession);
// At the callback, pass the parsed state and code to completeOidc().
~~~

`beginOidc()` binds random state, nonce and S256 PKCE verifier to one browser session. `completeOidc()` burns the transaction before network I/O, verifies state before calling the upstream callback, and requires the upstream validated ID token to contain a subject and a nonce equal to the saved transaction. The upstream verifier checks the ID token's issuer, audience, signature and time against trusted metadata and JWKS. The explicit nonce check also rejects an absent nonce. Treat the resulting subject as authentication only; grant application roles and permissions using application policy. Never use an ID token as an API access token.

Starting a new browser login removes any prior principal and refresh credential. `refreshOidc()` allows an explicit refresh only while an application-defined session deadline remains active. A failed refresh or expired refresh window clears application authentication. `clearApplicationAuth()` removes the local OAuth and OIDC transactions, principal and refresh credential for logout; any provider end-session call, token revocation and cross-device logout need separate provider-specific integration and live verification. Regenerate the host session identifier after login, protect cookies, and avoid logging codes or tokens.

## JWT protected resources

For a protected API, validate an access token against its own trusted issuer, resource audience and authorized scopes. This sample access-token profile requires the signed `at+jwt` type and a resource audience; the OIDC ID-token profile requires `JWT` and the OIDC client audience. Confirm that a real provider issues these profiles before adopting this sample. The fixture's `validateResourceToken()` selects a configured public key by `kid`, permits only RS256, and applies Lcobucci's `SignedWith`, `IssuedBy`, `PermittedFor` and `StrictValidAt` constraints. It requires issued-at, not-before and expiration. `authorizeResource()` accepts only a string scope claim and checks an application-required scope; the caller must also enforce tenant and resource ownership.

The offline checker accepts a second trusted key during rotation, rejects a removed or unknown key, and rejects bad signatures, unsecured tokens, algorithm confusion, wrong issuer or audience, expired and future tokens, and missing scope. Production key rotation should use a trusted JWKS endpoint with a bounded cache and a fail-closed refresh policy; the offline OIDC check exercises upstream JWKS retrieval and its failure path. Do not use the transitive `web-token/jwt-unsecured` package to accept unsecured tokens.

No live Keycloak 26.8.2 service, provider logout, revocation, network policy or production JWKS rotation was tested in this compatibility check.
