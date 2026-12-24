<?php

namespace App\Enums;

/**
 * How the page about deleting the account names what it deletes. Each has the
 * texts `personal_data.<value>.title` and `personal_data.<value>.description`.
 */
enum PersonalDataGroup: string
{
    case Account = 'account';
    case Profile = 'profile';
    case Jobs = 'jobs';
    case Applications = 'applications';
    case Answers = 'answers';
    case Gmail = 'gmail';
    case Helper = 'helper';
    case LinkedIn = 'linkedin';
    case Exports = 'exports';
}
