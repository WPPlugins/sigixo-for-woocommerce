<?php

declare(strict_types=1);

namespace Sigixo\WooCommerce;

/**
 * Reads the store data from the WordPress and WooCommerce settings for the common order format: the merchant
 * (`order.merchant`) and the names of the regions. WooCommerce has no store phone setting, so the merchant has no phone.
 */
final class StoreDetails
{
    /**
     * The store that sells: name, sender email and address from the settings, only the values that are set.
     *
     * @return array<string, string> The merchant in the common format; empty if nothing is configured.
     */
    public static function merchant(): array
    {
        [$country, $state] = array_pad(explode(':', trim((string) get_option('woocommerce_default_country', '')), 2), 2, '');
        $from = trim((string) get_option('woocommerce_email_from_address', ''));

        $merchant = array_map('trim', [
            'name' => html_entity_decode(get_bloginfo('name'), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            'email' => $from !== '' ? $from : (string) get_option('admin_email', ''),
            'line1' => (string) get_option('woocommerce_store_address', ''),
            'line2' => (string) get_option('woocommerce_store_address_2', ''),
            'city' => (string) get_option('woocommerce_store_city', ''),
            'region' => $country === '' || $state === '' ? '' : self::regionName($country, $state),
            'postalCode' => (string) get_option('woocommerce_store_postcode', ''),
            'country' => $country,
        ]);

        return array_filter($merchant, static fn (string $value): bool => $value !== '');
    }

    /**
     * The name of a region as WooCommerce shows it.
     *
     * @param string $country The country, as an ISO 3166 two-letter code.
     * @param string $code    The region code, for example `CL-RM`.
     *
     * @return string The name, or the code itself if WooCommerce does not know it.
     */
    public static function regionName(string $country, string $code): string
    {
        $states = WC()->countries->get_states($country);
        $name = is_array($states) ? ($states[$code] ?? null) : null;

        return is_string($name) && trim($name) !== '' ? $name : $code;
    }
}
