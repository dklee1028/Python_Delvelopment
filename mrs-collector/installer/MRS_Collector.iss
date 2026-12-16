; MRS 수집기 설치 프로그램 (Inno Setup 6). 2026-12-15 사용자 지시: "설치 후 PC에 앱이 안 보인다"
; → 시작 메뉴·바탕화면 바로가기(MRS 아이콘), 설치 끝나면 바로 실행, [앱 및 기능]에서 제거.
; 관리자 권한 없이 사용자 계정에 설치(PrivilegesRequired=lowest). 사용자 자료(%APPDATA%\MRSCollector: 고객·장비·보관함)는 제거해도 남김.
; 빌드: pyinstaller 로 dist\MRS_Collector\ (폴더형) 를 만든 뒤
;       iscc /DAppVersion=2.2.0 installer\MRS_Collector.iss   →  installer\Output\MRS_Collector_Setup.exe
#ifndef AppVersion
  #define AppVersion "0.0.0"
#endif

[Setup]
AppId={{6B0E2F3A-8C1D-4E5B-9A72-4D1C3E8F2B10}
AppName=MRS 수집기
AppVersion={#AppVersion}
AppVerName=MRS 수집기 {#AppVersion}
AppPublisher=DATANEX
VersionInfoCompany=DATANEX
VersionInfoDescription=MRS 수집기 설치 (Maintenance Report System)
VersionInfoProductName=MRS 수집기
VersionInfoVersion={#AppVersion}
VersionInfoCopyright=Copyright (C) DATANEX
DefaultDirName={autopf}\MRS Collector
DefaultGroupName=MRS 수집기
DisableProgramGroupPage=yes
PrivilegesRequired=lowest
PrivilegesRequiredOverridesAllowed=dialog
OutputDir=Output
OutputBaseFilename=MRS_Collector_Setup
SetupIconFile=..\assets\icon.ico
UninstallDisplayIcon={app}\MRS_Collector.exe
UninstallDisplayName=MRS 수집기
Compression=lzma2
SolidCompression=yes
WizardStyle=modern
ArchitecturesInstallIn64BitMode=x64compatible
CloseApplications=yes

[Languages]
#ifexist "compiler:Languages\Korean.isl"
Name: "ko"; MessagesFile: "compiler:Languages\Korean.isl"
#else
Name: "en"; MessagesFile: "compiler:Default.isl"
#endif

[Tasks]
Name: "desktopicon"; Description: "바탕화면에 바로가기 만들기"; GroupDescription: "바로가기:"

[Files]
Source: "..\dist\MRS_Collector\*"; DestDir: "{app}"; Flags: ignoreversion recursesubdirs createallsubdirs

[Icons]
Name: "{autoprograms}\MRS 수집기"; Filename: "{app}\MRS_Collector.exe"; WorkingDir: "{app}"; IconFilename: "{app}\MRS_Collector.exe"
Name: "{autodesktop}\MRS 수집기"; Filename: "{app}\MRS_Collector.exe"; WorkingDir: "{app}"; IconFilename: "{app}\MRS_Collector.exe"; Tasks: desktopicon

[Run]
Filename: "{app}\MRS_Collector.exe"; Description: "MRS 수집기 실행"; Flags: nowait postinstall skipifsilent
