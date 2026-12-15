<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Planner (OpenAI through laravel/ai)
    |--------------------------------------------------------------------------
    |
    | Credentials come from config/ai.php (ai.providers.openai). Only the
    | provider name, model and budget are set here.
    |
    */

    'planner' => [
        'provider' => 'openai',
        'model' => env('OPENAI_MODEL', 'gpt-5-mini'),
        // Set OPENAI_REASONING_EFFORT to an empty value for models without reasoning.
        'reasoning_effort' => env('OPENAI_REASONING_EFFORT', 'low'),
        'max_output_tokens' => (int) env('OPENAI_MAX_OUTPUT_TOKENS', 6000),
        'timeout' => 60,
    ],

    /*
    |--------------------------------------------------------------------------
    | Checker (TypeSafe Jev through laravel/ai classification)
    |--------------------------------------------------------------------------
    |
    | Credentials come from config/ai.php (ai.providers.typesafe).
    |
    */

    'checker' => [
        'provider' => 'typesafe',
        'model' => env('TYPESAFE_MODEL', 'jev-latest'),
        'timeout' => 20,
        // Questions per System One request. Larger batches are split.
        'max_questions' => 150,
        'thresholds' => [
            // Hold a change when P(it goes against a rule) reaches this value.
            'conflict' => 0.5,
            // Hold a change when P(near duplicate) reaches this value.
            'duplicate' => 0.7,
            // Hold a change when P(it fits under its parent) is below this value.
            'placement' => 0.3,
            // Hold a change when P(it is clear and specific) is below this value.
            'clarity' => 0.3,
            // Offer another parent only when the Choice confidence reaches this value.
            'suggestion' => 0.5,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Context budget
    |--------------------------------------------------------------------------
    |
    | These limits control the tokens sent to both providers.
    |
    */

    'context' => [
        'max_items' => 300,
        'description_chars' => 240,
        'focus_description_chars' => 2000,
        'history_entries' => 6,
        'open_questions' => 30,
        'max_operations' => 40,
        'rules_per_change' => 12,
        'duplicate_candidates' => 6,
        'parent_options' => 120,
    ],

];
