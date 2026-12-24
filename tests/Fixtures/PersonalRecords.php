<?php

namespace Tests\Fixtures;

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
use App\Models\JobFeed;
use App\Models\JobPosting;
use App\Models\JobSeparation;
use App\Models\LinkedInAccount;
use App\Models\LinkedInSearch;
use App\Models\LinkedInSubmission;
use App\Models\SavedAnswer;
use App\Models\SavedJobSearch;
use App\Models\User;
use App\Support\CurrentUser;
use Illuminate\Support\Facades\DB;

/**
 * A synthetic account with a record of every kind. Its mark is in every text,
 * and every secret starts with `segredo-`, so both are easy to look for.
 */
class PersonalRecords
{
    /** Two shared jobs of a company, which are the same for everybody. */
    public static function sharedJobs(): JobFeed
    {
        $feed = JobFeed::query()->forceCreate(['source' => 'greenhouse', 'board' => 'partilhada', 'board_key' => 'partilhada', 'name' => 'Empresa Partilhada']);

        foreach ([1, 2] as $number) {
            $jobs[] = JobPosting::query()->forceCreate([
                'source' => $number === 1 ? 'greenhouse' : 'lever', 'external_id' => (string) $number, 'job_feed_id' => $feed->id,
                'title' => "Vaga partilhada {$number}", 'company' => 'Empresa Partilhada', 'description' => 'Para todos.',
            ]);
        }

        DB::table('job_postings')->update(['group_id' => $jobs[0]->id]);

        return $feed;
    }

    public static function fill(User $user, JobFeed $feed, string $mark): void
    {
        $user->forceFill([
            'google_id' => "segredo-google-{$mark}", 'remember_token' => "segredo-lembrar-{$mark}",
            'two_factor_secret' => "segredo-2fa-{$mark}", 'two_factor_recovery_codes' => "segredo-codigos-{$mark}", 'two_factor_confirmed_at' => now(),
            'ai_provider' => 'claude', 'follow_up_days' => 9,
        ])->save();

        app(CurrentUser::class)->run($user, fn () => self::records($user, $feed, $mark));

        DB::table('passkeys')->insert(['user_id' => $user->id, 'name' => "Chave {$mark}", 'credential_id' => "segredo-id-{$mark}", 'credential' => json_encode(['key' => "segredo-chave-{$mark}"])]);
        DB::table('sessions')->insert(['id' => "segredo-sessao-{$mark}", 'user_id' => $user->id, 'ip_address' => '192.0.2.1', 'user_agent' => "Navegador {$mark}", 'payload' => "segredo-conteudo-{$mark}", 'last_activity' => now()->timestamp]);
        DB::table('password_reset_tokens')->insert(['email' => $user->email, 'token' => "segredo-repor-{$mark}", 'created_at' => now()]);
        DB::table('app_setting_changes')->insert(['key' => 'linkedin', 'value' => 'true', 'changed_by' => $user->id, 'created_at' => now()]);
    }

