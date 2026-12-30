@echo off
setlocal EnableDelayedExpansion
title Server AMTO - MariaDB 3307 ^| Moodle LMS 8081 ^| React Portal 5173
color 0B

echo.
echo ================================================================
echo   MENYALAKAN WEBSITE AMTO
echo   - Moodle LMS   : http://localhost:8081
echo   - Portal React : http://localhost:5173
echo ================================================================
echo.

:: Ambil folder tempat .bat ini berada (tanpa backslash di akhir)
set "PROJ_DIR=%~dp0"
if "%PROJ_DIR:~-1%"=="\" set "PROJ_DIR=%PROJ_DIR:~0,-1%"

:: Tentukan lokasi tatcwebreact
set "TATCWEB_DIR=%PROJ_DIR%\tatcwebreact"
if not exist "%TATCWEB_DIR%\package.json" (
    set "TATCWEB_DIR=C:\moodle\server\moodle\tatcwebreact"
)

:: ================================================================
:: STEP 0 - Sinkronisasi file terbaru ke C:\moodle\server\moodle
:: ================================================================
echo [0/5] Menyinkronkan file terbaru ke server...
if /I NOT "%PROJ_DIR%"=="C:\moodle\server\moodle" (
    robocopy "%PROJ_DIR%\public\amto"        "C:\moodle\server\moodle\public\amto"        /MIR /NFL /NDL /NJH /NJS /nc /ns /np >nul 2>&1
    robocopy "%PROJ_DIR%\public\login"       "C:\moodle\server\moodle\public\login"       /MIR /NFL /NDL /NJH /NJS /nc /ns /np >nul 2>&1
    robocopy "%PROJ_DIR%\public\theme"       "C:\moodle\server\moodle\public\theme"       /MIR /NFL /NDL /NJH /NJS /nc /ns /np >nul 2>&1
    robocopy "%PROJ_DIR%\public\lib\classes" "C:\moodle\server\moodle\public\lib\classes" /MIR /NFL /NDL /NJH /NJS /nc /ns /np >nul 2>&1
    copy /Y "%PROJ_DIR%\config.php"                        "C:\moodle\server\moodle\config.php" >nul 2>&1
    copy /Y "%PROJ_DIR%\public\lib\moodlelib.php"          "C:\moodle\server\moodle\public\lib\moodlelib.php" >nul 2>&1
    if not exist "C:\moodle\server\moodle\scripts" mkdir "C:\moodle\server\moodle\scripts" >nul 2>&1
    copy /Y "%PROJ_DIR%\scripts\apply_tatc_lms_theme.php"  "C:\moodle\server\moodle\scripts\apply_tatc_lms_theme.php" >nul 2>&1
    echo   OK - File terbaru sudah disinkronkan
) else (
    echo   OK - Sudah berjalan dari folder server langsung
)
echo.

:: ================================================================
:: STEP 1 - Hentikan proses lama
:: ================================================================
echo [1/5] Membersihkan proses server lama...
taskkill /f /im mysqld.exe >nul 2>&1
taskkill /f /im httpd.exe  >nul 2>&1
timeout /t 2 /nobreak >nul
echo   OK
echo.

:: ================================================================
:: STEP 2 - Jalankan MariaDB dan tunggu siap
:: ================================================================
echo [2/5] Menyalakan MariaDB (port 3307)...
del /f /q "C:\moodle\server\mysql\data\ib_buffer_pool" 2>nul
del /f /q "C:\moodle\server\mysql\data\multi-master.info" 2>nul
start "" /B "C:\moodle\server\mysql\bin\mysqld.exe" --defaults-file="C:\moodle\server\mysql\bin\my.ini" --standalone --innodb-buffer-pool-load-at-startup=0 --innodb-buffer-pool-dump-at-shutdown=0

