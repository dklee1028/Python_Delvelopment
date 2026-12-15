# MRS 수집기 (Maintenance Report System · NetApp 점검 로그 수집)

![아이콘](assets/icon_256.png)

현장(인터넷이 안 되는 곳 포함)에서 NetApp 스토리지(cDOT / 7-Mode)의 점검 로그를 모으는 윈도우(맥) 프로그램입니다.
예전 **NetAppInspector** 를 그대로 바탕으로 하고(2026-12-15), MRS 와 이어 붙였습니다.

- 명령어를 **하나씩 보내고 프롬프트가 다시 나올 때까지 기다린 뒤** 다음 명령어를 보냅니다. 출력이 섞이지 않습니다.
- 로그는 바탕화면이나 다른 경로가 아니라 **수집기 안 보관함**에 쌓입니다.
- **인터넷이 연결되면 MRS 에 자동으로 올립니다.** MRS 에 없는 고객·장비는 그때 MRS 에 **자동 등록**하고, 그 고객의 그 장비에 로그를 등록합니다.
- 고객·장비는 **MRS 에 있으면 MRS 목록**을 쓰고, 없으면 수집기에서 입력합니다.
- 명령어는 **MRS 의 정기점검·특별점검 명령어**를 받아 씁니다(MRS 보고서가 읽는 명령어와 같음).

## 1. 연결 방식 (MobaXterm 은 윈도우 전용)

| 방식 | 쓰는 곳 | 동작 |
|---|---|---|
| **MobaXterm 연동** | 윈도우 | MobaXterm 이 COM 포트를 그대로 잡고(평소 작업도 그대로), 수집기는 '리모컨'처럼 MobaXterm 창에 명령어를 입력하고 MobaXterm 세션 로그 파일을 읽어 프롬프트를 확인합니다. |
| **직접 시리얼 연결** | 맥 (윈도우도 가능) | 수집기가 USB-시리얼 포트를 직접 엽니다. 아래 검은 콘솔 창과 [수동 입력] 칸으로 점검 외 작업도 할 수 있습니다. |

브라우저(MRS 화면)는 시리얼 포트를 열거나 MobaXterm 창에 입력할 수 없어서, 이 기능은 설치형 프로그램으로 만들었습니다.

## 2. 처음 한 번

1. `MRS_Collector.exe` 실행 → 프로그램 비밀번호 정하기 (장비 ID·비밀번호와 MRS 열쇠를 AES-256 으로 암호화하는 데 씀)
   - 예전 NetAppInspector 를 쓰던 PC 면 그 고객·장비·암호화된 계정·명령어를 처음 한 번 그대로 가져옵니다(같은 프로그램 비밀번호).
2. 아래 **[MRS 연결]** → MRS 주소(기본 `https://www.datanex.io.kr/mrs`)·MRS 아이디·비밀번호 → 메일로 온 인증 코드
   - MRS 비밀번호는 저장하지 않습니다. MRS 가 주는 **수집기 열쇠**만 암호화해 보관합니다.
   - 연결하면 MRS 의 고객·장비·명령어 목록을 받아 옵니다 (그 뒤 10분마다, [지금 올리기]를 누를 때마다).
   - MRS 화면 [오프라인 수집함] 맨 아래에서 이 PC 연결을 끊을 수 있습니다.
3. MobaXterm 로그 설정 (윈도우, MobaXterm 연동일 때)
   - MobaXterm → Settings → Configuration → Terminal → 터미널 출력 로그 저장(Log terminal output) 켜고 폴더 지정 (예: `C:\MobaLogs`)
   - 수집기의 **로그 폴더** 칸에 같은 폴더를 지정

## 3. 점검할 때

1. 고객사 → 시스템 → 컨트롤러 고르기
   - 목록에 없으면 **[관리]** 에서 추가 (고객사 → 새 시스템 → 모드·ID·비밀번호·컨트롤러 노드명/IP). 화면에 "MRS 미등록 → 올릴 때 자동 등록" 으로 보입니다.
2. MobaXterm 접속(또는 직접 연결 [연결]) → **[접속(자동 로그인)]** 또는 바로 점검 버튼
   - **평시 점검** = MRS 정기점검 명령어, **상세 점검** = MRS 특별점검(평시 + 상세) 명령어
   - 빨간 "점검 중 - 입력 금지" 동안 키보드·마우스를 건드리지 마세요 (MobaXterm 연동은 실제 키 입력처럼 보냄)
   - **[■ 취소]** 를 누르면 바로 멈추고 Ctrl+C 를 보냅니다. 끊긴 로그는 '보류'로 두고 자동으로 올리지 않습니다.