    private static function records(User $user, JobFeed $feed, string $mark): void
    {
        $shared = JobPosting::shared()->orderBy('id')->firstOrFail();

        $helper = Helper::query()->forceCreate(['name' => "Computador {$mark}", 'token_hash' => "segredo-token-{$mark}", 'version' => '0.4.0', 'last_seen_at' => now()]);
        HelperLinkCode::query()->forceCreate(['code_hash' => "segredo-codigo-{$mark}", 'expires_at' => now()->addMinutes(10)]);
        AiPause::query()->forceCreate(['ai_provider' => 'claude', 'resumes_at' => now()->addHour(), 'is_guess' => true]);
        $task = HelperTask::query()->forceCreate([
            'type' => 'ai_check', 'version' => 1, 'capability' => 'ai', 'executor' => 'helper', 'state' => 'succeeded', 'max_attempts' => 3, 'attempts' => 1,
            'input' => ['prompt' => "Pedido {$mark}"], 'result' => ['text' => "Resposta {$mark}"], 'helper_id' => $helper->id, 'ai_provider' => 'claude',
        ]);

        $profile = CareerProfile::current();
        $fact = CareerFact::query()->forceCreate(['career_profile_id' => $profile->id, 'kind' => 'experience', 'position' => 1, 'confirmed_at' => now(), 'data' => [
            'role' => "Função {$mark}", 'role_en' => "Role {$mark}", 'employer' => 'Empresa Um', 'location' => null, 'start' => '2021-03', 'end' => null,
        ]]);
        CareerFact::query()->forceCreate(['career_profile_id' => $profile->id, 'parent_id' => $fact->id, 'kind' => 'achievement', 'position' => 2, 'data' => ['text' => "Resultado {$mark}"]]);
        $path = CareerImport::folder($user->id)."/{$mark}.pdf";
        CareerImport::disk()->put($path, "%PDF cv {$mark}");
        $import = CareerImport::query()->forceCreate(['helper_task_id' => $task->id, 'file_path' => $path, 'file_name' => "CV {$mark}.pdf", 'read_at' => now()]);
        CareerProposal::query()->forceCreate(['career_import_id' => $import->id, 'parent_fact_id' => $fact->id, 'kind' => 'skill', 'data' => ['name' => "Competência {$mark}"], 'quote' => 'PHP', 'position' => 1]);

        $job = JobPosting::query()->forceCreate(['source' => 'link', 'title' => "Vaga {$mark}", 'company' => 'Empresa Nova', 'url' => "https://empresa.example/{$mark}", 'description' => "Descrição {$mark}"]);
        JobArchive::query()->forceCreate(['job_posting_id' => $shared->id, 'archived_at' => now()]);
        JobSeparation::query()->forceCreate(['job_posting_id' => $job->id]);
        SavedJobSearch::query()->forceCreate(['name' => "Pesquisa {$mark}", 'filters' => ['q' => $mark], 'last_seen_job_id' => $shared->id]);
        FollowedCompany::query()->forceCreate(['job_feed_id' => $feed->id]);
        FitAssessment::query()->forceCreate([
            'job_posting_id' => $shared->id, 'helper_task_id' => $task->id, 'profile_version' => 'v', 'advert_hash' => 'h', 'prompt_version' => 1,
            'rules' => [], 'assessed_at' => now(), 'score' => 80, 'recommendation' => 'apply', 'result' => ['summary' => "Avaliação {$mark}"], 'facts' => [],
        ]);

        $application = Application::query()->forceCreate([
            'job_posting_id' => $shared->id, 'helper_task_id' => $task->id, 'state' => 'sent', 'language' => 'pt',
            'job_title' => "Candidatura {$mark}", 'job_company' => 'Empresa Partilhada', 'job_description' => 'Para todos.',
        ]);
        $draft = ApplicationDraft::query()->forceCreate([
            'application_id' => $application->id, 'version' => 1, 'language' => 'pt', 'content' => ['email' => ['subject' => "Assunto {$mark}"]], 'facts' => [], 'prompt_version' => 1,
        ]);
        ApplicationApproval::query()->forceCreate(['application_id' => $application->id, 'application_draft_id' => $draft->id, 'content_hash' => 'h', 'approved_at' => now()]);
        $file = ApplicationFile::query()->forceCreate([
            'application_draft_id' => $draft->id, 'document' => 'cv', 'content_hash' => 'h', 'template' => '1', 'name' => "Currículo {$mark}.pdf", 'body' => base64_encode("%PDF final {$mark}"), 'created_at' => now(),
        ]);
        $event = ApplicationEvent::query()->forceCreate([
            'application_id' => $application->id, 'kind' => 'change', 'from_state' => 'approved', 'to_state' => 'sent', 'source' => 'user', 'sent_via' => 'email', 'note' => "Nota {$mark}", 'occurred_at' => now(), 'recorded_at' => now(),
        ]);
        ApplicationEvent::query()->forceCreate(['application_id' => $application->id, 'kind' => 'undo', 'to_state' => 'approved', 'source' => 'user', 'corrects_id' => $event->id, 'occurred_at' => now(), 'recorded_at' => now()]);
        ApplicationEmail::query()->forceCreate([
            'application_id' => $application->id, 'application_draft_id' => $draft->id, 'recipient' => "{$mark}@empresa.example", 'files' => ['cv'], 'outcome' => 'sent', 'gmail_message_id' => "mensagem-{$mark}", 'started_at' => now(), 'finished_at' => now(),
        ]);
        ApplicationReminder::query()->forceCreate(['application_id' => $application->id, 'event_id' => $event->id, 'kind' => 'own', 'remind_on' => '2027-02-01', 'note' => "Lembrete {$mark}"]);
        $batch = ApplicationBatch::query()->forceCreate(['request_key' => "pedido-{$mark}"]);
        ApplicationBatchItem::query()->forceCreate(['application_batch_id' => $batch->id, 'application_id' => $application->id, 'job_posting_id' => $shared->id, 'job_title' => "Em conjunto {$mark}", 'job_company' => 'Empresa Partilhada']);
        FormFill::query()->forceCreate(['application_id' => $application->id, 'application_draft_id' => $draft->id, 'helper_task_id' => $task->id, 'result' => ['outcome' => "Preenchido {$mark}"]]);
        SavedAnswer::query()->forceCreate(['question_key' => "chave-{$mark}", 'kind' => 'text', 'question' => "Pergunta {$mark}", 'values' => ["Resposta guardada {$mark}"]]);

        GmailConnection::query()->forceCreate(['refresh_token' => "segredo-refresh-{$mark}", 'access_token' => "segredo-access-{$mark}", 'access_expires_at' => now()->addHour(), 'connected_at' => now()]);
        LinkedInAccount::query()->forceCreate(['connected_helper_id' => $helper->id, 'checked_at' => now(), 'searches_per_day' => 7]);
        LinkedInSearch::query()->forceCreate(['keywords' => "Procura {$mark}", 'helper_task_id' => $task->id, 'outcomes' => []]);
        LinkedInSubmission::query()->forceCreate([
            'application_id' => $application->id, 'application_file_id' => $file->id, 'helper_task_id' => $task->id, 'outcome' => 'sent',
            'questions' => [], 'answers' => [['answer' => "Resposta enviada {$mark}"]], 'form' => [], 'confirmed_hash' => 'h', 'submitted_at' => now(),
        ]);

        $path = DataExport::folder($user->id)."/{$mark}.zip";
        DataExport::disk()->put($path, "zip {$mark}");
        DataExport::query()->forceCreate(['file_path' => $path, 'size' => 9, 'attempts' => 1, 'ready_at' => now(), 'expires_at' => now()->addDays(7)]);
    }
}
