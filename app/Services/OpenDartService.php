<?php

namespace App\Services;

use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;
use XMLReader;
use ZipArchive;

class OpenDartService
{
    private const URL = 'https://opendart.fss.or.kr/api/corpCode.xml';

    private const MAX_ZIP_BYTES = 30_000_000;

    private const MAX_XML_BYTES = 150_000_000;

    private const BATCH_SIZE = 100;

    private $resourceCheck = null;
    private array $temporaryPaths = [];

    private function checkResources(): void
    {
        if ($this->resourceCheck) {
            $bytes = 0;
            foreach ($this->temporaryPaths as $path) {
                clearstatcache(true, $path);
                $size = @filesize($path);
                if ($size === false) throw new DartSyncException('temporary_files', 'temporary_file_failed');
                $bytes += $size;
            }
            ($this->resourceCheck)($bytes);
        }
    }

    public function syncCompanies(?callable $resourceCheck = null): int
    {
        $this->resourceCheck = $resourceCheck;
        $lock = null;
        $zipPath = false;
        $xmlPath = false;
        $stage = 'configuration';

        try {
            $key = config('services.dart.key');
            if (! is_string($key) || trim($key) === '') {
                throw new DartSyncException($stage, 'missing_key');
            }

            // A persistent lock file avoids unlink/recreate races between processes.
            $stage = 'lock';
            $lock = fopen(storage_path('framework/cache/dart-companies.lock'), 'c');
            if ($lock === false || ! flock($lock, LOCK_EX | LOCK_NB)) {
                throw new DartSyncException($stage, 'lock_unavailable');
            }

            $this->checkResources();
            $stage = 'temporary_files';
            $zipPath = tempnam(storage_path('framework/cache'), 'dart-zip-');
            $xmlPath = tempnam(storage_path('framework/cache'), 'dart-xml-');
            if ($zipPath === false || $xmlPath === false) {
                throw new DartSyncException($stage, 'temporary_file_failed');
            }
            $this->temporaryPaths = [$zipPath, $xmlPath];

            $stage = 'download';
            $this->download($key, $zipPath);
            $this->checkResources();
            $stage = 'archive';
            $this->extractXml($zipPath, $xmlPath);

            $this->checkResources();
            $stage = 'database';
            return DB::transaction(function () use ($xmlPath, &$stage): int {
                $previous = DB::table('companies')->where('is_active', true)->count();
                DB::table('companies')->where('is_active', true)->update(['is_active' => false]);
                $stage = 'xml';
                $count = $this->importXml($xmlPath);
                $stage = 'minimum_count';
                $minimum = max(
                    1,
                    (int) config('services.dart.minimum_companies', 100),
                    (int) ceil($previous * (float) config('services.dart.minimum_previous_ratio', 0.5)),
                );
                if ($count < $minimum) {
                    throw new DartSyncException($stage, 'too_few_companies');
                }

                $this->checkResources();
                $stage = 'database';
                return $count;
            });
        } catch (Throwable $exception) {
            // Never retain exception messages or traces: they may contain credentials.
            if ($exception instanceof DartSyncException) {
                throw $exception;
            }
            throw new DartSyncException($stage, 'unexpected_error');
        } finally {
            $this->resourceCheck = null;
            $this->temporaryPaths = [];
            if ($zipPath !== false) {
                @unlink($zipPath);
            }
            if ($xmlPath !== false) {
                @unlink($xmlPath);
            }
            if (is_resource($lock)) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    private function download(string $key, string $path): void
    {
        $response = null;
        $connectionFailed = false;
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $this->checkResources();
            try {
                $response = Http::connectTimeout(10)->timeout(60)
                    ->withOptions(['stream' => true, 'allow_redirects' => false])
                    ->get(self::URL, ['crtfc_key' => $key]);
                $connectionFailed = false;
                if ($response->successful()) {
                    break;
                }
                if ($response->status() < 500 && $response->status() !== 429) {
                    throw new DartSyncException('download', 'http_error', (string) $response->status());
                }
            } catch (\Illuminate\Http\Client\ConnectionException $exception) {
                // Retry only connection failures, 429 and server errors.
                $connectionFailed = true;
            }
            if ($attempt < 2) {
                usleep(250_000 * ($attempt + 1));
            }
        }
        if ($response === null || ! $response->successful()) {
            if ($connectionFailed || $response === null) {
                throw new DartSyncException('download', 'connection_failed');
            }
            throw new DartSyncException('download', 'http_error', (string) $response->status());
        }

        $output = fopen($path, 'wb');
        if ($output === false) {
            throw new DartSyncException('download', 'file_write_failed');
        }
        try {
            $body = $response->toPsrResponse()->getBody();
            $size = 0;
            $nextCheck = 0;
            while (! $body->eof()) {
                if ($size >= $nextCheck) { $this->checkResources(); $nextCheck = $size + 1048576; }
                $chunk = $body->read(65536);
                if ($chunk === '') {
                    throw new DartSyncException('download', 'response_read_failed');
                }
                $size += strlen($chunk);
                if ($size > self::MAX_ZIP_BYTES) {
                    throw new DartSyncException('download', 'response_too_large');
                }
                if (fwrite($output, $chunk) !== strlen($chunk)) {
                    throw new DartSyncException('download', 'file_write_failed');
                }
            }
            if ($size === 0) {
                throw new DartSyncException('download', 'response_empty');
            }
        } finally {
            fclose($output);
        }
    }

    private function extractXml(string $zipPath, string $xmlPath): void
    {
        $zip = new ZipArchive;
        if ($zip->open($zipPath, ZipArchive::CHECKCONS) !== true) {
            // API errors can be XML even when the HTTP status is 200. Retain only
            // the three numeric status digits, never the response message or body.
            $prefix = @file_get_contents($zipPath, false, null, 0, 4096);
            if (is_string($prefix) && preg_match('/<status>\s*([0-9]{3})\s*<\/status>/', $prefix, $matches)) {
                throw new DartSyncException('archive', 'api_error', $matches[1]);
            }
            throw new DartSyncException('archive', 'invalid_archive');
        }
        try {
            if ($zip->numFiles !== 1 || strcasecmp($zip->getNameIndex(0), 'CORPCODE.xml') !== 0) {
                throw new DartSyncException('archive', 'archive_contents_invalid');
            }
            $stat = $zip->statIndex(0);
            if ($stat === false || $stat['size'] < 1 || $stat['size'] > self::MAX_XML_BYTES) {
                throw new DartSyncException('archive', 'xml_size_invalid');
            }
            $input = $zip->getStream($zip->getNameIndex(0));
            $output = fopen($xmlPath, 'wb');
            if ($input === false || $output === false) {
                if (is_resource($input)) {
                    fclose($input);
                }
                if (is_resource($output)) {
                    fclose($output);
                }
                throw new DartSyncException('archive', 'archive_read_failed');
            }
            try {
                $hash = hash_init('crc32b');
                $size = 0;
                $nextCheck = 0;
                while (! feof($input)) {
                    if ($size >= $nextCheck) { $this->checkResources(); $nextCheck = $size + 1048576; }
                    $chunk = fread($input, 65536);
                    if ($chunk === false || ($chunk === '' && ! feof($input))) {
                        throw new DartSyncException('archive', 'archive_read_failed');
                    }
                    $size += strlen($chunk);
                    if ($size > self::MAX_XML_BYTES || fwrite($output, $chunk) !== strlen($chunk)) {
                        throw new DartSyncException('archive', 'file_write_failed');
                    }
                    hash_update($hash, $chunk);
                }
                if ($size !== $stat['size'] || hash_final($hash) !== sprintf('%08x', $stat['crc'])) {
                    throw new DartSyncException('archive', 'archive_integrity_failed');
                }
            } finally {
                fclose($input);
                fclose($output);
            }
        } finally {
            $zip->close();
        }
    }

    private function importXml(string $path): int
    {
        $reader = new XMLReader;
        $previousErrors = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $batch = [];
        $seen = [];
        $root = false;
        $now = now();
        $nodes = 0;
        try {
            if (! $reader->open($path, null, LIBXML_NONET | LIBXML_COMPACT)) {
                throw new DartSyncException('xml', 'xml_open_failed');
            }
            while ($reader->read()) {
                if (++$nodes % 500 === 0) $this->checkResources();
                if ($reader->nodeType === XMLReader::DOC_TYPE) {
                    throw new DartSyncException('xml', 'xml_structure_invalid');
                }
                if ($reader->nodeType !== XMLReader::ELEMENT) {
                    continue;
                }
                if ($reader->depth === 0) {
                    if ($root || $reader->name !== 'result') {
                        throw new DartSyncException('xml', 'xml_structure_invalid');
                    }
                    $root = true;
                } elseif ($reader->depth === 1) {
                    if ($reader->name !== 'list') {
                        throw new DartSyncException('xml', 'xml_structure_invalid');
                    }
                    $element = simplexml_load_string($reader->readOuterXml(), 'SimpleXMLElement', LIBXML_NONET);
                    if ($element === false) {
                        throw new DartSyncException('xml', 'xml_invalid');
                    }
                    $fields = [];
                    foreach ($element->children() as $child) {
                        $name = $child->getName();
                        if (isset($fields[$name]) || $child->count() > 0) {
                            throw new DartSyncException('xml', 'xml_fields_invalid');
                        }
                        $fields[$name] = trim((string) $child);
                    }
                    foreach (['corp_code', 'corp_name', 'stock_code', 'modify_date'] as $required) {
                        if (! array_key_exists($required, $fields)) {
                            throw new DartSyncException('xml', 'xml_fields_invalid');
                        }
                    }
                    if ($fields['stock_code'] === '') {
                        continue;
                    }
                    $date = DateTimeImmutable::createFromFormat('!Ymd', $fields['modify_date']);
                    if (! preg_match('/\A[0-9]{8}\z/', $fields['corp_code'])) {
                        throw new DartSyncException('xml', 'corp_code_invalid');
                    }
                    if (! preg_match('/\A[0-9A-Za-z]{6}\z/', $fields['stock_code'])) {
                        throw new DartSyncException('xml', 'stock_code_invalid');
                    }
                    if ($fields['corp_name'] === '' || mb_strlen($fields['corp_name']) > 255 ||
                        mb_strlen($fields['corp_eng_name'] ?? '') > 255) {
                        throw new DartSyncException('xml', 'company_name_invalid');
                    }
                    if (! $date || $date->format('Ymd') !== $fields['modify_date']) {
                        throw new DartSyncException('xml', 'modify_date_invalid');
                    }
                    if (isset($seen[$fields['corp_code']])) {
                        throw new DartSyncException('xml', 'duplicate_corp_code');
                    }
                    $seen[$fields['corp_code']] = true;
                    $batch[] = [
                        'corp_code' => $fields['corp_code'],
                        'stock_code' => $fields['stock_code'],
                        'corp_name' => $fields['corp_name'],
                        'corp_eng_name' => ($fields['corp_eng_name'] ?? '') !== '' ? $fields['corp_eng_name'] : null,
                        'modify_date' => $date->format('Y-m-d'),
                        'is_active' => true,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                    if (count($batch) >= self::BATCH_SIZE) {
                        $this->checkResources();
                        $this->upsert($batch);
                        $batch = [];
                    }
                }
            }
            if (! $root || libxml_get_errors() !== []) {
                throw new DartSyncException('xml', 'xml_invalid');
            }
            if ($batch !== []) {
                $this->upsert($batch);
            }

            return count($seen);
        } finally {
            $reader->close();
            libxml_clear_errors();
            libxml_use_internal_errors($previousErrors);
        }
    }

    private function upsert(array $batch): void
    {
        try {
            $existing = DB::table('companies')->whereIn('corp_code', array_column($batch, 'corp_code'))
                ->get(['id', 'corp_code', 'stock_code'])->keyBy('corp_code');
            foreach ($batch as $company) {
                $old = $existing->get($company['corp_code']);
                if ($old && $old->stock_code !== $company['stock_code']) {
                    DB::table('companies')->where('id', $old->id)->update(['is_krx_listed' => false, 'krx_market' => null]);
                }
            }
            DB::table('companies')->upsert($batch, ['corp_code'], [
                'stock_code', 'corp_name', 'corp_eng_name', 'modify_date', 'is_active', 'updated_at',
            ]);
        } catch (Throwable $exception) {
            throw new DartSyncException('database', 'unexpected_error');
        }
    }
}
