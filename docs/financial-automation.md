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
| `FINANCIAL_AUTOMATION_MIN_QUOTA_FREE_BYTES` | 없음 | 측정된 계정 할당량 최소 여유 바이트 |
| `FINANCIAL_AUTOMATION_QUOTA_REPORT_PATH` | 없음 | 신뢰할 수 있는 계정 할당량 측정 결과 파일 경로 |
| `FINANCIAL_AUTOMATION_QUOTA_REPORT_MAX_AGE_SECONDS` | 없음 | 할당량 측정 결과 최대 유효 시간 |
| `FINANCIAL_AUTOMATION_MAX_MEMORY_BYTES` | 없음 | PHP 프로세스 메모리 보호 기준; 필수 |

파일시스템 여유 공간, 현재 데이터베이스 크기, PHP 프로세스 메모리를 별도로 검사한다. SQLite는 페이지 수와 페이지 크기, MariaDB는 information_schema의 데이터 및 인덱스 크기 합계를 사용한다. MariaDB의 값은 추정치이고 SQLite의 WAL이나 다른 DB·파일·메일의 사용량은 포함하지 않는다. 프로젝트, storage, database 디렉터리의 파일시스템은 각각 확인하지만 별도 호스트 DB 서버의 여유 공간은 알 수 없다. `disk_free_space`는 계정 전체 할당량의 대체값이 아니다. 계정 할당량 보고서가 없거나 유효하지 않으면 관리자 화면에 측정 불가로 표시하며 수집을 막지는 않는다. 유효한 보고서가 있다면 설정한 최소 여유를 검사한다. 보고서는 신뢰된 계정만 쓸 수 있는 웹 외부 위치에 원자적으로 갱신한다. 형식은 `{"used_bytes": 553000000, "limit_bytes": 1000000000, "measured_at": 1760000000}`이다. 한도와 보호 여유는 실제 환경 및 배치 중 증가분을 고려해 설정한다.

필수 보호 기준이 하나라도 설정되지 않거나 유효하지 않으면 `configuration`으로 중지한다. 수치에는 호스팅의 실제 측정·제한과 배치 중 증가량을 반영해야 하며, 기본값이 제공자의 보장치인 것처럼 가정하지 않는다.

계정 전체 할당량은 파일시스템이나 DB의 개별 측정치로 추정하지 않는다. 측정할 수 없는 경우 보호 기준을 적용할 수 없으며 그 상태를 관리자에게 표시한다.

자원 검사는 요청 전후와 트랜잭션 진행 중 10개 기업마다, 커밋 전에 다시 수행한다. 중간 검사에서 실패하면 해당 배치를 롤백한다. 보고서 갱신 간격 사이의 사용량 변화나 검사 직후 발생한 공간 부족을 완전히 막지는 못하므로 충분한 여유가 필요하다. [예약 작업 문서](https://help.alwaysdata.com/en/docs/web-hosting/tasks/)는 고정 최대 실행 시간은 없다고 설명하지만 Public Cloud에서 자원을 합리적으로 사용하도록 요구한다. 배치 제한은 CPU·메모리 또는 실행 시간에 대한 공급자의 보장이 아니다.

## 명령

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
