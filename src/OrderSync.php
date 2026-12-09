<?php

declare(strict_types=1);

namespace Sigixo\WooCommerce;

/**
 * Sends each order to the API exactly once, at the moment chosen in the settings. Sending runs in the background with
 * WooCommerce's Action Scheduler and stores the job on the order. The idempotency key is the store, the order and the
 * moment, so a repeated send returns the same job. If the job was deleted or its output expired (the service keeps it
 * for 24 hours), the order stores that job as gone ({@see self::META_GONE}) and, as long as it is still the order's
 * job, the next send generates it again with the key followed by the gone job: a double click on "Generate now" repeats
 * the same key and does not generate two.
 */
final class OrderSync
{
    /** Order meta holding the job created in the API. */
    public const META_JOB = '_sigixo_job_id';

    /** Order meta holding the last send error (code and message, never order data). */
    public const META_ERROR = '_sigixo_error';

    /**
     * Order meta holding the job that is left without a document. It only counts if it is still the order's job: a
     * request that read the order before a regeneration does not mark the new job.
     */
    public const META_GONE = '_sigixo_gone';

    /** Order meta holding the number of failed sends that were retried. */
    public const META_ATTEMPTS = '_sigixo_attempts';

    /** Maximum number of retries after an error that may resolve itself. */
    public const MAX_RETRIES = 5;

    /** Seconds to wait before the first retry; each following one waits twice as long. */
    public const RETRY_DELAY = 300;

    /** Transient that marks the API as down, with the error that marked it: while it exists, emails do not call the API. */
    public const API_DOWN = 'sigixo_api_down';

    /** Seconds the API-down mark lasts. */
    public const API_DOWN_SECONDS = 300;

    private const ACTION = 'sigixo_submit_order';
    private const GROUP = 'sigixo';

    /**
     * Hooks the send into order creation, status change and payment.
     */
    public function register(): void
    {
        add_action('woocommerce_new_order', [$this, 'queue'], 20);
        add_action('woocommerce_order_status_changed', [$this, 'queue'], 20);
        add_action('woocommerce_payment_complete', [$this, 'queue'], 20);
        add_action(self::ACTION, [$this, 'submitById']);
    }

    /**
     * Schedules the order send if it is due and the order has no document yet.
     *
     * @param int|string $orderId The order.
     */
    public function queue(int|string $orderId): void
    {
        $order = wc_get_order($orderId);
        if (!$order instanceof \WC_Order || !self::isDue($order) || self::jobId($order) !== null || Settings::client() === null) {
            return;
        }

        if (!function_exists('as_enqueue_async_action')) {
            $this->submit($order);

            return;
        }

        if (!as_has_scheduled_action(self::ACTION, [(int) $order->get_id()], self::GROUP)) {
            as_enqueue_async_action(self::ACTION, [(int) $order->get_id()], self::GROUP);
        }
    }

    /**
     * Sends the given order; it is the task the Action Scheduler runs.
     *
     * @param int|string $orderId The order.
     */
    public function submitById(int|string $orderId): void
    {
        $order = wc_get_order($orderId);
        if ($order instanceof \WC_Order) {
            $this->submit($order);
        }
    }

    /**
     * Sends the order to the API, if it has no job yet or if its job no longer has a document, and leaves a note on the
     * order with the result. A connection error or a 5xx marks the API as down ({@see self::API_DOWN}) and a send
     * that succeeds clears the mark.
     *
     * @param \WC_Order      $order  The order.
     * @param ApiClient|null $client The client to use; if missing, the one from the settings with the normal timeout.
     *
     * @return string|null The job, or `null` if the integration is not configured or the API rejected the send.
     */
    public function submit(\WC_Order $order, ?ApiClient $client = null): ?string
    {
        $existing = self::jobId($order);
        $gone = self::isGone($order);
        $client ??= Settings::client();
        if (($existing !== null && !$gone) || $client === null) {
            return $existing;
        }

        try {
            $job = $client->submit($this->documentJson($order), $this->idempotencyKey($order, $gone ? $existing : null));
            $jobId = is_string($job['jobId'] ?? null) ? $job['jobId'] : throw new ApiException(esc_html__('The API did not return the job.', 'sigixo-for-woocommerce'), 0);
        } catch (ApiException $error) {
            $order->update_meta_data(self::META_ERROR, $error->describe());
            if ($error->apiDown()) {
                set_transient(self::API_DOWN, $error->describe(), self::API_DOWN_SECONDS);
            }
            $attempts = (int) $order->get_meta(self::META_ATTEMPTS);
            if ($error->retryable && $attempts < self::MAX_RETRIES && function_exists('as_schedule_single_action')) {
                $order->update_meta_data(self::META_ATTEMPTS, $attempts + 1);
                $order->save();
                as_schedule_single_action(time() + self::RETRY_DELAY * 2 ** $attempts, self::ACTION, [(int) $order->get_id()], self::GROUP);

                return null;
            }

            /* translators: 1: service name, 2: error code and message. */
            $order->add_order_note(sprintf(__('%1$s: the order could not be sent (%2$s).', 'sigixo-for-woocommerce'), SIGIXO_WC_BRAND, $error->describe()));
            $order->save();

            return null;
        } catch (\Throwable $error) {
            $order->update_meta_data(self::META_ERROR, get_class($error));
            /* translators: 1: service name, 2: type of the unexpected error. */
            $order->add_order_note(sprintf(__('%1$s: the order could not be sent (unexpected error: %2$s).', 'sigixo-for-woocommerce'), SIGIXO_WC_BRAND, get_class($error)));
            $order->save();

            return null;
        }

        self::recordJob($order, $jobId);

        return $jobId;
    }

