<?php

if (!defined('ABSPATH')) {
    exit;
}

if (!defined('BB_FASTLY_HIDE_WEBHOOKS_PAGE')) {
    define('BB_FASTLY_HIDE_WEBHOOKS_PAGE', true);
}

if (!class_exists('BB_Fastly_Custom_Overrides')) {
    class BB_Fastly_Custom_Overrides
    {
        /**
         * Initialize hooks.
         *
         * @return void
         */
        public static function bootstrap()
        {
            static $initialized = false;

            if ($initialized) {
                return;
            }

            $instance = new self();

            add_filter('purgely_related_keys', array($instance, 'prefix_related_keys'), 20, 2);
            add_action('purgely_pre_send_keys', array($instance, 'prefix_outgoing_keys'));

            // Hide selected Fastly admin pages from navigation.
            add_action('admin_menu', array($instance, 'hide_fastly_custom_menus'), 999);

            // Block direct access to removed Fastly admin screens.
            add_action('admin_init', array($instance, 'block_removed_fastly_pages_access'));

            // Keep Advanced page server-rendered content limited to Purge by URL only.
            add_action('load-fastly_page_fastly-advanced', array($instance, 'limit_advanced_page_to_purge_by_url'));

            // Auto-provision Fastly credentials (Key Vault -> DB, via managed identity) once on plugin activation.
            // dirname(__FILE__, 3) walks up from src/extensions/ to the plugin root, so this must
            // point at the real main plugin file for plugin_basename() to match correctly.
            register_activation_hook(dirname(__FILE__, 3) . '/purgely.php', array($instance, 'auto_provision_credentials_on_activation'));

            // Safety net: if the activation hook is ever skipped (e.g. files deployed by copy/rsync
            // instead of clicking "Activate" in wp-admin), catch it here. Still only runs the
            // provisioning logic once, because of the OPTION_PROVISIONED_FLAG check inside.
            add_action('admin_init', array($instance, 'maybe_auto_provision_credentials'));

            $initialized = true;
        }

        /**
         * Prefix purge-related keys to isolate tenants by host.
         *
         * @param array $keys Existing keys.
         * @return array
         */
        public function prefix_related_keys($keys)
        {
            $prefix = $this->tenant_prefix_from_host();
            $output = array();

            foreach ((array) $keys as $key) {
                $key = trim((string) $key);

                if ($key === '') {
                    continue;
                }

                if (strpos($key, $prefix . '-') === 0) {
                    $output[] = $key;
                    continue;
                }

                $output[] = $prefix . '-' . $key;
            }

            return $output;
        }

        /**
         * Prefix outgoing surrogate keys before header send.
         *
         * @param mixed $keys_object Surrogate key header object.
         * @return void
         */
        public function prefix_outgoing_keys($keys_object)
        {
            if (!is_object($keys_object) || !method_exists($keys_object, 'get_keys') || !method_exists($keys_object, 'set_keys')) {
                return;
            }

            $prefix = $this->tenant_prefix_from_host();
            $existing_keys = (array) $keys_object->get_keys();
            $namespaced = array();

            foreach ($existing_keys as $key) {
                $key = trim((string) $key);

                if ($key === '') {
                    continue;
                }

                if (strpos($key, $prefix . '-') === 0) {
                    $namespaced[] = $key;
                    continue;
                }

                $namespaced[] = $prefix . '-' . $key;
            }

            $keys_object->set_keys(array_values(array_unique($namespaced)));

            if (method_exists($keys_object, 'add_key')) {
                $keys_object->add_key($prefix . '-tenant');
            }
        }

        /**
         * Remove Edge Modules submenu from Fastly admin menu.
         *
         * @return void
         */
        public function hide_fastly_custom_menus()
        {
            remove_submenu_page('fastly', 'fastly-edge-modules');
            remove_submenu_page('fastly', 'fastly-io');

            if (BB_FASTLY_HIDE_WEBHOOKS_PAGE) {
                remove_submenu_page('fastly', 'fastly-webhooks');
            }
        }

        /**
         * Prevent direct access to Edge Modules page and handlers.
         *
         * @return void
         */
        public function block_removed_fastly_pages_access()
        {
            if (!is_admin()) {
                return;
            }

            $removed_pages = array('fastly-edge-modules', 'fastly-io');
            if (BB_FASTLY_HIDE_WEBHOOKS_PAGE) {
                $removed_pages[] = 'fastly-webhooks';
            }

            if (isset($_GET['page']) && in_array($_GET['page'], $removed_pages, true)) {
                wp_safe_redirect(admin_url('admin.php?page=fastly'));
                exit;
            }

            if (isset($_POST['action']) && $_POST['action'] === 'fastly_module_disable_form') {
                wp_safe_redirect(admin_url('admin.php?page=fastly'));
                exit;
            }
        }

        /**
         * Limit Fastly Advanced settings render to only the Purge by URL field.
         *
         * @return void
         */
        public function limit_advanced_page_to_purge_by_url()
        {
            global $wp_settings_sections, $wp_settings_fields;

            if (!isset($wp_settings_fields['fastly-settings-advanced']['purgely-stale_settings']['purge_by_url'])) {
                return;
            }

            $purge_field = $wp_settings_fields['fastly-settings-advanced']['purgely-stale_settings']['purge_by_url'];
            $purge_section = isset($wp_settings_sections['fastly-settings-advanced']['purgely-stale_settings'])
                ? $wp_settings_sections['fastly-settings-advanced']['purgely-stale_settings']
                : null;

            if ($purge_section) {
                $wp_settings_sections['fastly-settings-advanced'] = array(
                    'purgely-stale_settings' => $purge_section,
                );
            }

            $wp_settings_fields['fastly-settings-advanced'] = array(
                'purgely-stale_settings' => array(
                    'purge_by_url' => $purge_field,
                ),
            );
        }

        /**
         * Option flag guaranteeing Key Vault provisioning only ever runs once per site.
         *
         * @var string
         */
        const OPTION_PROVISIONED_FLAG = 'bb_fastly_kv_credentials_provisioned';

        /**
         * Baked-in Key Vault defaults, taken from AZURE-KEYVAULT-STAGING-RUNBOOK.md.
         * Update these three constants when you cut over from staging to production
         * (or leave as-is and override per-site via wp-config.php -- see the get_* methods below).
         */
        const DEFAULT_VAULT_NAME        = 'kvfslystgftesteus01';
        const DEFAULT_API_KEY_SECRET    = 'stg-fastly-api-key';
        const DEFAULT_SERVICE_ID_SECRET = 'stg-fastly-service-id';

        /**
         * Azure Instance Metadata Service endpoint used to exchange the VM's managed identity
         * for a token scoped to Key Vault. Only reachable from inside an Azure VM.
         */
        const IMDS_TOKEN_URL = 'http://169.254.169.254/metadata/identity/oauth2/token?api-version=2018-02-01&resource=https%3A%2F%2Fvault.azure.net';

        /** Resolves vault name: wp-config.php FASTLY_KV_VAULT_NAME override wins, else the default above. */
        private static function get_vault_name()
        {
            return defined('FASTLY_KV_VAULT_NAME') ? FASTLY_KV_VAULT_NAME : self::DEFAULT_VAULT_NAME;
        }

        /** Resolves the API key secret name, same override pattern as get_vault_name(). */
        private static function get_api_key_secret_name()
        {
            return defined('FASTLY_KV_API_KEY_SECRET') ? FASTLY_KV_API_KEY_SECRET : self::DEFAULT_API_KEY_SECRET;
        }

        /** Resolves the Service ID secret name, same override pattern as get_vault_name(). */
        private static function get_service_id_secret_name()
        {
            return defined('FASTLY_KV_SERVICE_ID_SECRET') ? FASTLY_KV_SERVICE_ID_SECRET : self::DEFAULT_SERVICE_ID_SECRET;
        }

        /**
         * Called directly from register_activation_hook(). Runs once, the moment this
         * plugin is activated on a fresh WordPress instance.
         *
         * @return void
         */
        public function auto_provision_credentials_on_activation()
        {
            $this->provision_credentials_from_key_vault();
        }

        /**
         * Safety-net hook on admin_init. Cheap no-op on every normal page load once the
         * flag is set -- it does a single get_option() call and returns immediately.
         * No Key Vault or network call happens on that path.
         *
         * @return void
         */
        public function maybe_auto_provision_credentials()
        {
            if (!get_option(self::OPTION_PROVISIONED_FLAG)) {
                $this->provision_credentials_from_key_vault();
            }
        }

        /**
         * Fetches the Fastly API key and Service ID directly from Azure Key Vault using the
         * VM's system-assigned managed identity (no secrets ever stored in code or wp-config.php),
         * and, the first time only, writes them into the exact same 'fastly-settings-general'
         * option that the plugin's own General settings page saves to. After that, this never
         * runs again for this site -- normal page loads only ever do a single cached
         * get_option() read, never touch Key Vault.
         *
         * REQUIRES (one-time, done in Azure, not in code): the VM has a System-assigned
         * Managed Identity, and that identity has the "Key Vault Secrets User" role on the vault.
         *
         * @return bool True if credentials were (or already had been) provisioned.
         */
        protected function provision_credentials_from_key_vault()
        {
            // Already done. Bail out immediately -- no further work, no repeated Key Vault calls.
            if (get_option(self::OPTION_PROVISIONED_FLAG)) {
                return true;
            }

            $token = $this->get_managed_identity_token();
            if (!$token) {
                return false; // Will retry on the next admin page load since the flag isn't set.
            }

            $api_key    = $this->get_secret_from_vault($token, self::get_api_key_secret_name());
            $service_id = $this->get_secret_from_vault($token, self::get_service_id_secret_name());

            if (!$api_key || !$service_id) {
                error_log('BB Fastly: auto-provision skipped -- could not read one or both secrets from Key Vault.');
                return false;
            }

            $current = get_option('fastly-settings-general', array());
            if (!is_array($current)) {
                $current = array();
            }

            $current['fastly_api_key']    = function_exists('purgely_sanitize_key') ? purgely_sanitize_key($api_key) : sanitize_text_field($api_key);
            $current['fastly_service_id'] = function_exists('purgely_sanitize_key') ? purgely_sanitize_key($service_id) : sanitize_text_field($service_id);

            update_option('fastly-settings-general', $current);

            if (class_exists('Purgely_Settings')) {
                // Force the in-memory settings cache to re-read from the DB on next access.
                Purgely_Settings::set_settings(array());
            }

            update_option(self::OPTION_PROVISIONED_FLAG, 1);

            error_log('BB Fastly: auto-provisioned Fastly credentials from Azure Key Vault on activation.');

            return true;
        }

        /**
         * Step 1: exchange the VM's Managed Identity for an access token scoped to Key Vault.
         *
         * @return string|null
         */
        private function get_managed_identity_token()
        {
            $response = wp_remote_get(
                self::IMDS_TOKEN_URL,
                array(
                    'headers' => array('Metadata' => 'true'),
                    'timeout' => 5,
                )
            );

            if (is_wp_error($response)) {
                error_log('BB Fastly: IMDS request failed - ' . $response->get_error_message());
                return null;
            }

            $body = json_decode(wp_remote_retrieve_body($response), true);

            if (empty($body['access_token'])) {
                error_log('BB Fastly: no access_token in IMDS response.');
                return null;
            }

            return $body['access_token'];
        }

        /**
         * Step 2: use the token to read a named secret's value from Key Vault.
         *
         * @param string $token Bearer token scoped to https://vault.azure.net.
         * @param string $secret_name Name of the secret in the vault.
         * @return string|null
         */
        private function get_secret_from_vault($token, $secret_name)
        {
            $vault_name = self::get_vault_name();
            $url = "https://{$vault_name}.vault.azure.net/secrets/{$secret_name}?api-version=7.4";

            $response = wp_remote_get(
                $url,
                array(
                    'headers' => array('Authorization' => 'Bearer ' . $token),
                    'timeout' => 5,
                )
            );

            if (is_wp_error($response)) {
                error_log("BB Fastly: Key Vault request failed for secret '{$secret_name}' - " . $response->get_error_message());
                return null;
            }

            $code = wp_remote_retrieve_response_code($response);
            if (200 !== (int) $code) {
                error_log("BB Fastly: Key Vault returned HTTP {$code} for secret '{$secret_name}' - " . wp_remote_retrieve_body($response));
                return null;
            }

            $body = json_decode(wp_remote_retrieve_body($response), true);

            if (empty($body['value'])) {
                error_log("BB Fastly: no 'value' field in Key Vault response for secret '{$secret_name}'.");
                return null;
            }

            return $body['value'];
        }

        /**
         * Manual escape hatch: call this (e.g. via WP-CLI `wp eval`) if the enterprise key
         * ever rotates and you deliberately want to force a re-fetch from Key Vault.
         * Normal page loads never touch this.
         *
         * @return bool
         */
        public function force_refresh_credentials_from_key_vault()
        {
            delete_option(self::OPTION_PROVISIONED_FLAG);
            return $this->provision_credentials_from_key_vault();
        }

        /**
         * Build tenant prefix from current host.
         *
         * @return string
         */
        protected function tenant_prefix_from_host()
        {
            $host = isset($_SERVER['HTTP_HOST']) ? (string) $_SERVER['HTTP_HOST'] : '';
            $prefix = apply_filters('bb_fastly_tenant_prefix', $this->normalize_host_prefix($host), $host);

            if (!is_string($prefix) || trim($prefix) === '') {
                return 'default';
            }

            return $this->normalize_host_prefix($prefix);
        }

        /**
         * Normalize host into safe key prefix.
         *
         * @param string $host Host name.
         * @return string
         */
        protected function normalize_host_prefix($host)
        {
            $host = strtolower(trim((string) $host));
            $host = preg_replace('/:\\d+$/', '', $host);

            $prefix = str_replace(array('.', '_'), '-', $host);
            $prefix = preg_replace('/[^a-z0-9-]/', '-', $prefix);
            $prefix = preg_replace('/-+/', '-', $prefix);
            $prefix = trim($prefix, '-');

            if ($prefix === '') {
                return 'default';
            }

            if (strlen($prefix) > 40) {
                $hash = substr(md5($prefix), 0, 8);
                $prefix = substr($prefix, 0, 31) . '-' . $hash;
            }

            return $prefix;
        }
    }
}

BB_Fastly_Custom_Overrides::bootstrap();
