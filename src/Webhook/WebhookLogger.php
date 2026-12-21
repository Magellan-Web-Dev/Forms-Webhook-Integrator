<?php
declare(strict_types=1);

namespace FormsWebhookIntegrator\Webhook;

if (!defined('ABSPATH')) exit;

use FormsWebhookIntegrator\Database\DatabaseManager;

/**
 * Persists and retrieves webhook request logs in the plugin's custom database table.
 *
 * Each call to log() inserts a single row. Before storing, values of sensitive
 * fields (passwords, tokens, etc.) are replaced with [REDACTED] in both
 * submission_data and the fields array, and both the encoded request payload
 * and the response body are capped at 64 KB to prevent the table from
 * ballooning on large payloads. Only the logged copy is altered.
 *
 * Old entries are automatically pruned by the daily WP-Cron event
 * (FWI_cleanup_old_logs) registered in Plugin::init().
 *
 * @see DatabaseManager For the table schema and purge logic.
 */
final class WebhookLogger
{
    private const MAX_BODY_BYTES = 65536;

    private const SENSITIVE_FIELD_PATTERNS = [
        'password', 'pass', 'pwd', 'secret', 'token', 'api_key',
        'ssn', 'social_security', 'credit_card', 'cc_number', 'cvv', 'card_number',
    ];

    private const REDACTED = '[REDACTED]';

    private const TRUNCATED_NOTICE = 'Request payload exceeded the 64 KB log limit.';

