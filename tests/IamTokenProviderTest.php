<?php

require_once dirname(__FILE__) . '/../IamTokenProvider.php';
require_once dirname(__FILE__) . '/../Client.php';

use Aws\Credentials\Credentials;
use GuzzleHttp\Promise\Create;
use PHPUnit\Framework\TestCase;

class IamTokenProviderTest extends TestCase
{
    private function makeProvider(string $region = 'us-east-1', string $cluster = 'my-cluster', string $user = 'my-user', ?callable $credProvider = null): Credis_IamTokenProvider
    {
        if ($credProvider === null) {
            $creds = new Credentials('AKIAIOSFODNN7EXAMPLE', 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY');
            $credProvider = fn() => Create::promiseFor($creds);
        }
        return new Credis_IamTokenProvider($region, $cluster, $user, $credProvider);
    }

    public function testIsExpiredReturnsTrueForFreshInstance(): void
    {
        $provider = $this->makeProvider();
        $this->assertTrue($provider->isExpired());
    }

    public function testGetAuthTokenReturnsUsernameAndSignedToken(): void
    {
        $provider = $this->makeProvider();
        [$username, $token] = $provider->getAuthToken();

        $this->assertSame('my-user', $username);
        $this->assertStringNotContainsString('https://', $token);
        $this->assertStringContainsString('Action=connect', $token);
        $this->assertStringContainsString('User=my-user', $token);
        $this->assertStringContainsString('X-Amz-Signature', $token);
        $this->assertStringContainsString('X-Amz-Expires=900', $token);
    }

    public function testIsExpiredReturnsFalseAfterSuccessfulTokenGeneration(): void
    {
        $provider = $this->makeProvider();
        $provider->getAuthToken();
        $this->assertFalse($provider->isExpired());
    }

    public function testTokenIsCachedAndCredentialProviderCalledOnce(): void
    {
        $callCount = 0;
        $creds = new Credentials('AKIAIOSFODNN7EXAMPLE', 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY');
        $credProvider = function () use ($creds, &$callCount) {
            $callCount++;
            return Create::promiseFor($creds);
        };

        $provider = $this->makeProvider('us-east-1', 'my-cluster', 'my-user', $credProvider);
        $provider->getAuthToken();
        $provider->getAuthToken();
        $provider->getAuthToken();

        $this->assertSame(1, $callCount);
    }

    public function testSignedUrlContainsClusterHostAndRegion(): void
    {
        $provider = $this->makeProvider('eu-west-1', 'prod-cluster', 'app-user');
        [, $token] = $provider->getAuthToken();

        $this->assertStringContainsString('prod-cluster', $token);
        $this->assertStringContainsString('eu-west-1', $token);
        $this->assertStringContainsString('User=app-user', $token);
    }
}
