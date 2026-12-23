<?php

namespace App\Enums;

/**
 * How an application reached the company.
 */
enum SentVia: string
{
    case Email = 'email';
    case Website = 'website';
    case LinkedIn = 'linkedin';
    case Other = 'other';
}
