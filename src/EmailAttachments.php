<?php

declare(strict_types=1);

namespace Sigixo\WooCommerce;

/**
 * Attaches the order's document to the customer emails chosen in the settings, with a single call and without waiting
 * in a loop. If the order has no job yet (the checkout email usually arrives before the background send), it generates
 * the document with a call that returns the file ({@see OrderSync::render()}) and waits up to 10 seconds; if it already
 * has one, it queries the job once (up to 5 seconds) and, if it is generated, downloads it with the normal timeout.
 * Each order is handled once per request, even if several emails attach it. If the document is not ready, or it was
 * already delivered to the rule's destinations and the service deleted the file, the email goes out without an
 * attachment and a note is left on the order; if the job no longer exists or its output expired, it is also marked so
 * the box offers to generate it again ({@see OrderSync::markGone()}), and the following emails go out without an
 * attachment and without querying it: emails never generate again a document that was already generated. If, when
 * generating or querying, the API does not respond or returns a 5xx, it is marked as down ({@see OrderSync::API_DOWN})
 * and, in the meantime, emails go out without an attachment and without calling it; the background send continues with
 * its retries. The file is written to its own folder inside the temporary one, which only the PHP user can read, and
 * is deleted when the request ends.
 */
final class EmailAttachments
{
    private const RENDER_TIMEOUT_SECONDS = 10;
    private const TIMEOUT_SECONDS = 5;

    /** @var list<string> */
    private array $files = [];

    /** @var array<int, string|null> The attachment of each order handled in this request, or `null` if it has none. */
    private array $handled = [];

    /**
     * @param OrderSync $sync The order sender.
     */
    public function __construct(private readonly OrderSync $sync)
    {
    }

    /**
     * Hooks the WooCommerce email attachments and the cleanup of temporary files.
     */
    public function register(): void
    {
        add_filter('woocommerce_email_attachments', [$this, 'attach'], 10, 3);
        add_action('shutdown', [$this, 'cleanup']);
    }

    /**
     * Adds the document to the email attachments, if applicable.
     *
     * @param mixed  $attachments The attachments the email already has.
     * @param string $emailId     The WooCommerce email, for example `customer_completed_order`.
     * @param mixed  $order       The email's object; only orders are handled.
     *
     * @return array<int, string> The attachments.
     */
    public function attach(mixed $attachments, string $emailId, mixed $order): array
    {
        $attachments = is_array($attachments) ? $attachments : [];
        $client = Settings::client(self::TIMEOUT_SECONDS);
        if (!$order instanceof \WC_Order || $client === null || !in_array($emailId, Settings::attachEmails(), true)) {
            return $attachments;
        }

        $orderId = (int) $order->get_id();
        // A job already marked as having no document is not queried again: it only comes back by generating it from the box.
        if ((OrderSync::jobId($order) === null && !OrderSync::isDue($order)) || OrderSync::isGone($order)) {
            return $attachments;
        }

        // A failed attempt is not repeated within the same request: each email would call the API again.
        if (!array_key_exists($orderId, $this->handled)) {
            $this->handled[$orderId] = $this->document($order, $client);
        }
        if ($this->handled[$orderId] !== null) {
            $attachments[] = $this->handled[$orderId];
        }

        return $attachments;
    }

    /**
     * Gets the order's document and writes it to the temporary folder.
     *
     * @return string|null The path of the file, or `null` if the email goes out without it.
     */
    private function document(\WC_Order $order, ApiClient $client): ?string
    {
        $down = get_transient(OrderSync::API_DOWN);
        if ($down !== false) {
            self::noteWithoutDocument($order, (string) $down);

            return null;
        }

        $jobId = OrderSync::jobId($order);
        $downloading = false;
        try {
            if ($jobId === null) {
                $file = $this->sync->render($order, Settings::client(self::RENDER_TIMEOUT_SECONDS) ?? $client);
            } else {
                self::ensureGenerated($client->job($jobId));
                $downloading = true;
                // The download uses the normal timeout: a large PDF does not fit in 5 seconds.
                $file = (Settings::client() ?? $client)->download($jobId);
            }

            $folder = trailingslashit(get_temp_dir()) . 'sigixo-' . wp_generate_password(12, false);
            $filesystem = self::filesystem();
            // Only the PHP user gets in: on shared hosting the temporary folder belongs to all accounts.
            if (!$filesystem->mkdir($folder, 0700)) {
                throw new ApiException(esc_html__('Could not write the attachment to the temporary folder.', 'sigixo-for-woocommerce'), 0);
            }

            $path = $folder . '/' . sanitize_file_name($file['fileName'] ?? __('document', 'sigixo-for-woocommerce') . '-' . $order->get_order_number());
            $this->files[] = $path;
            if (!$filesystem->put_contents($path, $file['content'], 0600)) {
                throw new ApiException(esc_html__('Could not write the attachment to the temporary folder.', 'sigixo-for-woocommerce'), 0);
            }

            return $path;
        } catch (ApiException $error) {
            // If it reached the download, the API answered the query: a large file can exceed the timeout with a healthy API.
            if ($error->apiDown() && !$downloading) {
                set_transient(OrderSync::API_DOWN, $error->describe(), OrderSync::API_DOWN_SECONDS);
            }
            if ($error->jobGone() && $jobId !== null) {
                OrderSync::markGone($order, $jobId, $error);
            }
            self::noteWithoutDocument($order, $error->describe());

            return null;
        }
    }

    /**
     * Deletes the attachments written during this request.
     */
    public function cleanup(): void
    {
        $filesystem = self::filesystem();
        foreach ($this->files as $path) {
            if (is_file($path)) {
                wp_delete_file($path);
            }
            $filesystem->rmdir(dirname($path));
        }
        $this->files = [];
    }

    /**
     * The direct filesystem: the attachment is written while an email is sent, where the FTP credentials that
     * `WP_Filesystem()` may ask for cannot be requested. Its methods do not emit warnings, which would break the JSON of
     * the checkout AJAX request.
     */
    private static function filesystem(): \WP_Filesystem_Direct
    {
        if (!class_exists(\WP_Filesystem_Direct::class)) {
            require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
            require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
        }

        return new \WP_Filesystem_Direct(null);
    }

    private static function noteWithoutDocument(\WC_Order $order, string $reason): void
    {
        /* translators: 1: service name, 2: error code and message. */
        $order->add_order_note(sprintf(__('%1$s: the email was sent without the document (%2$s).', 'sigixo-for-woocommerce'), SIGIXO_WC_BRAND, $reason));
    }

    /** @param array<string, mixed> $job The job as returned by the API. */
    private static function ensureGenerated(array $job): void
    {
        $status = ApiClient::statusName($job['status'] ?? null);
        if (in_array($status, OrderDocumentBox::READY, true)) {
            return;
        }
        if (in_array($status, OrderDocumentBox::DELIVERED, true)) {
            throw new ApiException(esc_html__('Delivered; the file is no longer available from the store.', 'sigixo-for-woocommerce'), 0);
        }
        if (in_array($status, ['rejected', 'render_failed'], true)) {
            throw new ApiException(esc_html(OrderDocumentBox::label($status)), 0, is_string($job['errorCode'] ?? null) ? esc_html($job['errorCode']) : null);
        }

        // The API answered: a slow generation does not mark it as down.
        throw new ApiException(esc_html__('The document is still being generated.', 'sigixo-for-woocommerce'), 0);
    }
}
