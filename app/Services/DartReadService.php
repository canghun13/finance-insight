<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

class DartReadService
{
    private const PREFIX = 'dart-read:v1:';
    private const MAX_BYTES = 262144;
    private const MAX_ENTRIES = 80;
    private const RETENTION = 604800;

    public function company(string $corpCode): array
    {
        return $this->cached('company:'.$corpCode, fn () => $this->request('company.json', ['corp_code' => $corpCode], false));
    }

    public function statements(string $corpCode, string $year, string $report, string $scope): array
    {
        $params = ['corp_code' => $corpCode, 'bsns_year' => $year, 'reprt_code' => $report, 'fs_div' => $scope];

        return $this->cached('statements:'.implode(':', $params), fn () => $this->request('fnlttSinglAcntAll.json', $params, true));
    }

    public function disclosures(array $params): array
    {
        return $this->cached('query:'.hash('sha256', json_encode($params, JSON_THROW_ON_ERROR)),
            fn () => $this->request('list.json', $params, 'disclosures'),
            'dart-disclosures:v1:', 300, 60, 3600, 60);
    }

    /** Discovery must not use cached or stale disclosure pages. */
    public function discoveryDisclosures(array $params): ?array
    {
        return $this->request('list.json', $params, 'disclosures');
    }

    /** Uncached company observation for the bounded discovery review worker. */
    public function discoveryCompany(string $corpCode): ?array
    {
        return $this->request('company.json', ['corp_code' => $corpCode], false);
    }

    /** Reuse only a fresh, previously verified company response; never fetch here. */
    public function cachedClosingMonth(string $corpCode): ?int
    {
        $entry = Cache::get(self::PREFIX.'company:'.$corpCode);
        if (! $this->fresh($entry)) return null;
        $month = $entry['data']['acc_mt'] ?? null;
        return is_string($month) && preg_match('/\A(?:0[1-9]|1[0-2])\z/', $month) ? (int) $month : null;
    }

    private function cached(string $suffix, callable $fetch, string $prefix = self::PREFIX, int $freshSeconds = 86400, int $emptySeconds = 3600, int $retention = self::RETENTION, int $maxEntries = self::MAX_ENTRIES): array
    {
        $key = $prefix.$suffix;
        $entry = Cache::get($key);
        if ($this->fresh($entry)) {
            return $this->result($entry, false);
        }

        $lock = Cache::lock($key.':lock', 45);
        if (! $lock->get()) {
            if ($this->usable($entry)) return $this->result($entry, true);
            throw new DartReadException('busy');
        }

        try {
            $entry = Cache::get($key);
            if ($this->fresh($entry)) return $this->result($entry, false);
            try {
                $data = $fetch();
            } catch (DartReadException $exception) {
                if ($this->usable($entry)) return $this->result($entry, true);
                throw $exception;
            }
            $now = now()->timestamp;
            $new = ['data' => $data, 'fetched_at' => $now, 'fresh_until' => $now + ($data === null ? $emptySeconds : $freshSeconds), 'expires_at' => $now + ($data === null ? $emptySeconds : $retention)];
            $this->store($key, $new, $prefix, $maxEntries);

            return $this->result($new, false);
        } finally {
            $lock->release();
        }
    }

    private function fresh(mixed $entry): bool
    {
        return is_array($entry) && isset($entry['fresh_until'], $entry['expires_at']) && now()->timestamp < $entry['fresh_until'] && now()->timestamp < $entry['expires_at'];
    }

    private function usable(mixed $entry): bool
    {
        return is_array($entry) && isset($entry['expires_at'], $entry['data']) && now()->timestamp < $entry['expires_at'];
    }

    private function result(array $entry, bool $stale): array
    {
        return ['data' => $entry['data'], 'meta' => ['fetched_at' => gmdate('Y-m-d\TH:i:s\Z', $entry['fetched_at']), 'stale' => $stale]];
    }

    private function store(string $key, array $entry, string $prefix, int $maxEntries): void
    {
        if (strlen(serialize($entry)) > self::MAX_BYTES) return;
        $lock = Cache::lock($prefix.'index-lock', 30);
        if (! $lock->get()) return;
        try {
            $indexKey = $prefix.'index';
            $index = Cache::get($indexKey, []);
            if (! is_array($index)) $index = [];
            foreach ($index as $oldKey => $expiry) {
                if ($expiry <= now()->timestamp) {
                    Cache::forget($oldKey);
                    unset($index[$oldKey]);
                }
            }
            $admitted = isset($index[$key]) || count($index) < $maxEntries;
            if ($admitted) $index[$key] = $entry['expires_at'];
            // Record ownership first so interruption cannot leave untracked entries.
            Cache::forever($indexKey, $index);
            if ($admitted) Cache::put($key, $entry, $entry['expires_at'] - now()->timestamp);
        } finally {
            $lock->release();
        }
    }

