<?php

/*
 * What the app writes in the PDF files in English. The rest of the app is
 * only in Portuguese.
 */
return [
    'type' => ['cv' => 'CV', 'letter' => 'Cover-Letter'],
    'section' => [
        'summary' => 'Summary',
        'experiences' => 'Work experience',
        'projects' => 'Projects',
        'education' => 'Education',
        'skills' => 'Skills',
        'languages' => 'Languages',
        'certifications' => 'Certifications',
    ],
    'month' => 'MMMM YYYY',
    'present' => 'present',
    'until' => 'until :date',
    'expires' => 'valid until :date',
    'level' => [
        'native' => 'native',
        'C2' => 'C2, proficient',
        'C1' => 'C1, advanced',
        'B2' => 'B2, upper intermediate',
        'B1' => 'B1, intermediate',
        'A2' => 'A2, elementary',
        'A1' => 'A1, beginner',
    ],
];
