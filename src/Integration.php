<?php

declare(strict_types=1);

namespace Sigixo\WooCommerce;

/**
 * Settings screen in WooCommerce › Settings › Integration: the API URL, the token, when the order is sent and the
 * emails that carry the document. On save, it tests the connection to the API.
 */
final class Integration extends \WC_Integration
{
    /**
     * Loads the fields and the saved values, and hooks the save.
     */
    public function __construct()
    {
        $this->id = 'sigixo';
        $this->method_title = SIGIXO_WC_BRAND;
        /* translators: %s: service name. */
        $this->method_description = sprintf(__('Generates the document for each order with %s, shows it on the order and attaches it to the customer emails.', 'sigixo-for-woocommerce'), SIGIXO_WC_BRAND);
        $this->init_form_fields();
        $this->init_settings();
        add_action('woocommerce_update_options_integration_' . $this->id, [$this, 'process_admin_options']);
    }

    /**
     * Defines the screen fields.
     */
    public function init_form_fields(): void
    {
        $this->form_fields = [
            'api_url' => [
                'title' => __('API URL', 'sigixo-for-woocommerce'),
                'type' => 'text',
                'placeholder' => 'https://',
                'default' => '',
            ],
            'token' => [
                'title' => __('API token', 'sigixo-for-woocommerce'),
                'type' => 'password',
                'description' => __('Create it in the portal, under “API tokens”, with the permissions to send documents and view jobs.', 'sigixo-for-woocommerce'),
                'default' => '',
            ],
            'trigger' => [
                'title' => __('When to generate the document', 'sigixo-for-woocommerce'),
                'type' => 'select',
                'options' => [
                    Settings::TRIGGER_PAID => __('When the order is paid', 'sigixo-for-woocommerce'),
                    Settings::TRIGGER_CREATED => __('When the order is created', 'sigixo-for-woocommerce'),
                ],
                'default' => Settings::TRIGGER_PAID,
            ],
            'attach_emails' => [
                'title' => __('Attach to emails', 'sigixo-for-woocommerce'),
                'type' => 'multiselect',
                'class' => 'wc-enhanced-select',
                'options' => [
                    'customer_processing_order' => __('Processing order', 'sigixo-for-woocommerce'),
                    'customer_completed_order' => __('Completed order', 'sigixo-for-woocommerce'),
                    'customer_invoice' => __('Order details', 'sigixo-for-woocommerce'),
                ],
                'default' => [],
            ],
        ];
    }

    /**
     * Accepts only http or https URLs; anything else keeps the previous value and shows an error.
     *
     * @param string $key   The field key.
     * @param mixed  $value The submitted value.
     */
    public function validate_api_url_field($key, $value): string
    {
        $value = trim((string) $value);
        if ($value !== '' && preg_match('#^https?://[^\s/]+#i', $value) !== 1) {
            \WC_Admin_Settings::add_error(__('The API URL must start with https:// (or http:// on a test network).', 'sigixo-for-woocommerce'));

            return (string) $this->get_option('api_url');
        }

        return esc_url_raw(rtrim($value, '/'));
    }

    /**
     * Renders the token field without the saved value: the token never reaches the browser.
     *
     * @param string               $key  The field key.
     * @param array<string, mixed> $data The field definition.
     */
    public function generate_password_html($key, $data): string
    {
        $data['placeholder'] = $this->get_option($key) !== '' ? __('Saved; leave it empty to keep it', 'sigixo-for-woocommerce') : '';

        return (string) preg_replace('/(\svalue=")[^"]*(")/', '$1$2', parent::generate_password_html($key, $data), 1);
    }

    /**
     * If the field arrives empty it keeps the saved token, unless the API URL changes: the saved token is not sent to
     * another server, so it is cleared and the user is asked to type it again.
     *
     * @param string $key   The field key.
     * @param mixed  $value The submitted value.
     */
    public function validate_token_field($key, $value): string
    {
        $value = trim((string) $value);
        if ($value !== '') {
            return sanitize_text_field($value);
        }

        // WooCommerce validates fields in order: `api_url` already has the new value and the saved option the old one.
        $saved = (string) $this->get_option($key);
        if ($saved === '' || Settings::sameApiUrl((string) $this->get_option('api_url'), Settings::apiUrl())) {
            return $saved;
        }

        \WC_Admin_Settings::add_error(__('You changed the API URL: enter the token again. The saved one was removed so it is not sent to another server.', 'sigixo-for-woocommerce'));

        return '';
    }

    /**
     * Saves the settings, forgets the cached on-demand rules (the token may have changed) and tests the connection to
     * the API.
     */
    public function process_admin_options(): bool
    {
        $saved = parent::process_admin_options();
        delete_transient(OrderDocumentBox::ON_DEMAND_RULES);
        $client = Settings::client();
        if ($client === null) {
            return $saved;
        }

        try {
            $client->check();
            \WC_Admin_Settings::add_message(__('The connection to the API works.', 'sigixo-for-woocommerce'));
        } catch (ApiException $error) {
            /* translators: %s: error code and message. */
            \WC_Admin_Settings::add_error(sprintf(__('The API rejected the connection: %s', 'sigixo-for-woocommerce'), $error->describe()));
        }

        return $saved;
    }
}