    private function request(string $endpoint, array $params, bool|string $statements): ?array
    {
        $key = config('services.dart.key');
        if (! is_string($key) || trim($key) === '') throw new DartReadException('configuration');
        try {
            $response = Http::connectTimeout(3)->timeout(8)->withOptions(['stream' => true, 'allow_redirects' => false])
                ->get('https://opendart.fss.or.kr/api/'.$endpoint, ['crtfc_key' => $key] + $params);
            if (! $response->successful()) {
                if ($response->status() === 429) throw new DartReadException('upstream_limit');
                if ($response->status() >= 500) throw new DartReadException('upstream_unavailable');
                throw new DartReadException('upstream_http', 502);
            }
            $stream = $response->toPsrResponse()->getBody();
            $body = '';
            while (! $stream->eof()) {
                $chunk = $stream->read(16384);
                if ($chunk === '' && ! $stream->eof()) throw new DartReadException('invalid_response', 502);
                $body .= $chunk;
                if (strlen($body) > self::MAX_BYTES) throw new DartReadException('response_too_large', 502);
            }
            $json = json_decode($body, true, 64, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (DartReadException $exception) {
            throw $exception;
        } catch (ConnectionException $exception) {
            throw new DartReadException('timeout', 504);
        } catch (Throwable $exception) {
            throw new DartReadException('invalid_response', 502);
        }
        if (! is_array($json) || ! isset($json['status']) || ! is_string($json['status'])) throw new DartReadException('invalid_response', 502);
        if ($json['status'] === '013') return null;
        if ($json['status'] !== '000') {
            $reason = match ($json['status']) {
                '010', '011', '012', '901' => 'configuration',
                '020', '021' => 'upstream_limit',
                '100', '101' => 'upstream_request',
                default => 'upstream_unavailable',
            };
            throw new DartReadException($reason, in_array($json['status'], ['100', '101'], true) ? 502 : 503);
        }
        if ($statements === 'disclosures') {
            foreach (['page_no', 'page_count', 'total_count', 'total_page'] as $field) {
                if (! isset($json[$field]) || ! is_scalar($json[$field]) || ! ctype_digit((string) $json[$field]) || strlen((string) $json[$field]) > 9) throw new DartReadException('invalid_response', 502);
            }
            $maximum = $params['page_count'] ?? 20;
            if (! ctype_digit((string) $maximum) || (int) $maximum < 1 || (int) $maximum > 100 || ! isset($json['list']) || ! is_array($json['list']) || ! array_is_list($json['list']) || count($json['list']) > (int) $maximum) throw new DartReadException('invalid_response', 502);
            $rows = [];
            foreach ($json['list'] as $row) {
                if (! is_array($row) || ! isset($row['rcept_no'], $row['report_nm'], $row['corp_name'], $row['rcept_dt']) || ! is_string($row['rcept_no']) || ! preg_match('/\A[0-9]{14}\z/', $row['rcept_no']) || ! is_string($row['report_nm']) || ! is_string($row['corp_name']) || ! is_string($row['rcept_dt']) || ! preg_match('/\A[0-9]{8}\z/', $row['rcept_dt'])) throw new DartReadException('invalid_response', 502);
                $item = [];
                foreach (['corp_cls', 'corp_name', 'corp_code', 'stock_code', 'report_nm', 'rcept_no', 'flr_nm', 'rcept_dt', 'rm'] as $field) {
                    $value = $row[$field] ?? null;
                    if ($value !== null && ! is_string($value)) throw new DartReadException('invalid_response', 502);
                    $item[$field] = $value === '' ? null : $value;
                }
                $rows[] = $item;
            }
            return ['items' => $rows, 'pagination' => array_map('intval', array_intersect_key($json, array_flip(['page_no', 'page_count', 'total_count', 'total_page'])))];
        }
        if ($statements === true) {
            if (! isset($json['list']) || ! is_array($json['list']) || ! array_is_list($json['list'])) throw new DartReadException('invalid_response', 502);
            $fields = ['rcept_no', 'sj_div', 'sj_nm', 'account_id', 'account_nm', 'account_detail', 'thstrm_nm', 'thstrm_amount', 'thstrm_add_amount', 'frmtrm_nm', 'frmtrm_amount', 'frmtrm_q_nm', 'frmtrm_q_amount', 'frmtrm_add_amount', 'bfefrmtrm_nm', 'bfefrmtrm_amount', 'ord', 'currency'];
            $rows = [];
            foreach ($json['list'] as $row) {
                if (! is_array($row) || ! isset($row['sj_div'], $row['account_nm']) || ! is_string($row['sj_div']) || ! is_string($row['account_nm'])) throw new DartReadException('invalid_response', 502);
                $item = [];
                foreach ($fields as $field) {
                    $value = $row[$field] ?? null;
                    if ($value !== null && ! is_string($value)) throw new DartReadException('invalid_response', 502);
                    $item[$field] = $value !== null && (trim($value) === '' || (str_ends_with($field, '_amount') && trim($value) === '-')) ? null : $value;
                }
                $rows[] = $item;
            }
            return $rows;
        }
        if (! isset($json['corp_name']) || ! is_string($json['corp_name']) || $json['corp_name'] === '') throw new DartReadException('invalid_response', 502);
        $result = [];
        foreach (['corp_name', 'corp_name_eng', 'stock_name', 'ceo_nm', 'corp_cls', 'adres', 'hm_url', 'induty_code', 'est_dt', 'acc_mt'] as $field) {
            $value = $json[$field] ?? null;
            if ($value !== null && ! is_string($value)) throw new DartReadException('invalid_response', 502);
            $result[$field] = $value === '' ? null : $value;
        }
        return $result;
    }
}
