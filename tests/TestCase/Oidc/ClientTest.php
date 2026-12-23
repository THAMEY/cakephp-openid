<?php
declare(strict_types=1);

namespace Thamey\OpenId\Test\TestCase\Oidc;

use Cake\Http\Client;
use Cake\Http\Client\Request;
use Cake\Http\Client\Response;
use Cake\TestSuite\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use Thamey\OpenId\Oidc\AuthorizationRequest;
use Thamey\OpenId\Oidc\OidcException;
use Thamey\OpenId\Oidc\TokenClient;
use Thamey\OpenId\Test\FakeProvider;

class ClientTest extends TestCase
{
    public function testAuthorizationRequestUsesPkce(): void
    {
        $request = new AuthorizationRequest('https://op.test/a?x=1', 'client', 'https://app.test/cb', ['email']);
        parse_str((string)parse_url($request->url, PHP_URL_QUERY), $query);

        $this->assertSame('openid email', $query['scope']);
        $this->assertSame($request->state, $query['state']);
        $this->assertSame('S256', $query['code_challenge_method']);
        $this->assertSame(
            rtrim(strtr(base64_encode(hash('sha256', $request->verifier, true)), '+/', '-_'), '='),
            $query['code_challenge'],
        );
        $this->assertSame(43, strlen($request->verifier));
    }

    #[TestWith(['client_secret_basic', 'Basic aWQ6cyUzQQ==', false, false])]
    #[TestWith(['client_secret_post', '', true, true])]
    #[TestWith(['none', '', true, false])]
    public function testClientAuthentication(string $method, string $header, bool $id, bool $secret): void
    {
        Client::clearMockResponses();
        $sent = null;
        Client::addMockResponse('POST', 'https://op.test/token', new Response(['HTTP/1.1 200'], '{"id_token":"t"}'), [
            'match' => function (Request $request) use (&$sent): bool {
                $sent = $request;

                return true;
            },
        ]);

        (new TokenClient('id', 's:', $method))->exchangeCode('https://op.test/token', 'c', 'https://r', 'v');

        parse_str((string)$sent->getBody(), $body);
        $this->assertSame($header, $sent->getHeaderLine('Authorization'));
        $this->assertSame($id, isset($body['client_id']));
        $this->assertSame($secret, isset($body['client_secret']));
        $this->assertSame('v', $body['code_verifier']);
    }

    #[TestWith([400, 'op_error'])]
    #[TestWith([503, 'provider_unavailable'])]
    #[TestWith([200, 'token_invalid'])]
    public function testTokenEndpointFailures(int $status, string $code): void
    {
        Client::clearMockResponses();
        FakeProvider::mock('POST', 'https://op.test/token', [], $status);

        try {
            (new TokenClient('id', 's'))->exchangeCode('https://op.test/token', 'c', 'https://r', 'v');
            $this->fail();
        } catch (OidcException $e) {
            $this->assertSame($code, $e->failureCode);
        }
    }
}
