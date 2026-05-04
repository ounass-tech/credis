<?php

require_once dirname(__FILE__) . '/../Client.php';
require_once dirname(__FILE__) . '/../IamTokenProvider.php';

use PHPUnit\Framework\TestCase;

class IamAuthTest extends TestCase
{
    private function makeIamClient(array $tlsOptions = []): Credis_Client
    {
        $defaults = [
            'iam_region'       => 'us-east-1',
            'iam_cluster_name' => 'my-cluster',
            'iam_user_id'      => 'my-user',
        ];
        return new Credis_Client(
            'my-cluster.abc.cache.amazonaws.com',
            6379,
            null, '', 0, null, null,
            array_merge($defaults, $tlsOptions)
        );
    }

    public function testIamKeysAreStrippedFromTlsOptions(): void
    {
        $client = $this->makeIamClient(['verify_peer' => true]);
        $options = $client->getTlsOptions();

        $this->assertArrayNotHasKey('iam_region', $options);
        $this->assertArrayNotHasKey('iam_cluster_name', $options);
        $this->assertArrayNotHasKey('iam_user_id', $options);
        $this->assertArrayHasKey('verify_peer', $options);
        $this->assertTrue($options['verify_peer']);
    }

    public function testTlsIsEnforcedWhenIamOptionsPresent(): void
    {
        $client = $this->makeIamClient();
        $this->assertTrue($client->isTls());
    }

    public function testMissingIamRegionThrowsException(): void
    {
        $this->expectException(CredisException::class);
        $this->expectExceptionMessageMatches('/iam_region/');
        new Credis_Client(
            'my-cluster.abc.cache.amazonaws.com', 6379,
            null, '', 0, null, null,
            ['iam_cluster_name' => 'my-cluster', 'iam_user_id' => 'my-user']
        );
    }

    public function testMissingIamClusterNameThrowsException(): void
    {
        $this->expectException(CredisException::class);
        $this->expectExceptionMessageMatches('/iam_cluster_name/');
        new Credis_Client(
            'my-cluster.abc.cache.amazonaws.com', 6379,
            null, '', 0, null, null,
            ['iam_region' => 'us-east-1', 'iam_user_id' => 'my-user']
        );
    }

    public function testMissingIamUserIdThrowsException(): void
    {
        $this->expectException(CredisException::class);
        $this->expectExceptionMessageMatches('/iam_user_id/');
        new Credis_Client(
            'my-cluster.abc.cache.amazonaws.com', 6379,
            null, '', 0, null, null,
            ['iam_region' => 'us-east-1', 'iam_cluster_name' => 'my-cluster']
        );
    }

    public function testStaticPasswordAuthUnaffectedWithoutIamOptions(): void
    {
        $client = new Credis_Client('localhost', 6379, null, '', 0, 'mypassword');
        $this->assertFalse($client->isTls());
        $this->assertInstanceOf(Credis_Client::class, $client);
    }

    public function testNoExceptionWhenNoTlsOptionsGiven(): void
    {
        $client = new Credis_Client('localhost', 6379);
        $this->assertInstanceOf(Credis_Client::class, $client);
    }

    public function testIamTokenProviderIsInstantiatedOnIamOptions(): void
    {
        $client = $this->makeIamClient();
        $ref = new ReflectionProperty(Credis_Client::class, 'iamTokenProvider');
        $ref->setAccessible(true);
        $this->assertInstanceOf(Credis_IamTokenProvider::class, $ref->getValue($client));
    }

    public function testAutoRefreshTriggeredWhenTokenExpired(): void
    {
        $client = $this->makeIamClient();

        $mockProvider = $this->createMock(Credis_IamTokenProvider::class);
        $mockProvider->expects($this->once())
            ->method('isExpired')
            ->willReturn(true);
        $mockProvider->expects($this->once())
            ->method('getAuthToken')
            ->willReturn(['my-user', 'fresh-token']);

        $ref = new ReflectionProperty(Credis_Client::class, 'iamTokenProvider');
        $ref->setAccessible(true);
        $ref->setValue($client, $mockProvider);

        $connRef = new ReflectionProperty(Credis_Client::class, 'connected');
        $connRef->setAccessible(true);
        $connRef->setValue($client, true);

        try {
            $client->get('somekey');
        } catch (\Throwable $e) {
            // expected: no real connection
        }
    }

    public function testNoRefreshWhenTokenNotExpired(): void
    {
        $client = $this->makeIamClient();

        $mockProvider = $this->createMock(Credis_IamTokenProvider::class);
        $mockProvider->expects($this->once())
            ->method('isExpired')
            ->willReturn(false);
        $mockProvider->expects($this->never())
            ->method('getAuthToken');

        $ref = new ReflectionProperty(Credis_Client::class, 'iamTokenProvider');
        $ref->setAccessible(true);
        $ref->setValue($client, $mockProvider);

        $connRef = new ReflectionProperty(Credis_Client::class, 'connected');
        $connRef->setAccessible(true);
        $connRef->setValue($client, true);

        try {
            $client->get('somekey');
        } catch (\Throwable $e) {
            // expected: no real connection
        }
    }
}
