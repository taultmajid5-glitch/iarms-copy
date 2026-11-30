<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Menyalin data IARMS dari file SQLite lama (koneksi "sqlite_old") ke PostgreSQL.
 *
 * - Sumber hanya dibaca, tidak pernah diubah.
 * - Memakai Query Builder (bukan Eloquent) agar kolom JSON disalin apa adanya
 *   (cast 'array' di model akan meng-encode ulang teks JSON).
 * - Semua insert dalam satu transaksi: gagal satu baris = batal semua.
 * - Sequence id di-reset setelah salin agar insert berikutnya tidak bentrok.
 *
 * Urutan pakai:
 *   php artisan migrate
 *   php artisan iarms:copy-sqlite-to-pgsql --dry-run
 *   php artisan iarms:copy-sqlite-to-pgsql
 */
class CopySqliteToPgsql extends Command
{
    protected $signature = 'iarms:copy-sqlite-to-pgsql
        {--source=sqlite_old : Nama koneksi sumber (SQLite)}
        {--target=pgsql : Nama koneksi tujuan (PostgreSQL)}
        {--chunk=500 : Jumlah baris per batch insert}
        {--dry-run : Hanya tampilkan rencana, tanpa menulis apa pun}
        {--fresh : Kosongkan tabel tujuan terlebih dahulu sebelum menyalin}';

    protected $description = 'Salin data afs_projects, afs_findings, dan app_states dari SQLite lama ke PostgreSQL';

    /**
     * Tabel yang disalin, berurutan. Nilai = kolom primary key (untuk pengurutan & verifikasi).
     * Tabel bawaan Laravel (sessions, cache, jobs, migrations, users, ...) sengaja tidak disalin.
     */
    private const TABLES = [
        'afs_projects' => 'id',
        'afs_findings' => 'id',
        'app_states'   => 'key',
    ];

    /** Tabel dengan id auto-increment yang sequence-nya perlu di-reset. */
    private const SERIAL_TABLES = ['afs_findings'];

    /** Kolom JSON yang diverifikasi isinya setelah salin. */
    private const JSON_COLUMNS = [
        'afs_projects' => ['meta'],
        'afs_findings' => ['raw_attributes'],
        'app_states'   => ['value'],
    ];

