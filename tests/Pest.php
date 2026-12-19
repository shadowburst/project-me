<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Ai\Classification;
use Laravel\Ai\Classification\Choice;
use Laravel\Ai\Prompts\ClassificationPrompt;
use Laravel\Ai\Responses\Data\BooleanAnswer;
use Laravel\Ai\Responses\Data\ChoiceAnswer;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature', 'Browser');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

/** @param array<string, float|string> $overrides */
function fakeChangeChecks(array $overrides = []): void
{
    Classification::fake(function (ClassificationPrompt $prompt) use ($overrides): array {
        $answers = [];
        foreach ($prompt->questions as $key => $question) {
            if ($question instanceof Choice) {
                $options = array_keys($question->options);
                $choice = $overrides[$key] ?? $options[0];
                $answers[$key] = new ChoiceAnswer($choice, array_merge(array_fill_keys($options, 0.0), [$choice => 0.9]), 0.9);
            } else {
                $default = str_contains($key, '_rule_') || str_contains($key, '_dup_') ? 0.05 : 0.95;
                $answers[$key] = new BooleanAnswer($overrides[$key] ?? $default);
            }
        }

        return $answers;
    });
}
