@echo off
REM 윈도우 설치 파일(MRS_Collector_Setup.exe) 만들기.  사용법: scripts\build_windows.bat
REM 필요: Python 3.12, Inno Setup 6 (https://jrsoftware.org/isdl.php)
cd /d %~dp0\..
python -m venv .venv
call .venv\Scripts\activate.bat
pip install -r requirements-build.txt
pyinstaller --noconfirm --clean --onedir --windowed --name MRS_Collector ^
  --icon assets\icon.ico ^
  --add-data "default_commands;default_commands" ^
  --add-data "assets;assets" ^
  --collect-all py7zr ^
  main.py
for /f "tokens=3 delims= " %%v in ('findstr /b "VERSION" inspector\__init__.py') do set VER=%%~v
"%ProgramFiles(x86)%\Inno Setup 6\ISCC.exe" /DAppVersion=%VER% installer\MRS_Collector.iss
echo 완료: installer\Output\MRS_Collector_Setup.exe