    public function handle(): int
    {
        $sourceName = (string) $this->option('source');
        $targetName = (string) $this->option('target');
        $chunk = max(1, (int) $this->option('chunk'));
        $dryRun = (bool) $this->option('dry-run');
        $fresh = (bool) $this->option('fresh');

        // ---------- 1. Validasi koneksi ----------
        try {
            $source = DB::connection($sourceName);
            $target = DB::connection($targetName);
        } catch (Throwable $e) {
            $this->error("Koneksi tidak dikenal: {$e->getMessage()}");
            return self::FAILURE;
        }

        if ($source->getDriverName() !== 'sqlite') {
            $this->error("Koneksi sumber '{$sourceName}' harus SQLite (sekarang: {$source->getDriverName()}).");
            return self::FAILURE;
        }
        if ($target->getDriverName() !== 'pgsql') {
            $this->error("Koneksi tujuan '{$targetName}' harus PostgreSQL (sekarang: {$target->getDriverName()}).");
            return self::FAILURE;
        }

        $sourcePath = $source->getConfig('database');
        if (!is_file($sourcePath)) {
            $this->error("File SQLite sumber tidak ditemukan: {$sourcePath}");
            return self::FAILURE;
        }

        try {
            $target->getPdo();
        } catch (Throwable $e) {
            $this->error("Gagal terhubung ke PostgreSQL: {$e->getMessage()}");
            return self::FAILURE;
        }

        $this->info("Sumber : {$sourceName} ({$sourcePath})");
        $this->info("Tujuan : {$targetName} ({$target->getConfig('host')}:{$target->getConfig('port')}/{$target->getDatabaseName()})");
        $this->newLine();

        // ---------- 2. Validasi tabel & hitung baris ----------
        $plan = [];
        foreach (self::TABLES as $table => $pk) {
            if (!Schema::connection($sourceName)->hasTable($table)) {
                $this->error("Tabel '{$table}' tidak ada di sumber.");
                return self::FAILURE;
            }
            if (!Schema::connection($targetName)->hasTable($table)) {
                $this->error("Tabel '{$table}' belum ada di PostgreSQL. Jalankan `php artisan migrate` terlebih dahulu.");
                return self::FAILURE;
            }

            $sourceCols = Schema::connection($sourceName)->getColumnListing($table);
            $targetCols = Schema::connection($targetName)->getColumnListing($table);
            $columns = array_values(array_intersect($sourceCols, $targetCols));
            $skipped = array_values(array_diff($sourceCols, $targetCols));

            $plan[$table] = [
                'pk' => $pk,
                'columns' => $columns,
                'skipped' => $skipped,
                'source_count' => $source->table($table)->count(),
                'target_count' => $target->table($table)->count(),
            ];
        }

        $this->table(
            ['Tabel', 'Baris sumber', 'Baris tujuan (sekarang)', 'Kolom disalin', 'Kolom dilewati'],
            array_map(fn ($t, $p) => [
                $t,
                $p['source_count'],
                $p['target_count'],
                count($p['columns']),
                $p['skipped'] ? implode(', ', $p['skipped']) : '-',
            ], array_keys($plan), $plan)
        );

        $nonEmpty = array_keys(array_filter($plan, fn ($p) => $p['target_count'] > 0));
        if ($nonEmpty && !$fresh) {
            $this->error('Tabel tujuan sudah berisi data: ' . implode(', ', $nonEmpty) . '.');
            $this->line('Gunakan --fresh untuk mengosongkannya terlebih dahulu (data di PostgreSQL akan hilang).');
            return self::FAILURE;
        }

        if ($dryRun) {
            $this->newLine();
            $this->info('[DRY RUN] Tidak ada data yang ditulis.' . ($fresh ? ' (--fresh akan mengosongkan: ' . implode(', ', array_keys(self::TABLES)) . ')' : ''));
            return self::SUCCESS;
        }

        if ($fresh && $nonEmpty && !$this->confirm('Kosongkan tabel ' . implode(', ', array_keys(self::TABLES)) . ' di PostgreSQL lalu salin ulang?', false)) {
            $this->warn('Dibatalkan.');
            return self::FAILURE;
        }

        // ---------- 3. Salin dalam satu transaksi ----------
        $this->newLine();
        try {
            $target->transaction(function () use ($source, $target, $plan, $chunk, $fresh) {
                if ($fresh) {
                    $list = implode(', ', array_map(fn ($t) => '"' . $t . '"', array_keys(self::TABLES)));
                    $target->statement("TRUNCATE TABLE {$list} RESTART IDENTITY");
                    $this->line('Tabel tujuan dikosongkan.');
                }

                foreach ($plan as $table => $p) {
                    $copied = 0;
                    $bar = $this->output->createProgressBar($p['source_count']);
                    $bar->setFormat("  {$table}: %current%/%max% [%bar%] %percent:3s%%");
                    $bar->start();

                    $source->table($table)
                        ->select($p['columns'])
                        ->orderBy($p['pk'])
                        ->chunk($chunk, function ($rows) use ($target, $table, &$copied, $bar) {
                            $batch = $rows->map(fn ($r) => (array) $r)->all();
                            $target->table($table)->insert($batch);
                            $copied += count($batch);
                            $bar->advance(count($batch));
                        });

                    $bar->finish();
                    $this->newLine();

                    if ($copied !== $p['source_count']) {
                        throw new \RuntimeException("Jumlah baris {$table} tidak cocok: tersalin {$copied}, sumber {$p['source_count']}.");
                    }
                }

                // Reset sequence agar id baru melanjutkan dari MAX(id).
                foreach (self::SERIAL_TABLES as $table) {
                    $target->statement(
                        "SELECT setval(pg_get_serial_sequence(?, 'id'), COALESCE((SELECT MAX(id) FROM \"{$table}\"), 0) + 1, false)",
                        [$table]
                    );
                }
            });
        } catch (Throwable $e) {
            $this->newLine();
            $this->error('Penyalinan GAGAL, semua perubahan di PostgreSQL dibatalkan (rollback).');
            $this->error($e->getMessage());
            return self::FAILURE;
        }

        // ---------- 4. Verifikasi ----------
        $this->newLine();
        $this->info('Verifikasi...');
        $ok = $this->verify($source, $target, $plan);

        $this->newLine();
        if (!$ok) {
            $this->error('Verifikasi menemukan perbedaan. Periksa pesan di atas sebelum memakai PostgreSQL.');
            return self::FAILURE;
        }

        $this->info('Selesai. Data berhasil disalin dan terverifikasi. File SQLite sumber tidak diubah.');
        return self::SUCCESS;
    }

