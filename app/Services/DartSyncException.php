<?php

namespace App\Services;

use RuntimeException;

final class DartSyncException extends RuntimeException
{
    private const STAGES = ['configuration', 'lock', 'temporary_files', 'download', 'archive', 'database', 'xml', 'minimum_count', 'unknown'];

    private const REASONS = [
        'missing_key', 'lock_unavailable', 'temporary_file_failed', 'connection_failed',
        'http_error', 'response_read_failed', 'response_empty', 'response_too_large',
        'file_write_failed', 'api_error', 'invalid_archive', 'archive_contents_invalid',
        'xml_size_invalid', 'archive_read_failed', 'archive_integrity_failed',
        'xml_open_failed', 'xml_invalid', 'xml_structure_invalid', 'xml_fields_invalid',
        'corp_code_invalid', 'stock_code_invalid', 'company_name_invalid',
        'modify_date_invalid', 'duplicate_corp_code', 'too_few_companies', 'unexpected_error',
    ];

    public readonly string $stage;

    public readonly string $reason;

    public readonly ?string $status;

    public function __construct(string $stage, string $reason, ?string $status = null)
    {
        $this->stage = in_array($stage, self::STAGES, true) ? $stage : 'unknown';
        $this->reason = in_array($reason, self::REASONS, true) ? $reason : 'unexpected_error';
        $this->status = $status !== null && preg_match('/\A[0-9]{3}\z/', $status) ? $status : null;

        parent::__construct('Open DART company synchronization failed.');
    }
}
