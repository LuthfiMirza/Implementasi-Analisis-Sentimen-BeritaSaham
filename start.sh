#!/bin/bash
# Nyalakan web lokal di http://127.0.0.1:8000
#
#   bash start.sh          nyalakan (aman dijalankan berkali-kali)
#   bash start.sh stop     matikan web :8000 saja
#   bash start.sh status   cek service mana yang hidup
#
# MySQL, dua API Python, dan scheduler sudah diurus LaunchAgent/cron saat login.
# Script ini cuma membangunkan yang mati, lalu menyalakan web. Scheduler sengaja
# tidak disentuh supaya jadwal (dan alert Telegram) tidak jalan dobel.

cd "$(dirname "${BASH_SOURCE[0]}")" || exit 1
LOG="storage/logs/web.log"
UID_NUM="$(id -u)"

up() { nc -z 127.0.0.1 "$1" >/dev/null 2>&1; }

wait_port() {
    for _ in $(seq 1 "$2"); do
        up "$1" && return 0
        sleep 1
    done
    return 1
}

status() {
    for s in "3306 MySQL" "8000 Web" "8001 Prediction-API" "8002 Sentiment-API"; do
        set -- $s
        if up "$1"; then echo "  [hidup] $2 (:$1)"; else echo "  [mati ] $2 (:$1)"; fi
    done
}

# ensure <port> <nama> <label LaunchAgent> <detik tunggu>
ensure() {
    if up "$1"; then
        echo "  [ok] $2 sudah jalan"
        return 0
    fi
    echo "  [..] $2 mati, menyalakan"
    launchctl kickstart -k "gui/$UID_NUM/$3" >/dev/null 2>&1
    if wait_port "$1" "$4"; then
        echo "  [ok] $2 hidup"
    else
        echo "  [!!] $2 belum hidup (cek LaunchAgent $3)"
        return 1
    fi
}

case "${1:-start}" in
    stop)
        pkill -f "php -S 127.0.0.1:8000" && echo "Web :8000 dimatikan." || echo "Web :8000 memang tidak jalan."
        exit 0
        ;;
    status)
        status
        exit 0
        ;;
    start) ;;
    *)
        echo "Pakai: bash start.sh [start|stop|status]"
        exit 1
        ;;
esac

ensure 3306 "MySQL" com.luthfimirza.mariadb.autostart 20 || exit 1
ensure 8001 "Prediction API" com.sentimena.prediction-api 20
ensure 8002 "Sentiment API" com.sentimena.sentiment-api 60

if up 8000; then
    echo "  [ok] Web sudah jalan"
else
    mkdir -p storage/logs
    (cd public && PHP_CLI_SERVER_WORKERS=4 nohup php -S 127.0.0.1:8000 \
        ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php \
        >"../$LOG" 2>&1 </dev/null &)
    if ! wait_port 8000 10; then
        echo "  [!!] Web gagal nyala. Cek: tail -n 30 $LOG"
        exit 1
    fi
    echo "  [ok] Web hidup (log: $LOG)"
fi

CODE=$(curl -s -o /dev/null -w "%{http_code}" --max-time 20 http://127.0.0.1:8000/login)
echo
echo "Buka: http://127.0.0.1:8000  (cek /login: HTTP $CODE)"
echo "Kalau tampilan berantakan setelah edit Blade/CSS: npm run build"