    private function verify(Connection $source, Connection $target, array $plan): bool
    {
        $ok = true;
        $rows = [];

        foreach ($plan as $table => $p) {
            $srcCount = $source->table($table)->count();
            $dstCount = $target->table($table)->count();

            // Bandingkan seluruh baris per primary key (data kecil: < 2.000 baris).
            $diffs = 0;
            $firstDiff = null;
            $dstRows = $target->table($table)->select($p['columns'])->get()->keyBy($p['pk']);
            foreach ($source->table($table)->select($p['columns'])->cursor() as $srcRow) {
                $srcRow = (array) $srcRow;
                $dstRow = $dstRows->get($srcRow[$p['pk']]);
                if ($dstRow === null) {
                    $diffs++;
                    $firstDiff ??= "{$p['pk']}={$srcRow[$p['pk']]} tidak ada di tujuan";
                    continue;
                }
                $dstRow = (array) $dstRow;
                foreach ($p['columns'] as $col) {
                    if (!$this->sameValue($table, $col, $srcRow[$col], $dstRow[$col])) {
                        $diffs++;
                        $firstDiff ??= "{$p['pk']}={$srcRow[$p['pk']]} kolom {$col} berbeda";
                        break;
                    }
                }
            }

            // Pastikan JSON tidak ter-encode ganda (nilai object/array tersimpan sebagai string JSON).
            $doubleEncoded = 0;
            foreach (self::JSON_COLUMNS[$table] ?? [] as $col) {
                $doubleEncoded += (int) $target->selectOne(
                    "SELECT COUNT(*) AS c FROM \"{$table}\" WHERE json_typeof(\"{$col}\") = 'string' AND LEFT(\"{$col}\"::text, 2) IN ('\"{', '\"[')"
                )->c;
            }

            $tableOk = $srcCount === $dstCount && $diffs === 0 && $doubleEncoded === 0;
            $ok = $ok && $tableOk;
            $rows[] = [$table, $srcCount, $dstCount, $diffs, $doubleEncoded, $tableOk ? 'OK' : 'BERBEDA'];
            if ($firstDiff) {
                $this->warn("  {$table}: contoh perbedaan -> {$firstDiff}");
            }
        }

        $this->table(['Tabel', 'Sumber', 'Tujuan', 'Baris beda', 'JSON ganda', 'Status'], $rows);

        foreach (self::SERIAL_TABLES as $table) {
            $max = $target->table($table)->max('id') ?? 0;
            $this->line("  Sequence {$table}.id di-reset: id baru berikutnya = " . ($max + 1) . '.');
        }

        return $ok;
    }

    /**
     * Bandingkan nilai sumber (SQLite) vs tujuan (PostgreSQL) dengan toleransi perbedaan
     * representasi: JSON dibandingkan setelah decode, angka/teks dibandingkan sebagai string.
     */
    private function sameValue(string $table, string $col, mixed $src, mixed $dst): bool
    {
        if ($src === null || $dst === null) {
            return $src === $dst;
        }
        if (in_array($col, self::JSON_COLUMNS[$table] ?? [], true)) {
            return json_decode((string) $src, true) == json_decode((string) $dst, true);
        }
        return (string) $src === (string) $dst;
    }
}
