<?php

namespace App\Support;

class SeoUrl
{
    public static function to(string $path = '/'): string
    {
        $path = '/'.ltrim($path, '/');
        $base = rtrim((string) config('seo.canonical_url', config('app.url', 'https://ballburn.site')), '/');

        if ($base === '') {
            $base = 'https://ballburn.site';
        }

        return $base.$path;
    }
}
