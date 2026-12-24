<?php

namespace App\Support;

use App\Enums\PersonalDataGroup;
use App\Models\AiPause;
use App\Models\Application;
use App\Models\ApplicationApproval;
use App\Models\ApplicationBatch;
use App\Models\ApplicationBatchItem;
use App\Models\ApplicationDraft;
use App\Models\ApplicationEmail;
use App\Models\ApplicationEvent;
use App\Models\ApplicationFile;
use App\Models\ApplicationReminder;
use App\Models\CareerFact;
use App\Models\CareerImport;
use App\Models\CareerProfile;
use App\Models\CareerProposal;
use App\Models\DataExport;
use App\Models\FitAssessment;
use App\Models\FollowedCompany;
use App\Models\FormFill;
use App\Models\GmailConnection;
use App\Models\Helper;
use App\Models\HelperLinkCode;
use App\Models\HelperTask;
use App\Models\JobArchive;
use App\Models\JobPosting;
use App\Models\JobSeparation;
use App\Models\LinkedInAccount;
use App\Models\LinkedInSearch;
use App\Models\LinkedInSubmission;
use App\Models\SavedAnswer;
use App\Models\SavedJobSearch;
use App\Models\UserOwnedModel;

/**
 * The one list of everything the app keeps about a person. ExportPersonalData
 * and DeleteAccount work from it, and the page about deleting the account
 * shows its groups. PersonalDataTest fails when a table, a column with a
 * secret or a place with files is missing here.
 */
final class PersonalData
{
    /**
     * The records of a person, with the columns that the export leaves out:
     * secrets, their hashes and what the app works out for itself.
     *
     * @var array<class-string<UserOwnedModel>, array{PersonalDataGroup, list<string>}>
     */
    public const array RECORDS = [
        CareerProfile::class => [PersonalDataGroup::Profile, []],
        CareerFact::class => [PersonalDataGroup::Profile, []],
        CareerImport::class => [PersonalDataGroup::Profile, ['file_path']],
        CareerProposal::class => [PersonalDataGroup::Profile, []],
        JobPosting::class => [PersonalDataGroup::Jobs, self::DERIVED_FROM_JOB],
        JobArchive::class => [PersonalDataGroup::Jobs, []],
        JobSeparation::class => [PersonalDataGroup::Jobs, []],
        SavedJobSearch::class => [PersonalDataGroup::Jobs, []],
        FollowedCompany::class => [PersonalDataGroup::Jobs, []],
        FitAssessment::class => [PersonalDataGroup::Jobs, ['profile_version', 'advert_hash']],
        Application::class => [PersonalDataGroup::Applications, []],
        ApplicationDraft::class => [PersonalDataGroup::Applications, []],
        ApplicationApproval::class => [PersonalDataGroup::Applications, ['content_hash']],
        ApplicationFile::class => [PersonalDataGroup::Applications, ['content_hash', 'body']],
        ApplicationEvent::class => [PersonalDataGroup::Applications, []],
        ApplicationEmail::class => [PersonalDataGroup::Applications, []],
        ApplicationReminder::class => [PersonalDataGroup::Applications, []],
        ApplicationBatch::class => [PersonalDataGroup::Applications, ['request_key']],
        ApplicationBatchItem::class => [PersonalDataGroup::Applications, []],
        FormFill::class => [PersonalDataGroup::Applications, []],
        SavedAnswer::class => [PersonalDataGroup::Answers, ['question_key']],
        GmailConnection::class => [PersonalDataGroup::Gmail, ['refresh_token', 'access_token']],
        Helper::class => [PersonalDataGroup::Helper, ['token_hash']],
        HelperLinkCode::class => [PersonalDataGroup::Helper, ['code_hash']],
        HelperTask::class => [PersonalDataGroup::Helper, []],
        AiPause::class => [PersonalDataGroup::Helper, []],
        LinkedInAccount::class => [PersonalDataGroup::LinkedIn, []],
        LinkedInSearch::class => [PersonalDataGroup::LinkedIn, []],
        LinkedInSubmission::class => [PersonalDataGroup::LinkedIn, ['confirmed_hash']],
        DataExport::class => [PersonalDataGroup::Exports, ['file_path']],
    ];

    /**
     * Tables without such a model: the column that names the person, and the
     * columns that the export leaves out.
     *
     * @var array<string, array{string, list<string>}>
     */
    public const array TABLES = [
        'passkeys' => ['user_id', ['credential_id', 'credential']],
        // The ID of a session opens the account.
        'sessions' => ['user_id', ['id', 'payload']],
        // The installation keeps these, and forgets who made them.
        'app_setting_changes' => ['changed_by', []],
    ];

    /** In `users`. It keeps no other record of a person by their email. */
    public const array ACCOUNT_LEFT_OUT = [
        'password', 'remember_token', 'google_id', 'two_factor_secret', 'two_factor_recovery_codes', 'deletion_requested_at',
    ];

    /**
     * The classes that use KeepsFile. Nothing else writes personal files.
     *
     * @var list<class-string<CareerImport>|class-string<DataExport>>
     */
    public const array FILES = [CareerImport::class, DataExport::class];

    private const array DERIVED_FROM_JOB = [
        'normalized_url', 'search_text', 'search_place', 'yearly_salary', 'match_key', 'group_id',
    ];
}
