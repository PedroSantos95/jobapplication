<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;

/**
 * That a person says a job is not the same as the others in its group. They
 * see it alone from then on, whatever the imports find.
 *
 * @property int $id
 * @property int $job_posting_id
 */
#[Fillable(['job_posting_id'])]
class JobSeparation extends UserOwnedModel
{
    public $timestamps = false;
}