:: Tunggu MariaDB siap dengan polling port 3307
set DB_READY=0
for /L %%i in (1,1,15) do (
    if !DB_READY!==0 (
        "C:\moodle\server\mysql\bin\mysqladmin.exe" -h 127.0.0.1 -P 3307 -u root ping >nul 2>&1
        if !errorlevel!==0 (
            set DB_READY=1
            echo   OK - MariaDB siap ^(%%i detik^)
        ) else (
            timeout /t 1 /nobreak >nul
        )
    )
)
if !DB_READY!==0 (
    echo   OK - MariaDB dimulai ^(lanjut tanpa konfirmasi^)
) else (
    if exist "C:\moodle\server\php\php.exe" (
        if exist "C:\moodle\server\moodle\scripts\apply_tatc_lms_theme.php" (
            "C:\moodle\server\php\php.exe" "C:\moodle\server\moodle\scripts\apply_tatc_lms_theme.php"
            if !errorlevel!==0 (
                echo   OK - Tema LMS TATC diterapkan
            ) else (
                echo   PERINGATAN: Gagal menerapkan tema LMS TATC
            )
        )
    )
)
echo.

:: ================================================================
:: STEP 3 - Jalankan Apache dan tunggu siap
:: ================================================================
echo [3/5] Menyalakan Apache (port 8081)...
start "" /B "C:\moodle\server\apache\bin\httpd.exe"

:: Tunggu Apache siap dengan polling port 8081
set AP_READY=0
for /L %%i in (1,1,15) do (
    if !AP_READY!==0 (
        powershell -NoProfile -Command "try { $t = New-Object Net.Sockets.TcpClient('127.0.0.1', 8081); $t.Close(); exit 0 } catch { exit 1 }" >nul 2>&1
        if !errorlevel!==0 (
            set AP_READY=1
            echo   OK - Apache siap ^(%%i detik^)
        ) else (
            timeout /t 1 /nobreak >nul
        )
    )
)
if !AP_READY!==0 (
    echo   OK - Apache dimulai ^(lanjut tanpa konfirmasi^)
)
echo.

:: ================================================================
:: STEP 4 - Jalankan React Portal
:: ================================================================
echo [4/5] Menyalakan TATC React Portal (port 5173 + API 3001)...
if exist "%TATCWEB_DIR%\Jalankan_React.bat" (
    start "TATC React Portal" cmd /k "%TATCWEB_DIR%\Jalankan_React.bat"
    echo   OK - React Portal dimulai di jendela terpisah
) else (
    echo   PERINGATAN: Jalankan_React.bat tidak ditemukan di %TATCWEB_DIR%
)
echo.

:: ================================================================
:: STEP 5 - Tunggu React Portal siap, lalu buka browser sekali
:: ================================================================
echo [5/5] Menunggu React Portal siap di port 5173...
set VT_READY=0
for /L %%i in (1,1,60) do (
    if !VT_READY!==0 (
        powershell -NoProfile -Command "try { $t = New-Object Net.Sockets.TcpClient('127.0.0.1', 5173); $t.Close(); exit 0 } catch { exit 1 }" >nul 2>&1
        if !errorlevel!==0 (
            set VT_READY=1
            echo   OK - React Portal siap ^(%%i detik^)
        ) else (
            <nul set /p "=."
            timeout /t 1 /nobreak >nul
        )
    )
)
if !VT_READY!==0 (
    echo.
    echo   PERINGATAN: React belum merespons setelah 60 detik.
    echo   Cek jendela "TATC React Portal" untuk error.
)
echo.

:: Buka browser satu tab, hanya setelah port 5173 aktif
start http://localhost:5173

echo.
echo ================================================================
echo   SEMUA SERVER BERJALAN!
echo.
echo   [TATC Portal]  http://localhost:5173
echo     Admin        : admin@tatc.id      / Admin123@2
echo     Instruktur   : instruktur@tatc.id / Admin123@2
echo     Peserta      : peserta@tatc.id    / Admin123@2
echo.
echo   [Moodle LMS]   http://localhost:8081
echo     Login        : admin / Admin123@2
echo.
echo   Ketik Y + Enter untuk matikan semua server.
echo   Tutup jendela ini saja jika ingin server tetap berjalan.
echo ================================================================
echo.
set /p SHUTDOWN="Matikan server sekarang? (Y/N): "
if /I "%SHUTDOWN%"=="Y" goto :shutdown
exit /b 0

:shutdown
echo Mematikan MariaDB dan Apache...
taskkill /f /im mysqld.exe >nul 2>&1
taskkill /f /im httpd.exe  >nul 2>&1
echo Semua server dimatikan.
echo Tutup juga jendela "TATC React Portal" jika masih terbuka.
pause
