<?php

return [
    // Folder holding the finalised question bank (question_bank.json, media/, …).
    'path' => env('BANK_PATH', base_path('../bank')),

    // A topic needs at least this many answered questions before it can be ranked as weak/strong.
    'min_attempts_for_ranking' => 5,
];
