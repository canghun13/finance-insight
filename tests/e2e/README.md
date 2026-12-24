# Playwright E2E

PowerShell과 CMD에서 동일하게 실행합니다.

```text
npm ci
npm run test:e2e
```

기본적으로 설치된 Microsoft Edge를 사용합니다. Chrome을 사용하려면 실행 전 PowerShell에서 `$env:PLAYWRIGHT_CHANNEL="chrome"`, CMD에서 `set PLAYWRIGHT_CHANNEL=chrome`을 지정합니다. 브라우저는 자동 설치하지 않습니다.

테스트는 개발 사이트의 지정 경로에만 접속하고 GET/HEAD 이외의 요청과 리디렉션을 차단합니다. 따라서 데이터 변경이나 인증 테스트는 실행되지 않습니다. 추후 인증 테스트를 추가할 때는 개발 전용 계정의 환경변수(예: `E2E_USER_EMAIL`, `E2E_USER_PASSWORD`, `E2E_ADMIN_EMAIL`, `E2E_ADMIN_PASSWORD`)와 별도 허용 정책을 사용하고 운영 사이트 차단을 유지해야 합니다. 현재 이 변수들은 사용하지 않습니다. 인증정보를 코드나 Git에 기록하지 마세요.

읽기 전용 fixture의 실패 진단은 API 종류·메서드·상태 코드와 브라우저 오류 발생 여부만 기록합니다. URL, 요청·응답 본문, 헤더, 쿠키, 콘솔 메시지는 기록하지 않습니다. 실패 화면은 입력 및 계정·관리 영역을 가린 이미지로 첨부합니다. 인증 정보가 포함될 수 있는 trace와 자동 스크린샷은 기본적으로 끕니다. 명시적으로 생성한 파일은 공유 전에 확인하세요.

변경 범위에 맞춰 테스트를 지정할 수 있습니다.

```text
npm run dev:verify -- --dry-run --checks=js,types
npm run dev:verify -- --checks=js,types
npm run test:e2e -- --workers=1 tests/e2e/admin-session.spec.ts
```

실제 개발 사이트에 쓰는 테스트는 별도 설정의 `tests/live/`에 둡니다. 운영 경로와 비허용 쓰기 요청 및 리디렉션을 차단하며, 각 테스트의 임시 계정을 종료 시 삭제하고 결과를 확인합니다. 비밀번호·토큰·세션은 진단에 저장하지 않으며 trace·비디오는 끕니다. 실패 시 입력과 계정 영역 등을 가린 스크린샷과 본문 없는 진단을 첨부합니다. 이 테스트는 일반 CI와 기본 `test:e2e`에 포함되지 않습니다.

PowerShell에서 사용자가 임시 계정 생성·삭제를 승인한 경우에만 다음을 실행합니다.

```powershell
$env:FINANCE_INSIGHT_LIVE_TEMP_ACCOUNT='1'
npm run test:e2e:live
Remove-Item Env:FINANCE_INSIGHT_LIVE_TEMP_ACCOUNT
```

공통 실계정 fixture는 본인 계정, 관심기업·그룹, 스크리너·비교 저장 조건의 지정된 쓰기 경로만 허용합니다. 관리자 상태 변경은 별도로 생성한 대상 회원 ID에만 허용하고, 기존 서버 서비스로 임시 관리자 권한을 부여·회수합니다. 대상과 관련된 테스트 활동 기록만 정리합니다. 공시 및 캐시 미스 시 DART 호출 가능성이 있는 기업 상세 API는 차단하므로 해당 흐름은 이 fixture로 검증했다고 간주하지 않습니다. 기존 `*-live.spec.ts`는 개별 보호 로직을 사용하므로 일반 테스트와 구분해 명시적으로 실행해야 합니다. 테스트 데이터 정리가 실패하면 원인을 확인하기 전 재실행하지 마세요.

필요한 실제 흐름만 순차 실행할 수 있습니다. 장애 주입 검증은 실제 응답을 수정하거나 차단하므로 정상 통합 검증과 따로 기록합니다.

```powershell
npm run test:e2e:live -- tests/live/screener.spec.ts
npm run test:e2e:live -- tests/live/watchlist-groups.spec.ts
npm run test:e2e:live -- tests/live/admin.spec.ts
node --test tests/Unit/livePolicy.test.mjs
```

CI에서는 기존 GitHub Actions의 `build-and-test`를 사용합니다. 개발 DB에 쓰는 실계정 테스트는 CI에 자동 연결하지 않습니다. `main` 병합 차단이 필요하면 저장소 관리자가 브랜치 보호 규칙에서 이 검사를 필수로 지정해야 합니다.
