<?php

namespace App\Actions\Intelligence;

/**
 * Read-only lookups over the project read model.
 */
final class ProjectIndex
{
    private const STOPWORDS = [
        'the', 'and', 'for', 'with', 'from', 'into', 'that', 'this', 'are', 'was', 'our', 'your',
        'les', 'des', 'une', 'pour', 'avec', 'dans', 'sur', 'par', 'est', 'qui', 'que',
    ];

    /** @var array<int, array<string, mixed>> */
    public array $items = [];

    /** @var array<int, array<string, mixed>> */
    public array $decisions = [];

    /** @var array<int, array<string, mixed>> */
    public array $questions = [];

    /** @param  array<string, mixed>  $project */
    public function __construct(array $project)
    {
        foreach ($project['items'] ?? [] as $item) {
            $this->items[(int) $item['id']] = $item;
        }

        foreach ($project['decisions'] ?? [] as $decision) {
            $this->decisions[(int) $decision['id']] = $decision;
        }

        foreach ($project['questions'] ?? [] as $question) {
            $this->questions[(int) $question['id']] = $question;
        }
    }

    public function has(int $id): bool
    {
        return isset($this->items[$id]);
    }

    /** @return array<string, mixed>|null */
    public function item(int $id): ?array
    {
        return $this->items[$id] ?? null;
    }

    public function parentOf(int $id): ?int
    {
        $parent = $this->items[$id]['parent_id'] ?? null;

        return $parent === null ? null : (int) $parent;
    }

    /**
     * Ancestor ids, nearest first.
     *
     * @return list<int>
     */
    public function ancestors(int $id): array
    {
        $ancestors = [];
        $seen = [$id => true];
        $current = $this->parentOf($id);

        while ($current !== null && ! isset($seen[$current]) && $this->has($current)) {
            $ancestors[] = $current;
            $seen[$current] = true;
            $current = $this->parentOf($current);
        }

        return $ancestors;
    }

    public function isWithin(int $id, int $ancestor): bool
    {
        return $id === $ancestor || in_array($ancestor, $this->ancestors($id), true);
    }

    /**
     * Rules that govern the given items: branch rules nearest first, then project rules.
     *
     * @param  list<int>  $itemIds
     * @return list<array<string, mixed>>
     */
    public function rulesFor(array $itemIds, int $limit): array
    {
        $position = [];

        foreach ($itemIds as $id) {
            if (! $this->has($id)) {
                continue;
            }

            foreach ([$id, ...$this->ancestors($id)] as $depth => $scope) {
                $position[$scope] = min($position[$scope] ?? PHP_INT_MAX, $depth);
            }
        }

        $branch = [];
        $project = [];

        foreach ($this->decisions as $decision) {
            $scope = $decision['item_id'] ?? null;

            if ($scope === null) {
                $project[] = $decision;
            } elseif (isset($position[(int) $scope])) {
                $branch[] = [$position[(int) $scope], $decision];
            }
        }

        usort($branch, fn (array $a, array $b): int => $a[0] <=> $b[0]);

        return array_slice([...array_column($branch, 1), ...$project], 0, $limit);
    }

    /**
     * Existing items most similar to the text, best first.
     *
     * @param  list<int>  $exclude
     * @return list<int>
     */
    public function similar(string $text, array $exclude, int $limit): array
    {
        $tokens = self::tokens($text);

        if ($tokens === []) {
            return [];
        }

        $scores = [];

        foreach ($this->items as $id => $item) {
            if (in_array($id, $exclude, true)) {
                continue;
            }

            $other = self::tokens(($item['title'] ?? '').' '.($item['description'] ?? ''));
            $shared = count(array_intersect($tokens, $other));

            if ($shared > 0) {
                $scores[$id] = $shared / count(array_unique([...$tokens, ...$other]));
            }
        }

        arsort($scores);

        return array_slice(array_keys($scores), 0, $limit);
    }

    /** @return list<string> */
    public static function tokens(string $text): array
    {
        preg_match_all('~[\p{L}\p{N}]{3,}~u', mb_strtolower($text), $matches);

        return array_values(array_unique(array_diff($matches[0], self::STOPWORDS)));
    }

    public static function normalize(string $title): string
    {
        return trim((string) preg_replace('~[^\p{L}\p{N}]+~u', ' ', mb_strtolower($title)));
    }
}
