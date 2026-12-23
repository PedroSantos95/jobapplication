<?php

/*
 * What the app writes in the PDF files in Portuguese. The language is the one
 * of the application, not the one of the person.
 */
return [
    'type' => ['cv' => 'CV', 'letter' => 'Carta'],
    'section' => [
        'summary' => 'Resumo',
        'experiences' => 'Experiência profissional',
        'projects' => 'Projetos',
        'education' => 'Formação',
        'skills' => 'Competências',
        'languages' => 'Línguas',
        'certifications' => 'Certificações',
    ],
    'month' => 'MMMM [de] YYYY',
    'present' => 'atualmente',
    'until' => 'até :date',
    'expires' => 'válida até :date',
    'level' => [
        'native' => 'língua materna',
        'C2' => 'C2, mestria',
        'C1' => 'C1, avançado',
        'B2' => 'B2, intermédio superior',
        'B1' => 'B1, intermédio',
        'A2' => 'A2, elementar',
        'A1' => 'A1, iniciação',
    ],
];
