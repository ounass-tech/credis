# IAM Authentication for AWS ElastiCache Redis — Design Spec

**Date:** 2026-05-04
**Status:** Approved

---

## Goal

Add AWS ElastiCache Redis IAM authentication support to `Credis_Client` without breaking any existing API or behaviour. IAM tokens are generated via the AWS SDK for PHP, automatically refreshed before expiry, and activated by passing `iam_*` keys inside the existing `$tlsOptions` constructor parameter.

---

## Architecture Overview

IAM config is passed through the existing `$tlsOptions` array using an `iam_` prefix. This keeps the constructor signature unchanged — all existing callers are unaffected.

In `setTlsOptions()`, any `iam_*` keys are extracted and stored in a new `$iamOptions` property before the remaining options are forwarded to the SSL stream context. TLS is automatically enforced when IAM options are detected, because ElastiCache IAM auth requires in-transit encryption.

A new standalone class `Credis_IamTokenProvider` (in `IamTokenProvider.php`) handles all token logic, keeping `Client.php` focused and the IAM code independently testable.

### Example usage

```php
$client = new Credis_Client(
    'my-cluster.xxx.cache.amazonaws.com',
    6379,
    null, '', 0, null, null,
    [
        // standard TLS options (still work alongside IAM)
        'verify_peer'      => true,
        // IAM-specific options
        'iam_region'       => 'us-east-1',
        'iam_cluster_name' => 'my-cluster',
        'iam_user_id'      => 'my-elasticache-user',
    ]
);
```

---

## Token Generation — `Credis_IamTokenProvider`

### Responsibility

Generates and caches the short-lived SigV4-presigned auth token required by ElastiCache IAM auth. Tokens are valid for 900 seconds (15 minutes); the provider refreshes proactively when fewer than 30 seconds remain.

### AWS credential chain

Uses the AWS SDK's default credential provider chain — no explicit key/secret required. Instance profiles, environment variables (`AWS_ACCESS_KEY_ID` / `AWS_SECRET_ACCESS_KEY`), `~/.aws/credentials`, and ECS task roles all work automatically.

### Token format

The password sent to Redis AUTH is the query string of a SigV4-presigned URL for the `elasticache:Connect` action:

```
Action=connect&User=<user_id>&X-Amz-Algorithm=AWS4-HMAC-SHA256&X-Amz-Credential=...&X-Amz-Date=...&X-Amz-Expires=900&X-Amz-SignedHeaders=host&X-Amz-Signature=...
```

The Redis username is the ElastiCache `user_id`.

### Interface

```php
class Credis_IamTokenProvider {
    public function __construct(string $region, string $clusterName, string $userId);

    // Returns [username, password] ready for Redis AUTH
    public function getAuthToken(): array;

    // True when the cached token will expire within 30 seconds
    public function isExpired(): bool;
}
```

### Dependency

`composer.json` gains one new requirement: `"aws/aws-sdk-php": "^3.0"`.

---

## Changes to `Credis_Client`

### New properties on `Credis_Client`

- `$iamOptions` — associative array of extracted IAM config keys, or `null`
- `$iamTokenProvider` — `Credis_IamTokenProvider` instance, or `null`

### `setTlsOptions()`

Extract `iam_region`, `iam_cluster_name`, and `iam_user_id` from the options array before passing the remainder to the SSL context. Store them in `$this->iamOptions` and instantiate `$this->iamTokenProvider`. Enforce TLS automatically. If only `iam_*` keys are passed (no other SSL options), the remaining SSL options array will be empty — TLS is still enforced via `$this->isTls = true`, which causes `connect()` to use `stream_context_create(['ssl' => []])` (TLS with default settings, which is sufficient for ElastiCache's Amazon-issued certificate).

```php
$iamKeys = ['iam_region', 'iam_cluster_name', 'iam_user_id'];
foreach ($iamKeys as $key) {
    if (isset($options[$key])) {
        $this->iamOptions[$key] = $options[$key];
        unset($options[$key]);
    }
}
if (!empty($this->iamOptions)) {
    $this->iamTokenProvider = new Credis_IamTokenProvider(
        $this->iamOptions['iam_region'],
        $this->iamOptions['iam_cluster_name'],
        $this->iamOptions['iam_user_id']
    );
    $this->isTls = true;
}
```

### `connect()`

After the connection is established and before the existing static `auth()` call, use the IAM token when the provider is present (IAM takes priority over static password):

```php
if ($this->iamTokenProvider) {
    [$username, $token] = $this->iamTokenProvider->getAuthToken();
    $this->auth($token, $username);
} elseif ($this->authPassword) {
    $this->auth($this->authPassword, $this->authUsername);
}
```

### `__call()`

Check token expiry before every command dispatch. Re-auth transparently if the token is near expiry:

```php
if ($this->iamTokenProvider && $this->iamTokenProvider->isExpired()) {
    [$username, $token] = $this->iamTokenProvider->getAuthToken();
    $this->auth($token, $username);
}
```

The existing reconnect/retry logic already calls `connect()`, which will re-auth with a fresh token — no additional changes needed there.

---

## Error Handling

| Scenario | Behaviour |
|---|---|
| Missing required IAM key (`iam_region`, `iam_cluster_name`, `iam_user_id`) | `CredisException` thrown immediately in `setTlsOptions()` |
| AWS SDK fails to generate token (bad credentials, network) | AWS exception caught and re-thrown as `CredisException` |
| Re-auth during `__call()` fails | Exception propagates normally, same as any Redis error |

---

## Testing

### `tests/IamTokenProviderTest.php`

Unit tests for `Credis_IamTokenProvider`:
- Token generation returns correct `[username, password]` format
- `isExpired()` returns false for a fresh token and true when within 30s of expiry
- AWS SDK credential provider is invoked (mock the AWS client)
- Token is cached and not regenerated on successive `getAuthToken()` calls before expiry

### `tests/IamAuthTest.php`

Integration-style tests for `Credis_Client` with IAM:
- `iam_*` keys are stripped from the SSL context options
- TLS is auto-enforced when IAM options are present
- Missing required IAM key throws `CredisException` at construction
- Re-auth is triggered when `isExpired()` returns true before a command
- Static password auth still works when no IAM options are provided (regression check)

---

## Files Changed / Created

| File | Change |
|---|---|
| `IamTokenProvider.php` | New — `Credis_IamTokenProvider` class |
| `Client.php` | Modified — `setTlsOptions()`, `connect()`, `__call()`, new properties |
| `composer.json` | Modified — add `aws/aws-sdk-php: ^3.0` |
| `tests/IamTokenProviderTest.php` | New — unit tests |
| `tests/IamAuthTest.php` | New — integration-style tests |
