@echo off
cd /d "%~dp0..\.."
if not exist storage\stars-test\browser.json (
    php -d extension=pdo_sqlite tools/stars-test/run.php reset browser
    if errorlevel 1 goto end
)
php -d extension=pdo_sqlite tools/stars-test/run.php serve browser
:end
pause
