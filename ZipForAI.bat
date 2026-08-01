@echo off
title AI Context Zipper
echo ==================================================
echo [Automated Workflow] Zipping Lingo Architecture...
echo ==================================================

echo [System] Locating Desktop and cleaning old files...
powershell -NoProfile -Command "$desktop = [Environment]::GetFolderPath('Desktop'); $dest = Join-Path $desktop 'Lingo-Context-By-Shortcut.zip'; if (Test-Path $dest) { Remove-Item $dest -Force }; echo '[System] Compressing fresh architecture files...'; Compress-Archive -Path 'app', 'config', 'routes', 'database' -DestinationPath $dest"

echo.
echo ==================================================
echo Success! A fresh 'Lingo-Context-By-Shortcut.zip' is on your Desktop.
echo Ready for upload.
echo ==================================================
timeout /t 3