    /**
     * Inserts a new log entry into the custom database table.
     *
     * success is set to 1 when responseCode is 200, 201, 202, or 204, and 0 for
     * everything else including transport errors (responseCode = 0).
     *
     * @param array<string, mixed> $requestData  The form-data payload that was POSTed.
     * @param string               $requestUrl   The fully-qualified webhook URL.
     * @param int                  $responseCode HTTP status code, or 0 for transport errors.
     * @param string               $responseData Raw response body, or JSON error object.
     *
     * @return void
     */
    public function log(
        array $requestData,
        string $requestUrl,
        int $responseCode,
        string $responseData,
        string $webhookLabel = ''
    ): void {
        global $wpdb;

        $logData  = $this->redactSensitiveFields($requestData);
        $encoded  = wp_json_encode($logData) ?: '{}';

        // Over the cap, first replace the fields array: its values duplicate
        // submission_data, so when submission_data alone fits it is still
        // logged intact. fields stays a JSON array holding a single marker.
        if (strlen($encoded) > self::MAX_BODY_BYTES && isset($logData['fields']) && is_array($logData['fields'])) {
            $logData['fields'] = [['_truncated' => self::TRUNCATED_NOTICE]];
            $encoded = wp_json_encode($logData) ?: '{}';
        }

        if (strlen($encoded) > self::MAX_BODY_BYTES) {
            if (isset($logData['submission_data']) && is_array($logData['submission_data'])) {
                $logData['submission_data'] = ['_truncated' => self::TRUNCATED_NOTICE];
            }
            $encoded = wp_json_encode($logData) ?: '{}';
        }

        if (strlen($responseData) > self::MAX_BODY_BYTES) {
            $responseData = mb_substr($responseData, 0, self::MAX_BODY_BYTES) . ' [TRUNCATED]';
        }

        $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            DatabaseManager::getTableName(),
            [
                'success'       => in_array($responseCode, [200, 201, 202, 204], true) ? 1 : 0,
                'webhook_label' => $webhookLabel,
                'request_url'   => $this->redactSensitiveUrl($requestUrl),
                'request_data'  => $encoded,
                'response_data' => $responseData,
                'response_code' => $responseCode,
                'created_at'    => current_time('mysql', true),
            ],
            ['%d', '%s', '%s', '%s', '%s', '%d', '%s']
        );
    }

    /**
     * Returns the distinct non-empty webhook labels present in the log table.
     *
     * Used to populate the webhook filter dropdown on the Delivery Log page.
     *
     * @return list<string>
     */
    public function getDistinctWebhookLabels(): array
    {
        global $wpdb;

        $table = DatabaseManager::getTableName();

        $rows = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            "SELECT DISTINCT webhook_label FROM `{$table}` WHERE webhook_label != '' ORDER BY webhook_label ASC"
        );

        return is_array($rows) ? array_values(array_filter($rows, 'is_string')) : [];
    }

    /**
     * Retrieves all log entries from the custom table, ordered newest-first.
     *
     * Used by CSV/JSON export where the full dataset is needed. For the Delivery
     * Log page UI use getLogsPaginated() instead.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getLogs(): array
    {
        global $wpdb;

        $table   = DatabaseManager::getTableName();
        $results = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            "SELECT * FROM `{$table}` ORDER BY created_at DESC",
            ARRAY_A
        );

        return is_array($results) ? $results : [];
    }

    /**
     * Returns a single page of log rows, newest-first, with optional filters.
     *
     * @param int    $page        1-based page number.
     * @param int    $perPage     Rows per page (clamped to 1–100 by callers).
     * @param bool   $errorsOnly  When true, only rows with success = 0 are returned.
     * @param string $filterYear  Four-digit year string, or '' for all years.
     * @param string $filterMonth Two-digit month string ('01'–'12'), or '' for all months.
     * @param string $search      Substring searched against the request_data column.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getLogsPaginated(
        int $page = 1,
        int $perPage = 10,
        bool $errorsOnly = false,
        string $filterYear = '',
        string $filterMonth = '',
        string $search = '',
        string $webhookLabel = ''
    ): array {
        global $wpdb;

        $table  = DatabaseManager::getTableName();
        $offset = ($page - 1) * $perPage;

        [$where, $values] = $this->buildWhereClause($errorsOnly, $filterYear, $filterMonth, $search, $webhookLabel);

        $values[] = $perPage;
        $values[] = $offset;

        $sql = "SELECT * FROM `{$table}` {$where} ORDER BY created_at DESC LIMIT %d OFFSET %d";

        $results = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $wpdb->prepare($sql, $values), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            ARRAY_A
        );

        return is_array($results) ? $results : [];
    }

    /**
     * Returns the total number of rows matching the given filters.
     *
     * @param bool   $errorsOnly
     * @param string $filterYear
     * @param string $filterMonth
     * @param string $search
     * @param string $webhookLabel
     *
     * @return int
     */
    public function getLogCount(
        bool $errorsOnly = false,
        string $filterYear = '',
        string $filterMonth = '',
        string $search = '',
        string $webhookLabel = ''
    ): int {
        global $wpdb;

        $table = DatabaseManager::getTableName();

        [$where, $values] = $this->buildWhereClause($errorsOnly, $filterYear, $filterMonth, $search, $webhookLabel);

        $sql = "SELECT COUNT(*) FROM `{$table}` {$where}";

        $count = $values
            ? $wpdb->get_var($wpdb->prepare($sql, $values)) // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared
            : $wpdb->get_var($sql); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

        return (int) $count;
    }

    /**
     * Returns the distinct calendar years and months that have log entries,
     * for populating the Delivery Log page filter dropdowns.
     *
     * @param bool   $errorsOnly   When true, only considers error rows.
     * @param string $webhookLabel When non-empty, only considers rows with this label.
     *
     * @return array{years: list<string>, months: list<string>}
     */
    public function getDistinctDates(bool $errorsOnly = false, string $webhookLabel = ''): array
    {
        global $wpdb;

        $table      = DatabaseManager::getTableName();
        $conditions = [];
        $values     = [];

        if ($errorsOnly) {
            $conditions[] = 'success = 0';
        }
        if ($webhookLabel !== '') {
            $conditions[] = 'webhook_label = %s';
            $values[]     = $webhookLabel;
        }

        $where = $conditions ? 'WHERE ' . implode(' AND ', $conditions) : '';

        $sql  = "SELECT DISTINCT DATE_FORMAT(created_at, '%Y-%m') FROM `{$table}` {$where} ORDER BY 1 DESC";
        $rows = $values
            ? $wpdb->get_col($wpdb->prepare($sql, $values)) // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared
            : $wpdb->get_col($sql); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared

        if (!is_array($rows)) {
            return ['years' => [], 'months' => []];
        }

        $years  = [];
        $months = [];

        foreach ($rows as $ym) {
            if (!is_string($ym) || strlen($ym) < 7) continue;
            $y = substr($ym, 0, 4);
            $m = substr($ym, 5, 2);
            if (!in_array($y, $years, true))  $years[]  = $y;
            if (!in_array($m, $months, true)) $months[] = $m;
        }

        sort($months);

        return ['years' => $years, 'months' => $months];
    }

    /**
     * Deletes a single log row by its primary key.
     *
     * @param int $id The row ID to delete.
     *
     * @return void
     */
    public function deleteLog(int $id): void
    {
        global $wpdb;

        $wpdb->delete( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            DatabaseManager::getTableName(),
            ['id' => $id],
            ['%d']
        );
    }

    /**
     * Removes all rows from the custom log table.
     *
     * Uses TRUNCATE for efficiency; this also resets the auto-increment counter.
     *
     * @return void
     */
    public function clearLogs(): void
    {
        global $wpdb;

        $table = DatabaseManager::getTableName();
        $wpdb->query("TRUNCATE TABLE `{$table}`"); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
    }

    /**
     * Replaces values of known-sensitive field names with [REDACTED] in every
     * payload block that can carry admin- or visitor-supplied values.
     *
     * custom_parameters is covered alongside the submitted values because a
     * configured query parameter may itself be a credential (e.g. api_key). Such
     * values are already redacted in the logged URL by redactSensitiveUrl(), so
     * leaving the payload copy in the clear would defeat that. Only the persisted
     * log row is affected — the outbound webhook still receives the real values.
     *
     * @param array<string, mixed> $requestData
     *
     * @return array<string, mixed>
     */
    private function redactSensitiveFields(array $requestData): array
    {
        if (isset($requestData['custom_parameters']) && is_array($requestData['custom_parameters'])) {
            foreach (array_keys($requestData['custom_parameters']) as $key) {
                if (self::isSensitiveName($key)) {
                    $requestData['custom_parameters'][$key] = self::REDACTED;
                }
            }
        }

        return $this->redactSubmittedValues($requestData);
    }

    /**
     * Redacts sensitive submitted values in submission_data and the fields
     * array together, so a value hidden in one representation cannot leak
     * through the other.
     *
     * WebhookHandler builds fields[i] from the same input entry as the i-th
     * submission_data key, and JSON round-trips (retry replays) keep that
     * order, so the two are paired by position. A paired field is sensitive
     * when its submission_data key, its fields id, or its fields label matches
     * a sensitive pattern — covering structured fields whose explicit id or
     * label differs from the key (e.g. a classic Elementor field keyed
     * "field_1a2b" but labelled "Password") — and is then redacted in both.
     *
     * Any fields entry whose own id or label is sensitive is always redacted.
     * If the two blocks cannot be paired (the handler never produces such a
     * payload), any fields value identical to a redacted submission_data value
     * is also redacted, erring on the side of hiding too much. Payloads queued
     * before the fields array existed are redacted exactly as before.
     *
     * @param array<string, mixed> $requestData
     *
     * @return array<string, mixed>
     */
    private function redactSubmittedValues(array $requestData): array
    {
        $hasSubmission = isset($requestData['submission_data']) && is_array($requestData['submission_data']);
        $hasFields     = isset($requestData['fields']) && is_array($requestData['fields']);

        $submission = $hasSubmission ? $requestData['submission_data'] : [];
        $fieldList  = $hasFields ? $requestData['fields'] : [];
        $keys       = array_keys($submission);
        $paired     = array_is_list($fieldList) && count($fieldList) === count($keys);

        $redactedValues = [];

        foreach ($keys as $index => $key) {
            $entry = $paired ? $fieldList[$index] : null;

            if (!self::isSensitiveName($key) && !self::isSensitiveFieldEntry($entry)) {
                continue;
            }

            $redactedValues[] = $submission[$key];
            $submission[$key] = self::REDACTED;

            if (is_array($entry) && array_key_exists('value', $entry)) {
                $fieldList[$index]['value'] = self::REDACTED;
            }
        }

        foreach ($fieldList as $index => $entry) {
            if (!is_array($entry) || !array_key_exists('value', $entry)) {
                continue;
            }

            if (
                self::isSensitiveFieldEntry($entry) ||
                (!$paired && in_array($entry['value'], $redactedValues, true))
            ) {
                $fieldList[$index]['value'] = self::REDACTED;
            }
        }

        if ($hasSubmission) {
            $requestData['submission_data'] = $submission;
        }

        if ($hasFields) {
            $requestData['fields'] = $fieldList;
        }

        return $requestData;
    }

    /**
     * Whether a fields entry's id or label marks it as sensitive.
     *
     * @param mixed $entry One element of the payload's fields array.
     *
     * @return bool
     */
    private static function isSensitiveFieldEntry(mixed $entry): bool
    {
        if (!is_array($entry)) {
            return false;
        }

        foreach (['id', 'label'] as $part) {
            if (isset($entry[$part]) && is_scalar($entry[$part]) && self::isSensitiveName($entry[$part])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a field name, id, label, or parameter name contains one of the
     * sensitive patterns (case-insensitive substring match).
     *
     * @param int|string|float|bool $name
     *
     * @return bool
     */
    private static function isSensitiveName(int|string|float|bool $name): bool
    {
        $lower = strtolower((string) $name);

        foreach (self::SENSITIVE_FIELD_PATTERNS as $pattern) {
            if (str_contains($lower, $pattern)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Redacts query-string parameters whose names match sensitive field patterns
     * so tokens embedded in webhook URLs are not persisted to the log table.
     */
    private function redactSensitiveUrl(string $url): string
    {
        $parts = wp_parse_url($url);
        if (empty($parts['query'])) {
            return $url;
        }

        parse_str($parts['query'], $params);
        $redacted = false;
        foreach (array_keys($params) as $key) {
            if (self::isSensitiveName($key)) {
                $params[$key] = self::REDACTED;
                $redacted     = true;
            }
        }

        if (!$redacted) {
            return $url;
        }

        $scheme   = isset($parts['scheme'])   ? $parts['scheme'] . '://' : '';
        $host     = $parts['host']   ?? '';
        $port     = isset($parts['port'])     ? ':' . $parts['port']     : '';
        $path     = $parts['path']   ?? '';
        $query    = '?' . http_build_query($params);
        $fragment = isset($parts['fragment']) ? '#' . $parts['fragment'] : '';

        return $scheme . $host . $port . $path . $query . $fragment;
    }

    /**
     * Builds a SQL WHERE clause and a corresponding ordered values array from
     * the provided filter parameters.
     *
     * @param bool   $errorsOnly
     * @param string $filterYear
     * @param string $filterMonth
     * @param string $search
     *
     * @return array{0: string, 1: list<mixed>}
     */
    private function buildWhereClause(
        bool $errorsOnly,
        string $filterYear,
        string $filterMonth,
        string $search,
        string $webhookLabel = ''
    ): array {
        global $wpdb;

        $conditions = [];
        $values     = [];

        if ($errorsOnly) {
            $conditions[] = 'success = 0';
        }

        if ($filterYear !== '' && ctype_digit($filterYear) && strlen($filterYear) === 4) {
            $conditions[] = 'YEAR(created_at) = %d';
            $values[]     = (int) $filterYear;
        }

        if ($filterMonth !== '' && ctype_digit($filterMonth) && (int) $filterMonth >= 1 && (int) $filterMonth <= 12) {
            $conditions[] = 'MONTH(created_at) = %d';
            $values[]     = (int) $filterMonth;
        }

        if ($search !== '') {
            $conditions[] = 'request_data LIKE %s';
            $values[]     = '%' . $wpdb->esc_like($search) . '%';
        }

        if ($webhookLabel !== '') {
            $conditions[] = 'webhook_label = %s';
            $values[]     = $webhookLabel;
        }

        $where = $conditions ? 'WHERE ' . implode(' AND ', $conditions) : '';

        return [$where, $values];
    }
}
