<?php

namespace App\Services;

use DOMDocument;
use DOMXPath;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;

final class KrxListedCompanies
{
    private const URL = 'https://kind.krx.co.kr/corpgeneral/corpList.do';
    private const MARKETS = ['KOSPI' => 'stockMkt', 'KOSDAQ' => 'kosdaqMkt', 'KONEX' => 'konexMkt'];

    private $resourceCheck = null;

    private function checkResources(): void
    {
        if ($this->resourceCheck) ($this->resourceCheck)();
    }

    public function sync(bool $dryRun, ?callable $resourceCheck = null): array
    {
        // Share the DART lock: stock codes must not change during matching.
        $lock = fopen(storage_path('framework/cache/dart-companies.lock'), 'c');
        if (! $lock || ! flock($lock, LOCK_EX | LOCK_NB)) throw new RuntimeException('Company synchronization is already running.');
        $this->resourceCheck = $resourceCheck;
        try {
            $this->checkResources();
            $listed = [];
            foreach (self::MARKETS as $market => $parameter) {
                $this->checkResources();
                $rows = $this->download($parameter);
                if (count($rows) < (int) config('services.krx.minimum_by_market.'.$market, 1)) throw new RuntimeException('KRX market list is unexpectedly small: '.$market);
                foreach ($rows as $company) {
                    $key = 's'.$company['code'];
                    if (isset($listed[$key])) throw new RuntimeException('Duplicate KRX stock code: '.$company['code']);
                    $listed[$key] = $company + ['market' => $market];
                }
            }
            if (count($listed) < (int) config('services.krx.minimum_companies', 1000)) {
                throw new RuntimeException('KRX list is unexpectedly small.');
            }
            $this->checkResources();
            return DB::transaction(function () use ($listed, $dryRun) {
                $companies = DB::table('companies')->where('is_active', true)->get(['id', 'stock_code']);
                $byCode = [];
                foreach ($companies as $index => $company) {
                    if ($index % 500 === 0) $this->checkResources();
                    $key = 's'.$company->stock_code;
                    if (isset($byCode[$key]) && isset($listed[$key])) throw new RuntimeException('Multiple active DART companies share stock code: '.$company->stock_code);
                    $byCode[$key] = $company->id;
                }
                $matched = ['KOSPI' => [], 'KOSDAQ' => [], 'KONEX' => []];
                $missing = [];
                foreach ($listed as $key => $company) {
                    if (isset($byCode[$key])) $matched[$company['market']][] = $byCode[$key];
                    else $missing[] = $company;
                }
                $ratio = (float) config('services.krx.minimum_previous_ratio', 0.8);
                if ($ratio <= 0 || $ratio > 1) throw new RuntimeException('Invalid KRX minimum ratio configuration.');
                foreach ($matched as $market => $ids) {
                    $previous = DB::table('companies')->where('is_krx_listed', true)->where('krx_market', $market)->count();
                    if (count($ids) < (int) ceil($previous * $ratio)) throw new RuntimeException('Matched KRX companies decreased unexpectedly in '.$market.'.');
                }
                if (! $dryRun) {
                    DB::table('companies')->where('is_krx_listed', true)->update(['is_krx_listed' => false, 'krx_market' => null]);
                    foreach ($matched as $market => $ids) {
                        foreach (array_chunk($ids, 500) as $chunk) {
                            $this->checkResources();
                            DB::table('companies')->whereIn('id', $chunk)->update(['is_krx_listed' => true, 'krx_market' => $market]);
                        }
                    }
                }
                $this->checkResources();
                return ['total' => count($listed), 'matched' => array_sum(array_map('count', $matched)), 'markets' => array_map('count', $matched), 'missing' => $missing];
            });
        } finally {
            $this->resourceCheck = null;
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function download(string $market): array
    {
        $response = Http::connectTimeout(10)->timeout(60)->withOptions(['stream' => true, 'allow_redirects' => false])
            ->get(self::URL, ['method' => 'download', 'searchType' => '13', 'marketType' => $market]);
        if (! $response->successful()) throw new RuntimeException('KRX download failed: HTTP '.$response->status());
        $stream = $response->toPsrResponse()->getBody();
        $body = '';
        $nextCheck = 0;
        while (! $stream->eof()) {
            if (strlen($body) >= $nextCheck) {
                $this->checkResources();
                $nextCheck = strlen($body) + 1048576;
            }
            $chunk = $stream->read(16384);
            if ($chunk === '' && ! $stream->eof()) throw new RuntimeException('Invalid KRX response stream.');
            $body .= $chunk;
            if (strlen($body) > 8000000) throw new RuntimeException('KRX response is too large.');
        }
        if (! mb_check_encoding($body, 'UTF-8')) {
            if (! mb_check_encoding($body, 'CP949')) throw new RuntimeException('Invalid KRX response encoding.');
            $body = mb_convert_encoding($body, 'UTF-8', 'CP949');
        }
        // The bytes are now UTF-8; do not let the original EUC-KR meta tag
        // cause the HTML parser to decode them a second time.
        $body = preg_replace_callback('/<meta\b[^>]*>/i', static fn ($m) => preg_replace('/charset\s*=\s*[\w-]+/i', 'charset=UTF-8', $m[0]), $body);
        $this->checkResources();
        $previous = libxml_use_internal_errors(true);
        try {
            $document = new DOMDocument();
            if (! $document->loadHTML('<?xml encoding="UTF-8">'.$body, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) throw new RuntimeException('Invalid KRX HTML.');
            $xpath = new DOMXPath($document);
            $tables = $xpath->query('//*[local-name()="table" and (namespace-uri()="" or namespace-uri()="http://www.w3.org/1999/xhtml")]');
            if ($tables->length !== 1) throw new RuntimeException('Invalid KRX table.');
            $rows = $xpath->query('.//*[local-name()="tr" and (namespace-uri()="" or namespace-uri()="http://www.w3.org/1999/xhtml")]', $tables->item(0));
            if ($rows->length < 2) throw new RuntimeException('Empty KRX market list.');
            $headers = $xpath->query('./*[local-name()="th" and (namespace-uri()="" or namespace-uri()="http://www.w3.org/1999/xhtml")]', $rows->item(0));
            if ($headers->length < 3 || trim($headers->item(0)->textContent) !== '회사명' || trim($headers->item(1)->textContent) !== '시장구분' || trim($headers->item(2)->textContent) !== '종목코드') throw new RuntimeException('Invalid KRX table header.');
            $expectedMarket = ['stockMkt' => '유가', 'kosdaqMkt' => '코스닥', 'konexMkt' => '코넥스'][$market];
            $result = [];
            for ($i = 1; $i < $rows->length; $i++) {
                if ($i % 500 === 0) $this->checkResources();
                $cells = $xpath->query('./*[local-name()="td" and (namespace-uri()="" or namespace-uri()="http://www.w3.org/1999/xhtml")]', $rows->item($i));
                if ($cells->length !== $headers->length) throw new RuntimeException('Invalid KRX table row.');
                $name = trim($cells->item(0)->textContent);
                $rowMarket = preg_replace('/\s+/u', '', $cells->item(1)->textContent);
                if ($rowMarket !== $expectedMarket) throw new RuntimeException('Invalid KRX market in table row.');
                $code = trim($cells->item(2)->textContent);
                if ($name === '' || ! preg_match('/\A[0-9A-Z]{6}\z/', $code)) throw new RuntimeException('Invalid KRX company or stock code.');
                $result[] = compact('name', 'code');
            }
            return $result;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }
}
