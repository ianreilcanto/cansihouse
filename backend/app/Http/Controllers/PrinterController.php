<?php

namespace App\Http\Controllers;

use App\Contracts\PrinterTransport;
use App\Services\EscPosDocumentFormatter;
use App\Services\MasterDataAudit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Throwable;

class PrinterController extends Controller
{
    public function index(): JsonResponse
    {
        $printers = DB::table('printers')->orderBy('station')->get()->map(fn ($row) => $this->visible($row));

        return response()->json(['data' => $printers])->header('Cache-Control', 'no-store');
    }

    public function update(Request $request, string $station, MasterDataAudit $audit): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100', 'regex:/\S/'],
            'connection_type' => ['required', Rule::in(['network', 'usb', 'bluetooth', 'other'])],
            'is_enabled' => ['required', 'boolean'],
            'bluetooth_mac' => ['required_if:connection_type,bluetooth', 'nullable', 'string', 'regex:/^[0-9A-Fa-f]{2}(?::[0-9A-Fa-f]{2}){5}$/'],
            'com_port' => ['required_if:connection_type,bluetooth', 'nullable', 'string', 'regex:/^COM(?:[1-9]|[1-9][0-9])$/i'],
            'protocol' => ['required_if:connection_type,bluetooth', 'nullable', Rule::in(['esc_pos'])],
            'paper_width' => ['required_if:connection_type,bluetooth', 'nullable', Rule::in([58])],
            'configuration' => ['prohibited'],
            'encrypted_secret' => ['prohibited'],
        ]);
        $printer = DB::transaction(function () use ($request, $station, $data, $audit) {
            $settings = DB::table('restaurant_settings')->lockForUpdate()->first();
            abort_unless($settings, 503, 'Restaurant settings are not configured.');
            $old = DB::table('printers')->where('station', $station)->lockForUpdate()->first();
            $before = $old ? $this->visible($old) : null;
            $config = $old ? $this->config($old) : [];
            $config['name'] = $data['name'];
            if ($data['connection_type'] === 'bluetooth') {
                $config['bluetooth_mac'] = $data['bluetooth_mac'];
                $config['com_port'] = strtoupper($data['com_port']);
                $config['protocol'] = $data['protocol'];
                $config['paper_width'] = (int) $data['paper_width'];
            }
            $values = ['connection_type' => $data['connection_type'], 'is_enabled' => $data['is_enabled'],
                'configuration' => json_encode((object) $config, JSON_THROW_ON_ERROR), 'updated_at' => now()];
            if ($old) {
                DB::table('printers')->where('id', $old->id)->update($values);
                $id = $old->id;
            } else {
                $id = DB::table('printers')->insertGetId($values + ['station' => $station, 'created_at' => now()]);
            }
            $after = $this->visible(DB::table('printers')->where('id', $id)->first());
            $audit->record($request->user(), $old ? 'printer.updated' : 'printer.created', 'printer', $id, $before, $after);

            return $after;
        });

        return response()->json(['data' => $printer])->header('Cache-Control', 'no-store');
    }

    public function test(
        Request $request,
        string $station,
        PrinterTransport $transport,
        EscPosDocumentFormatter $formatter,
        MasterDataAudit $audit,
    ): JsonResponse {
        $printer = DB::table('printers')->where('station', $station)->first();
        abort_unless($printer, 404);
        abort_unless($printer->connection_type === 'bluetooth', 409, 'A Bluetooth Classic SPP printer is required.');

        $config = $this->config($printer);
        $port = $config['com_port'] ?? null;
        $protocol = $config['protocol'] ?? null;
        $paperWidth = $config['paper_width'] ?? null;
        $name = $config['name'] ?? null;
        abort_unless(is_string($port) && preg_match('/^COM(?:[1-9]|[1-9][0-9])$/i', $port),
            409, 'The printer COM port is not configured.');
        abort_unless($protocol === 'esc_pos' && (int) $paperWidth === 58,
            409, 'The printer protocol or paper width is not configured.');
        abort_unless(is_string($name) && trim($name) !== '', 409, 'The printer name is not configured.');

        $before = $this->visible($printer);
        try {
            $transport->write($port, $formatter->formatDiagnostic($station, $name));
            $status = 'submitted';
        } catch (Throwable $exception) {
            Log::error('Printer diagnostic test failed.', [
                'station' => $station,
                'printer_id' => $printer->id,
                'exception' => $exception::class,
                'message' => $exception->getMessage(),
            ]);
            DB::table('printers')->where('id', $printer->id)->update([
                'diagnostic_status' => 'failed',
                'updated_at' => now(),
            ]);
            $after = $this->visible(DB::table('printers')->where('id', $printer->id)->first());
            $audit->record($request->user(), 'printer.tested', 'printer', $printer->id, $before, $after);

            return response()->json([
                'message' => 'The printer test document could not be submitted. Check the printer, COM port, and Windows Bluetooth connection.',
            ], 503);
        }

        DB::table('printers')->where('id', $printer->id)->update([
            'diagnostic_status' => $status,
            'updated_at' => now(),
        ]);
        $after = $this->visible(DB::table('printers')->where('id', $printer->id)->first());
        $audit->record($request->user(), 'printer.tested', 'printer', $printer->id, $before, $after);

        return response()->json([
            'message' => 'Test document submitted to '.$port.'. Check Printer001 for physical output.',
            'data' => ['diagnostic_status' => $status, 'com_port' => $port],
        ]);
    }

    private function config(object $printer): array
    {
        if ($printer->configuration === null) {
            return [];
        }
        $config = json_decode($printer->configuration, true, 512, JSON_THROW_ON_ERROR);
        abort_unless(is_array($config) && (! isset($config['name']) || is_string($config['name'])),
            409, 'Printer configuration needs administrative attention.');

        return $config;
    }

    private function visible(object $printer): array
    {
        $config = $this->config($printer);

        return ['id' => $printer->id, 'station' => $printer->station, 'name' => $config['name'] ?? null,
            'connection_type' => $printer->connection_type, 'is_enabled' => (bool) $printer->is_enabled,
            'diagnostic_status' => $printer->diagnostic_status,
            'bluetooth_mac' => $config['bluetooth_mac'] ?? null,
            'com_port' => $config['com_port'] ?? null,
            'protocol' => $config['protocol'] ?? null,
            'paper_width' => $config['paper_width'] ?? null];
    }
}
