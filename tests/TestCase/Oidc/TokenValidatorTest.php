<?php
declare(strict_types=1);

namespace Thamey\OpenId\Test\TestCase\Oidc;

use Cake\Cache\Cache;
use Cake\Chronos\Chronos;
use Cake\Http\Client;
use Cake\TestSuite\TestCase;
use Firebase\JWT\JWT;
use PHPUnit\Framework\Attributes\DataProvider;
use Thamey\OpenId\Oidc\OidcException;
use Thamey\OpenId\OpenIdConfig;
use Thamey\OpenId\Test\FakeProvider;

class TokenValidatorTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Chronos::setTestNow();
        Chronos::setTestNow(Chronos::now());
        FakeProvider::configure();
        FakeProvider::mockMetadata();
    }

    public function testValidIdToken(): void
    {
        $claims = $this->validate(FakeProvider::token(['nonce' => 'n', 'aud' => ['client', 'x'], 'azp' => 'client']));

        $this->assertSame('alice', $claims['sub']);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function invalidClaims(): array
    {
        $now = time();

        return [
            'issuer' => [['iss' => 'https://evil.test']],
            'audience' => [['aud' => 'other']],
            'azp' => [['azp' => 'other']],
            'several audiences without azp' => [['aud' => ['client', 'x']]],
            'nonce' => [['nonce' => 'other']],
            'no nonce' => [['nonce' => null]],
            'expired' => [['exp' => $now - 120]],
            'no exp' => [['exp' => null]],
            'no iat' => [['iat' => null]],
            'future iat' => [['iat' => $now + 120, 'nbf' => $now - 1]],
            'no sub' => [['sub' => null]],
        ];
    }

    /**
     * @param array<string, mixed> $claims
     */
    #[DataProvider('invalidClaims')]
    public function testInvalidIdToken(array $claims): void
    {
        $this->assertRejected(FakeProvider::token($claims + ['nonce' => 'n']));
    }

    public function testDisallowedAlgorithms(): void
    {
        $this->assertRejected(JWT::encode(['nonce' => 'n'], str_repeat('s', 64), 'HS256', 'k1'));
        $this->assertRejected('eyJhbGciOiJub25lIn0.e30.');
        $this->assertRejected('garbage');
    }

    public function testBadSignature(): void
    {
        [$header, , $signature] = explode('.', FakeProvider::token(['nonce' => 'n']));
        [, $payload] = explode('.', FakeProvider::token(['nonce' => 'n', 'sub' => 'mallory']));

        $this->assertRejected("$header.$payload.$signature");
    }

    public function testUnknownKidReloadsJwksAtMostOncePerMinute(): void
    {
        $this->validate(FakeProvider::token(['nonce' => 'n']));
        // The provider rotates its key after the JWKS has been cached.
        Client::clearMockResponses();
        FakeProvider::mockMetadata(kid: 'k2');
        $this->validate(FakeProvider::token(['nonce' => 'n'], 'k2'));

        Client::clearMockResponses();
        FakeProvider::mockMetadata(kid: 'k3');
        $token = FakeProvider::token(['nonce' => 'n'], 'k3');
        $this->assertRejected($token);
        Chronos::setTestNow(Chronos::now()->addSeconds(61));
        $this->validate(FakeProvider::token(['nonce' => 'n'], 'k3'));
    }

    public function testDiscoveryProblemsAreNotCached(): void
    {
        foreach (
            [
                ['issuer' => 'https://evil.test'],
                ['token_endpoint' => 'http://op.test/token'],
            ] as $document
        ) {
            Client::clearMockResponses();
            FakeProvider::mockMetadata($document);
            try {
                (new OpenIdConfig())->metadata()->endpoint('token_endpoint');
                $this->fail();
            } catch (OidcException $e) {
                $this->assertSame('provider_unavailable', $e->failureCode);
            }
        }
        Client::clearMockResponses();
        FakeProvider::mockMetadata();

        $this->assertSame('https://op.test/token', (new OpenIdConfig())->metadata()->endpoint('token_endpoint'));
        Cache::clear('default');
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function invalidLogoutClaims(): array
    {
        return [
            'nonce' => [['nonce' => 'n']],
            'no events' => [['events' => null]],
            'other event' => [['events' => ['x' => (object)[]]]],
            'no jti' => [['jti' => null]],
            'neither sub nor sid' => [['sub' => null]],
        ];
    }

    /**
     * @param array<string, mixed> $claims
     */
    #[DataProvider('invalidLogoutClaims')]
    public function testInvalidLogoutToken(array $claims): void
    {
        $this->expectException(OidcException::class);
        (new OpenIdConfig())->tokenValidator((new OpenIdConfig())->metadata())
            ->validateLogoutToken(FakeProvider::logoutToken($claims));
    }

    /**
     * @return array<string, mixed>
     */
    private function validate(string $token): array
    {
        return (new OpenIdConfig())->tokenValidator((new OpenIdConfig())->metadata())->validateIdToken($token, 'n');
    }

    private function assertRejected(string $token): void
    {
        try {
            $this->validate($token);
            $this->fail('Token accepted');
        } catch (OidcException $e) {
            $this->assertSame('token_invalid', $e->failureCode);
        }
    }
}
