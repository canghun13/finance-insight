# Playwright E2E

PowerShell과 CMD에서 동일하게 실행합니다.

```text
npm ci
npm run test:e2e
```

기본적으로 설치된 Microsoft Edge를 사용합니다. Chrome을 사용하려면 실행 전 PowerShell에서 `$env:PLAYWRIGHT_CHANNEL="chrome"`, CMD에서 `set PLAYWRIGHT_CHANNEL=chrome`을 지정합니다. 브라우저는 자동 설치하지 않습니다.

테스트는 개발 사이트의 지정 경로에만 접속하고 GET/HEAD 이외의 요청과 리디렉션을 차단합니다. 따라서 데이터 변경이나 인증 테스트는 실행되지 않습니다. 추후 인증 테스트를 추가할 때는 개발 전용 계정의 환경변수(예: `E2E_USER_EMAIL`, `E2E_USER_PASSWORD`, `E2E_ADMIN_EMAIL`, `E2E_ADMIN_PASSWORD`)와 별도 허용 정책을 사용하고 운영 사이트 차단을 유지해야 합니다. 현재 이 변수들은 사용하지 않습니다. 인증정보를 코드나 Git에 기록하지 마세요.

실패한 테스트의 스크린샷, trace 및 브라우저 오류는 `test-results/`와 HTML 보고서 `playwright-report/`에서 확인합니다. 인증 상태 파일은 `playwright/.auth/`에만 보관합니다. 이 폴더들은 Git에서 제외됩니다. trace와 스크린샷에도 민감정보가 담길 수 있으므로 공유 전에 확인하세요.