    /**
     * Generates the document of an order that has no job yet and returns its file in the same call. It uses the same
     * idempotency key as {@see self::submit()}, so the background send gets this job instead of generating another one,
     * and the job is stored on the order. With an on-demand rule it generates that rule's document without a key and
     * stores nothing on the order: each call is a new document, which the API neither keeps nor delivers.
     *
     * @param \WC_Order   $order  The order; without a job unless an on-demand rule is given.
     * @param ApiClient   $client The client to use.
     * @param string|null $ruleId The on-demand rule ({@see ApiClient::onDemandRules()}), or `null` for the order's document.
     *
     * @return array{content: string, contentType: string, fileName: string|null, jobId: string|null} The file.
     *
     * @throws ApiException If the order cannot be converted, or the API rejects it, does not finish it in time or does not respond.
     */
    public function render(\WC_Order $order, ApiClient $client, ?string $ruleId = null): array
    {
        try {
            $json = $this->documentJson($order);
        } catch (\Throwable $error) {
            /* translators: %s: type of the unexpected error. */
            throw new ApiException(esc_html(sprintf(__('unexpected error: %s', 'sigixo-for-woocommerce'), get_class($error))), 0);
        }

        if ($ruleId !== null) {
            return $client->render($json, null, $ruleId);
        }

        $file = $client->render($json, $this->idempotencyKey($order, null));
        if ($file['jobId'] !== null && self::jobId($order) === null) {
            self::recordJob($order, $file['jobId']);
        }

        return $file;
    }

    /**
     * Tells whether the order can be sent according to the chosen moment: never while it is a draft or in the
     * trash; on creation, always; on payment, when it has a payment date
     * or is "processing" or "completed", the same as with native webhooks.
     *
     * @param \WC_Order $order The order.
     */
    public static function isDue(\WC_Order $order): bool
    {
        if ($order->has_status(['checkout-draft', 'auto-draft', 'draft', 'trash'])) {
            return false;
        }

        return Settings::trigger() === Settings::TRIGGER_CREATED
            || $order->get_date_paid() !== null
            || $order->has_status(['processing', 'completed']);
    }

    /**
     * Marks that an order's job no longer has a document, so the box offers to generate it again; the reason
     * is kept as the last error.
     *
     * @param \WC_Order    $order The order.
     * @param string       $jobId The job that is left without a document.
     * @param ApiException $error The API error that indicates it ({@see ApiException::jobGone()}).
     */
    public static function markGone(\WC_Order $order, string $jobId, ApiException $error): void
    {
        $order->update_meta_data(self::META_GONE, $jobId);
        $order->update_meta_data(self::META_ERROR, $error->describe());
        $order->save();
    }

    /**
     * Tells whether the job stored on the order is the one marked as having no document.
     *
     * @param \WC_Order $order The order.
     */
    public static function isGone(\WC_Order $order): bool
    {
        $jobId = self::jobId($order);

        return $jobId !== null && (string) $order->get_meta(self::META_GONE) === $jobId;
    }

    /**
     * The order's job, if it was already sent.
     *
     * @param \WC_Order $order The order.
     */
    public static function jobId(\WC_Order $order): ?string
    {
        $jobId = (string) $order->get_meta(self::META_JOB);

        return $jobId === '' ? null : $jobId;
    }

    private static function recordJob(\WC_Order $order, string $jobId): void
    {
        delete_transient(self::API_DOWN);
        $order->update_meta_data(self::META_JOB, $jobId);
        $order->delete_meta_data(self::META_ERROR);
        $order->delete_meta_data(self::META_GONE);
        $order->delete_meta_data(self::META_ATTEMPTS);
        /* translators: 1: service name, 2: job ID. */
        $order->add_order_note(sprintf(__('%1$s: order sent, job %2$s.', 'sigixo-for-woocommerce'), SIGIXO_WC_BRAND, $jobId));
        $order->save();
    }

    /** The order in the common format, as the JSON the API receives. */
    private function documentJson(\WC_Order $order): string
    {
        return (string) wp_json_encode(OrderConverter::convert($this->restData($order), home_url(), StoreDetails::merchant(), StoreDetails::regionName(...)), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * The order in the same shape as the `wc/v3` REST resource (the one native webhooks send), without going through the
     * REST API permissions: the send runs without a user.
     *
     * @return array<string, mixed>
     */
    private function restData(\WC_Order $order): array
    {
        $request = new \WP_REST_Request('GET', '/wc/v3/orders/' . $order->get_id());
        $request->set_param('context', 'view');
        $response = (new \WC_REST_Orders_Controller())->prepare_object_for_response($order, $request);
        $data = json_decode((string) wp_json_encode($response->get_data()), true);

        return is_array($data) ? $data : [];
    }

    private function idempotencyKey(\WC_Order $order, ?string $goneJobId): string
    {
        return 'woocommerce:' . md5(home_url()) . ':' . $order->get_id() . ':' . Settings::trigger() . ($goneJobId === null ? '' : ':r:' . $goneJobId);
    }
}
