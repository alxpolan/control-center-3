<?php

class CodespaceFiles
{
    public const MAX_ARCHIVE_BYTES = 100 * 1024 * 1024;
    public const MAX_UNPACKED_BYTES = 500 * 1024 * 1024;
    public const MAX_FILES = 20000;

    private const SKIPPED_NAMES = ['.git', 'node_modules', '.monaco_apis', '.ds_store', '__macosx'];

    public static function resolve(string $root, $path): string
    {
        $path = str_replace('\\', '/', is_string($path) ? $path : '');
        $parts = array_values(array_filter(explode('/', $path), fn($part) => $part !== '' && $part !== '.'));

        if (empty($parts)) {
            throw new Exception('File path is required');
        }

        $current = $root;
        foreach ($parts as $part) {
            if ($part === '..' || strtolower($part) === '.git' || strpos($part, "\0") !== false) {
                throw new Exception('Invalid file path');
            }
            $current .= '/' . $part;
            if (is_link($current)) {
                throw new Exception('Symbolic links are not supported');
            }
        }

        return $current;
    }

    public static function unpack(string $archive, string $target): void
    {
        $tar = $archive . '.tar';
        $limit = self::MAX_UNPACKED_BYTES;
        exec('gzip -dcf ' . escapeshellarg($archive) . ' 2>/dev/null | head -c ' . ($limit + 1) . ' > ' . escapeshellarg($tar));

        if (filesize($tar) > $limit) {
            throw new Exception('The archive is larger than ' . ($limit / 1048576) . ' MB when unpacked');
        }

        exec('tar -xf ' . escapeshellarg($tar) . ' -C ' . escapeshellarg($target) . ' --no-same-owner --no-same-permissions 2>&1', $output, $code);
        unlink($tar);
        exec('chmod -R u+rwX ' . escapeshellarg($target));

        if ($code !== 0) {
            throw new Exception('The upload is not a valid .tar.gz archive');
        }
    }

    public static function collect(string $dir): array
    {
        $files = [];
        $skipped = [];
        $bytes = 0;
        $pending = [''];

        while ($pending) {
            $folder = array_pop($pending);
            foreach (scandir($dir . '/' . $folder) as $name) {
                if ($name === '.' || $name === '..') {
                    continue;
                }

                $path = $folder === '' ? $name : $folder . '/' . $name;
                $full = $dir . '/' . $path;

                if (is_link($full) || self::isSkipped($name) || (!is_dir($full) && !is_file($full))) {
                    $skipped[] = $path;
                } elseif (is_dir($full)) {
                    $pending[] = $path;
                } else {
                    $files[] = $path;
                    $bytes += filesize($full);
                }
            }

            if (count($files) > self::MAX_FILES) {
                throw new Exception('The archive has more than ' . self::MAX_FILES . ' files');
            }
            if ($bytes > self::MAX_UNPACKED_BYTES) {
                throw new Exception('The archive is too large when unpacked');
            }
        }

        if (empty($files)) {
            throw new Exception('The archive has no files to upload');
        }

        return ['files' => $files, 'skipped' => $skipped, 'bytes' => $bytes];
    }

    public static function removeTree(string $path): void
    {
        exec('rm -rf -- ' . escapeshellarg($path));
    }

    private static function isSkipped(string $name): bool
    {
        $lower = strtolower($name);

        if (in_array($lower, self::SKIPPED_NAMES, true) || strpos($name, '._') === 0) {
            return true;
        }

        return preg_match('/^\.env(\.|$)/', $lower) === 1
            && preg_match('/\.(example|sample|template)$/', $lower) !== 1;
    }
}
