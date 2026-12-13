Unicode true
!include "MUI2.nsh"
!include "LogicLib.nsh"

!define APPNAME "DATANEX 통합 관리"
!define URL "https://www.datanex.io.kr/"
!define VER "1.2.7"
!define UNKEY "Software\Microsoft\Windows\CurrentVersion\Uninstall\DATANEX_Portal"

Name "${APPNAME}"
OutFile "DATANEX_Setup.exe"
InstallDir "$LOCALAPPDATA\DATANEX\Portal"
RequestExecutionLevel user
SetCompressor /SOLID lzma
BrandingText "DATANEX"
VIProductVersion "${VER}.0"
VIAddVersionKey /LANG=1042 "ProductName" "${APPNAME}"
VIAddVersionKey /LANG=1042 "CompanyName" "DATANEX"
VIAddVersionKey /LANG=1042 "FileDescription" "${APPNAME} 설치"
VIAddVersionKey /LANG=1042 "FileVersion" "${VER}"
VIAddVersionKey /LANG=1042 "LegalCopyright" "DATANEX"

!define MUI_ICON "datanex-2.ico"
!define MUI_UNICON "datanex-2.ico"
!define MUI_WELCOMEPAGE_TITLE "${APPNAME} 설치"
!define MUI_WELCOMEPAGE_TEXT "바탕화면과 시작 메뉴에 DATANEX 아이콘을 만듭니다.$\r$\n$\r$\n아이콘을 누르면 PMS · MRS · CMS 를 고르는 첫 화면이 앱 창으로 열립니다.$\r$\n$\r$\n관리자 권한이 필요 없습니다. [설치] 를 누르세요."
!define MUI_FINISHPAGE_RUN
!define MUI_FINISHPAGE_RUN_TEXT "지금 열기"
!define MUI_FINISHPAGE_RUN_FUNCTION OpenNow
!insertmacro MUI_PAGE_WELCOME
!insertmacro MUI_PAGE_INSTFILES
!insertmacro MUI_PAGE_FINISH
!insertmacro MUI_UNPAGE_CONFIRM
!insertmacro MUI_UNPAGE_INSTFILES
!insertmacro MUI_LANGUAGE "Korean"

Var Browser

Function FindBrowser
  StrCpy $Browser ""
  ${If} ${FileExists} "$PROGRAMFILES32\Microsoft\Edge\Application\msedge.exe"
    StrCpy $Browser "$PROGRAMFILES32\Microsoft\Edge\Application\msedge.exe"
  ${ElseIf} ${FileExists} "$PROGRAMFILES64\Microsoft\Edge\Application\msedge.exe"
    StrCpy $Browser "$PROGRAMFILES64\Microsoft\Edge\Application\msedge.exe"
  ${ElseIf} ${FileExists} "$PROGRAMFILES64\Google\Chrome\Application\chrome.exe"
    StrCpy $Browser "$PROGRAMFILES64\Google\Chrome\Application\chrome.exe"
  ${ElseIf} ${FileExists} "$PROGRAMFILES32\Google\Chrome\Application\chrome.exe"
    StrCpy $Browser "$PROGRAMFILES32\Google\Chrome\Application\chrome.exe"
  ${ElseIf} ${FileExists} "$LOCALAPPDATA\Google\Chrome\Application\chrome.exe"
    StrCpy $Browser "$LOCALAPPDATA\Google\Chrome\Application\chrome.exe"
  ${EndIf}
FunctionEnd

!macro MakeLink LNK
  ${If} $Browser != ""
    CreateShortCut "${LNK}" "$Browser" "--app=${URL}" "$INSTDIR\datanex-2.ico" 0
  ${Else}
    CreateShortCut "${LNK}" "$INSTDIR\DATANEX.url" "" "$INSTDIR\datanex-2.ico" 0
  ${EndIf}
!macroend

Section "install"
  SetOutPath "$INSTDIR"
  ; 예전 아이콘 파일 지우기 (Windows 아이콘 캐시 때문에 새 이름으로 바꿈)
  Delete "$INSTDIR\datanex.ico"
  Delete "$DESKTOP\${APPNAME}.lnk"
  Delete "$SMPROGRAMS\DATANEX\${APPNAME}.lnk"
  File "datanex-2.ico"
  FileOpen $0 "$INSTDIR\DATANEX.url" w
  FileWrite $0 "[InternetShortcut]$\r$\nURL=${URL}$\r$\nIconFile=$INSTDIR\datanex-2.ico$\r$\nIconIndex=0$\r$\n"
  FileClose $0
  Call FindBrowser
  !insertmacro MakeLink "$DESKTOP\${APPNAME}.lnk"
  CreateDirectory "$SMPROGRAMS\DATANEX"
  !insertmacro MakeLink "$SMPROGRAMS\DATANEX\${APPNAME}.lnk"
  CreateShortCut "$SMPROGRAMS\DATANEX\${APPNAME} 제거.lnk" "$INSTDIR\uninstall.exe"
  WriteUninstaller "$INSTDIR\uninstall.exe"
  ; 바탕화면 아이콘을 바로 새로 그리게 알림
  System::Call 'shell32::SHChangeNotify(i 0x08000000, i 0, p 0, p 0)'
  WriteRegStr HKCU "${UNKEY}" "DisplayName" "${APPNAME}"
  WriteRegStr HKCU "${UNKEY}" "DisplayVersion" "${VER}"
  WriteRegStr HKCU "${UNKEY}" "Publisher" "DATANEX"
  WriteRegStr HKCU "${UNKEY}" "DisplayIcon" "$INSTDIR\datanex-2.ico"
  WriteRegStr HKCU "${UNKEY}" "UninstallString" '"$INSTDIR\uninstall.exe"'
  WriteRegDWORD HKCU "${UNKEY}" "NoModify" 1
  WriteRegDWORD HKCU "${UNKEY}" "NoRepair" 1
SectionEnd

Function OpenNow
  ${If} $Browser != ""
    Exec '"$Browser" --app=${URL}'
  ${Else}
    ExecShell "open" "${URL}"
  ${EndIf}
FunctionEnd

Section "Uninstall"
  Delete "$DESKTOP\${APPNAME}.lnk"
  Delete "$SMPROGRAMS\DATANEX\${APPNAME}.lnk"
  Delete "$SMPROGRAMS\DATANEX\${APPNAME} 제거.lnk"
  RMDir "$SMPROGRAMS\DATANEX"
  Delete "$INSTDIR\datanex-2.ico"
  Delete "$INSTDIR\datanex.ico"
  Delete "$INSTDIR\DATANEX.url"
  Delete "$INSTDIR\uninstall.exe"
  RMDir "$INSTDIR"
  RMDir "$LOCALAPPDATA\DATANEX"
  DeleteRegKey HKCU "${UNKEY}"
SectionEnd
