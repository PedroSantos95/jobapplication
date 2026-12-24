<?php

namespace App\Http\Controllers\Settings;

use App\Actions\ExportPersonalData;
use App\Http\Controllers\Controller;
use App\Models\DataExport;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The person's own data: a copy to take away, and the way to delete it all.
 */
class DataExportController extends Controller
{
    public function show(): Response
    {
        Gate::authorize('viewAny', DataExport::class);

        $export = DataExport::query()->first();

        return Inertia::render('settings/Data', [
            'export' => $export === null || $export->state() === 'expired' ? null : [
                ...$export->only(['id', 'size', 'created_at', 'expires_at']),
                'state' => $export->state(),
            ],
            'keep_days' => config('data_export.keep_days'),
        ]);
    }

    public function store(ExportPersonalData $export): RedirectResponse
    {
        Gate::authorize('create', DataExport::class);
        $export->request();

        return to_route('data-exports.show');
    }

    public function download(DataExport $export): StreamedResponse
    {
        Gate::authorize('view', $export);
        // Also when the schedule is late to delete it.
        abort_unless($export->state() === 'ready' && $export->file_path !== null && DataExport::disk()->exists($export->file_path), 404);

        return DataExport::disk()->download($export->file_path, 'dados-'.$export->ready_at?->tz('Europe/Lisbon')->toDateString().'.zip', [
            'Content-Type' => 'application/zip',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
