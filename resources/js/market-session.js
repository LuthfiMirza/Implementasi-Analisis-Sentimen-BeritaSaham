export function marketSession(instant) {
    const wib = new Date(instant.getTime() + 7 * 3600000);
    const day = wib.getUTCDay();
    const time = wib.getUTCHours() * 100 + wib.getUTCMinutes();
    const weekend = day === 0 || day === 6;
    if (weekend || time < 845 || time >= 1600) {
        return { label: 'Tutup', interval: weekend ? 300000 : 180000, color: 'text-slate-400', dot: 'bg-slate-400' };
    }
    if (time < 900) return { label: 'Pra-buka', interval: 30000, color: 'text-sky-400', dot: 'bg-sky-400' };
    const friday = day === 5;
    if (time >= (friday ? 1130 : 1200) && time < (friday ? 1400 : 1330)) {
        return { label: 'Istirahat', interval: 180000, color: 'text-amber-400', dot: 'bg-amber-400' };
    }
    const label = time >= 1550 ? 'Pra-tutup' : time < 1200 ? 'Sesi 1' : 'Sesi 2';
    return { label, interval: 20000, color: 'text-green-400', dot: 'bg-green-400' };
}
