<?php

namespace App\Http\Controllers;

use App\Services\EscPosDocumentFormatter;
use App\Services\PrintDispatchService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class BrowserPrintingController extends Controller
{
    public function pending(Request $request, EscPosDocumentFormatter $formatter): JsonResponse
    {
        $dispatches = DB::table('print_dispatches')
            ->join('printers', 'printers.id', '=', 'print_dispatches.printer_id')
            ->where('print_dispatches.state', 'queued')
            ->where('printers.connection_type', 'bluetooth')
            ->where('printers.is_enabled', true)
            ->select('print_dispatches.*', 'printers.configuration')
            ->orderBy('print_dispatches.id')
            ->get();

        $data = [];
        foreach ($dispatches as $dispatch) {
            $config = json_decode($dispatch->configuration ?? '{}', true, 512, JSON_THROW_ON_ERROR);
            if (($config['bluetooth_mode'] ?? null) !== 'ble_gatt') {
                continue;
            }
            if (! $this->canUseStation($request, $dispatch->station)) {
                continue;
            }
            $snapshot = json_decode($dispatch->payload_snapshot, true, 512, JSON_THROW_ON_ERROR);
            $document = $dispatch->ticket_id
                ? $formatter->formatTicket($snapshot)
                : $formatter->formatReceipt($snapshot);
            $data[] = [
                'id' => $dispatch->id,
                'station' => $dispatch->station,
                'document_base64' => base64_encode($document),
                'printer' => [
                    'device_id' => $config['bluetooth_device_id'] ?? null,
                    'device_name' => $config['bluetooth_device_name'] ?? null,
                    'service_uuid' => $config['gatt_service_uuid'] ?? null,
                    'characteristic_uuid' => $config['gatt_characteristic_uuid'] ?? null,
                ],
            ];
        }

        return response()->json(['data' => $data])->header('Cache-Control', 'no-store');
    }

    public function claim(Request $request, int $dispatch, PrintDispatchService $printer): JsonResponse
    {
        $station = DB::table('print_dispatches')->where('id', $dispatch)->value('station');
        abort_unless($station, 404);
        abort_unless($this->canUseStation($request, $station), 403);
        abort_unless($printer->claimBrowserDispatch($dispatch), 409, 'The print dispatch is no longer queued.');

        return response()->json(['message' => 'Print dispatch claimed.']);
    }

    public function failed(Request $request, int $dispatch, PrintDispatchService $printer): JsonResponse
    {
        $data = $request->validate([
            'error' => ['required', 'string', 'max:1000', 'regex:/\S/'],
        ]);
        $row = DB::table('print_dispatches')->where('id', $dispatch)->first();
        abort_unless($row, 404);
        abort_unless($this->canUseStation($request, $row->station), 403);
        abort_unless(in_array($row->state, ['queued', 'submitted'], true), 409, 'The print dispatch cannot be failed.');
        $printer->markBrowserFailed($dispatch, $data['error']);

        return response()->json(['message' => 'Print dispatch marked failed.']);
    }

    private function canUseStation(Request $request, string $station): bool
    {
        if ($request->user()->can('manage-printers')) {
            return true;
        }
        if ($station === 'cashier') {
            return $request->user()->can('process-cash');
        }

        return in_array($station, ['kitchen', 'bar', 'grilling'], true)
            && $request->user()->can('station-'.$station);
    }
}
