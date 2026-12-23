<?php

namespace App\Actions;

use App\Enums\ApplicationDocument;
use App\Models\ApplicationDraft;
use App\Models\ApplicationFile;
use App\Support\DocumentPdf;

/**
 * The only place that creates and finds the files of an approved version.
 *
 * Whatever sends an application gives the version it got from
 * ApplicationApprovals::approvedDraft() to forApproved(), and sends exactly
 * those files.
 */
class ApplicationFiles
{
    /**
     * The files of an approved version. ApplicationApprovals makes them. One
     * approved before there were files gets them the first time.
     *
     * @return array{cv: ApplicationFile, letter: ApplicationFile}
     */
    public function forApproved(ApplicationDraft $draft): array
    {
        return [
            'cv' => $this->keep($draft, ApplicationDocument::Cv),
            'letter' => $this->keep($draft, ApplicationDocument::Letter),
        ];
    }

    /**
     * The stored file for the content as it is now, or null.
     */
    public function stored(ApplicationDraft $draft, ApplicationDocument $document): ?ApplicationFile
    {
        return ApplicationFile::query()->where($this->key($draft, $document))->first();
    }

    private function keep(ApplicationDraft $draft, ApplicationDocument $document): ApplicationFile
    {
        return $this->stored($draft, $document) ?? ApplicationFile::query()->createOrFirst($this->key($draft, $document), [
            'template' => DocumentPdf::TEMPLATE,
            'name' => DocumentPdf::fileName($draft, $document),
            'body' => base64_encode(DocumentPdf::render($draft, $document)),
            'created_at' => now(),
        ]);
    }

    /**
     * @return array{application_draft_id: int, document: ApplicationDocument, content_hash: string}
     */
    private function key(ApplicationDraft $draft, ApplicationDocument $document): array
    {
        return ['application_draft_id' => $draft->id, 'document' => $document, 'content_hash' => $draft->contentHash()];
    }
}
