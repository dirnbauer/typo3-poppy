<?php
declare(strict_types=1);
namespace Webconsulting\Poppy\Tests\Unit;

use Firebase\JWT\JWT;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Webconsulting\Poppy\Content\PublishedKnowledge;
use Webconsulting\Poppy\Protocol\Documents;
use Webconsulting\Poppy\Protocol\ProtocolError;
use Webconsulting\Poppy\Security\ProofVerifier;
use Webconsulting\Poppy\Storage\StateStore;

final class MemoryState extends StateStore
{
    private array $used = [];
    public function __construct() {}
    public function claim(string $key, int $expires, string $error): void
    {
        if (isset($this->used[$key])) { throw new ProtocolError($error); }
        $this->used[$key] = true;
    }
}
final class ProtocolTest extends TestCase
{
    private ProofVerifier $verifier;
    private string $private = '';
    private array $jwk;
    private const CLIENT = 'https://agent.example/agent.json';
    private const ENDPOINT = 'https://company.example/poppy/token';

    protected function setUp(): void
    {
        $this->verifier = new ProofVerifier(new MemoryState());
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        openssl_pkey_export($key, $this->private);
        $details = openssl_pkey_get_details($key)['ec'];
        $this->jwk = ['kty' => 'EC', 'crv' => 'P-256', 'x' => ProofVerifier::base64url($details['x']),
            'y' => ProofVerifier::base64url($details['y']), 'alg' => 'ES256', 'kid' => 'one'];
    }
    private function assertion(array $overrides = [], string $typ = 'JWT'): string
    {
        return JWT::encode(array_replace(['iss' => self::CLIENT, 'sub' => 'usr_opaque', 'aud' => self::ENDPOINT,
            'iat' => time(), 'exp' => time() + 60, 'jti' => ProofVerifier::base64url(random_bytes(24))], $overrides),
            $this->private, 'ES256', 'one', ['typ' => $typ]);
    }
    private function check(string $jwt, bool $client = false): array
    {
        return $this->verifier->assertion($jwt, ['keys' => [$this->jwk]], self::CLIENT, self::ENDPOINT, $client);
    }
    public function testValidSessionAssertion(): void { self::assertSame('usr_opaque', $this->check($this->assertion())['sub']); }
    public function testValidClientAssertion(): void { self::assertSame(self::CLIENT, $this->check($this->assertion(['sub' => self::CLIENT]), true)['sub']); }
    public function testAssertionReplayIsRejected(): void
    {
        $jwt = $this->assertion(); $this->check($jwt);
        $this->expectExceptionMessage('invalid_grant'); $this->check($jwt);
    }
    public static function invalidClaims(): array
    {
        return ['issuer' => [['iss' => 'https://evil.example']], 'audience' => [['aud' => 'https://evil.example']],
            'array audience' => [['aud' => [self::ENDPOINT]]], 'no user' => [['sub' => '']],
            'user type' => [['sub' => 123]], 'expiry type' => [['exp' => '1799999999']],
            'short nonce' => [['jti' => 'small']], 'lifetime' => [['exp' => time() + 600]],
            'expired' => [['iat' => time() - 90, 'exp' => time() - 1]], 'future' => [['iat' => time() + 30]]];
    }
    #[DataProvider('invalidClaims')]
    public function testInvalidClaims(array $overrides): void
    {
        $this->expectExceptionMessage('invalid_grant'); $this->check($this->assertion($overrides));
    }
    public function testBrowserAssertionCannotStartSession(): void
    {
        $this->expectExceptionMessage('invalid_grant'); $this->check($this->assertion([], 'poppy-browser+jwt'));
    }
    public function testClientSubjectMustBeClient(): void
    {
        $this->expectExceptionMessage('invalid_client'); $this->check($this->assertion(), true);
    }
    private function dpop(array $overrides = []): string
    {
        return JWT::encode(array_replace(['htm' => 'GET', 'htu' => 'https://company.example/poppy/knowledge',
            'iat' => time(), 'jti' => ProofVerifier::base64url(random_bytes(24)),
            'ath' => ProofVerifier::base64url(hash('sha256', 'token', true))], $overrides),
            $this->private, 'ES256', null, ['typ' => 'dpop+jwt', 'jwk' => $this->jwk]);
    }
    public function testDpopBindsKeyMethodUrlAndToken(): void
    {
        self::assertSame(ProofVerifier::thumbprint($this->jwk), $this->verifier->dpop($this->dpop(), 'GET',
            'https://company.example/poppy/knowledge', 'token', ProofVerifier::thumbprint($this->jwk)));
    }
    public function testDpopReplayRejected(): void
    {
        $jwt = $this->dpop(); $this->verifier->dpop($jwt, 'GET', 'https://company.example/poppy/knowledge', 'token');
        $this->expectExceptionMessage('invalid_dpop_proof'); $this->verifier->dpop($jwt, 'GET', 'https://company.example/poppy/knowledge', 'token');
    }
    public static function invalidProofs(): array
    {
        return ['method' => [['htm' => 'POST']], 'url' => [['htu' => 'https://evil.example']],
            'query included' => [['htu' => 'https://company.example/poppy/knowledge?topic=poppy']],
            'token hash' => [['ath' => 'wrong']], 'missing hash' => [['ath' => null]],
            'old' => [['iat' => time() - 100]], 'future' => [['iat' => time() + 100]], 'jti' => [['jti' => '']]];
    }
    #[DataProvider('invalidProofs')]
    public function testInvalidDpop(array $overrides): void
    {
        $this->expectExceptionMessage('invalid_dpop_proof');
        $this->verifier->dpop($this->dpop($overrides), 'GET', 'https://company.example/poppy/knowledge', 'token');
    }
    public function testWrongDpopKeyRejected(): void
    {
        $this->expectExceptionMessage('invalid_dpop_proof');
        $this->verifier->dpop($this->dpop(), 'GET', 'https://company.example/poppy/knowledge', 'token', 'another-key');
    }
    public function testPrivateAndSymmetricKeysRejected(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        ProofVerifier::publicKey($this->jwk + ['d' => 'secret']);
    }
    public function testSymmetricKeyRejected(): void
    {
        $this->expectException(\UnexpectedValueException::class); ProofVerifier::publicKey(['kty' => 'oct', 'alg' => 'HS256', 'k' => 'secret']);
    }
    public function testThumbprintIgnoresMetadataAndOrder(): void
    {
        self::assertSame(ProofVerifier::thumbprint($this->jwk), ProofVerifier::thumbprint(array_reverse($this->jwk) + ['use' => 'sig']));
    }
    public function testDiscoveryOnlyAdvertisesImplementedChannels(): void
    {
        $d = Documents::discovery('https://company.example', 'Company');
        self::assertSame('0.1', $d['protocol_version']); self::assertSame('company.example', $d['organization']['domain']);
        self::assertEquals(new \stdClass(), $d['web']); self::assertArrayNotHasKey('agent', $d);
        self::assertSame(['issuer' => 'https://company.example/poppy'], $d['auth']);
        self::assertSame('openapi', $d['apis'][0]['type']);
    }
    public function testIssuerMetadataIsReciprocal(): void
    {
        $m = Documents::oauth('https://company.example');
        self::assertSame(['company.example'], $m['poppy_domains']); self::assertArrayNotHasKey('authorization_endpoint', $m);
    }
    public function testOpenApiHasProofAndTopicContract(): void
    {
        $api = Documents::openapi('https://company.example', ['poppy', 'pi-durable']);
        self::assertSame(['poppy', 'pi-durable'], $api['paths']['/poppy/knowledge']['get']['parameters'][0]['schema']['enum']);
        self::assertSame('DPoP', $api['components']['securitySchemes']['DPoPSession']['scheme']);
    }
    public static function protectedRecords(): array
    {
        return ['hidden' => [['hidden' => 1]], 'deleted' => [['deleted' => 1]], 'workspace' => [['t3ver_wsid' => 1]],
            'login' => [['fe_group' => '-2']], 'group' => [['fe_group' => '1']], 'paid' => [['tx_x402_paywall_enabled' => 1]],
            'scheduled' => [['starttime' => time() + 60]], 'expired' => [['endtime' => time() - 60]]];
    }
    #[DataProvider('protectedRecords')]
    public function testPrivateRecordsNeverBecomeKnowledge(array $row): void { self::assertFalse(PublishedKnowledge::visible($row)); }
    public function testPublicTextConversion(): void
    {
        self::assertTrue(PublishedKnowledge::visible([]));
        self::assertSame("One & two\nThree", PublishedKnowledge::plainText('<p>One &amp; two</p><p>Three</p><script>secret</script>'));
    }
}
