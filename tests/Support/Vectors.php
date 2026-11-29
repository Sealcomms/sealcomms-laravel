<?php

declare(strict_types=1);

namespace Sealcomms\Laravel\Tests\Support;

use RuntimeException;

/**
 * Loads the sealcomms-spec vectors (dev dependency, SEALCOMMS_VECTORS_DIR or ../sealcomms-spec).
 */
final class Vectors
{
    public static function dir(): string
    {
        $candidates = array_filter([
            getenv('SEALCOMMS_VECTORS_DIR') ?: null,
            dirname(__DIR__, 2) . '/vendor/santosalan/sealcomms-spec/vectors',
            dirname(__DIR__, 3) . '/sealcomms-spec/vectors',
        ]);
        foreach ($candidates as $dir) {
            if (is_file($dir . '/key-ids.json')) {
                return $dir;
            }
        }
        throw new RuntimeException('sealcomms-spec vectors not found');
    }

    /**
     * @return array<string, mixed>
     */
    public static function load(string $file): array
    {
        $data = json_decode((string) file_get_contents(self::dir() . '/' . $file), true, 512, JSON_THROW_ON_ERROR);
        if (($data['spec'] ?? null) !== 'sealcomms-v1') {
            throw new RuntimeException($file . ': wrong spec tag');
        }

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    public static function case(string $file, string $name): array
    {
        foreach (self::load($file)['cases'] as $case) {
            if (($case['name'] ?? null) === $name) {
                return $case;
            }
        }
        throw new RuntimeException($file . ': no case ' . $name);
    }

    public static function key(string $name): array
    {
        return self::case('key-ids.json', $name);
    }
}
