<?php

final class CustomerReturnPath
{
    public static function validate(string $path): ?string
    {
        if ($path === '' || $path[0] !== '/' || substr($path, 0, 2) === '//'
            || preg_match('/[\r\n\x00\\\\]/', $path)) {
            return null;
        }

        $parts = parse_url($path);
        if (!is_array($parts) || empty($parts['path']) || $parts['path'][0] !== '/'
            || isset($parts['scheme']) || isset($parts['host'])
            || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        return $path;
    }
}
