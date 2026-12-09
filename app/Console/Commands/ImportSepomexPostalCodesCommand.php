<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\PostalCode;
use App\Services\PostalCodeLookupService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ImportSepomexPostalCodesCommand extends Command
{
    protected $signature = 'sepomex:import
        {file? : Ruta al archivo CPdescarga.txt o .zip de SEPOMEX}
        {--fresh : Vacía la tabla postal_codes antes de importar}';

    protected $description = 'Importa o actualiza el catálogo oficial de códigos postales de Correos de México (SEPOMEX).';

    public function handle(PostalCodeLookupService $lookupService): int
    {
        $inputPath = $this->argument('file') ?: storage_path('app/sepomex/CPdescarga.txt');

        if (! is_string($inputPath) || ! is_file($inputPath) || ! is_readable($inputPath)) {
            $this->error("No se encontró o no se puede leer el archivo: {$inputPath}");

            return self::FAILURE;
        }

        $startedAt = microtime(true);
        $isFresh = (bool) $this->option('fresh');
        $tmpExtractedFile = null;

        try {
            $txtPath = $inputPath;

            if (str_ends_with(strtolower($inputPath), '.zip')) {
                $txtPath = $this->extractFirstTxtFromZip($inputPath);
                $tmpExtractedFile = $txtPath;
            }

            $handle = fopen($txtPath, 'rb');
            if ($handle === false) {
                $this->error("No fue posible abrir el archivo de datos: {$txtPath}");

                return self::FAILURE;
            }

            DB::disableQueryLog();

            if ($isFresh) {
                $this->warn('Vaciando tabla postal_codes (--fresh)...');
                PostalCode::query()->truncate();
            }

            $batch = [];
            $totalImported = 0;
            $now = now()->toDateTimeString();

            while (($rawLine = fgets($handle)) !== false) {
                $line = $this->normalizeLineEncoding($rawLine);
                $cols = explode('|', trim($line, "\r\n"));

                if (count($cols) < 13) {
                    continue;
                }

                $postalCode = trim($cols[0]);
                if (! preg_match('/^\d{5}$/', $postalCode)) {
                    continue;
                }

                $neighborhood = trim($cols[1]);
                if ($neighborhood === '') {
                    continue;
                }

                $settlementType = trim($cols[2]) ?: null;
                $municipality = trim($cols[3]);
                $fallbackStateName = trim($cols[4]);
                $city = trim($cols[5]) ?: null;
                $sepomexStateId = str_pad(trim($cols[7]), 2, '0', STR_PAD_LEFT);
                $settlementId = trim($cols[12]);

                if ($settlementId === '') {
                    $settlementId = substr(md5("{$postalCode}|{$neighborhood}"), 0, 10);
                }

                $zone = isset($cols[13]) ? (trim($cols[13]) ?: null) : null;
                $resolvedState = PostalCodeLookupService::resolveState($sepomexStateId, $fallbackStateName);

                $dedupKey = "{$postalCode}|{$settlementId}";
                $batch[$dedupKey] = [
                    'postal_code' => $postalCode,
                    'sepomex_settlement_id' => substr($settlementId, 0, 10),
                    'neighborhood' => mb_substr($neighborhood, 0, 150),
                    'settlement_type' => $settlementType !== null ? mb_substr($settlementType, 0, 60) : null,
                    'municipality' => mb_substr($municipality !== '' ? $municipality : ($city ?? ''), 0, 120),
                    'city' => $city !== null ? mb_substr($city, 0, 120) : null,
                    'state_code' => $resolvedState['code'],
                    'state_name' => $resolvedState['name'],
                    'sepomex_state_id' => substr($sepomexStateId, 0, 2),
                    'zone' => $zone !== null ? mb_substr($zone, 0, 30) : null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];

                if (count($batch) >= 1000) {
                    $totalImported += $this->flushBatch($batch, $isFresh);
                    $batch = [];
                }
            }

            fclose($handle);

            if ($batch !== []) {
                $totalImported += $this->flushBatch($batch, $isFresh);
            }

            $lookupService->invalidateCache();

            $distinctCount = PostalCode::query()->distinct('postal_code')->count('postal_code');
            $elapsed = round(microtime(true) - $startedAt, 2);

            $this->info("Importación SEPOMEX completada en {$elapsed}s: {$totalImported} asentamientos procesados ({$distinctCount} códigos postales distintos en BD).");

            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error('Error durante la importación SEPOMEX: '.$e->getMessage());

            return self::FAILURE;
        } finally {
            if ($tmpExtractedFile !== null && is_file($tmpExtractedFile)) {
                @unlink($tmpExtractedFile);
            }
        }
    }

    private function extractFirstTxtFromZip(string $zipPath): string
    {
        if (! class_exists(\ZipArchive::class)) {
            throw new \RuntimeException('La extensión ZipArchive de PHP no está disponible para leer archivos .zip.');
        }

        $zip = new \ZipArchive();
        if ($zip->open($zipPath) !== true) {
            throw new \RuntimeException("No se pudo abrir el archivo ZIP: {$zipPath}");
        }

        try {
            $txtIndex = null;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = $zip->getNameIndex($i);
                if (is_string($name) && str_ends_with(strtolower($name), '.txt')) {
                    $txtIndex = $i;
                    break;
                }
            }

            if ($txtIndex === null) {
                throw new \RuntimeException('El archivo ZIP no contiene ningún archivo .txt de SEPOMEX.');
            }

            $stream = $zip->getStream($zip->getNameIndex($txtIndex));
            if ($stream === false) {
                throw new \RuntimeException('No se pudo leer el archivo .txt dentro del ZIP.');
            }

            $tmpPath = tempnam(sys_get_temp_dir(), 'sepomex_');
            if ($tmpPath === false) {
                fclose($stream);
                throw new \RuntimeException('No se pudo crear archivo temporal para extraer el catálogo.');
            }

            $out = fopen($tmpPath, 'wb');
            if ($out === false) {
                fclose($stream);
                throw new \RuntimeException('No se pudo escribir el archivo temporal extraído.');
            }

            stream_copy_to_stream($stream, $out);
            fclose($stream);
            fclose($out);

            return $tmpPath;
        } finally {
            $zip->close();
        }
    }

    private function normalizeLineEncoding(string $rawLine): string
    {
        if (str_starts_with($rawLine, "\xEF\xBB\xBF")) {
            $rawLine = substr($rawLine, 3);
        }

        if (! mb_check_encoding($rawLine, 'UTF-8')) {
            return mb_convert_encoding($rawLine, 'UTF-8', 'Windows-1252');
        }

        return $rawLine;
    }

    /**
     * @param  array<string, array<string, mixed>>  $batch
     */
    private function flushBatch(array $batch, bool $isFresh): int
    {
        $rows = array_values($batch);

        if ($isFresh) {
            DB::table('postal_codes')->insert($rows);
        } else {
            DB::table('postal_codes')->upsert(
                $rows,
                ['postal_code', 'sepomex_settlement_id'],
                [
                    'neighborhood',
                    'settlement_type',
                    'municipality',
                    'city',
                    'state_code',
                    'state_name',
                    'sepomex_state_id',
                    'zone',
                    'updated_at',
                ]
            );
        }

        return count($rows);
    }
}
