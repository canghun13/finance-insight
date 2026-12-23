# Finance Insight 개발 지침

## 환경

- Laravel 프로젝트다. 회사 환경은 CMD, `C:\Users\song\개인\finance-insight`, PHP 8.1.6, Composer 2.5.1이며 `vendor`가 없다. 집 환경은 PowerShell, `C:\Users\cangh\portfolio\finance-insight`이며 PHP와 Composer가 없다.
- 개발 서버는 `canghun13@ssh-canghun13.alwaysdata.net`의 `~/finance-insight-dev`이고 MariaDB를 사용한다. 운영 서버는 `~/finance-insight`이고 SQLite를 사용한다.
- 기존 PHP, XAMPP, Windows 환경 변수를 변경하지 않는다. PHP, Composer, Laravel Boost 등 불필요한 도구를 설치하지 않는다.

## 작업 원칙

- 실제 코드와 설정을 먼저 분석하고 기존 구조와 스크립트를 재사용한다. 요청 범위 내에서 구현, 테스트, 오류 진단, 수정, 재검증을 자체적으로 수행하며 안전한 반복 작업을 사용자에게 넘기지 않는다.
- 실제 서비스 수준의 디자인, 보안, 성능, 접근성, 유지보수성을 고려한다. 요청하지 않은 기능이나 대규모 리팩터링은 하지 않는다.
- 접근 제한이나 권한 문제를 우회하지 않고 필요한 사용자 조치를 보고한다. 비밀번호, 인증키, API 키 등 비밀정보를 출력하지 않는다.

## 개발 서버와 테스트

- 개발 서버 반영에는 `scripts/dev-target.mjs`, `scripts/dev-sync.mjs`, `scripts/dev-deploy.mjs`를 우선 활용한다. 전송 전 대상과 변경 파일을 확인하고 SFTP 자동 업로드와의 중복 및 충돌을 방지한다. SSH 인증키와 호스트 검증 설정을 임의 변경하지 않는다.
- 로컬에서 가능한 JavaScript, TypeScript, 빌드 검증을 수행한다. Laravel 테스트는 개발 서버에서 기존 격리 설정을 활용한다.

  ```sh
  APP_URL=http://localhost APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=:memory: DB_URL= CACHE_STORE=array SESSION_DRIVER=array APP_CONFIG_CACHE=/tmp/finance-insight-test-config.php php artisan test
  ```

- 실제 개발·운영 DB에 테스트 데이터를 생성하거나 변경하지 않는다. 기존 Playwright 읽기 전용 검증을 유지하며, 데이터 변경이 필요한 E2E 테스트는 별도 격리 환경 확보 전까지 실행하지 않는다.
- 테스트가 실패하면 실제 오류와 관련 코드를 분석해 수정하고 재검증한다. 실행하지 못한 테스트를 성공으로 보고하지 않는다.
- 통합 검증은 `npm run dev:verify -- --dry-run --full`로 계획을 확인한다. 작은 변경은 `--checks=js,types`처럼 필요한 항목(`js`, `types`, `build`, `sync`, `laravel`, `e2e`)만 선택하고, 전체 검증은 `--full`을 사용한다. 서버 파일 반영은 `--apply`를 명시한 경우에만 수행한다. `--full --apply`는 개발 서버 반영을 포함한다. 동기화는 HEAD 대비 변경 파일만 다루므로 서버 전체가 동일하다고 가정하지 않는다. SFTP 자동 업로드와 검증을 동시에 실행하지 않는다.

## Git 및 배포

- 브랜치 생성·변경, 스테이징, 커밋, push, PR, 병합은 사용자가 직접 수행한다.
- 기존 GitHub Actions 기반 운영 자동 배포를 유지하고 CI/CD 설정을 임의 변경하지 않는다. 운영 서버에 직접 접속해 변경하지 않으며, 실제 서비스 데이터는 사용자 승인 없이 변경하지 않는다.

## 결과 보고

작업 종료 시 구현·수정 내용, 변경 파일과 목적, 실제 테스트 결과, 개발 서버 반영 여부, 미검증 항목과 차단 원인, 사용자가 직접 수행할 작업을 간결히 보고한다. 확인된 사실과 추정을 구분한다.
