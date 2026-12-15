@echo off
REM Windows 용 실행 파일(MRS_Collector.exe) 만들기.  사용법: scripts\build_windows.bat
cd /d %~dp0\..
python -m venv .venv
call .venv\Scripts\activate.bat
pip install -r requirements-build.txt
pyinstaller --noconfirm --clean --onefile --windowed --name MRS_Collector ^
  --icon assets\icon.ico ^
  --add-data "default_commands;default_commands" ^
  --add-data "assets;assets" ^
  main.py
echo 완료: dist\MRS_Collector.exe
