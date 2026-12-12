<?php

final class GoogleDriveFileLink
{
    public static function parse(string $link, string $purpose = 'document'): array
    {
        if (strlen(trim($link)) > 2048) {
            throw new InvalidArgumentException('Google Drive links must be 2048 characters or fewer.');
        }

        $parts = parse_url(trim($link));
        if (
            !is_array($parts)
            || ($parts['scheme'] ?? '') !== 'https'
            || !in_array(strtolower($parts['host'] ?? ''), ['drive.google.com', 'drive.usercontent.google.com'], true)
            || isset($parts['user'])
            || isset($parts['pass'])
            || (isset($parts['port']) && $parts['port'] !== 443)
        ) {
            $message = $purpose === 'product_image'
                ? 'Use public Google Drive file links for product images.'
                : 'Use a Google Drive link shared with anyone who has the link.';
            throw new InvalidArgumentException($message);
        }

        $query = [];
        parse_str($parts['query'] ?? '', $query);
        $fileId = null;
        if (preg_match('~/(?:file/)?d/([A-Za-z0-9_-]+)~', $parts['path'] ?? '', $matches)) {
            $fileId = $matches[1];
        } elseif (isset($query['id']) && is_string($query['id'])) {
            $fileId = $query['id'];
        }
        if (!is_string($fileId) || !preg_match('/\A[A-Za-z0-9_-]+\z/', $fileId)) {
            $message = $purpose === 'product_image'
                ? 'Could not find a Google Drive file ID in one of the image links.'
                : 'Could not find a valid Google Drive file ID in the document link.';
            throw new InvalidArgumentException($message);
        }

        $resourceKey = $query['resourcekey'] ?? '';
        if (!is_string($resourceKey) || ($resourceKey !== '' && !preg_match('/\A[A-Za-z0-9_-]+\z/', $resourceKey))) {
            $message = $purpose === 'product_image'
                ? 'The Google Drive resource key in an image link is invalid.'
                : 'The Google Drive resource key in the document link is invalid.';
            throw new InvalidArgumentException($message);
        }

        return ['file_id' => $fileId, 'resource_key' => $resourceKey];
    }

    public static function thumbnailUrl(string $fileId, string $resourceKey = '', string $size = 'w1000'): string
    {
        $parameters = ['id' => $fileId, 'sz' => $size];
        if ($resourceKey !== '') {
            $parameters['resourcekey'] = $resourceKey;
        }

        return 'https://drive.google.com/thumbnail?' . http_build_query($parameters);
    }

    public static function imageProxyUrl(string $fileId, string $resourceKey = '', string $size = 'w1000'): string
    {
        $parameters = ['id' => $fileId, 'sz' => $size];
        if ($resourceKey !== '') {
            $parameters['resourcekey'] = $resourceKey;
        }

        return '/dukaan/api/drive-image-proxy.php?'
            . http_build_query($parameters, '', '&', PHP_QUERY_RFC3986);
    }

    public static function viewUrl(string $fileId, string $resourceKey = ''): string
    {
        $url = 'https://drive.google.com/file/d/' . $fileId . '/view';
        if ($resourceKey !== '') {
            $url .= '?' . http_build_query(['resourcekey' => $resourceKey], '', '&', PHP_QUERY_RFC3986);
        }

        return $url;
    }
}
