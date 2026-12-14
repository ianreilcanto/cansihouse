<?php

namespace App\Http\Controllers;

use App\Services\DocumentNumbers;
use App\Services\MasterDataAudit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DocumentNumberingController extends Controller
{
    public function show(DocumentNumbers $numbers): JsonResponse
    {
        return response()->json(['data' => $numbers->settings()])->header('Cache-Control', 'no-store');
    }

    public function update(Request $request, DocumentNumbers $numbers, MasterDataAudit $audit): JsonResponse
    {
        $prefix = ['required', 'string', 'max:12', 'regex:/^[A-Za-z0-9]+(-[A-Za-z0-9]+)*$/'];
        $data = $request->validate([
            'bill_prefix' => $prefix,
            'receipt_prefix' => $prefix,
            'number_digits' => ['required', 'integer', 'between:3,10'],
        ]);
        $data['bill_prefix'] = strtoupper($data['bill_prefix']);
        $data['receipt_prefix'] = strtoupper($data['receipt_prefix']);
        $after = DB::transaction(function () use ($request, $data, $numbers, $audit) {
            $row = DB::table('document_numbering_settings')->orderBy('id')->lockForUpdate()->first();
            $before = $numbers->settings();
            if ($row) {
                DB::table('document_numbering_settings')->where('id', $row->id)->update($data + ['updated_at' => now()]);
            } else {
                DB::table('document_numbering_settings')->insert($data + ['created_at' => now(), 'updated_at' => now()]);
            }
            $audit->record($request->user(), 'document_numbering.updated', 'document_numbering_settings', $row->id ?? 1, $before, $data);
            return $numbers->settings();
        });
        return response()->json(['data' => $after])->header('Cache-Control', 'no-store');
    }
}
