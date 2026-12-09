<?php

declare(strict_types=1);

namespace Sigixo\WooCommerce;

/**
 * Minimal client for the public v1 API using WordPress HTTP functions: submit a document, generate it in the same call,
 * list the on-demand rules, query its job and download its outputs. Never writes the token or the order content in an
 * error message.
 */
final class ApiClient
{
    /**
     * @param string $baseUrl Base URL of the API, for example `https://api.example.com`.
     * @param string $token   API token with the `documents:write` and `jobs:read` scopes.
     * @param int    $timeout Seconds each call waits.
     */
    public function __construct(private readonly string $baseUrl, private readonly string $token, private readonly int $timeout = 20)
    {
    }

    /**
     * Submits a JSON document; generation happens in the background.
     *
     * @param string $json           The document.
     * @param string $idempotencyKey Key that identifies the submission: repeating it returns the same job.
     *
     * @return array<string, mixed> `jobId`, `status` and `warnings`.
     *
     * @throws ApiException If the API rejects the document or does not respond.
     */
    public function submit(string $json, string $idempotencyKey): array
    {
        return $this->json('POST', '/api/v1/documents', ['Content-Type' => 'application/json', 'Idempotency-Key' => $idempotencyKey], $json);
    }

    /**
     * Generates a JSON document and returns, in the same response, the file of the rule whose origin is the token, or
     * of the given on-demand rule.
     *
     * @param string      $json           The document.
     * @param string|null $idempotencyKey Key that identifies the submission, shared with {@see self::submit()}: repeating
     *                                    it returns the same job's file. `null` sends none, as on-demand documents do.
     * @param string|null $ruleId         The on-demand rule ({@see self::onDemandRules()}); `null` for the rule whose
     *                                    origin is the token.
     *
     * @return array{content: string, contentType: string, fileName: string|null, jobId: string|null} The file, its content
     *                                                                                                 type, the name given by the rule and the job.
     *
     * @throws ApiException If the API rejects the document, does not finish it in time or does not respond.
     */
    public function render(string $json, ?string $idempotencyKey, ?string $ruleId = null): array
    {
        $headers = ['Content-Type' => 'application/json', 'Accept' => '*/*'] + ($idempotencyKey === null ? [] : ['Idempotency-Key' => $idempotencyKey]);
        $path = '/api/v1/render' . ($ruleId === null ? '' : '?ruleId=' . rawurlencode($ruleId));
        $response = $this->send('POST', $path, $headers, $json);

        return self::file($response) + ['jobId' => wp_remote_retrieve_header($response, 'x-sigixo-job-id') ?: null];
    }

    /**
     * Lists the on-demand rules of the token: the documents that are generated only when someone asks for them.
     *
     * @return list<array{ruleId: string, name: string}> Each rule with its ID in lowercase and its name; entries without a
     *                                                    valid ID or name are skipped.
     *
     * @throws ApiException If the API rejects the token or does not respond.
     */
    public function onDemandRules(): array
    {
        $rules = [];
        foreach ($this->json('GET', '/api/v1/render/rules') as $rule) {
            $ruleId = is_array($rule) && is_string($rule['ruleId'] ?? null) ? strtolower($rule['ruleId']) : '';
            if (self::isGuid($ruleId) && is_string($rule['name'] ?? null)) {
                $rules[] = ['ruleId' => $ruleId, 'name' => $rule['name']];
            }
        }

        return $rules;
    }