3. 끝나면 로그가 **수집기 보관함**에 저장됩니다. 저장 위치를 묻지 않습니다.
4. 인터넷이 되면 1분마다(설정에서 바꿈) 자동으로 MRS 에 올립니다. 아래 줄에 "● MRS 연결됨 · 보관함: 올릴 것 N건 · 최근 올림 HH:MM" 이 보입니다.

## 4. MRS 에 올릴 때 (자동 등록 규칙, MRS 서버가 정함)

- 고객: MRS 번호가 있으면 그 고객. 없으면 **이름이 같은 고객**(빈칸·대소문자 무시)을 씀. 그래도 없으면 새로 등록하고 **수집한 엔지니어를 정 담당**으로 지정. 기존 고객 DB(PMS)에 같은 이름이 꼭 하나 있으면 그 고객과 이어 등록.
- 장비: MRS 번호가 있으면 그 장비. 없으면 그 고객 안에서 **시리얼 → 이름** 순으로 같은 장비를 찾음. 없으면 새로 등록(NetApp, 유지보수 대상, 컨트롤러 노드 관리 IP). 모델·OS 버전은 올린 로그에서 읽은 값(사실)으로 채움.
- 로그: 그 장비에 등록. **같은 장비에 내용이 똑같은 로그가 이미 있으면 새로 저장하지 않음**(MRS 기존 중복 규칙) → 보관함에 "이미 MRS 에 있음".
- 수집 일시: 로그 안의 `cluster date show` / `date` 출력 (MRS 사실만 기록 규칙). 수집기 로그는 명령어마다 장비 프롬프트 줄(`cluster1::> version`)을 그대로 남겨 MRS 가 읽습니다.
- 파기된 장비 등 MRS 가 거절하면 그 로그만 "올리지 못함"으로 두고 이유를 보여 줍니다. [보관함]에서 다시 [올리기].
- 자동 등록은 MRS 로그 올리기 권한만 있으면 됩니다. 감사 기록에 '수집기 자동 등록'으로 남습니다.

## 5. 보관함

**[보관함]**: 올릴 것 / 보류 / 올리지 못함 / MRS 에 올림 / 이미 MRS 에 있음. [로그 열기] [폴더 열기] [올리기] [삭제].
올린 로그도 지우지 않고 남깁니다. 아직 안 올린 로그를 지울 때는 프로그램 비밀번호를 다시 묻습니다.

| 위치 (윈도우) | 내용 |
|---|---|
| `%APPDATA%\MRSCollector\box\pending` | 아직 안 올린 로그 + 정보(.json) |
| `%APPDATA%\MRSCollector\box\sent` | MRS 에 올린 로그 |
| `%APPDATA%\MRSCollector\customers.json` | 고객·장비 목록, **암호화된** 장비 ID·비밀번호와 MRS 열쇠 |
| `%APPDATA%\MRSCollector\settings.json` | 화면·연결·MRS 주소 (비밀번호 없음) |
| `%APPDATA%\MRSCollector\commands\` | `mrs_*.txt` = MRS 에서 받은 명령어(연결할 때마다 덮어씀), `*_normal/detail.txt` = MRS 에 한 번도 연결 못 했을 때 쓰는 기본 목록 |

맥: `~/Library/Application Support/MRSCollector/`

## 6. 시험

```bash
cd mrs-collector
pip install -r requirements.txt
python tests/test_engine.py          # 가상 NetApp 장비로 순서·구역·취소·자동 로그인 (socat 필요)
python tests/test_moba_like.py       # MobaXterm 로그 방식 흉내
xvfb-run -a python tests/test_gui_smoke.py   # 화면 (화면 없는 서버)
php ../tests/mrs/e2e_tests.php       # MRS 전 과정 시험 안에서 tests/test_mrs_live.py 로 실제 MRS API 와 주고받기
```

## 7. 실행 파일 만들기

- GitHub: 저장소의 `.github/workflows/mrs-collector.yml` 이 `mrs-collector/` 가 바뀔 때마다 시험 후 **윈도우 exe**(MRS_Collector-windows)와 맥 앱을 만듭니다. Actions → 실행 결과 → Artifacts 에서 내려받습니다.
- 받은 `MRS_Collector.exe` 를 MRS 서버 `mrs/download/MRS_Collector.exe` 로 올리면 MRS [오프라인 수집함] 화면에 **[⬇ 수집기 받기]** 단추가 생깁니다.
- 직접: 윈도우 PC 에서 `scripts\build_windows.bat`, 맥에서 `./scripts/build_mac.sh`.
- 서명되지 않은 프로그램이라 처음 실행할 때 윈도우 SmartScreen 의 [추가 정보 → 실행], 맥은 [오른쪽 클릭 → 열기]가 필요할 수 있습니다.
