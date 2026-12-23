<?php

namespace App\Http\Controllers;

use App\Actions\ApplicationFiles;
use App\Enums\ApplicationDocument;
use App\Models\Application;
use App\Support\DocumentPdf;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\HeaderUtils;

class ApplicationFileController extends Controller
{
    /**
     * The CV or the letter of one version. The stored file if that version was
     * approved. Otherwise a preview, made now and kept nowhere.
     */
    public function show(Request $request, Application $application, int $version, ApplicationDocument $document, ApplicationFiles $files): Response
    {
        Gate::authorize('view', $application);

        $draft = $application->drafts()->where('version', $version)->firstOrFail();
        $draft->setRelation('application', $application);
        $file = $files->stored($draft, $document);
        $disposition = $request->boolean('download') ? HeaderUtils::DISPOSITION_ATTACHMENT : HeaderUtils::DISPOSITION_INLINE;

        return response($file?->contents() ?? DocumentPdf::render($draft, $document), headers: [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition($disposition, $file->name ?? DocumentPdf::fileName($draft, $document)),
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
