<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Catatan pick append-only berantai hash untuk Rapor Akurasi (SC2).
 *
 * Setiap baris baru mengunci SHA-256 atas `prev_hash` (hash baris terakhir) dan payload pick.
 * Update dan delete ditolak secara keras di level Model & Query Builder agar riwayat tidak bisa
 * dipoles atau dihapus belakangan.
 */
class RaporPickLog extends Model
{
    public const GENESIS_HASH = '0000000000000000000000000000000000000000000000000000000000000000';

    public const STATUS_FORWARD = 'forward';

    public const STATUS_UNVERIFIED = 'tidak_terverifikasi';

    protected $table = 'rapor_pick_logs';

    public $timestamps = false;

    protected $fillable = [
        'source',
        'ticker',
        'signal_date',
        'recorded_at',
        'rule_version',
        'reference_price',
        'verification_status',
        'verification_reason',
        'intended_entry_date',
        'source_record_key',
        'prev_hash',
        'row_hash',
        'created_at',
    ];

    protected $casts = [
        'signal_date' => 'date',
        'recorded_at' => 'datetime',
        'reference_price' => 'float',
        'intended_entry_date' => 'date',
        'created_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new LogicException('RaporPickLog bersifat append-only: perubahan (update) dilarang.');
        });

        static::deleting(function (): void {
            throw new LogicException('RaporPickLog bersifat append-only: penghapusan (delete) dilarang.');
        });

        static::saving(function (self $model): void {
            if ($model->exists) {
                throw new LogicException('RaporPickLog bersifat append-only: baris yang sudah tersimpan tidak boleh diubah.');
            }
        });
    }

    public function update(array $attributes = [], array $options = []): bool
    {
        throw new LogicException('RaporPickLog bersifat append-only: update() dilarang.');
    }

    public function delete(): ?bool
    {
        throw new LogicException('RaporPickLog bersifat append-only: delete() dilarang.');
    }

    public function forceDelete(): ?bool
    {
        throw new LogicException('RaporPickLog bersifat append-only: forceDelete() dilarang.');
    }

    public function newEloquentBuilder($query): Builder
    {
        return new class($query) extends Builder
        {
            public function update(array $values): int
            {
                throw new LogicException('RaporPickLog bersifat append-only: bulk update dilarang.');
            }

            public function delete(): mixed
            {
                throw new LogicException('RaporPickLog bersifat append-only: bulk delete dilarang.');
            }

            public function forceDelete(): mixed
            {
                throw new LogicException('RaporPickLog bersifat append-only: bulk forceDelete dilarang.');
            }
        };
    }

    public function evaluations(): HasMany
    {
        return $this->hasMany(RaporPickEvaluation::class, 'pick_id');
    }

    /**
     * Hitung SHA-256 deterministik untuk satu baris pick.
     *
     * @param  array{
     *     source: string,
     *     ticker: string,
     *     signal_date: string,
     *     recorded_at: string,
     *     rule_version: string,
     *     reference_price: float|int|string|null,
     *     verification_status: string,
     *     source_record_key: string
     * }  $data
     */
    public static function computeHash(string $prevHash, array $data): string
    {
        $signalDate = Carbon::parse($data['signal_date'], 'Asia/Jakarta')->toDateString();
        $recordedAt = Carbon::parse($data['recorded_at'], 'Asia/Jakarta')->setTimezone('Asia/Jakarta')->format('Y-m-d\TH:i:sP');
        $refPrice = ($data['reference_price'] !== null && $data['reference_price'] !== '')
            ? number_format((float) $data['reference_price'], 4, '.', '')
            : 'NULL';

        $canonical = implode('|', [
            $prevHash,
            trim((string) $data['source']),
            strtoupper(trim((string) $data['ticker'])),
            $signalDate,
            $recordedAt,
            trim((string) $data['rule_version']),
            $refPrice,
            trim((string) $data['verification_status']),
            trim((string) $data['source_record_key']),
        ]);

        return hash('sha256', $canonical);
    }

    /**
     * Tambahkan satu baris baru ke rantai append-only di dalam transaksi.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function appendPick(array $attributes): self
    {
        return DB::transaction(function () use ($attributes): self {
            $last = DB::table('rapor_pick_logs')
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first(['row_hash']);

            $prevHash = $last ? (string) $last->row_hash : self::GENESIS_HASH;
            $signalDate = Carbon::parse((string) $attributes['signal_date'], 'Asia/Jakarta')->toDateString();
            $recordedAt = Carbon::parse((string) $attributes['recorded_at'], 'Asia/Jakarta')->setTimezone('Asia/Jakarta');

            $payload = [
                'source' => trim((string) $attributes['source']),
                'ticker' => strtoupper(trim((string) $attributes['ticker'])),
                'signal_date' => $signalDate,
                'recorded_at' => $recordedAt->format('Y-m-d H:i:s'),
                'rule_version' => trim((string) $attributes['rule_version']),
                'reference_price' => isset($attributes['reference_price']) && $attributes['reference_price'] !== null
                    ? round((float) $attributes['reference_price'], 4)
                    : null,
                'verification_status' => (string) $attributes['verification_status'],
                'verification_reason' => isset($attributes['verification_reason']) ? (string) $attributes['verification_reason'] : null,
                'intended_entry_date' => ! empty($attributes['intended_entry_date'])
                    ? Carbon::parse((string) $attributes['intended_entry_date'], 'Asia/Jakarta')->toDateString()
                    : null,
                'source_record_key' => trim((string) $attributes['source_record_key']),
            ];

            $rowHash = self::computeHash($prevHash, $payload);

            return self::query()->create([
                ...$payload,
                'prev_hash' => $prevHash,
                'row_hash' => $rowHash,
                'created_at' => now(),
            ]);
        });
    }

    /**
     * Verifikasi keutuhan seluruh rantai hash dari baris pertama hingga terakhir.
     *
     * @return array{valid: bool, checked: int, broken_at_id: ?int, reason: ?string}
     */
    public static function verifyChain(): array
    {
        $rows = DB::table('rapor_pick_logs')->orderBy('id')->get();
        $expectedPrev = self::GENESIS_HASH;
        $checked = 0;

        foreach ($rows as $row) {
            $checked++;
            if ($row->prev_hash !== $expectedPrev) {
                return [
                    'valid' => false,
                    'checked' => $checked,
                    'broken_at_id' => (int) $row->id,
                    'reason' => "prev_hash baris #{$row->id} tidak cocok dengan row_hash baris sebelumnya.",
                ];
            }

            $recomputed = self::computeHash($expectedPrev, [
                'source' => (string) $row->source,
                'ticker' => (string) $row->ticker,
                'signal_date' => (string) $row->signal_date,
                'recorded_at' => (string) $row->recorded_at,
                'rule_version' => (string) $row->rule_version,
                'reference_price' => $row->reference_price,
                'verification_status' => (string) $row->verification_status,
                'source_record_key' => (string) $row->source_record_key,
            ]);

            if (! hash_equals($recomputed, (string) $row->row_hash)) {
                return [
                    'valid' => false,
                    'checked' => $checked,
                    'broken_at_id' => (int) $row->id,
                    'reason' => "row_hash baris #{$row->id} tidak sesuai isi baris (indikasi perubahan isi).",
                ];
            }

            $expectedPrev = (string) $row->row_hash;
        }

        return [
            'valid' => true,
            'checked' => $checked,
            'broken_at_id' => null,
            'reason' => null,
        ];
    }
}
