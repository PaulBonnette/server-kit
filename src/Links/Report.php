<?php

namespace PaulBonnette\ServerKit\Links;

/** What a crawl found: every link checked, and the ones that don't work. */
final class Report
{
    /** How many of the site's own broken links the project allows. */
    public int $allowed = 0;

    /** @var array<string, true> */
    private array $let = [];

    /**
     * @param  array<string, int>  $status  url => HTTP status (0 = no answer)
     * @param  array<string, string>  $errors  url => why there was no answer
     * @param  array<string, array<string, true>>  $from  url => pages that link to it
     */
    public function __construct(
        public readonly string $site,
        public readonly int $pages,
        public readonly int $links,
        public readonly array $status,
        public readonly array $errors,
        public readonly array $from,
        public readonly bool $stoppedEarly,
    ) {}

    /** @param  callable(string): bool  $isAllowed  given the path of an address on the site */
    public function allow(callable $isAllowed): void
    {
        foreach (array_keys($this->broken()) as $url) {
            if ($this->internal($url) && $isAllowed((string) (parse_url($url, PHP_URL_PATH) ?: '/'))) {
                $this->let[$url] = true;
                $this->allowed++;
            }
        }
    }

    /**
     * Broken for sure: on the site itself any error or no answer; on another site
     * 404, 410, or a name that doesn't exist any more.
     */
    public function broken(): array
    {
        return array_filter($this->status, fn ($s, $url) => ! isset($this->let[$url]) && ($this->internal($url)
            ? $s === 0 || $s >= 400
            : $s === 404 || $s === 410 || ($s === 0 && preg_match('/resolve host|name or service not known|NXDOMAIN/i', $this->errors[$url] ?? ''))),
            ARRAY_FILTER_USE_BOTH);
    }

    /**
     * Other sites that answered with an error, or strangely, which may only mean
     * they refuse automated visits (403, 429, 999…): open them to check.
     */
    public function doubtful(): array
    {
        $broken = $this->broken();

        return array_filter($this->status, fn ($s, $url) => ($s === 0 || $s >= 400) && ! isset($broken[$url]) && ! isset($this->let[$url]), ARRAY_FILTER_USE_BOTH);
    }

    public function internal(string $url): bool
    {
        return strtolower((string) parse_url($url, PHP_URL_HOST)) === strtolower((string) parse_url($this->site, PHP_URL_HOST));
    }

    /** @return list<string> the pages that link to $url, as paths for the site's own pages */
    public function linkedFrom(string $url): array
    {
        return array_map(fn ($page) => $this->short($page), array_keys($this->from[$url] ?? []));
    }

    /** The site's own addresses without the domain. */
    public function short(string $url): string
    {
        if (! $this->internal($url)) {
            return $url;
        }
        $path = (string) parse_url($url, PHP_URL_PATH);
        $query = parse_url($url, PHP_URL_QUERY);

        return ($path === '' ? '/' : $path).($query ? '?'.$query : '');
    }

    public function toArray(): array
    {
        $rows = fn (array $list) => array_values(array_map(fn ($url) => [
            'url' => $url,
            'status' => $this->status[$url],
            'error' => $this->errors[$url] ?? null,
            'linked_from' => $this->linkedFrom($url),
        ], array_keys($list)));

        return [
            'site' => $this->site,
            'pages' => $this->pages,
            'links' => $this->links,
            'checked' => count($this->status),
            'stopped_early' => $this->stoppedEarly,
            'allowed' => $this->allowed,
            'broken' => $rows($this->broken()),
            'doubtful' => $rows($this->doubtful()),
        ];
    }
}