    /**
     * Tells whether a value is a GUID such as `0f8fad5b-d9cb-469f-a165-70867728950e`.
     *
     * @param string $value The value.
     */
    public static function isGuid(string $value): bool
    {
        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value) === 1;
    }

    /**
     * Gets a job with its status.
     *
     * @param string $jobId The job.
     *
     * @return array<string, mixed> The job as returned by `GET /api/v1/jobs/{id}`.
     *
     * @throws ApiException If the job does not exist or the API does not respond.
     */
    public function job(string $jobId): array
    {
        return $this->json('GET', '/api/v1/jobs/' . rawurlencode($jobId));
    }

    /**
     * Downloads the first generated output of a job.
     *
     * @param string $jobId The job.
     *
     * @return array{content: string, contentType: string, fileName: string|null} The file, its content type and the name
     *                                                                             given by the rule, if the API reports it.
     *
     * @throws ApiException If the job has no outputs, expired in temporary storage or the API does not respond.
     */
    public function download(string $jobId): array
    {
        $result = $this->json('GET', '/api/v1/jobs/' . rawurlencode($jobId) . '/result');
        $href = $result['outputs'][0]['href'] ?? null;
        if (!is_string($href) || !str_starts_with($href, '/api/v1/jobs/')) {
            throw new ApiException(esc_html__('The document has no files to download: it has not been generated yet or it was already delivered.', 'sigixo-for-woocommerce'), 404);
        }

        return self::file($this->send('GET', $href));
    }

    /**
     * The name of a job status; the API returns it as a number, in the order of `JobStatus`.
     *
     * @param mixed $status The status as a number or as a name.
     *
     * @return string `received`, `rejected`, `queued`, `rendered`, `render_failed`, `delivered`, `partially_delivered` or empty.
     */
    public static function statusName(mixed $status): string
    {
        $names = ['received', 'rejected', 'queued', 'rendered', 'render_failed', 'delivered', 'partially_delivered'];
        if (is_int($status)) {
            return $names[$status] ?? '';
        }

        $name = is_string($status) ? strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $status)) : '';

        return in_array($name, $names, true) ? $name : '';
    }

    /**
     * Reads the file name from a `Content-Disposition` header, without folders.
     *
     * @param string $disposition The header.
     *
     * @return string|null The name, or `null` if absent.
     */
    public static function fileName(string $disposition): ?string
    {
        if (preg_match("/filename\\*=UTF-8''([^;]+)/i", $disposition, $m) === 1) {
            $name = rawurldecode(trim($m[1]));
        } elseif (preg_match('/filename="?([^";]+)"?/i', $disposition, $m) === 1) {
            $name = trim($m[1]);
        } else {
            return null;
        }

        $name = basename(str_replace('\\', '/', $name));

        return $name === '' || $name === '.' || $name === '..' ? null : $name;
    }

    /**
     * Checks that the URL and the token work, by listing a job.
     *
     * @throws ApiException If the API rejects the token or does not respond.
     */
    public function check(): void
    {
        $this->json('GET', '/api/v1/jobs?limit=1');
    }

    /**
     * @param array<string, mixed> $response
     *
     * @return array{content: string, contentType: string, fileName: string|null}
     */
    private static function file(array $response): array
    {
        return [
            'content' => wp_remote_retrieve_body($response),
            'contentType' => wp_remote_retrieve_header($response, 'content-type') ?: 'application/octet-stream',
            'fileName' => self::fileName((string) wp_remote_retrieve_header($response, 'content-disposition')),
        ];
    }

    /**
     * @param array<string, string> $headers
     *
     * @return array<string, mixed>
     */
    private function json(string $method, string $path, array $headers = [], ?string $body = null): array
    {
        $decoded = json_decode(wp_remote_retrieve_body($this->send($method, $path, $headers, $body)), true);
        if (!is_array($decoded)) {
            throw new ApiException(esc_html__('The API response is not valid JSON.', 'sigixo-for-woocommerce'), 0);
        }

        return $decoded;
    }

    /**
     * @param array<string, string> $headers
     *
     * @return array<string, mixed>
     */
    private function send(string $method, string $path, array $headers = [], ?string $body = null): array
    {
        $response = wp_remote_request(rtrim($this->baseUrl, '/') . $path, [
            'method' => $method,
            'timeout' => $this->timeout,
            'redirection' => 0,
            'headers' => $headers + [
                'Authorization' => 'Bearer ' . $this->token,
                'Accept' => 'application/json',
                'User-Agent' => 'sigixo-for-woocommerce/' . SIGIXO_WC_VERSION,
            ],
            'body' => $body,
        ]);
        if (is_wp_error($response)) {
            throw new ApiException(esc_html__('Could not reach the API.', 'sigixo-for-woocommerce'), 0, null, true);
        }

        $status = (int) wp_remote_retrieve_response_code($response);
        if ($status < 200 || $status >= 300) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the raw JSON body is parsed, not shown; the message is escaped where it is shown.
            throw ApiException::fromResponse($status, wp_remote_retrieve_body($response));
        }

        return $response;
    }
}
