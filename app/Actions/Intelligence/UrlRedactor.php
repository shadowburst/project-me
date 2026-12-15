<?php

namespace App\Actions\Intelligence;

/**
 * Replaces URLs with stable placeholders before text goes to an AI provider,
 * and puts them back only where the application allows it.
 */
final class UrlRedactor
{
    private const URL = '~(?<![\w@])(?:[a-z][a-z0-9+.\-]*://|www\.)[^\s<>"\'`]+~iu';

    private const PLACEHOLDER = '~\[url-(\d+)\]~';

    private const TRAILING = '.,;:!?)]}\'"';

    /** @var array<string, string> placeholder => url */
    private array $urls = [];

    public function redact(string $text): string
    {
        return (string) preg_replace_callback(self::URL, function (array $match): string {
            $url = rtrim($match[0], self::TRAILING);

            return $this->placeholder($url).substr($match[0], strlen($url));
        }, $text);
    }

    public function redactValue(mixed $value): mixed
    {
        if (is_string($value)) {
            return $this->redact($value);
        }

        if (is_array($value)) {
            $out = [];

            foreach ($value as $key => $item) {
                $out[is_string($key) ? $this->redact($key) : $key] = $this->redactValue($item);
            }

            return $out;
        }

        return $value;
    }

    public function placeholder(string $url): string
    {
        $key = array_search($url, $this->urls, true);

        if ($key === false) {
            $key = '[url-'.(count($this->urls) + 1).']';
            $this->urls[$key] = $url;
        }

        return $key;
    }

    /** @return list<string> */
    public function placeholders(): array
    {
        return array_keys($this->urls);
    }

    /**
     * Placeholders of the URLs that already appear in the given original text.
     *
     * @return list<string>
     */
    public function placeholdersIn(string $text): array
    {
        preg_match_all(self::URL, $text, $matches);

        $keys = [];

        foreach ($matches[0] as $raw) {
            $key = array_search(rtrim($raw, self::TRAILING), $this->urls, true);

            if ($key !== false) {
                $keys[] = $key;
            }
        }

        return array_values(array_unique($keys));
    }

    /**
     * The HTTPS URL behind a placeholder, only when the placeholder is allowed.
     *
     * @param  list<string>  $allowed
     */
    public function linkUrl(string $value, array $allowed): ?string
    {
        $value = trim($value);

        if (preg_match('~^\[?url-(\d+)\]?$~', $value, $match) !== 1) {
            return null;
        }

        $key = '[url-'.$match[1].']';

        if (! in_array($key, $allowed, true) || ! isset($this->urls[$key])) {
            return null;
        }

        $url = $this->urls[$key];

        return str_starts_with(strtolower($url), 'https://') && filter_var($url, FILTER_VALIDATE_URL)
            ? $url
            : null;
    }

    /**
     * Clean provider text: drop raw URLs the provider wrote itself, restore the
     * allowed placeholders and neutralise all others.
     *
     * @param  list<string>  $restore
     */
    public function scrub(string $text, array $restore = []): string
    {
        $text = (string) preg_replace(self::URL, 'the link', $text);

        return (string) preg_replace_callback(self::PLACEHOLDER, function (array $match) use ($restore): string {
            return in_array($match[0], $restore, true) && isset($this->urls[$match[0]])
                ? $this->urls[$match[0]]
                : 'the link';
        }, $text);
    }

    public function strip(string $text): string
    {
        return trim((string) preg_replace('~\s+~u', ' ', (string) preg_replace(self::URL, '', $text)));
    }
}
