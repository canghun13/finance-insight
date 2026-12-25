# 재무정보 자동 수집 1단계

이 기능은 기본적으로 꺼져 있으며 예약 작업을 등록하지 않는다. 실제 수집 전에 운영 환경의 저장 공간 측정과 한도, 실행 시간을 별도로 확인해야 한다. 자동 작업은 사업연도와 보고서 코드 조합별로 하나만 등록되며 완료·실패한 작업도 중복 등록을 막는다. 전체 기업 또는 `--krx-listed` 대상 중 최초 등록 시 선택한 범위를 유지한다. 기존 수동 실행은 자동 작업에 연결하거나 자동 재개하지 않는다.

## 설정

설정은 `config/financial_automation.php`에 있다. 필요한 DB 마이그레이션을 먼저 적용해야 한다. 아래의 활성화 및 예약 등록은 운영 배포 시 별도로 판단한다.

| 환경 변수 | 기본값 | 설명 |
| --- | --- | --- |
| `FINANCIAL_AUTOMATION_ENABLED` | `false` | 실행 명령의 활성화 여부 |
| `FINANCIAL_AUTOMATION_MAX_BATCHES` | `1` | 호출당 최대 100개 기업 배치 수, 1~10 |
| `FINANCIAL_AUTOMATION_MAX_ATTEMPTS` | `3` | 같은 배치의 연속 시도 및 비정상 종료 복구 제한, 1~20 |
| `FINANCIAL_AUTOMATION_RETRY_SECONDS` | `900` | 일시적 장애 후 대기 초 |
| `FINANCIAL_AUTOMATION_LIMIT_WAIT_SECONDS` | `86400` | API 한도 초과 후 대기 초 |
| `FINANCIAL_AUTOMATION_MIN_FILESYSTEM_FREE_BYTES` | 없음 | 파일시스템 최소 여유 바이트; 필수 |
| `FINANCIAL_AUTOMATION_MAX_DATABASE_BYTES` | 없음 | 현재 DB 사용량 최대 바이트; 필수 |
| `FINANCIAL_AUTOMATION_MIN_QUOTA_FREE_BYTES` | 없음 | 추정 최소 여유; 권장 시작값 157286400 (150MiB) |
| `FINANCIAL_AUTOMATION_QUOTA_REPORT_PATH` | 없음 | 개발·운영 공용 웹 외부 보고서 절대 경로 |
| `FINANCIAL_AUTOMATION_QUOTA_REPORT_MAX_AGE_SECONDS` | 없음 | 보고서 최대 유효 시간 |
| `FINANCIAL_AUTOMATION_QUOTA_LIMIT_BYTES` | 없음 | 계정 한도; 권장 시작값 1073741824 (1GiB) |
| `FINANCIAL_AUTOMATION_QUOTA_CORRECTION_BYTES` | 없음 | 미측정 사용량 보정; 권장 시작값 67108864 (64MiB) |
| `FINANCIAL_AUTOMATION_QUOTA_MYSQL_CONNECTION` | 없음 | Laravel MariaDB 연결 이름 |
| `FINANCIAL_AUTOMATION_QUOTA_MYSQL_DATABASES` | 없음 | 계정 소유 외부 MariaDB 이름 목록, 쉼표 구분 |
| `FINANCIAL_AUTOMATION_QUOTA_MEASURE_TIMEOUT_SECONDS` | 120 | 전체 측정 제한 시간, 1~600초 |
| `FINANCIAL_AUTOMATION_QUOTA_WORKER_ARTISAN` | 없음 | 읽기 전용 측정 워커를 실행할 프로젝트의 Artisan 절대 경로; 미설정 시 현재 프로젝트 |
| `FINANCIAL_AUTOMATION_MAX_MEMORY_BYTES` | 없음 | PHP 프로세스 메모리 보호 기준; 필수 |

파일시스템 여유 공간, 현재 DB 크기, PHP 프로세스 메모리를 별도로 검사한다. PHP 메모리는 계정 전체 RAM이 아니다. 계정 보고서는 HOME의 `du -s -B1` 결과와 명시된 외부 MariaDB 데이터·인덱스 합계 및 보정값을 더한 추정이다. HOME에 있는 SQLite는 다시 합산하지 않고 시스템 DB는 설정할 수 없다. 열거한 MariaDB에 접근할 수 없으면 실패한다. 접근 범위 밖 DB, 메일, 호스팅 측정 방식 차이는 보정값으로만 고려하므로 실제 계정 할당량 측정이나 보장을 의미하지 않는다.

