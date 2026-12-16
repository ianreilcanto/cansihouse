<?php

namespace App\Services;

use App\Contracts\PrinterTransport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class PrintDispatchService
{
    public function __construct(
        private PrinterTransport $transport,
        private EscPosDocumentFormatter $formatter,
    ) {}

    public function printDispatch(int $dispatchId): void
    {
        try {
            $dispatch = DB::table('print_dispatches')->where('id', $dispatchId)->first();
            if (! $dispatch || $dispatch->state !== 'queued') {
                return;
            }

            $printer = $dispatch->printer_id
                ? DB::table('printers')->where('id', $dispatch->printer_id)->first()
                : null;
            if (! $printer || ! (bool) $printer->is_enabled) {
                $this->fail($dispatchId, 'The station printer is not configured or enabled.');

                return;
            }
            if ($printer->connection_type !== 'bluetooth') {
                $this->fail($dispatchId, 'Only Bluetooth Classic SPP printers are supported.');

                return;
            }

            $config = json_decode($printer->configuration ?? '{}', true, 512, JSON_THROW_ON_ERROR);
            $bluetoothMode = $config['bluetooth_mode'] ?? 'classic_spp';
            if ($bluetoothMode === 'ble_gatt') {
                return;
            }
            if ($bluetoothMode !== 'classic_spp') {
                $this->fail($dispatchId, 'The Bluetooth printer mode is unsupported.');

                return;
            }
            $port = $config['com_port'] ?? null;
            $protocol = $config['protocol'] ?? null;
            $paperWidth = $config['paper_width'] ?? null;
            if (! is_string($port) || ! preg_match('/^COM(?:[1-9]|[1-9][0-9])$/i', $port)) {
                $this->fail($dispatchId, 'The printer COM port is invalid.');

                return;
            }

            if ($protocol !== 'esc_pos' || (int) $paperWidth !== 58) {
                $this->fail($dispatchId, 'The printer protocol or paper width is unsupported.');

                return;
            }

            $snapshot = json_decode($dispatch->payload_snapshot, true, 512, JSON_THROW_ON_ERROR);
            $document = $dispatch->ticket_id
                ? $this->formatter->formatTicket($snapshot)
                : $this->formatter->formatReceipt($snapshot);

            if (! $this->markSubmitted($dispatchId, $printer->id, $port)) {
                return;
            }
            $this->transport->write($port, $document);
        } catch (Throwable $exception) {
            Log::error('Automatic print dispatch failed.', [
                'dispatch_id' => $dispatchId,
                'exception' => $exception::class,
                'message' => $exception->getMessage(),
            ]);
            $this->fail($dispatchId, 'The printer document could not be submitted.');
        }
    }

    public function claimBrowserDispatch(int $dispatchId): bool
    {
        $dispatch = DB::table('print_dispatches')->where('id', $dispatchId)->first();
        if (! $dispatch || $dispatch->state !== 'queued') {
            return false;
        }
        $printer = $dispatch->printer_id
            ? DB::table('printers')->where('id', $dispatch->printer_id)->first()
            : null;
        if (! $printer || ! (bool) $printer->is_enabled || $printer->connection_type !== 'bluetooth') {
            return false;
        }
        $config = json_decode($printer->configuration ?? '{}', true, 512, JSON_THROW_ON_ERROR);
        if (($config['bluetooth_mode'] ?? null) !== 'ble_gatt') {
            return false;
        }

        return DB::transaction(function () use ($dispatchId, $printer, $config) {
            $now = now();
            $updated = DB::table('print_dispatches')->where('id', $dispatchId)
                ->where('state', 'queued')->update([
                    'state' => 'submitted',
                    'submitted_at' => $now,
                    'updated_at' => $now,
                ]);
            if ($updated !== 1) {
                return false;
            }
            DB::table('print_dispatch_events')->insert([
                'dispatch_id' => $dispatchId,
                'event' => 'submitted',
                'occurred_at' => $now,
                'details' => json_encode([
                    'printer_id' => $printer->id,
                    'connection_type' => 'bluetooth',
                    'bluetooth_mode' => 'ble_gatt',
                    'device_id' => $config['bluetooth_device_id'] ?? null,
                    'service_uuid' => $config['gatt_service_uuid'] ?? null,
                    'characteristic_uuid' => $config['gatt_characteristic_uuid'] ?? null,
                ], JSON_THROW_ON_ERROR),
            ]);

            return true;
        });
    }

    public function markBrowserFailed(int $dispatchId, string $error): void
    {
        $this->fail($dispatchId, $error);
    }

    private function markSubmitted(int $dispatchId, int $printerId, string $port): bool
    {
        return DB::transaction(function () use ($dispatchId, $printerId, $port) {
            $now = now();
            $updated = DB::table('print_dispatches')->where('id', $dispatchId)
                ->where('state', 'queued')->update([
                    'state' => 'submitted',
                    'submitted_at' => $now,
                    'updated_at' => $now,
                ]);
            if ($updated !== 1) {
                return false;
            }
            DB::table('print_dispatch_events')->insert([
                'dispatch_id' => $dispatchId,
                'event' => 'submitted',
                'occurred_at' => $now,
                'details' => json_encode([
                    'printer_id' => $printerId,
                    'connection_type' => 'bluetooth',
                    'com_port' => $port,
                    'protocol' => 'esc_pos',
                    'paper_width' => 58,
                ], JSON_THROW_ON_ERROR),
            ]);

            return true;
        });
    }

    private function fail(int $dispatchId, string $error): void
    {
        DB::transaction(function () use ($dispatchId, $error) {
            $now = now();
            $updated = DB::table('print_dispatches')->where('id', $dispatchId)
                ->whereIn('state', ['queued', 'submitted'])->update([
                    'state' => 'failed',
                    'failed_at' => $now,
                    'error' => $error,
                    'updated_at' => $now,
                ]);
            if ($updated === 1) {
                DB::table('print_dispatch_events')->insert([
                    'dispatch_id' => $dispatchId,
                    'event' => 'failed',
                    'occurred_at' => $now,
                    'details' => json_encode(['error' => $error], JSON_THROW_ON_ERROR),
                ]);
            }
        });
    }
}
