@echo off
REM Launch POS in a dedicated Chrome/Edge window with silent (--kiosk-printing) enabled.
REM Using a separate --user-data-dir ensures --kiosk-printing works even if other browser windows are open.

set "CHROME_PATH=%ProgramFiles%\Google\Chrome\Application\chrome.exe"
if not exist "%CHROME_PATH%" set "CHROME_PATH=%ProgramFiles(x86)%\Google\Chrome\Application\chrome.exe"
if not exist "%CHROME_PATH%" set "CHROME_PATH=%LOCALAPPDATA%\Google\Chrome\Application\chrome.exe"

if exist "%CHROME_PATH%" (
    start "" "%CHROME_PATH%" --user-data-dir="%LOCALAPPDATA%\KiryanaPOS_Chrome" --kiosk-printing --app="http://localhost/kiryana/pos.php"
    exit /b 0
)

set "EDGE_PATH=%ProgramFiles(x86)%\Microsoft\Edge\Application\msedge.exe"
if not exist "%EDGE_PATH%" set "EDGE_PATH=%ProgramFiles%\Microsoft\Edge\Application\msedge.exe"

if exist "%EDGE_PATH%" (
    start "" "%EDGE_PATH%" --user-data-dir="%LOCALAPPDATA%\KiryanaPOS_Edge" --kiosk-printing --app="http://localhost/kiryana/pos.php"
    exit /b 0
)

echo Neither Google Chrome nor Microsoft Edge was found!
pause
exit /b 1
