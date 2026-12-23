<?php
declare(strict_types=1);

namespace Thamey\OpenId\Test;

use Cake\Cache\Cache;
use Cake\Core\Configure;
use Cake\Http\Client;
use Cake\Http\Client\Response;
use Cake\I18n\DateTime;
use Firebase\JWT\JWT;
use OpenSSLAsymmetricKey;

/**
 * An OpenID Provider faked with mocked HTTP responses and its own test keys.
 */
class FakeProvider
{
    public const ISSUER = 'https://op.test';
    public const CLIENT_ID = 'client';

    private static ?OpenSSLAsymmetricKey $key = null;

    public static function configure(): void
    {
        Cache::clear('default');
        Client::clearMockResponses();
        Configure::write('App.fullBaseUrl', 'https://app.test');
        Configure::write('OpenId', [
            'providers' => ['default' => [
                'issuer' => self::ISSUER,
                'clientId' => self::CLIENT_ID,
                'clientSecret' => 'secret',
            ]],
        ]);
    }

    /**
     * @param array<string, mixed> $document Values overriding the discovery document.
     */
    public static function mockMetadata(array $document = [], ?string $kid = 'k1'): void
    {
        self::mock('GET', self::ISSUER . '/.well-known/openid-configuration', $document + [
            'issuer' => self::ISSUER,
            'authorization_endpoint' => self::ISSUER . '/authorize',
            'token_endpoint' => self::ISSUER . '/token',
            'userinfo_endpoint' => self::ISSUER . '/userinfo',
            'end_session_endpoint' => self::ISSUER . '/logout',
            'jwks_uri' => self::ISSUER . '/jwks',
            'authorization_response_iss_parameter_supported' => true,
        ]);
        self::mock('GET', self::ISSUER . '/jwks', ['keys' => [self::jwk($kid)]]);
    }

    /**
     * @return array<string, string>
     */
    public static function jwk(?string $kid = 'k1'): array
    {
        $details = openssl_pkey_get_details(self::key());

        return array_filter([
            'kty' => 'RSA',
            'use' => 'sig',
            'kid' => $kid,
            'n' => JWT::urlsafeB64Encode($details['rsa']['n']),
            'e' => JWT::urlsafeB64Encode($details['rsa']['e']),
        ]);
    }

    /**
     * @param array<mixed> $body JSON body.
     */
    public static function mock(string $method, string $url, array $body, int $status = 200): void
    {
        Client::addMockResponse($method, $url, new Response(
            ['HTTP/1.1 ' . $status, 'Content-Type: application/json'],
            (string)json_encode($body),
        ));
    }

    /**
     * @param array<string, mixed> $claims Claims; `null` values remove the default.
     */
    public static function token(array $claims = [], string $kid = 'k1'): string
    {
        $now = DateTime::now()->getTimestamp();
        $claims += [
            'iss' => self::ISSUER,
            'aud' => self::CLIENT_ID,
            'sub' => 'alice',
            'iat' => $now,
            'exp' => $now + 300,
        ];

        return JWT::encode(array_filter($claims, fn($v) => $v !== null), self::key(), 'RS256', $kid);
    }

    /**
     * @param array<string, mixed> $claims Claims.
     */
    public static function logoutToken(array $claims = []): string
    {
        return self::token($claims + [
            'jti' => 'j1',
            'events' => ['http://schemas.openid.net/event/backchannel-logout' => (object)[]],
        ]);
    }

    private static function key(): OpenSSLAsymmetricKey
    {
        return self::$key ??= openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    }
}
