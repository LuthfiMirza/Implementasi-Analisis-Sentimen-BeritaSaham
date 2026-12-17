#!/bin/bash
# ============================================================
# WATCHDOG SENTIMENA - pemantau 5 layanan (versi dirapikan 17 Des 2026)
#
#   bash scripts/watchdog_sentimena.sh --status   hanya tampilkan status
#   bash scripts/watchdog_sentimena.sh            cek, perbaiki yang aman, catat ke log
#
# Pembagian tugas (sesuai cara layanan dijalankan sekarang):
#   - MySQL (MariaDB)   : dijaga LaunchAgent com.luthfimirza.mariadb.autostart.
#                         Watchdog TIDAK menyalakan sendiri (hindari instance ganda), hanya melapor.
#   - Sentiment/Pred API: dijaga LaunchAgent com.sentimena.*. Kalau mati, watchdog memintanya
#                         dinyalakan lewat launchctl kickstart (bukan proses liar).
#   - Web :8000         : sengaja dinyalakan manual lewat `bash start.sh`. Hanya melapor.
#   - Scheduler         : crontab menjalankan `schedule:run` tiap menit. Watchdog TIDAK menyalakan
#                         schedule:work (akan membuat jadwal jalan dobel), hanya memeriksa cron.log masih baru.
# ============================================================

BASE_DIR="/Applications/XAMPP/xamppfiles/htdocs/Implementasi AnalisisSentimenBerita"
LARAVEL_DIR="$BASE_DIR/laravel-app"
LOG_DIR="/tmp/sentimena_logs"
CRON_LOG="$LARAVEL_DIR/storage/logs/cron.log"
UID_NUM=$(id -u)
mkdir -p "$LOG_DIR"
TIMESTAMP=$(date "+%Y-%m-%d %H:%M:%S")

STATUS_MODE=0
[ "$1" == "--status" ] && STATUS_MODE=1

REVIVED=0
log() { echo "[$TIMESTAMP] $*" >> "$LOG_DIR/watchdog.log"; }

# 1. MySQL: hanya lapor
MYSQL_STATUS="DOWN"
if nc -z 127.0.0.1 3306 2>/dev/null; then
    MYSQL_STATUS="OK"
elif [ $STATUS_MODE -eq 0 ]; then
    log "MySQL mati. Dijaga LaunchAgent; coba: launchctl kickstart -k gui/$UID_NUM/com.luthfimirza.mariadb.autostart (cek 'pgrep -fl mysqld' dulu agar tidak ganda)."
fi

# 2 & 3. API Python: nyalakan lewat LaunchAgent masing-masing
check_api() { # $1 port  $2 label LaunchAgent  $3 nama
    if nc -z 127.0.0.1 "$1" 2>/dev/null; then
        echo "OK"
        return
    fi
    if [ $STATUS_MODE -eq 0 ]; then
        log "$3 ($1) mati. Meminta LaunchAgent $2 menyalakan ulang."
        if launchctl kickstart "gui/$UID_NUM/$2" >/dev/null 2>&1; then
            echo "REVIVED"
            return
        fi
        log "$3: kickstart gagal (LaunchAgent belum terpasang?)."
    fi
    echo "DOWN"
}
SENTIMENT_STATUS=$(check_api 8002 com.sentimena.sentiment-api "Sentiment API")
PRED_STATUS=$(check_api 8001 com.sentimena.prediction-api "Prediction API")
[ "$SENTIMENT_STATUS" == "REVIVED" ] && REVIVED=$((REVIVED + 1))
[ "$PRED_STATUS" == "REVIVED" ] && REVIVED=$((REVIVED + 1))

# 4. Web Laravel: hanya lapor (sengaja manual)
LARAVEL_STATUS="OFF"
nc -z 127.0.0.1 8000 2>/dev/null && LARAVEL_STATUS="OK"

# 5. Scheduler (cron): cron.log harus diperbarui dalam 3 menit terakhir
SCHEDULER_STATUS="DOWN"
if [ -f "$CRON_LOG" ]; then
    AGE=$(( $(date +%s) - $(stat -f %m "$CRON_LOG") ))
    [ "$AGE" -le 180 ] && SCHEDULER_STATUS="OK"
fi
if [ "$SCHEDULER_STATUS" == "DOWN" ] && [ $STATUS_MODE -eq 0 ]; then
    log "Scheduler tampak berhenti: cron.log tidak berubah >3 menit. Cek 'crontab -l' dan izin cron."
fi

if [ $STATUS_MODE -eq 1 ]; then
    echo "============================================================"
    echo "SENTIMENA SERVICE WATCHDOG STATUS ($TIMESTAMP)"
    echo "   1. MySQL          : $MYSQL_STATUS (port 3306)"
    echo "   2. Sentiment API  : $SENTIMENT_STATUS (port 8002)"
    echo "   3. Prediction API : $PRED_STATUS (port 8001)"
    echo "   4. Laravel Web    : $LARAVEL_STATUS (port 8000, manual: bash start.sh)"
    echo "   5. Scheduler cron : $SCHEDULER_STATUS"
    echo "============================================================"
else
    log "Heartbeat: MySQL=$MYSQL_STATUS, Sentiment=$SENTIMENT_STATUS, Pred=$PRED_STATUS, Web=$LARAVEL_STATUS, Cron=$SCHEDULER_STATUS (Revived: $REVIVED)"
    if [ -f "$LOG_DIR/watchdog.log" ]; then
        tail -n 5000 "$LOG_DIR/watchdog.log" > "$LOG_DIR/watchdog.log.tmp" && mv "$LOG_DIR/watchdog.log.tmp" "$LOG_DIR/watchdog.log"
    fi
fi
