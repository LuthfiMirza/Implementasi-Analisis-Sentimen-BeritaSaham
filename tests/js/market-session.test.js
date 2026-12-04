import assert from 'node:assert/strict';
import test from 'node:test';
import { marketSession } from '../../resources/js/market-session.js';

process.env.TZ = 'America/Los_Angeles';

for (const date of ['2026-12-07', '2026-12-08', '2026-12-09', '2026-12-10', '2026-12-11']) {
    test(`Batas sesi WIB ${date} dari perangkat non-WIB`, () => {
        const friday = date === '2026-12-11';
        const boundaries = [
            ['08:45', 'Pra-buka', 30000], ['09:00', 'Sesi 1', 20000],
            [friday ? '11:30' : '12:00', 'Istirahat', 180000],
            [friday ? '14:00' : '13:30', 'Sesi 2', 20000],
            ['15:50', 'Pra-tutup', 20000], ['16:00', 'Tutup', 180000],
        ];
        let previous = ['Tutup', 180000];
        for (const [time, label, interval] of boundaries) {
            const start = Date.parse(`${date}T${time}:00+07:00`);
            for (const [instant, expected] of [[start - 1, previous], [start, [label, interval]]]) {
                const session = marketSession(new Date(instant));
                assert.deepEqual([session.label, session.interval], expected);
            }
            previous = [label, interval];
        }
    });
}

test('Akhir pekan mengikuti tanggal WIB, bukan tanggal perangkat', () => {
    for (const date of ['2026-12-05', '2026-12-06']) {
        for (const time of ['00:00', '09:30', '15:59', '23:59']) {
            const session = marketSession(new Date(`${date}T${time}:00+07:00`));
            assert.deepEqual([session.label, session.interval], ['Tutup', 300000]);
        }
    }
});