모든 보호 기준과 보고서 설정이 필요하다. 기존 JSON의 세 필드는 유지하지만 측정 방식과 구성 정보가 없는 예전 보고서는 유효하지 않다. 보고서 누락·만료·손상·미래 시각·측정 실패 또는 설정 변경 시 자동 감지와 자동 수집은 중단한다. 수동 수집은 변경하지 않는다.

사용자 승인 후 개발·운영에서 같은 경로를 읽도록 설정하고 신뢰된 계정으로 `php artisan dart:storage-report`를 별도 실행한다. 보고서와 잠금 파일은 0600이며 같은 계정에서 공유해야 한다. 웹 접근이 불가능하고 다른 사용자가 쓸 수 없는 디렉터리를 미리 준비한다. 실제 경로나 권한은 자동으로 변경하지 않는다.

운영 SQLite에서 외부 MariaDB를 측정할 때는 신뢰할 수 있고 실행 계정이 읽을 수 있는 개발 프로젝트의 Artisan 절대 경로를 워커 설정에 지정할 수 있다. 워커는 해당 프로젝트 디렉터리에서 `dart:storage-report --worker`만 실행하며 보고서와 잠금을 수정하지 않는다. 부모의 DB·APP 등 환경값은 전달하지 않고 HOME, PATH, TMPDIR 및 로케일만 전달한다. 측정 프로젝트의 자체 설정과 DB 읽기 권한이 필요하며 운영에 DB 자격증명을 복제하지 않는다. 지정 경로와 프로젝트 파일은 신뢰된 계정만 변경할 수 있어야 한다.

HOME 탐색은 수십 초가 걸릴 수 있으므로 배치나 웹 요청에서 실행하지 않는다. 초기 운영 검토값은 30분마다 갱신이며 최대 유효 시간은 장애 복구 시간을 고려해 별도 설정한다. 승인된 스케줄러에서 `*/30 * * * *`로 위 명령을 호출할 수 있으나 이 프로젝트는 예약 작업을 등록하지 않는다. 갱신 중에는 보고서를 무효화하고 성공 시 원자적으로 교체한다. 실패·강제 종료 시 실패 또는 진행 중 상태가 남아 수집을 막는다. 로그, 경로, DB 접근 권한 및 사용량을 확인하고 갱신을 재실행한 뒤 유효 상태와 여유를 확인하고 보류 작업을 재개한다. 보고서 쓰기 자체가 불가능한 오류에서는 마지막 유효 보고서가 남을 수 있으므로 유효 시간을 짧게 잡고 갱신 실패를 별도로 감시한다.

