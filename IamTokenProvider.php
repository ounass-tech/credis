<?php

use Aws\Credentials\CredentialProvider;
use Aws\Signature\SignatureV4;
use GuzzleHttp\Psr7\Request;

class Credis_IamTokenProvider
{
    private string $region;
    private string $clusterName;
    private string $userId;
    /** @var callable */
    private $credentialProvider;
    private ?string $cachedToken = null;
    private int $tokenExpiry = 0;

    private const TOKEN_LIFETIME = 900;
    private const REFRESH_BUFFER = 30;

    public function __construct(string $region, string $clusterName, string $userId, ?callable $credentialProvider = null)
    {
        $this->region = $region;
        $this->clusterName = $clusterName;
        $this->userId = $userId;
        $this->credentialProvider = $credentialProvider ?? CredentialProvider::defaultProvider();
    }

    public function getAuthToken(): array
    {
        if ($this->isExpired()) {
            $this->cachedToken = $this->generateToken();
            $this->tokenExpiry = time() + self::TOKEN_LIFETIME;
        }
        return [$this->userId, $this->cachedToken];
    }

    public function isExpired(): bool
    {
        return time() >= ($this->tokenExpiry - self::REFRESH_BUFFER);
    }

    private function generateToken(): string
    {
        try {
            $provider = $this->credentialProvider;
            $credentials = $provider()->wait();
            $signer = new SignatureV4('elasticache', $this->region);
            $url = "https://{$this->clusterName}/?Action=connect&User={$this->userId}";
            $request = new Request('GET', $url, ['host' => $this->clusterName]);
            $signedRequest = $signer->presign($request, $credentials, '+' . self::TOKEN_LIFETIME . ' seconds');
            $uri = $signedRequest->getUri();
            return $uri->getHost() . $uri->getPath() . '?' . $uri->getQuery();
        } catch (\Exception $e) {
            throw new CredisException('Failed to generate IAM auth token: ' . $e->getMessage(), 0, $e);
        }
    }
}
