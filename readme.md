# Fastly Plugin — Azure Key Vault Auto-Provisioning

## For Developers

The vault name and secret names are configured in
`src/extensions/custom-fastly-overrides.php`.

Current defaults:

| Setting | Value |
|---|---|
| Vault name | `kvfslystgftesteus01` |
| API key secret name | `stg-fastly-api-key` |
| Service ID secret name | `stg-fastly-service-id` |

**To change them, edit these three lines directly in the file:**

```php
const DEFAULT_VAULT_NAME        = 'kvfslystgftesteus01';
const DEFAULT_API_KEY_SECRET    = 'stg-fastly-api-key';
const DEFAULT_SERVICE_ID_SECRET = 'stg-fastly-service-id';
```

**Or, without touching plugin code**, override per site by adding to that site's
`wp-config.php`:

```php
define('FASTLY_KV_VAULT_NAME', 'your-actual-vault-name');
define('FASTLY_KV_API_KEY_SECRET', 'your-actual-api-key-secret-name');
define('FASTLY_KV_SERVICE_ID_SECRET', 'your-actual-service-id-secret-name');
```

A `wp-config.php` value always wins over the plugin default.

## For End Users

1. Go to **wp-admin → Fastly → General**.
2. Click the **TEST CONNECTION** button.
   - **Success:** button turns blue, success message appears.
   - **Failure:** button stays gray, error message explains why.