자원 검사는 요청 전후와 트랜잭션 진행 중 10개 기업마다, 커밋 전에 다시 수행한다. 중간 검사에서 실패하면 해당 배치를 롤백한다. 보고서 갱신 간격 사이의 사용량 변화나 검사 직후 발생한 공간 부족을 완전히 막지는 못하므로 충분한 여유가 필요하다. [예약 작업 문서](https://help.alwaysdata.com/en/docs/web-hosting/tasks/)는 고정 최대 실행 시간은 없다고 설명하지만 Public Cloud에서 자원을 합리적으로 사용하도록 요구한다. 배치 제한은 CPU·메모리 또는 실행 시간에 대한 공급자의 보장이 아니다.

## 명령

### 공시 감지

감지는 재무정보 수집과 별도로 기본 비활성화되어 있으며 기업별 대상을 기록하지만 수집을 실행하거나 예약하지 않는다. 마이그레이션 후 `FINANCIAL_DISCOVERY_ENABLED`, `FINANCIAL_DISCOVERY_START_DATE`(YYYY-MM-DD), `FINANCIAL_DISCOVERY_WINDOW_DAYS`(1~60, 기본 7), `FINANCIAL_DISCOVERY_OVERLAP_DAYS`(조회 구간보다 작음, 기본 2), `FINANCIAL_DISCOVERY_PAGE_SIZE`(1~100, 기본 20), `FINANCIAL_DISCOVERY_MAX_CALLS`(1~20, 기본 3)를 설정할 수 있다. 필수 자원 보호 기준은 기존 자동화와 동일하다. 각 유형은 별도 커서로 관리된다.

```sh
php artisan dart:discover-financials A001
php artisan dart:discover-financials A002
php artisan dart:discover-financials A003
```

조회 종료일은 실행 생성 시 전날까지로 고정하고, 페이지마다 이벤트와 진행 위치를 함께 저장한다. 감지 조회는 화면용 공시 캐시를 사용하지 않는다. 기업 결산월은 이전에 저장된 유효한 기업개황 캐시의 `acc_mt`만 사용하며 감지를 위해 기업별 API를 호출하지 않는다. 유효한 캐시가 없거나 12월 결산이 아니면 기간 판별을 보류한다. 정정·철회는 기록하되 수집하지 않는다. 겹침 기간 밖에서 늦게 변경된 공시를 완전히 찾아낸다고 보장하지 않는다.

결산월 캐시가 채워지거나 수동 작업 충돌이 해소되면 `php artisan dart:reassess-financial-events --after=0 --limit=100`으로 기록된 이벤트를 재판정할 수 있다. 출력된 마지막 이벤트 ID를 다음 `--after`에 지정한다. 캐시는 만료될 수 있으므로 영구적인 결산월 정보 관리가 확보되기 전에는 많은 이벤트가 보류될 수 있다.

기업별 대상 실행은 자동화가 활성화된 경우에만 기존 실행 명령에서 처리하며, 실행 생성 시 같은 기간의 대상을 최대 1,000개까지 확정하고 기존 수집 잠금과 배치 제한을 사용한다. 일시 장애와 호출 제한은 기존 대기 시간과 최대 시도 횟수를 사용한다. 자원 부족이나 재시도 소진 등으로 보류된 실행은 원인을 확인한 후 `php artisan dart:automation-resume-discovery 실행번호`로 명시적으로 재개한다. 이 명령은 재무정보를 직접 수집하지 않는다. 감지 관련 마이그레이션과 `target_mode` 마이그레이션이 적용되지 않은 환경에서는 기업별 실행을 사용하지 않는다.

```sh
php artisan dart:automation-register 2025 11013 --krx-listed
php artisan dart:automation-run
php artisan dart:automation-control pause 1
php artisan dart:automation-control resume 1
```

보고서 코드는 `11013` 1분기, `11012` 반기, `11014` 3분기, `11011` 연간이다. 등록은 즉시 수집하지 않는다. 실행 명령은 활성화된 경우 한 번에 대상 작업 하나를 처리하고 배치가 남으면 다음 호출에서 같은 실행을 이어간다. Laravel Scheduler에서 이 명령을 호출할 수 있지만 이 변경은 스케줄을 등록하지 않는다. 제어 명령은 실행 중 잠금이 잡혀 있으면 실패하므로 배치가 끝난 뒤 다시 실행한다.

## 상태와 복구

`ready`는 실행 대기, `running`은 실행 중 또는 비정상 종료 후 복구 대기, `waiting`은 재시도 대기, `paused`는 수동 또는 자원 보호 중지, `completed`는 완료, `failed`는 수동 확인이 필요한 오류다. `financial_automation_jobs.run_id`로 기존 `financial_sync_runs` 및 `financial_sync_failures`를 확인한다. 작업과 새 수집 실행의 연결은 하나의 트랜잭션에 저장된다. 배치 데이터와 진행 위치도 기존 수집기의 트랜잭션으로 묶인다. 프로세스 종료 후 잠금이 해제되면 다음 실행이 연결된 실행만 복구하며, 연속 종료가 설정 횟수에 도달하면 중단한다.

`unavailable`은 제한된 횟수로 지연 재시도하고 `limit`은 별도 대기 시간을 적용한다. [DART 상태 코드](https://opendart.fss.or.kr/guide/detail.do?apiGrpCd=DS002&apiId=2019017) 중 `020`은 호출 제한이지만 `021`은 기업 수 초과이므로 설정 오류로 중단한다. 설정 오류와 잘못된 응답은 `failed`다. 기업별 유효하지 않은 데이터 등 기존 수집기가 실패로 기록한 항목이 있으면 수집이 끝나도 작업을 `data_error`로 표시하며 자동 재수집하지 않는다. `missing`은 기존 수집기의 누락 집계에 남는다. 자원 확인 실패·부족은 `paused`이며 원인을 해결하고 측정 자료를 갱신한 뒤 `resume`한다. 오류 해결 후 명시적 `resume`은 재시도 횟수를 초기화한다. 완료된 수집 실행의 데이터 오류는 자동 재개할 수 없으며, 실패 기록을 조사해야 한다. 이는 실패 기업 선별 재수집 기능이 아니다.

수동 실행도 같은 수집 잠금을 사용한다. 자동 작업에 연결된 실행 번호는 수동 `dart:sync-financials --resume`으로 재개할 수 없다. 수동 기록을 임의로 변경하거나 기존의 비정상 `running` 기록을 자동으로 재개하지 않는다. 잠금은 같은 파일시스템과 같은 잠금 파일을 사용하는 프로세스 사이에서만 유효하므로 다중 호스트 배포에는 별도 분산 잠금 설계가 필요하다.
