@echo off
echo 🚀 Sistem Atesleniyor... Lutfen bekleyin.

:: 1. Terminal: Laravel Sunucusu
echo Laravel sunucusu baslatiliyor...
start "Laravel Server" cmd /k "php artisan serve"

:: 2. Terminal: React/Vite Onyuzu
echo Vite/React baslatiliyor...
start "React Vite" cmd /k "npm run dev"

:: 3. Terminal: Reverb (Gercek Zamanli Mesajlasma)
echo Reverb WebSockets baslatiliyor...
start "Laravel Reverb" cmd /k "php artisan reverb:start"

:: 4. Terminal: Python Yapay Zeka Motoru
echo Python AI Engine baslatiliyor...
start "Python AI Engine" cmd /k "cd ai-engine && uvicorn main:app --reload --port 5000"

:: 5. Terminal: Queue Worker (Asenkron Islemler)
echo Queue Worker baslatiliyor...
start "Queue Worker" cmd /k "php artisan queue:work"

echo ✅ Butun servisler basariyla tetiklendi! Pencereler acik kalacaktir.
pause