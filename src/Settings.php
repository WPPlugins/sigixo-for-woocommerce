<?php

declare(strict_types=1);

namespace Sigixo\WooCommerce;

/**
 * Reads the configuration saved in WooCommerce › Settings › Integration.
 */
final class Settings
{
    /** Option where WooCommerce stores the integration settings. */
    public const OPTION = 'woocommerce_sigixo_settings';

    /** When the order is sent: once paid. */
    public const TRIGGER_PAID = 'paid';

    /** When the order is sent: once created. */
    public const TRIGGER_CREATED = 'created';

    /** WooCommerce emails to the buyer that the document can be attached to. */
    public const EMAILS = ['customer_processing_order', 'customer_completed_order', 'customer_invoice'];

    /**
     * The base URL of the API, without a trailing slash.
     */
    public static function apiUrl(): string
    {
        return rtrim((string) (self::all()['api_url'] ?? ''), '/');
    }

    /**
     * Tells whether two API URLs point to the same server and path, ignoring the trailing slash and the case of the
     * scheme and host.
     *
     * @param string $first  One URL.
     * @param string $second The other URL.
     */
    public static function sameApiUrl(string $first, string $second): bool
    {
        $normalize = static fn (string $url): string => (string) preg_replace_callback(
            '#^[^:/?\#]+://[^/?\#]*#',
            static fn (array $origin): string => strtolower($origin[0]),
            rtrim(trim($url), '/'),
        );

        return $normalize($first) === $normalize($second);
    }

    /**
     * The API token.
     */
    public static function token(): string
    {
        return (string) (self::all()['token'] ?? '');
    }

    /**
     * When the order is sent:{@see self::TRIGGER_PAID} o {@see self::TRIGGER_CREATED}.
     */
    public static function trigger(): string
    {
        return (self::all()['trigger'] ?? '') === self::TRIGGER_CREATED ? self::TRIGGER_CREATED : self::TRIGGER_PAID;
    }

    /**
     * The buyer emails that carry the document as an attachment.
     *
     * @return list<string>
     */
    public static function attachEmails(): array
    {
        $emails = self::all()['attach_emails'] ?? [];

        return array_values(array_intersect(self::EMAILS, is_array($emails) ? $emails : []));
    }

    /**
     * The API client, or `null` if the URL or the token is missing.
     *
     * @param int $timeout Seconds each call waits.
     */
    public static function client(int $timeout = 20): ?ApiClient
    {
        return self::apiUrl() === '' || self::token() === '' ? null : new ApiClient(self::apiUrl(), self::token(), $timeout);
    }

    /** @return array<string, mixed> */
    private static function all(): array
    {
        $settings = get_option(self::OPTION, []);

        return is_array($settings) ? $settings : [];
    }
}
